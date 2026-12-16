<?php

declare(strict_types=1);

namespace App\Domains\Ledger\Services;

use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Enums\JournalType;
use App\Domains\Ledger\Exceptions\LedgerInvariantException;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\Models\LedgerEntry;
use App\Domains\Ledger\Models\LedgerJournal;
use Illuminate\Support\Facades\DB;

class LedgerService
{
    /**
     * Post a balanced double-entry journal idempotently inside a database transaction.
     *
     * @param  array<int, LedgerPostingLine>  $lines
     */
    public function postJournal(
        string $idempotencyKey,
        string $description,
        array $lines,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $postedByType = null,
        ?int $postedById = null,
        JournalType $journalType = JournalType::Standard,
        ?int $reversesJournalId = null,
    ): LedgerJournal {
        if (trim($idempotencyKey) === '') {
            throw new LedgerInvariantException('Idempotency key is required for ledger postings.');
        }

        if (count($lines) < 2) {
            throw new LedgerInvariantException('A double-entry journal requires at least two posting lines.');
        }

        $this->assertLinesBalance($lines);

        return DB::transaction(function () use (
            $idempotencyKey,
            $description,
            $lines,
            $referenceType,
            $referenceId,
            $postedByType,
            $postedById,
            $journalType,
            $reversesJournalId,
        ): LedgerJournal {
            $existing = LedgerJournal::query()
                ->where('idempotency_key', $idempotencyKey)
                ->with('entries')
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $accountCodes = array_values(array_unique(array_map(
                static fn (LedgerPostingLine $line): string => $line->accountCode,
                $lines,
            )));

            // Deterministic ordering prevents deadlocks across concurrent financial workers.
            $accounts = LedgerAccount::query()
                ->whereIn('code', $accountCodes)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('code');

            foreach ($accountCodes as $code) {
                if (! $accounts->has($code)) {
                    throw new LedgerInvariantException("Ledger account not found: {$code}");
                }
            }

            $now = now();

            $journal = LedgerJournal::query()->create([
                'idempotency_key' => $idempotencyKey,
                'journal_type' => $journalType,
                'reverses_journal_id' => $reversesJournalId,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'description' => $description,
                'posted_by_type' => $postedByType,
                'posted_by_id' => $postedById,
                'posted_at' => $now,
            ]);

            foreach ($lines as $line) {
                /** @var LedgerAccount $account */
                $account = $accounts->get($line->accountCode);

                if ($account->asset_code !== $line->assetCode) {
                    throw new LedgerInvariantException(
                        "Asset mismatch on account {$account->code}: expected {$account->asset_code->value}, got {$line->assetCode->value}.",
                    );
                }

                LedgerEntry::query()->create([
                    'journal_id' => $journal->id,
                    'account_id' => $account->id,
                    'direction' => $line->direction,
                    'asset_code' => $line->assetCode,
                    'amount_base_units' => $line->amountBaseUnits,
                    'created_at' => $now,
                ]);

                $currentBalance = $this->normalizeIntegerString((string) $account->balance_base_units);
                $updatedBalance = $account->normal_balance === $line->direction
                    ? bcadd($currentBalance, $line->amountBaseUnits, 0)
                    : bcsub($currentBalance, $line->amountBaseUnits, 0);

                $account->balance_base_units = $updatedBalance;
                $account->save();
            }

            return $journal->load('entries');
        });
    }

    /**
     * Reverse a previously posted journal by posting exact opposite debit/credit lines.
     */
    public function reverseJournal(
        LedgerJournal $original,
        string $idempotencyKey,
        string $reason,
        ?string $postedByType = null,
        ?int $postedById = null,
    ): LedgerJournal {
        if ($original->journal_type === JournalType::Reversing) {
            throw new LedgerInvariantException('Cannot reverse a reversing journal.');
        }

        $alreadyReversed = LedgerJournal::query()
            ->where('reverses_journal_id', $original->id)
            ->exists();

        if ($alreadyReversed) {
            $existing = LedgerJournal::query()
                ->where('idempotency_key', $idempotencyKey)
                ->with('entries')
                ->first();
            if ($existing !== null) {
                return $existing;
            }
            throw new LedgerInvariantException("Journal {$original->id} has already been reversed.");
        }

        $freshOriginal = LedgerJournal::query()->with('entries.account')->findOrFail($original->id);

        $reversalLines = [];
        foreach ($freshOriginal->entries as $entry) {
            $reversalLines[] = new LedgerPostingLine(
                accountCode: $entry->account->code,
                direction: $entry->direction->inverse(),
                assetCode: $entry->asset_code,
                amountBaseUnits: $this->normalizeIntegerString((string) $entry->amount_base_units),
            );
        }

        return $this->postJournal(
            idempotencyKey: $idempotencyKey,
            description: "Reversal of journal #{$original->id}: {$reason}",
            lines: $reversalLines,
            referenceType: $original->reference_type,
            referenceId: $original->reference_id,
            postedByType: $postedByType,
            postedById: $postedById,
            journalType: JournalType::Reversing,
            reversesJournalId: $original->id,
        );
    }

    /**
     * @param  array<int, LedgerPostingLine>  $lines
     */
    private function assertLinesBalance(array $lines): void
    {
        /** @var array<string, string> $debits */
        $debits = [];
        /** @var array<string, string> $credits */
        $credits = [];

        foreach ($lines as $line) {
            $asset = $line->assetCode->value;
            if ($line->direction === EntryDirection::Debit) {
                $debits[$asset] = bcadd($debits[$asset] ?? '0', $line->amountBaseUnits, 0);
            } else {
                $credits[$asset] = bcadd($credits[$asset] ?? '0', $line->amountBaseUnits, 0);
            }
        }

        $assets = array_unique(array_merge(array_keys($debits), array_keys($credits)));
        foreach ($assets as $asset) {
            $d = $debits[$asset] ?? '0';
            $c = $credits[$asset] ?? '0';
            if (bccomp($d, $c, 0) !== 0) {
                throw new LedgerInvariantException("Unbalanced {$asset} journal: debits ({$d}) !== credits ({$c}).");
            }
        }
    }

    private function normalizeIntegerString(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}

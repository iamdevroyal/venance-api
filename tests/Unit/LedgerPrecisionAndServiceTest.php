<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Exceptions\LedgerInvariantException;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\Models\LedgerEntry;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use Database\Seeders\SystemLedgerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerPrecisionAndServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_wei_amount_preserves_full_18_decimal_precision(): void
    {
        $a = WeiAmount::fromVeryString('100.000000000000000001');
        $b = WeiAmount::fromVeryString('0.999999999999999999');

        $sum = $a->add($b);

        $this->assertSame('100000000000000000001', $a->toWei());
        $this->assertSame('101000000000000000000', $sum->toWei());
        $this->assertSame('101', $sum->toVeryString());
        $this->assertSame('100.000000000000000001', $a->toVeryString());
        $this->assertTrue(WeiAmount::fromHex('0xde0b6b3a7640000')->equals(WeiAmount::fromVeryString('1')));
    }

    public function test_ledger_rejects_unbalanced_journals_and_enforces_idempotency(): void
    {
        $this->seed(SystemLedgerSeeder::class);
        $ledger = app(LedgerService::class);

        try {
            $ledger->postJournal('bad-key-1', 'Unbalanced', [
                new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Debit, AssetCode::VERY, '1000'),
                new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Credit, AssetCode::VERY, '999'),
            ]);
            $this->fail('Expected LedgerInvariantException for unbalanced posting.');
        } catch (LedgerInvariantException $e) {
            $this->assertStringContainsString('Unbalanced VERY journal', $e->getMessage());
        }

        $first = $ledger->postJournal('deposit:tx:0xabc', 'Escrow deposit confirmed', [
            new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Debit, AssetCode::VERY, '5000000000000000000'),
            new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Credit, AssetCode::VERY, '5000000000000000000'),
        ]);

        // Duplicate idempotency key returns same journal without double-posting.
        $duplicate = $ledger->postJournal('deposit:tx:0xabc', 'Escrow deposit confirmed', [
            new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Debit, AssetCode::VERY, '5000000000000000000'),
            new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Credit, AssetCode::VERY, '5000000000000000000'),
        ]);

        $this->assertSame($first->id, $duplicate->id);
        $this->assertSame('5000000000000000000', LedgerAccount::query()->where('code', 'escrow_asset_onchain')->value('balance_base_units'));
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_ledger_entries_are_immutable_and_support_reversal(): void
    {
        $this->seed(SystemLedgerSeeder::class);
        $ledger = app(LedgerService::class);

        $journal = $ledger->postJournal('post-1', 'Initial posting', [
            new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Debit, AssetCode::VERY, '2500'),
            new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Credit, AssetCode::VERY, '2500'),
        ]);

        $entry = $journal->entries->first();
        $mutated = false;
        try {
            $entry->update(['amount_base_units' => '9999']);
            $mutated = true;
        } catch (LedgerInvariantException) {
            $mutated = false;
        }
        $this->assertFalse($mutated);

        $reversal = $ledger->reverseJournal($journal, 'rev-1', 'Wrong order attribution');
        $this->assertSame($journal->id, $reversal->reverses_journal_id);
        $this->assertSame('0', LedgerAccount::query()->where('code', 'escrow_asset_onchain')->value('balance_base_units'));
        $this->assertSame('0', LedgerAccount::query()->where('code', 'escrow_liability_open_orders')->value('balance_base_units'));
    }
}

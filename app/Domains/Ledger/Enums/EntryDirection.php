<?php

declare(strict_types=1);

namespace App\Domains\Ledger\Enums;

enum EntryDirection: string
{
    case Debit = 'debit';
    case Credit = 'credit';

    public function inverse(): self
    {
        return match ($this) {
            self::Debit => self::Credit,
            self::Credit => self::Debit,
        };
    }
}

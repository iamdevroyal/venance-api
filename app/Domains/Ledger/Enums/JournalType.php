<?php

declare(strict_types=1);

namespace App\Domains\Ledger\Enums;

enum JournalType: string
{
    case Standard = 'standard';
    case Reversing = 'reversing';
}

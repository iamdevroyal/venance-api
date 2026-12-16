<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Enums;

enum AccountStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Restricted = 'restricted';
    case Suspended = 'suspended';
    case Closed = 'closed';

    public function canTransactOrMutateWallets(): bool
    {
        return $this === self::Active;
    }

    public function canAuthenticate(): bool
    {
        return match ($this) {
            self::Pending, self::Active, self::Restricted => true,
            self::Suspended, self::Closed => false,
        };
    }
}

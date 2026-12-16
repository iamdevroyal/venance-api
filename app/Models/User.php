<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Models\KycCase;
use App\Domains\IdentityAccess\Models\PolicyConsent;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'phone',
        'recovery_email',
        'pin_hash',
        'status',
        'kyc_tier',
        'phone_verified_at',
        'recovery_cooldown_until',
    ];

    protected $hidden = [
        'pin_hash',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'status' => AccountStatus::class,
            'kyc_tier' => 'integer',
            'phone_verified_at' => 'datetime',
            'recovery_cooldown_until' => 'datetime',
        ];
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(PolicyConsent::class);
    }

    public function kycCases(): HasMany
    {
        return $this->hasMany(KycCase::class);
    }

    public function walletAddresses(): HasMany
    {
        return $this->hasMany(UserWalletAddress::class);
    }

    public function activeWallet(): HasOne
    {
        return $this->hasOne(UserWalletAddress::class)->where('is_active', true);
    }
}

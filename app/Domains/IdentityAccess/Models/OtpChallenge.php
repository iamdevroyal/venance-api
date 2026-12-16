<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Models;

use Illuminate\Database\Eloquent\Model;

class OtpChallenge extends Model
{
    protected $table = 'otp_challenges';

    protected $fillable = [
        'phone',
        'purpose',
        'code_hash',
        'attempts',
        'expires_at',
        'consumed_at',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Models;

use App\Domains\IdentityAccess\Enums\StaffRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class StaffUser extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $table = 'staff_users';

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'totp_secret',
        'totp_enabled_at',
        'is_active',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'totp_secret',
    ];

    protected function casts(): array
    {
        return [
            'role' => StaffRole::class,
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'totp_enabled_at' => 'datetime',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}

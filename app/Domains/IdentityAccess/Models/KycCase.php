<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KycCase extends Model
{
    protected $table = 'kyc_cases';

    protected $fillable = [
        'user_id',
        'target_tier',
        'status',
        'verification_provider',
        'provider_reference',
        'submitted_payload_encrypted',
        'reviewed_by_staff_id',
        'review_notes',
        'reviewed_at',
    ];

    protected $hidden = [
        'submitted_payload_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'target_tier' => 'integer',
            'submitted_payload_encrypted' => 'encrypted',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'reviewed_by_staff_id');
    }
}

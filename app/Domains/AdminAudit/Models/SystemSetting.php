<?php

declare(strict_types=1);

namespace App\Domains\AdminAudit\Models;

use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    protected $table = 'system_settings';

    protected $fillable = [
        'key',
        'value',
        'value_type',
        'description',
        'updated_by_staff_id',
    ];

    public static function getBool(string $key, bool $default = false): bool
    {
        $row = static::query()->where('key', $key)->first();
        if ($row === null || $row->value === null) {
            return $default;
        }

        return filter_var($row->value, FILTER_VALIDATE_BOOL);
    }
}

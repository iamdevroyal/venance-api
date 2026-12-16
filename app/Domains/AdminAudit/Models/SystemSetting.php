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

    public static function findValue(string $key): ?string
    {
        $row = static::query()->where('key', $key)->first();
        if ($row === null || $row->value === null) {
            return null;
        }

        return (string) $row->value;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $raw = static::findValue($key);
        if ($raw === null) {
            return $default;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOL);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $raw = static::findValue($key);
        if ($raw === null || ! is_numeric(trim($raw))) {
            return $default;
        }

        return (int) $raw;
    }

    public static function getString(string $key, string $default = ''): string
    {
        $raw = static::findValue($key);

        return $raw !== null ? $raw : $default;
    }
}

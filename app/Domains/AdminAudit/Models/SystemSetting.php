<?php

declare(strict_types=1);

namespace App\Domains\AdminAudit\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class SystemSetting extends Model
{
    public const string ENCRYPTED_PREFIX = 'enc:v1:';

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

    public static function getSecret(string $key, string $default = ''): string
    {
        $raw = static::findValue($key);
        if ($raw === null || trim($raw) === '') {
            return $default;
        }

        if (str_starts_with($raw, self::ENCRYPTED_PREFIX)) {
            $cipher = substr($raw, strlen(self::ENCRYPTED_PREFIX));
            try {
                return (string) Crypt::decryptString($cipher);
            } catch (DecryptException) {
                return $default;
            }
        }

        return $raw;
    }

    public static function encryptSecretValue(string $plaintext): string
    {
        return self::ENCRYPTED_PREFIX.Crypt::encryptString($plaintext);
    }

    public static function maskSecret(string $plaintext): ?string
    {
        $clean = trim($plaintext);
        if ($clean === '') {
            return null;
        }

        $len = strlen($clean);
        if ($len <= 6) {
            return str_repeat('*', $len);
        }

        return substr($clean, 0, 4).str_repeat('*', max(4, $len - 8)).substr($clean, -4);
    }
}

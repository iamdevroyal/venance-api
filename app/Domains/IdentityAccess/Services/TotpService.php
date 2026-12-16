<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Services;

/**
 * Pure-PHP RFC 6238 TOTP (SHA-1, 6 digits, 30s period) verifier for staff MFA.
 */
class TotpService
{
    private const string BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateCode(string $base32Secret, ?int $timestamp = null): string
    {
        $key = $this->base32Decode($base32Secret);
        $counter = (int) floor(($timestamp ?? time()) / 30);
        $binaryCounter = pack('N*', 0).pack('N*', $counter);
        $hash = hash_hmac('sha1', $binaryCounter, $key, true);
        $offset = ord($hash[19]) & 0x0F;

        $value = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public function verifyCode(string $base32Secret, string $code, int $window = 1, ?int $timestamp = null): bool
    {
        $cleanCode = trim($code);
        if (! preg_match('/^\d{6}$/', $cleanCode)) {
            return false;
        }

        $now = $timestamp ?? time();
        for ($step = -$window; $step <= $window; $step++) {
            $candidate = $this->generateCode($base32Secret, $now + ($step * 30));
            if (hash_equals($candidate, $cleanCode)) {
                return true;
            }
        }

        return false;
    }

    private function base32Decode(string $secret): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $bits = '';
        $output = '';

        for ($i = 0, $len = strlen($clean); $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $output .= chr((int) bindec(substr($bits, $i, 8)));
        }

        return $output;
    }
}

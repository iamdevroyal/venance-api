<?php

declare(strict_types=1);

namespace App\Domains\Ledger\ValueObjects;

use InvalidArgumentException;

/**
 * Immutable 18-decimal native VERY wei amount backed strictly by bcmath integers.
 */
final readonly class WeiAmount
{
    public const int DECIMALS = 18;

    private string $wei;

    private function __construct(string $wei)
    {
        if (! preg_match('/^\d+$/', $wei)) {
            throw new InvalidArgumentException("Wei amount must be a non-negative base-10 integer string, got: {$wei}");
        }

        $normalized = ltrim($wei, '0');
        $this->wei = $normalized === '' ? '0' : $normalized;
    }

    public static function zero(): self
    {
        return new self('0');
    }

    public static function fromWei(string|int $wei): self
    {
        return new self((string) $wei);
    }

    public static function fromHex(string $hex): self
    {
        $clean = strtolower(trim($hex));
        if (str_starts_with($clean, '0x')) {
            $clean = substr($clean, 2);
        }
        if ($clean === '' || ! ctype_xdigit($clean)) {
            throw new InvalidArgumentException("Invalid hexadecimal wei string: {$hex}");
        }

        $decimal = '0';
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $decimal = bcmul($decimal, '16', 0);
            $decimal = bcadd($decimal, (string) hexdec($clean[$i]), 0);
        }

        return new self($decimal);
    }

    /**
     * Parse human-readable VERY decimal string (e.g. "12.500001") into exact wei.
     */
    public static function fromVeryString(string $amount): self
    {
        $trimmed = trim($amount);
        if (! preg_match('/^\d+(?:\.\d{1,18})?$/', $trimmed)) {
            throw new InvalidArgumentException("Invalid VERY decimal string (max 18 decimals): {$amount}");
        }

        [$whole, $frac] = array_pad(explode('.', $trimmed, 2), 2, '');
        $paddedFrac = str_pad($frac, self::DECIMALS, '0', STR_PAD_RIGHT);

        return new self($whole.$paddedFrac);
    }

    public function toWei(): string
    {
        return $this->wei;
    }

    public function toVeryString(bool $trimTrailingZeros = true): string
    {
        $padded = str_pad($this->wei, self::DECIMALS + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -self::DECIMALS);
        $frac = substr($padded, -self::DECIMALS);

        if ($trimTrailingZeros) {
            $frac = rtrim($frac, '0');
            return $frac === '' ? $whole : "{$whole}.{$frac}";
        }

        return "{$whole}.{$frac}";
    }

    public function add(self $other): self
    {
        return new self(bcadd($this->wei, $other->wei, 0));
    }

    public function sub(self $other): self
    {
        if ($this->lt($other)) {
            throw new InvalidArgumentException("Cannot subtract {$other->wei} wei from {$this->wei} wei.");
        }

        return new self(bcsub($this->wei, $other->wei, 0));
    }

    public function equals(self $other): bool
    {
        return bccomp($this->wei, $other->wei, 0) === 0;
    }

    public function gt(self $other): bool
    {
        return bccomp($this->wei, $other->wei, 0) > 0;
    }

    public function gte(self $other): bool
    {
        return bccomp($this->wei, $other->wei, 0) >= 0;
    }

    public function lt(self $other): bool
    {
        return bccomp($this->wei, $other->wei, 0) < 0;
    }

    public function isZero(): bool
    {
        return $this->wei === '0';
    }

    public function isPositive(): bool
    {
        return bccomp($this->wei, '0', 0) > 0;
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Ledger\ValueObjects;

use InvalidArgumentException;

/**
 * Immutable 2-decimal NGN kobo amount backed strictly by bcmath integers.
 */
final readonly class KoboAmount
{
    public const int DECIMALS = 2;

    private string $kobo;

    private function __construct(string $kobo)
    {
        if (! preg_match('/^\d+$/', $kobo)) {
            throw new InvalidArgumentException("Kobo amount must be a non-negative integer string, got: {$kobo}");
        }

        $normalized = ltrim($kobo, '0');
        $this->kobo = $normalized === '' ? '0' : $normalized;
    }

    public static function fromKobo(string|int $kobo): self
    {
        return new self((string) $kobo);
    }

    public static function fromNairaString(string $amount): self
    {
        $trimmed = trim($amount);
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $trimmed)) {
            throw new InvalidArgumentException("Invalid NGN decimal string (max 2 decimals): {$amount}");
        }

        [$whole, $frac] = array_pad(explode('.', $trimmed, 2), 2, '');

        return new self($whole.str_pad($frac, self::DECIMALS, '0', STR_PAD_RIGHT));
    }

    public function toKobo(): string
    {
        return $this->kobo;
    }

    public function toNairaString(): string
    {
        $padded = str_pad($this->kobo, self::DECIMALS + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -self::DECIMALS);
        $frac = substr($padded, -self::DECIMALS);

        return "{$whole}.{$frac}";
    }

    public function add(self $other): self
    {
        return new self(bcadd($this->kobo, $other->kobo, 0));
    }

    public function sub(self $other): self
    {
        if (bccomp($this->kobo, $other->kobo, 0) < 0) {
            throw new InvalidArgumentException("Cannot subtract {$other->kobo} kobo from {$this->kobo} kobo.");
        }

        return new self(bcsub($this->kobo, $other->kobo, 0));
    }
}

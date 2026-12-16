<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Services;

use App\Domains\IdentityAccess\Models\UserProfile;

class KycNameMatcher
{
    /**
     * Evaluate Nigerian bank account name against verified KYC UserProfile legal name.
     *
     * @return array{matched: bool, score: int}
     */
    public function evaluate(UserProfile $profile, string $bankAccountName): array
    {
        $first = $this->normalizeToken($profile->first_name);
        $last = $this->normalizeToken($profile->last_name);
        $middle = $profile->middle_name ? $this->normalizeToken($profile->middle_name) : null;

        $bankTokens = $this->tokenize($bankAccountName);
        if ($first === '' || $last === '' || $bankTokens === []) {
            return ['matched' => false, 'score' => 0];
        }

        $hasFirst = in_array($first, $bankTokens, true);
        $hasLast = in_array($last, $bankTokens, true);
        $hasMiddle = $middle !== null && $middle !== '' && in_array($middle, $bankTokens, true);

        if ($hasFirst && $hasLast) {
            return ['matched' => true, 'score' => $hasMiddle ? 100 : 90];
        }

        $matchedCount = ($hasFirst ? 1 : 0) + ($hasLast ? 1 : 0) + ($hasMiddle ? 1 : 0);
        $score = (int) round(($matchedCount / ($middle ? 3 : 2)) * 100);

        return ['matched' => false, 'score' => $score];
    }

    /**
     * @return array<int, string>
     */
    private function tokenize(string $name): array
    {
        $clean = preg_replace('/[^a-z\s]/', ' ', strtolower($name)) ?? '';
        $parts = preg_split('/\s+/', trim($clean)) ?: [];

        return array_values(array_filter($parts, static fn (string $t): bool => $t !== ''));
    }

    private function normalizeToken(string $token): string
    {
        return preg_replace('/[^a-z]/', '', strtolower(trim($token))) ?? '';
    }
}

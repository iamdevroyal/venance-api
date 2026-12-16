<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Contracts;

use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\Swaps\Models\SwapExecution;
use App\Domains\Swaps\Models\SwapQuote;
use Illuminate\Http\Request;

interface LiquidityProviderInterface
{
    public function getActiveSourceForAsset(string $assetCode): LiquiditySource;

    public function reserve(LiquiditySource $source, string $amountBaseUnits): void;

    public function releaseReservation(LiquiditySource $source, string $amountBaseUnits): void;

    public function consumeReservationAndCreditInput(
        LiquiditySource $outputSource,
        LiquiditySource $inputSource,
        string $reservedOutputBaseUnits,
        string $receivedInputBaseUnits,
    ): void;

    public function adjustInventory(
        LiquiditySource $source,
        string $operation,
        string $amountBaseUnits,
        ?int $indicativeRateKoboPerVery,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): LiquiditySource;

    /**
     * @return array<string, mixed>
     */
    public function reconcileInventory(): array;

    public function buildSettlementReference(SwapQuote $quote, ?SwapExecution $execution = null): string;
}

<?php

declare(strict_types=1);

namespace App\Domains\MarketData\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\MarketData\Models\MarketPriceSnapshot;
use App\Domains\MarketData\Models\MarketTrade;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Swaps\Models\SwapExecution;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class MarketDataService
{
    public const int CACHE_TTL_SECONDS = 15;

    public function __construct(
        private readonly AdminAuditService $audit,
        private readonly PriceOracleService $oracle,
    ) {
    }

    /**
     * Read cached indicator snapshot without writing DB rows on public GET traffic.
     *
     * @return array<string, mixed>
     */
    public function getCachedIndicators(string $window = '24h'): array
    {
        $normalizedWindow = $window === '7d' ? '7d' : '24h';
        $globalRef = $this->oracle->getGlobalReference(true);

        $snapshotData = Cache::remember("market:indicators:{$normalizedWindow}", self::CACHE_TTL_SECONDS, function () use ($normalizedWindow): array {
            $latest = MarketPriceSnapshot::query()
                ->where('window_label', $normalizedWindow)
                ->orderByDesc('calculated_at')
                ->orderByDesc('id')
                ->first();

            if ($latest !== null && $latest->calculated_at?->gt(now()->subMinutes(5))) {
                return $this->formatSnapshot($latest);
            }

            return $this->formatSnapshot($this->calculateSnapshot($normalizedWindow));
        });

        return array_merge($snapshotData, ['global_reference' => $globalRef]);
    }

    public function invalidateAndRefresh(): void
    {
        $this->oracle->refreshOracleFeeds();
        Cache::forget('market:indicators:24h');
        Cache::forget('market:indicators:7d');
        $this->calculateSnapshot('24h');
        $this->calculateSnapshot('7d');
    }

    public function calculateSnapshot(string $window = '24h'): MarketPriceSnapshot
    {
        $since = $window === '7d' ? now()->subDays(7) : now()->subHours(24);

        $trades = MarketTrade::query()
            ->where('is_valid_for_index', true)
            ->where('executed_at', '>=', $since)
            ->orderByDesc('executed_at')
            ->get();

        $trades = $this->excludeWashTrades($trades);

        $observations = $trades->map(fn (MarketTrade $trade): array => [
            'source' => 'market_trade',
            'market_trade' => $trade,
            'price_kobo_per_very' => (int) $trade->price_kobo_per_very,
            'volume_wei' => $this->normalizeInt((string) $trade->volume_wei),
            'executed_at' => $trade->executed_at,
        ]);

        if (Schema::hasTable('swap_executions')) {
            $swaps = SwapExecution::query()
                ->with('quote')
                ->where('status', 'completed')
                ->where('completed_at', '>=', $since)
                ->orderByDesc('completed_at')
                ->get();

            foreach ($swaps as $swap) {
                $quote = $swap->quote;
                if ($quote === null) {
                    continue;
                }

                $veryWei = $quote->from_asset === 'VERY'
                    ? $this->normalizeInt((string) $quote->input_amount_base_units)
                    : $this->normalizeInt((string) $quote->net_output_base_units);

                if (bccomp($veryWei, '0', 0) <= 0) {
                    continue;
                }

                $observations->push([
                    'source' => 'swap_execution',
                    'market_trade' => null,
                    'price_kobo_per_very' => (int) $quote->rate_kobo_per_very,
                    'volume_wei' => $veryWei,
                    'executed_at' => $swap->completed_at ?? $swap->created_at,
                ]);
            }
        }

        $observations = $observations
            ->sortByDesc(static fn (array $obs): int => $obs['executed_at']?->getTimestamp() ?? 0)
            ->values();

        $observations = $this->excludeOutliers($observations);

        $bestBuy = P2PAdvertisement::query()
            ->where('status', 'active')
            ->where('side', AdSide::Buy->value)
            ->max('price_kobo_per_very');

        $bestSell = P2PAdvertisement::query()
            ->where('status', 'active')
            ->where('side', AdSide::Sell->value)
            ->min('price_kobo_per_very');

        $spread = ($bestBuy !== null && $bestSell !== null)
            ? max(0, (int) $bestSell - (int) $bestBuy)
            : null;

        $count = $observations->count();
        if ($count === 0) {
            return MarketPriceSnapshot::query()->create([
                'asset_code' => 'VERY',
                'fiat_currency' => 'NGN',
                'window_label' => $window,
                'latest_price_kobo' => null,
                'median_price_kobo' => null,
                'vwap_price_kobo' => null,
                'best_buy_kobo' => $bestBuy !== null ? (int) $bestBuy : null,
                'best_sell_kobo' => $bestSell !== null ? (int) $bestSell : null,
                'spread_kobo' => $spread,
                'trade_count' => 0,
                'total_volume_wei' => '0',
                'confidence_level' => 'insufficient',
                'calculated_at' => now(),
            ]);
        }

        $latest = (int) $observations->first()['price_kobo_per_very'];
        $prices = $observations->pluck('price_kobo_per_very')->map(static fn ($v): int => (int) $v)->sort()->values();
        $median = $this->computeMedian($prices);

        $weightedSum = '0';
        $totalWei = '0';
        foreach ($observations as $obs) {
            $vol = $this->normalizeInt((string) $obs['volume_wei']);
            $weightedSum = bcadd($weightedSum, bcmul((string) $obs['price_kobo_per_very'], $vol, 0), 0);
            $totalWei = bcadd($totalWei, $vol, 0);
        }

        $vwap = bccomp($totalWei, '0', 0) > 0
            ? (int) bcdiv($weightedSum, $totalWei, 0)
            : $latest;

        $confidence = match (true) {
            $count < 3 => 'insufficient',
            $count < 10 => 'low',
            default => 'normal',
        };

        return MarketPriceSnapshot::query()->create([
            'asset_code' => 'VERY',
            'fiat_currency' => 'NGN',
            'window_label' => $window,
            'latest_price_kobo' => $latest,
            'median_price_kobo' => $median,
            'vwap_price_kobo' => $vwap,
            'best_buy_kobo' => $bestBuy !== null ? (int) $bestBuy : null,
            'best_sell_kobo' => $bestSell !== null ? (int) $bestSell : null,
            'spread_kobo' => $spread,
            'trade_count' => $count,
            'total_volume_wei' => $totalWei,
            'confidence_level' => $confidence,
            'calculated_at' => now(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getHistoricalSnapshots(string $window = '24h', int $limit = 48): array
    {
        $limit = max(1, min(168, $limit));

        $rows = MarketPriceSnapshot::query()
            ->where('window_label', $window)
            ->orderByDesc('calculated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            $rows = collect([$this->calculateSnapshot($window)]);
        }

        return $rows
            ->reverse()
            ->values()
            ->map(fn (MarketPriceSnapshot $snapshot): array => $this->formatSnapshot($snapshot))
            ->all();
    }

    public function invalidateTrade(
        MarketTrade $trade,
        StaffUser $staff,
        string $reason,
        ?Request $request = null,
    ): MarketTrade {
        $before = ['is_valid_for_index' => (bool) $trade->is_valid_for_index];

        $trade->is_valid_for_index = false;
        $trade->save();

        $this->audit->record(
            actorType: StaffUser::class,
            actorId: (int) $staff->id,
            action: 'market_trade.invalidated',
            targetType: MarketTrade::class,
            targetId: $trade->id,
            reason: $reason,
            beforeState: $before,
            afterState: ['is_valid_for_index' => false],
            request: $request,
        );

        $this->invalidateAndRefresh();

        return $trade->fresh();
    }

    /**
     * @param  Collection<int, MarketTrade>  $trades
     * @return Collection<int, MarketTrade>
     */
    private function excludeWashTrades(Collection $trades): Collection
    {
        $orderIds = $trades->pluck('order_id')->filter()->unique()->values();
        if ($orderIds->isEmpty()) {
            return $trades;
        }

        $orders = P2POrder::query()
            ->whereIn('id', $orderIds)
            ->get(['id', 'very_seller_id', 'very_buyer_id'])
            ->keyBy('id');

        /** @var array<string, list<array{trade: MarketTrade, direction: string, ts: int}>> $pairBuckets */
        $pairBuckets = [];
        foreach ($trades as $trade) {
            if ($trade->order_id === null || ! $orders->has($trade->order_id)) {
                continue;
            }

            $order = $orders->get($trade->order_id);
            $sellerId = (int) $order->very_seller_id;
            $buyerId = (int) $order->very_buyer_id;
            $pairKey = min($sellerId, $buyerId).':'.max($sellerId, $buyerId);
            $pairBuckets[$pairKey][] = [
                'trade' => $trade,
                'direction' => $sellerId.'->'.$buyerId,
                'ts' => $trade->executed_at?->getTimestamp() ?? 0,
            ];
        }

        $flaggedIds = [];
        foreach ($pairBuckets as $pairKey => $items) {
            if (count($items) < 2) {
                continue;
            }

            usort($items, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

            $count = count($items);
            for ($i = 0; $i < $count; $i++) {
                $windowItems = [$items[$i]];
                $directions = [$items[$i]['direction'] => true];

                for ($j = $i + 1; $j < $count; $j++) {
                    if (($items[$j]['ts'] - $items[$i]['ts']) <= 3600) {
                        $windowItems[] = $items[$j];
                        $directions[$items[$j]['direction']] = true;
                    }
                }

                $isCircular = count($directions) > 1 && count($windowItems) >= 2;
                $isHighFrequencySamePair = count($windowItems) >= 6;

                if ($isCircular || $isHighFrequencySamePair) {
                    foreach ($windowItems as $entry) {
                        $flaggedIds[$entry['trade']->id] = $entry['trade'];
                    }
                }
            }
        }

        if ($flaggedIds === []) {
            return $trades;
        }

        foreach ($flaggedIds as $flaggedTrade) {
            if ($flaggedTrade->is_valid_for_index) {
                $flaggedTrade->is_valid_for_index = false;
                $flaggedTrade->save();
            }

            RiskAlert::query()->firstOrCreate(
                [
                    'order_id' => $flaggedTrade->order_id,
                    'alert_type' => 'wash_trade_suspected',
                ],
                [
                    'user_id' => $orders->get($flaggedTrade->order_id)?->very_seller_id,
                    'severity' => 'high',
                    'status' => 'open',
                    'details' => [
                        'market_trade_id' => $flaggedTrade->id,
                        'price_kobo_per_very' => (int) $flaggedTrade->price_kobo_per_very,
                        'reason' => 'Circular or high-frequency repeated counterparty trades within 1 hour.',
                    ],
                ],
            );
        }

        return $trades->reject(static fn (MarketTrade $t): bool => isset($flaggedIds[$t->id]))->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $observations
     * @return Collection<int, array<string, mixed>>
     */
    private function excludeOutliers(Collection $observations): Collection
    {
        if ($observations->isEmpty()) {
            return $observations;
        }

        $maxDeviationBps = $this->getMaxDeviationBps();
        $median = 0;

        if ($observations->count() >= 5) {
            $prices = $observations->pluck('price_kobo_per_very')->map(static fn ($v): int => (int) $v)->sort()->values();
            $median = $this->computeMedian($prices);
        } else {
            $globalRef = $this->oracle->getGlobalReference(false);
            if (($globalRef['band_mode'] ?? 'collar') === 'off') {
                return $observations;
            }
            $median = (int) ($globalRef['reference_kobo_per_very'] ?? 0);
            $maxDeviationBps = max($maxDeviationBps, (int) ($globalRef['collar_bps'] ?? 3500));
        }

        if ($median <= 0) {
            return $observations;
        }

        return $observations->filter(function (array $obs) use ($median, $maxDeviationBps): bool {
            $price = (int) $obs['price_kobo_per_very'];
            $deviationBps = (int) round((abs($price - $median) / $median) * 10000);

            if ($deviationBps <= $maxDeviationBps) {
                return true;
            }

            /** @var MarketTrade|null $trade */
            $trade = $obs['market_trade'] ?? null;
            if ($trade !== null) {
                $existing = RiskAlert::query()
                    ->where('order_id', $trade->order_id)
                    ->where('alert_type', 'anomalous_price_outlier')
                    ->exists();

                if (! $existing) {
                    RiskAlert::query()->create([
                        'order_id' => $trade->order_id,
                        'alert_type' => 'anomalous_price_outlier',
                        'severity' => 'medium',
                        'status' => 'open',
                        'details' => [
                            'market_trade_id' => $trade->id,
                            'price_kobo_per_very' => $price,
                            'rolling_median_kobo' => $median,
                            'deviation_bps' => $deviationBps,
                            'max_deviation_bps' => $maxDeviationBps,
                        ],
                    ]);
                }
            }

            return false;
        })->values();
    }

    /**
     * @param  Collection<int, int>  $sortedPrices
     */
    private function computeMedian(Collection $sortedPrices): int
    {
        $count = $sortedPrices->count();
        if ($count === 0) {
            return 0;
        }

        $mid = intdiv($count, 2);

        return $count % 2 === 1
            ? $sortedPrices[$mid]
            : intdiv($sortedPrices[$mid - 1] + $sortedPrices[$mid], 2);
    }

    private function getMaxDeviationBps(): int
    {
        $row = SystemSetting::query()->where('key', 'swaps_max_deviation_bps')->first();
        if ($row !== null && is_numeric($row->value)) {
            return max(1, (int) $row->value);
        }

        return max(1, (int) config('venance.swaps.max_deviation_bps', 500));
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSnapshot(MarketPriceSnapshot $snapshot): array
    {
        return [
            'asset' => $snapshot->asset_code,
            'fiat_currency' => $snapshot->fiat_currency,
            'window' => $snapshot->window_label,
            'latest_price_kobo' => $snapshot->latest_price_kobo,
            'median_price_kobo' => $snapshot->median_price_kobo,
            'vwap_price_kobo' => $snapshot->vwap_price_kobo,
            'best_buy_kobo' => $snapshot->best_buy_kobo,
            'best_sell_kobo' => $snapshot->best_sell_kobo,
            'spread_kobo' => $snapshot->spread_kobo,
            'trade_count' => $snapshot->trade_count,
            'total_volume_wei' => $snapshot->total_volume_wei,
            'confidence_level' => $snapshot->confidence_level,
            'warning' => $snapshot->confidence_level !== 'normal'
                ? 'Market data is thin or insufficient; prices are indicative only and not guaranteed.'
                : null,
            'calculated_at' => $snapshot->calculated_at?->toIso8601String(),
        ];
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}

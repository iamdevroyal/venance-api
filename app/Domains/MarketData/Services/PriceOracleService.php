<?php

declare(strict_types=1);

namespace App\Domains\MarketData\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Services\VeryScanClient;
use App\Domains\RiskCompliance\Models\RiskAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PriceOracleService
{
    private const string FX_CACHE_KEY = 'oracle:fx:usd_ngn:v1';

    private const string VERYSCAN_CACHE_KEY = 'oracle:veryscan:stats:v1';

    private const string FX_URL = 'https://open.er-api.com/v6/latest/USD';

    public function __construct(
        private readonly VeryScanClient $veryScan,
    ) {
    }

    /**
     * @return array{usd_ngn_kobo: int, fx_source: string, veryscan_coin_price_micros: ?int}
     */
    public function refreshOracleFeeds(): array
    {
        $manualFx = PlatformSettingsCatalog::int('oracle_manual_usd_ngn_kobo', (int) config('venance.oracle.manual_usd_ngn_kobo', 0));
        $usdNgnKobo = max(10000, PlatformSettingsCatalog::int('oracle_last_usd_ngn_kobo', (int) config('venance.oracle.last_usd_ngn_kobo', 136925)));
        $fxSource = 'cached_fx';

        if ($manualFx > 0) {
            $usdNgnKobo = $manualFx;
            $fxSource = 'admin_manual_fx';
        } elseif (! app()->environment('testing')) {
            $liveFx = $this->fetchOpenErApiUsdNgn();
            if ($liveFx !== null) {
                $usdNgnKobo = $liveFx['kobo'];
                $fxSource = 'open_er_api';
                $this->persistFxCache($liveFx['kobo'], $liveFx['updated_at']);
            }
        }

        $veryscanMicros = null;
        if (SystemSetting::getBool('veryscan_price_sync_enabled', (bool) config('venance.oracle.veryscan_price_sync_enabled', true))
            && ! app()->environment('testing')
        ) {
            $veryscanMicros = $this->fetchVeryScanPriceMicros();
            if ($veryscanMicros !== null) {
                Cache::put(self::VERYSCAN_CACHE_KEY, ['micros' => $veryscanMicros, 'synced_at' => now()->toIso8601String()], 1800);
            }
        }

        return [
            'usd_ngn_kobo' => $usdNgnKobo,
            'fx_source' => $fxSource,
            'veryscan_coin_price_micros' => $veryscanMicros,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getGlobalReference(bool $allowLiveFetch = false): array
    {
        $rawMode = strtolower(trim(PlatformSettingsCatalog::string('p2p_price_band_mode', (string) config('venance.oracle.p2p_price_band_mode', 'collar'))));
        $bandMode = in_array($rawMode, ['fixed_peg', 'off'], true) ? $rawMode : 'collar';
        $collarBps = max(0, min(9500, PlatformSettingsCatalog::int('p2p_price_collar_bps', (int) config('venance.oracle.p2p_price_collar_bps', 3500))));
        $adminUsdMicros = max(1, PlatformSettingsCatalog::int('very_reference_usd_micros', (int) config('venance.oracle.very_reference_usd_micros', 3500)));

        $usdNgnKobo = max(10000, PlatformSettingsCatalog::int('oracle_last_usd_ngn_kobo', (int) config('venance.oracle.last_usd_ngn_kobo', 136925)));
        $fxSource = 'cached_fx';
        $fxUpdatedAt = null;

        $manualFx = PlatformSettingsCatalog::int('oracle_manual_usd_ngn_kobo', (int) config('venance.oracle.manual_usd_ngn_kobo', 0));
        if ($manualFx > 0) {
            $usdNgnKobo = $manualFx;
            $fxSource = 'admin_manual_fx';
        } else {
            $cachedFx = Cache::get(self::FX_CACHE_KEY);
            if (is_array($cachedFx) && is_numeric($cachedFx['kobo'] ?? null) && (int) $cachedFx['kobo'] >= 10000) {
                $usdNgnKobo = (int) $cachedFx['kobo'];
                $fxSource = 'open_er_api';
                $fxUpdatedAt = is_string($cachedFx['updated_at'] ?? null) ? $cachedFx['updated_at'] : null;
            } elseif ($allowLiveFetch && ! app()->environment('testing')) {
                $liveFx = $this->fetchOpenErApiUsdNgn();
                if ($liveFx !== null) {
                    $usdNgnKobo = $liveFx['kobo'];
                    $fxSource = 'open_er_api';
                    $fxUpdatedAt = $liveFx['updated_at'];
                    $this->persistFxCache($liveFx['kobo'], $liveFx['updated_at']);
                }
            }
        }

        $veryUsdMicros = $adminUsdMicros;
        $verySource = 'admin_usd_peg';
        if (SystemSetting::getBool('veryscan_price_sync_enabled', (bool) config('venance.oracle.veryscan_price_sync_enabled', true))) {
            $cachedVs = Cache::get(self::VERYSCAN_CACHE_KEY);
            $candidate = is_array($cachedVs) && is_numeric($cachedVs['micros'] ?? null) ? (int) $cachedVs['micros'] : null;
            if ($candidate !== null && $this->isWithinSanityGuard($candidate, $adminUsdMicros)) {
                $veryUsdMicros = $candidate;
                $verySource = 'veryscan_live';
            }
        }

        $referenceKobo = max(1, (int) bcdiv(bcmul((string) $veryUsdMicros, (string) $usdNgnKobo, 0), '1000000', 0));

        $minAllowedKobo = null;
        $maxAllowedKobo = null;
        if ($bandMode === 'fixed_peg') {
            $minAllowedKobo = $referenceKobo;
            $maxAllowedKobo = $referenceKobo;
        } elseif ($bandMode === 'collar') {
            $minAllowedKobo = max(1, (int) bcdiv(bcmul((string) $referenceKobo, (string) (10000 - $collarBps), 0), '10000', 0));
            $maxAllowedKobo = max($minAllowedKobo, (int) bcdiv(bcmul((string) $referenceKobo, (string) (10000 + $collarBps), 0), '10000', 0));
        }

        return [
            'very_usd_micros' => $veryUsdMicros,
            'usd_ngn_kobo' => $usdNgnKobo,
            'reference_kobo_per_very' => $referenceKobo,
            'band_mode' => $bandMode,
            'collar_bps' => $collarBps,
            'min_allowed_kobo' => $minAllowedKobo,
            'max_allowed_kobo' => $maxAllowedKobo,
            'very_source' => $verySource,
            'fx_source' => $fxSource,
            'fx_updated_at' => $fxUpdatedAt,
        ];
    }

    private function isWithinSanityGuard(int $candidateMicros, int $anchorMicros): bool
    {
        if ($anchorMicros <= 0 || $candidateMicros <= 0) {
            return false;
        }

        return $candidateMicros <= $anchorMicros * 3 && ($candidateMicros * 3) >= $anchorMicros;
    }

    /**
     * @return array{kobo: int, updated_at: string}|null
     */
    private function fetchOpenErApiUsdNgn(): ?array
    {
        try {
            $response = Http::acceptJson()->timeout(5)->get(self::FX_URL);
            if (! $response->successful()) {
                return null;
            }
            $data = $response->json();
            if (! is_array($data) || ($data['result'] ?? null) !== 'success') {
                return null;
            }
            $ngnKobo = $this->parseScaledDecimal($data['rates']['NGN'] ?? null, 2);
            if ($ngnKobo === null || $ngnKobo < 10000 || $ngnKobo > 100000000) {
                return null;
            }

            return [
                'kobo' => $ngnKobo,
                'updated_at' => is_string($data['time_last_update_utc'] ?? null)
                    ? $data['time_last_update_utc']
                    : now()->toIso8601String(),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function fetchVeryScanPriceMicros(): ?int
    {
        try {
            $stats = $this->veryScan->getNetworkStats();
            if (! is_array($stats)) {
                return null;
            }
            $micros = $this->parseScaledDecimal($stats['coin_price'] ?? null, 6);
            if ($micros === null) {
                return null;
            }
            $anchorMicros = max(1, PlatformSettingsCatalog::int('very_reference_usd_micros', (int) config('venance.oracle.very_reference_usd_micros', 3500)));
            if (! $this->isWithinSanityGuard($micros, $anchorMicros)) {
                RiskAlert::query()->create([
                    'alert_type' => 'oracle_price_jump_detected',
                    'severity' => 'high',
                    'status' => 'open',
                    'details' => [
                        'veryscan_coin_price_micros' => $micros,
                        'admin_anchor_micros' => $anchorMicros,
                        'reason' => 'VeryScan coin_price jumped >3x outside safety band; holding prior reference.',
                    ],
                ]);

                return null;
            }

            return $micros;
        } catch (\Throwable) {
            return null;
        }
    }

    private function persistFxCache(int $kobo, string $updatedAt): void
    {
        Cache::put(self::FX_CACHE_KEY, ['kobo' => $kobo, 'updated_at' => $updatedAt], 1800);
        SystemSetting::query()->updateOrCreate(
            ['key' => 'oracle_last_usd_ngn_kobo'],
            ['value' => (string) $kobo, 'value_type' => 'integer'],
        );
    }

    private function parseScaledDecimal(mixed $raw, int $scaleDigits): ?int
    {
        $s = trim((string) ($raw ?? ''));
        if ($s === '' || ! preg_match('/^\d+(?:\.\d+)?$/', $s)) {
            return null;
        }
        [$whole, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $padded = str_pad(substr($frac, 0, $scaleDigits), $scaleDigits, '0', STR_PAD_RIGHT);
        $scale = bcpow('10', (string) $scaleDigits, 0);
        $val = bcadd(bcmul($whole, $scale, 0), $padded, 0);

        return bccomp($val, '0', 0) > 0 ? (int) $val : null;
    }
}

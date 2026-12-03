<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lector estrictamente de solo lectura para caché (DatabaseStore), TC SYSCOM y reglas fiscales por cuenta.
 *
 * Nunca invoca Cache::get() para evitar el DELETE automático de entradas caducadas en DatabaseStore
 * dentro de transacciones READ ONLY, ni renueva tokens OAuth.
 */
class SyscomReadOnlyStateReader
{
    /**
     * @return array{store: string, driver: string, connection: ?string, table: string, prefix: string}
     */
    public function resolveCacheStoreMeta(): array
    {
        $storeName = (string) config('cache.default', 'database');
        $storeCfg = (array) config("cache.stores.{$storeName}", []);
        $driver = (string) ($storeCfg['driver'] ?? '');

        if ($driver === 'failover') {
            foreach ((array) ($storeCfg['stores'] ?? []) as $subName) {
                $subCfg = (array) config("cache.stores.{$subName}", []);
                if (($subCfg['driver'] ?? '') === 'database') {
                    $storeName = (string) $subName;
                    $storeCfg = $subCfg;
                    $driver = 'database';
                    break;
                }
            }
        }

        return [
            'store' => $storeName,
            'driver' => $driver,
            'connection' => $storeCfg['connection'] ?? null,
            'table' => (string) ($storeCfg['table'] ?? 'cache'),
            'prefix' => (string) ($storeCfg['prefix'] ?? config('cache.prefix', '')),
        ];
    }

    /**
     * Lee una entrada de caché mediante SELECT directo sin borrar entradas caducadas.
     *
     * @return array{found: bool, status: string, value: mixed}
     */
    public function readCacheEntry(string $key, ?int $nowTimestamp = null): array
    {
        $meta = $this->resolveCacheStoreMeta();
        if ($meta['driver'] !== 'database') {
            return [
                'found' => false,
                'status' => 'unsupported_driver_' . $meta['driver'],
                'value' => null,
            ];
        }

        /** @var ConnectionInterface $conn */
        $conn = $meta['connection'] ? DB::connection($meta['connection']) : DB::connection();

        if (! Schema::connection($meta['connection'] ?: null)->hasTable($meta['table'])) {
            return ['found' => false, 'status' => 'table_missing', 'value' => null];
        }

        $row = $conn->table($meta['table'])
            ->select(['value', 'expiration'])
            ->where('key', $meta['prefix'] . $key)
            ->first();

        if (! $row) {
            return ['found' => false, 'status' => 'miss', 'value' => null];
        }

        $now = $nowTimestamp ?? time();
        if ((int) $row->expiration <= $now) {
            return ['found' => false, 'status' => 'expired', 'value' => null];
        }

        $rawVal = (string) $row->value;
        if (
            ($conn instanceof PostgresConnection || $conn instanceof SQLiteConnection)
            && ! str_contains($rawVal, ':')
            && ! str_contains($rawVal, ';')
        ) {
            $decoded = base64_decode($rawVal, true);
            if ($decoded !== false) {
                $rawVal = $decoded;
            }
        }

        $val = @unserialize($rawVal, ['allowed_classes' => false]);
        if ($val === false && $rawVal !== 'b:0;') {
            return ['found' => false, 'status' => 'unserialize_error', 'value' => null];
        }

        return ['found' => true, 'status' => 'hit', 'value' => $val];
    }

    /**
     * Obtiene el tipo de cambio SYSCOM vigente desde caché (sin llamadas OAuth ni escrituras).
     *
     * @return array{valid: bool, value: float, source: string, status: string, cache_key: string}
     */
    public function readValidTipoCambio(?int $nowTimestamp = null): array
    {
        $kind = trim((string) config('syscom.tc_kind', 'preferencial')) ?: 'preferencial';
        $cacheKey = "syscom.tc.{$kind}";
        $fallback = (float) config('syscom.tc_fallback', 17.5);
        if ($fallback <= 0.0) {
            $fallback = 17.5;
        }

        $res = $this->readCacheEntry($cacheKey, $nowTimestamp);
        $valid = $res['found'] && is_numeric($res['value']) && (float) $res['value'] > 0.0;

        return [
            'valid' => $valid,
            'value' => $valid ? (float) $res['value'] : $fallback,
            'source' => $valid ? 'cache' : 'fallback_WARN',
            'status' => $res['status'],
            'cache_key' => $cacheKey,
        ];
    }

    /**
     * Obtiene la regla fiscal verificada para una cuenta ML (sin asumir tasas universales).
     *
     * @return array{
     *   available: bool,
     *   source: string,
     *   vat_included_rate: ?float,
     *   vat_withholding_rate: ?float,
     *   income_tax_withholding_rate: ?float
     * }
     */
    public function readAccountTaxRule(int $meliAccountId, ?int $nowTimestamp = null): array
    {
        if ($meliAccountId <= 0) {
            return $this->missingTaxRule();
        }

        $histRes = $this->readCacheEntry("meli-price-manager:tax-rule:{$meliAccountId}", $nowTimestamp);
        if ($histRes['found'] && is_array($histRes['value'])) {
            $hist = $histRes['value'];
            if (
                ($hist['available'] ?? false) === true
                && ($hist['confidence'] ?? null) === 'high'
                && $this->areTaxRatesValid(
                    $hist['vat_included_rate'] ?? null,
                    $hist['vat_withholding_rate'] ?? null,
                    $hist['income_tax_withholding_rate'] ?? null
                )
            ) {
                return [
                    'available' => true,
                    'source' => 'historical_account_tax_rule',
                    'vat_included_rate' => (float) $hist['vat_included_rate'],
                    'vat_withholding_rate' => (float) $hist['vat_withholding_rate'],
                    'income_tax_withholding_rate' => (float) $hist['income_tax_withholding_rate'],
                ];
            }
        }

        if (Schema::hasTable('meli_account_tax_profiles')) {
            $profile = DB::table('meli_account_tax_profiles')
                ->where('meli_account_id', $meliAccountId)
                ->first();

            if ($profile && (bool) $profile->enabled) {
                $effectiveFrom = $profile->effective_from ? strtotime((string) $profile->effective_from) : null;
                $now = $nowTimestamp ?? time();
                if ($effectiveFrom === null || $effectiveFrom <= $now) {
                    if ($this->areTaxRatesValid(
                        $profile->vat_included_rate,
                        $profile->vat_withholding_rate,
                        $profile->income_tax_withholding_rate
                    )) {
                        return [
                            'available' => true,
                            'source' => 'account_tax_profile',
                            'vat_included_rate' => (float) $profile->vat_included_rate,
                            'vat_withholding_rate' => (float) $profile->vat_withholding_rate,
                            'income_tax_withholding_rate' => (float) $profile->income_tax_withholding_rate,
                        ];
                    }
                }
            }
        }

        return $this->missingTaxRule();
    }

    public function areTaxRatesValid(mixed $vatIncluded, mixed $vatWithholding, mixed $isrWithholding): bool
    {
        if (! is_numeric($vatIncluded) || ! is_numeric($vatWithholding) || ! is_numeric($isrWithholding)) {
            return false;
        }
        $vi = (float) $vatIncluded;
        $vw = (float) $vatWithholding;
        $iw = (float) $isrWithholding;

        if (! is_finite($vi) || ! is_finite($vw) || ! is_finite($iw)) {
            return false;
        }
        if ($vi < 0.0 || $vi > 50.0 || $vw < 0.0 || $vw > 50.0 || $iw < 0.0 || $iw > 50.0) {
            return false;
        }
        $effective = (($vw + $iw) / 100.0) / (1.0 + ($vi / 100.0));

        return $effective >= 0.0 && $effective < 1.0;
    }

    /**
     * @return array{available: false, source: string, vat_included_rate: null, vat_withholding_rate: null, income_tax_withholding_rate: null}
     */
    private function missingTaxRule(): array
    {
        return [
            'available' => false,
            'source' => 'missing',
            'vat_included_rate' => null,
            'vat_withholding_rate' => null,
            'income_tax_withholding_rate' => null,
        ];
    }
}

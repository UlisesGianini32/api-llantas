<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Transición controlada de precio y free_shipping + rollback individual por publicación.
 *
 * - Operación estrictamente protegida por feature flags (desactivados por defecto).
 * - Lock de concurrencia por (meli_account_id, mlm) para evitar colisiones con reintentos/sync.
 * - Respaldo previo inmutable del estado real de ML antes de modificar.
 * - Actualización conjunta de price + shipping.free_shipping cuando cruza umbral, seguida de
 *   verificación GET /items/{mlm} del estado real.
 * - Rollback automático inmediato ante respuesta parcial o inconsistente (ej. bajó precio < 299
 *   pero dejó free_shipping = true).
 */
class SyscomMeliPriceTransitionService
{
    private const API_BASE_URL = 'https://api.mercadolibre.com';

    public function __construct(
        private readonly SyscomTieredProfitConfig $config,
    ) {}

    /**
     * Aplica transición segura bajo feature flags. Si no existe transición segura, excluye la publicación.
     *
     * @return array{
     *   status: string,
     *   reason: string,
     *   backup: ?array<string, mixed>,
     *   verified_state: ?array<string, mixed>,
     *   rolled_back: bool
     * }
     */
    public function applyTransition(
        int $meliAccountId,
        string $accessToken,
        string $mlm,
        float $targetPrice,
        bool $targetFreeShipping
    ): array {
        if (! $this->config->isTieredProfitEnabled()) {
            return $this->outcome('BLOCKED', 'feature_flag_tiered_profit_disabled', null, null, false);
        }

        $threshold = $this->config->freeShippingThresholdMxn();
        if (! $targetFreeShipping && ! $this->config->isBuyerShippingUnderThresholdAllowed()) {
            return $this->outcome('BLOCKED', 'feature_flag_buyer_shipping_disabled', null, null, false);
        }
        if (! $targetFreeShipping && $targetPrice >= $threshold) {
            return $this->outcome('EXCLUDED', 'cannot_disable_free_shipping_at_or_above_threshold', null, null, false);
        }

        $lockKey = sprintf('syscom:price-transition:%d:%s', $meliAccountId, trim($mlm));
        $lock = Cache::lock($lockKey, $this->config->transitionLockSeconds());

        if (! $lock->get()) {
            return $this->outcome('LOCKED_CONCURRENT', 'transition_lock_already_held', null, null, false);
        }

        try {
            // 1) Lectura previa del estado real en ML y creación de respaldo individual
            $before = $this->fetchItemState($accessToken, $mlm);
            if (! $before['ok']) {
                return $this->outcome('EXCLUDED', 'pre_check_get_failed_' . $before['status'], null, null, false);
            }

            $origStatus = strtolower((string) ($before['item']['status'] ?? ''));
            if (! in_array($origStatus, ['active', 'paused'], true)) {
                return $this->outcome('EXCLUDED', 'item_status_not_updatable_' . $origStatus, null, null, false);
            }

            $backup = [
                'meli_account_id' => $meliAccountId,
                'mlm' => trim($mlm),
                'original_price' => round((float) ($before['item']['price'] ?? 0.0), 2),
                'original_free_shipping' => (bool) data_get($before['item'], 'shipping.free_shipping', true),
                'original_shipping_mode' => (string) data_get($before['item'], 'shipping.mode', ''),
                'original_logistic_type' => (string) data_get($before['item'], 'shipping.logistic_type', ''),
                'original_status' => $origStatus,
                'captured_at' => gmdate('c'),
            ];

            if ($backup['original_price'] <= 0.0) {
                return $this->outcome('EXCLUDED', 'invalid_original_price', $backup, null, false);
            }

            // 2) Construir payload conjunto cuando cambia free_shipping
            $payload = ['price' => round($targetPrice, 2)];
            $shippingChanged = ($backup['original_free_shipping'] !== $targetFreeShipping);
            if ($shippingChanged) {
                $payload['shipping'] = ['free_shipping' => $targetFreeShipping];
            }

            $putResp = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(15)
                ->put(self::API_BASE_URL . '/items/' . rawurlencode(trim($mlm)), $payload);

            if (! $putResp->successful()) {
                return $this->outcome('EXCLUDED', 'put_rejected_http_' . $putResp->status(), $backup, null, false);
            }

            // 3) Verificación posterior obligatoria del estado real en Mercado Libre
            $after = $this->fetchItemState($accessToken, $mlm);
            if (! $after['ok']) {
                $rb = $this->rollback($accessToken, $backup);

                return $this->outcome(
                    'ROLLED_BACK',
                    'post_verify_get_failed_' . $after['status'],
                    $backup,
                    null,
                    $rb['ok']
                );
            }

            $actualPrice = round((float) ($after['item']['price'] ?? 0.0), 2);
            $actualFs = (bool) data_get($after['item'], 'shipping.free_shipping', true);
            $verifiedState = [
                'price' => $actualPrice,
                'free_shipping' => $actualFs,
                'status' => (string) ($after['item']['status'] ?? ''),
            ];

            $priceMatches = abs($actualPrice - round($targetPrice, 2)) <= 0.01;
            $fsMatches = ($actualFs === $targetFreeShipping);

            if (! $priceMatches || ! $fsMatches) {
                // Respuesta parcial o inconsistente (p.ej. bajó precio < 299 pero dejó free_shipping=true) -> rollback inmediato
                $rb = $this->rollback($accessToken, $backup);

                return $this->outcome(
                    'ROLLED_BACK',
                    'inconsistent_post_state_price_or_shipping',
                    $backup,
                    $verifiedState,
                    $rb['ok']
                );
            }

            return $this->outcome('APPLIED_VERIFIED', 'ok', $backup, $verifiedState, false);
        } finally {
            $lock->release();
        }
    }

    /**
     * Rollback individual por publicación a partir del respaldo previo inmutable.
     *
     * @param  array<string, mixed>  $backup
     * @return array{ok: bool, status: int, verified_state: ?array<string, mixed>, reason: string}
     */
    public function rollback(string $accessToken, array $backup): array
    {
        $mlm = trim((string) ($backup['mlm'] ?? ''));
        $origPrice = round((float) ($backup['original_price'] ?? 0.0), 2);
        $origFs = (bool) ($backup['original_free_shipping'] ?? true);

        if ($mlm === '' || $origPrice <= 0.0) {
            return ['ok' => false, 'status' => 0, 'verified_state' => null, 'reason' => 'invalid_backup'];
        }

        $payload = [
            'price' => $origPrice,
            'shipping' => ['free_shipping' => $origFs],
        ];

        $resp = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(15)
            ->put(self::API_BASE_URL . '/items/' . rawurlencode($mlm), $payload);

        if (! $resp->successful()) {
            return ['ok' => false, 'status' => $resp->status(), 'verified_state' => null, 'reason' => 'rollback_put_failed'];
        }

        $after = $this->fetchItemState($accessToken, $mlm);
        if (! $after['ok']) {
            return ['ok' => false, 'status' => $after['status'], 'verified_state' => null, 'reason' => 'rollback_verify_failed'];
        }

        $actualPrice = round((float) ($after['item']['price'] ?? 0.0), 2);
        $actualFs = (bool) data_get($after['item'], 'shipping.free_shipping', true);
        $matches = abs($actualPrice - $origPrice) <= 0.01 && $actualFs === $origFs;

        return [
            'ok' => $matches,
            'status' => $resp->status(),
            'verified_state' => ['price' => $actualPrice, 'free_shipping' => $actualFs],
            'reason' => $matches ? 'rollback_verified' : 'rollback_state_mismatch',
        ];
    }

    /**
     * @return array{ok: bool, status: int, item: array<string, mixed>}
     */
    private function fetchItemState(string $accessToken, string $mlm): array
    {
        $resp = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(15)
            ->get(self::API_BASE_URL . '/items/' . rawurlencode(trim($mlm)));

        return [
            'ok' => $resp->successful() && is_array($resp->json()),
            'status' => $resp->status(),
            'item' => is_array($resp->json()) ? $resp->json() : [],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $backup
     * @param  ?array<string, mixed>  $verifiedState
     * @return array{status: string, reason: string, backup: ?array<string, mixed>, verified_state: ?array<string, mixed>, rolled_back: bool}
     */
    private function outcome(
        string $status,
        string $reason,
        ?array $backup,
        ?array $verifiedState,
        bool $rolledBack
    ): array {
        return [
            'status' => $status,
            'reason' => $reason,
            'backup' => $backup,
            'verified_state' => $verifiedState,
            'rolled_back' => $rolledBack,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use Illuminate\Support\Facades\Cache;

/**
 * Persiste checkpoints acotados de continuidad por cuenta y modo (`recovery` / `today`)
 * cuando una sincronización de Mercado Libre alcanza su presupuesto HTTP, de páginas o duración.
 *
 * Nunca confía únicamente en `offset`; ancla la continuación a una ventana temporal estable
 * `[window_from_utc, resume_to_utc]` con solapamiento y conserva una lista acotada de
 * `failed_order_ids` para reintento en el siguiente ciclo.
 */
class MeliOrderSyncCheckpointStore
{
    private const KEY_PREFIX = 'meli:orders_sync:checkpoint:';

    private const TTL_SECONDS = 86400; // 24 horas

    private const MAX_FAILED_ORDER_IDS = 25;

    private const MAX_CONTINUATION_CYCLES = 12;

    /**
     * @return array{
     *     meli_account_id: int,
     *     mode: string,
     *     business_date: string,
     *     window_from_utc: string,
     *     window_to_utc: string,
     *     resume_to_utc: string,
     *     failed_order_ids: list<string>,
     *     cycles: int,
     *     updated_at: string
     * }|null
     */
    public function get(int $accountId, string $mode): ?array
    {
        if ($accountId <= 0) {
            return null;
        }

        try {
            $value = Cache::get($this->key($accountId, $mode));

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $failedOrderIds
     */
    public function savePending(
        int $accountId,
        string $mode,
        string $businessDate,
        string $windowFromUtc,
        string $windowToUtc,
        string $resumeToUtc,
        array $failedOrderIds = [],
        int $previousCycles = 0
    ): void {
        if ($accountId <= 0) {
            return;
        }

        $cycles = $previousCycles + 1;
        if ($cycles > self::MAX_CONTINUATION_CYCLES) {
            // Evita ciclos infinitos si una ventana nunca logra drenar.
            $this->clear($accountId, $mode);

            return;
        }

        $cleanFailed = array_values(array_slice(
            array_unique(array_filter(array_map(
                static fn (mixed $id): string => trim((string) $id),
                $failedOrderIds
            ), static fn (string $id): bool => $id !== '' && ctype_digit($id))),
            0,
            self::MAX_FAILED_ORDER_IDS
        ));

        $payload = [
            'meli_account_id' => $accountId,
            'mode' => $mode,
            'business_date' => $businessDate,
            'window_from_utc' => $windowFromUtc,
            'window_to_utc' => $windowToUtc,
            'resume_to_utc' => $resumeToUtc,
            'failed_order_ids' => $cleanFailed,
            'cycles' => $cycles,
            'updated_at' => now('UTC')->toIso8601String(),
        ];

        try {
            Cache::put($this->key($accountId, $mode), $payload, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    public function clear(int $accountId, string $mode): void
    {
        if ($accountId <= 0) {
            return;
        }

        try {
            Cache::forget($this->key($accountId, $mode));
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    public function hasPending(int $accountId, string $mode): bool
    {
        return $this->get($accountId, $mode) !== null;
    }

    private function key(int $accountId, string $mode): string
    {
        return self::KEY_PREFIX.$accountId.':'.strtolower(trim($mode));
    }
}

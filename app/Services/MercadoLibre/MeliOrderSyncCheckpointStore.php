<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Persiste checkpoints acotados de continuidad por cuenta y modo (`recovery` / `today`)
 * cuando una sincronización de Mercado Libre alcanza su presupuesto HTTP, de páginas o duración.
 *
 * Garantías (R4.4.1 — P1-02):
 * - Nunca elimina automáticamente un checkpoint con progreso pendiente (ni siquiera tras 12 ciclos).
 * - Si detecta estancamiento, registra alerta y aplica backoff temporal preservando el checkpoint.
 * - Conserva el checkpoint durante 72 horas (TTL) y soporta promoción de `today` -> `recovery`
 *   al cambiar el día comercial para no perder órdenes pendientes.
 * - Conserva hasta 100 `failed_order_ids` + `failed_order_overflow_count` para evitar pérdidas silenciosas.
 * - Guarda `processed_ids_at_cursor` para garantizar avance monótono cuando múltiples órdenes
 *   comparten exactamente el mismo timestamp sin bucles infinitos.
 */
class MeliOrderSyncCheckpointStore
{
    private const KEY_PREFIX = 'meli:orders_sync:checkpoint:';

    private const TTL_SECONDS = 259200; // 72 horas

    public const MAX_FAILED_ORDER_IDS = 100;

    private const MAX_CURSOR_IDS = 200;

    public const STAGNATION_CYCLE_THRESHOLD = 12;

    /**
     * @return array{
     *     meli_account_id: int,
     *     mode: string,
     *     business_date: string,
     *     window_from_utc: string,
     *     window_to_utc: string,
     *     resume_to_utc: string,
     *     processed_ids_at_cursor: list<string>,
     *     failed_order_ids: list<string>,
     *     failed_order_overflow_count: int,
     *     cycles: int,
     *     stagnant_cycles: int,
     *     backoff_until: ?string,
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
     * @param  list<string>  $processedIdsAtCursor
     */
    public function savePending(
        int $accountId,
        string $mode,
        string $businessDate,
        string $windowFromUtc,
        string $windowToUtc,
        string $resumeToUtc,
        array $failedOrderIds = [],
        int $previousCycles = 0,
        array $processedIdsAtCursor = [],
        int $previousOverflowCount = 0
    ): void {
        if ($accountId <= 0) {
            return;
        }

        $existing = $this->get($accountId, $mode);
        $cycles = $previousCycles + 1;

        $normalizedFailed = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): string => trim((string) $id),
            $failedOrderIds
        ), static fn (string $id): bool => $id !== '' && ctype_digit($id))));

        $overflowDelta = max(0, count($normalizedFailed) - self::MAX_FAILED_ORDER_IDS);
        $overflowTotal = $previousOverflowCount + $overflowDelta;
        $cleanFailed = array_slice($normalizedFailed, 0, self::MAX_FAILED_ORDER_IDS);

        if ($overflowDelta > 0) {
            Log::channel('meli_orders')->warning('meli:sync-orders overflow en failed_order_ids pendientes', [
                'meli_account_id' => $accountId,
                'mode' => $mode,
                'stored_failed_count' => count($cleanFailed),
                'overflow_total' => $overflowTotal,
            ]);
        }

        $cleanCursorIds = array_values(array_slice(
            array_unique(array_filter(array_map(
                static fn (mixed $id): string => trim((string) $id),
                $processedIdsAtCursor
            ), static fn (string $id): bool => $id !== '' && ctype_digit($id))),
            0,
            self::MAX_CURSOR_IDS
        ));

        $previousResume = is_array($existing) ? (string) ($existing['resume_to_utc'] ?? '') : '';
        $previousCursorCount = is_array($existing) ? count((array) ($existing['processed_ids_at_cursor'] ?? [])) : 0;
        $stagnantCycles = is_array($existing) ? (int) ($existing['stagnant_cycles'] ?? 0) : 0;

        $didNotAdvance = $previousResume !== ''
            && $previousResume === $resumeToUtc
            && count($cleanCursorIds) <= $previousCursorCount;

        if ($didNotAdvance || $cycles >= self::STAGNATION_CYCLE_THRESHOLD) {
            $stagnantCycles++;
        } else {
            $stagnantCycles = 0;
        }

        $backoffUntil = null;
        if ($stagnantCycles > 0) {
            $backoffSeconds = min(3600, 300 * (2 ** min(3, $stagnantCycles - 1)));
            $backoffUntil = CarbonImmutable::now('UTC')->addSeconds($backoffSeconds)->toIso8601String();

            Log::channel('meli_orders')->warning('meli:sync-orders checkpoint estancado o prolongado; se preserva progreso con backoff', [
                'meli_account_id' => $accountId,
                'mode' => $mode,
                'cycles' => $cycles,
                'stagnant_cycles' => $stagnantCycles,
                'resume_to_utc' => $resumeToUtc,
                'backoff_until' => $backoffUntil,
                'failed_count' => count($cleanFailed),
                'failed_overflow' => $overflowTotal,
            ]);
        }

        $payload = [
            'meli_account_id' => $accountId,
            'mode' => $mode,
            'business_date' => $businessDate,
            'window_from_utc' => $windowFromUtc,
            'window_to_utc' => $windowToUtc,
            'resume_to_utc' => $resumeToUtc,
            'processed_ids_at_cursor' => $cleanCursorIds,
            'failed_order_ids' => $cleanFailed,
            'failed_order_overflow_count' => $overflowTotal,
            'cycles' => $cycles,
            'stagnant_cycles' => $stagnantCycles,
            'backoff_until' => $backoffUntil,
            'updated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];

        try {
            Cache::put($this->key($accountId, $mode), $payload, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * Indica si el checkpoint está actualmente en periodo de enfriamiento por estancamiento.
     *
     * @param  array<string, mixed>|null  $checkpoint
     */
    public function isInBackoff(?array $checkpoint, ?CarbonImmutable $now = null): bool
    {
        if (! is_array($checkpoint) || empty($checkpoint['backoff_until'])) {
            return false;
        }

        try {
            $until = CarbonImmutable::parse((string) $checkpoint['backoff_until'], 'UTC');
            $ref = $now ?? CarbonImmutable::now('UTC');

            return $until->greaterThan($ref);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Promueve un checkpoint `today` pendiente al cambiar el día comercial hacia `recovery`
     * para garantizar que ninguna orden pendiente del día anterior se pierda silenciosamente.
     */
    public function promoteTodayToRecovery(int $accountId): void
    {
        $todayCp = $this->get($accountId, 'today');
        if ($todayCp === null) {
            return;
        }

        $recoveryCp = $this->get($accountId, 'recovery');

        if ($recoveryCp === null) {
            $this->savePending(
                accountId: $accountId,
                mode: 'recovery',
                businessDate: (string) ($todayCp['business_date'] ?? MeliBusinessDayWindow::todayBusinessDate()),
                windowFromUtc: (string) $todayCp['window_from_utc'],
                windowToUtc: (string) $todayCp['window_to_utc'],
                resumeToUtc: (string) $todayCp['resume_to_utc'],
                failedOrderIds: (array) ($todayCp['failed_order_ids'] ?? []),
                previousCycles: 0,
                processedIdsAtCursor: (array) ($todayCp['processed_ids_at_cursor'] ?? []),
                previousOverflowCount: (int) ($todayCp['failed_order_overflow_count'] ?? 0),
            );
        } else {
            // Fusionar ventana más amplia y failed_order_ids sin perder ninguno.
            $mergedFrom = CarbonImmutable::parse((string) $recoveryCp['window_from_utc'], 'UTC')
                ->min(CarbonImmutable::parse((string) $todayCp['window_from_utc'], 'UTC'));
            $mergedTo = CarbonImmutable::parse((string) $recoveryCp['window_to_utc'], 'UTC')
                ->max(CarbonImmutable::parse((string) $todayCp['window_to_utc'], 'UTC'));
            $mergedResume = CarbonImmutable::parse((string) $recoveryCp['resume_to_utc'], 'UTC')
                ->max(CarbonImmutable::parse((string) $todayCp['resume_to_utc'], 'UTC'));

            $mergedFailed = array_values(array_unique(array_merge(
                (array) ($recoveryCp['failed_order_ids'] ?? []),
                (array) ($todayCp['failed_order_ids'] ?? [])
            )));

            $this->savePending(
                accountId: $accountId,
                mode: 'recovery',
                businessDate: (string) ($recoveryCp['business_date'] ?? $todayCp['business_date']),
                windowFromUtc: $mergedFrom->toIso8601String(),
                windowToUtc: $mergedTo->toIso8601String(),
                resumeToUtc: $mergedResume->toIso8601String(),
                failedOrderIds: $mergedFailed,
                previousCycles: (int) ($recoveryCp['cycles'] ?? 0),
                processedIdsAtCursor: [],
                previousOverflowCount: (int) ($recoveryCp['failed_order_overflow_count'] ?? 0)
                    + (int) ($todayCp['failed_order_overflow_count'] ?? 0),
            );
        }

        $this->clear($accountId, 'today');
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

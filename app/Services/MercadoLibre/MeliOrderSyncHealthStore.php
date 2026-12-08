<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Almacena telemetría operativa de sincronización de pedidos y webhooks de Mercado Libre
 * en el store de caché configurado (database en producción), sin requerir migraciones SQL.
 *
 * Nunca persiste tokens, credenciales ni información personal de compradores.
 */
class MeliOrderSyncHealthStore
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    private const ACCOUNT_KEY_PREFIX = 'meli:orders_sync:account:';

    private const WEBHOOK_STATS_KEY = 'meli:orders_webhook:stats';

    private const PENDING_SHIPMENTS_KEY = 'meli:pending_shipments:last_run';

    private const TTL_SECONDS = 604800; // 7 días

    /**
     * Registra el resultado de una ejecución de sincronización para una cuenta ML.
     *
     * @param  array{
     *     meli_account_id: int,
     *     meli_user_id?: string|null,
     *     nickname?: string|null,
     *     status: string,
     *     mode?: string,
     *     orders_found?: int,
     *     orders_saved?: int,
     *     orders_skipped?: int,
     *     orders_failed?: int,
     *     items_saved?: int,
     *     http_requests?: int,
     *     duration_ms?: int,
     *     error?: string|null,
     *     occurred_at?: \DateTimeInterface|string|null
     * }  $payload
     */
    public function recordAccountSync(array $payload): void
    {
        $accountId = (int) ($payload['meli_account_id'] ?? 0);
        if ($accountId <= 0) {
            return;
        }

        $now = isset($payload['occurred_at']) && $payload['occurred_at'] !== null
            ? CarbonImmutable::parse($payload['occurred_at'])->setTimezone('UTC')
            : CarbonImmutable::now('UTC');
        $nowIso = $now->toIso8601String();

        $existing = $this->getAccountState($accountId) ?? [];
        $status = in_array($payload['status'] ?? '', [self::STATUS_SUCCESS, self::STATUS_PARTIAL, self::STATUS_FAILED], true)
            ? (string) $payload['status']
            : self::STATUS_FAILED;

        $lastFullSuccessAt = $status === self::STATUS_SUCCESS
            ? $nowIso
            : ($existing['last_full_success_at'] ?? null);

        $lastPartialSuccessAt = $status === self::STATUS_PARTIAL
            ? $nowIso
            : ($existing['last_partial_success_at'] ?? null);

        $error = isset($payload['error']) && is_string($payload['error']) && trim($payload['error']) !== ''
            ? $this->sanitize($payload['error'])
            : ($status === self::STATUS_SUCCESS ? null : ($existing['last_error'] ?? null));

        $state = [
            'meli_account_id' => $accountId,
            'meli_user_id' => isset($payload['meli_user_id']) ? (string) $payload['meli_user_id'] : ($existing['meli_user_id'] ?? null),
            'nickname' => isset($payload['nickname']) ? (string) $payload['nickname'] : ($existing['nickname'] ?? null),
            'status' => $status,
            'mode' => (string) ($payload['mode'] ?? 'sync'),
            'last_attempt_at' => $nowIso,
            'last_full_success_at' => $lastFullSuccessAt,
            'last_partial_success_at' => $lastPartialSuccessAt,
            'orders_found' => max(0, (int) ($payload['orders_found'] ?? 0)),
            'orders_saved' => max(0, (int) ($payload['orders_saved'] ?? 0)),
            'orders_skipped' => max(0, (int) ($payload['orders_skipped'] ?? 0)),
            'orders_failed' => max(0, (int) ($payload['orders_failed'] ?? 0)),
            'items_saved' => max(0, (int) ($payload['items_saved'] ?? 0)),
            'http_requests' => max(0, (int) ($payload['http_requests'] ?? 0)),
            'duration_ms' => max(0, (int) ($payload['duration_ms'] ?? 0)),
            'pending_continuation' => (bool) ($payload['pending_continuation'] ?? false),
            'last_error' => $error,
        ];

        try {
            Cache::put(self::ACCOUNT_KEY_PREFIX.$accountId, $state, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort: nunca interrumpir la sincronización por un fallo transitorio de caché.
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getAccountState(int $accountId): ?array
    {
        if ($accountId <= 0) {
            return null;
        }

        try {
            $value = Cache::get(self::ACCOUNT_KEY_PREFIX.$accountId);

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function forgetAccountState(int $accountId): void
    {
        try {
            Cache::forget(self::ACCOUNT_KEY_PREFIX.$accountId);
        } catch (\Throwable) {
            // noop
        }
    }

    /**
     * Incrementa contadores de telemetría de webhooks prioritarios.
     */
    public function recordWebhookEvent(string $event, ?string $error = null): void
    {
        try {
            $stats = $this->getWebhookStats() ?? [
                'received' => 0,
                'enqueued' => 0,
                'deduplicated' => 0,
                'dropped_backpressure' => 0,
                'processed' => 0,
                'failed' => 0,
                'last_received_at' => null,
                'last_processed_at' => null,
                'last_error' => null,
            ];

            $nowIso = CarbonImmutable::now('UTC')->toIso8601String();

            if (array_key_exists($event, $stats) && is_int($stats[$event])) {
                $stats[$event]++;
            }

            if (in_array($event, ['received', 'enqueued', 'deduplicated', 'dropped_backpressure'], true)) {
                $stats['last_received_at'] = $nowIso;
            }

            if ($event === 'processed') {
                $stats['last_processed_at'] = $nowIso;
                $stats['last_error'] = null;
            }

            if ($error !== null && trim($error) !== '') {
                $stats['last_error'] = $this->sanitize($error);
            }

            Cache::put(self::WEBHOOK_STATS_KEY, $stats, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getWebhookStats(): ?array
    {
        try {
            $value = Cache::get(self::WEBHOOK_STATS_KEY);

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Registra el resumen de la última corrida de `ams:refresh-pending-shipments`.
     *
     * @param  array<string, mixed>  $summary
     */
    public function recordPendingShipmentsRun(array $summary): void
    {
        $state = [
            'status' => (string) ($summary['status'] ?? self::STATUS_FAILED),
            'candidates' => max(0, (int) ($summary['candidates'] ?? 0)),
            'consulted' => max(0, (int) ($summary['consulted'] ?? 0)),
            'updated' => max(0, (int) ($summary['updated'] ?? 0)),
            'transitioned_to_ready_to_print' => max(0, (int) ($summary['transitioned_to_ready_to_print'] ?? 0)),
            'errors' => max(0, (int) ($summary['errors'] ?? 0)),
            'http_requests' => max(0, (int) ($summary['http_requests'] ?? 0)),
            'remaining_pending' => max(0, (int) ($summary['remaining_pending'] ?? 0)),
            'duration_ms' => max(0, (int) ($summary['duration_ms'] ?? 0)),
            'last_run_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];

        try {
            Cache::put(self::PENDING_SHIPMENTS_KEY, $state, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPendingShipmentsState(): ?array
    {
        try {
            $value = Cache::get(self::PENDING_SHIPMENTS_KEY);

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function sanitize(string $message): string
    {
        $sanitized = preg_replace([
            '/Bearer\s+[A-Za-z0-9._~-]+/i',
            '/\b(access_token|refresh_token|client_secret|authorization)\b\s*[=:]\s*[^\s,;]+/i',
            '/\bAPP_USR-[A-Za-z0-9_-]+\b/',
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
        ], [
            'Bearer [REDACTED]',
            '$1=[REDACTED]',
            '[REDACTED]',
            '[EMAIL_REDACTED]',
        ], trim($message)) ?? 'Error sanitizado';

        $sanitized = preg_replace('/\s+/', ' ', $sanitized) ?? $sanitized;

        return Str::limit(trim($sanitized), 200, '...');
    }
}

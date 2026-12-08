<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use Illuminate\Support\Facades\Cache;

/**
 * Mantiene el estado persistente y acotado de rotación para `ams:refresh-pending-shipments`
 * usando claves compuestas `"{meli_account_id}:{shipping_id}"` más cursores keyset por cuenta.
 *
 * Garantías (R4.4.1 — P1-03 & P1-04):
 * - Reserva cuota explícita por corrida para reintentos cuyo backoff venció (`retryDue`),
 *   evitando inanición aunque entren continuamente nuevos candidatos.
 * - Nunca marca como revisado exitosamente un envío cuya consulta falló.
 * - Cursores keyset por cuenta (`account_cursors`) permiten paginación acotada en BD sin cargar
 *   todos los candidatos en RAM y garantizan rotación completa incluso con > 5,000 candidatos.
 * - Al superar 5,000 entradas en caché, desaloja primero las entradas exitosas más antiguas
 *   preservando registros con errores/backoff activos.
 */
class PendingShipmentsRotationStore
{
    public const CACHE_KEY = 'meli:pending_shipments:rotation';

    public const CURSORS_CACHE_KEY = 'meli:pending_shipments:cursors';

    public const MAX_ENTRIES = 5000;

    private const TTL_SECONDS = 604800; // 7 días

    /**
     * @return array<string, array{
     *     last_success_at: ?int,
     *     last_error_at: ?int,
     *     consecutive_errors: int,
     *     backoff_until: ?int
     * }>
     */
    public function all(): array
    {
        try {
            $raw = Cache::get(self::CACHE_KEY, []);

            return is_array($raw) ? $raw : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, int> Mapa account_id => last_min_order_id
     */
    public function getAccountCursors(): array
    {
        try {
            $raw = Cache::get(self::CURSORS_CACHE_KEY, []);

            return is_array($raw) ? $raw : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<int, int>  $cursors
     */
    public function saveAccountCursors(array $cursors): void
    {
        try {
            Cache::put(self::CURSORS_CACHE_KEY, $cursors, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    public static function compositeKey(int $accountId, string $shippingId): string
    {
        return $accountId.':'.trim($shippingId);
    }

    /**
     * @param  array<string, array<string, mixed>>  $state
     */
    public function recordSuccess(array &$state, int $accountId, string $shippingId, ?int $now = null): void
    {
        $ts = $now ?? time();
        $key = self::compositeKey($accountId, $shippingId);

        $state[$key] = [
            'last_success_at' => $ts,
            'last_error_at' => null,
            'consecutive_errors' => 0,
            'backoff_until' => null,
        ];
    }

    /**
     * Registra un fallo SIN modificar `last_success_at` y aplica backoff progresivo (10m, 20m, 40m, máx 60m).
     *
     * @param  array<string, array<string, mixed>>  $state
     */
    public function recordFailure(array &$state, int $accountId, string $shippingId, ?int $now = null): void
    {
        $ts = $now ?? time();
        $key = self::compositeKey($accountId, $shippingId);
        $existing = is_array($state[$key] ?? null) ? $state[$key] : [];

        $errors = ((int) ($existing['consecutive_errors'] ?? 0)) + 1;
        $backoffSeconds = min(3600, 600 * (2 ** min(3, $errors - 1)));

        $state[$key] = [
            'last_success_at' => isset($existing['last_success_at']) ? (int) $existing['last_success_at'] : null,
            'last_error_at' => $ts,
            'consecutive_errors' => $errors,
            'backoff_until' => $ts + $backoffSeconds,
        ];
    }

    /**
     * Persiste el estado respetando MAX_ENTRIES (5,000).
     * Al compactar, preserva primero entradas con errores/backoff activos y desaloja
     * las entradas exitosas más antiguas.
     *
     * @param  array<string, array<string, mixed>>  $state
     */
    public function save(array $state): void
    {
        if (count($state) > self::MAX_ENTRIES) {
            uasort($state, static function (array $a, array $b): int {
                $errA = ((int) ($a['consecutive_errors'] ?? 0)) > 0 ? 1 : 0;
                $errB = ((int) ($b['consecutive_errors'] ?? 0)) > 0 ? 1 : 0;
                if ($errA !== $errB) {
                    return $errB <=> $errA; // Preservar entradas con errores activos primero
                }

                $tsA = max((int) ($a['last_success_at'] ?? 0), (int) ($a['last_error_at'] ?? 0));
                $tsB = max((int) ($b['last_success_at'] ?? 0), (int) ($b['last_error_at'] ?? 0));

                return $tsB <=> $tsA;
            });

            $state = array_slice($state, 0, self::MAX_ENTRIES, true);
        }

        try {
            Cache::put(self::CACHE_KEY, $state, self::TTL_SECONDS);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * Devuelve los `shipping_id` de una cuenta con backoff vencido (elegibles para reintento garantizado).
     *
     * @param  array<string, array<string, mixed>>  $state
     * @return list<string>
     */
    public function dueRetryShippingIdsForAccount(int $accountId, array $state, ?int $now = null): array
    {
        $ts = $now ?? time();
        $prefix = $accountId.':';
        $due = [];

        foreach ($state as $key => $entry) {
            if (! str_starts_with($key, $prefix) || ! is_array($entry)) {
                continue;
            }

            $errors = (int) ($entry['consecutive_errors'] ?? 0);
            $backoffUntil = isset($entry['backoff_until']) ? (int) $entry['backoff_until'] : null;

            if ($errors > 0 && ($backoffUntil === null || $backoffUntil <= $ts)) {
                $shippingId = substr($key, strlen($prefix));
                if ($shippingId !== '') {
                    $due[] = ['shipping_id' => $shippingId, 'sort' => $backoffUntil ?? 0];
                }
            }
        }

        usort($due, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return array_values(array_map(static fn (array $item): string => $item['shipping_id'], $due));
    }

    /**
     * Ordena los `shipping_id` de una cuenta con cuota reservada para `retryDue` (P1-03):
     * 1. Hasta `$retryQuota` reintentos con backoff vencido (`retryDue`), garantizando que nunca
     *    sufran inanición aunque lleguen continuamente nuevos candidatos.
     * 2. Nunca revisados exitosamente (`neverChecked`), del pedido más antiguo al más reciente.
     * 3. Revisados exitosamente antes (`previouslyChecked`), del `last_success_at` más antiguo al más reciente.
     * 4. Resto de `retryDue` excedentes a la cuota reservada.
     * 5. Envíos en backoff activo (`backoff_until > now`) se omiten temporalmente.
     *
     * @param  list<array{shipping_id: string, min_order_id: int}>  $candidates
     * @param  array<string, array<string, mixed>>  $state
     * @return list<string>
     */
    public function prioritizeAccountCandidates(
        int $accountId,
        array $candidates,
        array $state,
        ?int $now = null,
        int $retryQuota = 2
    ): array {
        $ts = $now ?? time();
        $neverChecked = [];
        $previouslyChecked = [];
        $retryDue = [];

        foreach ($candidates as $candidate) {
            $shippingId = $candidate['shipping_id'];
            $minOrderId = $candidate['min_order_id'];
            $entry = $state[self::compositeKey($accountId, $shippingId)] ?? null;

            if (! is_array($entry)) {
                $neverChecked[] = ['shipping_id' => $shippingId, 'sort' => $minOrderId];

                continue;
            }

            $backoffUntil = isset($entry['backoff_until']) ? (int) $entry['backoff_until'] : null;
            if ($backoffUntil !== null && $backoffUntil > $ts) {
                continue;
            }

            $consecutiveErrors = (int) ($entry['consecutive_errors'] ?? 0);
            $lastSuccess = isset($entry['last_success_at']) ? (int) $entry['last_success_at'] : null;

            if ($consecutiveErrors > 0) {
                $retryDue[] = ['shipping_id' => $shippingId, 'sort' => $backoffUntil ?? $minOrderId];
            } elseif ($lastSuccess === null) {
                $neverChecked[] = ['shipping_id' => $shippingId, 'sort' => $minOrderId];
            } else {
                $previouslyChecked[] = ['shipping_id' => $shippingId, 'sort' => $lastSuccess];
            }
        }

        usort($neverChecked, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        usort($previouslyChecked, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        usort($retryDue, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        $reservedRetries = $retryQuota > 0 ? array_slice($retryDue, 0, $retryQuota) : [];
        $overflowRetries = $retryQuota > 0 ? array_slice($retryDue, $retryQuota) : $retryDue;

        return array_values(array_map(
            static fn (array $item): string => $item['shipping_id'],
            array_merge($reservedRetries, $neverChecked, $previouslyChecked, $overflowRetries)
        ));
    }
}

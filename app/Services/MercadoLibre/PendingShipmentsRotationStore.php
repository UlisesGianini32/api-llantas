<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use Illuminate\Support\Facades\Cache;

/**
 * Mantiene el estado persistente y acotado de rotación para `ams:refresh-pending-shipments`
 * usando claves compuestas `"{meli_account_id}:{shipping_id}"`.
 *
 * Garantías:
 * - Nunca marca como revisado exitosamente un envío cuya consulta falló.
 * - Aplica backoff temporal acotado a envíos con error persistente para que no bloqueen el avance.
 * - Mantiene almacenamiento estrictamente acotado (máx. 5,000 entradas, TTL 7 días).
 */
class PendingShipmentsRotationStore
{
    public const CACHE_KEY = 'meli:pending_shipments:rotation';

    private const MAX_ENTRIES = 5000;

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
     * @param  array<string, array<string, mixed>>  $state
     */
    public function save(array $state): void
    {
        if (count($state) > self::MAX_ENTRIES) {
            uasort($state, static function (array $a, array $b): int {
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
     * Ordena los `shipping_id` de una cuenta para rotación justa sin inanición:
     * 1. Nunca revisados exitosamente (sin backoff activo), del pedido más antiguo al más reciente.
     * 2. Revisados exitosamente antes (sin backoff activo), del `last_success_at` más viejo al más reciente.
     * 3. Envíos con backoff vencido (`backoff_until <= now`) se reintentan al final de los elegibles.
     * 4. Envíos en backoff activo (`backoff_until > now`) se omiten temporalmente para no bloquear el lote.
     *
     * @param  list<array{shipping_id: string, min_order_id: int}>  $candidates
     * @param  array<string, array<string, mixed>>  $state
     * @return list<string>
     */
    public function prioritizeAccountCandidates(int $accountId, array $candidates, array $state, ?int $now = null): array
    {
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
                // Enfriamiento temporal por fallo previo: no bloquea otros envíos.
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

        return array_values(array_map(
            static fn (array $item): string => $item['shipping_id'],
            array_merge($neverChecked, $previouslyChecked, $retryDue)
        ));
    }
}

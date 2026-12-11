<?php

namespace App\Services\Profitability;

use App\Models\MeliAccount;
use App\Models\User;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Caché acotada y segura por usuario/cuenta para métricas globales de Rentabilidad y Comisiones.
 *
 * - Usa store 'file' cuando el default es 'database' para garantizar 0 escrituras en BD durante GET.
 * - Aísla claves por versión global, versión por cuenta, autorización y cuentas accesibles.
 * - Protege contra cache stampede mediante lock acotado con doble verificación.
 */
class ProfitabilityCacheService
{
    private const GLOBAL_VERSION_KEY = 'profitability:v1:global_version';

    private const ACCOUNT_VERSION_PREFIX = 'profitability:v1:account_version:';

    private const SUMMARY_KEY_PREFIX = 'profitability:v1:summary:';

    private const LOCK_KEY_PREFIX = 'profitability:v1:lock:';

    public function isEnabled(): bool
    {
        return (bool) config('profitability.summary_cache_enabled', true)
            && $this->ttlSeconds() > 0;
    }

    public function ttlSeconds(): int
    {
        return max(0, (int) config('profitability.summary_cache_ttl_seconds', 300));
    }

    public function resolveStoreName(): string
    {
        $configured = config('profitability.summary_cache_store');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $default = (string) config('cache.default', 'file');
        if (app()->environment('testing')) {
            return $default === 'database' ? 'array' : $default;
        }

        // Evitar escrituras en tabla cache/cache_locks de MariaDB durante peticiones GET
        if ($default === 'database') {
            return 'file';
        }

        return $default;
    }

    public function store(): Repository
    {
        return Cache::store($this->resolveStoreName());
    }

    /**
     * Invalida la caché de rentabilidad de forma O(1) incrementando el token de versión.
     * Si se proporciona $accountId, invalida tanto esa cuenta como vistas agregadas ('all').
     */
    public function invalidate(?int $accountId = null): void
    {
        try {
            $store = $this->store();
            $nextGlobal = ((int) $store->get(self::GLOBAL_VERSION_KEY, 1)) + 1;
            $store->forever(self::GLOBAL_VERSION_KEY, $nextGlobal);

            if ($accountId !== null && $accountId > 0) {
                $accKey = self::ACCOUNT_VERSION_PREFIX.$accountId;
                $nextAcc = ((int) $store->get($accKey, 1)) + 1;
                $store->forever($accKey, $nextAcc);
            }
        } catch (\Throwable) {
            // Nunca romper flujos de escritura de órdenes/devoluciones si el store de caché falla
        }
    }

    /**
     * Resuelve el alcance de autorización para el usuario actual.
     *
     * @return array{scope_key: string, accessible_account_ids: ?list<int>}
     */
    public function resolveUserScope(?User $user): array
    {
        if ($user === null) {
            return [
                'scope_key' => 'system:all',
                'accessible_account_ids' => null,
            ];
        }

        if ($user->isAdmin()) {
            return [
                'scope_key' => 'admin:all',
                'accessible_account_ids' => null,
            ];
        }

        $ids = [];
        try {
            if (Schema::hasTable('meli_accounts')) {
                $ids = MeliAccount::query()
                    ->where('user_id', $user->id)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->values()
                    ->all();
            }
        } catch (\Throwable) {
            $ids = [];
        }

        return [
            'scope_key' => 'user:'.$user->id.':accs:'.implode(',', $ids),
            'accessible_account_ids' => $ids,
        ];
    }

    /**
     * Construye una clave determinística que incluye autorización, cuentas, filtros y versiones,
     * excluyendo intencionalmente page, per_page, commission_pct y commission_base.
     *
     * @param  array<string, mixed>  $normalizedParams
     */
    public function buildSummaryKey(string $scopeKey, array $normalizedParams, ?int $singleAccountId = null): string
    {
        $store = $this->store();
        $globalVersion = (int) $store->get(self::GLOBAL_VERSION_KEY, 1);
        $accountVersion = ($singleAccountId !== null && $singleAccountId > 0)
            ? (int) $store->get(self::ACCOUNT_VERSION_PREFIX.$singleAccountId, 1)
            : 0;

        $payload = [
            'gv' => $globalVersion,
            'av' => $accountVersion,
            'scope' => $scopeKey,
            'from' => (string) ($normalizedParams['from'] ?? ''),
            'to' => (string) ($normalizedParams['to'] ?? ''),
            'channel' => (string) ($normalizedParams['channel'] ?? 'all'),
            'status' => (string) ($normalizedParams['status'] ?? 'all'),
            'account_id' => (string) ($normalizedParams['account_id'] ?? 'all'),
            'search' => (string) ($normalizedParams['search'] ?? ''),
            'fallback_fee_pct' => number_format((float) ($normalizedParams['fallback_fee_pct'] ?? 15.0), 4, '.', ''),
            'tz' => (string) config('profitability.accounting_timezone', 'America/Hermosillo'),
        ];

        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE) ?: serialize($payload));

        return self::SUMMARY_KEY_PREFIX.$hash;
    }

    /**
     * Obtiene o calcula el resumen con protección contra cache stampede (lock + doble lectura).
     *
     * @template T
     *
     * @param  callable(): T  $resolver
     * @return T
     */
    public function rememberWithStampedeProtection(string $cacheKey, callable $resolver): mixed
    {
        if (! $this->isEnabled()) {
            return $resolver();
        }

        try {
            $store = $this->store();
            $cached = $store->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }

            $ttl = $this->ttlSeconds();
            $lockSeconds = max(5, (int) config('profitability.summary_cache_lock_seconds', 45));
            $waitSeconds = max(1, (int) config('profitability.summary_cache_lock_wait_seconds', 10));
            $lockKey = self::LOCK_KEY_PREFIX.substr(hash('sha256', $cacheKey), 0, 32);

            $rawStore = $store->getStore();
            if ($rawStore instanceof LockProvider) {
                try {
                    return $rawStore->lock($lockKey, $lockSeconds)->block($waitSeconds, function () use ($store, $cacheKey, $ttl, $resolver) {
                        $afterLock = $store->get($cacheKey);
                        if ($afterLock !== null) {
                            return $afterLock;
                        }

                        $value = $resolver();
                        $store->put($cacheKey, $value, $ttl);

                        return $value;
                    });
                } catch (LockTimeoutException) {
                    $afterTimeout = $store->get($cacheKey);
                    if ($afterTimeout !== null) {
                        return $afterTimeout;
                    }
                }
            }

            $value = $resolver();
            $store->put($cacheKey, $value, $ttl);

            return $value;
        } catch (\Throwable) {
            return $resolver();
        }
    }
}

<?php

namespace App\Services\Profitability;

use App\Models\MeliAccount;
use App\Models\User;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caché acotada y segura por usuario/cuenta para métricas globales de Rentabilidad y Comisiones.
 *
 * - Usa store 'file' cuando el default es 'database' para garantizar 0 escrituras en BD durante GET.
 * - Aísla claves por versión global, versión por cuenta, autorización y cuentas accesibles.
 * - Protege contra cache stampede mediante lock acotado + stale-while-revalidate sin re-ejecutar
 *   el resolver ante excepciones ni permitir recálculos concurrentes tras LockTimeoutException.
 * - Invalida únicamente después del COMMIT efectivo de transacciones BD (DB::afterCommit).
 */
class ProfitabilityCacheService
{
    // v5: esquema de resumen actualizado (PASO 5.10.4: tratamiento económico de pack_splitted y cancelaciones sin compra)
    private const GLOBAL_VERSION_KEY = 'profitability:v4:global_version';

    private const ACCOUNT_VERSION_PREFIX = 'profitability:v4:account_version:';

    private const SUMMARY_KEY_PREFIX = 'profitability:v5:summary:';

    private const STALE_KEY_SUFFIX = ':stale';

    private const LOCK_KEY_PREFIX = 'profitability:v4:lock:';

    private const VERSION_LOCK_KEY = 'profitability:v4:version_lock';

    private const MAX_CACHEABLE_ORDER_IDS = 50000;

    /** @var array<string, bool> */
    private static array $pendingAfterCommitScopes = [];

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
     * Invalida la caché de rentabilidad de forma segura:
     * - Si hay una transacción BD abierta, difiere la invalidación hasta después del COMMIT efectivo
     *   (evita que lectores concurrentes cacheen datos viejos bajo la versión nueva).
     * - Si no hay transacción abierta, incrementa atómicamente de inmediato.
     */
    public function invalidate(?int $accountId = null): void
    {
        $scopeToken = $accountId !== null && $accountId > 0 ? 'acc:'.$accountId : 'global';

        try {
            if (DB::transactionLevel() > 0) {
                if (isset(self::$pendingAfterCommitScopes[$scopeToken])) {
                    return;
                }
                self::$pendingAfterCommitScopes[$scopeToken] = true;

                DB::afterCommit(function () use ($accountId, $scopeToken): void {
                    unset(self::$pendingAfterCommitScopes[$scopeToken]);
                    $this->bumpVersionsAtomically($accountId);
                });

                return;
            }
        } catch (\Throwable) {
            // Si no hay conexión BD activa, continuar con invalidación inmediata
        }

        $this->bumpVersionsAtomically($accountId);
    }

    /**
     * Incremento atómico de versión global (y por cuenta) protegido por lock corto
     * para evitar condiciones de carrera en stores de archivo o memoria.
     */
    private function bumpVersionsAtomically(?int $accountId): void
    {
        try {
            $store = $this->store();
            $bump = function () use ($store, $accountId): void {
                $this->atomicIncrementForever($store, self::GLOBAL_VERSION_KEY);
                if ($accountId !== null && $accountId > 0) {
                    $this->atomicIncrementForever($store, self::ACCOUNT_VERSION_PREFIX.$accountId);
                }
            };

            $rawStore = $store->getStore();
            if ($rawStore instanceof LockProvider) {
                try {
                    $rawStore->lock(self::VERSION_LOCK_KEY, 5)->block(2, $bump);

                    return;
                } catch (LockTimeoutException) {
                    // Fallback seguro con incremento directo si el lock de versión expiró
                }
            }

            $bump();
        } catch (\Throwable) {
            // Nunca romper flujos de escritura de órdenes/devoluciones si el store de caché falla
        }
    }

    private function atomicIncrementForever(Repository $store, string $key): void
    {
        $current = (int) $store->get($key, 0);
        $next = max($current + 1, (int) round(microtime(true) * 1000));
        $store->forever($key, $next);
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
        $globalVersion = 1;
        $accountVersion = 0;

        try {
            $store = $this->store();
            $globalVersion = (int) $store->get(self::GLOBAL_VERSION_KEY, 1);
            $accountVersion = ($singleAccountId !== null && $singleAccountId > 0)
                ? (int) $store->get(self::ACCOUNT_VERSION_PREFIX.$singleAccountId, 1)
                : 0;
        } catch (\Throwable) {
            // Fallback determinístico si el store no está disponible
        }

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
            'split_pack_hash' => hash('sha256', json_encode(config('profitability.approved_split_pack_relations', []), JSON_UNESCAPED_UNICODE) ?: '[]'),
        ];

        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE) ?: serialize($payload));

        return self::SUMMARY_KEY_PREFIX.$hash;
    }

    /**
     * Obtiene o calcula el resumen con protección estricta contra cache stampede (P0.1-02):
     * - Jamás re-ejecuta $resolver() cuando $resolver() lanza una excepción.
     * - Ante LockTimeoutException: re-lee caché -> devuelve stale si existe -> si no, lanza
     *   ProfitabilityCacheBusyException para impedir que múltiples peticiones recalculen en paralelo.
     * - Aplica límite de tamaño de payload cacheable y limpieza probabilística de archivos expirados.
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

        $store = null;
        try {
            $store = $this->store();
            $cached = $store->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        } catch (\Throwable) {
            // Si el backend de caché falla al leer, ejecutar el resolver una sola vez sin envolverlo en reintento
            return $resolver();
        }

        $ttl = $this->ttlSeconds();
        $staleTtl = max($ttl * 4, 1800);
        $staleKey = $cacheKey.self::STALE_KEY_SUFFIX;
        $lockSeconds = max(5, (int) config('profitability.summary_cache_lock_seconds', 45));
        $waitSeconds = max(1, (int) config('profitability.summary_cache_lock_wait_seconds', 10));
        $lockKey = self::LOCK_KEY_PREFIX.substr(hash('sha256', $cacheKey), 0, 32);

        $rawStore = $store->getStore();
        if ($rawStore instanceof LockProvider) {
            $lock = $rawStore->lock($lockKey, $lockSeconds);

            try {
                return $lock->block($waitSeconds, function () use ($store, $cacheKey, $staleKey, $ttl, $staleTtl, $resolver) {
                    $afterLock = null;
                    try {
                        $afterLock = $store->get($cacheKey);
                    } catch (\Throwable) {
                        $afterLock = null;
                    }

                    if ($afterLock !== null) {
                        return $afterLock;
                    }

                    // Cualquier excepción de $resolver() se propaga UNA sola vez y el lock se libera en finally de block()
                    $value = $resolver();
                    $this->safePut($store, $cacheKey, $staleKey, $value, $ttl, $staleTtl);

                    return $value;
                });
            } catch (LockTimeoutException) {
                // Jamás caer en recálculo paralelo tras LockTimeoutException:
                // 1) Re-verificar si el holder terminó justo al vencer el wait
                try {
                    $fresh = $store->get($cacheKey);
                    if ($fresh !== null) {
                        return $fresh;
                    }
                    // 2) Servir snapshot stale reciente si existe
                    $stale = $store->get($staleKey);
                    if ($stale !== null) {
                        return $stale;
                    }
                } catch (\Throwable) {
                    // Continuar a excepción controlada de ocupación
                }

                throw new ProfitabilityCacheBusyException(
                    'El resumen financiero de este periodo se está calculando en otra solicitud. Intenta nuevamente en unos segundos.'
                );
            }
        }

        // Store sin soporte de LockProvider (ej. fallback) -> ejecutar resolver exactamente una vez
        $value = $resolver();
        $this->safePut($store, $cacheKey, $staleKey, $value, $ttl, $staleTtl);

        return $value;
    }

    /**
     * Limpieza acotada de entradas expiradas en el store 'file' (sin requerir workers).
     */
    public function pruneExpiredFileCache(int $maxFilesToScan = 40): int
    {
        if ($this->resolveStoreName() !== 'file') {
            return 0;
        }

        $basePath = (string) config('cache.stores.file.path', storage_path('framework/cache/data'));
        if ($basePath === '' || ! is_dir($basePath)) {
            return 0;
        }

        $deleted = 0;
        $scanned = 0;
        $now = time();

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($basePath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $fileInfo) {
                if ($scanned >= $maxFilesToScan) {
                    break;
                }
                if (! $fileInfo->isFile()) {
                    continue;
                }
                $scanned++;
                $path = $fileInfo->getPathname();
                $fh = @fopen($path, 'rb');
                if ($fh === false) {
                    continue;
                }
                $header = fread($fh, 10);
                fclose($fh);

                if (is_string($header) && strlen($header) === 10 && ctype_digit($header)) {
                    $expireAt = (int) $header;
                    if ($expireAt > 0 && $expireAt < $now && $expireAt < 9999999999) {
                        if (@unlink($path)) {
                            $deleted++;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Limpieza best-effort; jamás afectar la petición
        }

        return $deleted;
    }

    private function safePut(Repository $store, string $cacheKey, string $staleKey, mixed $value, int $ttl, int $staleTtl): void
    {
        try {
            if (is_array($value) && isset($value['filtered_order_ids']) && is_array($value['filtered_order_ids'])) {
                if (count($value['filtered_order_ids']) > self::MAX_CACHEABLE_ORDER_IDS) {
                    return;
                }
            }

            $store->put($cacheKey, $value, $ttl);
            $store->put($staleKey, $value, $staleTtl);

            // Limpieza probabilística (2% de escrituras en store file) para evitar acumulación en disco
            if ($this->resolveStoreName() === 'file' && random_int(1, 50) === 1) {
                $this->pruneExpiredFileCache(40);
            }
        } catch (\Throwable) {
            // Fallo de escritura de caché nunca debe romper la respuesta financiera
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Models\MeliAccount;
use App\Services\MercadoLibre\MeliOrderSyncCheckpointStore;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ServerHealthService
{
    private const STATUS_HEALTHY = 'healthy';
    private const STATUS_WARNING = 'warning';
    private const STATUS_CRITICAL = 'critical';
    private const STATUS_UNKNOWN = 'unknown';

    /**
     * Genera una fotografía completa del estado actual del servidor.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $startedAt = microtime(true);

        $cpu = $this->cpu();
        $memory = $this->memory();
        $swap = $this->swap();
        $disk = $this->disk();
        $load = $this->loadAverage();
        $system = $this->systemInformation();
        $runtime = $this->runtimeInformation();
        $database = $this->database();
        $workers = $this->queueWorkers();
        $scheduler = $this->scheduler();
        $meliOrdersSync = $this->meliOrdersSync($workers);

        $components = [
            'cpu' => $cpu,
            'memory' => $memory,
            'swap' => $swap,
            'disk' => $disk,
            'load' => $load,
            'database' => $database,
            'workers' => $workers,
            'scheduler' => $scheduler,
            'meli_orders_sync' => $meliOrdersSync,
        ];

        return [
            'generated_at' => now()->toIso8601String(),
            'response_time_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            'overall' => $this->overallStatus($components),
            'cpu' => $cpu,
            'memory' => $memory,
            'swap' => $swap,
            'disk' => $disk,
            'load' => $load,
            'system' => $system,
            'runtime' => $runtime,
            'database' => $database,
            'workers' => $workers,
            'scheduler' => $scheduler,
            'meli_orders_sync' => $meliOrdersSync,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cpu(): array
    {
        $logicalCores = $this->logicalCpuCores();
        $model = $this->cpuModel();
        $usage = $this->cpuUsagePercent();

        if ($usage === null) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No fue posible leer el uso actual del CPU.',
                'usage_percent' => null,
                'logical_cores' => $logicalCores,
                'model' => $model,
            ];
        }

        $status = match (true) {
            $usage >= 90 => self::STATUS_CRITICAL,
            $usage >= 75 => self::STATUS_WARNING,
            default => self::STATUS_HEALTHY,
        };

        $message = match ($status) {
            self::STATUS_CRITICAL => 'El uso del CPU es crítico.',
            self::STATUS_WARNING => 'El uso del CPU es elevado.',
            default => 'El uso del CPU está dentro de un rango saludable.',
        };

        return [
            'status' => $status,
            'message' => $message,
            'usage_percent' => $usage,
            'logical_cores' => $logicalCores,
            'model' => $model,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function memory(): array
    {
        $memInfo = $this->readMemInfo();

        $totalKb = $memInfo['MemTotal'] ?? null;
        $availableKb = $memInfo['MemAvailable']
            ?? (($memInfo['MemFree'] ?? 0) + ($memInfo['Buffers'] ?? 0) + ($memInfo['Cached'] ?? 0));

        if (!$totalKb || $totalKb <= 0) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No fue posible leer la memoria RAM.',
                'total_bytes' => null,
                'used_bytes' => null,
                'available_bytes' => null,
                'usage_percent' => null,
            ];
        }

        $usedKb = max(0, $totalKb - $availableKb);
        $usage = round(($usedKb / $totalKb) * 100, 2);

        $status = match (true) {
            $usage >= 92 => self::STATUS_CRITICAL,
            $usage >= 80 => self::STATUS_WARNING,
            default => self::STATUS_HEALTHY,
        };

        return [
            'status' => $status,
            'message' => match ($status) {
                self::STATUS_CRITICAL => 'La memoria RAM está prácticamente agotada.',
                self::STATUS_WARNING => 'El consumo de memoria RAM es elevado.',
                default => 'La memoria RAM está dentro de un rango saludable.',
            },
            'total_bytes' => $totalKb * 1024,
            'used_bytes' => $usedKb * 1024,
            'available_bytes' => $availableKb * 1024,
            'usage_percent' => $usage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function swap(): array
    {
        $memInfo = $this->readMemInfo();

        $totalKb = $memInfo['SwapTotal'] ?? 0;
        $freeKb = $memInfo['SwapFree'] ?? 0;

        if ($totalKb <= 0) {
            return [
                'status' => self::STATUS_HEALTHY,
                'message' => 'El servidor no tiene swap configurada.',
                'enabled' => false,
                'total_bytes' => 0,
                'used_bytes' => 0,
                'free_bytes' => 0,
                'usage_percent' => 0,
            ];
        }

        $usedKb = max(0, $totalKb - $freeKb);
        $usage = round(($usedKb / $totalKb) * 100, 2);

        $status = match (true) {
            $usage >= 85 => self::STATUS_CRITICAL,
            $usage >= 60 => self::STATUS_WARNING,
            default => self::STATUS_HEALTHY,
        };

        return [
            'status' => $status,
            'message' => match ($status) {
                self::STATUS_CRITICAL => 'El uso de swap es crítico.',
                self::STATUS_WARNING => 'El servidor está utilizando una cantidad considerable de swap.',
                default => 'El uso de swap está dentro de un rango saludable.',
            },
            'enabled' => true,
            'total_bytes' => $totalKb * 1024,
            'used_bytes' => $usedKb * 1024,
            'free_bytes' => $freeKb * 1024,
            'usage_percent' => $usage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function disk(): array
    {
        try {
            $path = base_path();
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);

            if ($total === false || $free === false || $total <= 0) {
                throw new \RuntimeException('No fue posible consultar el espacio del disco.');
            }

            $used = max(0, $total - $free);
            $usage = round(($used / $total) * 100, 2);

            $status = match (true) {
                $usage >= 95 => self::STATUS_CRITICAL,
                $usage >= 85 => self::STATUS_WARNING,
                default => self::STATUS_HEALTHY,
            };

            return [
                'status' => $status,
                'message' => match ($status) {
                    self::STATUS_CRITICAL => 'El disco está prácticamente lleno.',
                    self::STATUS_WARNING => 'El espacio disponible en disco es bajo.',
                    default => 'El almacenamiento está dentro de un rango saludable.',
                },
                'path' => $path,
                'total_bytes' => (int) $total,
                'used_bytes' => (int) $used,
                'free_bytes' => (int) $free,
                'usage_percent' => $usage,
            ];
        } catch (Throwable $exception) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No fue posible consultar el espacio del disco.',
                'error' => $exception->getMessage(),
                'path' => base_path(),
                'total_bytes' => null,
                'used_bytes' => null,
                'free_bytes' => null,
                'usage_percent' => null,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadAverage(): array
    {
        $values = function_exists('sys_getloadavg')
            ? sys_getloadavg()
            : false;

        if ($values === false || count($values) < 3) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No fue posible obtener el promedio de carga.',
                'one_minute' => null,
                'five_minutes' => null,
                'fifteen_minutes' => null,
                'normalized_percent' => null,
            ];
        }

        $cores = max(1, $this->logicalCpuCores() ?? 1);
        $normalized = round(($values[0] / $cores) * 100, 2);

        $status = match (true) {
            $normalized >= 150 => self::STATUS_CRITICAL,
            $normalized >= 100 => self::STATUS_WARNING,
            default => self::STATUS_HEALTHY,
        };

        return [
            'status' => $status,
            'message' => match ($status) {
                self::STATUS_CRITICAL => 'La carga del servidor supera ampliamente su capacidad de CPU.',
                self::STATUS_WARNING => 'La carga del servidor es elevada.',
                default => 'La carga del servidor está dentro de un rango saludable.',
            },
            'one_minute' => round((float) $values[0], 2),
            'five_minutes' => round((float) $values[1], 2),
            'fifteen_minutes' => round((float) $values[2], 2),
            'logical_cores' => $cores,
            'normalized_percent' => $normalized,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function systemInformation(): array
    {
        $osRelease = $this->readOsRelease();
        $uptimeSeconds = $this->uptimeSeconds();

        return [
            'hostname' => gethostname() ?: null,
            'operating_system' => $osRelease['PRETTY_NAME']
                ?? php_uname('s').' '.php_uname('r'),
            'kernel' => php_uname('r'),
            'architecture' => php_uname('m'),
            'uptime_seconds' => $uptimeSeconds,
            'uptime_human' => $this->humanDuration($uptimeSeconds),
            'server_time' => now()->toIso8601String(),
            'timezone' => config('app.timezone'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeInformation(): array
    {
        return [
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'laravel_version' => app()->version(),
            'environment' => app()->environment(),
            'debug_enabled' => (bool) config('app.debug'),
            'memory_limit' => ini_get('memory_limit') ?: null,
            'max_execution_time_seconds' => (int) ini_get('max_execution_time'),
            'opcache_enabled' => filter_var(
                ini_get('opcache.enable'),
                FILTER_VALIDATE_BOOL
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        $startedAt = microtime(true);

        try {
            $connection = DB::connection();
            $connection->select('SELECT 1 AS health_check');

            $pdo = $connection->getPdo();
            $driver = $connection->getDriverName();
            $version = null;

            try {
                $versionResult = $connection->selectOne('SELECT VERSION() AS version');
                $version = $versionResult?->version ?? null;
            } catch (Throwable) {
                // La conexión sigue siendo válida aunque no se pueda leer la versión.
            }

            return [
                'status' => self::STATUS_HEALTHY,
                'message' => 'La base de datos responde correctamente.',
                'connected' => true,
                'driver' => $driver,
                'database' => $connection->getDatabaseName(),
                'server_version' => $version ?: $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION),
                'response_time_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            ];
        } catch (Throwable $exception) {
            return [
                'status' => self::STATUS_CRITICAL,
                'message' => 'No fue posible conectar con la base de datos.',
                'connected' => false,
                'driver' => config('database.default'),
                'database' => config('database.connections.'.config('database.default').'.database'),
                'server_version' => null,
                'response_time_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function queueWorkers(): array
    {
        $processes = $this->processList();

        if ($processes === null) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No fue posible inspeccionar los procesos del servidor.',
                'inspection_available' => false,
                'total' => null,
                'queue_workers' => [],
                'horizon_workers' => [],
                'php_fpm_processes' => null,
            ];
        }

        $queueWorkers = [];
        $horizonWorkers = [];
        $phpFpmCount = 0;

        foreach ($processes as $process) {
            $command = $process['command'];

            if (
                str_contains($command, 'php-fpm')
                || str_contains($command, 'php-fpm:')
            ) {
                $phpFpmCount++;
            }

            if (str_contains($command, 'artisan queue:work')) {
                $queueWorkers[] = $process;
            }

            if (
                str_contains($command, 'artisan horizon')
                || str_contains($command, 'horizon:work')
            ) {
                $horizonWorkers[] = $process;
            }
        }

        $total = count($queueWorkers) + count($horizonWorkers);

        $status = $total > 0
            ? self::STATUS_HEALTHY
            : self::STATUS_WARNING;

        return [
            'status' => $status,
            'message' => $total > 0
                ? 'Se detectaron workers de cola activos.'
                : 'No se detectaron workers de cola activos.',
            'inspection_available' => true,
            'total' => $total,
            'queue_workers' => $queueWorkers,
            'horizon_workers' => $horizonWorkers,
            'php_fpm_processes' => $phpFpmCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduler(): array
    {
        $keys = [
            'scheduler:last_run',
            'scheduler_last_run',
            'system:scheduler:last_run',
            'system_scheduler_last_run',
            'schedule:last_run',
        ];

        $value = null;
        $detectedKey = null;

        foreach ($keys as $key) {
            try {
                if (Cache::has($key)) {
                    $value = Cache::get($key);
                    $detectedKey = $key;
                    break;
                }
            } catch (Throwable) {
                // Continuamos con la siguiente alternativa.
            }
        }

        if ($value === null) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No existe todavía un heartbeat del scheduler.',
                'heartbeat_configured' => false,
                'cache_key' => null,
                'last_run_at' => null,
                'seconds_since_last_run' => null,
            ];
        }

        try {
            $lastRun = match (true) {
                $value instanceof \DateTimeInterface => \Illuminate\Support\Carbon::instance($value),
                is_numeric($value) => \Illuminate\Support\Carbon::createFromTimestamp((int) $value),
                default => \Illuminate\Support\Carbon::parse((string) $value),
            };

            $seconds = abs(now()->diffInSeconds($lastRun));

            $status = match (true) {
                $seconds > 600 => self::STATUS_CRITICAL,
                $seconds > 180 => self::STATUS_WARNING,
                default => self::STATUS_HEALTHY,
            };

            return [
                'status' => $status,
                'message' => match ($status) {
                    self::STATUS_CRITICAL => 'El scheduler lleva más de 10 minutos sin registrar actividad.',
                    self::STATUS_WARNING => 'El scheduler lleva más de 3 minutos sin registrar actividad.',
                    default => 'El scheduler está registrando actividad correctamente.',
                },
                'heartbeat_configured' => true,
                'cache_key' => $detectedKey,
                'last_run_at' => $lastRun->toIso8601String(),
                'seconds_since_last_run' => $seconds,
            ];
        } catch (Throwable $exception) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'El heartbeat del scheduler contiene un valor no reconocido.',
                'heartbeat_configured' => true,
                'cache_key' => $detectedKey,
                'last_run_at' => null,
                'seconds_since_last_run' => null,
                'error' => $exception->getMessage(),
            ];
        }
    }

    /**
     * Observabilidad de sincronización de pedidos Mercado Libre y cola prioritaria (R4.4).
     * La alerta de 15 minutos evalúa estrictamente el último éxito COMPLETO por cuenta.
     * La ausencia de telemetría en caché se reporta como `unknown` (nunca `healthy`).
     *
     * @param  array<string, mixed>  $workersSnapshot
     * @return array<string, mixed>
     */
    private function meliOrdersSync(array $workersSnapshot): array
    {
        $store = app(MeliOrderSyncHealthStore::class);
        $alertMinutes = max(5, (int) config('services.meli.orders_sync_alert_minutes', 15));
        $priorityQueue = trim((string) config('services.meli.webhook_orders_queue', 'meli-orders-critical')) ?: 'meli-orders-critical';
        $webhookEnabled = (bool) config('services.meli.webhook_dispatch_orders_v2', false);

        $priorityPending = null;
        try {
            $jobsTable = (string) config('queue.connections.database.table', 'jobs');
            if (Schema::hasTable($jobsTable)) {
                $priorityPending = DB::table($jobsTable)
                    ->where('queue', $priorityQueue)
                    ->count();
            }
        } catch (Throwable) {
            $priorityPending = null;
        }

        $priorityWorkerActive = false;
        foreach ((array) ($workersSnapshot['queue_workers'] ?? []) as $proc) {
            $cmd = (string) ($proc['command'] ?? '');
            if (str_contains($cmd, "--queue={$priorityQueue}") || str_contains($cmd, "--queue {$priorityQueue}")) {
                $priorityWorkerActive = true;
                break;
            }
        }

        $webhookStats = $store->getWebhookStats();
        $pendingShipmentsState = $store->getPendingShipmentsState();
        $checkpointStore = app(MeliOrderSyncCheckpointStore::class);

        try {
            $dbAccounts = Schema::hasTable('meli_accounts')
                ? MeliAccount::query()->orderByDesc('is_default')->orderBy('id')->get()
                : collect();
        } catch (Throwable) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No fue posible consultar las cuentas de Mercado Libre.',
                'alert_threshold_minutes' => $alertMinutes,
                'priority_queue' => $priorityQueue,
                'priority_queue_pending' => $priorityPending,
                'priority_worker_active' => $priorityWorkerActive,
                'webhook_dispatch_enabled' => $webhookEnabled,
                'accounts' => [],
            ];
        }

        if ($dbAccounts->isEmpty()) {
            return [
                'status' => self::STATUS_UNKNOWN,
                'message' => 'No hay cuentas de Mercado Libre configuradas.',
                'alert_threshold_minutes' => $alertMinutes,
                'priority_queue' => $priorityQueue,
                'priority_queue_pending' => $priorityPending,
                'priority_worker_active' => $priorityWorkerActive,
                'webhook_dispatch_enabled' => $webhookEnabled,
                'accounts' => [],
            ];
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $accountSummaries = [];
        $hasCritical = false;
        $hasWarning = false;
        $hasUnknown = false;
        $maxDelayMinutes = null;
        $delayedAccounts = [];
        $recoveryPendingAccounts = 0;

        foreach ($dbAccounts as $account) {
            if ($checkpointStore->hasPending((int) $account->id, 'recovery')
                || $checkpointStore->hasPending((int) $account->id, 'today')) {
                $recoveryPendingAccounts++;
            }
            $telemetry = $store->getAccountState((int) $account->id);
            $label = trim((string) ($account->nickname ?? '')) !== ''
                ? (string) $account->nickname
                : 'Cuenta '.$account->meli_user_id;

            if ($telemetry === null) {
                $hasUnknown = true;
                $accountSummaries[] = [
                    'id' => (int) $account->id,
                    'meli_user_id' => (string) $account->meli_user_id,
                    'nickname' => $label,
                    'is_default' => (bool) $account->is_default,
                    'has_access_token' => filled($account->access_token),
                    'has_refresh_token' => filled($account->refresh_token),
                    'expires_at' => $account->expires_at?->toIso8601String(),
                    'sync_status' => self::STATUS_UNKNOWN,
                    'last_attempt_at' => null,
                    'last_full_success_at' => null,
                    'last_partial_success_at' => null,
                    'minutes_since_last_full_success' => null,
                    'orders_found' => null,
                    'orders_saved' => null,
                    'orders_failed' => null,
                    'duration_ms' => null,
                    'last_error' => null,
                ];

                continue;
            }

            $lastFullSuccessAt = isset($telemetry['last_full_success_at']) && is_string($telemetry['last_full_success_at'])
                ? $telemetry['last_full_success_at']
                : null;

            $delayMinutes = null;
            if ($lastFullSuccessAt !== null) {
                try {
                    $fullTs = CarbonImmutable::parse($lastFullSuccessAt)->setTimezone('UTC');
                    $delayMinutes = round(max(0, $fullTs->diffInSeconds($nowUtc, false)) / 60, 1);
                } catch (Throwable) {
                    $delayMinutes = null;
                }
            }

            if ($delayMinutes !== null) {
                $maxDelayMinutes = $maxDelayMinutes === null ? $delayMinutes : max($maxDelayMinutes, $delayMinutes);
            }

            $rawSyncStatus = (string) ($telemetry['status'] ?? self::STATUS_UNKNOWN);

            if ($lastFullSuccessAt === null) {
                // Hubo intentos fallidos o parciales, pero nunca un éxito completo registrado.
                $accountHealth = self::STATUS_CRITICAL;
                $hasCritical = true;
                $delayedAccounts[] = $label;
            } elseif ($delayMinutes !== null && $delayMinutes > ($alertMinutes * 2)) {
                $accountHealth = self::STATUS_CRITICAL;
                $hasCritical = true;
                $delayedAccounts[] = $label;
            } elseif ($delayMinutes !== null && $delayMinutes > $alertMinutes) {
                $accountHealth = self::STATUS_WARNING;
                $hasWarning = true;
                $delayedAccounts[] = $label;
            } elseif ($rawSyncStatus === MeliOrderSyncHealthStore::STATUS_FAILED) {
                $accountHealth = self::STATUS_WARNING;
                $hasWarning = true;
            } elseif ($rawSyncStatus === MeliOrderSyncHealthStore::STATUS_PARTIAL) {
                $accountHealth = self::STATUS_WARNING;
                $hasWarning = true;
            } else {
                $accountHealth = self::STATUS_HEALTHY;
            }

            $accountSummaries[] = [
                'id' => (int) $account->id,
                'meli_user_id' => (string) $account->meli_user_id,
                'nickname' => $label,
                'is_default' => (bool) $account->is_default,
                'has_access_token' => filled($account->access_token),
                'has_refresh_token' => filled($account->refresh_token),
                'expires_at' => $account->expires_at?->toIso8601String(),
                'sync_status' => $rawSyncStatus,
                'health_status' => $accountHealth,
                'last_attempt_at' => $telemetry['last_attempt_at'] ?? null,
                'last_full_success_at' => $lastFullSuccessAt,
                'last_partial_success_at' => $telemetry['last_partial_success_at'] ?? null,
                'minutes_since_last_full_success' => $delayMinutes,
                'orders_found' => $telemetry['orders_found'] ?? 0,
                'orders_saved' => $telemetry['orders_saved'] ?? 0,
                'orders_skipped' => $telemetry['orders_skipped'] ?? 0,
                'orders_failed' => $telemetry['orders_failed'] ?? 0,
                'duration_ms' => $telemetry['duration_ms'] ?? 0,
                'last_error' => $telemetry['last_error'] ?? null,
            ];
        }

        if ($hasCritical) {
            $status = self::STATUS_CRITICAL;
            $message = $delayedAccounts !== []
                ? 'Sincronización ML retrasada (> '.$alertMinutes.' min sin éxito completo): '.implode(', ', $delayedAccounts).'.'
                : 'Se detectó un fallo en la sincronización de pedidos de Mercado Libre.';
        } elseif ($hasWarning) {
            $status = self::STATUS_WARNING;
            $message = $delayedAccounts !== []
                ? 'Una o más cuentas superan '.$alertMinutes.' min sin éxito completo: '.implode(', ', $delayedAccounts).'.'
                : 'La sincronización de pedidos ML registró resultados parciales o errores recientes.';
        } elseif ($hasUnknown) {
            $status = self::STATUS_UNKNOWN;
            $message = 'Sin telemetría de sincronización en caché para una o más cuentas (estado desconocido).';
        } else {
            $status = self::STATUS_HEALTHY;
            $message = 'Todas las cuentas de Mercado Libre sincronizan pedidos dentro del umbral de '.$alertMinutes.' min.';
        }

        return [
            'status' => $status,
            'message' => $message,
            'alert_threshold_minutes' => $alertMinutes,
            'max_delay_minutes' => $maxDelayMinutes,
            'priority_queue' => $priorityQueue,
            'priority_queue_pending' => $priorityPending,
            'priority_worker_active' => $priorityWorkerActive,
            'webhook_dispatch_enabled' => $webhookEnabled,
            'webhook_received' => $webhookStats['received'] ?? 0,
            'webhook_enqueued' => $webhookStats['enqueued'] ?? 0,
            'webhook_deduplicated' => $webhookStats['deduplicated'] ?? 0,
            'webhook_dropped_backpressure' => $webhookStats['dropped_backpressure'] ?? 0,
            'webhook_failed' => $webhookStats['failed'] ?? 0,
            'recovery_pending_accounts' => $recoveryPendingAccounts,
            'pending_shipments_status' => $pendingShipmentsState['status'] ?? self::STATUS_UNKNOWN,
            'pending_shipments_candidates' => $pendingShipmentsState['candidates'] ?? null,
            'pending_shipments_transitioned' => $pendingShipmentsState['transitioned_to_ready_to_print'] ?? null,
            'pending_shipments_last_run_at' => $pendingShipmentsState['last_run_at'] ?? null,
            'accounts' => $accountSummaries,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $components
     * @return array<string, mixed>
     */
    private function overallStatus(array $components): array
    {
        $statuses = collect($components)
            ->pluck('status')
            ->filter()
            ->values();

        $status = match (true) {
            $statuses->contains(self::STATUS_CRITICAL) => self::STATUS_CRITICAL,
            $statuses->contains(self::STATUS_WARNING) => self::STATUS_WARNING,
            $statuses->every(fn (string $value): bool => $value === self::STATUS_UNKNOWN) => self::STATUS_UNKNOWN,
            default => self::STATUS_HEALTHY,
        };

        return [
            'status' => $status,
            'message' => match ($status) {
                self::STATUS_CRITICAL => 'Se detectaron uno o más problemas críticos.',
                self::STATUS_WARNING => 'El servidor funciona, pero requiere atención.',
                self::STATUS_UNKNOWN => 'No fue posible determinar el estado general.',
                default => 'El servidor funciona correctamente.',
            },
            'healthy_count' => $statuses->filter(
                fn (string $value): bool => $value === self::STATUS_HEALTHY
            )->count(),
            'warning_count' => $statuses->filter(
                fn (string $value): bool => $value === self::STATUS_WARNING
            )->count(),
            'critical_count' => $statuses->filter(
                fn (string $value): bool => $value === self::STATUS_CRITICAL
            )->count(),
            'unknown_count' => $statuses->filter(
                fn (string $value): bool => $value === self::STATUS_UNKNOWN
            )->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function readMemInfo(): array
    {
        $path = '/proc/meminfo';



        $contents = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($contents === false) {
            return [];
        }

        $result = [];

        foreach ($contents as $line) {
            if (!preg_match('/^([A-Za-z_()]+):\s+(\d+)/', $line, $matches)) {
                continue;
            }

            $result[$matches[1]] = (int) $matches[2];
        }

        return $result;
    }

    private function cpuUsagePercent(): ?float
    {
        $first = $this->readCpuTimes();

        if ($first === null) {
            return null;
        }

        usleep(200000);

        $second = $this->readCpuTimes();

        if ($second === null) {
            return null;
        }

        $totalDelta = $second['total'] - $first['total'];
        $idleDelta = $second['idle'] - $first['idle'];

        if ($totalDelta <= 0) {
            return null;
        }

        return round(
            max(0, min(100, (1 - ($idleDelta / $totalDelta)) * 100)),
            2
        );
    }

    /**
     * @return array{total: int, idle: int}|null
     */
    private function readCpuTimes(): ?array
    {
        $path = '/proc/stat';



        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $line = fgets($handle);
        } finally {
            fclose($handle);
        }

        if ($line === false || !str_starts_with($line, 'cpu ')) {
            return null;
        }

        $parts = preg_split('/\s+/', trim($line));

        if (!is_array($parts) || count($parts) < 5) {
            return null;
        }

        array_shift($parts);

        $times = array_map('intval', $parts);

        $idle = ($times[3] ?? 0) + ($times[4] ?? 0);

        return [
            'total' => array_sum($times),
            'idle' => $idle,
        ];
    }

    private function logicalCpuCores(): ?int
    {
        $path = '/proc/cpuinfo';


        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        preg_match_all('/^processor\s*:/m', $contents, $matches);

        $count = count($matches[0]);

        return $count > 0 ? $count : null;
    }

    private function cpuModel(): ?string
    {
        $path = '/proc/cpuinfo';



        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        if (preg_match('/^model name\s*:\s*(.+)$/m', $contents, $matches)) {
            return trim($matches[1]);
        }

        if (preg_match('/^Hardware\s*:\s*(.+)$/m', $contents, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function readOsRelease(): array
    {
        $path = '/etc/os-release';



        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return [];
        }

        $result = [];

        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $result[trim($key)] = trim(trim($value), "\"'");
        }

        return $result;
    }

    private function uptimeSeconds(): ?int
    {
        $path = '/proc/uptime';



        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $parts = preg_split('/\s+/', trim($contents));

        if (!isset($parts[0]) || !is_numeric($parts[0])) {
            return null;
        }

        return (int) floor((float) $parts[0]);
    }

    private function humanDuration(?int $seconds): ?string
    {
        if ($seconds === null) {
            return null;
        }

        $days = intdiv($seconds, 86400);
        $seconds %= 86400;

        $hours = intdiv($seconds, 3600);
        $seconds %= 3600;

        $minutes = intdiv($seconds, 60);

        $parts = [];

        if ($days > 0) {
            $parts[] = $days.' día'.($days === 1 ? '' : 's');
        }

        if ($hours > 0) {
            $parts[] = $hours.' hora'.($hours === 1 ? '' : 's');
        }

        if ($minutes > 0 || $parts === []) {
            $parts[] = $minutes.' minuto'.($minutes === 1 ? '' : 's');
        }

        return implode(', ', $parts);
    }

    /**
     * @return array<int, array{pid: int, command: string}>|null
     */
    private function processList(): ?array
    {
        if (!$this->commandExecutionAvailable()) {
            return null;
        }

        $output = [];
        $exitCode = 1;

        @exec('ps -eo pid=,args= 2>/dev/null', $output, $exitCode);

        if ($exitCode !== 0) {
            return null;
        }

        $result = [];

        foreach ($output as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (!preg_match('/^(\d+)\s+(.+)$/', $line, $matches)) {
                continue;
            }

            $result[] = [
                'pid' => (int) $matches[1],
                'command' => trim($matches[2]),
            ];
        }

        return $result;
    }

    private function commandExecutionAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $disabled = array_filter(
            array_map(
                'trim',
                explode(',', (string) ini_get('disable_functions'))
            )
        );

        return !in_array('exec', $disabled, true);
    }
}
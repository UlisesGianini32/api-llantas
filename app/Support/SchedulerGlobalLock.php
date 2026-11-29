<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Exclusión mutua global entre tareas pesadas del scheduler (R4.3.1).
 *
 * `withoutOverlapping()` solo impide solapamientos de una misma tarea consigo misma;
 * este lock global impide que invocaciones consecutivas de cron (`schedule:run` cada minuto)
 * ejecuten en paralelo distintos comandos pesados en servidores con RAM acotada (1.6 GiB).
 */
class SchedulerGlobalLock
{
    /** @var array<string, Lock> */
    private static array $heldLocks = [];

    public static function acquire(string $taskName, ?int $ttlSeconds = null): bool
    {
        $key = (string) config('scheduler.global_lock_key', 'scheduler:r43:heavy-task-lock');
        $ttl = max(60, (int) ($ttlSeconds ?? config('scheduler.global_lock_ttl_seconds', 300)));

        $lock = Cache::lock($key, $ttl);
        if (! $lock->get()) {
            Log::info('Scheduler global lock ocupado; se pospone tarea pesada hasta el siguiente ciclo', [
                'task' => $taskName,
                'lock_key' => $key,
            ]);

            return false;
        }

        self::$heldLocks[$taskName] = $lock;

        return true;
    }

    public static function release(string $taskName): void
    {
        if (! isset(self::$heldLocks[$taskName])) {
            return;
        }

        $lock = self::$heldLocks[$taskName];
        unset(self::$heldLocks[$taskName]);

        try {
            $lock->release();
        } catch (\Throwable) {
            // Best-effort release; TTL bounds maximum hold duration.
        }
    }

    public static function reset(): void
    {
        foreach (array_keys(self::$heldLocks) as $taskName) {
            self::release($taskName);
        }
        self::$heldLocks = [];
    }
}

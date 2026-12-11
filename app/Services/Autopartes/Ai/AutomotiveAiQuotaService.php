<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveAiQuotaLock;
use App\Models\AutomotiveAiRun;
use App\Models\AutomotiveBranch;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Support\AutopartesConnectionGuard;

/**
 * P1-04: Control atómico GLOBAL de cuotas de Groq por proyecto/cuenta lógica (entre sucursales).
 *
 * - Bloqueo atómico sobre fila estable `automotive_ai_quota_locks` (`lockForUpdate()`).
 * - Concurrencia global de 1 entre todas las sucursales que compartan `quota_scope`.
 * - Recuperación segura de ejecuciones abandonadas (timeout vencido).
 * - Reserva preventiva de presupuesto de tokens (por minuto y por día).
 * - Pausa global temporal ante HTTP 429 / Retry-After / headers x-ratelimit.
 * - NUNCA utiliza la API key como identificador de cuota.
 */
class AutomotiveAiQuotaService
{
    public function quotaScopeKey(): string
    {
        $raw = trim((string) config('autopartes.meli.ai_quota_scope_key', 'groq_default_free'));

        return $raw !== '' ? mb_substr($raw, 0, 80) : 'groq_default_free';
    }

    public function findCachedRun(string $inputHash, string $provider, string $model, string $promptVersion): ?AutomotiveAiRun
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutomotiveAiRun::query()
            ->where('input_hash', $inputHash)
            ->where('provider', $provider)
            ->where('model', $model)
            ->where('prompt_version', $promptVersion)
            ->where('status', AutomotiveAiRun::STATUS_COMPLETED)
            ->whereNotNull('response_payload_json')
            ->latest('id')
            ->first();
    }

    /**
     * @return array{allowed: bool, reason: ?string, status: string, run: ?AutomotiveAiRun}
     */
    public function acquireSlot(
        AutomotiveBranch $branch,
        int $partId,
        int $accountScope,
        string $provider,
        string $model,
        string $promptVersion,
        string $inputHash,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        if ((bool) config('autopartes.meli.ai_kill_switch', false)) {
            return [
                'allowed' => false,
                'reason' => 'Kill switch de IA activo.',
                'status' => AutomotiveAiRun::STATUS_BLOCKED,
                'run' => null,
            ];
        }

        $quotaScope = $this->quotaScopeKey();
        $staleSeconds = max(30, (int) config('autopartes.meli.ai_stale_run_timeout_seconds', 180));
        $reserveTokens = max(256, (int) config('autopartes.meli.ai_max_tokens_per_request', 1400));

        return AutopartesModel::transaction(function () use ($branch, $partId, $accountScope, $provider, $model, $promptVersion, $inputHash, $actor, $quotaScope, $staleSeconds, $reserveTokens): array {
            // Asegurar fila estable de lock global
            $lock = AutomotiveAiQuotaLock::query()
                ->where('quota_scope', $quotaScope)
                ->lockForUpdate()
                ->first();

            if (! $lock) {
                $lock = AutomotiveAiQuotaLock::create(['quota_scope' => $quotaScope]);
                $lock = AutomotiveAiQuotaLock::query()->whereKey($lock->getKey())->lockForUpdate()->firstOrFail();
            }

            // 1. Pausa global temporal (Retry-After / 429 previo)
            if ($lock->paused_until !== null && $lock->paused_until->isFuture()) {
                return [
                    'allowed' => false,
                    'reason' => 'Cuota global Groq pausada temporalmente hasta '.$lock->paused_until->toIso8601String().($lock->pause_reason ? " ({$lock->pause_reason})" : '.'),
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            // 2. Recuperación segura de ejecuciones abandonadas (locked_until vencido o started_at expirado)
            $abandonedCutoff = now()->subSeconds($staleSeconds);
            AutomotiveAiRun::query()
                ->where('quota_scope', $quotaScope)
                ->where('status', AutomotiveAiRun::STATUS_RUNNING)
                ->where('started_at', '<', $abandonedCutoff)
                ->update([
                    'status' => AutomotiveAiRun::STATUS_FAILED,
                    'error_message' => 'Ejecución abandonada recuperada automáticamente tras expirar el tiempo de bloqueo.',
                    'finished_at' => now(),
                ]);

            if ($lock->active_run_id !== null) {
                $stillRunning = AutomotiveAiRun::query()
                    ->whereKey($lock->active_run_id)
                    ->where('status', AutomotiveAiRun::STATUS_RUNNING)
                    ->exists();
                if (! $stillRunning || ($lock->locked_until !== null && $lock->locked_until->isPast())) {
                    $lock->active_run_id = null;
                    $lock->locked_until = null;
                    $lock->save();
                }
            }

            // 3. Concurrencia global de 1 entre TODAS las sucursales del mismo quota_scope
            $activeRuns = AutomotiveAiRun::query()
                ->where('quota_scope', $quotaScope)
                ->where('status', AutomotiveAiRun::STATUS_RUNNING)
                ->get();

            if ($activeRuns->contains('automotive_part_id', $partId)) {
                return [
                    'allowed' => false,
                    'reason' => 'Ya existe una investigación de IA en curso para esta autoparte.',
                    'status' => AutomotiveAiRun::STATUS_BLOCKED,
                    'run' => null,
                ];
            }

            if ($lock->active_run_id !== null || $activeRuns->count() >= 1) {
                return [
                    'allowed' => false,
                    'reason' => 'Concurrencia global máxima alcanzada (1) para la cuenta Groq configurada.',
                    'status' => AutomotiveAiRun::STATUS_BLOCKED,
                    'run' => null,
                ];
            }

            // 4. Límites globales (diarios y por minuto, incluyendo intentos HTTP y tokens reservados)
            $dailyReqLimit = max(1, (int) config('autopartes.meli.ai_daily_request_limit', 100));
            $minuteReqLimit = max(1, (int) config('autopartes.meli.ai_per_minute_request_limit', 10));
            $dailyTokenLimit = max(1000, (int) config('autopartes.meli.ai_daily_token_limit', 100000));
            $minuteTokenLimit = max(1000, (int) config('autopartes.meli.ai_per_minute_token_limit', 8000));

            $countedStatuses = [
                AutomotiveAiRun::STATUS_RUNNING,
                AutomotiveAiRun::STATUS_COMPLETED,
                AutomotiveAiRun::STATUS_RATE_LIMITED,
                AutomotiveAiRun::STATUS_FAILED,
            ];

            $todayStats = AutomotiveAiRun::query()
                ->where('quota_scope', $quotaScope)
                ->where('created_at', '>=', now()->startOfDay())
                ->where('cache_hit', false)
                ->whereIn('status', $countedStatuses)
                ->selectRaw('COALESCE(SUM(CASE WHEN http_attempts > 0 THEN http_attempts ELSE 1 END), 0) as reqs, COALESCE(SUM(CASE WHEN total_tokens > 0 THEN total_tokens ELSE reserved_tokens END), 0) as tokens')
                ->first();

            if ((int) ($todayStats->reqs ?? 0) >= $dailyReqLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Límite diario global de solicitudes IA alcanzado ({$dailyReqLimit}/día).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            if (((int) ($todayStats->tokens ?? 0) + $reserveTokens) > $dailyTokenLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Presupuesto diario global de tokens IA insuficiente ({$dailyTokenLimit} tokens/día).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            $minuteStats = AutomotiveAiRun::query()
                ->where('quota_scope', $quotaScope)
                ->where('created_at', '>=', now()->subMinute())
                ->where('cache_hit', false)
                ->whereIn('status', $countedStatuses)
                ->selectRaw('COALESCE(SUM(CASE WHEN http_attempts > 0 THEN http_attempts ELSE 1 END), 0) as reqs, COALESCE(SUM(CASE WHEN total_tokens > 0 THEN total_tokens ELSE reserved_tokens END), 0) as tokens')
                ->first();

            if ((int) ($minuteStats->reqs ?? 0) >= $minuteReqLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Límite global por minuto de solicitudes IA alcanzado ({$minuteReqLimit}/min).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            if (((int) ($minuteStats->tokens ?? 0) + $reserveTokens) > $minuteTokenLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Límite global por minuto de tokens IA alcanzado ({$minuteTokenLimit} tokens/min).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            $run = AutomotiveAiRun::create([
                'automotive_part_id' => $partId,
                'branch_id' => $branch->getKey(),
                'meli_account_scope' => $accountScope,
                'quota_scope' => $quotaScope,
                'provider' => $provider,
                'model' => $model,
                'prompt_version' => $promptVersion,
                'input_hash' => $inputHash,
                'status' => AutomotiveAiRun::STATUS_RUNNING,
                'cache_hit' => false,
                'reserved_tokens' => $reserveTokens,
                'http_attempts' => 0,
                'requested_by' => (int) $actor->getKey(),
                'started_at' => now(),
            ]);

            $lock->update([
                'active_run_id' => $run->getKey(),
                'locked_until' => now()->addSeconds($staleSeconds),
            ]);

            return [
                'allowed' => true,
                'reason' => null,
                'status' => AutomotiveAiRun::STATUS_RUNNING,
                'run' => $run,
            ];
        });
    }

    /**
     * Libera el bloqueo global y aplica pausa temporal si hubo HTTP 429 / Retry-After / x-ratelimit agotado.
     *
     * @param  array<string, mixed>  $rateLimitHeaders
     */
    public function releaseSlot(
        AutomotiveAiRun $run,
        ?int $retryAfterSeconds = null,
        array $rateLimitHeaders = [],
        ?string $pauseReason = null,
    ): void {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        AutopartesModel::transaction(function () use ($run, $retryAfterSeconds, $rateLimitHeaders, $pauseReason): void {
            $lock = AutomotiveAiQuotaLock::query()
                ->where('quota_scope', $run->quota_scope)
                ->lockForUpdate()
                ->first();

            if (! $lock) {
                return;
            }

            if ((int) $lock->active_run_id === (int) $run->getKey()) {
                $lock->active_run_id = null;
                $lock->locked_until = null;
            }

            if ($rateLimitHeaders !== []) {
                $lock->last_ratelimit_headers_json = $rateLimitHeaders;
            }

            $remainingReqs = isset($rateLimitHeaders['x-ratelimit-remaining-requests'])
                ? (int) $rateLimitHeaders['x-ratelimit-remaining-requests']
                : null;
            $remainingTokens = isset($rateLimitHeaders['x-ratelimit-remaining-tokens'])
                ? (int) $rateLimitHeaders['x-ratelimit-remaining-tokens']
                : null;

            if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
                $lock->paused_until = now()->addSeconds(min(3600, $retryAfterSeconds));
                $lock->pause_reason = $pauseReason ?? "Retry-After {$retryAfterSeconds}s";
            } elseif ($remainingReqs === 0 || $remainingTokens === 0) {
                $lock->paused_until = now()->addSeconds(60);
                $lock->pause_reason = $pauseReason ?? 'x-ratelimit-remaining agotado';
            }

            $lock->save();
        });
    }
}

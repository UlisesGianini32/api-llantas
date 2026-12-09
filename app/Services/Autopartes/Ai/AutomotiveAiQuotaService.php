<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveAiRun;
use App\Models\AutomotiveBranch;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Support\AutopartesConnectionGuard;

/**
 * PASO 2.5: Control atómico de cuotas, concurrencia (1), bloqueo de duplicados y caché.
 */
class AutomotiveAiQuotaService
{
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
     * Reserva atómicamente un slot de ejecución verificando:
     * 1. Kill switch.
     * 2. Concurrencia máxima (1 ejecución activa por sucursal).
     * 3. Bloqueo de investigación duplicada para la misma autoparte.
     * 4. Límite por minuto, límite diario de solicitudes y límite diario de tokens.
     *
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

        return AutopartesModel::transaction(function () use ($branch, $partId, $accountScope, $provider, $model, $promptVersion, $inputHash, $actor): array {
            $maxConcurrency = max(1, (int) config('autopartes.meli.ai_max_concurrency', 1));
            $activeRuns = AutomotiveAiRun::query()
                ->where('branch_id', $branch->getKey())
                ->where('status', AutomotiveAiRun::STATUS_RUNNING)
                ->lockForUpdate()
                ->get();

            if ($activeRuns->contains('automotive_part_id', $partId)) {
                return [
                    'allowed' => false,
                    'reason' => 'Ya existe una investigación de IA en curso para esta autoparte.',
                    'status' => AutomotiveAiRun::STATUS_BLOCKED,
                    'run' => null,
                ];
            }

            if ($activeRuns->count() >= $maxConcurrency) {
                return [
                    'allowed' => false,
                    'reason' => "Concurrencia máxima alcanzada ({$maxConcurrency}). Espere a que termine la solicitud en curso.",
                    'status' => AutomotiveAiRun::STATUS_BLOCKED,
                    'run' => null,
                ];
            }

            $dailyLimit = max(1, (int) config('autopartes.meli.ai_daily_request_limit', 100));
            $minuteLimit = max(1, (int) config('autopartes.meli.ai_per_minute_request_limit', 10));
            $dailyTokenLimit = max(1000, (int) config('autopartes.meli.ai_daily_token_limit', 100000));

            $todayStats = AutomotiveAiRun::query()
                ->where('branch_id', $branch->getKey())
                ->where('created_at', '>=', now()->startOfDay())
                ->where('cache_hit', false)
                ->whereIn('status', [
                    AutomotiveAiRun::STATUS_RUNNING,
                    AutomotiveAiRun::STATUS_COMPLETED,
                    AutomotiveAiRun::STATUS_RATE_LIMITED,
                    AutomotiveAiRun::STATUS_FAILED,
                ])
                ->selectRaw('COUNT(*) as reqs, COALESCE(SUM(total_tokens), 0) as tokens')
                ->first();

            if ((int) ($todayStats->reqs ?? 0) >= $dailyLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Límite diario de solicitudes IA alcanzado ({$dailyLimit}/día).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            if ((int) ($todayStats->tokens ?? 0) >= $dailyTokenLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Límite diario de tokens IA alcanzado ({$dailyTokenLimit} tokens/día).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            $minuteReqs = AutomotiveAiRun::query()
                ->where('branch_id', $branch->getKey())
                ->where('created_at', '>=', now()->subMinute())
                ->where('cache_hit', false)
                ->whereIn('status', [
                    AutomotiveAiRun::STATUS_RUNNING,
                    AutomotiveAiRun::STATUS_COMPLETED,
                    AutomotiveAiRun::STATUS_RATE_LIMITED,
                    AutomotiveAiRun::STATUS_FAILED,
                ])
                ->count();

            if ($minuteReqs >= $minuteLimit) {
                return [
                    'allowed' => false,
                    'reason' => "Límite por minuto de solicitudes IA alcanzado ({$minuteLimit}/min).",
                    'status' => AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED,
                    'run' => null,
                ];
            }

            $run = AutomotiveAiRun::create([
                'automotive_part_id' => $partId,
                'branch_id' => $branch->getKey(),
                'meli_account_scope' => $accountScope,
                'provider' => $provider,
                'model' => $model,
                'prompt_version' => $promptVersion,
                'input_hash' => $inputHash,
                'status' => AutomotiveAiRun::STATUS_RUNNING,
                'cache_hit' => false,
                'requested_by' => (int) $actor->getKey(),
                'started_at' => now(),
            ]);

            return [
                'allowed' => true,
                'reason' => null,
                'status' => AutomotiveAiRun::STATUS_RUNNING,
                'run' => $run,
            ];
        });
    }
}

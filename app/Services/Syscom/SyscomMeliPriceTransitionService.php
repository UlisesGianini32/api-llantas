<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use App\Models\MeliAccount;
use App\Models\SyscomMeliPriceDecision;
use App\Models\SyscomMeliPriceTransition;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Servicio endurecido de transición de precio/envío y rollback individual (P0-01, P0-02, P0-04).
 *
 * - Prohibido aceptar precios arbitrarios: exige una SyscomMeliPriceDecision APPROVED + VERIFIED vigente.
 * - Exige lista blanca explícita de MLMs autorizados para piloto.
 * - Revalida precio manual, identidad de cuenta, propietario remoto, estado, moneda, costo y vigencia.
 * - Persiste respaldo inmutable (SyscomMeliPriceTransition) ANTES de cualquier PUT; si falla, prohíbe el PUT.
 * - Diferencia estrictamente: APPLIED_VERIFIED, ROLLBACK_VERIFIED, ROLLBACK_FAILED,
 *   REMOTE_STATE_UNKNOWN, REQUIRES_MANUAL_REVIEW y EXCLUDED.
 * - Ante estado remoto desconocido o fallo previo, bloquea nuevas modificaciones hasta ejecutar recoverUnknownState().
 * - Comparte clave de exclusión mutua (operationLockKey) con rutas operativas de sincronización.
 */
class SyscomMeliPriceTransitionService
{
    private const API_BASE_URL = 'https://api.mercadolibre.com';

    public function __construct(
        private readonly SyscomTieredProfitConfig $config,
        private readonly SyscomTieredDecisionStore $decisionStore,
    ) {}

    /**
     * Aplica exclusivamente una decisión financiera aprobada, verificada y vigente.
     *
     * @param  array{
     *   current_costo_unitario_mxn: float,
     *   current_formula: string,
     *   tc_valid: bool,
     *   expected_price_mxn?: ?float,
     *   expected_free_shipping?: ?bool
     * }  $revalidation
     * @return array{
     *   status: string,
     *   reason: string,
     *   operation_id: ?string,
     *   transition_id: ?int,
     *   verified_state: ?array<string, mixed>,
     *   rollback_status: ?string
     * }
     */
    public function applyApprovedDecision(
        MeliAccount $account,
        SyscomMeliPriceDecision $decision,
        SyscomProduct $product,
        SyscomMeliQueue $queue,
        array $revalidation
    ): array {
        // 1) Feature flags y lista blanca de piloto
        if (! $this->config->isTieredProfitEnabled()) {
            return $this->outcome('BLOCKED', 'feature_flag_tiered_profit_disabled');
        }

        $mlm = strtoupper(trim((string) $decision->mlm));
        if (! $this->config->isMlmAllowedForPilot($mlm)) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'mlm_not_in_pilot_whitelist');
        }

        // 2) Validación estricta de decisión financiera (P0-01)
        if (! $decision->exists || ! $decision->isCurrentlyValid()) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'decision_not_approved_verified_or_expired');
        }

        if ((int) $decision->meli_account_id !== (int) $account->id) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'decision_account_mismatch');
        }
        if ((int) $decision->user_id !== (int) $queue->user_id || strtoupper(trim((string) $queue->mlm)) !== $mlm) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'decision_queue_identity_mismatch');
        }
        if ((int) $decision->syscom_product_id !== (int) $product->id) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'decision_product_mismatch');
        }
        if (strtolower((string) ($queue->price_mode ?? 'auto')) === 'manual') {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'manual_price_protected');
        }

        $targetPrice = (float) $decision->approved_price_mxn;
        $targetFs = (bool) $decision->approved_free_shipping;

        if (
            ! is_finite($targetPrice)
            || $targetPrice <= 0.0
            || $targetPrice < (float) $decision->formula_price_mxn
            || (float) $decision->estimated_net_profit_mxn < (float) $decision->min_net_profit_mxn
        ) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'invalid_or_below_floor_decision_price');
        }

        if (
            array_key_exists('expected_price_mxn', $revalidation)
            && $revalidation['expected_price_mxn'] !== null
            && abs((float) $revalidation['expected_price_mxn'] - $targetPrice) > 0.005
        ) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'target_price_does_not_match_approved_decision');
        }
        if (
            array_key_exists('expected_free_shipping', $revalidation)
            && $revalidation['expected_free_shipping'] !== null
            && (bool) $revalidation['expected_free_shipping'] !== $targetFs
        ) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'target_free_shipping_does_not_match_approved_decision');
        }

        $threshold = $this->config->freeShippingThresholdMxn();
        if (! $targetFs && ! $this->config->isBuyerShippingUnderThresholdAllowed()) {
            return $this->outcome('BLOCKED', 'feature_flag_buyer_shipping_disabled');
        }
        if (! $targetFs && $targetPrice >= $threshold) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'cannot_disable_free_shipping_at_or_above_threshold');
        }

        // Revalidar TC y huella de costo/fórmula
        if (! (bool) ($revalidation['tc_valid'] ?? false)) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'expired_or_fallback_tc');
        }
        $currentFp = $this->decisionStore->buildCostFingerprint(
            (float) ($revalidation['current_costo_unitario_mxn'] ?? 0.0),
            (int) $decision->piezas,
            (string) $decision->price_scope,
            (string) ($revalidation['current_formula'] ?? '')
        );
        if (! hash_equals((string) $decision->costo_fingerprint, $currentFp)) {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'cost_or_formula_drifted_since_decision');
        }

        $token = trim((string) ($account->access_token ?? ''));
        $sellerId = trim((string) ($account->meli_user_id ?? ''));
        if ($token === '' || $sellerId === '') {
            return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'missing_account_credentials_or_seller_id');
        }

        // 3) Exclusión mutua compartida con rutas operativas
        $lock = Cache::lock($this->config->operationLockKey((int) $account->id, $mlm), $this->config->transitionLockSeconds());
        if (! $lock->get()) {
            return $this->outcome('LOCKED_CONCURRENT', 'operation_lock_already_held');
        }

        try {
            // Bloquear si existe una transición previa sin resolver / en estado desconocido (P0-04)
            if ($this->decisionStore->hasBlockingTransition((int) $account->id, $mlm)) {
                return $this->outcome(
                    SyscomMeliPriceTransition::STATUS_REQUIRES_MANUAL_REVIEW,
                    'prior_transition_pending_recovery_or_review'
                );
            }

            // 4) Lectura remota previa para validar propietario, estado y moneda
            $before = $this->fetchItemState($token, $mlm);
            if (! $before['ok']) {
                return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'pre_check_get_failed_' . $before['status']);
            }

            $item = $before['item'];
            $remoteSeller = trim((string) ($item['seller_id'] ?? ''));
            if ($remoteSeller === '' || $remoteSeller !== $sellerId) {
                return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'remote_seller_owner_mismatch');
            }
            $origStatus = strtolower(trim((string) ($item['status'] ?? '')));
            if (! in_array($origStatus, ['active', 'paused'], true)) {
                return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'item_status_not_updatable_' . $origStatus);
            }
            if (strtoupper(trim((string) ($item['currency_id'] ?? ''))) !== 'MXN') {
                return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'remote_currency_not_mxn');
            }

            $origPrice = round((float) ($item['price'] ?? 0.0), 2);
            if ($origPrice <= 0.0) {
                return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'invalid_original_price');
            }
            $origFs = (bool) data_get($item, 'shipping.free_shipping', true);

            // 5) Respaldo persistente OBLIGATORIO antes de cualquier PUT (P0-02)
            $operationId = (string) Str::uuid();
            try {
                $transition = SyscomMeliPriceTransition::query()->create([
                    'operation_id' => $operationId,
                    'decision_id' => $decision->id,
                    'meli_account_id' => (int) $account->id,
                    'user_id' => (int) $queue->user_id,
                    'mlm' => $mlm,
                    'original_price_mxn' => $origPrice,
                    'original_free_shipping' => $origFs,
                    'original_shipping_mode' => (string) data_get($item, 'shipping.mode', ''),
                    'original_logistic_type' => (string) data_get($item, 'shipping.logistic_type', ''),
                    'original_status' => $origStatus,
                    'target_price_mxn' => round($targetPrice, 2),
                    'target_free_shipping' => $targetFs,
                    'financial_evidence_json' => [
                        'decision_uuid' => $decision->decision_uuid,
                        'costo_total_mxn' => $decision->costo_total_mxn,
                        'formula_price_mxn' => $decision->formula_price_mxn,
                        'min_net_profit_mxn' => $decision->min_net_profit_mxn,
                        'estimated_net_profit_mxn' => $decision->estimated_net_profit_mxn,
                        'evidence' => $decision->evidence_json,
                    ],
                    'execution_status' => SyscomMeliPriceTransition::STATUS_BACKUP_CREATED,
                    'started_at' => now(),
                ]);
            } catch (\Throwable $e) {
                // Si el respaldo no puede guardarse, prohibir cualquier PUT remoto
                return $this->outcome(SyscomMeliPriceTransition::STATUS_EXCLUDED, 'backup_persistence_failed: ' . $e->getMessage());
            }

            // 6) Marcar PUT_IN_FLIGHT antes del PUT para recuperación ante interrupción/crash (P0-04)
            $transition->update(['execution_status' => SyscomMeliPriceTransition::STATUS_PUT_IN_FLIGHT]);

            $payload = ['price' => round($targetPrice, 2)];
            if ($origFs !== $targetFs) {
                $payload['shipping'] = ['free_shipping' => $targetFs];
            }

            try {
                $putResp = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(15)
                    ->put(self::API_BASE_URL . '/items/' . rawurlencode($mlm), $payload);
            } catch (ConnectionException $e) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'last_error' => 'put_connection_exception: ' . $e->getMessage(),
                ]);

                return $this->outcome(
                    SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'put_timeout_or_connection_error',
                    $operationId,
                    $transition->id
                );
            } catch (\Throwable $e) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'last_error' => 'put_unexpected_exception: ' . $e->getMessage(),
                ]);

                return $this->outcome(
                    SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'put_unexpected_error',
                    $operationId,
                    $transition->id
                );
            }

            if (! $putResp->successful()) {
                // Reconsultar estado remoto: no asumir que no cambió ante HTTP 5xx/4xx ambiguo
                $check = $this->fetchItemState($token, $mlm);
                if (! $check['ok']) {
                    $transition->update([
                        'execution_status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                        'last_error' => 'put_http_' . $putResp->status() . '_and_verify_get_failed_' . $check['status'],
                    ]);

                    return $this->outcome(
                        SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                        'put_failed_remote_state_unknown',
                        $operationId,
                        $transition->id
                    );
                }

                $curP = round((float) ($check['item']['price'] ?? 0.0), 2);
                $curFs = (bool) data_get($check['item'], 'shipping.free_shipping', true);
                $unchanged = abs($curP - $origPrice) <= 0.01 && $curFs === $origFs;

                if ($unchanged) {
                    $transition->update([
                        'execution_status' => SyscomMeliPriceTransition::STATUS_EXCLUDED,
                        'verification_result_json' => ['price' => $curP, 'free_shipping' => $curFs, 'put_http' => $putResp->status()],
                        'last_error' => 'put_rejected_http_' . $putResp->status(),
                        'completed_at' => now(),
                    ]);

                    return $this->outcome(
                        SyscomMeliPriceTransition::STATUS_EXCLUDED,
                        'put_rejected_http_' . $putResp->status(),
                        $operationId,
                        $transition->id,
                        ['price' => $curP, 'free_shipping' => $curFs]
                    );
                }

                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_REQUIRES_MANUAL_REVIEW,
                    'verification_result_json' => ['price' => $curP, 'free_shipping' => $curFs, 'put_http' => $putResp->status()],
                    'last_error' => 'put_failed_but_remote_state_changed',
                ]);

                return $this->outcome(
                    SyscomMeliPriceTransition::STATUS_REQUIRES_MANUAL_REVIEW,
                    'put_failed_but_remote_state_changed',
                    $operationId,
                    $transition->id,
                    ['price' => $curP, 'free_shipping' => $curFs]
                );
            }

            // 7) Verificación posterior obligatoria del estado real en ML
            $after = $this->fetchItemState($token, $mlm);
            if (! $after['ok']) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'last_error' => 'post_verify_get_failed_' . $after['status'],
                ]);

                return $this->outcome(
                    SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'post_verify_get_failed',
                    $operationId,
                    $transition->id
                );
            }

            $actualPrice = round((float) ($after['item']['price'] ?? 0.0), 2);
            $actualFs = (bool) data_get($after['item'], 'shipping.free_shipping', true);
            $verifiedState = [
                'price' => $actualPrice,
                'free_shipping' => $actualFs,
                'status' => (string) ($after['item']['status'] ?? ''),
            ];

            $priceMatches = abs($actualPrice - round($targetPrice, 2)) <= 0.01;
            $fsMatches = ($actualFs === $targetFs);

            if ($priceMatches && $fsMatches) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_APPLIED_VERIFIED,
                    'verification_result_json' => $verifiedState,
                    'completed_at' => now(),
                ]);

                return $this->outcome(
                    SyscomMeliPriceTransition::STATUS_APPLIED_VERIFIED,
                    'ok',
                    $operationId,
                    $transition->id,
                    $verifiedState
                );
            }

            // Respuesta parcial o inconsistente -> rollback inmediato y verificado desde respaldo persistente
            $transition->update([
                'verification_result_json' => $verifiedState,
                'last_error' => 'inconsistent_post_state_price_or_shipping',
            ]);
            $rb = $this->executeRollbackUnderLock($token, $transition);

            return $this->outcome(
                $rb['status'],
                'inconsistent_post_state_' . $rb['reason'],
                $operationId,
                $transition->id,
                $verifiedState,
                $rb['status']
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Rollback individual por publicación usando el respaldo persistente y el mismo lock de exclusión mutua.
     *
     * @return array{status: string, reason: string, verified_state: ?array<string, mixed>}
     */
    public function rollbackFromTransition(MeliAccount $account, SyscomMeliPriceTransition $transition): array
    {
        $mlm = strtoupper(trim((string) $transition->mlm));
        if ((int) $transition->meli_account_id !== (int) $account->id || $mlm === '') {
            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'transition_account_mismatch', 'verified_state' => null];
        }

        $token = trim((string) ($account->access_token ?? ''));
        if ($token === '') {
            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'missing_access_token', 'verified_state' => null];
        }

        $lock = Cache::lock($this->config->operationLockKey((int) $account->id, $mlm), $this->config->transitionLockSeconds());
        if (! $lock->get()) {
            return ['status' => 'LOCKED_CONCURRENT', 'reason' => 'operation_lock_already_held', 'verified_state' => null];
        }

        try {
            return $this->executeRollbackUnderLock($token, $transition);
        } finally {
            $lock->release();
        }
    }

    /**
     * Recupera el estado remoto de una transición interrumpida (PUT_IN_FLIGHT / REMOTE_STATE_UNKNOWN).
     *
     * @return array{status: string, reason: string, verified_state: ?array<string, mixed>}
     */
    public function recoverUnknownState(MeliAccount $account, SyscomMeliPriceTransition $transition): array
    {
        $mlm = strtoupper(trim((string) $transition->mlm));
        if ((int) $transition->meli_account_id !== (int) $account->id || $mlm === '') {
            return ['status' => SyscomMeliPriceTransition::STATUS_REQUIRES_MANUAL_REVIEW, 'reason' => 'transition_account_mismatch', 'verified_state' => null];
        }

        $token = trim((string) ($account->access_token ?? ''));
        if ($token === '') {
            return ['status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN, 'reason' => 'missing_access_token', 'verified_state' => null];
        }

        $lock = Cache::lock($this->config->operationLockKey((int) $account->id, $mlm), $this->config->transitionLockSeconds());
        if (! $lock->get()) {
            return ['status' => 'LOCKED_CONCURRENT', 'reason' => 'operation_lock_already_held', 'verified_state' => null];
        }

        try {
            $remote = $this->fetchItemState($token, $mlm);
            if (! $remote['ok']) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN,
                    'last_error' => 'recovery_get_failed_' . $remote['status'],
                ]);

                return ['status' => SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN, 'reason' => 'recovery_get_failed', 'verified_state' => null];
            }

            $actualPrice = round((float) ($remote['item']['price'] ?? 0.0), 2);
            $actualFs = (bool) data_get($remote['item'], 'shipping.free_shipping', true);
            $state = ['price' => $actualPrice, 'free_shipping' => $actualFs, 'status' => (string) ($remote['item']['status'] ?? '')];

            if (abs($actualPrice - (float) $transition->target_price_mxn) <= 0.01 && $actualFs === (bool) $transition->target_free_shipping) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_APPLIED_VERIFIED,
                    'verification_result_json' => $state,
                    'completed_at' => now(),
                ]);

                return ['status' => SyscomMeliPriceTransition::STATUS_APPLIED_VERIFIED, 'reason' => 'recovered_target_verified', 'verified_state' => $state];
            }

            if (abs($actualPrice - (float) $transition->original_price_mxn) <= 0.01 && $actualFs === (bool) $transition->original_free_shipping) {
                $transition->update([
                    'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_VERIFIED,
                    'verification_result_json' => $state,
                    'completed_at' => now(),
                ]);

                return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_VERIFIED, 'reason' => 'recovered_original_intact', 'verified_state' => $state];
            }

            // Estado parcial peligroso -> intentar rollback verificado
            return $this->executeRollbackUnderLock($token, $transition);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{status: string, reason: string, verified_state: ?array<string, mixed>}
     */
    private function executeRollbackUnderLock(string $token, SyscomMeliPriceTransition $transition): array
    {
        $mlm = strtoupper(trim((string) $transition->mlm));
        $origPrice = round((float) $transition->original_price_mxn, 2);
        $origFs = (bool) $transition->original_free_shipping;

        if ($mlm === '' || $origPrice <= 0.0) {
            $transition->update([
                'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED,
                'rollback_result_json' => ['reason' => 'invalid_backup'],
            ]);

            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'invalid_backup', 'verified_state' => null];
        }

        try {
            $resp = Http::withToken($token)
                ->acceptJson()
                ->timeout(15)
                ->put(self::API_BASE_URL . '/items/' . rawurlencode($mlm), [
                    'price' => $origPrice,
                    'shipping' => ['free_shipping' => $origFs],
                ]);
        } catch (\Throwable $e) {
            $transition->update([
                'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED,
                'rollback_result_json' => ['reason' => 'rollback_put_exception', 'error' => $e->getMessage()],
                'last_error' => 'rollback_put_exception: ' . $e->getMessage(),
            ]);

            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'rollback_put_exception', 'verified_state' => null];
        }

        if (! $resp->successful()) {
            $transition->update([
                'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED,
                'rollback_result_json' => ['reason' => 'rollback_put_http_' . $resp->status()],
                'last_error' => 'rollback_put_http_' . $resp->status(),
            ]);

            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'rollback_put_http_' . $resp->status(), 'verified_state' => null];
        }

        // Nunca declarar ROLLBACK_VERIFIED sin verificación GET real posterior
        $after = $this->fetchItemState($token, $mlm);
        if (! $after['ok']) {
            $transition->update([
                'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED,
                'rollback_result_json' => ['reason' => 'rollback_verify_get_failed_' . $after['status']],
                'last_error' => 'rollback_verify_get_failed_' . $after['status'],
            ]);

            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'rollback_verify_get_failed', 'verified_state' => null];
        }

        $actualPrice = round((float) ($after['item']['price'] ?? 0.0), 2);
        $actualFs = (bool) data_get($after['item'], 'shipping.free_shipping', true);
        $verified = ['price' => $actualPrice, 'free_shipping' => $actualFs];
        $matches = abs($actualPrice - $origPrice) <= 0.01 && $actualFs === $origFs;

        if (! $matches) {
            $transition->update([
                'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED,
                'rollback_result_json' => ['reason' => 'rollback_state_mismatch', 'actual' => $verified],
                'last_error' => 'rollback_state_mismatch',
            ]);

            return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, 'reason' => 'rollback_state_mismatch', 'verified_state' => $verified];
        }

        $transition->update([
            'execution_status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_VERIFIED,
            'rollback_result_json' => ['reason' => 'verified', 'actual' => $verified],
            'completed_at' => now(),
        ]);

        return ['status' => SyscomMeliPriceTransition::STATUS_ROLLBACK_VERIFIED, 'reason' => 'rollback_verified', 'verified_state' => $verified];
    }

    /**
     * @return array{ok: bool, status: int, item: array<string, mixed>}
     */
    private function fetchItemState(string $accessToken, string $mlm): array
    {
        try {
            $resp = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(15)
                ->get(self::API_BASE_URL . '/items/' . rawurlencode(trim($mlm)));

            return [
                'ok' => $resp->successful() && is_array($resp->json()),
                'status' => $resp->status(),
                'item' => is_array($resp->json()) ? $resp->json() : [],
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'status' => -1, 'item' => []];
        }
    }

    /**
     * @param  ?array<string, mixed>  $verifiedState
     * @return array{status: string, reason: string, operation_id: ?string, transition_id: ?int, verified_state: ?array<string, mixed>, rollback_status: ?string}
     */
    private function outcome(
        string $status,
        string $reason,
        ?string $operationId = null,
        ?int $transitionId = null,
        ?array $verifiedState = null,
        ?string $rollbackStatus = null
    ): array {
        return [
            'status' => $status,
            'reason' => $reason,
            'operation_id' => $operationId,
            'transition_id' => $transitionId,
            'verified_state' => $verifiedState,
            'rollback_status' => $rollbackStatus,
        ];
    }
}

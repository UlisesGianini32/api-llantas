<?php

declare(strict_types=1);

namespace App\Services\Llantas\Meli;

use App\Models\MeliAccount;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Lector compartido de publicaciones de Mercado Libre para llantas (R4.5.3).
 *
 * - Prefiere lectura individual GET /items/{MLM} cuando el alcance contiene 1 solo MLM.
 * - Para lotes (>1 MLM), intenta multiget GET /items?ids=... únicamente si la cuenta no está
 *   marcada como deprecada; ante HTTP 403 "Resource deprecated" hace fallback inmediato a
 *   lectura individual GET /items/{MLM} y recuerda la deprecación para no repetir llamadas al
 *   endpoint rechazado.
 * - Nunca confunde un 403 por recurso obsoleto con un 403 real de autorización.
 * - Separa explícitamente ítems resueltos (200 / error definitivo 404/400) de ítems no
 *   procesados (429 / 401 / 403 real / 5xx / conexión / presupuesto agotado) para no perder
 *   pendientes en checkpoints.
 */
class TireMeliItemReader
{
    private const MULTIGET_DEPRECATED_CACHE_PREFIX = 'llantas:meli:multiget_deprecated:acc:';

    /** @var array<int, bool> */
    private array $multigetDeprecatedInMemory = [];

    public function __construct(
        private readonly MeliAccountApiClient $api,
    ) {}

    public static function multigetDeprecatedCacheKey(int $accountId): string
    {
        return self::MULTIGET_DEPRECATED_CACHE_PREFIX.$accountId;
    }

    public function resetInMemoryState(): void
    {
        $this->multigetDeprecatedInMemory = [];
    }

    public function isMultigetDeprecated(int $accountId): bool
    {
        if (($this->multigetDeprecatedInMemory[$accountId] ?? false) === true) {
            return true;
        }

        if (Cache::get(self::multigetDeprecatedCacheKey($accountId), false) === true) {
            $this->multigetDeprecatedInMemory[$accountId] = true;

            return true;
        }

        return false;
    }

    public function markMultigetDeprecated(int $accountId, bool $persistToCache): void
    {
        $this->multigetDeprecatedInMemory[$accountId] = true;

        if ($persistToCache) {
            Cache::put(self::multigetDeprecatedCacheKey($accountId), true, now()->addHours(24));
        }
    }

    /**
     * Lee un conjunto de MLMs respetando presupuesto HTTP/tiempo/memoria y compatibilidad de endpoints.
     *
     * @param  list<string>  $mlms
     * @param  callable(string, array<string, mixed>, int): Response  $requestFn  Ejecuta GET ($path, $query, $maxAttempts) bajo el presupuesto del llamador.
     * @param  callable(): bool  $isBudgetExhaustedFn
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return array{
     *     items: array<string, array<string, mixed>>,
     *     resolved_ids: list<string>,
     *     unprocessed_ids: list<string>,
     *     definitive_error_ids: list<string>,
     *     used_individual_read: bool,
     *     deprecated_fallback_triggered: bool,
     *     failure_kind: ?string,
     *     account_blocked: bool
     * }
     */
    public function fetchItems(
        MeliAccount $account,
        array $mlms,
        int $maxAttempts,
        bool $persistDeprecation,
        callable $requestFn,
        callable $isBudgetExhaustedFn,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        $cleanMlms = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => strtoupper(trim((string) $id)),
            $mlms,
        ))));

        if ($cleanMlms === []) {
            return $this->emptyResult();
        }

        $accountId = (int) $account->id;
        $forceIndividual = count($cleanMlms) === 1 || $this->isMultigetDeprecated($accountId);

        if ($forceIndividual) {
            return $this->fetchIndividually(
                $account,
                $cleanMlms,
                $maxAttempts,
                false,
                $requestFn,
                $isBudgetExhaustedFn,
                $budget,
                $stats,
                $issues,
            );
        }

        // Lote > 1 MLM y multiget aún no marcado obsoleto: intentar GET /items?ids=... una vez.
        $multigetEndpoint = '/items?ids='.implode(',', $cleanMlms);
        try {
            $response = $requestFn('/items', ['ids' => implode(',', $cleanMlms)], $maxAttempts);
        } catch (MeliApiRequestException $e) {
            if ($this->isBudgetStopReason($budget['stopped_reason'] ?? null)) {
                return [
                    ...$this->emptyResult(),
                    'unprocessed_ids' => $cleanMlms,
                    'failure_kind' => 'budget_exhausted',
                ];
            }

            // P0-01: HTTP 403 específico por recurso obsoleto -> recordar y hacer fallback controlado a GET /items/{MLM}.
            if ($e->isDeprecatedResourceError()) {
                $this->markMultigetDeprecated($accountId, $persistDeprecation);
                $stats['deprecated_endpoint_fallbacks'] = (int) ($stats['deprecated_endpoint_fallbacks'] ?? 0) + 1;
                $this->recordDiagnosticIssue(
                    $issues,
                    'deprecated_endpoint',
                    $account,
                    implode(',', $cleanMlms),
                    null,
                    $multigetEndpoint,
                    403,
                    'Endpoint multiget obsoleto (HTTP 403 Resource deprecated); cambiando a lectura individual GET /items/{MLM}.',
                );

                return $this->fetchIndividually(
                    $account,
                    $cleanMlms,
                    $maxAttempts,
                    true,
                    $requestFn,
                    $isBudgetExhaustedFn,
                    $budget,
                    $stats,
                    $issues,
                );
            }

            return $this->buildFailureFromException(
                $e,
                $account,
                $cleanMlms,
                $multigetEndpoint,
                $budget,
                $stats,
                $issues,
            );
        }

        $entries = $response->json();
        if (! is_array($entries)) {
            $stats['server_errors'] = (int) ($stats['server_errors'] ?? 0) + 1;
            $this->recordDiagnosticIssue(
                $issues,
                'invalid_multiget_response',
                $account,
                implode(',', $cleanMlms),
                null,
                $multigetEndpoint,
                $response->status(),
                'Respuesta multiget no es una lista JSON válida; se conservan pendientes para reintento.',
            );

            return [
                ...$this->emptyResult(),
                'unprocessed_ids' => $cleanMlms,
                'failure_kind' => 'transient_error',
            ];
        }

        $items = [];
        $resolvedIds = [];
        $unprocessedIds = [];
        $definitiveErrorIds = [];
        $seenIds = [];
        $hadTransient = false;
        $hadAuth = false;
        $hadRateLimit = false;

        foreach ($entries as $idx => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $code = (int) ($entry['code'] ?? 0);
            $body = $entry['body'] ?? null;
            $mlm = is_array($body) && ! empty($body['id'])
                ? strtoupper(trim((string) $body['id']))
                : ($cleanMlms[$idx] ?? '');

            if ($mlm === '') {
                continue;
            }
            $seenIds[$mlm] = true;

            if ($code === 200 && is_array($body) && ! empty($body['id'])) {
                $items[$mlm] = $body;
                $resolvedIds[] = $mlm;
                continue;
            }

            if (in_array($code, [400, 404], true)) {
                $stats['errors'] = (int) ($stats['errors'] ?? 0) + 1;
                $resolvedIds[] = $mlm;
                $definitiveErrorIds[] = $mlm;
                $this->recordDiagnosticIssue(
                    $issues,
                    "http_{$code}",
                    $account,
                    $mlm,
                    null,
                    $multigetEndpoint,
                    $code,
                    sprintf('Publicación %s devolvió HTTP %d definitivo en multiget.', $mlm, $code),
                );
                continue;
            }

            if ($code === 429) {
                $hadRateLimit = true;
                $stats['rate_limited'] = (int) ($stats['rate_limited'] ?? 0) + 1;
                $budget['stopped_reason'] = 'rate_limited_429';
                $unprocessedIds[] = $mlm;
                $this->recordDiagnosticIssue($issues, 'http_429', $account, $mlm, null, $multigetEndpoint, 429, 'Rate limit (HTTP 429) en multiget.');
                continue;
            }

            if (in_array($code, [401, 403], true)) {
                $hadAuth = true;
                $stats['auth_errors'] = (int) ($stats['auth_errors'] ?? 0) + 1;
                $unprocessedIds[] = $mlm;
                $this->recordDiagnosticIssue($issues, "http_{$code}", $account, $mlm, null, $multigetEndpoint, $code, sprintf('Error de autorización HTTP %d en multiget.', $code));
                continue;
            }

            $hadTransient = true;
            $stats['server_errors'] = (int) ($stats['server_errors'] ?? 0) + 1;
            $unprocessedIds[] = $mlm;
            $this->recordDiagnosticIssue($issues, "http_{$code}", $account, $mlm, null, $multigetEndpoint, $code, sprintf('Error transitorio HTTP %d en multiget; se conserva pendiente.', $code));
        }

        // Cualquier MLM solicitado que no vino en la respuesta multiget se conserva como pendiente (no se pierde).
        foreach ($cleanMlms as $mlm) {
            if (! isset($seenIds[$mlm])) {
                $hadTransient = true;
                $unprocessedIds[] = $mlm;
            }
        }

        $failureKind = null;
        if ($hadRateLimit) {
            $failureKind = 'rate_limited';
        } elseif ($hadAuth) {
            $failureKind = 'auth_error';
        } elseif ($hadTransient) {
            $failureKind = 'transient_error';
        }

        return [
            'items' => $items,
            'resolved_ids' => array_values(array_unique($resolvedIds)),
            'unprocessed_ids' => array_values(array_unique($unprocessedIds)),
            'definitive_error_ids' => array_values(array_unique($definitiveErrorIds)),
            'used_individual_read' => false,
            'deprecated_fallback_triggered' => false,
            'failure_kind' => $failureKind,
            'account_blocked' => $hadAuth,
        ];
    }

    /**
     * Lee cada MLM individualmente mediante GET /items/{MLM}, deteniéndose limpiamente ante
     * presupuesto agotado, 429, 401/403 real o 5xx sin perder ningún MLM pendiente.
     *
     * @param  list<string>  $mlms
     * @param  callable(string, array<string, mixed>, int): Response  $requestFn
     * @param  callable(): bool  $isBudgetExhaustedFn
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return array{
     *     items: array<string, array<string, mixed>>,
     *     resolved_ids: list<string>,
     *     unprocessed_ids: list<string>,
     *     definitive_error_ids: list<string>,
     *     used_individual_read: bool,
     *     deprecated_fallback_triggered: bool,
     *     failure_kind: ?string,
     *     account_blocked: bool
     * }
     */
    private function fetchIndividually(
        MeliAccount $account,
        array $mlms,
        int $maxAttempts,
        bool $deprecatedFallbackTriggered,
        callable $requestFn,
        callable $isBudgetExhaustedFn,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        $items = [];
        $resolvedIds = [];
        $unprocessedIds = [];
        $definitiveErrorIds = [];
        $failureKind = null;
        $accountBlocked = false;

        $total = count($mlms);
        for ($i = 0; $i < $total; $i++) {
            $mlm = $mlms[$i];

            if ($isBudgetExhaustedFn()) {
                $unprocessedIds = array_merge($unprocessedIds, array_slice($mlms, $i));
                $failureKind = $this->isBudgetStopReason($budget['stopped_reason'] ?? null)
                    ? 'budget_exhausted'
                    : ($failureKind ?? 'budget_exhausted');
                break;
            }

            $endpoint = '/items/'.rawurlencode($mlm);
            try {
                $response = $requestFn($endpoint, [], $maxAttempts);
            } catch (MeliApiRequestException $e) {
                if ($this->isBudgetStopReason($budget['stopped_reason'] ?? null)) {
                    $unprocessedIds = array_merge($unprocessedIds, array_slice($mlms, $i));
                    $failureKind = 'budget_exhausted';
                    break;
                }

                $status = $e->httpStatus();

                // Error definitivo por ítem inexistente/inválido (404/400): marcar como resuelto para evitar bucle infinito.
                if (in_array($status, [400, 404], true)) {
                    $stats['errors'] = (int) ($stats['errors'] ?? 0) + 1;
                    $resolvedIds[] = $mlm;
                    $definitiveErrorIds[] = $mlm;
                    $this->recordDiagnosticIssue(
                        $issues,
                        "http_{$status}",
                        $account,
                        $mlm,
                        null,
                        $endpoint,
                        $status,
                        $this->api->sanitizeMessage($e->getMessage()),
                    );
                    continue;
                }

                // Error de tasa, autorización o transitorio: conservar el ítem actual y todos los restantes.
                $remaining = array_slice($mlms, $i);
                $unprocessedIds = array_merge($unprocessedIds, $remaining);
                $classified = $this->classifyAndRecordException($e, $account, $mlm, $endpoint, $budget, $stats, $issues);
                $failureKind = $classified['failure_kind'];
                $accountBlocked = $classified['account_blocked'];
                break;
            }

            $body = $response->json();
            if (! is_array($body) || empty($body['id'])) {
                $stats['server_errors'] = (int) ($stats['server_errors'] ?? 0) + 1;
                $unprocessedIds = array_merge($unprocessedIds, array_slice($mlms, $i));
                $failureKind = 'transient_error';
                $this->recordDiagnosticIssue(
                    $issues,
                    'invalid_item_response',
                    $account,
                    $mlm,
                    null,
                    $endpoint,
                    $response->status(),
                    'Respuesta GET /items/{MLM} sin cuerpo JSON válido; se conserva pendiente.',
                );
                break;
            }

            $items[$mlm] = $body;
            $resolvedIds[] = $mlm;
        }

        return [
            'items' => $items,
            'resolved_ids' => array_values(array_unique($resolvedIds)),
            'unprocessed_ids' => array_values(array_unique($unprocessedIds)),
            'definitive_error_ids' => array_values(array_unique($definitiveErrorIds)),
            'used_individual_read' => true,
            'deprecated_fallback_triggered' => $deprecatedFallbackTriggered,
            'failure_kind' => $failureKind,
            'account_blocked' => $accountBlocked,
        ];
    }

    /**
     * @param  list<string>  $mlms
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return array{
     *     items: array<string, array<string, mixed>>,
     *     resolved_ids: list<string>,
     *     unprocessed_ids: list<string>,
     *     definitive_error_ids: list<string>,
     *     used_individual_read: bool,
     *     deprecated_fallback_triggered: bool,
     *     failure_kind: ?string,
     *     account_blocked: bool
     * }
     */
    private function buildFailureFromException(
        MeliApiRequestException $e,
        MeliAccount $account,
        array $mlms,
        string $endpoint,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        $classified = $this->classifyAndRecordException($e, $account, implode(',', $mlms), $endpoint, $budget, $stats, $issues);

        return [
            ...$this->emptyResult(),
            'unprocessed_ids' => $mlms,
            'failure_kind' => $classified['failure_kind'],
            'account_blocked' => $classified['account_blocked'],
        ];
    }

    /**
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return array{failure_kind: string, account_blocked: bool}
     */
    private function classifyAndRecordException(
        MeliApiRequestException $e,
        MeliAccount $account,
        ?string $mlm,
        string $endpoint,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        $status = $e->httpStatus();
        $msg = $this->api->sanitizeMessage($e->getMessage());

        if ($status === 429) {
            $stats['rate_limited'] = (int) ($stats['rate_limited'] ?? 0) + 1;
            $budget['stopped_reason'] = 'rate_limited_429';
            $this->recordDiagnosticIssue($issues, 'http_429', $account, $mlm, null, $endpoint, 429, $msg);

            return ['failure_kind' => 'rate_limited', 'account_blocked' => false];
        }

        if ($e->isDeprecatedResourceError()) {
            $stats['deprecated_endpoint_fallbacks'] = (int) ($stats['deprecated_endpoint_fallbacks'] ?? 0) + 1;
            $this->recordDiagnosticIssue($issues, 'deprecated_endpoint', $account, $mlm, null, $endpoint, 403, $msg);

            return ['failure_kind' => 'deprecated_endpoint', 'account_blocked' => true];
        }

        if (in_array($status, [401, 403], true)) {
            $stats['auth_errors'] = (int) ($stats['auth_errors'] ?? 0) + 1;
            $this->recordDiagnosticIssue($issues, "http_{$status}", $account, $mlm, null, $endpoint, $status, $msg);

            return ['failure_kind' => 'auth_error', 'account_blocked' => true];
        }

        if ($status >= 500 || $status === 0) {
            $stats['server_errors'] = (int) ($stats['server_errors'] ?? 0) + 1;
            $this->recordDiagnosticIssue($issues, "http_{$status}", $account, $mlm, null, $endpoint, $status, $msg);

            return ['failure_kind' => 'transient_error', 'account_blocked' => false];
        }

        $stats['errors'] = (int) ($stats['errors'] ?? 0) + 1;
        $this->recordDiagnosticIssue($issues, "http_{$status}", $account, $mlm, null, $endpoint, $status, $msg);

        return ['failure_kind' => 'transient_error', 'account_blocked' => false];
    }

    private function isBudgetStopReason(?string $reason): bool
    {
        return in_array($reason, ['max_requests_reached', 'max_seconds_reached', 'memory_limit_reached'], true);
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     */
    private function recordDiagnosticIssue(
        array &$issues,
        string $type,
        MeliAccount $account,
        ?string $mlm,
        ?string $sku,
        string $endpoint,
        ?int $httpStatus,
        string $message,
    ): void {
        if (count($issues) >= 50) {
            return;
        }

        $issues[] = [
            'type' => $type,
            'account_id' => (int) $account->id,
            'seller_id' => (string) $account->meli_user_id,
            'mlm' => $mlm,
            'sku' => $sku,
            'endpoint' => $endpoint,
            'http_status' => $httpStatus,
            'message' => $this->api->sanitizeMessage($message),
        ];
    }

    /**
     * @return array{
     *     items: array<string, array<string, mixed>>,
     *     resolved_ids: list<string>,
     *     unprocessed_ids: list<string>,
     *     definitive_error_ids: list<string>,
     *     used_individual_read: bool,
     *     deprecated_fallback_triggered: bool,
     *     failure_kind: ?string,
     *     account_blocked: bool
     * }
     */
    private function emptyResult(): array
    {
        return [
            'items' => [],
            'resolved_ids' => [],
            'unprocessed_ids' => [],
            'definitive_error_ids' => [],
            'used_individual_read' => false,
            'deprecated_fallback_triggered' => false,
            'failure_kind' => null,
            'account_blocked' => false,
        ];
    }
}

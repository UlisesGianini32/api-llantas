#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * PASO 2.2.2 — Diagnóstico Financiero READ-ONLY Definitivo (Prueba Piloto Plesk PHP 8.4)
 *
 * Ejecutar manualmente desde Plesk (fuera de httpdocs):
 *   cd /var/www/vhosts/mrpoolhmo.com/httpdocs
 *   /opt/plesk/php/8.4/bin/php /tmp/diagnostico_financiero_ml_readonly.php \
 *     --app-root=/var/www/vhosts/mrpoolhmo.com/httpdocs \
 *     --days=120 \
 *     --max-orders=6 \
 *     --max-http=35 \
 *     --max-seconds=60 \
 *     --output=/tmp/diagnostico_ml_piloto_$(date +%Y%m%d_%H%M%S).json
 *
 * GARANTÍAS DE SEGURIDAD:
 * - Exclusivamente SELECT en BD y solicitudes HTTP GET.
 * - NO escribe en BD, NO refresca tokens, NO limpia cachés, NO ejecuta POST/PUT/DELETE.
 * - Modo piloto por defecto: máx. 6 órdenes (priorizando devoluciones Syscom y Llantas),
 *   máx. 35 GETs, sin Mercado Pago y sin sobrescritura de archivo de salida.
 * - Archivo de salida creado con umask(0077) + fopen('xb') (rechaza symlinks, sobrescritura y rutas en httpdocs).
 */

$__processStartedAt = microtime(true);

final class MlFinancialDiagnosticRunner
{
    public const PROVIDER_ML = 'mercadolibre';

    public const PROVIDER_MP = 'mercadopago';

    /** @var array<string, string> */
    private const ALLOWED_HOSTS = [
        'api.mercadolibre.com' => self::PROVIDER_ML,
        'api.mercadopago.com' => self::PROVIDER_MP,
    ];

    /** @var list<string> */
    private const ALLOWED_PAYER_ROLES = [
        'seller',
        'buyer',
        'mercadolibre',
        'marketplace',
        'platform',
    ];

    /** @var array<string, string> key = "{accountId}:{provider}" */
    private array $blockedByAccountProvider = [];

    /** @var array<string, array<string, mixed>> */
    private array $shippingCostCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $claimCache = [];

    /** @var list<array<string, mixed>> */
    private array $httpAuditLog = [];

    /** @var list<array<string, mixed>> */
    private array $rateLimitEvents = [];

    private bool $rateLimitTriggered = false;

    /** @var list<string> */
    private array $executionIncompletenessReasons = [];

    /** @var list<string> */
    private array $financialIncompletenessReasons = [];

    private int $httpCounter = 0;

    private float $startedAt;

    /** @var callable(string, string, array<string, mixed>, array<string, string>, int, int): array{status:int|null,body:string,redirect_location?:?string,exception_class?:?string} */
    private $httpTransport;

    /** @var callable(): float */
    private $clock;

    public function __construct(
        private readonly int $maxHttpRequests = 35,
        private readonly int $maxSeconds = 60,
        private readonly int $delayMs = 250,
        private readonly bool $probeMp = false,
        ?callable $httpTransport = null,
        ?callable $clock = null,
        ?float $processStartedAt = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->startedAt = $processStartedAt ?? ($this->clock)();
        $this->httpTransport = $httpTransport ?? $this->defaultLaravelHttpTransport();
    }

    /**
     * Inspecciona el esquema real en BD (solo lectura) para evitar fallos por columnas opcionales faltantes.
     *
     * @param  callable(string, string): bool  $hasColumn
     * @param  callable(string): bool  $hasTable
     * @return array<string, bool>
     */
    public static function inspectSchemaCapabilities(callable $hasTable, callable $hasColumn): array
    {
        return [
            'meli_account_tax_profiles' => $hasTable('meli_account_tax_profiles') && $hasColumn('meli_account_tax_profiles', 'meli_account_id'),
            'producto_compuestos_mlm' => $hasTable('producto_compuestos') && $hasColumn('producto_compuestos', 'MLM') && $hasColumn('producto_compuestos', 'tipo'),
            'producto_compuestos_sku' => $hasTable('producto_compuestos') && $hasColumn('producto_compuestos', 'sku') && $hasColumn('producto_compuestos', 'tipo'),
            'llantas_sku' => $hasTable('llantas') && $hasColumn('llantas', 'sku'),
            'llantas_mlm' => $hasTable('llantas') && $hasColumn('llantas', 'MLM'),
            'llanta_sku_aliases' => $hasTable('llanta_sku_aliases') && $hasColumn('llanta_sku_aliases', 'sku_alias'),
            'syscom_meli_queues_mlm' => $hasTable('syscom_meli_queues') && $hasColumn('syscom_meli_queues', 'mlm'),
            'syscom_products_modelo' => $hasTable('syscom_products') && $hasColumn('syscom_products', 'modelo'),
            'inventory_products_sku' => $hasTable('inventory_products') && $hasColumn('inventory_products', 'sku'),
            'inventory_channel_links_external_listing_id' => $hasTable('inventory_channel_links') && $hasColumn('inventory_channel_links', 'external_listing_id'),
        ];
    }

    /**
     * Precarga en bloque (sin N+1) los catálogos disponibles según las capacidades reales del esquema.
     *
     * @param  list<string>  $skus
     * @param  list<string>  $mlms
     * @param  array<string, bool>  $capabilities
     * @param  callable(string, string, list<string>, list<string>): list<array<string, mixed>>  $fetchRows
     * @return array{
     *   compuestos_by_mlm: array<string, ?string>,
     *   compuestos_by_sku: array<string, ?string>,
     *   llantas_skus: array<string, true>,
     *   llantas_mlms: array<string, true>,
     *   llanta_alias_skus: array<string, true>,
     *   syscom_queue_mlms: array<string, true>,
     *   syscom_product_models: array<string, true>,
     *   inventory_skus: array<string, true>,
     *   inventory_external_listing_ids: array<string, true>,
     *   unavailable_sources: list<string>
     * }
     */
    public static function preloadCatalogMaps(
        array $skus,
        array $mlms,
        array $capabilities,
        callable $fetchRows,
    ): array {
        $skus = array_values(array_unique(array_filter(array_map('trim', $skus), static fn (string $v): bool => $v !== '')));
        $mlms = array_values(array_unique(array_filter(array_map('trim', $mlms), static fn (string $v): bool => $v !== '')));

        $maps = [
            'compuestos_by_mlm' => [],
            'compuestos_by_sku' => [],
            'llantas_skus' => [],
            'llantas_mlms' => [],
            'llanta_alias_skus' => [],
            'syscom_queue_mlms' => [],
            'syscom_product_models' => [],
            'inventory_skus' => [],
            'inventory_external_listing_ids' => [],
            'unavailable_sources' => [],
        ];

        $norm = static fn (mixed $v): string => mb_strtoupper(trim((string) ($v ?? '')));

        if ($capabilities['producto_compuestos_mlm'] ?? false) {
            if ($mlms !== []) {
                foreach ($fetchRows('producto_compuestos', 'MLM', $mlms, ['MLM', 'tipo']) as $r) {
                    $k = $norm($r['MLM'] ?? null);
                    if ($k !== '') {
                        $maps['compuestos_by_mlm'][$k] = is_string($r['tipo'] ?? null) ? $r['tipo'] : null;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'producto_compuestos.MLM';
        }

        if ($capabilities['producto_compuestos_sku'] ?? false) {
            if ($skus !== []) {
                foreach ($fetchRows('producto_compuestos', 'sku', $skus, ['sku', 'tipo']) as $r) {
                    $k = $norm($r['sku'] ?? null);
                    if ($k !== '') {
                        $maps['compuestos_by_sku'][$k] = is_string($r['tipo'] ?? null) ? $r['tipo'] : null;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'producto_compuestos.sku';
        }

        if ($capabilities['llantas_sku'] ?? false) {
            if ($skus !== []) {
                foreach ($fetchRows('llantas', 'sku', $skus, ['sku']) as $r) {
                    $k = $norm($r['sku'] ?? null);
                    if ($k !== '') {
                        $maps['llantas_skus'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'llantas.sku';
        }

        if ($capabilities['llantas_mlm'] ?? false) {
            if ($mlms !== []) {
                foreach ($fetchRows('llantas', 'MLM', $mlms, ['MLM']) as $r) {
                    $k = $norm($r['MLM'] ?? null);
                    if ($k !== '') {
                        $maps['llantas_mlms'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'llantas.MLM';
        }

        if ($capabilities['llanta_sku_aliases'] ?? false) {
            if ($skus !== []) {
                foreach ($fetchRows('llanta_sku_aliases', 'sku_alias', $skus, ['sku_alias']) as $r) {
                    $k = $norm($r['sku_alias'] ?? null);
                    if ($k !== '') {
                        $maps['llanta_alias_skus'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'llanta_sku_aliases.sku_alias';
        }

        if ($capabilities['syscom_meli_queues_mlm'] ?? false) {
            if ($mlms !== []) {
                foreach ($fetchRows('syscom_meli_queues', 'mlm', $mlms, ['mlm']) as $r) {
                    $k = $norm($r['mlm'] ?? null);
                    if ($k !== '') {
                        $maps['syscom_queue_mlms'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'syscom_meli_queues.mlm';
        }

        if ($capabilities['syscom_products_modelo'] ?? false) {
            if ($skus !== []) {
                foreach ($fetchRows('syscom_products', 'modelo', $skus, ['modelo']) as $r) {
                    $k = $norm($r['modelo'] ?? null);
                    if ($k !== '') {
                        $maps['syscom_product_models'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'syscom_products.modelo';
        }

        if ($capabilities['inventory_products_sku'] ?? false) {
            if ($skus !== []) {
                foreach ($fetchRows('inventory_products', 'sku', $skus, ['sku']) as $r) {
                    $k = $norm($r['sku'] ?? null);
                    if ($k !== '') {
                        $maps['inventory_skus'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'inventory_products.sku';
        }

        if ($capabilities['inventory_channel_links_external_listing_id'] ?? false) {
            if ($mlms !== []) {
                foreach ($fetchRows('inventory_channel_links', 'external_listing_id', $mlms, ['external_listing_id']) as $r) {
                    $k = $norm($r['external_listing_id'] ?? null);
                    if ($k !== '') {
                        $maps['inventory_external_listing_ids'][$k] = true;
                    }
                }
            }
        } else {
            $maps['unavailable_sources'][] = 'inventory_channel_links.external_listing_id';
        }

        return $maps;
    }

    /**
     * Clasifica una orden en memoria usando mapas precargados (0 consultas SQL adicionales, sin inferencia sin evidencia).
     *
     * @param  list<array{item_id:?string,sku:?string,quantity:int}>  $items
     * @param  array<string, mixed>  $catalogMaps
     * @return array{channel:string,item_channels:list<string>,commercial_sold:int,physical_sold:?int,items_breakdown:list<array{item_id:?string,commercial_sold:int,physical_sold:?int,returned_ml:?int}>}
     */
    public static function classifyOrderFromPreloadedMaps(
        array $items,
        bool $hasSyscomMeta,
        array $catalogMaps,
    ): array {
        $itemChannels = [];
        $commercialSold = 0;
        $physicalSold = 0;
        $physicalUnknown = false;
        $itemsBreakdown = [];

        foreach ($items as $item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $commercialSold += $qty;
            $sku = trim((string) ($item['sku'] ?? ''));
            $mlm = trim((string) ($item['item_id'] ?? ''));
            $skuKey = mb_strtoupper($sku);
            $mlmKey = mb_strtoupper($mlm);

            $ch = 'sin_evidencia_catalogo';
            $pieces = 1;

            $compTipo = null;
            $isCompound = false;
            if ($mlmKey !== '' && array_key_exists($mlmKey, $catalogMaps['compuestos_by_mlm'] ?? [])) {
                $isCompound = true;
                $compTipo = $catalogMaps['compuestos_by_mlm'][$mlmKey];
            } elseif ($skuKey !== '' && array_key_exists($skuKey, $catalogMaps['compuestos_by_sku'] ?? [])) {
                $isCompound = true;
                $compTipo = $catalogMaps['compuestos_by_sku'][$skuKey];
            }

            if ($isCompound) {
                $ch = 'llantas';
                $pieces = self::resolveCompoundPieces($compTipo);
                if ($pieces === null) {
                    $physicalUnknown = true;
                }
            } elseif (
                ($skuKey !== '' && isset($catalogMaps['llantas_skus'][$skuKey]))
                || ($mlmKey !== '' && isset($catalogMaps['llantas_mlms'][$mlmKey]))
                || ($skuKey !== '' && isset($catalogMaps['llanta_alias_skus'][$skuKey]))
            ) {
                $ch = 'llantas';
            } elseif (
                $hasSyscomMeta
                || ($mlmKey !== '' && isset($catalogMaps['syscom_queue_mlms'][$mlmKey]))
                || ($skuKey !== '' && isset($catalogMaps['syscom_product_models'][$skuKey]))
                || preg_match('/^SYSCOM-(\d+)(?:-(2|4))?$/i', $sku) === 1
            ) {
                $ch = 'syscom';
                if (preg_match('/^SYSCOM-\d+-(2|4)$/i', $sku, $mk) === 1) {
                    $pieces = (int) $mk[1];
                }
            } elseif (
                ($skuKey !== '' && isset($catalogMaps['inventory_skus'][$skuKey]))
                || ($mlmKey !== '' && isset($catalogMaps['inventory_external_listing_ids'][$mlmKey]))
            ) {
                $ch = 'otro_catalogo';
            }

            $itemChannels[$ch] = true;
            $itemPhys = $pieces !== null ? ($qty * $pieces) : null;
            if ($itemPhys !== null && ! $physicalUnknown) {
                $physicalSold += $itemPhys;
            }

            $itemsBreakdown[] = [
                'item_id' => $mlm !== '' ? $mlm : null,
                'commercial_sold' => $qty,
                'physical_sold' => $itemPhys,
                'returned_ml' => null,
            ];
        }

        $uniqueChannels = array_keys($itemChannels);
        $channel = count($uniqueChannels) === 1
            ? $uniqueChannels[0]
            : (count($uniqueChannels) > 1 ? 'mixed' : ($hasSyscomMeta ? 'syscom' : 'sin_evidencia_catalogo'));

        return [
            'channel' => $channel,
            'item_channels' => $uniqueChannels,
            'commercial_sold' => max(1, $commercialSold),
            'physical_sold' => $physicalUnknown ? null : max(1, $physicalSold),
            'items_breakdown' => $itemsBreakdown,
        ];
    }

    /**
     * Resuelve piezas físicas únicamente desde tipos de compuesto reconocidos.
     * Si el tipo es desconocido, devuelve null (jamás infiere desde producto_compuestos.stock).
     */
    public static function resolveCompoundPieces(?string $tipo): ?int
    {
        $normalized = mb_strtolower(trim((string) ($tipo ?? '')));

        return match ($normalized) {
            'par' => 2,
            'juego4' => 4,
            default => null,
        };
    }

    /**
     * Ejecuta una solicitud HTTP GET validada, aislada por (account_id, provider) y acotada al presupuesto temporal restante.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @return array{ok:bool,http_status:?int,provider:string,availability:string,reason:?string,is_partial_206:bool,data:?array<string,mixed>,timeout_used:?int}
     */
    public function safeGet(
        int $accountId,
        string $token,
        string $url,
        array $query = [],
        array $headers = [],
    ): array {
        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = (string) ($parsed['path'] ?? '/');

        if ($scheme !== 'https' || ! isset(self::ALLOWED_HOSTS[$host])) {
            $this->addFinancialGap("Host/esquema no autorizado rechazado en {$path}.");

            return [
                'ok' => false,
                'http_status' => null,
                'provider' => 'disallowed',
                'availability' => 'no_disponible_host_no_autorizado',
                'reason' => 'Host o esquema no autorizado para diagnóstico READ-ONLY.',
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        $provider = self::ALLOWED_HOSTS[$host];
        $blockKey = "{$accountId}:{$provider}";

        if ($provider === self::PROVIDER_MP && ! $this->probeMp) {
            return [
                'ok' => false,
                'http_status' => null,
                'provider' => $provider,
                'availability' => 'omitido_mp_no_autorizado',
                'reason' => 'Mercado Pago deshabilitado en modo piloto.',
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        if (isset($this->blockedByAccountProvider[$blockKey])) {
            $this->addFinancialGap("Consulta omitida por proveedor bloqueado ({$blockKey}) en {$path}.");

            return [
                'ok' => false,
                'http_status' => null,
                'provider' => $provider,
                'availability' => 'no_disponible_proveedor_bloqueado',
                'reason' => $this->blockedByAccountProvider[$blockKey],
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        if ($this->rateLimitTriggered) {
            return [
                'ok' => false,
                'http_status' => 429,
                'provider' => $provider,
                'availability' => 'omitido_por_rate_limit_429',
                'reason' => 'Ejecución detenida inmediatamente tras HTTP 429 previo (sin reintentos ni rotación).',
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        $remaining = $this->remainingSeconds();
        if ($remaining < 1.0) {
            $this->addExecutionGap("Tiempo máximo global ({$this->maxSeconds}s) alcanzado antes de {$path}.");

            return [
                'ok' => false,
                'http_status' => null,
                'provider' => $provider,
                'availability' => 'no_disponible_tiempo_maximo_alcanzado',
                'reason' => "Se alcanzó el tiempo máximo global de {$this->maxSeconds}s.",
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        if ($this->httpCounter >= $this->maxHttpRequests) {
            $this->addExecutionGap("Límite máximo global de solicitudes HTTP ({$this->maxHttpRequests}) alcanzado antes de {$path}.");

            return [
                'ok' => false,
                'http_status' => null,
                'provider' => $provider,
                'availability' => 'no_disponible_limite_http_alcanzado',
                'reason' => "Se alcanzó el tope de {$this->maxHttpRequests} solicitudes HTTP GET.",
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        // Pausa acotada al presupuesto temporal restante
        if ($this->httpCounter > 0 && $this->delayMs > 0) {
            $sleepSeconds = $this->delayMs / 1000.0;
            if (($this->remainingSeconds() - $sleepSeconds) < 1.0) {
                $this->addExecutionGap("Presupuesto temporal insuficiente para pausa previa a {$path}.");

                return [
                    'ok' => false,
                    'http_status' => null,
                    'provider' => $provider,
                    'availability' => 'no_disponible_tiempo_maximo_alcanzado',
                    'reason' => "Presupuesto temporal insuficiente ({$this->maxSeconds}s).",
                    'is_partial_206' => false,
                    'data' => null,
                    'timeout_used' => null,
                ];
            }
            usleep($this->delayMs * 1000);
        }

        $remainingAfterPause = $this->remainingSeconds();
        if ($remainingAfterPause < 1.0) {
            $this->addExecutionGap("Tiempo máximo global ({$this->maxSeconds}s) agotado tras pausa.");

            return [
                'ok' => false,
                'http_status' => null,
                'provider' => $provider,
                'availability' => 'no_disponible_tiempo_maximo_alcanzado',
                'reason' => "Se alcanzó el tiempo máximo global de {$this->maxSeconds}s.",
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => null,
            ];
        }

        $reqTimeout = max(1, min(15, (int) floor($remainingAfterPause)));
        $reqConnectTimeout = max(1, min(5, $reqTimeout));

        $this->httpCounter++;
        $rawResp = ($this->httpTransport)($url, $token, $query, $headers, $reqConnectTimeout, $reqTimeout);
        $status = $rawResp['status'] ?? null;
        $body = (string) ($rawResp['body'] ?? '');
        $exceptionClass = $rawResp['exception_class'] ?? null;
        $isPartial206 = ($status === 206);
        $observedAt = gmdate('Y-m-d\TH:i:s\Z');
        $retryAfterSanitized = self::sanitizeRetryAfter(isset($rawResp['retry_after']) ? (string) $rawResp['retry_after'] : null);

        $this->httpAuditLog[] = [
            'seq' => $this->httpCounter,
            'observed_at' => $observedAt,
            'account_id' => $accountId,
            'provider' => $provider,
            'host' => $host,
            'path' => $path,
            'query_keys' => array_keys($query),
            'timeout_used' => $reqTimeout,
            'http_status' => $status ?? ($exceptionClass !== null ? 'EXCEPTION' : 'UNKNOWN'),
            'is_partial_206' => $isPartial206,
            'retry_after' => $retryAfterSanitized,
        ];

        if ($exceptionClass !== null) {
            $this->addFinancialGap("Error de transporte ({$exceptionClass}) en {$path}.");

            return [
                'ok' => false,
                'http_status' => null,
                'provider' => $provider,
                'availability' => 'no_disponible_error_transporte',
                'reason' => "Error de red/transporte ({$exceptionClass}); detalle omitido por seguridad.",
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($status !== null && $status >= 300 && $status < 400) {
            $this->addFinancialGap("Redirección HTTP {$status} bloqueada en {$path}.");

            return [
                'ok' => false,
                'http_status' => $status,
                'provider' => $provider,
                'availability' => 'no_disponible_redireccion_bloqueada',
                'reason' => "Redirección HTTP {$status} bloqueada por política de seguridad.",
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($status === 401) {
            $reason = $provider === self::PROVIDER_MP
                ? 'HTTP 401 en Mercado Pago (sin autorización MP; no implica token ML vencido).'
                : 'HTTP 401 en Mercado Libre (token ML vencido o revocado; NO se renueva en READ-ONLY).';
            $this->blockedByAccountProvider[$blockKey] = $reason;
            $this->addFinancialGap("Cuenta {$accountId} bloqueada en {$provider} por HTTP 401.");

            return [
                'ok' => false,
                'http_status' => 401,
                'provider' => $provider,
                'availability' => $provider === self::PROVIDER_MP ? 'no_disponible_mp_sin_permiso_401' : 'no_disponible_ml_token_vencido_401',
                'reason' => $reason,
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($status === 429) {
            $reason = "HTTP 429 Rate Limit en {$provider}; detención inmediata sin reintentos para cuenta {$accountId}.";
            $this->blockedByAccountProvider[$blockKey] = $reason;
            $this->rateLimitTriggered = true;
            $this->rateLimitEvents[] = [
                'observed_at' => $observedAt,
                'account_id' => $accountId,
                'provider' => $provider,
                'path' => $path,
                'http_status' => 429,
                'retry_after' => $retryAfterSanitized,
            ];
            $this->addExecutionGap($reason);
            $this->addFinancialGap($reason);

            return [
                'ok' => false,
                'http_status' => 429,
                'provider' => $provider,
                'availability' => 'no_disponible_rate_limit_429',
                'reason' => $reason,
                'retry_after' => $retryAfterSanitized,
                'observed_at' => $observedAt,
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($status === 403 || $status === 404) {
            $this->addFinancialGap("HTTP {$status} en {$provider} ({$path}); no equivale a cargo $0.");

            return [
                'ok' => false,
                'http_status' => $status,
                'provider' => $provider,
                'availability' => "no_disponible_http_{$status}",
                'reason' => "HTTP {$status} en {$provider} (NO interpretar como cargo $0).",
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($status === null || $status < 200 || $status >= 300) {
            $this->addFinancialGap("HTTP ".($status ?? 'unknown')." en {$provider} ({$path}).");

            return [
                'ok' => false,
                'http_status' => $status,
                'provider' => $provider,
                'availability' => 'no_disponible_http_'.($status ?? 'unknown'),
                'reason' => 'Respuesta HTTP no exitosa.',
                'is_partial_206' => false,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if (trim($body) === '') {
            $this->addFinancialGap("Respuesta vacía en {$path} (no confirma ausencia de cargos).");

            return [
                'ok' => false,
                'http_status' => $status,
                'provider' => $provider,
                'availability' => 'respuesta_vacia_no_confirma_ausencia',
                'reason' => 'Respuesta HTTP exitosa pero con cuerpo vacío; no confirma ausencia de cargos.',
                'is_partial_206' => $isPartial206,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            $this->addFinancialGap("JSON inválido en {$path}.");

            return [
                'ok' => false,
                'http_status' => $status,
                'provider' => $provider,
                'availability' => 'no_disponible_json_invalido',
                'reason' => 'Cuerpo JSON inválido o no estructurado.',
                'is_partial_206' => $isPartial206,
                'data' => null,
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($decoded === []) {
            $this->addFinancialGap("JSON vacío [] en {$path} (no confirma ausencia de cargos).");

            return [
                'ok' => true,
                'http_status' => $status,
                'provider' => $provider,
                'availability' => 'respuesta_vacia_no_confirma_ausencia',
                'reason' => 'JSON vacío []; no confirma ausencia de cargos.',
                'is_partial_206' => $isPartial206,
                'data' => [],
                'timeout_used' => $reqTimeout,
            ];
        }

        if ($isPartial206) {
            $this->addFinancialGap("HTTP 206 Partial Content recibido en {$path}.");
        }

        return [
            'ok' => true,
            'http_status' => $status,
            'provider' => $provider,
            'availability' => $isPartial206 ? 'incompleto_http_206' : 'disponible',
            'reason' => $isPartial206 ? 'HTTP 206 Partial Content: datos incompletos.' : null,
            'is_partial_206' => $isPartial206,
            'data' => $decoded,
            'timeout_used' => $reqTimeout,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchOutboundShippingCost(int $accountId, string $token, string $shippingId): array
    {
        $key = "{$accountId}:{$shippingId}";
        if (isset($this->shippingCostCache[$key])) {
            return [...$this->shippingCostCache[$key], 'from_dedup_cache' => true];
        }

        $resp = $this->safeGet(
            $accountId,
            $token,
            'https://api.mercadolibre.com/shipments/'.rawurlencode($shippingId).'/costs',
            [],
            ['X-Format-New' => 'true']
        );

        $filtered = [
            'http_status' => $resp['http_status'],
            'availability' => $resp['availability'],
            'is_partial_206' => $resp['is_partial_206'],
            'reason' => $resp['reason'],
            'from_dedup_cache' => false,
            'data' => $resp['ok'] && is_array($resp['data']) && $resp['data'] !== []
                ? self::allowlistShipmentCosts($resp['data'])
                : null,
        ];

        $this->shippingCostCache[$key] = $filtered;

        return $filtered;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchClaimFinancialBundle(int $accountId, string $token, string $claimId): array
    {
        $key = "{$accountId}:{$claimId}";
        if (isset($this->claimCache[$key])) {
            return [...$this->claimCache[$key], 'from_dedup_cache' => true];
        }

        $claimResp = $this->safeGet($accountId, $token, 'https://api.mercadolibre.com/post-purchase/v1/claims/'.rawurlencode($claimId));
        $returnCostResp = $this->safeGet($accountId, $token, 'https://api.mercadolibre.com/post-purchase/v1/claims/'.rawurlencode($claimId).'/charges/return-cost');
        $returnsV2Resp = $this->safeGet($accountId, $token, 'https://api.mercadolibre.com/post-purchase/v2/claims/'.rawurlencode($claimId).'/returns');
        $changesResp = $this->safeGet($accountId, $token, 'https://api.mercadolibre.com/post-purchase/v1/claims/'.rawurlencode($claimId).'/changes');

        $bundle = [
            'claim_id' => $claimId,
            'from_dedup_cache' => false,
            'claim_api' => [
                'http_status' => $claimResp['http_status'],
                'availability' => $claimResp['availability'],
                'is_partial_206' => $claimResp['is_partial_206'],
                'data' => $claimResp['ok'] && is_array($claimResp['data']) && $claimResp['data'] !== [] ? self::allowlistClaim($claimResp['data']) : null,
            ],
            'return_cost_api' => [
                'http_status' => $returnCostResp['http_status'],
                'availability' => $returnCostResp['availability'],
                'is_partial_206' => $returnCostResp['is_partial_206'],
                'data' => $returnCostResp['ok'] && is_array($returnCostResp['data']) && $returnCostResp['data'] !== [] ? self::allowlistReturnCost($returnCostResp['data']) : null,
            ],
            'returns_v2_api' => [
                'http_status' => $returnsV2Resp['http_status'],
                'availability' => $returnsV2Resp['availability'],
                'is_partial_206' => $returnsV2Resp['is_partial_206'],
                'data' => $returnsV2Resp['ok'] && is_array($returnsV2Resp['data']) && $returnsV2Resp['data'] !== [] ? self::allowlistReturnsV2($returnsV2Resp['data']) : null,
            ],
            'changes_api' => [
                'http_status' => $changesResp['http_status'],
                'availability' => $changesResp['availability'],
                'is_partial_206' => $changesResp['is_partial_206'],
                'data' => $changesResp['ok'] && is_array($changesResp['data']) && $changesResp['data'] !== [] ? self::allowlistChanges($changesResp['data']) : null,
            ],
        ];

        $this->claimCache[$key] = $bundle;

        return $bundle;
    }

    /**
     * @param  list<string>  $orderIds
     * @return array{meta:array<string,mixed>,by_order:array<string,list<array<string,mixed>>>,unlinked_rows:list<array<string,mixed>>}
     */
    public function fetchBillingOrderDetails(int $accountId, string $token, array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('trim', $orderIds), static fn (string $v): bool => $v !== '')));
        if ($orderIds === []) {
            return ['meta' => ['availability' => 'no_aplicable', 'rows_received' => 0, 'unlinked_rows_count' => 0], 'by_order' => [], 'unlinked_rows' => []];
        }

        $resp = $this->safeGet(
            $accountId,
            $token,
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details',
            ['order_ids' => implode(',', array_slice($orderIds, 0, 60))]
        );

        $extracted = self::extractBillingRows($resp['ok'] && is_array($resp['data']) ? $resp['data'] : []);

        if ($resp['ok'] && $extracted['total_rows'] === 0) {
            $this->addFinancialGap("Billing order/details para cuenta {$accountId} no devolvió movimientos reconocidos.");
        }
        if ($extracted['unlinked_rows'] !== []) {
            $this->addFinancialGap("Billing order/details para cuenta {$accountId} devolvió ".count($extracted['unlinked_rows']).' movimientos sin order_id.');
        }

        return [
            'meta' => [
                'http_status' => $resp['http_status'],
                'availability' => $resp['ok'] && $extracted['total_rows'] === 0 ? 'sin_movimientos_reconocidos' : $resp['availability'],
                'is_partial_206' => $resp['is_partial_206'],
                'reason' => $resp['reason'],
                'rows_received' => $extracted['total_rows'],
                'unlinked_rows_count' => count($extracted['unlinked_rows']),
            ],
            'by_order' => $extracted['by_order'],
            'unlinked_rows' => $extracted['unlinked_rows'],
        ];
    }

    /**
     * Consulta acotada por periodo de facturación preservando TODOS los metadatos y filas no vinculadas.
     *
     * @param  list<string>  $orderIds
     * @return array{period_key:string,status:string,meta:array<string,mixed>,by_order:array<string,list<array<string,mixed>>>,unlinked_rows:list<array<string,mixed>>}
     */
    public function fetchBillingPeriodOrderDetails(int $accountId, string $token, string $periodKey, array $orderIds, int $maxPages = 2): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('trim', $orderIds), static fn (string $v): bool => $v !== '')));
        if ($orderIds === [] || ! preg_match('/^\d{4}-\d{2}-01$/', $periodKey)) {
            return [
                'period_key' => $periodKey,
                'status' => 'omitted_invalid',
                'meta' => ['availability' => 'no_aplicable', 'rows_received' => 0, 'unlinked_rows_count' => 0, 'truncated_pagination' => false],
                'by_order' => [],
                'unlinked_rows' => [],
            ];
        }

        $byOrder = [];
        $unlinkedAll = [];
        $totalRows = 0;
        $offset = 0;
        $limit = 150;
        $pagesFetched = 0;
        $truncated = false;
        $lastMeta = [
            'http_status' => null,
            'availability' => 'no_aplicable',
            'is_partial_206' => false,
            'reason' => null,
            'pages_fetched' => 0,
            'truncated_pagination' => false,
            'rows_received' => 0,
            'unlinked_rows_count' => 0,
        ];

        do {
            $resp = $this->safeGet(
                $accountId,
                $token,
                'https://api.mercadolibre.com/billing/integration/periods/key/'.rawurlencode($periodKey).'/group/ML/order/details',
                [
                    'order_ids' => implode(',', array_slice($orderIds, 0, 60)),
                    'limit' => $limit,
                    'offset' => $offset,
                ]
            );
            $pagesFetched++;
            $lastMeta['http_status'] = $resp['http_status'];
            $lastMeta['availability'] = $resp['availability'];
            $lastMeta['is_partial_206'] = $resp['is_partial_206'];
            $lastMeta['reason'] = $resp['reason'];
            $lastMeta['pages_fetched'] = $pagesFetched;

            if (! $resp['ok'] || ! is_array($resp['data'])) {
                break;
            }

            $extracted = self::extractBillingRows($resp['data']);
            $totalRows += $extracted['total_rows'];
            foreach ($extracted['by_order'] as $oid => $rows) {
                foreach ($rows as $row) {
                    $byOrder[$oid][] = $row;
                }
            }
            foreach ($extracted['unlinked_rows'] as $uRow) {
                $unlinkedAll[] = $uRow;
            }

            $total = isset($resp['data']['paging']['total']) && is_numeric($resp['data']['paging']['total'])
                ? (int) $resp['data']['paging']['total']
                : 0;
            $offset += $limit;

            if ($total > $offset && $pagesFetched >= $maxPages) {
                $truncated = true;
                $this->addFinancialGap("Paginación de Billing periodo {$periodKey} truncada en {$maxPages} páginas (total={$total}).");
                break;
            }
        } while ($total > $offset && $pagesFetched < $maxPages);

        if ($unlinkedAll !== []) {
            $this->addFinancialGap("Billing periodo {$periodKey} (cuenta {$accountId}) devolvió ".count($unlinkedAll).' movimientos sin order_id.');
        }

        $lastMeta['truncated_pagination'] = $truncated;
        $lastMeta['rows_received'] = $totalRows;
        $lastMeta['unlinked_rows_count'] = count($unlinkedAll);

        return [
            'period_key' => $periodKey,
            'status' => 'queried',
            'meta' => $lastMeta,
            'by_order' => $byOrder,
            'unlinked_rows' => $unlinkedAll,
        ];
    }

    /**
     * Extrae filas de Billing ML preservando identificadores y tipos anidados en charge_info / sales_info / shipping_info / payment_info.
     *
     * @param  array<string, mixed>  $payload
     * @return array{total_rows:int,by_order:array<string,list<array<string,mixed>>>,unlinked_rows:list<array<string,mixed>>}
     */
    public static function extractBillingRows(array $payload): array
    {
        $rawList = [];
        if (isset($payload['results']) && is_array($payload['results'])) {
            $rawList = $payload['results'];
        } elseif (isset($payload['data']) && is_array($payload['data'])) {
            $rawList = $payload['data'];
        } elseif (array_is_list($payload)) {
            $rawList = $payload;
        } elseif (isset($payload['order_id']) || isset($payload['order_info']) || isset($payload['sales_info']) || isset($payload['details']) || isset($payload['payment_info'])) {
            $rawList = [$payload];
        }

        $byOrder = [];
        $unlinked = [];
        $totalRows = 0;

        foreach ($rawList as $row) {
            if (! is_array($row)) {
                continue;
            }
            $totalRows++;
            $allowed = self::allowlistBillingRow($row);
            $orderId = $allowed['order_id'];

            if ($orderId !== null && $orderId !== '') {
                $byOrder[$orderId][] = $allowed;
            } else {
                $unlinked[] = $allowed;
            }
        }

        return [
            'total_rows' => $totalRows,
            'by_order' => $byOrder,
            'unlinked_rows' => $unlinked,
        ];
    }

    /**
     * Separa estrictamente alcance autorizado, alcance informado por ML y recepción física,
     * validando consistencia de cantidades comerciales, físicas y por artículo.
     *
     * @param  list<array{item_id:?string,commercial_sold:int,physical_sold:?int,returned_ml:?int}>  $itemsBreakdown
     * @return array<string, mixed>
     */
    public static function buildReturnQuantities(
        int $commercialSold,
        ?int $physicalSold,
        ?int $claimedQuantity,
        ?int $authorizedReturnQty,
        ?int $returnedMlQty,
        ?int $receivedPhysicallyQty,
        bool $hasReturnEvidence,
        array $itemsBreakdown = [],
    ): array {
        $inconsistencies = [];

        if ($commercialSold <= 0) {
            $inconsistencies[] = 'commercial_sold_non_positive';
        }
        if ($physicalSold !== null && $physicalSold < $commercialSold) {
            $inconsistencies[] = 'physical_less_than_commercial';
        }
        if ($claimedQuantity !== null && ($claimedQuantity < 0 || $claimedQuantity > $commercialSold)) {
            $inconsistencies[] = 'claimed_quantity_out_of_bounds';
        }
        if ($authorizedReturnQty !== null && ($authorizedReturnQty < 0 || $authorizedReturnQty > $commercialSold)) {
            $inconsistencies[] = 'authorized_return_out_of_bounds';
        }
        if ($returnedMlQty !== null && ($returnedMlQty < 0 || $returnedMlQty > $commercialSold)) {
            $inconsistencies[] = 'returned_ml_out_of_bounds';
        }
        if ($receivedPhysicallyQty !== null && $physicalSold !== null && ($receivedPhysicallyQty < 0 || $receivedPhysicallyQty > $physicalSold)) {
            $inconsistencies[] = 'received_physically_out_of_bounds';
        }
        if ($receivedPhysicallyQty !== null && $physicalSold === null) {
            $inconsistencies[] = 'received_physically_without_known_physical_sold';
        }

        foreach ($itemsBreakdown as $idx => $itemRow) {
            $cSold = (int) ($itemRow['commercial_sold'] ?? 0);
            $rMl = $itemRow['returned_ml'] ?? null;
            if ($rMl !== null && ($rMl < 0 || $rMl > $cSold)) {
                $inconsistencies[] = "item_{$idx}_returned_ml_exceeds_sold";
            }
        }

        $classifyScope = static function (?int $qty, int $base, string $prefix, array $issues, bool $active): string {
            if (! $active) {
                return 'no_aplicable';
            }
            if ($issues !== []) {
                return 'inconsistente';
            }
            if ($qty === null || $qty <= 0 || $base <= 0) {
                return 'indeterminada';
            }

            return $qty < $base ? "parcial_{$prefix}" : "total_{$prefix}";
        };

        $authorizedScope = $classifyScope($authorizedReturnQty, $commercialSold, 'autorizada', $inconsistencies, $hasReturnEvidence);
        $mlReturnedScope = $classifyScope($returnedMlQty, $commercialSold, 'informada_ml', $inconsistencies, $hasReturnEvidence);

        if (! $hasReturnEvidence) {
            $physicalScope = 'no_aplicable';
        } elseif ($inconsistencies !== []) {
            $physicalScope = 'inconsistente';
        } elseif ($receivedPhysicallyQty === null) {
            $physicalScope = 'no_disponible';
        } elseif ($physicalSold === null || $physicalSold <= 0) {
            $physicalScope = 'indeterminada';
        } else {
            $physicalScope = $receivedPhysicallyQty < $physicalSold ? 'confirmada_parcial' : 'confirmada_total';
        }

        return [
            'quantity_commercial_sold' => $commercialSold,
            'quantity_physical_sold' => $physicalSold,
            'quantity_claimed' => $claimedQuantity,
            'quantity_authorized_return' => $authorizedReturnQty,
            'quantity_returned_ml' => $returnedMlQty,
            'quantity_received_physically' => $receivedPhysicallyQty,
            'authorized_scope' => $authorizedScope,
            'ml_returned_scope' => $mlReturnedScope,
            'physical_receipt_scope' => $physicalScope,
            'has_inconsistencies' => $inconsistencies !== [],
            'inconsistencies' => $inconsistencies,
            'items_breakdown' => $itemsBreakdown,
        ];
    }

    /**
     * Valida la ruta de salida en modo estrictamente solo lectura (sin crear ni borrar archivos).
     * Rechaza rutas vacías, enlaces simbólicos, rutas dentro de httpdocs y archivos ya existentes.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function validateOutputPath(string $outputPath, string $appRoot): array
    {
        $trimmed = trim($outputPath);
        if ($trimmed === '') {
            return ['ok' => false, 'error' => 'Ruta de salida vacía.'];
        }

        if (is_link($trimmed)) {
            return ['ok' => false, 'error' => 'Prohibido escribir en enlaces simbólicos.'];
        }

        $dir = dirname($trimmed);
        if (is_link($dir)) {
            return ['ok' => false, 'error' => 'Prohibido escribir dentro de un directorio que es enlace simbólico.'];
        }

        $realDir = realpath($dir);
        if ($realDir === false || ! is_dir($realDir)) {
            return ['ok' => false, 'error' => "El directorio de salida no existe: {$dir}"];
        }

        $realRoot = realpath(rtrim($appRoot, '/\\'));
        if ($realRoot !== false) {
            $cmpDir = rtrim(str_replace('\\', '/', $realDir), '/').'/';
            $cmpRoot = rtrim(str_replace('\\', '/', $realRoot), '/').'/';
            if (str_starts_with(strtolower($cmpDir), strtolower($cmpRoot))) {
                return ['ok' => false, 'error' => 'Prohibido guardar archivos de diagnóstico dentro de httpdocs/app-root.'];
            }
        } else {
            $normOut = str_replace('\\', '/', $trimmed);
            $normRoot = rtrim(str_replace('\\', '/', $appRoot), '/').'/';
            if (str_starts_with(strtolower($normOut), strtolower($normRoot))) {
                return ['ok' => false, 'error' => 'Prohibido guardar archivos de diagnóstico dentro de httpdocs/app-root.'];
            }
        }

        if (file_exists($trimmed)) {
            return ['ok' => false, 'error' => "El archivo de salida ya existe ({$trimmed}); la sobrescritura está deshabilitada."];
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * Crea el archivo de salida exclusivamente con umask(0077) + fopen('xb') (sin sobrescritura ni symlinks).
     *
     * @param  array<string, mixed>  $report
     * @return array{ok:bool,bytes:int,error:?string}
     */
    public static function writeReportSafely(array $report, string $outputPath, string $appRoot): array
    {
        $validation = self::validateOutputPath($outputPath, $appRoot);
        if (! $validation['ok']) {
            return ['ok' => false, 'bytes' => 0, 'error' => $validation['error']];
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || json_last_error() !== JSON_ERROR_NONE) {
            return ['ok' => false, 'bytes' => 0, 'error' => 'Error al codificar JSON: '.json_last_error_msg()];
        }

        $payload = $json.PHP_EOL;
        $expectedBytes = strlen($payload);
        $oldUmask = umask(0077);
        $handle = false;

        try {
            $handle = @fopen($outputPath, 'xb');
            if ($handle === false) {
                return ['ok' => false, 'bytes' => 0, 'error' => "No se pudo crear de forma exclusiva el archivo {$outputPath}."];
            }

            $written = fwrite($handle, $payload);
            $flushed = fflush($handle);
            fclose($handle);
            $handle = false;

            if ($written === false || $written !== $expectedBytes || ! $flushed) {
                return ['ok' => false, 'bytes' => (int) ($written ?: 0), 'error' => "Escritura incompleta en {$outputPath}."];
            }

            @chmod($outputPath, 0600);

            return ['ok' => true, 'bytes' => $written, 'error' => null];
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            umask($oldUmask);
        }
    }

    // =========================================================================
    // ALLOWLISTS ESTRICTAS DE PRIVACIDAD (por tipo y contenido)
    // =========================================================================

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function allowlistShipmentCosts(array $data): array
    {
        $senders = [];
        foreach ((array) ($data['senders'] ?? []) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $senders[] = [
                'cost' => self::numOrNull($s['cost'] ?? null),
                'compensation' => self::numOrNull($s['compensation'] ?? null),
                'save' => self::numOrNull($s['save'] ?? null),
                'discounts' => self::allowlistDiscounts($s['discounts'] ?? []),
            ];
        }

        $receiver = is_array($data['receiver'] ?? null) ? [
            'cost' => self::numOrNull($data['receiver']['cost'] ?? null),
            'save' => self::numOrNull($data['receiver']['save'] ?? null),
            'discounts' => self::allowlistDiscounts($data['receiver']['discounts'] ?? []),
        ] : null;

        return [
            'currency_id' => self::codeOrNull($data['currency_id'] ?? null),
            'gross_amount' => self::numOrNull($data['gross_amount'] ?? null),
            'senders' => $senders,
            'receiver' => $receiver,
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function allowlistReturnCost(array $data): array
    {
        $rawPayer = is_string($data['payer'] ?? null)
            ? $data['payer']
            : (is_array($data['payer'] ?? null) ? ($data['payer']['role'] ?? $data['payer']['type'] ?? null) : null);

        $payerRole = null;
        if (is_string($rawPayer)) {
            $norm = mb_strtolower(trim($rawPayer));
            if (in_array($norm, self::ALLOWED_PAYER_ROLES, true)) {
                $payerRole = $norm;
            }
        }

        return [
            'claim_id' => self::idOrNull($data['claim_id'] ?? null),
            'currency_id' => self::codeOrNull($data['currency_id'] ?? null),
            'amount' => self::numOrNull($data['amount'] ?? null),
            'base_amount' => self::numOrNull($data['base_amount'] ?? null),
            'amount_usd' => self::numOrNull($data['amount_usd'] ?? null),
            'status' => self::codeOrNull($data['status'] ?? null),
            'payer_role' => $payerRole,
            'reason_code' => self::codeOrNull($data['reason'] ?? null),
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function allowlistClaim(array $data): array
    {
        $related = [];
        foreach ((array) ($data['related_entities'] ?? []) as $rel) {
            if (is_string($rel)) {
                $code = self::codeOrNull($rel);
                if ($code !== null) {
                    $related[] = ['entity' => $code];
                }
            } elseif (is_array($rel)) {
                $related[] = [
                    'id' => self::idOrNull($rel['id'] ?? null),
                    'type' => self::codeOrNull($rel['type'] ?? $rel['name'] ?? null),
                ];
            }
        }

        $res = is_array($data['resolution'] ?? null) ? [
            'reason_code' => self::codeOrNull($data['resolution']['reason'] ?? null),
            'date_created' => self::dateStrOrNull($data['resolution']['date_created'] ?? null),
            'benefited' => is_array($data['resolution']['benefited'] ?? null)
                ? array_values(array_filter(array_map([self::class, 'codeOrNull'], $data['resolution']['benefited'])))
                : null,
            'closed_by' => self::codeOrNull($data['resolution']['closed_by'] ?? null),
            'applied_coverage' => isset($data['resolution']['applied_coverage']) ? (bool) $data['resolution']['applied_coverage'] : null,
        ] : null;

        return [
            'id' => self::idOrNull($data['id'] ?? null),
            'type' => self::codeOrNull($data['type'] ?? null),
            'stage' => self::codeOrNull($data['stage'] ?? null),
            'status' => self::codeOrNull($data['status'] ?? null),
            'reason_id' => self::codeOrNull($data['reason_id'] ?? null),
            'fulfilled' => isset($data['fulfilled']) ? (bool) $data['fulfilled'] : null,
            'claimed_quantity' => is_numeric($data['claimed_quantity'] ?? null) ? (int) $data['claimed_quantity'] : null,
            'date_created' => self::dateStrOrNull($data['date_created'] ?? null),
            'last_updated' => self::dateStrOrNull($data['last_updated'] ?? null),
            'resolution' => $res,
            'related_entities' => $related,
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function allowlistReturnsV2(array $data): array
    {
        $orders = [];
        foreach ((array) ($data['orders'] ?? []) as $o) {
            if (! is_array($o)) {
                continue;
            }
            $orders[] = [
                'order_id' => self::idOrNull($o['order_id'] ?? null),
                'item_id' => self::idOrNull($o['item_id'] ?? null),
                'quantity' => is_numeric($o['quantity'] ?? null) ? (int) $o['quantity'] : null,
                'return_quantity' => is_numeric($o['return_quantity'] ?? null) ? (int) $o['return_quantity'] : null,
            ];
        }

        // NO exportar destination.name ni textos libres de destino
        $shipments = [];
        foreach ((array) ($data['shipments'] ?? []) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $shipments[] = [
                'shipment_id' => self::idOrNull($s['shipment_id'] ?? $s['id'] ?? null),
                'status' => self::codeOrNull($s['status'] ?? null),
                'type' => self::codeOrNull($s['type'] ?? null),
            ];
        }

        return [
            'id' => self::idOrNull($data['id'] ?? null),
            'claim_id' => self::idOrNull($data['claim_id'] ?? null),
            'status' => self::codeOrNull($data['status'] ?? null),
            'subtype' => self::codeOrNull($data['subtype'] ?? null),
            'status_money' => self::codeOrNull($data['status_money'] ?? $data['money_status'] ?? null),
            'refund_at' => self::codeOrNull($data['refund_at'] ?? null),
            'date_created' => self::dateStrOrNull($data['date_created'] ?? null),
            'last_updated' => self::dateStrOrNull($data['last_updated'] ?? null),
            'orders' => $orders,
            'shipments' => $shipments,
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function allowlistChanges(array $data): array
    {
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $items[] = [
                'id' => self::idOrNull($item['id'] ?? null),
                'quantity' => is_numeric($item['quantity'] ?? null) ? (int) $item['quantity'] : null,
            ];
        }

        return [
            'id' => self::idOrNull($data['id'] ?? null),
            'status' => self::codeOrNull($data['status'] ?? null),
            'type' => self::codeOrNull($data['type'] ?? null),
            'date_created' => self::dateStrOrNull($data['date_created'] ?? null),
            'items' => $items,
        ];
    }

    /**
     * Normaliza una fila de Billing ML preservando charge_info, sales_info, shipping_info, discount_info y payment_info
     * (alineado con MeliTaxDetailsNormalizer y sin exportar descripciones libres).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function allowlistBillingRow(array $row): array
    {
        $orderId = self::idOrNull(
            $row['order_id']
            ?? ($row['order_info']['order_id'] ?? null)
            ?? ($row['sales_info']['order_id'] ?? null)
        );
        $packId = self::idOrNull(
            $row['pack_id']
            ?? ($row['sales_info']['pack_id'] ?? null)
            ?? ($row['order_info']['pack_id'] ?? null)
        );

        $details = [];
        $rawDetails = self::asObjectList($row['details'] ?? null);

        foreach ($rawDetails as $d) {
            $chargeInfo = is_array($d['charge_info'] ?? null) ? $d['charge_info'] : [];
            $salesInfo = is_array($d['sales_info'] ?? null) ? $d['sales_info'] : [];
            $discountInfo = is_array($d['discount_info'] ?? null) ? $d['discount_info'] : [];
            $shippingInfo = is_array($d['shipping_info'] ?? null) ? $d['shipping_info'] : [];

            $detailOrderId = self::idOrNull($d['order_id'] ?? ($salesInfo['order_id'] ?? null));
            if ($orderId === null && $detailOrderId !== null) {
                $orderId = $detailOrderId;
            }
            $detailPackId = self::idOrNull($d['pack_id'] ?? ($salesInfo['pack_id'] ?? null));
            if ($packId === null && $detailPackId !== null) {
                $packId = $detailPackId;
            }

            $itemsInfo = [];
            foreach (self::asObjectList($d['items_info'] ?? null) as $it) {
                $itemsInfo[] = [
                    'item_id' => self::idOrNull($it['item_id'] ?? null),
                    'quantity' => is_numeric($it['quantity'] ?? null) ? (int) $it['quantity'] : null,
                ];
            }

            $details[] = [
                'detail_id' => self::idOrNull($d['detail_id'] ?? ($chargeInfo['detail_id'] ?? ($d['id'] ?? null))),
                'detail_type' => self::codeOrNull($d['detail_type'] ?? ($chargeInfo['detail_type'] ?? ($d['type'] ?? null))),
                'detail_sub_type' => self::codeOrNull($d['detail_sub_type'] ?? ($chargeInfo['detail_sub_type'] ?? ($d['sub_type'] ?? null))),
                'transaction_detail' => self::codeOrNull($chargeInfo['transaction_detail'] ?? null),
                'amount' => self::numOrNull($d['amount'] ?? ($chargeInfo['detail_amount'] ?? null)),
                'charge_amount' => self::numOrNull($discountInfo['charge_amount'] ?? null),
                'discount_amount' => self::numOrNull($discountInfo['discount_amount'] ?? null),
                'currency_id' => self::codeOrNull($d['currency_id'] ?? ($chargeInfo['currency_id'] ?? null)),
                'date' => self::dateStrOrNull($d['date'] ?? ($chargeInfo['creation_date_time'] ?? ($salesInfo['sale_date_time'] ?? null))),
                'order_id' => $detailOrderId,
                'pack_id' => $detailPackId,
                'shipping_id' => self::idOrNull($shippingInfo['shipping_id'] ?? ($d['shipping_id'] ?? null)),
                'items_info' => $itemsInfo,
            ];
        }

        $payments = [];
        foreach (self::asObjectList($row['payment_info'] ?? null) as $p) {
            $taxes = [];
            foreach (self::asObjectList($p['tax_details'] ?? null) as $t) {
                $taxes[] = [
                    'tax_id' => self::idOrNull($t['tax_id'] ?? null),
                    'mov_detail_code' => self::codeOrNull($t['mov_detail'] ?? null),
                    'mov_financial_entity_code' => self::codeOrNull($t['mov_financial_entity'] ?? null),
                    'tax_status' => self::codeOrNull($t['tax_status'] ?? null),
                    'original_amount' => self::numOrNull($t['original_amount'] ?? null),
                    'refunded_amount' => self::numOrNull($t['refunded_amount'] ?? null),
                ];
            }

            $payments[] = [
                'payment_id' => self::idOrNull($p['payment_id'] ?? null),
                'status' => self::codeOrNull($p['status'] ?? null),
                'date_approved' => self::dateStrOrNull($p['date_approved'] ?? null),
                'tax_details' => $taxes,
            ];
        }

        return [
            'order_id' => $orderId,
            'pack_id' => $packId,
            'site_id' => self::codeOrNull($row['site_id'] ?? null),
            'details' => $details,
            'payment_info' => $payments,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function allowlistDiscounts(mixed $discounts): array
    {
        $out = [];
        foreach (self::asObjectList($discounts) as $d) {
            $out[] = [
                'type' => self::codeOrNull($d['type'] ?? null),
                'rate' => self::numOrNull($d['rate'] ?? null),
                'promoted_amount' => self::numOrNull($d['promoted_amount'] ?? null),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function asObjectList(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }
        if (! array_is_list($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    public function getHttpCounter(): int
    {
        return $this->httpCounter;
    }

    /** @return list<array<string, mixed>> */
    public function getHttpAuditLog(): array
    {
        return $this->httpAuditLog;
    }

    public function isExecutionCompleted(): bool
    {
        return $this->executionIncompletenessReasons === [];
    }

    public function isFinancialDataComplete(): bool
    {
        return $this->executionIncompletenessReasons === [] && $this->financialIncompletenessReasons === [];
    }

    /** @return list<string> */
    public function getExecutionIncompletenessReasons(): array
    {
        return array_values(array_unique($this->executionIncompletenessReasons));
    }

    /** @return list<string> */
    public function getFinancialIncompletenessReasons(): array
    {
        return array_values(array_unique($this->financialIncompletenessReasons));
    }

    /** @return list<string> */
    public function getAllIncompletenessReasons(): array
    {
        return array_values(array_unique([
            ...$this->executionIncompletenessReasons,
            ...$this->financialIncompletenessReasons,
        ]));
    }

    /** @return array<string, string> */
    public function getBlockedProviders(): array
    {
        return $this->blockedByAccountProvider;
    }

    public function addExecutionGap(string $reason): void
    {
        $this->executionIncompletenessReasons[] = $reason;
    }

    public function addFinancialGap(string $reason): void
    {
        $this->financialIncompletenessReasons[] = $reason;
    }

    public function remainingSeconds(): float
    {
        return max(0.0, $this->maxSeconds - (($this->clock)() - $this->startedAt));
    }

    public function isTimeBudgetExceeded(): bool
    {
        return $this->remainingSeconds() < 1.0;
    }

    public function elapsedSeconds(): float
    {
        return round(($this->clock)() - $this->startedAt, 2);
    }

    private static function numOrNull(mixed $v): ?float
    {
        return is_numeric($v) ? round((float) $v, 2) : null;
    }

    /**
     * Permite únicamente códigos técnicos cortos sin espacios libres, correos ni PII.
     */
    private static function codeOrNull(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $t = trim($v);
        if ($t === '' || strlen($t) > 64) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9_.:\/-]+$/', $t) === 1 ? $t : null;
    }

    /**
     * Permite únicamente fechas ISO-8601 / timestamps técnicos.
     */
    private static function dateStrOrNull(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $t = trim($v);

        return preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $t) === 1
            ? $t
            : null;
    }

    private static function idOrNull(mixed $v): ?string
    {
        if (is_int($v) || is_string($v)) {
            $t = trim((string) $v);
            if ($t === '' || strlen($t) > 64) {
                return null;
            }

            return preg_match('/^[A-Za-z0-9_-]+$/', $t) === 1 ? $t : null;
        }

        return null;
    }

    private function defaultLaravelHttpTransport(): callable
    {
        return static function (string $url, string $token, array $query, array $headers, int $connectTimeout, int $timeout): array {
            try {
                $response = \Illuminate\Support\Facades\Http::withToken($token)
                    ->acceptJson()
                    ->withHeaders($headers)
                    ->withoutRedirecting()
                    ->connectTimeout($connectTimeout)
                    ->timeout($timeout)
                    ->get($url, $query);

                return [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'redirect_location' => $response->header('Location') ?: null,
                    'retry_after' => $response->header('Retry-After') ?: null,
                    'exception_class' => null,
                ];
            } catch (Throwable $e) {
                return [
                    'status' => null,
                    'body' => '',
                    'redirect_location' => null,
                    'exception_class' => $e::class,
                ];
            }
        };
    }

    /**
     * Valida y normaliza identificadores explícitos de órdenes (--order-ids / --order-id).
     * Exige formato numérico válido, elimina duplicados preservando orden y aplica tope máximo (12).
     *
     * @param  list<string>  $rawInputs
     * @return array{ok:bool,order_ids:list<string>,invalid_tokens:list<string>,error:?string}
     */
    public static function parseAndValidateExplicitOrderIds(array $rawInputs, int $maxAllowed = 12): array
    {
        $maxCap = max(1, min(12, $maxAllowed));
        $seen = [];
        $valid = [];
        $invalid = [];

        foreach ($rawInputs as $chunk) {
            foreach (explode(',', $chunk) as $part) {
                $token = trim($part);
                if ($token === '') {
                    continue;
                }
                if (! ctype_digit($token) || strlen($token) < 4 || strlen($token) > 30) {
                    $invalid[] = $token;
                    continue;
                }
                if (! isset($seen[$token])) {
                    $seen[$token] = true;
                    $valid[] = $token;
                }
            }
        }

        if ($invalid !== []) {
            return [
                'ok' => false,
                'order_ids' => [],
                'invalid_tokens' => $invalid,
                'error' => 'Identificadores de orden inválidos (solo dígitos de 4 a 30 caracteres): '.implode(', ', $invalid),
            ];
        }

        if ($valid === []) {
            return [
                'ok' => false,
                'order_ids' => [],
                'invalid_tokens' => [],
                'error' => 'Debe proporcionar al menos un identificador de orden válido en --order-ids.',
            ];
        }

        if (count($valid) > $maxCap) {
            return [
                'ok' => false,
                'order_ids' => [],
                'invalid_tokens' => [],
                'error' => "La selección explícita admite un máximo de {$maxCap} órdenes (solicitadas: ".count($valid).').',
            ];
        }

        return [
            'ok' => true,
            'order_ids' => $valid,
            'invalid_tokens' => [],
            'error' => null,
        ];
    }

    /**
     * Valida estrictamente --account-id / --account (entero positivo).
     *
     * @return array{ok:bool,account_id:?int,error:?string}
     */
    public static function parseAndValidateAccountId(?string $rawValue): array
    {
        if ($rawValue === null) {
            return ['ok' => true, 'account_id' => null, 'error' => null];
        }

        $trimmed = trim($rawValue);
        if ($trimmed === '' || ! ctype_digit($trimmed) || (int) $trimmed <= 0) {
            return [
                'ok' => false,
                'account_id' => null,
                'error' => "Identificador de cuenta inválido en --account-id: '{$rawValue}'. Debe ser un entero positivo.",
            ];
        }

        return ['ok' => true, 'account_id' => (int) $trimmed, 'error' => null];
    }

    /**
     * Resuelve selección explícita de órdenes detectando inexistentes y ambiguas (múltiples cuentas o filas).
     * Nunca incluye órdenes fuera de $requestedOrderIds ni órdenes ambiguas en resolved_rows.
     *
     * @param  list<string>  $requestedOrderIds
     * @param  list<array{order_id:string,meli_account_id:int|null,row:mixed}>  $matchedRows
     * @return array{
     *   resolved_rows:list<mixed>,
     *   resolved_order_ids:list<string>,
     *   missing_order_ids:list<string>,
     *   ambiguous_order_ids:list<array{order_id:string,matches_count:int,account_ids:list<int|null>,reason:string}>
     * }
     */
    public static function resolveExplicitSelection(
        array $requestedOrderIds,
        array $matchedRows,
        ?int $filterAccountId = null,
    ): array {
        $requestedMap = array_flip($requestedOrderIds);
        $grouped = [];

        foreach ($matchedRows as $entry) {
            $oid = trim((string) ($entry['order_id'] ?? ''));
            if ($oid === '' || ! isset($requestedMap[$oid])) {
                continue;
            }
            $accId = $entry['meli_account_id'] !== null ? (int) $entry['meli_account_id'] : null;
            if ($filterAccountId !== null && $accId !== $filterAccountId) {
                continue;
            }
            $grouped[$oid][] = [
                'meli_account_id' => $accId,
                'row' => $entry['row'],
            ];
        }

        $resolvedRows = [];
        $resolvedIds = [];
        $missingIds = [];
        $ambiguous = [];

        foreach ($requestedOrderIds as $oid) {
            $hits = $grouped[$oid] ?? [];
            if ($hits === []) {
                $missingIds[] = $oid;
                continue;
            }

            if (count($hits) > 1) {
                $accIds = array_values(array_unique(array_map(
                    static fn (array $h): ?int => $h['meli_account_id'],
                    $hits
                )));
                $ambiguous[] = [
                    'order_id' => $oid,
                    'matches_count' => count($hits),
                    'account_ids' => $accIds,
                    'reason' => count($accIds) > 1
                        ? 'La orden existe en múltiples cuentas; especifique --account-id para desambiguar.'
                        : 'Existen múltiples registros locales con el mismo order_id; requiere revisión manual.',
                ];
                continue;
            }

            $resolvedIds[] = $oid;
            $resolvedRows[] = $hits[0]['row'];
        }

        return [
            'resolved_rows' => $resolvedRows,
            'resolved_order_ids' => $resolvedIds,
            'missing_order_ids' => $missingIds,
            'ambiguous_order_ids' => $ambiguous,
        ];
    }
    public function isRateLimitTriggered(): bool
    {
        return $this->rateLimitTriggered;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRateLimitEvents(): array
    {
        return $this->rateLimitEvents;
    }

    /**
     * Sanitiza el encabezado Retry-After (solo segundos numéricos o HTTP-date RFC estándar; sin PII).
     */
    public static function sanitizeRetryAfter(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim($raw);
        if ($clean === '' || strlen($clean) > 64) {
            return null;
        }
        if (preg_match('/^\d{1,6}$/', $clean) === 1) {
            return $clean;
        }
        if (preg_match('/^[A-Za-z]{3},\s\d{2}\s[A-Za-z]{3}\s\d{4}\s\d{2}:\d{2}:\d{2}\sGMT$/', $clean) === 1) {
            return $clean;
        }

        return null;
    }

    /**
     * Valida y normaliza la selección incremental de fuentes (--sources / --skip-billing-period).
     *
     * @return array{ok:bool,sources:list<string>,invalid_tokens:list<string>,error:?string}
     */
    public static function parseAndValidateSources(?string $rawSources, bool $skipBillingPeriod = false): array
    {
        $allowed = ['billing_order', 'billing_period', 'shipping_costs', 'claims'];

        if ($rawSources === null || trim($rawSources) === '') {
            $selected = $allowed;
            if ($skipBillingPeriod) {
                $selected = array_values(array_diff($selected, ['billing_period']));
            }

            return ['ok' => true, 'sources' => $selected, 'invalid_tokens' => [], 'error' => null];
        }

        $seen = [];
        $valid = [];
        $invalid = [];
        foreach (explode(',', $rawSources) as $part) {
            $tok = strtolower(trim($part));
            if ($tok === '') {
                continue;
            }
            if (! in_array($tok, $allowed, true)) {
                $invalid[] = $tok;
                continue;
            }
            if (! isset($seen[$tok])) {
                $seen[$tok] = true;
                $valid[] = $tok;
            }
        }

        if ($invalid !== []) {
            return [
                'ok' => false,
                'sources' => [],
                'invalid_tokens' => $invalid,
                'error' => 'Fuentes inválidas en --sources (permitidas: '.implode(', ', $allowed).'): '.implode(', ', $invalid),
            ];
        }

        if ($skipBillingPeriod) {
            $valid = array_values(array_diff($valid, ['billing_period']));
        }

        if ($valid === []) {
            return [
                'ok' => false,
                'sources' => [],
                'invalid_tokens' => [],
                'error' => 'Debe quedar al menos una fuente activa en --sources.',
            ];
        }

        return ['ok' => true, 'sources' => $valid, 'invalid_tokens' => [], 'error' => null];
    }
}

// =========================================================================
// Ejecución CLI directa en Plesk (Prueba Piloto por defecto: <=6 órdenes, <=35 GET, sin MP)
// =========================================================================
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $appRoot = '/var/www/vhosts/mrpoolhmo.com/httpdocs';
    $outputPath = null;
    $maxOrders = 6;
    $maxOrdersExplicit = false;
    $maxHttp = 35;
    $maxHttpExplicit = false;
    $maxSeconds = 60;
    $delayMs = 250;
    $daysBack = 120;
    $rawAccountArg = null;
    $rawOrderIdArgs = [];
    $rawSourcesArg = null;
    $skipBillingPeriod = false;
    $explicitMode = false;

    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--app-root=')) {
            $appRoot = rtrim(substr($arg, strlen('--app-root=')), '/');
        } elseif (str_starts_with($arg, '--output=')) {
            $outputPath = trim(substr($arg, strlen('--output=')));
        } elseif (str_starts_with($arg, '--max-orders=')) {
            $maxOrders = max(1, min(12, (int) substr($arg, strlen('--max-orders='))));
            $maxOrdersExplicit = true;
        } elseif (str_starts_with($arg, '--max-http=')) {
            $maxHttp = max(5, min(60, (int) substr($arg, strlen('--max-http='))));
            $maxHttpExplicit = true;
        } elseif (str_starts_with($arg, '--max-seconds=')) {
            $maxSeconds = max(15, min(60, (int) substr($arg, strlen('--max-seconds='))));
        } elseif (str_starts_with($arg, '--delay-ms=')) {
            $delayMs = max(250, min(5000, (int) substr($arg, strlen('--delay-ms='))));
        } elseif (str_starts_with($arg, '--days=')) {
            $daysBack = max(7, min(365, (int) substr($arg, strlen('--days='))));
        } elseif (str_starts_with($arg, '--account-id=')) {
            $rawAccountArg = substr($arg, strlen('--account-id='));
        } elseif (str_starts_with($arg, '--account=')) {
            $rawAccountArg = substr($arg, strlen('--account='));
        } elseif (str_starts_with($arg, '--order-ids=')) {
            $explicitMode = true;
            $rawOrderIdArgs[] = substr($arg, strlen('--order-ids='));
        } elseif (str_starts_with($arg, '--order-id=')) {
            $explicitMode = true;
            $rawOrderIdArgs[] = substr($arg, strlen('--order-id='));
        } elseif (str_starts_with($arg, '--sources=')) {
            $rawSourcesArg = substr($arg, strlen('--sources='));
        } elseif ($arg === '--skip-billing-period') {
            $skipBillingPeriod = true;
        }
    }

    $sourcesValidation = MlFinancialDiagnosticRunner::parseAndValidateSources($rawSourcesArg, $skipBillingPeriod);
    if (! $sourcesValidation['ok']) {
        fwrite(STDERR, "ERROR: {$sourcesValidation['error']}\n");
        exit(1);
    }
    $enabledSources = array_flip($sourcesValidation['sources']);

    $accountValidation = MlFinancialDiagnosticRunner::parseAndValidateAccountId($rawAccountArg);
    if (! $accountValidation['ok']) {
        fwrite(STDERR, "ERROR: {$accountValidation['error']}\n");
        exit(1);
    }
    $filterAccountId = $accountValidation['account_id'];

    $filterOrderIds = [];
    if ($explicitMode) {
        $orderValidation = MlFinancialDiagnosticRunner::parseAndValidateExplicitOrderIds($rawOrderIdArgs, 12);
        if (! $orderValidation['ok']) {
            fwrite(STDERR, "ERROR: {$orderValidation['error']}\n");
            exit(1);
        }
        $filterOrderIds = $orderValidation['order_ids'];
        if (! $maxOrdersExplicit) {
            $maxOrders = min(12, count($filterOrderIds));
        }
        if (! $maxHttpExplicit) {
            $maxHttp = 60;
        }
    } else {
        $maxOrders = min(6, $maxOrders);
        $maxHttp = min(35, $maxHttp);
    }

    if (! is_file($appRoot.'/vendor/autoload.php') || ! is_file($appRoot.'/bootstrap/app.php')) {
        fwrite(STDERR, "ERROR: No se encontró Laravel en {$appRoot}\n");
        exit(1);
    }

    // Validación pura en solo lectura antes de arrancar consultas (sin escribir ni borrar nada)
    if ($outputPath !== null && $outputPath !== '') {
        $pathCheck = MlFinancialDiagnosticRunner::validateOutputPath($outputPath, $appRoot);
        if (! $pathCheck['ok']) {
            fwrite(STDERR, "ERROR: {$pathCheck['error']}\n");
            exit(1);
        }
    }

    try {
        require $appRoot.'/vendor/autoload.php';
        $app = require $appRoot.'/bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();

        $progress = static function (string $msg): void {
            fwrite(STDERR, '['.date('H:i:s')."] {$msg}\n");
        };

        $runner = new MlFinancialDiagnosticRunner(
            maxHttpRequests: $maxHttp,
            maxSeconds: $maxSeconds,
            delayMs: $delayMs,
            probeMp: false, // Piloto estrictamente sin Mercado Pago
            processStartedAt: $__processStartedAt,
        );

        // 0. Validación previa del esquema real (evita fallos fatales por columnas opcionales faltantes)
        $schemaCapabilities = MlFinancialDiagnosticRunner::inspectSchemaCapabilities(
            static fn (string $table): bool => \Illuminate\Support\Facades\Schema::hasTable($table),
            static fn (string $table, string $col): bool => \Illuminate\Support\Facades\Schema::hasColumn($table, $col),
        );

        // 1. Cuentas ML (SELECT sin renovar ni exponer tokens)
        $accountsQuery = \App\Models\MeliAccount::query()->orderBy('id');
        if ($filterAccountId !== null) {
            $accountsQuery->whereKey($filterAccountId);
        }
        $accounts = $accountsQuery->get();
        if ($filterAccountId !== null && $accounts->isEmpty()) {
            fwrite(STDERR, "ERROR: No existe la cuenta Mercado Libre con id={$filterAccountId}.\n");
            exit(1);
        }
        $usableTokens = [];
        $accountSummaries = [];

        foreach ($accounts as $acc) {
            $hasToken = filled($acc->access_token);
            $isExpired = $acc->expires_at !== null && $acc->expires_at->isPast();
            $tokenStatus = 'vigente';
            $blockReason = null;

            if (! $hasToken) {
                $tokenStatus = 'bloqueado';
                $blockReason = 'Sin access_token en BD';
                $runner->addFinancialGap("Cuenta {$acc->id} sin access_token en BD.");
            } elseif ($isExpired) {
                $tokenStatus = 'bloqueado';
                $blockReason = 'Token vencido en BD (no se renueva en READ-ONLY)';
                $runner->addFinancialGap("Cuenta {$acc->id} con token ML vencido en BD.");
            } else {
                $usableTokens[(int) $acc->id] = (string) $acc->access_token;
            }

            $taxProfile = ($schemaCapabilities['meli_account_tax_profiles'] ?? false)
                ? \Illuminate\Support\Facades\DB::table('meli_account_tax_profiles')->where('meli_account_id', $acc->id)->first()
                : null;

            $accountSummaries[] = [
                'account_id' => (int) $acc->id,
                'nickname' => (string) ($acc->nickname ?: "Cuenta #{$acc->id}"),
                'meli_user_id' => (string) ($acc->meli_user_id ?? ''),
                'is_default' => (bool) $acc->is_default,
                'token_status' => $tokenStatus,
                'token_block_reason' => $blockReason,
                'expires_at' => $acc->expires_at?->toIso8601String(),
                'tax_profile' => $taxProfile ? [
                    'enabled' => (bool) $taxProfile->enabled,
                    'vat_included_rate' => $taxProfile->vat_included_rate,
                    'vat_withholding_rate' => $taxProfile->vat_withholding_rate,
                    'income_tax_withholding_rate' => $taxProfile->income_tax_withholding_rate,
                    'effective_from' => $taxProfile->effective_from,
                ] : null,
            ];
        }

        $progress('Cuentas inspeccionadas: '.count($accountSummaries)." | Tiempo: {$runner->elapsedSeconds()}s");

        // 2. Consultas dirigidas + precarga en bloque (cero N+1) para clasificación por evidencia de catálogo
        $since = now()->subDays($daysBack)->startOfDay();
        $baseWith = [
            'items:id,meli_order_id,item_id,sku,title,quantity,unit_price',
            'claims:id,meli_order_id,claim_id,type,stage,status,claimed_quantity,resolution_reason,date_created,last_updated',
        ];

        if ($filterOrderIds !== []) {
            $coverage = [
                'selection_mode' => 'explicit_order_ids',
                'requested_order_ids_count' => count($filterOrderIds),
                'filter_account_id' => $filterAccountId,
            ];

            $rawMatches = \App\Models\MeliOrder::query()
                ->with($baseWith)
                ->whereIn('order_id', $filterOrderIds)
                ->when($filterAccountId, fn ($q) => $q->where('meli_account_id', $filterAccountId))
                ->get();

            $explicitResolution = MlFinancialDiagnosticRunner::resolveExplicitSelection(
                $filterOrderIds,
                $rawMatches->map(static fn ($o): array => [
                    'order_id' => (string) $o->order_id,
                    'meli_account_id' => $o->meli_account_id !== null ? (int) $o->meli_account_id : null,
                    'row' => $o,
                ])->all(),
                $filterAccountId,
            );

            $candidates = collect($explicitResolution['resolved_rows']);
            $coverage['explicit_selection'] = [
                'requested_order_ids' => $filterOrderIds,
                'resolved_order_ids' => $explicitResolution['resolved_order_ids'],
                'missing_order_ids' => $explicitResolution['missing_order_ids'],
                'ambiguous_order_ids' => $explicitResolution['ambiguous_order_ids'],
            ];

            if ($explicitResolution['missing_order_ids'] !== []) {
                $runner->addFinancialGap('Órdenes explícitas no encontradas en BD: '.implode(', ', $explicitResolution['missing_order_ids']));
            }
            if ($explicitResolution['ambiguous_order_ids'] !== []) {
                $ambIds = array_map(static fn (array $a): string => $a['order_id'], $explicitResolution['ambiguous_order_ids']);
                $runner->addFinancialGap('Órdenes explícitas ambiguas excluidas (especifique --account-id): '.implode(', ', $ambIds));
            }
        } else {
            $coverage = [
                'selection_mode' => 'pilot_auto',
                'days_back' => $daysBack,
                'total_orders_in_period' => \App\Models\MeliOrder::query()->where('created_at', '>=', $since)->when($filterAccountId, fn ($q) => $q->where('meli_account_id', $filterAccountId))->count(),
                'total_orders_with_claims_in_period' => \App\Models\MeliOrder::query()->where('created_at', '>=', $since)->when($filterAccountId, fn ($q) => $q->where('meli_account_id', $filterAccountId))->whereHas('claims')->count(),
                'total_orders_with_returned_shipping_in_period' => \App\Models\MeliOrder::query()->where('created_at', '>=', $since)->when($filterAccountId, fn ($q) => $q->where('meli_account_id', $filterAccountId))->whereIn('shipping_status', ['returned', 'returning_to_sender'])->count(),
            ];

            $candidates = \App\Models\MeliOrder::query()
                ->with($baseWith)
                ->where('created_at', '>=', $since)
                ->when($filterAccountId, fn ($q) => $q->where('meli_account_id', $filterAccountId))
                ->where(function ($q): void {
                    $q->whereHas('claims')
                        ->orWhereIn('shipping_status', ['returned', 'returning_to_sender']);
                })
                ->orderByDesc('created_at')
                ->limit(150)
                ->get();
        }

        $candidateSkus = [];
        $candidateMlms = [];
        foreach ($candidates as $ord) {
            foreach ($ord->items as $it) {
                $s = trim((string) $it->sku);
                $m = trim((string) $it->item_id);
                if ($s !== '') {
                    $candidateSkus[$s] = true;
                }
                if ($m !== '') {
                    $candidateMlms[$m] = true;
                }
            }
        }

        $catalogMaps = MlFinancialDiagnosticRunner::preloadCatalogMaps(
            array_keys($candidateSkus),
            array_keys($candidateMlms),
            $schemaCapabilities,
            static function (string $table, string $column, array $values, array $selectCols): array {
                return \Illuminate\Support\Facades\DB::table($table)
                    ->whereIn($column, $values)
                    ->get($selectCols)
                    ->map(static fn (object $row): array => (array) $row)
                    ->all();
            }
        );

        foreach ($catalogMaps['unavailable_sources'] as $missingSrc) {
            $runner->addFinancialGap("Fuente de clasificación opcional no disponible en esquema: {$missingSrc}.");
        }

        $classifyOrder = static function (\App\Models\MeliOrder $order) use ($catalogMaps): array {
            $hasSyscomMeta = filled($order->syscom_order_folio) || $order->syscom_order_synced_at !== null || ! empty($order->syscom_order_raw);
            $items = $order->items->map(static fn ($it): array => [
                'item_id' => $it->item_id !== null ? (string) $it->item_id : null,
                'sku' => $it->sku !== null ? (string) $it->sku : null,
                'quantity' => max(1, (int) $it->quantity),
            ])->all();

            return MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps($items, $hasSyscomMeta, $catalogMaps);
        };

        // 3. Selección piloto acotada (<= 6 órdenes, priorizando devoluciones puras de Syscom y Llantas; mixtas separadas)
        $selected = [];
        if ($filterOrderIds !== []) {
            foreach ($candidates as $ord) {
                $selected[(string) $ord->order_id] = [
                    'scenario' => 'explicit_order_id',
                    'order' => $ord,
                    'class' => $classifyOrder($ord),
                ];
            }
        } else {
            $bucketLimits = [
                'return_syscom' => 3,
                'return_llantas' => 3,
            ];
            $bucketCounts = ['return_syscom' => 0, 'return_llantas' => 0];
            $mixedSkipped = 0;

            foreach ($candidates as $ord) {
                if (count($selected) >= $maxOrders || $runner->isTimeBudgetExceeded()) {
                    break;
                }
                $cls = $classifyOrder($ord);
                if ($cls['channel'] === 'mixed') {
                    $mixedSkipped++;
                    continue;
                }
                if (! in_array($cls['channel'], ['syscom', 'llantas'], true)) {
                    continue;
                }
                $bucket = $cls['channel'] === 'syscom' ? 'return_syscom' : 'return_llantas';
                if ($bucketCounts[$bucket] >= $bucketLimits[$bucket]) {
                    continue;
                }
                $selected[(string) $ord->order_id] = ['scenario' => $bucket, 'order' => $ord, 'class' => $cls];
                $bucketCounts[$bucket]++;
            }

            $coverage['pilot_buckets'] = $bucketCounts;
            $coverage['mixed_orders_excluded_from_channel_buckets'] = $mixedSkipped;
        }

        $coverage['schema_capabilities'] = $schemaCapabilities;
        $coverage['unavailable_classification_sources'] = $catalogMaps['unavailable_sources'];

    $progress('Muestra piloto seleccionada: '.count($selected)." órdenes | Tiempo: {$runner->elapsedSeconds()}s");

    // 4. Billing ML por lote + Billing por periodo (preservando TODOS los metadatos y periodos omitidos)
    $ordersByAccount = [];
    $periodsToQueryByAccount = [];
    foreach ($selected as $entry) {
        $accId = (int) ($entry['order']->meli_account_id ?? 0);
        if ($accId <= 0) {
            continue;
        }
        $oid = (string) $entry['order']->order_id;
        $ordersByAccount[$accId][] = $oid;
        $saleMonth = $entry['order']->created_at?->copy()->startOfMonth();
        if ($saleMonth !== null) {
            $periodsToQueryByAccount[$accId][$saleMonth->format('Y-m-01')][] = $oid;
            $nextMonth = $saleMonth->copy()->addMonth();
            if ($nextMonth->lessThanOrEqualTo(now()->startOfMonth())) {
                $periodsToQueryByAccount[$accId][$nextMonth->format('Y-m-01')][] = $oid;
            }
        }
    }

    $billingByAccount = [];
    $billingPeriodsSummary = [];

    foreach ($ordersByAccount as $accId => $oids) {
        $token = $usableTokens[$accId] ?? '';
        if ($token === '') {
            $billingByAccount[$accId] = ['meta' => ['availability' => 'no_disponible_cuenta_bloqueada'], 'by_order' => [], 'unlinked_rows' => []];
            foreach (array_keys($periodsToQueryByAccount[$accId] ?? []) as $pKey) {
                $billingPeriodsSummary[$accId][$pKey] = ['period_key' => $pKey, 'status' => 'omitted_account_blocked', 'meta' => ['availability' => 'no_disponible_cuenta_bloqueada'], 'unlinked_rows' => []];
            }
            continue;
        }

        if (isset($enabledSources['billing_order']) && ! $runner->isRateLimitTriggered()) {
            $progress("Billing ML por lote cuenta {$accId} (".count($oids).' órdenes)...');
            $billingByAccount[$accId] = $runner->fetchBillingOrderDetails($accId, $token, $oids);
            $billingByAccount[$accId]['observed_at'] = gmdate('Y-m-d\TH:i:s\Z');
        } else {
            $billingByAccount[$accId] = [
                'meta' => ['availability' => $runner->isRateLimitTriggered() ? 'omitido_por_rate_limit_429' : 'omitido_por_seleccion_incremental'],
                'by_order' => [],
                'unlinked_rows' => [],
                'observed_at' => null,
            ];
        }

        $allPeriods = array_keys($periodsToQueryByAccount[$accId] ?? []);
        if (! isset($enabledSources['billing_period'])) {
            foreach ($allPeriods as $pKey) {
                $billingPeriodsSummary[$accId][$pKey] = [
                    'period_key' => $pKey,
                    'status' => 'omitted_by_flag',
                    'meta' => ['availability' => 'omitido_por_flag_skip_billing_period'],
                    'by_order' => [],
                    'unlinked_rows' => [],
                    'observed_at' => null,
                ];
            }
        } else {
            foreach ($allPeriods as $idx => $pKey) {
                if ($runner->isRateLimitTriggered()) {
                    $billingPeriodsSummary[$accId][$pKey] = ['period_key' => $pKey, 'status' => 'omitted_rate_limit_429', 'meta' => ['availability' => 'omitido_por_rate_limit_429'], 'by_order' => [], 'unlinked_rows' => [], 'observed_at' => null];
                    continue;
                }
                if ($idx >= 2) {
                    $runner->addFinancialGap("Periodo Billing {$pKey} (cuenta {$accId}) omitido por tope de 2 periodos en piloto.");
                    $billingPeriodsSummary[$accId][$pKey] = ['period_key' => $pKey, 'status' => 'omitted_pilot_period_cap', 'meta' => ['availability' => 'omitido_limite_piloto'], 'by_order' => [], 'unlinked_rows' => [], 'observed_at' => null];
                    continue;
                }
                $billingPeriodsSummary[$accId][$pKey] = $runner->fetchBillingPeriodOrderDetails(
                    $accId,
                    $token,
                    $pKey,
                    $periodsToQueryByAccount[$accId][$pKey],
                    maxPages: 1
                );
                $billingPeriodsSummary[$accId][$pKey]['observed_at'] = gmdate('Y-m-d\TH:i:s\Z');
            }
        }
    }

    // 5. Consultas de reclamos/devoluciones y envíos salientes (deduplicados)
    $records = [];
    foreach ($selected as $entry) {
        /** @var \App\Models\MeliOrder $order */
        $order = $entry['order'];
        $cls = $entry['class'];
        $accId = (int) ($order->meli_account_id ?? 0);
        $token = $usableTokens[$accId] ?? '';
        $raw = is_array($order->raw) ? $order->raw : [];
        $shippingId = trim((string) ($order->shipping_id ?: data_get($raw, 'shipping.id') ?: ''));
        $oid = (string) $order->order_id;

        $progress("Orden #{$oid} ({$entry['scenario']}) | HTTP={$runner->getHttpCounter()}/{$maxHttp} | {$runner->elapsedSeconds()}s");

        $claimsDiag = [];
        $claimedQtySum = null;
        $returnedMlQty = null;
        $itemsBreakdown = $cls['items_breakdown'];
        $orderGaps = [];

        $claimsObservedAt = null;
        if (isset($enabledSources['claims'])) {
            foreach ($order->claims as $claim) {
                if ($runner->isRateLimitTriggered()) {
                    $orderGaps[] = 'claims_detenido_por_rate_limit_429';
                    break;
                }
                $cid = trim((string) $claim->claim_id);
                if ($cid === '') {
                    continue;
                }
                if ($claim->claimed_quantity !== null) {
                    $claimedQtySum = ($claimedQtySum ?? 0) + (int) $claim->claimed_quantity;
                }
                if ($token === '') {
                    $claimsDiag[] = ['claim_id' => $cid, 'availability' => 'no_disponible_cuenta_bloqueada'];
                    $orderGaps[] = "claim_{$cid}_cuenta_bloqueada";
                    continue;
                }
                $bundle = $runner->fetchClaimFinancialBundle($accId, $token, $cid);
                $claimsObservedAt = gmdate('Y-m-d\TH:i:s\Z');
                $claimsDiag[] = $bundle;

                foreach (['claim_api', 'return_cost_api', 'returns_v2_api'] as $sub) {
                    if (($bundle[$sub]['availability'] ?? '') !== 'disponible') {
                        $orderGaps[] = "claim_{$cid}_{$sub}_".($bundle[$sub]['availability'] ?? 'unknown');
                    }
                }

                foreach ((array) data_get($bundle, 'returns_v2_api.data.orders', []) as $ro) {
                    if (($ro['order_id'] ?? null) === $oid && isset($ro['return_quantity']) && is_numeric($ro['return_quantity'])) {
                        $returnedMlQty = ($returnedMlQty ?? 0) + (int) $ro['return_quantity'];
                        foreach ($itemsBreakdown as &$ib) {
                            if ($ib['item_id'] !== null && $ib['item_id'] === ($ro['item_id'] ?? null)) {
                                $ib['returned_ml'] = ($ib['returned_ml'] ?? 0) + (int) $ro['return_quantity'];
                            }
                        }
                        unset($ib);
                    }
                }
            }
        }

        $shippingObservedAt = null;
        $outboundShipping = ['availability' => 'no_aplicable'];
        if (! isset($enabledSources['shipping_costs'])) {
            $outboundShipping = ['availability' => 'omitido_por_seleccion_incremental'];
        } elseif ($runner->isRateLimitTriggered()) {
            $outboundShipping = ['availability' => 'omitido_por_rate_limit_429'];
            $orderGaps[] = 'outbound_shipping_detenido_por_rate_limit_429';
        } elseif ($shippingId !== '' && $token !== '') {
            $outboundShipping = $runner->fetchOutboundShippingCost($accId, $token, $shippingId);
            $shippingObservedAt = gmdate('Y-m-d\TH:i:s\Z');
            if (($outboundShipping['availability'] ?? '') !== 'disponible') {
                $orderGaps[] = 'outbound_shipping_'.($outboundShipping['availability'] ?? 'unknown');
            }
        } elseif ($shippingId !== '') {
            $outboundShipping = ['availability' => 'no_disponible_cuenta_bloqueada'];
            $orderGaps[] = 'outbound_shipping_cuenta_bloqueada';
        }

        $billingMovements = $billingByAccount[$accId]['by_order'][$oid] ?? [];
        if (isset($enabledSources['billing_order']) && $billingMovements === []) {
            $orderGaps[] = 'billing_order_sin_movimientos';
            $runner->addFinancialGap("Orden #{$oid} sin movimientos reconocidos en Billing order/details.");
        }

        $periodRowsForOrder = [];
        foreach (($billingPeriodsSummary[$accId] ?? []) as $pKey => $pRes) {
            if (! empty($pRes['by_order'][$oid])) {
                $periodRowsForOrder[$pKey] = $pRes['by_order'][$oid];
            }
        }

        $records[] = [
            'scenario' => $entry['scenario'],
            'account_id' => $accId,
            'order_id' => $oid,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id_original' => $shippingId !== '' ? $shippingId : null,
            'channel' => $cls['channel'],
            'item_channels' => $cls['item_channels'],
            'sale_date' => $order->created_at?->toIso8601String(),
            'order_status' => $order->status,
            'shipping_status' => $order->shipping_status,
            'quantities' => MlFinancialDiagnosticRunner::buildReturnQuantities(
                commercialSold: $cls['commercial_sold'],
                physicalSold: $cls['physical_sold'],
                claimedQuantity: $claimedQtySum,
                authorizedReturnQty: null,
                returnedMlQty: $returnedMlQty,
                receivedPhysicallyQty: null,
                hasReturnEvidence: true,
                itemsBreakdown: $itemsBreakdown,
            ),
            'gross_sale_raw' => is_numeric(data_get($raw, 'total_amount')) ? round((float) data_get($raw, 'total_amount'), 2) : null,
            'source_observed_at' => [
                'billing_order' => $billingByAccount[$accId]['observed_at'] ?? null,
                'shipping_costs' => $shippingObservedAt,
                'claims' => $claimsObservedAt,
            ],
            'outbound_shipping_costs_api' => $outboundShipping,
            'billing_order_details_api' => [
                'meta' => $billingByAccount[$accId]['meta'] ?? null,
                'movements' => $billingMovements,
            ],
            'billing_period_details_api' => $periodRowsForOrder,
            'claims' => $claimsDiag,
            'order_financial_coverage' => [
                'status' => $orderGaps === [] ? 'completa' : 'incompleta',
                'gaps' => $orderGaps,
            ],
        ];
    }

    // Preservar resumen completo de Billing (incluyendo unlinked_rows y metadatos por periodo)
    $sourceCoverage = [
        'billing_order_details_by_account' => array_map(
            static fn (array $b): array => [
                'meta' => $b['meta'] ?? null,
                'unlinked_rows' => $b['unlinked_rows'] ?? [],
            ],
            $billingByAccount
        ),
        'billing_periods_by_account' => array_map(
            static fn (array $periods): array => array_map(
                static fn (array $p): array => [
                    'period_key' => $p['period_key'] ?? null,
                    'status' => $p['status'] ?? null,
                    'meta' => $p['meta'] ?? null,
                    'unlinked_rows' => $p['unlinked_rows'] ?? [],
                ],
                $periods
            ),
            $billingPeriodsSummary
        ),
        'mercadopago' => 'deshabilitado_en_piloto',
    ];

    $report = [
        'generated_at' => now()->toIso8601String(),
        'mode' => 'READ_ONLY_PILOT_DIAGNOSTIC_V2_2_2',
        'execution_completed' => $runner->isExecutionCompleted(),
        'financial_data_complete' => $runner->isFinancialDataComplete(),
        'diagnostic_complete' => $runner->isFinancialDataComplete(),
        'execution_incompleteness_reasons' => $runner->getExecutionIncompletenessReasons(),
        'financial_incompleteness_reasons' => $runner->getFinancialIncompletenessReasons(),
        'incompleteness_reasons' => $runner->getAllIncompletenessReasons(),
        'parameters' => [
            'days_back' => $daysBack,
            'max_orders' => $maxOrders,
            'max_http_requests' => $maxHttp,
            'max_seconds' => $maxSeconds,
            'delay_ms' => $delayMs,
            'enabled_sources' => $sourcesValidation['sources'],
            'skip_billing_period' => $skipBillingPeriod || ! isset($enabledSources['billing_period']),
            'probe_mp_enabled' => false,
            'http_requests_executed' => $runner->getHttpCounter(),
            'elapsed_seconds' => $runner->elapsedSeconds(),
        ],
        'rate_limit_triggered' => $runner->isRateLimitTriggered(),
        'rate_limit_events' => $runner->getRateLimitEvents(),
        'coverage' => $coverage,
        'source_coverage' => $sourceCoverage,
        'accounts' => $accountSummaries,
        'blocked_providers' => $runner->getBlockedProviders(),
        'orders' => $records,
        'http_audit_log' => $runner->getHttpAuditLog(),
    ];

    if ($outputPath !== null && $outputPath !== '') {
        $writeResult = MlFinancialDiagnosticRunner::writeReportSafely($report, $outputPath, $appRoot);
        if (! $writeResult['ok']) {
            fwrite(STDERR, "ERROR AL ESCRIBIR ARCHIVO: {$writeResult['error']}\n");
            exit(1);
        }
        $progress("Archivo escrito ({$writeResult['bytes']} bytes, permisos 0600): {$outputPath}");
        echo "Piloto READ-ONLY finalizado | Ejecución completa: ".($report['execution_completed'] ? 'SI' : 'NO')." | Datos financieros completos: ".($report['financial_data_complete'] ? 'SI' : 'NO')."\n";
        echo "Órdenes: ".count($records)." | HTTP GET: {$runner->getHttpCounter()}/{$maxHttp} | Tiempo: {$runner->elapsedSeconds()}s\n";
        echo "Salida: {$outputPath}\n";
    } else {
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            fwrite(STDERR, 'ERROR JSON: '.json_last_error_msg()."\n");
            exit(1);
        }
        echo $json.PHP_EOL;
    }
    } catch (Throwable $fatal) {
        $fatalClass = $fatal::class;
        fwrite(STDERR, "ERROR FATAL ({$fatalClass}): ".mb_substr($fatal->getMessage(), 0, 300)."\n");
        exit(1);
    }
}

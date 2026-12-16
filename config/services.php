<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location of this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'meli' => [
        /** ID de aplicación en el centro de desarrolladores ML (validación de webhooks). */
        'app_id' => env('MELI_APP_ID'),

        /** Mismo valor que App ID en Dev Center; si no defines MELI_CLIENT_ID, se usa MELI_APP_ID. */
        'client_id' => env('MELI_CLIENT_ID', env('MELI_APP_ID')),
        'client_secret' => env('MELI_CLIENT_SECRET'),
        /** Debe coincidir con la Redirect URI en Dev Center; si falta, se arma con APP_URL. */
        'redirect_uri' => env('MELI_REDIRECT_URI') ?: rtrim((string) env('APP_URL', ''), '/').'/auth/meli/callback',

        /**
         * URL de autorización OAuth (por país). México: https://auth.mercadolibre.com.mx/authorization
         *
         * @see https://developers.mercadolibre.com.mx/es_ar/autenticacion-y-autorizacion
         */
        'authorization_url' => env('MELI_AUTHORIZATION_URL', 'https://auth.mercadolibre.com.mx/authorization'),

        /** Paso 2 OAuth: siempre api.mercadolibre.com (global). */
        'oauth_token_url' => env('MELI_OAUTH_TOKEN_URL', 'https://api.mercadolibre.com/oauth/token'),

        /**
         * Scopes permitidos: offline_access (refresh_token), read, write.
         * Cadena con espacios, tal como indica la doc (ej. respuesta incluye "offline_access read write").
         */
        'oauth_scope' => env('MELI_OAUTH_SCOPE', 'offline_access read write'),

        /**
         * Si en Dev Center activaste "Requiere PKCE", pon true y envía code_challenge + code_verifier.
         */
        'use_pkce' => filter_var(env('MELI_USE_PKCE', false), FILTER_VALIDATE_BOOLEAN),

        'official_store_id' => env('MELI_OFFICIAL_STORE_ID'),
        'official_store_id_marketmax' => env('MELI_OFFICIAL_STORE_ID_MARKETMAX'),
        'official_store_id_tobeauty' => env('MELI_OFFICIAL_STORE_ID_TOBEAUTY'),

        /**
         * Llantas en ML: si el stock local es exactamente este valor, la sync pausa la publicación (PUT status=paused).
         * 0 = desactivado (solo actualiza cantidad/precio como antes).
         *
         * @see https://developers.mercadolibre.com.mx/es_ar/descripcion-de-la-publicaciones
         */
        'pause_llantas_when_stock_equals' => max(0, (int) env('MELI_PAUSE_LLANTAS_WHEN_STOCK_EQUALS', 1)),

        /**
         * SYSCOM en ML: si el stock de Hermosillo es <= a este valor, la sync pausa la publicación
         * (PUT status=paused). Al recuperar stock por encima del umbral, reactiva (status=active).
         * Por defecto 0 = pausa solo cuando se queda en 0. -1 = desactivar el pausado automático.
         */
        'pause_syscom_when_stock_at_or_below' => (int) env('MELI_PAUSE_SYSCOM_WHEN_STOCK_AT_OR_BELOW', 0),

        /**
         * PUT concurrentes contra la API de items en meli:sync-stock (reduce latencia acumulada).
         */
        'sync_concurrency' => max(1, min(25, (int) env('MELI_SYNC_CONCURRENCY', 8))),

        /**
         * Si no hay cambios respecto al último JSON guardado (raw) + estado, omitir PUT (ahorra llamadas y rate limits).
         */
        'sync_skip_noop_puts' => filter_var(env('MELI_SYNC_SKIP_NOOP_PUTS', true), FILTER_VALIDATE_BOOLEAN),

        /**
         * Webhook orders_v2: encola ProcessMeliOrderNotification en la cola prioritaria aislada.
         * Por defecto false hasta activar explícitamente tras validación.
         * MELI_WEBHOOK_DISPATCH_ORDERS_V2 tiene prioridad; si no existe, se usa MELI_WEBHOOK_PROCESS_ORDERS.
         */
        'webhook_dispatch_orders_v2' => filter_var(
            env('MELI_WEBHOOK_DISPATCH_ORDERS_V2', env('MELI_WEBHOOK_PROCESS_ORDERS', false)),
            FILTER_VALIDATE_BOOLEAN
        ),
        'webhook_dispatch_shipments' => filter_var(
            env('MELI_WEBHOOK_DISPATCH_SHIPMENTS', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'webhook_orders_queue' => trim((string) env('MELI_WEBHOOK_ORDERS_QUEUE', 'meli-orders-critical')) ?: 'meli-orders-critical',
        'webhook_require_app_id' => filter_var(
            env('MELI_WEBHOOK_REQUIRE_APP_ID', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'webhook_dedup_ttl_seconds' => max(5, min(300, (int) env('MELI_WEBHOOK_DEDUP_TTL_SECONDS', 30))),
        'webhook_orders_max_pending' => max(10, min(5000, (int) env('MELI_WEBHOOK_ORDERS_MAX_PENDING', 500))),

        /**
         * Límites operativos de sincronización de pedidos (R4.4).
         */
        'orders_sync_max_pages' => max(1, min(100, (int) env('MELI_ORDERS_SYNC_MAX_PAGES', 20))),
        'orders_sync_max_requests' => max(5, min(500, (int) env('MELI_ORDERS_SYNC_MAX_REQUESTS', 150))),
        'orders_sync_max_seconds' => max(15, min(300, (int) env('MELI_ORDERS_SYNC_MAX_SECONDS', 120))),
        'orders_sync_max_attempts' => max(1, min(5, (int) env('MELI_ORDERS_SYNC_MAX_ATTEMPTS', 3))),
        'orders_sync_overlap_minutes' => max(5, min(180, (int) env('MELI_ORDERS_SYNC_OVERLAP_MINUTES', 30))),
        'orders_sync_alert_minutes' => max(5, min(120, (int) env('MELI_ORDERS_SYNC_ALERT_MINUTES', 15))),

        /**
         * Usuario de BD cuyas cuentas ML usa `meli:sync-orders` en el schedule (routes/console.php).
         * Debe coincidir con el usuario que enlazó Mercado Libre en el panel.
         */
        'sync_orders_user_id' => max(0, (int) env('MELI_SYNC_ORDERS_USER_ID', 4)),
        // Enable only after isolated backfill and operational verification.
        'photo_index_reconcile_enabled' => filter_var(
            env('MELI_PHOTO_INDEX_RECONCILE_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN
        ),

        /**
         * R4.5.1 (P1-04): Pista ligera en Cache para webhooks topic=items aislada por cuenta.
         * Jamás reactiva ProcessMeliItemNotification ni sobrescribe stock local. Deshabilitado por defecto.
         */
        'webhook_llantas_items_hint' => filter_var(
            env('MELI_WEBHOOK_LLANTAS_ITEMS_HINT', false),
            FILTER_VALIDATE_BOOLEAN
        ),

        /**
         * R4.5.1 / R4.5.2 (P1-02): Transición controlada para SyncMeliAfterImportJob tras importación Excel por Telegram.
         * Valores: legacy (comportamiento actual), disabled (apaga sync legacy durante piloto), llantas_dry_run, llantas_apply.
         * La modalidad llantas_apply exige además MELI_TELEGRAM_IMPORT_SYNC_APPLY_AUTHORIZED=true.
         */
        'telegram_import_sync_mode' => strtolower(trim((string) env('MELI_TELEGRAM_IMPORT_SYNC_MODE', 'legacy'))) ?: 'legacy',
        'telegram_import_sync_apply_authorized' => filter_var(
            env('MELI_TELEGRAM_IMPORT_SYNC_APPLY_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    'shopify' => [
        'store_domain' => env('SHOPIFY_STORE_DOMAIN'),
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),
        'api_version' => env('SHOPIFY_API_VERSION', '2025-01'),
        /** Resolver en cola: si Shopify va lento, baja timeout para no “colgar” tanto (segundos). */
        'taxonomy_connect_timeout' => (int) env('SHOPIFY_TAXONOMY_CONNECT_TIMEOUT', 8),
        'taxonomy_timeout' => (int) env('SHOPIFY_TAXONOMY_TIMEOUT', 20),
        /** Intentos totales de la petición HTTP (Laravel retry). */
        'taxonomy_retry_times' => (int) env('SHOPIFY_TAXONOMY_RETRY_TIMES', 2),
        'taxonomy_retry_delay_ms' => (int) env('SHOPIFY_TAXONOMY_RETRY_DELAY_MS', 400),
    ],

    'syscom' => [
        'base_url' => env('SYSCOM_BASE_URL', 'https://developers.syscom.mx/api/v1'),
        'oauth_url' => env('SYSCOM_OAUTH_URL', 'https://developers.syscom.mx/oauth/token'),
        'client_id' => env('SYSCOM_CLIENT_ID'),
        'client_secret' => env('SYSCOM_CLIENT_SECRET'),
        'access_token' => env('SYSCOM_ACCESS_TOKEN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'amazon' => [
        'lwa_client_id' => env('AMAZON_SP_API_CLIENT_ID'),
        'lwa_client_secret' => env('AMAZON_SP_API_CLIENT_SECRET'),
        'lwa_refresh_token' => env('AMAZON_SP_API_REFRESH_TOKEN'),
        'aws_access_key_id' => env('AMAZON_AWS_ACCESS_KEY_ID'),
        'aws_secret_access_key' => env('AMAZON_AWS_SECRET_ACCESS_KEY'),
        'aws_region' => env('AMAZON_AWS_REGION', 'us-east-1'),
        'role_arn' => env('AMAZON_ROLE_ARN'),
        'seller_id' => env('AMAZON_SELLER_ID'),
        'marketplace_id' => env('AMAZON_MARKETPLACE_ID', 'A1AM78C64UM0Y8'),
        'endpoint' => env('AMAZON_SP_API_ENDPOINT', 'https://sellingpartnerapi-na.amazon.com'),
    ],

];

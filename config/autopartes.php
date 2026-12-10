<?php

return [
    // Enable only after the additive migrations and explicit grants are reviewed.
    'enabled' => (bool) env('AUTOPARTES_ENABLED', false),
    // Transition lock during R2->R3 while HTTP controllers/Inertia views are migrated from legacy tables to 'autopartes'.
    'controllers_enabled' => filter_var(env('AUTOPARTES_CONTROLLERS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'database_connection' => env('AUTOPARTES_DB_CONNECTION', 'autopartes'),
    'max_bytes' => 20 * 1024 * 1024,
    'max_rows' => 10000,
    'batch_size' => 100,
    'max_receipt_item_quantity' => (int) env('AUTOPARTES_MAX_RECEIPT_ITEM_QUANTITY', 5000),
    'max_adjustment_quantity' => (int) env('AUTOPARTES_MAX_ADJUSTMENT_QUANTITY', 5000),
    'queue_connection' => env('AUTOPARTES_QUEUE_CONNECTION', 'autopartes_database'),
    'queue' => env('AUTOPARTES_QUEUE_NAME', 'autopartes'),
    'transaction_attempts' => max(1, (int) env('AUTOPARTES_DB_TX_ATTEMPTS', 3)),
    'block_external_channels' => filter_var(env('AUTOPARTES_BLOCK_EXTERNAL_CHANNELS', false), FILTER_VALIDATE_BOOLEAN),

    // Phase 4 (PASO 7 & 7.1): POS, pricing, discounts and tax policy.
    // All commercial decisions default to locked/0% until explicitly configured by an authorized administrator.
    'pos' => [
        'sales_enabled_by_default' => filter_var(env('AUTOPARTES_POS_SALES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'fiscal_policy_validated_by_default' => filter_var(env('AUTOPARTES_POS_FISCAL_VALIDATED', false), FILTER_VALIDATE_BOOLEAN),
        'manual_discounts_enabled_by_default' => filter_var(env('AUTOPARTES_POS_MANUAL_DISCOUNTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'tax_enabled' => filter_var(env('AUTOPARTES_POS_TAX_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'tax_rate' => (float) env('AUTOPARTES_POS_TAX_RATE', 0.00),
        'cashier_max_manual_discount_percent' => (float) env('AUTOPARTES_POS_CASHIER_MAX_DISCOUNT_PCT', 0.00),
        'cashier_max_manual_discount_amount' => (float) env('AUTOPARTES_POS_CASHIER_MAX_DISCOUNT_AMT', 0.00),
        'discount_approval_ttl_minutes' => (int) env('AUTOPARTES_POS_APPROVAL_TTL_MINUTES', 30),
        'max_sale_item_quantity' => (int) env('AUTOPARTES_POS_MAX_ITEM_QUANTITY', 500),
        'display_cashier_name_on_ticket' => filter_var(env('AUTOPARTES_POS_TICKET_SHOW_CASHIER', true), FILTER_VALIDATE_BOOLEAN),
        'default_thermal_width' => env('AUTOPARTES_POS_THERMAL_WIDTH', '80mm'),
        'supported_thermal_widths' => ['58mm', '80mm'],
        'letter_dimensions_mm' => ['width' => 216, 'height' => 279],
    ],

    // Autopartes Mercado Libre (Fase 1+): todos los controles deshabilitados por defecto ($0 USD en IA).
    // P2-01: Nombres canónicos AUTOPARTES_MELI_* con compatibilidad hacia atrás para alias AUTOPARTES_AI_*.
    'meli' => [
        'enabled' => filter_var(env('AUTOPARTES_MELI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // 3.1: Permite preparar fichas localmente (panel, ChatGPT Bridge, candidatos locales, vista previa)
        // sin desactivar la protección global AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true para escrituras/consultas externas.
        'allow_local_prep_when_external_blocked' => filter_var(
            env('AUTOPARTES_MELI_ALLOW_LOCAL_PREP_WHEN_EXTERNAL_BLOCKED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'ai_enabled' => filter_var(
            env('AUTOPARTES_MELI_AI_ENABLED', env('AUTOPARTES_AI_ENABLED', false)),
            FILTER_VALIDATE_BOOLEAN
        ),
        'ai_kill_switch' => filter_var(env('AUTOPARTES_MELI_AI_KILL_SWITCH', false), FILTER_VALIDATE_BOOLEAN),
        'ai_provider' => (string) env('AUTOPARTES_MELI_AI_PROVIDER', env('AUTOPARTES_AI_PROVIDER', 'groq')),
        'ai_allowed_providers' => ['groq'],
        'ai_groq_model' => (string) env('AUTOPARTES_MELI_AI_GROQ_MODEL', env('AUTOPARTES_AI_GROQ_MODEL', 'openai/gpt-oss-120b')),
        'ai_allowed_groq_models' => ['openai/gpt-oss-120b', 'openai/gpt-oss-20b'],
        'ai_groq_endpoint' => (string) env('AUTOPARTES_MELI_AI_GROQ_ENDPOINT', 'https://api.groq.com/openai/v1/chat/completions'),
        'ai_allowed_endpoints' => ['https://api.groq.com/openai/v1/chat/completions'],
        'ai_groq_api_key' => env('AUTOPARTES_MELI_AI_GROQ_API_KEY'),
        'ai_groq_billing_verified_disabled' => filter_var(env('AUTOPARTES_MELI_AI_GROQ_BILLING_VERIFIED_DISABLED', false), FILTER_VALIDATE_BOOLEAN),
        'ai_allow_paid_providers' => false, // Política estricta $0 USD: nunca permitir proveedores de pago ni fallback automático.
        'ai_budget_policy_usd' => 0.00,
        'ai_contract_version' => '2.0',
        'ai_prompt_version' => '2026-12-09.v2',
        'ai_batch_size' => max(1, min(5, (int) env('AUTOPARTES_MELI_AI_BATCH_SIZE', env('AUTOPARTES_AI_BATCH_SIZE', 5)))),
        'ai_max_concurrency' => 1,
        'ai_timeout_seconds' => max(5, min(60, (int) env('AUTOPARTES_MELI_AI_TIMEOUT_SECONDS', 25))),
        'ai_max_retries' => max(0, min(2, (int) env('AUTOPARTES_MELI_AI_MAX_RETRIES', 1))),
        'ai_daily_request_limit' => max(1, (int) env('AUTOPARTES_MELI_AI_DAILY_REQUEST_LIMIT', 100)),
        'ai_per_minute_request_limit' => max(1, (int) env('AUTOPARTES_MELI_AI_PER_MINUTE_REQUEST_LIMIT', 10)),
        'ai_daily_token_limit' => max(1000, (int) env('AUTOPARTES_MELI_AI_DAILY_TOKEN_LIMIT', 100000)),
        'ai_per_minute_token_limit' => max(1000, (int) env('AUTOPARTES_MELI_AI_PER_MINUTE_TOKEN_LIMIT', 8000)),
        'ai_max_tokens_per_request' => max(256, min(4096, (int) env('AUTOPARTES_MELI_AI_MAX_TOKENS_PER_REQUEST', 1400))),
        // P1-04: Identificador lógico global de cuenta/proyecto Groq (NUNCA usar la API key como identificador).
        'ai_quota_scope_key' => (string) env('AUTOPARTES_MELI_AI_QUOTA_SCOPE_KEY', 'groq_default_free'),
        'ai_stale_run_timeout_seconds' => max(30, (int) env('AUTOPARTES_MELI_AI_STALE_RUN_TIMEOUT_SECONDS', 180)),
        'ai_category_metadata_ttl_days' => max(1, (int) env('AUTOPARTES_MELI_CATEGORY_TTL_DAYS', 30)),
        'chatgpt_bridge_enabled' => filter_var(
            env('AUTOPARTES_MELI_CHATGPT_BRIDGE_ENABLED', env('AUTOPARTES_AI_CHATGPT_BRIDGE_ENABLED', false)),
            FILTER_VALIDATE_BOOLEAN
        ),
        'chatgpt_max_import_bytes' => max(4096, (int) env('AUTOPARTES_MELI_CHATGPT_MAX_IMPORT_BYTES', 262144)),
        'categories_enabled' => filter_var(env('AUTOPARTES_MELI_CATEGORIES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // PASO 3.10: Banderas separadas de fotografías (todas deshabilitadas por defecto).
        'media_manager_enabled' => filter_var(
            env('AUTOPARTES_MELI_MEDIA_MANAGER_ENABLED', env('AUTOPARTES_MELI_MEDIA_ENABLED', false)),
            FILTER_VALIDATE_BOOLEAN
        ),
        'media_external_fetch_enabled' => filter_var(env('AUTOPARTES_MELI_MEDIA_EXTERNAL_FETCH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'media_upload_enabled' => filter_var(env('AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'media_allowed_hosts' => array_values(array_filter(array_map(
            static fn (string $h): string => strtolower(trim($h)),
            explode(',', (string) env('AUTOPARTES_MELI_MEDIA_ALLOWED_HOSTS', 'http2.mlstatic.com,mla-s1-p.mlstatic.com,mla-s2-p.mlstatic.com'))
        ))),
        'media_target_size' => max(500, min(2000, (int) env('AUTOPARTES_MELI_MEDIA_TARGET_SIZE', 1200))),
        'media_min_dimension' => max(200, min(1200, (int) env('AUTOPARTES_MELI_MEDIA_MIN_DIMENSION', 500))),
        'media_max_bytes' => max(262144, min(10 * 1024 * 1024, (int) env('AUTOPARTES_MELI_MEDIA_MAX_BYTES', 8 * 1024 * 1024))),
        'media_max_pixels' => max(1000000, (int) env('AUTOPARTES_MELI_MEDIA_MAX_PIXELS', 25000000)),
        'media_enabled' => filter_var(env('AUTOPARTES_MELI_MEDIA_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // PASO 4.10: Banderas separadas de publicación, escrituras ML, stock y pedidos (todas false por defecto).
        'publish_preview_enabled' => filter_var(env('AUTOPARTES_MELI_PUBLISH_PREVIEW_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'publish_validate_enabled' => filter_var(env('AUTOPARTES_MELI_PUBLISH_VALIDATE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'meli_writes_enabled' => filter_var(env('AUTOPARTES_MELI_WRITES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'publish_enabled' => filter_var(env('AUTOPARTES_MELI_PUBLISH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'bulk_publish_enabled' => filter_var(
            env('AUTOPARTES_MELI_BULK_PUBLISH_ENABLED', env('AUTOPARTES_MELI_BULK_ENABLED', false)),
            FILTER_VALIDATE_BOOLEAN
        ),
        'stock_sync_enabled' => filter_var(env('AUTOPARTES_MELI_STOCK_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // 3.2: Alias retrocompatible seguro entre AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE y AUTOPARTES_MELI_STOCK_SYNC_ALLOW_INCREASE (ambas false por defecto).
        'stock_sync_allow_remote_increase' => filter_var(
            env('AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE', env('AUTOPARTES_MELI_STOCK_SYNC_ALLOW_INCREASE', false)),
            FILTER_VALIDATE_BOOLEAN
        ),
        // 3.4: Reducción automática/manual de cupos de publicaciones activas deshabilitada durante el piloto.
        'active_quota_reduction_enabled' => filter_var(env('AUTOPARTES_MELI_ACTIVE_QUOTA_REDUCTION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'reconciliation_window_minutes' => max(5, (int) env('AUTOPARTES_MELI_RECONCILIATION_WINDOW_MINUTES', 30)),
        'orders_processing_enabled' => filter_var(env('AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'pilot_codes' => array_values(array_filter(array_map('trim', explode(',', (string) env('AUTOPARTES_MELI_PILOT_CODES', 'PH5536,PH5526,R-836'))))),
    ],
];

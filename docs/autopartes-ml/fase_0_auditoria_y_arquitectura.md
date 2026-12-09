# FASE 0 — Auditoría Dirigida y Arquitectura: Autopartes Mercado Libre con Inteligencia Artificial

**Repositorio:** `UlisesGianini32/api-llantas`  
**Rama productiva auditada:** `deploy/autopartes-hmo-r6` (`d3cbfa1cad30c438590341f56a614af9fbdb46e8`)  
**Dominio:** `mrpoolhmo.com`  
**Stack:** Laravel · React · Inertia · MariaDB 10.5 · Plesk  
**Alcance de esta fase:** Exclusivamente auditoría dirigida y diseño de arquitectura. **No** implementa código productivo, **no** ejecuta migraciones, **no** concede permisos ni realiza escrituras en Mercado Libre.

---

## 1. Diagnóstico Concreto

### 1.1 Estado actual de Autopartes Hermosillo en producción (`deploy/autopartes-hmo-r6`)
- **Aislamiento de BD y colas activo:** El módulo opera sobre conexión dedicada `autopartes` (`config/autopartes.php`, `AutopartesConnectionGuard`, `AutopartesModel`) y cola aislada `autopartes_database` / `autopartes`.
- **Datos confirmados en producción:**
  - `3,928` referencias importadas desde Excel original de **21 columnas inmutables** almacenadas en `automotive_catalog_rows.cells` (JSON).
  - `23` autopartes con stock físico real (`172` unidades físicas), originadas por la recepción confirmada `REC-HMO-20261112-0001` en la ubicación `HMO-REC-01`.
  - Regla de oro vigente: la columna `Qty` del Excel (`cells[6]`) es **estrictamente documental** y jamás se usa como stock comercial (`AutomotivePriceService::extractDocumentalReferences()`).
  - Los precios comerciales locales en MXN viven en `automotive_part_branch_settings` (`sale_price_mxn`, `price_status`, `is_sellable`, `sale_blocked`) y se gobiernan con `AutomotivePriceService::evaluateSellability()`, sin tocar `FormulaEngine` ni `price_rules`.
- **Brechas reales identificadas en `deploy/autopartes-hmo-r6`:**
  1. **Sin integración OpenAI/IA en la rama productiva:** No existe ningún cliente ni servicio OpenAI en `deploy/autopartes-hmo-r6`. *(Nota histórica: existen ramas antiguas `feature/autopartes-openai`, `feature/autopartes-meli-drafts`, `feature/autopartes-meli-publisher`, `feature/autopartes-media-pricing`, creadas antes de la arquitectura de aislamiento R1–R6; NO deben fusionarse directamente porque anteceden al aislamiento de conexión `autopartes` y `BranchCatalogAccess`.)*
  2. **Acoplamiento legado en `MeliPublishService`:** `MeliPublishService` aún recibe `User $user` y usa `$user->access_token`, mientras que el estándar multicuenta moderno del repositorio es `App\Services\MercadoLibre\MeliAccountApiClient` + `MeliAccount` (tokens cifrados con `SafeEncryptedString`, refresh automático 401, backoff 429 y `official_store_id` por cuenta).
  3. **Sin reservas de canal externo en Autopartes:** `automotive_inventory_balances` ya posee la columna `reserved_quantity` y `AutomotiveStockService` ya calcula `branchAvailableStock() = physical - reserved`, pero `AutomotiveMovementService::ALLOWED_REFERENCE_TYPES` solo autoriza referencias locales (`automotive_receipt`, `automotive_adjustment`, `automotive_pos_sale`, `automotive_pos_cancel`, `automotive_pos_return`) y todavía no expone transiciones de reserva/liberación/consumo para Mercado Libre.
  4. **Sin vínculo Autopartes ↔ Publicaciones ML ni soporte de compatibilidades vehiculares:** `MeliPublication` y `InventoryMeliOrderReservationService` pertenecen a la BD principal (`api_llantas`) y no deben acoplarse ni mezclarse con la BD `autopartes`.
  5. **Sin motor de fotografías para autopartes:** A diferencia de SYSCOM (que provee URLs de proveedor), el Excel de autopartes no trae URLs de fotos.

### 1.2 Productos piloto priorizados (identidad comercial NO asumida como verificada)
| Referencia | Descripción preliminar | Stock físico HMO | Estado de identidad comercial |
| :--- | :--- | :---: | :--- |
| `PH5536` | Filtro de aceite | 62 uds | **No verificada** (requiere corroboración de marca, MPN, UPC/EAN, medidas y compatibilidades) |
| `PH5526` | Filtro de aceite | 18 uds | **No verificada** |
| `R-836` | Balancín de motor | 28 uds | **No verificada** |

---

## 2. Inventario de Archivos y Clases Existentes Auditados

### 2.1 Módulo SYSCOM Mercado Libre y Publicador ML
- `app/Http/Controllers/SyscomMeliController.php` — Panel principal, filtros de cola (`categorizado`, `publicando`, `en_cola`, `pendiente`, `publicado`, `error`), edición de borrador, publicación individual y masiva.
- `app/Services/SyscomMeliPublishService.php` — Orquestación de publicación SYSCOM (categoría, guard, atributos obligatorios, `WARRANTY_TYPE`/`WARRANTY_TIME`, `catalog_listing: false`, fotos, `official_store_id`).
- `app/Services/SyscomMeliCategoryResolverService.php` y `app/Services/SyscomMeliCategoryGuardService.php` — Overrides aprobados por producto/categoría + validación anti-contradicción antes de publicar.
- `app/Services/SyscomImageNormalizerService.php` — Normalización en memoria (`normalizeToBytes()`) a lienzo blanco `1200×1200` (~92% de ocupación, JPG sin escribir a disco).
- `app/Http/Controllers/MeliPublishController.php` y `app/Services/MeliPublishService.php` — `uploadPictureBytes()` (`POST /pictures/items/upload`), `getCategoryAttributes()`, `getCategoryAttributesPublic()`, `mergeCategoryAttributes()`, `isUserProductSeller()`, `friendlyMlErrorMessage()`.
- `resources/js/Pages/Syscom/Index.jsx`, `Edit.jsx`, `MeliCategoryPicker.jsx` — Experiencia visual objetivo (columnas configurables en `localStorage`, filtros de cola con contadores, vista de costo/precio/recibes, selector de categoría ML y publicación individual/lote).

### 2.2 Cuentas ML, Webhooks, Pedidos e Inventario Principal (referencia de aislamiento)
- `app/Models/MeliAccount.php` y `app/Services/MercadoLibre/MeliAccountAccessService.php` — Cuentas ML multicuenta (`meli_user_id`, `official_store_id`, tokens cifrados `SafeEncryptedString`, acceso granular por usuario).
- `app/Services/MercadoLibre/MeliAccountApiClient.php` — Cliente HTTP oficial con auto-refresh OAuth (401), reintentos acotados y respeto de `Retry-After` (429).
- `app/Http/Controllers/MeliWebhookController.php` — Receptor de webhooks (`orders_v2`, `shipments`, `claims`, `questions`, `messages`); valida `application_id` y despacha a colas dedicadas (`meli`, `meli-orders-critical`).
- `app/Services/MeliOrderSyncService.php` y `app/Services/InventoryMeliOrderReservationService.php` — Sincronización y reservas del inventario principal (`inventory_products`). **Se mantiene 100% intacto y separado de Autopartes.**

### 2.3 Módulo Autopartes Hermosillo (conexión dedicada `autopartes`)
- `config/autopartes.php` y `routes/autopartes.php` — Feature flags (`AUTOPARTES_ENABLED`, `AUTOPARTES_CONTROLLERS_ENABLED`, `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS`) y prefijo `autopartes/{branch:code}`.
- `app/Support/AutopartesConnectionGuard.php` y `app/Models/AutopartesModel.php` — Garantizan que ninguna consulta o migración de Autopartes toque la BD principal.
- `app/Models/AutomotiveCatalogRow.php` y `app/Models/AutomotivePart.php` — 21 columnas inmutables (`cells`) + maestro independiente (`identity_status`: `provisional`, `ambiguous`, `verified`, `allow_receipt`, `verified_barcode`).
- `app/Services/Autopartes/AutomotiveStockService.php` — Lectura consolidada de `physical_quantity`, `reserved_quantity` y `available` por sucursal/ubicación sin N+1.
- `app/Services/Autopartes/AutomotiveMovementService.php` — Ledger inmutable con orden determinístico de locks `(part_id ASC, location_id ASC)` bajo InnoDB `REPEATABLE READ`.
- `app/Services/Autopartes/AutomotivePriceService.php` — Reglas de vendibilidad (`evaluateSellability()`) y precios comerciales MXN aprobados por sucursal.
- `app/Services/Autopartes/BranchCatalogAccess.php` — RBAC explícito por sucursal/catálogo sin bypass de rol ni wildcards.

---

## 3. Matriz de Reutilización (SYSCOM / ML / Autopartes)

| Componente existente | Clasificación | Decisión arquitectónica |
| :--- | :--- | :--- |
| `MeliAccountApiClient`, `MeliAccount`, `MeliAccountAccessService`, `MeliOAuthService` | **Reutilizar directo** | Única capa autorizada para OAuth, tokens, tiendas oficiales y llamadas HTTP a `api.mercadolibre.com`. |
| `AutomotivePart`, `AutomotiveCatalogRow`, `AutomotiveStockService`, `AutomotivePriceService`, `BranchCatalogAccess`, `AutopartesConnectionGuard` | **Reutilizar directo** | Fuente de verdad exclusiva de identidad, stock físico/disponible, precio comercial MXN y permisos en sucursal. |
| `SyscomImageNormalizerService::normalizeToBytes()` | **Extraer / Adaptar** | Extraer lógica pura de normalización en memoria (1200×1200 fondo blanco) a un servicio compartido neutro (`App\Services\Media\MeliImageNormalizer`) sin modificar `SyscomImageNormalizerService`. |
| `MeliPublishService` (`friendlyMlErrorMessage`, `mergeCategoryAttributes`, `uploadPictureBytes`) | **Adaptar (wrapper multicuenta)** | Crear `App\Services\Autopartes\Meli\AutomotiveMeliApiGateway` respaldado por `MeliAccountApiClient` (multicuenta), reutilizando los contratos de error/atributos sin alterar `MeliPublishService`. |
| `resources/js/Pages/Syscom/MeliCategoryPicker.jsx` y patrón visual de `Syscom/Index.jsx` | **Reutilizar / Clonar UI** | Reutilizar el patrón visual (tabla configurable, pills de cola, modal/editor lateral, publicación individual/lote) bajo `resources/js/Pages/Autopartes/Meli/*` consumiendo rutas de `autopartes/{branch:code}/meli/*`. |
| `SyscomMeliPublishService`, `SyscomProductPricingService`, `FormulaEngine`, `price_rules` | **NO reutilizar / NO tocar** | Específicos de SYSCOM/Llantas (USD/FX/reglas de precios). Autopartes usa su propio `AutomotivePriceService` + política de margen/comisión ML propia. |
| `InventoryMeliOrderReservationService` | **NO acoplar** | Pertenece a `inventory_products` en BD principal. Autopartes tendrá su propio `AutomotiveMeliOrderAllocationService` sobre la conexión `autopartes`. |
| Motor IA OpenAI, Motor de Fotos 4-niveles, Compatibilidades vehiculares ML, Vinculación `automotive_meli_listings` | **Desarrollar nuevo** | Módulos dedicados bajo `App\Services\Autopartes\Ai\*` y `App\Services\Autopartes\Meli\*`. |

---

## 4. Arquitectura Propuesta

```mermaid
flowchart LR
    Excel["automotive_catalog_rows (21 cols inmutables)"] --> Part["automotive_parts (BD autopartes)"]
    Stock["AutomotiveStockService (stock fisico - reservado)"] --> Draft["Borrador Comercial ML (automotive_meli_drafts)"]
    Price["AutomotivePriceService (precio MXN aprobado)"] --> Draft
    Part --> AI["Motor IA OpenAI (Structured Outputs + citas)"]
    AI --> Draft
    MLCat["Catalogo ML / Fabricantes / API Img / Camara Movil"] --> Media["Motor Fotos (en memoria -> picture_id ML)"]
    Media --> Draft
    Draft -->|"Aprobacion humana obligatoria"| Pub["AutomotiveMeliPublisher (MeliAccountApiClient)"]
    Pub -->|"POST /items + /compatibilities"| ML["API Mercado Libre"]
    ML -->|"Webhook orders_v2 / shipments"| Hook["Bridge desacoplado -> Cola autopartes_meli"]
    Hook --> Res["AutomotiveMeliReservationService (BD autopartes)"]
    Res -->|"reserve / release / fulfill"| Stock
```

### A. Catálogo Comercial Enriquecido
- Separa estrictamente los **datos fuente inmutables** (`automotive_catalog_rows.cells`) de los **datos comerciales enriquecidos** (`automotive_meli_drafts`).
- Ninguna inferencia de IA sobrescribe `automotive_catalog_rows` ni modifica `automotive_parts.identity_status` automáticamente; toda promoción a estado `ready_to_publish` exige revisión y aprobación humana explícita.

### B. Panel Visual Similar a SYSCOM Mercado Libre
- Rutas bajo `autopartes/{branch:code}/meli`:
  - **Bandeja principal (`Index.jsx`):** idéntica ergonomía a `Syscom/Index.jsx` — buscador, filtros de cola con contadores (`Con stock físico`, `Sin enriquecer`, `En revisión IA`, `Listos para publicar`, `Publicando`, `Publicados`, `Con error`, `Bloqueados/Ambiguos`), columnas configurables (`Código`, `MPN`, `Título ML`, `Marca`, `Stock disponible`, `Precio sucursal`, `Precio ML`, `Recibes ~`, `Fotos`, `Compatibilidades`, `MLM`, `Estado`, `Acciones`), selección múltiple para enriquecimiento o publicación controlada.
  - **Editor de publicación (`Edit.jsx`):** pestañas claras para *(1) Identidad & Excel 21 cols (solo lectura)*, *(2) Propuesta IA + evidencias/alertas*, *(3) Categoría ML & atributos obligatorios*, *(4) Compatibilidades vehiculares*, *(5) Fotos (4 fuentes + cámara celular)*, *(6) Precio ML, cuenta/tienda oficial y vista previa*.

### C. Motor de Inteligencia Artificial (OpenAI)
- **Propósito:** interpretar las 21 columnas del Excel, traducir al español técnico automotriz de México, normalizar/investigar marca y MPN, proponer título (≤ 60 caracteres, sin spam), sugerir categoría/dominio ML, completar atributos técnicos, redactar descripción limpia, sugerir compatibilidades vehiculares verificables y **señalar explícitamente campos faltantes o contradictorios**.
- **Regla anti-alucinación (Zero Hallucination):**
  - Salida estricta con **Structured Outputs** (`json_schema`, `strict: true`).
  - Cada campo sugerido lleva `value`, `confidence` (`high|medium|low|unknown`), `source_type` (`excel|manufacturer_catalog|ml_catalog|web_verified|unknown`) y `evidence_url` / `evidence_note`.
  - Si un dato (UPC/EAN, marca, compatibilidad, especificación) no tiene evidencia verificable, el modelo **debe** devolver `null` y agregar un bloqueo en `missing_or_contradictory_fields[]`. Jamás se inventan compatibilidades ni códigos universales.

### D. Motor de Fotografías (4 prioridades estrictas)
1. **Catálogo oficial de Mercado Libre** (`GET /products/search?site_id=MLM&q=...` / coincidencia exacta por MPN + marca + dominio): reutiliza `catalog_product_id` y/o `pictures` oficiales cuando exista coincidencia exacta validada por humano.
2. **Fabricantes y distribuidores con imágenes autorizadas:** lista blanca explícita de dominios autorizados (p. ej. catálogos oficiales de fabricantes de filtros/refacciones con permiso comercial); validación de resolución ≥ `500×500` (óptimo `1200×1200`), formato JPG/PNG, fondo blanco en portada.
3. **Proveedor de búsqueda de imágenes mediante API (sujeto a evaluación):** únicamente APIs comerciales con licencia clara y filtro de derechos (evaluar en Fase 2; prohibido scraping masivo de Google Images o fotos de otros vendedores).
4. **Fotografías propias tomadas desde celular:** reutiliza la experiencia móvil ya existente en el repositorio (`CameraBarcodeScanner` / `<input type="file" accept="image/*" capture="environment">`), comprimiendo y redimensionando en el navegador del celular (`Canvas API` a máx. `1200×1200` JPG ~85%) antes de subir, para luego normalizar en memoria y cargar directo a Mercado Libre.

### E. Publicación Individual y Masiva
- **Individual:** validación previa estricta (`sellability` + stock físico disponible > 0 + precio ML aprobado > 0 + al menos 1 foto válida con `ml_picture_id` o `source` autorizado + categoría hoja ML válida + atributos requeridos completos + cero contradicciones abiertas).
- **Masiva (habilitable en fase posterior vía flag):** encolada exclusivamente en cola aislada `autopartes_meli` con rate-limit conservador (máx. 1 publicación cada 2–3s, circuit breaker ante HTTP 429/403), nunca en las colas `default` ni `meli`.
- **Compatibilidades vehiculares:** tras crear/vincular el ítem (o `user_product`), enviar compatibilidades verificadas contra `POST /items/{item_id}/compatibilities` (o endpoint de `user-products` si la cuenta opera bajo el modelo User Products), validando primero marcas/modelos/años contra los dominios vehiculares oficiales de ML (`MLM-CARS_AND_VANS`) para evitar errores 400.

### F. Vinculación Publicación ↔ Autoparte ↔ Sucursal ↔ Cuenta ML
- Tabla dedicada `automotive_meli_listings` en la conexión `autopartes` que almacena `automotive_part_id`, `branch_id`, `meli_account_id` (referencia lógica a `meli_accounts.id` sin FK cruzada de BD), `mlm_id`, `user_product_id`, `catalog_product_id`, `seller_sku` (prefijo exclusivo `AP-HMO-{part_code}` para evitar cualquier colisión con `SYSCOM-*`, llantas o belleza), `official_store_id`, estado remoto y último stock/precio sincronizado.

### G. Reservas de Inventario y Sincronización de Pedidos/Cancelaciones/Devoluciones
- `MeliWebhookController` / `MeliOrderSyncService` (BD principal) **no** escribe directamente en la BD `autopartes`.
- En su lugar, cuando una orden ML contiene un `item_id` (`MLM`) o `seller_sku` (`AP-HMO-*`) perteneciente a Autopartes (verificado mediante un puente de solo lectura con bandera `AUTOPARTES_MELI_RESERVATIONS_ENABLED`), despacha un job idempotente a la cola aislada `autopartes_meli`.
- El job ejecuta `AutomotiveMeliReservationService` dentro de `AutopartesModel::transaction(...)` con locks determinísticos (`part_id ASC, location_id ASC`):
  - **Orden pagada (`paid`):** incrementa `reserved_quantity` (`automotive_meli_reserve`), reduciendo `available` en POS y en ML simultáneamente.
  - **Orden enviada/entregada (`shipped`/`delivered`):** consume reserva y descuenta `physical_quantity` (`automotive_meli_fulfill`).
  - **Orden cancelada antes de envío:** libera `reserved_quantity` (`automotive_meli_release`).
  - **Devolución física recibida e inspeccionada:** solo reingresa a stock tras confirmación física (nunca reingreso automático ciego).

---

## 5. Modelo de Datos Propuesto (100% en conexión aislada `autopartes`)

Todas las tablas se migrarán bajo `database/migrations/autopartes/` usando `AutopartesConnectionGuard::assertSafeForSchemaChange()`, sin FKs hacia `api_llantas`:

1. **`automotive_meli_drafts`** (1:1 por `automotive_part_id` + `branch_id` + `meli_account_id`):
   - `id`, `automotive_part_id`, `branch_id`, `meli_account_id`, `status` (`draft|ai_pending|in_review|ready|publishing|published|error|blocked`),
   - `title` (60), `description`, `brand_verified`, `mpn_verified`, `universal_code`, `universal_code_source`,
   - `meli_category_id`, `meli_category_path`, `meli_domain_id`, `catalog_product_id`, `listing_type_id`, `official_store_id`,
   - `attributes_json` (JSON atributos ML), `compatibilities_json` (JSON estructurado con evidencia),
   - `branch_price_mxn`, `ml_price_mxn`, `ml_price_mode` (`manual|margin_rule`), `estimated_net_receive_mxn`,
   - `ai_confidence`, `missing_fields_json`, `contradictions_json`, `approved_by`, `approved_at`, `last_error`, `timestamps`.
2. **`automotive_meli_ai_runs`** (auditoría y control de costos OpenAI):
   - `id`, `draft_id`, `automotive_part_id`, `input_hash` (SHA-256 para caché/idempotencia), `model`, `prompt_version`, `web_search_used` (bool), `input_tokens`, `output_tokens`, `cached_tokens`, `estimated_cost_usd` (decimal 10,6), `status`, `raw_structured_output` (JSON), `error_message`, `requested_by`, `created_at`.
3. **`automotive_meli_media`** (cero binarios permanentes en Plesk):
   - `id`, `draft_id`, `automotive_part_id`, `position`, `source_type` (`ml_catalog|manufacturer_url|api_search|mobile_camera`), `external_source_url`, `ml_picture_id`, `ml_secure_url`, `width`, `height`, `sha256`, `license_status` (`verified|pending|rejected`), `approved_by`, `approved_at`, `timestamps`.
4. **`automotive_meli_listings`** (vínculo productivo):
   - `id`, `draft_id`, `automotive_part_id`, `branch_id`, `meli_account_id`, `mlm_id` (unique por cuenta), `user_product_id`, `catalog_product_id`, `seller_sku` (unique `AP-HMO-*`), `permalink`, `ml_status`, `ml_sub_status`, `last_synced_stock`, `last_synced_price`, `compatibilities_synced_at`, `last_synced_at`, `timestamps`.
5. **`automotive_meli_order_allocations`** (idempotencia de reservas/consumos ML):
   - `id`, `branch_id`, `meli_account_id`, `meli_order_id_external`, `meli_order_line_key`, `automotive_part_id`, `automotive_location_id`, `mlm_id`, `quantity`, `state` (`reserved|fulfilled|released|return_pending|returned`), `last_movement_id`, `timestamps` + índice único `(meli_account_id, meli_order_id_external, meli_order_line_key)`.

---

## 6. Estrategia de Imágenes (Cero Almacenamiento Permanente en Plesk)

Según la documentación oficial vigente de Mercado Libre Developers (`POST /pictures/items/upload` y `pictures` en `/items`):
- **Requisitos técnicos ML:** mínimo `500×500 px` (recomendado `1200×1200 px` para activar zoom ≥ `800 px`), máx. `1920×1920 px`, peso máx. `10 MB`, formatos `JPG/JPEG/PNG` en RGB (evitar WEBP/AVIF en carga directa), portada obligatoria con fondo blanco puro sin marcas de agua ni textos.
- **Alojamiento definitivo en Mercado Libre:** al subir bytes vía `POST /pictures/items/upload`, ML aloja la fotografía en su CDN (`mlstatic.com`) y devuelve `picture_id` + `secure_url`. Nuestra BD **únicamente guarda `ml_picture_id`, `ml_secure_url`, procedencia (`source_type`), `sha256` y metadatos**.
- **Procesamiento temporal y borrado automático:**
  - Para URLs autorizadas de fabricantes y fotos de celular: compresión en navegador del celular (Canvas API → JPG `1200×1200`, < 350 KB) → normalización en memoria en PHP (`GD`, `ob_start()` + `imagejpeg()`, sin escribir disco; si se requiere borrador temporal antes de subir a ML, usar disco temporal `storage/app/tmp_autopartes_media` con TTL de 24 h y comando de purga programado).
  - Para catálogo oficial ML: referencia directa al `catalog_product_id` / `picture_id` sin descarga local.
- **Almacenamiento externo (S3/R2):** **No necesario en Fase 1–2**. Solo se evaluaría en Fase 4 si el negocio requiere conservar archivos originales de alta resolución fuera de ML (Cloudflare R2 tiene 10 GB/mes gratuitos y 0 costo de egreso).
- **Cumplimiento legal:** prohibido scraping masivo de Google Images o reutilización de fotos de terceros/competidores sin autorización.

---

## 7. Estrategia de OpenAI y Control de Costos

### 7.1 Selección de modelos y Structured Outputs
- **Modelo principal recomendado:** `gpt-4.1-mini` (contexto 1M, alta precisión técnica en extracción/traducción y Structured Outputs estrictos: `\$0.40 / 1M` tokens de entrada, `\$0.10 / 1M` en caché, `\$1.60 / 1M` salida).
- **Modelo económico para clasificación/traducción simple sin búsqueda:** `gpt-4o-mini` (`\$0.15 / 1M` entrada, `\$0.60 / 1M` salida; 50% menos con Batch API).
- **Web Search (solo bajo demanda y acotado):** tarifa base ~`\$10 / 1,000` llamadas (`\$0.01` por consulta) + bloque fijo de 8,000 tokens de entrada por búsqueda (~`\$0.0032` en `gpt-4.1-mini`). **Solo se activa** cuando el Excel + catálogo ML no aportan datos suficientes.

### 7.2 Estimación de costos
| Escenario | Volumen | Sin Web Search (`gpt-4.1-mini`) | Con 1 Web Search por ref. |
| :--- | :---: | :---: | :---: |
| **3 productos piloto** (`PH5536`, `PH5526`, `R-836`) | 3 refs | ~`\$0.01` USD | ~`\$0.05` USD |
| **23 autopartes con stock físico** | 23 refs | ~`\$0.07` USD | ~`\$0.35` USD |
| **Catálogo completo (solo bajo demanda, nunca masivo ciego)** | 3,928 refs | ~`\$11.50` USD | ~`\$59.00` USD |

### 7.3 Controles obligatorios de gasto y seguridad
- **Caché semántica por `input_hash` (SHA-256):** no re-invocar OpenAI si el Excel + prompt no cambiaron, salvo acción explícita de "Re-enriquecer".
- **Presupuestos duros en config:** `AUTOPARTES_OPENAI_DAILY_BUDGET_USD=2.00`, `AUTOPARTES_OPENAI_MAX_CALLS_PER_DAY=100`, `AUTOPARTES_OPENAI_MAX_WEB_SEARCH_PER_ITEM=2`.
- **Aislamiento de credenciales:** `OPENAI_API_KEY` exclusivamente en `.env` (nunca en frontend, logs ni payloads de auditoría).
- **Cola dedicada:** `autopartes_ai` con concurrencia 1 y backoff exponencial ante HTTP 429.

---

## 8. Estrategia de Inventario y Reservas

1. **Fuente única de stock:** `AutomotiveStockService::branchAvailableStock($part, $branch)` = `SUM(physical_quantity) - SUM(reserved_quantity)` en `automotive_inventory_balances` (conexión `autopartes`). **Nunca** `Qty` del Excel.
2. **Extensión controlada de `AutomotiveMovementService`:** agregar al `ALLOWED_REFERENCE_TYPES` únicamente:
   - `automotive_meli_reserve` (incrementa `reserved_quantity`, mantiene `physical_quantity`),
   - `automotive_meli_release` (decrementa `reserved_quantity`),
   - `automotive_meli_fulfill` (decrementa `reserved_quantity` y `physical_quantity` atómicamente),
   - `automotive_meli_return` (solo tras inspección física confirmada).
3. **Buffer de seguridad configurable:** `AUTOPARTES_MELI_STOCK_BUFFER=0` (configurable por sucursal; si el disponible llega a 0, pausar publicación ML automáticamente cuando `AUTOPARTES_MELI_STOCK_SYNC_ENABLED=true`).
4. **Cero interferencia con POS Hermosillo:** al compartir `automotive_inventory_balances` bajo locks determinísticos `(part_id ASC, location_id ASC)`, una venta ML reservada descuenta inmediatamente el disponible visible en POS y viceversa, evitando sobreventa.

---

## 9. Permisos Requeridos (`BranchCatalogAccess`)

Nuevas capacidades explícitas por sucursal (sin herencia de roles ni wildcards; **no** se conceden en producción durante Fase 0):
- `automotive.meli.view` — Ver bandeja y detalle de Autopartes ML.
- `automotive.meli.enrich` — Ejecutar enriquecimiento IA (OpenAI) y editar borradores.
- `automotive.meli.media.manage` — Asociar/cargar y aprobar fotografías.
- `automotive.meli.publish` — Aprobar borrador y publicar individualmente en ML.
- `automotive.meli.publish.bulk` — Publicación masiva en lote.
- `automotive.meli.sync` — Sincronizar stock/precio y revisar asignaciones de pedidos ML.

Además, para cualquier operación contra una cuenta ML específica, el actor deberá pasar `MeliAccountAccessService` para esa `MeliAccount`.

---

## 10. Feature Flags (Todos `false` por defecto en `config/autopartes.php`)

```php
'meli' => [
    'enabled' => filter_var(env('AUTOPARTES_MELI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'ai_enabled' => filter_var(env('AUTOPARTES_OPENAI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'ai_web_search_enabled' => filter_var(env('AUTOPARTES_OPENAI_WEB_SEARCH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'ai_daily_budget_usd' => (float) env('AUTOPARTES_OPENAI_DAILY_BUDGET_USD', 2.00),
    'media_upload_enabled' => filter_var(env('AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'publish_enabled' => filter_var(env('AUTOPARTES_MELI_PUBLISH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'bulk_publish_enabled' => filter_var(env('AUTOPARTES_MELI_BULK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'stock_sync_enabled' => filter_var(env('AUTOPARTES_MELI_STOCK_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'reservations_enabled' => filter_var(env('AUTOPARTES_MELI_RESERVATIONS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'pilot_only_codes' => env('AUTOPARTES_MELI_PILOT_CODES', ''), // ej. PH5536,PH5526,R-836
],
```
Y respetar siempre el candado maestro existente `config('autopartes.block_external_channels')`.

---

## 11. Riesgos y Bloqueos Reales

| Riesgo / Bloqueo | Impacto | Mitigación concreta |
| :--- | :---: | :--- |
| **Identidad no verificada de los 3 pilotos (`PH5536`, `PH5526`, `R-836`)** | Alto | Bloquear publicación hasta verificación física/documental (marca, MPN, foto real, código de barras) y aprobación humana en el borrador. |
| **Compatibilidades vehiculares erróneas o rechazadas (HTTP 400 ML)** | Alto | Validar contra dominios oficiales ML (`MLM-CARS_AND_VANS`) y exigir evidencia/fuente verificable; nunca enviar compatibilidades generadas sin respaldo. |
| **Propiedad intelectual en fotografías** | Alto | Priorizar catálogo oficial ML y fotos propias desde celular; lista blanca estricta de fabricantes; prohibir scraping de Google/competidores. |
| **Acoplamiento accidental de BD (`autopartes` ↔ `api_llantas`)** | Crítico | `AutopartesConnectionGuard` en cada servicio/migración + pruebas automatizadas de aislamiento de conexión y cero escrituras en `inventory_products`. |
| **Saturación de colas productivas (`default`, `meli`, `meli-orders-critical`)** | Alto | Colas separadas `autopartes_ai` y `autopartes_meli` sobre `autopartes_database` con límites de concurrencia y backoff 429. |
| **Cuentas ML en modelo User Products vs ítems tradicionales** | Medio | `AutomotiveMeliApiGateway` debe detectar `isUserProductSeller` por `MeliAccount` y adaptar atributos/compatibilidades. |
| **Bloqueos IP / PolicyAgent (HTTP 403) en Plesk** | Medio | Reutilizar `services.meli.http_proxy` y manejo de errores claros en `MeliAccountApiClient`. |
| **Cálculo de rentabilidad / H6 REVENTA en ventas futuras de Autopartes** | Medio | Registrar `seller_sku` exclusivo `AP-HMO-*` para que el módulo de rentabilidad (SYSCOM/Llantas) siga excluyendo autopartes automáticamente hasta definir su propio canal contable. |

---

## 12. Plan de Implementación por Fases (Priorizando los 3 Pilotos)

- **Fase 1 — Fundaciones, BD aislada y Panel Base (solo lectura + borradores):**
  - Migraciones aditivas en `database/migrations/autopartes/` (`drafts`, `ai_runs`, `media`, `listings`, `order_allocations`).
  - Capacidades en `BranchCatalogAccess` y feature flags en `config/autopartes.php` (todos `false`).
  - Panel `Autopartes/Meli/Index.jsx` y `Edit.jsx` replicando ergonomía SYSCOM ML, filtrado inicialmente a las 23 piezas con stock físico y destacando los 3 pilotos (`PH5536`, `PH5526`, `R-836`).
- **Fase 2 — Motor IA OpenAI + Categoría/Atributos ML (solo lectura ML + borradores):**
  - `OpenAiAutomotiveEnrichmentService` con Structured Outputs, caché por `input_hash`, presupuestos diarios y alertas de contradicción.
  - `AutomotiveMeliApiGateway` sobre `MeliAccountApiClient` para predictor de categorías, atributos requeridos y búsqueda en catálogo ML.
  - Validación completa de borradores de los 3 pilotos (`PH5536`, `PH5526`, `R-836`) con revisión humana.
- **Fase 3 — Motor de Fotografías + Publicación Individual Controlada (Pilotos):**
  - `MeliImageNormalizer` en memoria + captura/compresión desde celular + subida a `POST /pictures/items/upload` guardando solo `ml_picture_id`/`ml_secure_url`.
  - Publicación individual bajo `AUTOPARTES_MELI_PUBLISH_ENABLED` y `AUTOPARTES_MELI_PILOT_CODES=PH5536,PH5526,R-836`, incluyendo compatibilidades verificadas.
- **Fase 4 — Inventario, Reservas ML y Webhooks Aislados:**
  - Extensión de `AutomotiveMovementService` (`reserve/release/fulfill/return`) y `AutomotiveMeliReservationService` en cola `autopartes_meli`.
  - Sincronización bidireccional de stock (`available`) con buffer configurable y pausa automática en stock 0.
- **Fase 5 — Escalamiento Controlado (23 piezas con stock → lote masivo):**
  - Habilitación opcional de publicación masiva (`AUTOPARTES_MELI_BULK_ENABLED`) sobre cola `autopartes_meli` con circuit breaker y tablero de salud.

---

## 13. Pruebas Necesarias (Obligatorias antes de cada despliegue)

1. **Aislamiento estricto:** verificar que ninguna consulta/migración/job de Autopartes ML escribe en `api_llantas`, `inventory_products`, `syscom_products`, `llantas`, `price_rules` ni en las colas `default`/`meli`.
2. **Inmutabilidad del Excel y stock real:** verificar que las 21 columnas de `automotive_catalog_rows.cells` permanecen intactas y que `Qty` documental nunca se usa como `available_quantity` en ML.
3. **Contratos IA OpenAI (mockeados):** Structured Outputs válidos, manejo de datos faltantes/contradictorios (sin alucinar UPC ni compatibilidades), caché por `input_hash`, límite de presupuesto diario y backoff 429.
4. **Imágenes sin almacenamiento permanente:** normalización en memoria `1200×1200`, rechazo de `< 500×500` o formatos inválidos, persistencia exclusiva de `ml_picture_id`/`ml_secure_url` y purga de temporales.
5. **Publicación controlada (mockeada ML):** bloqueo cuando falta aprobación humana, precio MXN, stock físico, foto válida o cuenta ML autorizada; payload correcto para `PH5536`, `PH5526` y `R-836`; manejo de 400/401/403/429.
6. **Concurrencia de reservas en MariaDB 10.5:** carreras simultáneas POS Hermosillo vs orden ML sobre el mismo `automotive_part_id` sin sobreventa ni deadlocks, idempotencia de webhooks repetidos y reversión limpia ante cancelación.
7. **Permisos y feature flags:** acceso denegado sin capacidad explícita en `BranchCatalogAccess` y bloqueo total cuando los flags están en `false` o `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true`.
8. **Cero regresiones:** suites existentes de Autopartes R1–R6, SYSCOM, Rentabilidad/H1–H6 y Pedidos R4.4/R4.4.1 al 100% en verde.

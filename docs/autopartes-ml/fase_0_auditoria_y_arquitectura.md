# FASE 0 — Auditoría Dirigida y Arquitectura: Autopartes Mercado Libre con Inteligencia Artificial ($0 USD)

**Repositorio:** `UlisesGianini32/api-llantas`  
**Rama productiva auditada:** `deploy/autopartes-hmo-r6` (`d3cbfa1cad30c438590341f56a614af9fbdb46e8`)  
**Dominio:** `mrpoolhmo.com`  
**Stack:** Laravel · React · Inertia · MariaDB 10.5 · Plesk  
**Presupuesto de APIs de IA y búsqueda de imágenes:** **\$0.00 USD** (cero facturación, cero fallback a proveedores de pago).  
**Alcance de esta fase:** Exclusivamente auditoría dirigida y diseño de arquitectura. **No** implementa código productivo, **no** ejecuta migraciones, **no** contrata servicios ni realiza escrituras en Mercado Libre.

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
  1. **Sin integración de IA en la rama productiva:** No existe ningún cliente ni abstracción de proveedores de IA en `deploy/autopartes-hmo-r6`. *(Nota histórica: las ramas antiguas `feature/autopartes-openai`, `feature/autopartes-meli-*` anteceden al aislamiento R1–R6 y NO deben fusionarse directamente.)*
  2. **Acoplamiento legado en `MeliPublishService`:** `MeliPublishService` recibe `User $user` (`$user->access_token`), mientras que el estándar multicuenta moderno es `App\Services\MercadoLibre\MeliAccountApiClient` + `MeliAccount` (tokens cifrados `SafeEncryptedString`, refresh 401, backoff 429 y `official_store_id` por cuenta).
  3. **Sin reservas de canal externo en Autopartes:** `automotive_inventory_balances` ya posee `reserved_quantity` y `AutomotiveStockService` ya calcula `branchAvailableStock() = physical - reserved`, pero `AutomotiveMovementService::ALLOWED_REFERENCE_TYPES` solo autoriza referencias locales POS/recepciones.
  4. **Sin vínculo Autopartes ↔ Publicaciones ML ni soporte de compatibilidades vehiculares:** `MeliPublication` y `InventoryMeliOrderReservationService` pertenecen a `api_llantas` y deben mantenerse totalmente separados de `autopartes`.
  5. **Sin motor de fotografías para autopartes:** El Excel no contiene URLs de fotos.

### 1.2 Productos piloto priorizados (identidad comercial NO asumida como verificada)
| Referencia | Descripción preliminar | Stock físico HMO | Estado de identidad comercial |
| :--- | :--- | :---: | :--- |
| `PH5536` | Filtro de aceite | 62 uds | **No verificada** (requiere corroboración de marca, MPN, UPC/EAN, medidas y compatibilidades) |
| `PH5526` | Filtro de aceite | 18 uds | **No verificada** |
| `R-836` | Balancín de motor | 28 uds | **No verificada** |

---

## 2. Inventario de Archivos y Clases Existentes Auditados

### 2.1 Módulo SYSCOM Mercado Libre y Publicador ML
- `app/Http/Controllers/SyscomMeliController.php` — Panel principal, filtros de cola con contadores, edición de borrador, publicación individual y masiva.
- `app/Services/SyscomMeliPublishService.php` — Orquestación SYSCOM (categoría, guard, atributos obligatorios, garantía, fotos, `official_store_id`).
- `app/Services/SyscomMeliCategoryResolverService.php` y `app/Services/SyscomMeliCategoryGuardService.php` — Overrides aprobados por producto/categoría y validación anti-contradicción.
- `app/Services/SyscomImageNormalizerService.php` — Normalización en memoria (`normalizeToBytes()`) a lienzo blanco `1200×1200` (~92% de ocupación, JPG sin escribir a disco).
- `app/Http/Controllers/MeliPublishController.php` y `app/Services/MeliPublishService.php` — `uploadPictureBytes()` (`POST /pictures/items/upload`), `getCategoryAttributes()`, `getCategoryAttributesPublic()`, `mergeCategoryAttributes()`, `isUserProductSeller()`, `friendlyMlErrorMessage()`.
- `resources/js/Pages/Syscom/Index.jsx`, `Edit.jsx`, `MeliCategoryPicker.jsx` — Experiencia visual objetivo.

### 2.2 Cuentas ML, Webhooks, Pedidos e Inventario Principal (referencia de aislamiento)
- `app/Models/MeliAccount.php`, `app/Services/MercadoLibre/MeliAccountAccessService.php`, `app/Services/MercadoLibre/MeliAccountApiClient.php`.
- `app/Http/Controllers/MeliWebhookController.php`, `app/Services/MeliOrderSyncService.php`, `app/Services/InventoryMeliOrderReservationService.php` *(se mantienen 100% intactos y aislados de Autopartes)*.

### 2.3 Módulo Autopartes Hermosillo (conexión dedicada `autopartes`)
- `config/autopartes.php`, `routes/autopartes.php`, `app/Support/AutopartesConnectionGuard.php`, `app/Models/AutopartesModel.php`.
- `app/Models/AutomotiveCatalogRow.php`, `app/Models/AutomotivePart.php`, `app/Services/Autopartes/AutomotiveStockService.php`, `app/Services/Autopartes/AutomotiveMovementService.php`, `app/Services/Autopartes/AutomotivePriceService.php`, `app/Services/Autopartes/BranchCatalogAccess.php`.

---

## 3. Matriz de Reutilización (SYSCOM / ML / Autopartes)

| Componente existente | Clasificación | Decisión arquitectónica |
| :--- | :--- | :--- |
| `MeliAccountApiClient`, `MeliAccount`, `MeliAccountAccessService`, `MeliOAuthService` | **Reutilizar directo** | Única capa autorizada para OAuth, tokens, tiendas oficiales, predictor de categorías (`domain_discovery`) y llamadas a `api.mercadolibre.com`. |
| `AutomotivePart`, `AutomotiveCatalogRow`, `AutomotiveStockService`, `AutomotivePriceService`, `BranchCatalogAccess`, `AutopartesConnectionGuard` | **Reutilizar directo** | Fuente única de identidad, stock disponible, precio MXN aprobado y permisos explícitos por sucursal. |
| `SyscomImageNormalizerService::normalizeToBytes()` | **Extraer / Adaptar** | Extraer normalización pura en memoria (`1200×1200` fondo blanco) a `App\Services\Media\MeliImageNormalizer` sin tocar `SyscomImageNormalizerService`. |
| `MeliPublishService` (`friendlyMlErrorMessage`, `mergeCategoryAttributes`, `uploadPictureBytes`) | **Adaptar (wrapper multicuenta)** | `App\Services\Autopartes\Meli\AutomotiveMeliApiGateway` sobre `MeliAccountApiClient` sin modificar `MeliPublishService`. |
| `Syscom/MeliCategoryPicker.jsx` y patrón visual `Syscom/Index.jsx` | **Reutilizar / Clonar UI** | Replicar experiencia visual bajo `resources/js/Pages/Autopartes/Meli/*` agregando selector de proveedor IA gratuito y puente ChatGPT Plus. |
| `SyscomMeliPublishService`, `SyscomProductPricingService`, `FormulaEngine`, `price_rules` | **NO reutilizar / NO tocar** | Exclusivos de SYSCOM/Llantas/Belleza. |
| `InventoryMeliOrderReservationService` | **NO acoplar** | Exclusivo de `inventory_products` en `api_llantas`. Autopartes usa su propio servicio de reservas en conexión `autopartes`. |
| Capa `AutomotiveAiProvider` ($0 USD), Puente ChatGPT Plus (Export/Prompt/Import/Diff), Motor de Fotos gratuito, Compatibilidades ML | **Desarrollar nuevo** | Módulos dedicados bajo `App\Services\Autopartes\Ai\*` y `App\Services\Autopartes\Meli\*`. |

---

## 4. Arquitectura Propuesta ($0 USD en IA)

```mermaid
flowchart LR
    Excel["automotive_catalog_rows (21 cols inmutables)"] --> Part["automotive_parts (BD autopartes)"]
    Part -->|"Solo datos tecnicos publicos"| Research["Capa 1: Investigacion de Fuentes (ML Catalog + Domain Discovery + ChatGPT Plus Export/Import)"]
    Research -->|"Evidencia verificable"| Gen["Capa 2: Generacion de Contenido via AutomotiveAiProvider ($0 USD)"]
    Gen --> Providers["Groq gpt-oss-120b/20b | Gemini Free | OpenRouter :free | Ollama | Manual ChatGPT"]
    Providers -->|"JSON Schema estricto + Cache"| Draft["Borrador Comercial (automotive_meli_drafts)"]
    Media["Fotos: Catalogo ML / Fabricantes / Celular / Pegado Portapapeles / URLs"] -->|"Memoria -> picture_id ML"| Draft
    Stock["AutomotiveStockService (fisico - reservado)"] --> Draft
    Price["AutomotivePriceService (MXN aprobado)"] --> Draft
    Draft -->|"Diff + Aprobacion humana"| Pub["AutomotiveMeliPublisher (MeliAccountApiClient)"]
    Pub -->|"POST /items + /compatibilities"| ML["API Mercado Libre"]
    ML -->|"Webhook -> Cola autopartes_meli"| Res["AutomotiveMeliReservationService (BD autopartes)"]
    Res -->|"reserve / release / fulfill"| Stock
```

### Separación obligatoria: Investigación de Fuentes vs Generación de Contenido
1. **Capa de Investigación de Fuentes (determinística / verificable):**
   - Predictor oficial de categorías de Mercado Libre (`GET /sites/MLM/domain_discovery/search?q=...`) + atributos oficiales de la categoría (`GET /categories/{id}/attributes`).
   - Búsqueda en catálogo oficial de Mercado Libre (`GET /products/search?site_id=MLM&q=...`).
   - Investigación asistida por usuario en **ChatGPT Plus** (vía puente semiautomático de exportación/importación con citas) o catálogos oficiales de fabricantes.
2. **Capa de Generación y Estructuración de Contenido (`AutomotiveAiProvider`):**
   - Toma los datos técnicos del Excel + resultados oficiales de ML/fuentes y genera/traduce título (≤ 60 chars), descripción limpia, normalización de atributos y detección de vacíos/contradicciones.
   - **Prohibido** inventar compatibilidades, códigos universales (UPC/EAN), marcas o fuentes no respaldadas por la Capa 1.

---

## 5. Estrategia de Proveedores de IA ($0 USD) y Control de Cuotas

### 5.1 Interfaz común `AutomotiveAiProvider`
```php
interface AutomotiveAiProvider
{
    public function name(): string;
    public function model(): string;
    public function isFreeTier(): bool; // MUST be true cuando AUTOPARTES_AI_ALLOW_PAID_PROVIDERS=false
    public function enrichPart(AutomotiveAiInput $input): AutomotiveAiResult;
}
```
- **Selección por configuración (`AUTOPARTES_AI_PROVIDER`):** `groq` (default) | `groq_20b` | `gemini_free` | `openrouter_free` | `ollama` | `manual_chatgpt` | `openai` *(opcional desactivada)*.
- **Bloqueo duro anti-pago:** `AutomotiveAiManager` valida `$provider->isFreeTier() === true` antes de invocar cualquier proveedor; **prohibido** el fallback automático hacia modelos de pago (`AUTOPARTES_AI_ALLOW_PAID_PROVIDERS=false` por defecto).
- **Detención limpia al agotar cuota:** ante HTTP `429` o headers `x-ratelimit-remaining-* == 0` / tope diario propio, se detiene el lote inmediatamente (`status = ai_quota_exhausted`), sin reintentos agresivos ni cambio a proveedores de pago.
- **Lotes iniciales acotados:** máximo **5 productos por lote** (`AUTOPARTES_AI_BATCH_SIZE=5`), 1 producto por llamada para respetar holgadamente límites de TPM (p. ej. 8,000 TPM en Groq).
- **Caché persistente por `input_hash` (SHA-256):** evita consultas repetidas para la misma autoparte + versión de prompt.
- **Validación estricta de JSON en PHP:** toda respuesta de cualquier proveedor pasa por un validador estricto de JSON Schema en PHP (`AutomotiveAiResponseValidator`); cualquier respuesta malformada o sin estructura válida se rechaza sin sobrescribir el borrador.

### 5.2 Evaluación oficial de proveedores gratuitos (verificada en documentación vigente)

| Proveedor | Modelos | Cuotas nivel gratuito verificadas | Política de datos / entrenamiento | Restricciones de uso en este proyecto |
| :--- | :--- | :--- | :--- | :--- |
| **1. Groq (Primera opción)** | `openai/gpt-oss-120b` (principal) y `openai/gpt-oss-20b` (alternativa rápida) | **30 RPM · 1,000 RPD · 8,000 TPM · 200,000 TPD** por modelo (sin tarjeta de crédito; headers `x-ratelimit-*`). | **No entrena con datos del cliente.** Sin retención a largo plazo por defecto (máx. 30 días en logs de seguridad; opción ZDR en consola). | Ideal como proveedor primario por privacidad y cuota. Mantener prompts compactos (< 2,500 tokens) por el límite de 8,000 TPM. |
| **2. Google Gemini API (Nivel gratuito)** | Modelos Flash gratuitos en Google AI Studio | Cuotas por proyecto (RPM/TPM/RPD según modelo; reinicio 00:00 PT; sin cuenta de facturación). | **Atención (México):** en nivel gratuito Google **sí puede usar prompts/respuestas para entrenar modelos y permitir revisión humana**. | **Permitido únicamente con datos técnicos públicos** del catálogo (MPN, marca, descripción). Prohibido enviar precios, costos, clientes o datos internos. |
| **3. OpenRouter (`:free`)** | Exclusivamente IDs con sufijo `:free` | Cuenta sin créditos (`$0`): **50 RPD · 20 RPM** (global, reinicio 00:00 UTC). | OpenRouter no loguea prompts por defecto, pero la privacidad depende del proveedor upstream del modelo `:free`. | Enforcer en código exige `str_ends_with($model, ':free')`; detener ante 429 upstream; solo datos técnicos públicos. |
| **4. Ollama (Local futuro)** | Modelos abiertos locales (p. ej. `gpt-oss:20b`, `qwen2.5`, `llama3`) | Sin límites externos (\$0 USD). | **100% privado local**, cero salida de datos. | Requiere servidor/equipo local con RAM/GPU dedicada; no instalar en Plesk. |
| **5. ChatGPT Plus (Manual/Semiautomático)** | Suscripción existente del usuario | Incluido en suscripción actual (\$0 API adicional). | Controlado por el usuario en su cuenta. | **Sin automatización web** (prohibido scraping, cookies o credenciales). Solo exportación/prompt/importación con Diff. |
| **6. OpenAI API (Opcional desactivada)** | N/A por defecto | De pago. | Sin entrenamiento API. | **Desactivada por defecto** (`AUTOPARTES_OPENAI_ENABLED=false`). Nunca se usa como fallback. |

### 5.3 Política de privacidad saliente (Data Minimization)
A ningún proveedor externo de IA se enviará jamás: tokens OAuth, API keys, nombres/datos de clientes, RFC, costos de compra, precios internos/márgenes, stock físico real, folios de recepción ni movimientos financieros. El payload saliente se limita estrictamente a: `code`, `item_number`, `manufacturer_part_number`, `vendor_name`, `category`, `subcategory`, `description`, `applicable_models` y categorías/atributos públicos de Mercado Libre.

---

## 6. Integración Semiautomática con ChatGPT Plus (Sin Scraping ni API de Pago)

Flujo integrado en `Autopartes/Meli/Index.jsx` y `Edit.jsx` (sin automatizar la interfaz web de ChatGPT):
1. **Selección y exportación (lotes de hasta 5 productos):** el usuario selecciona autopartes (ej. `PH5536`, `PH5526`, `R-836`) y exporta un paquete sanitizado en **JSON** o **Excel (.xlsx)** que contiene exclusivamente los identificadores internos (`automotive_part_id`, `code`) y los datos técnicos públicos del Excel original.
2. **Generación automática de prompt + Copiar al portapapeles:** el sistema genera un prompt estructurado con el contrato JSON exacto requerido (título ≤ 60, marca, MPN, descripción, atributos sugeridos, compatibilidades con fuente verificable, campos faltantes/contradictorios y prohibición explícita de inventar datos) y ofrece un botón **"Copiar prompt"**.
3. **Investigación en ChatGPT Plus:** el usuario pega el prompt + archivo en su sesión de ChatGPT Plus y obtiene el JSON/Excel de fichas comerciales.
4. **Importación, emparejamiento y vista de diferencias (Diff):**
   - El usuario sube el JSON/Excel o pega el JSON en el modal de importación.
   - El backend valida el JSON Schema estricto, empareja cada ficha exclusivamente por `automotive_part_id` + `code` (rechazando filas desconocidas o ambiguas) y **jamás** aplica cambios directamente.
   - La interfaz presenta un **Diff campo por campo** (Valor actual vs Propuesta ChatGPT + Evidencias/Alertas) para que el usuario apruebe o descarte cada campo antes de guardar en `automotive_meli_drafts`.

---

## 7. Estrategia de Imágenes ($0 USD y Cero Almacenamiento Permanente en Plesk)

Prioridad estricta (sin buscadores de imágenes de pago y sin scraping de Google Images ni fotos de competidores sin autorización):
1. **Catálogo oficial de Mercado Libre** (`GET /products/search?site_id=MLM&q=...`): asociación a `catalog_product_id` / `picture_id` oficial cuando exista coincidencia exacta verificada por humano.
2. **Fabricantes y distribuidores con imágenes autorizadas:** URLs de lista blanca verificada; descarga temporal en memoria, normalización `1200×1200` fondo blanco RGB (`MeliImageNormalizer`) y carga a ML.
3. **Captura desde celular + Pegado de imágenes desde portapapeles (`Ctrl+V`) + URLs autorizadas:**
   - Captura móvil (`<input type="file" accept="image/*" capture="environment">`) y pegado directo (`onPaste` de `ClipboardEvent`) en el navegador.
   - Compresión y redimensionado client-side en navegador (`Canvas API` → JPG `1200×1200`, < 350 KB, validación mínima `500×500`).
4. **Alojamiento definitivo en Mercado Libre:** subida vía `POST /pictures/items/upload` (adaptado a `MeliAccountApiClient`) guardando en BD **únicamente `ml_picture_id`, `ml_secure_url`, `source_type`, `sha256` y metadatos**. Si se usa staging temporal antes de publicar, se purga automáticamente (< 24 h) para mantener Plesk limpio.

---

## 8. Modelo de Datos Propuesto (100% en conexión aislada `autopartes`)

Migraciones aditivas en `database/migrations/autopartes/` con `AutopartesConnectionGuard`, sin FKs hacia `api_llantas` y sin alterar `automotive_catalog_rows.cells` (21 columnas inmutables):
1. **`automotive_meli_drafts`**: borrador comercial por `(automotive_part_id, branch_id, meli_account_id)`, título, descripción, marca/MPN verificados, categoría/dominio ML, atributos, compatibilidades con fuente, precio sucursal/ML, alertas de contradicción, estado y aprobación humana.
2. **`automotive_meli_ai_runs`**: auditoría de ejecuciones IA e importaciones ChatGPT (`provider`, `model`, `is_free_tier`, `input_hash`, `batch_size`, `prompt_version`, `input_tokens`, `output_tokens`, `quota_exhausted`, `status`, `raw_structured_output`, `requested_by`, `created_at`).
3. **`automotive_meli_media`**: solo referencias (`ml_picture_id`, `ml_secure_url`, `source_type`: `ml_catalog|manufacturer_url|mobile_camera|clipboard_paste|authorized_url`, `external_source_url`, `width`, `height`, `sha256`, `license_status`, `approved_by`).
4. **`automotive_meli_listings`**: vínculo productivo `(automotive_part_id, branch_id, meli_account_id, mlm_id, user_product_id, catalog_product_id, seller_sku = AP-HMO-*, official_store_id, ml_status, last_synced_stock, last_synced_price)`.
5. **`automotive_meli_order_allocations`**: idempotencia de reservas/consumos/liberaciones/devoluciones ML por `(meli_account_id, meli_order_id_external, meli_order_line_key)`.

---

## 9. Estrategia de Inventario, Reservas, Permisos y Feature Flags

- **Inventario y reservas:** fuente única `AutomotiveStockService::branchAvailableStock()` (`physical - reserved`). Jamás usar `Qty` documental del Excel. Extensión de `AutomotiveMovementService` con `automotive_meli_reserve`, `automotive_meli_release`, `automotive_meli_fulfill` y `automotive_meli_return` bajo locks `(part_id ASC, location_id ASC)` en cola aislada `autopartes_meli`.
- **Permisos (`BranchCatalogAccess`, sin bypass ni grants en Fase 0):** `automotive.meli.view`, `automotive.meli.enrich`, `automotive.meli.media.manage`, `automotive.meli.publish`, `automotive.meli.publish.bulk`, `automotive.meli.sync` + validación de cuenta ML vía `MeliAccountAccessService`.
- **Feature Flags (todos seguros por defecto en `config/autopartes.php`):**
  - `AUTOPARTES_MELI_ENABLED=false`
  - `AUTOPARTES_AI_ENABLED=false`
  - `AUTOPARTES_AI_PROVIDER=groq`
  - `AUTOPARTES_AI_GROQ_MODEL=openai/gpt-oss-120b`
  - `AUTOPARTES_AI_ALLOW_PAID_PROVIDERS=false`
  - `AUTOPARTES_OPENAI_ENABLED=false`
  - `AUTOPARTES_AI_BATCH_SIZE=5`
  - `AUTOPARTES_AI_CHATGPT_BRIDGE_ENABLED=false`
  - `AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED=false`
  - `AUTOPARTES_MELI_PUBLISH_ENABLED=false`
  - `AUTOPARTES_MELI_BULK_ENABLED=false`
  - `AUTOPARTES_MELI_STOCK_SYNC_ENABLED=false`
  - `AUTOPARTES_MELI_RESERVATIONS_ENABLED=false`
  - `AUTOPARTES_MELI_PILOT_CODES=PH5536,PH5526,R-836`

---

## 10. Riesgos y Bloqueos Reales

1. **Límite de 8,000 TPM en Groq gratuito:** mitigar procesando 1 producto por solicitud con prompts compactos y lotes de 5 productos, deteniendo limpiamente ante HTTP 429.
2. **Privacidad en Gemini Free y OpenRouter `:free`:** mitigar con filtro estricto de datos salientes (solo campos técnicos públicos, cero precios/costos/clientes/credenciales).
3. **Variabilidad de cuotas gratuitas:** al ser niveles gratuitos, las cuotas pueden ajustarse; el puente semiautomático **ChatGPT Plus** garantiza continuidad operativa a \$0 USD aun si una API gratuita alcanza su cuota diaria.
4. **Identidad no verificada de los 3 pilotos (`PH5536`, `PH5526`, `R-836`) y compatibilidades ML:** exige aprobación humana explícita y validación contra `MLM-CARS_AND_VANS` antes de publicar.
5. **Aislamiento de BD/colas y cero regresiones:** resguardado por `AutopartesConnectionGuard`, colas `autopartes_ai`/`autopartes_meli` y SKU exclusivo `AP-HMO-*`.

---

## 11. Plan de Implementación por Fases (Priorizando los 3 Pilotos)

- **Fase 1 — Fundaciones, BD aislada y Panel Base (estilo SYSCOM ML):** migraciones en `autopartes`, permisos `BranchCatalogAccess`, feature flags, bandeja `Autopartes/Meli/Index.jsx` y editor `Edit.jsx` destacando los 3 pilotos (`PH5536`, `PH5526`, `R-836`).
- **Fase 2 — Capa `AutomotiveAiProvider` ($0 USD) + Predictor ML + Puente ChatGPT Plus:** adaptadores `GroqProvider` (`gpt-oss-120b`/`20b`), `GeminiFreeProvider`, `OpenRouterFreeProvider`, `OllamaProvider`, `OpenAiProvider` (desactivado), caché por `input_hash`, validador JSON Schema, `domain_discovery` oficial ML, y Export/Prompt/Import/Diff para ChatGPT Plus en lotes de 5.
- **Fase 3 — Motor de Fotografías ($0 USD) + Publicación Individual de Pilotos:** catálogo ML + fabricantes autorizados + cámara móvil + pegado `Ctrl+V` + `POST /pictures/items/upload` (cero disco permanente en Plesk) + publicación controlada de `PH5536`, `PH5526` y `R-836`.
- **Fase 4 — Inventario, Reservas ML y Webhooks Aislados:** reservas/consumos/liberaciones en `autopartes` y sincronización de stock disponible.
- **Fase 5 — Escalamiento Controlado (23 piezas con stock → lotes de 5):** publicación por lotes con circuit breaker de cuotas y monitoreo.

---

## 12. Pruebas Necesarias

1. **Aislamiento absoluto:** cero escrituras en `api_llantas`, `inventory_products`, `syscom_products`, `llantas`, `price_rules`, `FormulaEngine` y colas `default`/`meli`.
2. **Arquitectura IA $0 USD (mockeada):** intercambio de proveedor por config, bloqueo total de proveedores de pago (`AUTOPARTES_AI_ALLOW_PAID_PROVIDERS=false`), parada inmediata ante HTTP 429 sin fallback de pago, caché por `input_hash`, rechazo de JSON malformado, lotes de máx. 5 productos y verificación de que el payload saliente no contiene credenciales, clientes ni datos financieros.
3. **Puente ChatGPT Plus:** exportación JSON/Excel con IDs internos, generación de prompt, importación con emparejamiento estricto por `automotive_part_id`/`code`, vista Diff sin sobrescritura automática y rechazo de referencias inexistentes.
4. **Imágenes sin almacenamiento permanente:** validación `≥ 500×500`, normalización en memoria `1200×1200`, persistencia solo de `ml_picture_id`/`ml_secure_url` y purga de temporales.
5. **Publicación controlada + concurrencia MariaDB 10.5:** bloqueo sin aprobación humana/stock/precio, carreras POS vs reserva ML sin sobreventa, idempotencia de webhooks y cero regresiones en SYSCOM/Rentabilidad/Pedidos.

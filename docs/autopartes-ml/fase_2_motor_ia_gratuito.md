# FASE 2 — Motor de Inteligencia Artificial Gratuito para Autopartes Mercado Libre

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama de trabajo:** `feature/autopartes-hmo-meli`
- **SHA base revisado (Fase 1):** `0d169ea765a0e971363b85a898f16f7dc41bb6e1`
- **Política de presupuesto IA:** `$0.00 USD` (política interna configurada; no representa saldo verificado de cuenta externa)

---

## 1. Correcciones de Revisión Independiente (PASO 2.0)

| Hallazgo | Estado | Implementación |
| --- | --- | --- |
| **P1-01** — Estado comercial listo para publicar | **Resuelto** | `AutomotiveMeliCommercialValidator::assertManualStatusAllowed()` + `MeliController::update()` rechazan `commercial_status='ready'` vía HTTP (422). Se diferencian estrictamente `unprepared`, `prepared`, `approved` y `publishable` (`approval_status`), requiriendo aprobación humana explícita (`POST .../aprobar`, permiso `automotive.meli.approve`). |
| **P1-02** — Fabricante, proveedor y marca | **Resuelto** | Separación de columnas en `automotive_meli_drafts`: `documental_vendor`, `candidate_manufacturer`, `candidate_brand`, `commercial_brand`, `verified_brand`, `verified_manufacturer`. Nunca se copia `vendor_name` automáticamente como marca comercial ni como evidencia verificada. |
| **P1-03** — Códigos universales (GTIN) | **Resuelto** | `GtinValidator` clasifica `none`, `internal_code`, `mpn`, `ean_8`, `upc_12`, `ean_13`, `gtin_14`, `invalid` y valida dígito verificador GS1 módulo 10. Nunca se copia `verified_barcode` automáticamente como GTIN. |
| **P1-04** — Elegibilidad comercial | **Resuelto** | `AutomotiveMeliCommercialValidator::evaluate()` reutiliza `AutomotivePriceService::evaluateSellability()` y `AutomotiveStockService` sin alterar sus reglas. Evalúa `is_sellable`, `!sale_blocked`, identidad verificada, precio aprobado MXN, stock disponible, categoría ML, atributos obligatorios, fotografías aprobadas, cuenta ML autorizada y aprobación comercial humana. El filtro SQL y contador `ready` reflejan estas condiciones. |
| **P2-01** — Configuración unificada | **Resuelto** | Nombres canónicos `AUTOPARTES_MELI_*` en `config/autopartes.php` con compatibilidad hacia atrás para `AUTOPARTES_AI_ENABLED`, `AUTOPARTES_AI_CHATGPT_BRIDGE_ENABLED` y `AUTOPARTES_MELI_BULK_ENABLED`. |
| **P2-02** — Validación MariaDB | **Bloqueo documentado** | Este equipo Windows no dispone de `mariadbd.exe` instalado. Las migraciones y consultas fueron validadas en base dual aislada SQLite (core + `autopartes`). **Requisito obligatorio antes de despliegue:** validar migraciones `000007` y `000008` y suite completa sobre instancia MariaDB 10.5.29 aislada (nunca sobre `api_llantas` productiva). |

---

## 2. Arquitectura Implementada

1. **Sanitización por Allowlist (`AutomotiveAiPayloadSanitizer`):**
   - Solo proyecta `manufacturer_part_number`, `original_description`, `candidate_brand`, `candidate_manufacturer`, `documental_category`, `documental_subcategory`, `applicable_models`, `verified_public_specs`, `meli_candidate_categories`, `meli_required_attributes`.
   - Neutraliza patrones de prompt injection. Nunca incluye costos, precios, márgenes, stock, clientes, folios, tokens ni el Excel crudo.
2. **Proveedor Groq Gratuito (`GroqAutomotiveAiProvider implements AutomotiveAiProvider`):**
   - Allowlist estricta de proveedor (`groq`), modelos (`openai/gpt-oss-120b`, `openai/gpt-oss-20b`) y endpoint (`https://api.groq.com/openai/v1/chat/completions`).
   - Prohibido activar proveedores de pago o fallback automático (`ai_allow_paid_providers = false`).
   - `isFreeTier()` por sí solo no autoriza llamadas reales: exige `AUTOPARTES_MELI_AI_GROQ_BILLING_VERIFIED_DISABLED=true` + API key protegida + kill switch inactivo.
3. **Control Atómico de Cuotas y Caché (`AutomotiveAiQuotaService` + `AutomotiveAiEnrichmentService`):**
   - Lote máximo de 5 productos, 1 autoparte por llamada, concurrencia máxima 1 (`lockForUpdate()`).
   - Bloqueo de investigaciones duplicadas, caché por `(input_hash, provider, model, prompt_version)`, límites diarios/por minuto/tokens, detención inmediata ante HTTP 429, reintentos acotados en 5xx.
   - Descarta categorías MLM inventadas, compatibilidades sin fuente verificable y URLs generadas por Groq (Groq sin búsqueda web no puede simular investigación en Internet).
4. **Categorización Oficial Mercado Libre (`AutomotiveMeliCategoryGateway`):**
   - Reutiliza `MeliAccountApiClient` y `MeliAccountAccessService` **estrictamente en solo lectura (`GET`)**.
   - Consulta `/sites/MLM/domain_discovery/search`, `/categories/{id}`, `/categories/{id}/attributes` y `/products/search`.
   - Rechaza categorías inexistentes (422), valida longitud máxima de título, identifica atributos obligatorios faltantes y registra candidatos de fotografías del catálogo ML en `automotive_meli_media_candidates` sin descargar archivos.
5. **Puente Gratuito ChatGPT Plus (`ChatGptBridgeService` + `AutomotiveAiProposalReviewService`):**
   - Exporta hasta 5 autopartes en JSON sanitizado, CSV compatible con Excel y prompt listo para copiar.
   - Importa JSON pegado, archivo JSON o CSV validando contrato `2.0`, tamaño máximo, `batch_token`, `branch_id`, `meli_account_scope`, IDs/códigos, duplicados y conflictos concurrentes (`draft_version` → estado `stale`).
   - Revisión campo por campo (`original`, `current`, `proposed`, `source`, `verification_status`, `warnings`) sin sobrescribir campos ya aprobados.
6. **Preparación de Fotografías para Fase 3 (`automotive_meli_media_candidates`):**
   - Solo registra referencias (`meli_catalog`, `chatgpt_candidate`, `manufacturer_url`, `manual_url`) y estado de revisión. Cero descargas automáticas, cero subidas a Mercado Libre.

---

## 3. Contrato JSON Definitivo (`contract_version: "2.0"`)

### Ejemplo realista de exportación a ChatGPT Plus (lote piloto)
```json
{
  "contract_version": "2.0",
  "batch_token": "CGPT-HMO-20261209110000-AB12CD34",
  "branch_code": "HMO",
  "meli_account_id": 1,
  "generated_at": "2026-12-09T11:00:00-07:00",
  "items": [
    {
      "automotive_part_id": 101,
      "code": "PH5536",
      "manufacturer_part_number": "PH5536",
      "original_description": "OIL FILTER",
      "candidate_brand": "",
      "candidate_manufacturer": "",
      "documental_category": "Filters",
      "documental_subcategory": "Oil Filters",
      "applicable_models": "",
      "verified_public_specs": [],
      "meli_candidate_categories": [
        {
          "category_id": "MLM165702",
          "category_name": "Filtros de Aceite",
          "domain_id": "MLM-ENGINE_OIL_FILTERS"
        }
      ],
      "meli_required_attributes": [
        { "id": "BRAND", "name": "Marca", "required": true },
        { "id": "PART_NUMBER", "name": "Número de parte", "required": true }
      ]
    }
  ]
}
```

### Ejemplo realista de importación desde ChatGPT Plus
```json
{
  "contract_version": "2.0",
  "batch_token": "CGPT-HMO-20261209110000-AB12CD34",
  "branch_code": "HMO",
  "items": [
    {
      "automotive_part_id": 101,
      "code": "PH5536",
      "verified_brand": null,
      "verified_manufacturer": null,
      "commercial_title": "Filtro de Aceite Motor PH5536",
      "commercial_description": "Filtro de aceite para motor, referencia PH5536. Confirmar marca y compatibilidad vehicular contra ficha del fabricante antes de publicar.",
      "normalized_mpn": "PH5536",
      "attributes": [
        { "id": "PART_NUMBER", "value": "PH5536" }
      ],
      "compatibilities": [],
      "sources": [
        { "url": "https://fabricante.example/catalogo/ph5536", "label": "Catálogo técnico oficial" }
      ],
      "photo_candidates": [
        { "url": "https://fabricante.example/img/ph5536.jpg", "label": "Imagen oficial de catálogo" }
      ],
      "missing_info": ["Confirmar marca física en empaque antes de aprobar"],
      "contradictions": []
    }
  ]
}
```

---

## 4. Rutas, Permisos, Feature Flags y Migraciones

### Rutas agregadas (`routes/autopartes.php`)
| Método | URI | Nombre | Permiso |
| --- | --- | --- | --- |
| `POST` | `/autopartes/{branch:code}/mercado-libre/ia/preparar` | `autopartes.meli.ai.enrich` | `automotive.meli.ai.run` |
| `POST` | `/autopartes/{branch:code}/mercado-libre/categorias/predecir` | `autopartes.meli.categories.predict` | `automotive.meli.edit` |
| `POST` | `/autopartes/{branch:code}/mercado-libre/chatgpt/exportar` | `autopartes.meli.chatgpt.export` | `automotive.meli.ai.run` |
| `POST` | `/autopartes/{branch:code}/mercado-libre/chatgpt/importar` | `autopartes.meli.chatgpt.import` | `automotive.meli.edit` |
| `POST` | `/autopartes/{branch:code}/mercado-libre/{part}/propuestas/{proposal}/revisar` | `autopartes.meli.proposals.review` | `automotive.meli.edit` |
| `POST` | `/autopartes/{branch:code}/mercado-libre/{part}/aprobar` | `autopartes.meli.approve` | `automotive.meli.approve` |

### Permisos por sucursal (`BranchCatalogAccess`)
- `automotive.meli.view`, `automotive.meli.edit`, `automotive.meli.ai.run`, `automotive.meli.approve` (ninguno concedido en producción).

### Variables de entorno y límites gratuitos configurados (`config/autopartes.php`)
| Variable canónica (alias compatible) | Valor por defecto | Descripción |
| --- | --- | --- |
| `AUTOPARTES_MELI_ENABLED` | `false` | Habilita panel comercial ML |
| `AUTOPARTES_MELI_AI_ENABLED` (`AUTOPARTES_AI_ENABLED`) | `false` | Habilita motor IA Groq |
| `AUTOPARTES_MELI_AI_KILL_SWITCH` | `false` | Kill switch inmediato (HTTP 503) |
| `AUTOPARTES_MELI_AI_PROVIDER` (`AUTOPARTES_AI_PROVIDER`) | `groq` | Allowlist: solo `groq` |
| `AUTOPARTES_MELI_AI_GROQ_MODEL` (`AUTOPARTES_AI_GROQ_MODEL`) | `openai/gpt-oss-120b` | Allowlist: `openai/gpt-oss-120b`, `openai/gpt-oss-20b` |
| `AUTOPARTES_MELI_AI_GROQ_API_KEY` | `null` | Clave protegida en `.env` (nunca en repo/logs/UI) |
| `AUTOPARTES_MELI_AI_GROQ_BILLING_VERIFIED_DISABLED` | `false` | Confirmación explícita de cuenta sin facturación activa |
| `AUTOPARTES_MELI_AI_BATCH_SIZE` (`AUTOPARTES_AI_BATCH_SIZE`) | `5` | Máximo 5 productos por lote |
| `AUTOPARTES_MELI_AI_DAILY_REQUEST_LIMIT` | `100` | Tope diario de solicitudes |
| `AUTOPARTES_MELI_AI_PER_MINUTE_REQUEST_LIMIT` | `10` | Tope por minuto |
| `AUTOPARTES_MELI_AI_DAILY_TOKEN_LIMIT` | `100000` | Tope diario de tokens |
| `AUTOPARTES_MELI_AI_TIMEOUT_SECONDS` | `25` | Timeout HTTP |
| `AUTOPARTES_MELI_AI_MAX_RETRIES` | `1` | Reintentos acotados solo en 5xx/timeout |
| `AUTOPARTES_MELI_CATEGORIES_ENABLED` | `false` | Habilita predictor oficial ML (solo GET) |
| `AUTOPARTES_MELI_CHATGPT_BRIDGE_ENABLED` (`AUTOPARTES_AI_CHATGPT_BRIDGE_ENABLED`) | `false` | Habilita puente exportar/importar ChatGPT Plus |
| `AUTOPARTES_MELI_MEDIA_ENABLED` | `false` | Reservada Fase 3 |
| `AUTOPARTES_MELI_PUBLISH_ENABLED` | `false` | Reservada Fase 3 |
| `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED` (`AUTOPARTES_MELI_BULK_ENABLED`) | `false` | Reservada Fase 3 |

### Migraciones
- `database/migrations/autopartes/2026_12_09_000008_add_phase2_ai_and_commercial_validation_tables.php` (exclusiva en conexión `autopartes`, no ejecutada en producción).

---

## 5. Resultados Reales de Pruebas

- **PHPUnit (base dual aislada SQLite core + `autopartes`, `Http::fake()`):**
  - `AutopartesMeliPhase2AiTest`: **7 passed** (P1-01..P1-04, allowlist Groq, bloqueo de pago y facturación no verificada, prompt injection, fuga confidencial, datos/categorías/compatibilidades inventadas, caché, HTTP 429, JSON inválido, timeout, concurrencia, cuota diaria, kill switch, gateway ML solo-GET, exportación/importación ChatGPT Plus, validaciones de seguridad, conflictos concurrentes `stale`, protección de campos aprobados, permisos y feature flags).
  - `AutopartesMeliPhase1PanelTest`: **5 passed**.
  - `AutopartesGlobalHamburgerNavigationTest`: **4 passed**.
  - `AutopartesMobileAndGunScanningTest`: **10 passed**.
  - **Total PHPUnit:** **26 passed (544 assertions), 0 failed**.
- **Node.js unit tests:** **15 passed, 0 failed**.
- **Compilación frontend (`npm.cmd run build`):** Vite 6.4.1 exitosa sin errores.

---

## 6. Bloqueos Pendientes y Guía Futura de Configuración de Groq

### Bloqueos pendientes antes de despliegue / uso real
1. **P2-02 (MariaDB aislada):** Validar migraciones `000007` y `000008` y suite PHPUnit en instancia MariaDB 10.5.29 aislada.
2. **Fase 3 (pendiente de autorización):** Motor de fotografías (cámara móvil, portapapeles, normalización sin deformación, carga a ML sin almacenamiento permanente en Plesk) y publicación controlada.

### Guía futura para prueba real de 1 sola autoparte piloto con Groq (cuando se autorice)
1. Verificar en la consola de Groq que la cuenta esté en **Free Tier** y **NO tenga método de pago ni facturación habilitada**.
2. Configurar en `.env` protegido del entorno autorizado:
   ```env
   AUTOPARTES_MELI_ENABLED=true
   AUTOPARTES_MELI_AI_ENABLED=true
   AUTOPARTES_MELI_AI_KILL_SWITCH=false
   AUTOPARTES_MELI_AI_PROVIDER=groq
   AUTOPARTES_MELI_AI_GROQ_MODEL=openai/gpt-oss-120b
   AUTOPARTES_MELI_AI_GROQ_BILLING_VERIFIED_DISABLED=true
   AUTOPARTES_MELI_AI_GROQ_API_KEY=<clave_protegida>
   AUTOPARTES_MELI_AI_BATCH_SIZE=1
   AUTOPARTES_MELI_AI_DAILY_REQUEST_LIMIT=5
   ```
3. Seleccionar únicamente 1 autoparte piloto (ej. `PH5536`), ejecutar **Preparar con IA**, revisar la propuesta y sus advertencias antes de aprobar manualmente cualquier campo.

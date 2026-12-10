# FASE 5 — Estabilización, MariaDB y Validación Piloto de Autopartes Mercado Libre

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama de trabajo:** `feature/autopartes-hmo-meli`
- **Rama productiva base:** `deploy/autopartes-hmo-r6`
- **SHA base revisado (Fase 4):** `b7f0758fa60675cd4465f79eedc63e162ab2f017`
- **Presupuesto adicional:** `$0.00 USD` (cero servicios contratados, cero llamadas reales a Groq/OpenAI/ML, cero escrituras productivas)
- **Estado de autorización para producción:** **NO APROBADO TODAVÍA PARA PRODUCCIÓN** — pendiente ejecución obligatoria de la suite de migraciones y concurrencia multiproceso sobre **MariaDB 10.5.29 aislada** (ver Sección 3).

---

## 1. Cierre de hallazgos críticos P0 (PASO 5.0)

| Hallazgo | Resolución implementada | Archivo(s) |
|---|---|---|
| **P0-01 — Trazabilidad de reservas por ubicación** | Nueva tabla aditiva `automotive_meli_quota_locations` (migración `000011`) y modelo `AutomotiveMeliQuotaLocation`. `AutomotiveMeliReservationService` asigna, consume y libera reservas exclusivamente contra las ubicaciones rastreadas de cada cupo/publicación sin tocar reservas de POS u otros canales. Se eliminó todo `max(0)` silencioso; `assertLocationInvariants()` valida todos los invariantes y lanza `RuntimeException` ante cualquier anomalía. | `database/migrations/autopartes/2026_12_09_000011_add_phase5_location_reservations_and_order_items_tables.php`, `app/Models/AutomotiveMeliQuotaLocation.php`, `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php` |
| **P0-02 — Despacho de pedidos** | `dispatchOrderPhysicalOut()` exige pedido válido y vinculado, pago confirmado (`paid_at`), reserva comprometida (`reserved_from_quota`), pedido no cancelado, cantidad exacta, operador autorizado (`User $actor`) y confirmación física explícita (`$physicalDispatchConfirmed = true`). Un evento remoto de envío por sí solo ya no puede descontar stock físico. | `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php`, `app/Services/Autopartes/Meli/AutomotiveMeliOrderService.php` |
| **P0-03 — Devoluciones** | `confirmPhysicalReturnRestock()` exige salida física previa comprobable (`dispatched_at !== null && dispatched_quantity > 0`), soporta devoluciones parciales (`$returnedQuantity`), impide reintegrar más unidades de las despachadas (`returned_quantity + qty <= dispatched_quantity`), valida ubicación de la sucursal y registra `return_case_id`. | `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php`, `app/Models/AutomotiveMeliOrder.php` |
| **P0-04 — Reconciliación de publicaciones ambiguas** | `mlm_id` se persiste inmediatamente en transacción dedicada al recibir `201` de `POST /items`, antes de intentar la descripción. `reconcilePublication()` **conserva el cupo** si la búsqueda por `seller_sku` devuelve 0 resultados mientras `reconciliation_window_until` esté abierta o no exista confirmación humana explícita (`$confirmReleaseAfterWindow = true`). Actualiza consistentemente publicación y borrador. | `app/Services/Autopartes/Meli/AutomotiveMeliPublishService.php`, `app/Http/Controllers/Autopartes/MeliPublishController.php` |
| **P0-05 — Integración efectiva de pedidos reales** | Se conectó un hook mínimo al flujo productivo real `POST /api/meli/webhook` → `MeliWebhookController` → `ProcessMeliOrderNotification::handle()`. Protegido por 4 feature flags (`autopartes.enabled`, `!block_external_channels`, `autopartes.meli.enabled`, `autopartes.meli.orders_processing_enabled`) y encapsulado en `try/catch` para que nunca interrumpa SYSCOM, llantas ni belleza. `AutomotiveMeliOrderService::syncOrderFromMercadoLibre()` consulta la orden autoritativa `GET /orders/{id}` mediante `MeliAccountApiClient` (jamás confía en cantidades o estados crudos del webhook). | `app/Jobs/ProcessMeliOrderNotification.php`, `app/Services/Autopartes/Meli/AutomotiveMeliOrderService.php` |
| **P0-06 — Manipulación de `publication_id`** | `assertPublicationMatchesScope()` revalida `branch_id`, `automotive_part_id` y `meli_account_id` dentro de `AutomotiveMeliReservationService` (además del controlador), rechazando cualquier ID manipulado de otra sucursal, cuenta o autoparte. | `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php`, `app/Http/Controllers/Autopartes/MeliPublishController.php` |
| **P0-07 — Reducción segura de cupos remotos** | Se bloquea reducir localmente el cupo de publicaciones en estado `published`/`partially_published`/`unknown_result`/`reconciliation_required`. Se agregó `reduceActivePublicationQuotaSafely()`, que reduce o pausa primero remotamente en ML y solo libera reserva local tras confirmación; ante timeout conserva la reserva intacta y marca `reconciliation_required`. | `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php` |

### Invariantes de inventario exigidos y verificados

1. `physical_quantity >= 0`
2. `reserved_quantity >= 0`
3. `reserved_quantity <= physical_quantity`
4. `order_committed_quantity <= allocated_quantity` (en `automotive_meli_channel_quotas` y en cada fila de `automotive_meli_quota_locations`)
5. `SUM(allocated_quantity ML en ubicación) <= reserved_quantity` (en `automotive_inventory_balances`)

---

## 2. Cierre de hallazgos comerciales y operativos P1 (PASO 5.1)

| Hallazgo | Resolución implementada |
|---|---|
| **P1-01 — Órdenes con múltiples partidas** | Migración `000011` agrega `order_item_key` (`{mlm_id}:{variation_id|idx}`) y reemplaza el índice único `(meli_account_id, meli_order_id)` por `(meli_account_id, meli_order_id, order_item_key)`. Cada partida en `order_items[]` mantiene su propia reserva, despacho y devolución parcial independiente. |
| **P1-02 — Condición física verificada** | Eliminada la presunción automática de `condition=new`. Migración `000011` agrega `condition_verified`, `condition_verified_by`, `condition_verified_at` a `automotive_meli_drafts`. `buildPreview()` bloquea cualquier ficha sin verificación humana explícita de condición física. |
| **P1-03 — Recuperación de publicaciones fallidas** | `publishSingle()` reutiliza el registro existente en `local_status = 'error'` conservando su historial de auditoría sin violar `UNIQUE(branch_id, meli_account_id, stable_sku)`, mientras bloquea duplicados en `validated`, `publishing`, `published`, `partially_published`, `paused`, `unknown_result` y `reconciliation_required`. |
| **P1-04 — Sincronización conservadora de stock** | Nueva bandera `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE=false` (por defecto `false`). `AutomotiveMeliStockSyncService` bloquea incrementos remotos automáticos de stock durante el piloto, permitiendo únicamente reducciones seguras y pausas al llegar a 0. |
| **P1-05 — Comisiones y envío sin tasas fijas** | Eliminadas las estimaciones fijas `13.5%`, `17.5%` y `$110` en `buildPreview()` y `MeliPublishPanel.jsx`. Ahora se devuelve `costs.status = 'pending_official_lookup'` (`commission_mxn = null`, `shipping_mxn = null`) indicando que los costos están pendientes de consulta oficial a Mercado Libre. |
| **P1-06 — Validación estricta del payload comercial** | Se previene duplicar `SELLER_SKU` si ya existía en `attributes_json`, se incorporan atributos de peso y dimensiones (`PACKAGE_WEIGHT`, `PACKAGE_LENGTH`, `PACKAGE_WIDTH`, `PACKAGE_HEIGHT`), se etiqueta `validation_mode = 'local_preview_only'` (no sustituye validación oficial de ML) y se vincula la publicación a `approved_draft_version` y `approved_pictures_hash`. |

---

## 3. Estado honesto de validación en MariaDB 10.5.29 y concurrencia multiproceso (PASO 5.2 y 5.3)

### Diagnóstico del equipo local (Windows)
- `mariadbd.exe` / `mysqld`: **no instalado** en este equipo.
- `docker` CLI y `wsl`: presentes, pero el motor **Docker Desktop no está iniciado** (`npipe:////./pipe/dockerDesktopLinuxEngine` no disponible).
- **Regla respetada:** No se instaló Docker/MariaDB en Plesk, no se conectó a `api_llantas` de producción y **no se presentan las pruebas secuenciales en SQLite como evidencia de concurrencia real ni de compatibilidad MariaDB**.

### Artefactos listos para ejecutar el gate obligatorio en MariaDB 10.5.29
1. **Workflow de GitHub Actions (`$0.00 USD` en minutos gratuitos):** `.github/workflows/autopartes-meli-mariadb.yml`
   - Contenedor oficial `mariadb:10.5.29` en puerto dedicado `33079`.
   - Dos bases desechables inequívocas: `autopartes_core_test` y `autopartes_hmo_test` (+ `autopartes_hmo_upgrade_test` para validar actualización aditiva desde `000006` hasta `000011`).
   - Verifica `SELECT VERSION()` antes de migrar.
   - Ejecuta la suite completa de regresión (Fases 1–5) y las pruebas de concurrencia multiproceso reales.
2. **Suite real multiproceso:** `tests/Feature/AutopartesMeliMariaDbConcurrencyTest.php`
   - Se omite limpiamente (`markTestSkipped`) en SQLite para jamás falsificar concurrencia.
   - Con `AUTOPARTES_MARIADB_TEST_ENABLED=true` sobre MariaDB 10.5.29, verifica que ambas bases contengan `test` en el nombre y lanza procesos PHP independientes (`proc_open`) con conexiones separadas compitiendo simultáneamente por la última unidad física (`quantity = 1`), comprobando que **exactamente 1 proceso obtiene la unidad y 1 falla sin sobreventa**.

> **BLOQUEO OBLIGATORIO PREVIO A PRODUCCIÓN:** El módulo **no se declara listo para producción** hasta ejecutar `.github/workflows/autopartes-meli-mariadb.yml` (en GitHub Actions o en un equipo con MariaDB 10.5.29 aislada) y verificar 0 fallos y 0 pruebas omitidas en `AutopartesMeliMariaDbConcurrencyTest`.

---

## 4. Resultados reales de pruebas ejecutadas (PASO 5.6)

### PHPUnit (SQLite dual aislado — core + autopartes)
- `AutopartesMeliPhase5StabilizationTest`: **6 passed** (P0-01..P0-07, P1-01..P1-06, webhook real `ProcessMeliOrderNotification` multi-partida y aislamiento SYSCOM).
- `AutopartesMeliMariaDbConcurrencyTest`: **2 skipped** (requiere MariaDB 10.5.29 aislada).
- `AutopartesMeliPhase4PublishAndStockTest`: **4 passed**.
- `AutopartesMeliPhase3MediaAndHardeningTest`: **5 passed**.
- `AutopartesMeliPhase2AiTest`: **7 passed**.
- `AutopartesMeliPhase1PanelTest`: **5 passed**.
- `AutopartesGlobalHamburgerNavigationTest`: **4 passed**.
- `AutopartesMobileAndGunScanningTest`: **10 passed**.
- **Total PHPUnit:** **41 passed, 0 failed, 2 skipped (MariaDB), 728 assertions** (`8.15s`).

### Pruebas unitarias JS (`node --test`)
- `autopartesLayoutNavigation.test.js`, `autopartesReceptionModal.test.js`, `autopartesImageNormalizer.test.js`: **17 passed, 0 failed** (`155ms`).

### Compilación Frontend (`npm.cmd run build`)
- `vite v6.4.1`: **934 módulos transformados**, compilación exitosa en **7.83s**.

---

## 5. Candidatos piloto (PASO 5.4 — sin inventar datos comerciales)

| Código Excel | Descripción documental | Existencia física HMO | Cupo ML propuesto piloto | Disponible POS tras cupo | Estado de identidad / datos comerciales |
|---|---|---:|---:|---:|---|
| **`PH5536`** *(Candidato #1)* | Filtro de aceite (Excel) | 62 | **1 unidad** | 61 | Marca, fabricante, GTIN, compatibilidades, categoría MLM, fotografías autorizadas, condición física verificada y precio canal ML **pendientes de investigación y aprobación humana**. |
| **`PH5526`** *(Candidato #2)* | Filtro de aceite (Excel) | 18 | 0 (en espera) | 18 | Pendiente de investigación y aprobación humana. |
| **`R-836`** *(Candidato #3)* | Balancín de motor (Excel) | 28 | 0 (en espera) | 28 | Pendiente de investigación y aprobación humana. |

### Lote JSON listo para copiar en ChatGPT Plus (ChatGPT Bridge v2.0 — `$0.00 USD`)

> No incluye costos internos, márgenes, existencias ni datos confidenciales. Ulises puede pegar este bloque en ChatGPT Plus y posteriormente importar la respuesta estructurada en el panel mediante la vista de diferencias.

```json
{
  "contract_version": "2.0",
  "branch_code": "HMO",
  "batch_label": "PILOTO-HMO-3-REFERENCIAS",
  "instructions": "Investiga cada número de parte exacto en fuentes oficiales de fabricantes/distribuidores. NO inventes marcas, GTIN ni compatibilidades. Si falta evidencia oficial, indícalo en missing_information y marca needs_human_review=true.",
  "items": [
    {
      "code": "PH5536",
      "manufacturer_part_number": "PH5536",
      "original_description": "OIL FILTER PH5536",
      "documental_category": "Filters"
    },
    {
      "code": "PH5526",
      "manufacturer_part_number": "PH5526",
      "original_description": "OIL FILTER PH5526",
      "documental_category": "Filters"
    },
    {
      "code": "R-836",
      "manufacturer_part_number": "R-836",
      "original_description": "ROCKER ARM R-836",
      "documental_category": "Engine"
    }
  ]
}
```

### Ejemplo de payload simulado (NO enviado a Mercado Libre)

```json
{
  "validation_mode": "local_preview_only",
  "title": "<TÍTULO COMERCIAL APROBADO POR HUMANO>",
  "category_id": "<MLM_ID_CONSULTADO_EN_PREDICTOR_OFICIAL>",
  "price": "<PRECIO_CANAL_ML_APROBADO_MXN>",
  "currency_id": "MXN",
  "available_quantity": 1,
  "buying_mode": "buy_it_now",
  "condition": "<CONDICION_FISICA_VERIFICADA>",
  "listing_type_id": "gold_special",
  "seller_custom_field": "HMO-PH5536",
  "pictures": [{ "id": "<PICTURE_ID_CARGADO_Y_APROBADO>" }],
  "attributes": [
    { "id": "BRAND", "value_name": "<MARCA_VERIFICADA>" },
    { "id": "PART_NUMBER", "value_name": "PH5536" },
    { "id": "SELLER_SKU", "value_name": "HMO-PH5536" },
    { "id": "PACKAGE_WEIGHT", "value_name": "<PESO_REAL_G>" }
  ]
}
```

---

## 6. Plan de despliegue controlado y rollback no destructivo (PASO 5.7 — NO ejecutado)

### Precondiciones obligatorias antes de autorizar despliegue
1. Ejecutar `.github/workflows/autopartes-meli-mariadb.yml` sobre **MariaDB 10.5.29** con 0 fallos y 0 pruebas omitidas.
2. Revisión y aprobación humana de PR desde `feature/autopartes-hmo-meli` hacia `deploy/autopartes-hmo-r6`.
3. Backup lógico completo (`mysqldump`) de la base `autopartes` antes de ejecutar las migraciones aditivas `000007`–`000011`.

### Activación escalonada por feature flags (todas en `false` por defecto)
1. **Etapa 1 (solo lectura y preparación):**
   - `AUTOPARTES_MELI_ENABLED=true`
   - `AUTOPARTES_MELI_CHATGPT_BRIDGE_ENABLED=true`
   - `AUTOPARTES_MELI_MEDIA_MANAGER_ENABLED=true`
   - `AUTOPARTES_MELI_PUBLISH_PREVIEW_ENABLED=true`
   - Mantener en `false`: `AUTOPARTES_MELI_WRITES_ENABLED`, `AUTOPARTES_MELI_PUBLISH_ENABLED`, `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED`, `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED`, `AUTOPARTES_MELI_STOCK_SYNC_ENABLED`.
2. **Etapa 2 (piloto controlado de 1 sola publicación con cupo = 1 unidad, ej. `PH5536`):**
   - Activar `AUTOPARTES_MELI_WRITES_ENABLED=true`, `AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED=true`, `AUTOPARTES_MELI_PUBLISH_ENABLED=true`, `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=true`.
   - Mantener en `false`: `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED=false` y `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE=false`.

### Rollback no destructivo y pausa de emergencia
1. **Apagado inmediato (kill switches sin tocar BD):** establecer `AUTOPARTES_MELI_WRITES_ENABLED=false`, `AUTOPARTES_MELI_PUBLISH_ENABLED=false`, `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=false` y `AUTOPARTES_MELI_ENABLED=false` en `.env` + `php artisan config:clear`.
2. **Pausa de publicaciones activas:** pausar remotamente en Mercado Libre (`PUT /items/{mlm_id}` con `status=paused`) antes de liberar cupos locales.
3. **Conservación de integridad:** nunca ejecutar `migrate:rollback` destructivo en producción sobre tablas con auditoría de cupos o pedidos; conservar registros para reconciliación y auditoría.

---

## 7. Archivos creados y modificados en Fase 5

- **Creados:**
  - `database/migrations/autopartes/2026_12_09_000011_add_phase5_location_reservations_and_order_items_tables.php`
  - `app/Models/AutomotiveMeliQuotaLocation.php`
  - `.github/workflows/autopartes-meli-mariadb.yml`
  - `tests/Feature/AutopartesMeliMariaDbConcurrencyTest.php`
  - `tests/Feature/AutopartesMeliPhase5StabilizationTest.php`
  - `docs/autopartes-ml/fase_5_validacion_piloto.md`
- **Modificados:**
  - `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php`
  - `app/Services/Autopartes/Meli/AutomotiveMeliOrderService.php`
  - `app/Services/Autopartes/Meli/AutomotiveMeliPublishService.php`
  - `app/Services/Autopartes/Meli/AutomotiveMeliStockSyncService.php`
  - `app/Jobs/ProcessMeliOrderNotification.php`
  - `app/Http/Controllers/Autopartes/MeliPublishController.php`
  - `app/Models/AutomotiveMeliDraft.php`
  - `app/Models/AutomotiveMeliOrder.php`
  - `app/Models/AutomotiveMeliPublication.php`
  - `config/autopartes.php`
  - `resources/js/Components/Autopartes/MeliPublishPanel.jsx`
  - `tests/Feature/AutopartesMeliPhase1PanelTest.php`
  - `tests/Feature/AutopartesMeliPhase2AiTest.php`
  - `tests/Feature/AutopartesMeliPhase3MediaAndHardeningTest.php`
  - `tests/Feature/AutopartesMeliPhase4PublishAndStockTest.php`

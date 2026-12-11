# FASE 4 — Publicador Mercado Libre y Sincronización de Inventario Autopartes HMO

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama de trabajo:** `feature/autopartes-hmo-meli`
- **SHA base revisado (Fase 3):** `2925779d43c7b7cf5cde12f953e18151ced09dc7`
- **Rama productiva:** `deploy/autopartes-hmo-r6`
- **Presupuesto adicional:** `$0.00 USD` (cero servicios contratados, cero escrituras reales a Mercado Libre)

---

## 1. Correcciones de Revisión Independiente (PASO 4.0)

| Hallazgo | Estado | Implementación |
| --- | --- | --- |
| **P0-01** — Validación de pertenencia de fotografías | **Resuelto** | En `AutomotiveMeliMediaService::uploadToMercadoLibre()`, la validación de `$candidate` (sucursal, autoparte, cuenta ML y bloqueo de sustitución de fotos ya aprobadas/cargadas) se ejecuta **antes** de procesar cualquier archivo o URL externa. |
| **P0-02** — Protección real contra DNS rebinding | **Resuelto** | `ExternalImageSecurityService::fetchAndValidateImage()` vincula la conexión HTTP a la IP validada mediante `CURLOPT_RESOLVE` conservando hostname/SNI y verificación TLS (`CURLOPT_SSL_VERIFYPEER=true`, `CURLOPT_SSL_VERIFYHOST=2`), deshabilita proxies (`CURLOPT_PROXY=''`, `CURLOPT_NOPROXY='*'`), bloquea representaciones IPv4/IPv6 alternativas (`0x7f000001`, enteros decimales, `::ffff:127.0.0.1`) y valida cada redirección. |
| **P1-01** — Separación entre carga y aprobación | **Resuelto** | Cargar una imagen a ML deja `approval_status='uploaded'` con `review_status='pending'` (salvo si el candidato ya estaba aprobado). `clipboard_paste` nunca recibe `authorization_status='authorized'` automáticamente. |
| **P1-02** — Disponibilidad efectiva de fotografías | **Resuelto** | `syncDraftMediaCounters()` y `AutomotiveMeliCommercialValidator` separan `media_candidates_count`, `media_approved_count` y `media_usable_count`. Solo cuentan como utilizables las fotografías aprobadas + con derechos autorizados + con `picture_id` real en ML. |
| **P1-03** — Identidad de fotografías de catálogo | **Resuelto** | `isExactCatalogMatch()` exige coincidencia de **marca verificada + MPN**, o **GTIN verificado** (nunca solo MPN/OEM ni título). Los resultados de catálogo siempre nacen con `authorization_status='pending'` y requieren revisión humana. |
| **P1-04** — Descargas externas acotadas | **Resuelto** | Streaming real en bloques de 64KB + `Content-Length` + `CURLOPT_PROGRESSFUNCTION` abortando inmediatamente si excede `media_max_bytes`. Eliminación de temporales garantizada en `finally`. |
| **P1-05** — Cliente ML multicuenta con refresh 401 | **Resuelto** | `AutomotiveMeliMediaService::uploadToMercadoLibre()` utiliza `MeliAccountApiClient::ensureFreshAccessToken()` con reintento automático en HTTP 401 (`force=true`) y auditoría. |
| **P2-01** — Validación MariaDB 10.5.29 aislada | **Bloqueo obligatorio antes de despliegue** | Este equipo Windows no dispone de `mariadbd.exe` ni Docker. Las pruebas actuales se ejecutaron sobre SQLite dual aislado; **las pruebas secuenciales en SQLite NO se presentan como evidencia suficiente de concurrencia real**. Antes de habilitar producción, es obligatorio ejecutar migraciones `000007`–`000010` y pruebas de concurrencia real sobre MariaDB 10.5.29 aislada. |

---

## 2. Arquitectura Implementada

1. **Modelo de publicaciones y máquina de estados (`AutomotiveMeliPublication` + `AutomotiveMeliPublishService`):**
   - Estados: `draft` → `validated` → `publishing` → `published` | `partially_published` | `unknown_result` | `reconciliation_required` | `error` | `paused`.
   - Reconstruye y valida payloads íntegramente en backend desde registros autorizados (nunca confía en payloads del frontend ni IA).
   - Exige precio específico de canal ML aprobado explícitamente (`channel_price_mxn` + `channel_price_approved_by`), sin alterar `FormulaEngine`, `price_rules` ni asumir el precio POS.
   - Si `POST /items` falla por timeout/red (`ConnectionException` / `httpStatus === 0`), marca `unknown_result` y **nunca reintenta automáticamente `POST /items`**. La reconciliación consulta `GET /users/{seller_id}/items/search?seller_sku={stable_sku}` para recuperar `mlm_id` o marcar `reconciliation_required` si es ambiguo.
   - Si falla la descripción tras crear el ítem, conserva `mlm_id` y marca `partially_published` con detalle en `partial_failures_json`.

2. **Modelo de cupos exclusivos HMO y prevención de sobreventa (`AutomotiveMeliChannelQuota` + `AutomotiveMeliReservationService`):**
   - Opera exclusivamente sobre existencias físicas reales de Hermosillo (`automotive_inventory_balances` en conexión `autopartes`), **nunca** `Qty` del Excel.
   - Ejemplo piloto `PH5536`: stock físico `62`, cupo exclusivo ML `2` (`reserved_quantity = 2`) → disponible para POS y otros canales = `60`.
   - Al llegar un pedido pagado de ML, `commitQuotaForOrder()` convierte cupo en compromiso de pedido **sin duplicar el descuento** en `reserved_quantity`.
   - Al despachar físicamente (`dispatchOrderPhysicalOut()`), descuenta `physical_quantity` y `reserved_quantity` y registra movimiento inmutable `SALE` en `automotive_inventory_movements`.
   - Al cancelar (`releaseOrderCommitment()`), libera idempotentemente.
   - Al notificarse devolución (`return_notified`), **NO reintegra stock**: exige confirmación física y condición apta (`confirmPhysicalReturnRestock()`) para registrar movimiento `RETURN`.

3. **Integración aislada de pedidos y sincronización de stock (`AutomotiveMeliOrderService` + `AutomotiveMeliStockSyncService`):**
   - Procesa únicamente pedidos cuya combinación `(meli_account_id, seller_id, mlm_id[, variation_id])` exista en `automotive_meli_publications`; pedidos de SYSCOM, llantas o belleza se ignoran limpiamente sin alterar su flujo actual.
   - Idempotente por `(meli_account_id, meli_order_id)` y seguro ante eventos fuera de orden (`cancelled` antes de `paid`).
   - Sincronización de stock por lotes de hasta 5 publicaciones (concurrencia 1), nunca incrementa cupos automáticamente y pausa la publicación en ML cuando el cupo disponible llega a 0.

---

## 3. Ejemplo de Payload Simulado (Piloto `PH5536`, 2 unidades propuestas)

```json
{
  "title": "Autoparte PH5536",
  "category_id": "MLM165702",
  "price": 289,
  "currency_id": "MXN",
  "available_quantity": 2,
  "buying_mode": "buy_it_now",
  "condition": "new",
  "listing_type_id": "gold_special",
  "seller_custom_field": "HMO-PH5536",
  "pictures": [
    { "id": "MLM-PIC-PH5536" }
  ],
  "attributes": [
    { "id": "BRAND", "value_name": "MARCA_VERIFICADA" },
    { "id": "PART_NUMBER", "value_name": "PH5536" },
    { "id": "SELLER_SKU", "value_name": "HMO-PH5536" }
  ]
}
```
*(Valores simulados de prueba; no constituyen autorización real de precio, marca ni publicación.)*

---

## 4. Migraciones, Rutas, Permisos, Feature Flags y Comandos

### Migración aditiva (conexión `autopartes`, no ejecutada en producción)
- `database/migrations/autopartes/2026_12_09_000010_add_phase4_publications_quotas_and_orders_tables.php`:
  - Extiende `automotive_meli_drafts` (precio de canal aprobado, tipo de publicación, garantía, dimensiones/peso, contadores separados de fotos).
  - Crea `automotive_meli_publications`, `automotive_meli_channel_quotas` y `automotive_meli_orders`.

### Rutas agregadas (`routes/autopartes.php`)
- `POST /mercado-libre/{part}/precio-canal/aprobar` (`autopartes.meli.channel_price.approve`)
- `POST /mercado-libre/{part}/cupo` (`autopartes.meli.quota.allocate`)
- `POST /mercado-libre/{part}/vista-previa` (`autopartes.meli.publish.preview`)
- `POST /mercado-libre/{part}/publicar` (`autopartes.meli.publish.single`)
- `POST /mercado-libre/publicar-lote` (`autopartes.meli.publish.batch`)
- `POST /mercado-libre/publicaciones/{publication}/pausar` (`autopartes.meli.publications.pause`)
- `POST /mercado-libre/publicaciones/{publication}/reconciliar` (`autopartes.meli.publications.reconcile`)
- `POST /mercado-libre/stock/sincronizar` (`autopartes.meli.stock.sync`)

### Permisos nuevos (`BranchCatalogAccess`)
- `automotive.meli.preview`, `automotive.meli.validate`, `automotive.meli.publish`, `automotive.meli.publish.bulk`, `automotive.meli.pause`, `automotive.meli.publications.manage`, `automotive.meli.reconcile`, `automotive.meli.quota.manage`.

### Feature flags separados (`config/autopartes.php`, todos `false` por defecto)
- `AUTOPARTES_MELI_PUBLISH_PREVIEW_ENABLED=false`
- `AUTOPARTES_MELI_PUBLISH_VALIDATE_ENABLED=false`
- `AUTOPARTES_MELI_WRITES_ENABLED=false`
- `AUTOPARTES_MELI_PUBLISH_ENABLED=false`
- `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED=false`
- `AUTOPARTES_MELI_STOCK_SYNC_ENABLED=false`
- `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=false`
- `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS` se conserva intacta y respetada globalmente.

### Comando de reconciliación
- `php artisan autopartes:meli-reconcile --branch=HMO --limit=5` (**dry-run por defecto**; requiere `--apply` explícito para ejecutar reconciliación).

---

## 5. Resultados Reales de Pruebas

- **PHPUnit (base dual aislada SQLite + `Http::fake()`):**
  - `AutopartesMeliPhase4PublishAndStockTest`: **4 passed** (P0-01..P1-05, manipulación de `candidate_id` con archivo, IP alternativa/DNS rebinding, streaming > límite, 401 refresh, `clipboard_paste` sin propiedad automática, foto aprobada sin `picture_id`, vista previa sin escrituras, publicación individual + cupo 62→2/60 POS, bloqueo de duplicado, pausa, timeout→`unknown_result`→reconciliación, fallo parcial descripción→`partially_published`, pedidos idempotentes + conversión cupo sin doble descuento + despacho + cancelación + devolución sin recepción física vs confirmación física + eventos fuera de orden + aislamiento de pedidos ajenos, publicación masiva confirmada, sync dry-run, permisos, feature flags, comando Artisan dry-run).
  - `AutopartesMeliPhase3MediaAndHardeningTest`: **5 passed**.
  - `AutopartesMeliPhase2AiTest`: **7 passed**.
  - `AutopartesMeliPhase1PanelTest`: **5 passed**.
  - `AutopartesGlobalHamburgerNavigationTest`: **4 passed**.
  - `AutopartesMobileAndGunScanningTest`: **10 passed**.
  - **Total PHPUnit:** **35 passed (678 assertions), 0 failed**.
- **Node.js unit tests:** **17 passed, 0 failed**.
- **Compilación frontend (`npm.cmd run build`):** Vite 6.4.1 exitosa (`934` módulos en `7.71s`).

---

## 6. Bloqueos Pendientes antes de Producción

1. **Concurrencia real en MariaDB 10.5.29 aislada (P2-01):** Ejecutar migraciones `000007`–`000010` y pruebas de concurrencia real (dos ventas simultáneas, POS + ML simultáneas, cuotas globales Groq simultáneas) sobre MariaDB 10.5.29 aislada antes de aprobar el despliegue.
2. **Autorización explícita de despliegue y prueba piloto controlada:** No activar banderas externas, no ejecutar migraciones productivas, no conceder permisos productivos y no publicar ninguna autoparte real hasta completar la validación MariaDB y recibir autorización expresa.

# FASE 1 / 1.1 — Implementación endurecida de protección escalonada de rentabilidad SYSCOM

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama base:** `origin/deploy/autopartes-hmo-r6` (`730cb7cdb8900664db3aef51577ee86bddcf0db0`)
- **Rama de implementación:** `feature/syscom-tiered-profit-protection`
- **Estado:** Implementado y validado con PHPUnit en PHP 8.4.24 (`28 tests, 179 assertions`). **No fusionado, no desplegado, migración no ejecutada en producción, todos los feature flags en `false`.**

---

## 1. Correcciones de revisión aplicadas (Fase 1.1)

- **P0-01 — Protección financiera obligatoria en transiciones:** `SyscomMeliPriceTransitionService::applyApprovedDecision()` eliminó la aceptación de precios arbitrarios; exige una `SyscomMeliPriceDecision` persistente `APPROVED` + `VERIFIED` vigente, vinculada a `(meli_account_id, user_id, mlm, syscom_product_id)`, lista blanca explícita de piloto (`SYSCOM_MELI_PILOT_ALLOWED_MLMS`), revalidación de precio manual, propietario remoto (`seller_id`), estado, moneda `MXN`, TC vigente y `costo_fingerprint`.
- **P0-02 — Respaldo persistente obligatorio antes de PUT:** migración aditiva y reversible `2026_12_03_000001_create_syscom_meli_tiered_pricing_tables.php` creando `syscom_meli_price_decisions` y `syscom_meli_price_transitions`. El registro de respaldo (`operation_id`, cuenta, MLM, precio/envío/estado originales, objetivo, evidencia financiera) se persiste antes de cualquier `PUT`; si falla la persistencia, se prohíbe el `PUT`.
- **P0-03 — Integración con sincronización operativa y precio manual en publicación inicial:**
  - `SyscomProductPricingService::priceFor()` consume decisiones persistentes vigentes cuando `SYSCOM_MELI_TIERED_PROFIT_ENABLED=true` (cero HTTP en rutas de stock), evita que `MeliSyncService` / `syscom:sync-stock-fast` reviertan precios aprobados, congela precio actual ante decisión caducada con costo estable y sube al piso seguro si el costo aumenta.
  - `MeliSyncService::syncSyscomPublicationsOnly()` coordina exclusión mutua mediante `operationLockKey()` compartido y omite publicaciones con transiciones bloqueadas/desconocidas.
  - `SyscomMeliPublishService::publish()` resuelve y pasa `$queue` a `priceFor()`, protegiendo precios manuales desde la publicación inicial.
- **P0-04 — Recuperación ante errores de conexión y rollback verificado:** estados estrictamente diferenciados (`APPLIED_VERIFIED`, `ROLLBACK_VERIFIED`, `ROLLBACK_FAILED`, `REMOTE_STATE_UNKNOWN`, `REQUIRES_MANUAL_REVIEW`, `EXCLUDED`), marcador `PUT_IN_FLIGHT`, bloqueo de nuevos cambios ante estado desconocido y método `recoverUnknownState()` + `rollbackFromTransition()` usando respaldo persistente y mutex compartido. Nunca declara `ROLLBACK_VERIFIED` sin `GET /items/{mlm}` posterior.
- **P1-01 — Cotizaciones endurecidas:** `SyscomMeliTariffQuoteService` exige `currency_id='MXN'` explícito, `listing_type_id` exacto, `shipping_mode` y `logistic_type` presentes, `billable_weight > 0`, `quantity=1`, elimina cualquier booleano arbitrario para buyer-paid `< $299`, incorpora `shipping_mode` y hash de dimensiones en la clave de caché, valida límites de tasas fiscales (`0..50%`) y aplica circuit breaker + tope `max_requests_per_run`.
- **P1-02 — Flujo de simulación separado de persistencia:** `syscom:simulate-tiered-pricing` opera en modo 100% solo lectura (incluso con flags productivos en `false`, `SET SESSION TRANSACTION READ ONLY`, cero escrituras, CSV privado `0600` atómico). La persistencia de decisiones aprobadas vive aislada en `SyscomTieredDecisionStore::persistApprovedDecision()` para un flujo explícito posterior de preparación/aprobación.

---

## 2. Archivos modificados y agregados

### Modificados
- `config/syscom.php`
- `app/Services/SyscomProductPricingService.php`
- `app/Services/SyscomMeliPublishService.php`
- `app/Services/MeliSyncService.php`

### Nuevos
- `database/migrations/2026_12_03_000001_create_syscom_meli_tiered_pricing_tables.php`
- `app/Models/SyscomMeliPriceDecision.php`
- `app/Models/SyscomMeliPriceTransition.php`
- `app/Services/Syscom/SyscomTieredProfitConfig.php`
- `app/Services/Syscom/SyscomReadOnlyStateReader.php`
- `app/Services/Syscom/SyscomMeliTariffQuoteService.php`
- `app/Services/Syscom/SyscomTieredPriceResolver.php`
- `app/Services/Syscom/SyscomTieredDecisionStore.php`
- `app/Services/Syscom/SyscomMeliPriceTransitionService.php`
- `app/Console/Commands/SyscomSimulateTieredPricingCommand.php`
- `tests/Feature/SyscomTieredProfitProtectionTest.php`
- `tests/Feature/SyscomTieredProfitPhase11HardeningTest.php`
- `docs/reporte_fase1_implementacion_precios_syscom.md`

---

## 3. Resultados de pruebas (PHP 8.4.24 / PHPUnit 11.5.46 / SQLite `:memory:`)

- `php -l` en los 16 archivos modificados/nuevos: **0 errores**.
- `tests/Feature/SyscomTieredProfitPhase11HardeningTest.php`: **7 / 7 PASS**.
- `tests/Feature/SyscomTieredProfitProtectionTest.php`: **10 / 10 PASS**.
- `tests/Feature/R44SyscomStockMemoryTest.php` (regresión + benchmark 5,000 productos < 128 MiB): **11 / 11 PASS**.
- **Total:** `OK (28 tests, 179 assertions)` en `4.51s`, pico `68.00 MB`.

---

## 4. Plan de despliegue con flags desactivados y activación controlada

1. Aprobar y fusionar el PR en borrador hacia `deploy/autopartes-hmo-r6`.
2. Desplegar código manteniendo en `.env`:
   - `SYSCOM_MELI_TIERED_PROFIT_ENABLED=false`
   - `SYSCOM_MELI_FIX_MULTI_PIECE_COST_FLOOR=false`
   - `SYSCOM_MELI_ALLOW_BUYER_SHIPPING_UNDER_THRESHOLD=false`
   - `SYSCOM_MELI_PILOT_ALLOWED_MLMS=`
3. Ejecutar la migración aditiva cuando se autorice la ventana (`php artisan migrate --path=database/migrations/2026_12_03_000001_create_syscom_meli_tiered_pricing_tables.php`).
4. Simular en solo lectura como usuario web (`mrpoolhmo.com_ht1jk7cwxsn`, `128M`):
   ```bash
   /opt/plesk/php/8.4/bin/php -d memory_limit=128M artisan syscom:simulate-tiered-pricing \
     --account=<MELI_ACCOUNT_ID> --range=100_a_250 --limit=50 --csv=/tmp/syscom_sim_f11.csv
   ```
5. Para piloto de 1–2 publicaciones: autorizar `SYSCOM_MELI_PILOT_ALLOWED_MLMS=MLM...,MLM...`, persistir decisiones `APPROVED+VERIFIED` vía `SyscomTieredDecisionStore` y ejecutar `applyApprovedDecision()` monitoreando ventas reales 7 días.

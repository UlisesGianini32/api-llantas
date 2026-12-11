# FASE 5.1 — Cierre del gate MariaDB 10.5.29 y correcciones finales del piloto HMO

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama de trabajo:** `feature/autopartes-hmo-meli`
- **Rama productiva base:** `deploy/autopartes-hmo-r6`
- **SHA base revisado (Fase 5):** `824b2ded592bd07aea92352f6bb5754980294b90`
- **SHA de código validado en MariaDB 10.5.29:** `5e0938700743aff12ef47321d0ccc2e4b37676fd`
- **Run ID definitivo (verde):** `48598287528` (Job ID: `149336989837`)
- **Enlace directo al workflow ejecutado:** https://github.com/UlisesGianini32/api-llantas/actions/runs/48598287528
- **Presupuesto adicional:** `$0.00 USD` (sin facturación habilitada, sin llamadas reales a Groq/OpenAI/Mercado Libre).

---

## 1. Causa exacta del primer fallo en GitHub Actions (Run `48453906068`)

El Run `48453906068` (Job `148836790628`, SHA `824b2ded592bd07aea92352f6bb5754980294b90`) falló en `composer install` antes de ejecutar las migraciones debido a que el workflow configuraba **PHP 8.2**, mientras que `composer.lock` productivo fija paquetes compatibles con **PHP >=8.4** (`maennchen/zipstream-php 3.2.1`, `symfony/clock 8.0.0`, `symfony/css-selector 8.0.0`, `symfony/event-dispatcher 8.0.0`, `symfony/string 8.0.1`, `symfony/translation 8.0.1`) y requería extensiones como `ext-zip`. Adicionalmente, el workflow anterior declaraba `AUTOPARTES_DB_*` en lugar de `DB_AUTOPARTES_*` (que es lo que lee `config/database.php`).

---

## 2. Correcciones implementadas (P0-01 a P0-09 y P1)

| ID | Corrección implementada | Archivos principales |
|---|---|---|
| **P0-01** | Se actualizó exclusivamente la versión de PHP del workflow a **PHP 8.4** (`8.4.28` en runner) con todas las extensiones requeridas por `composer.lock` (`pdo_mysql, pdo_sqlite, mbstring, xml, bcmath, gd, curl, json, zip, fileinfo, iconv, dom, simplexml, xmlreader, xmlwriter`), ejecutando `php -v`, `composer install` sin `--ignore-platform-reqs` y `composer check-platform-reqs`. No se ejecutó `composer update` ni se tocó `composer.lock`. | `.github/workflows/autopartes-meli-mariadb.yml` |
| **P0-02** | Se corrigieron las variables a `DB_AUTOPARTES_CONNECTION=mysql`, `DB_AUTOPARTES_HOST=127.0.0.1`, `DB_AUTOPARTES_PORT=33079`, `DB_AUTOPARTES_DATABASE=autopartes_hmo_test` (y `autopartes_hmo_upgrade_test` para la prueba aditiva desde `000006`). Se crearon dos usuarios SQL separados (`core_test_user` y `autopartes_test_user`). Antes de migrar, un script de Laravel verifica driver, host, puerto, base, usuario, separación física, versión exacta `10.5.29` y ejecuta `AutopartesConnectionGuard::assertDedicatedConnectionSafe()` + `assertRuntimeIsolation(verifyGrants: true)`. | `.github/workflows/autopartes-meli-mariadb.yml` |
| **P0-03** | Se separaron explícitamente las suites efectivas sobre MariaDB (`AutopartesMeliMariaDbRegressionTest` y `AutopartesMeliMariaDbConcurrencyTest`, que jamás sobrescriben con SQLite y **fallan el gate** si `AUTOPARTES_MARIADB_TEST_ENABLED=true` y el driver/versión/usuarios no cumplen) de la regresión funcional aislada en SQLite (`Phases 1–5 + nav + scanner`). | `tests/Feature/AutopartesMeliMariaDbRegressionTest.php`, `tests/Feature/AutopartesMeliMariaDbConcurrencyTest.php` |
| **P0-04** | Se completaron los **10 escenarios reales de concurrencia multiproceso** (`proc_open`, conexiones MariaDB independientes, barrera de sincronización en disco para garantizar colisión simultánea real) + verificación de versión/usuarios. | `tests/Feature/AutopartesMeliMariaDbConcurrencyTest.php` |
| **P0-05** | Nueva tabla aditiva `automotive_meli_order_return_receipts` (migración `000012`) con `UNIQUE(meli_account_id, meli_order_id, order_item_key, receipt_key)`. `confirmPhysicalReturnRestock()` exige clave estable `return_receipt_key` y usa `external_key` basado en dicha clave en vez del acumulado `returned_quantity`, manteniendo el límite acumulado como segunda línea de defensa. | `database/migrations/autopartes/2026_12_09_000012_add_phase5_1_return_receipts_and_order_recovery_tables.php`, `app/Models/AutomotiveMeliOrderReturnReceipt.php`, `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php` |
| **P0-06** | `commitOrderPaymentAtomically()` unifica lock de orden, revalidación de `cancelled_at`, compromiso de cupo por ubicación, `paid_at` y `order_status=reserved` en una sola transacción atómica. `syncOrderFromMercadoLibre()` calcula `order_item_key` estable (`{mlm_id}:id:{remote_line_id}` o `{mlm_id}:{variation}:sku:{seller_sku}`) sin depender exclusivamente de la posición del array. | `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php`, `app/Services/Autopartes/Meli/AutomotiveMeliOrderService.php` |
| **P0-07** | Nueva tabla aditiva `automotive_meli_order_sync_failures` (migración `000012`), modelo `AutomotiveMeliOrderSyncFailure`, servicio `AutomotiveMeliOrderRecoveryService` y comando `autopartes:meli-recover-orders` (dry-run por defecto, máx 50). `ProcessMeliOrderNotification` persiste los fallos del hook HMO con alerta `has_unreserved_paid_alert=true` sin afectar nunca a SYSCOM, llantas o belleza. | `app/Models/AutomotiveMeliOrderSyncFailure.php`, `app/Services/Autopartes/Meli/AutomotiveMeliOrderRecoveryService.php`, `app/Console/Commands/AutopartesMeliRecoverOrdersCommand.php`, `app/Jobs/ProcessMeliOrderNotification.php` |
| **P0-08** | Nuevo controlador operativo `MeliOrderOperationsController` con rutas bajo `/autopartes/{branch}/mercado-libre/pedidos` (`index`, `despachar`, `devolucion`, `recuperar/{failure}`). Tanto el controlador como `AutomotiveMeliReservationService` validan autorización real por sucursal (`BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE` / `MELI_RECONCILE`) y acceso a cuenta ML (`MeliAccountAccessService::hasAccess()`). | `app/Http/Controllers/Autopartes/MeliOrderOperationsController.php`, `routes/autopartes.php`, `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php` |
| **P0-09** | `reduceActivePublicationQuotaSafely()` serializa operaciones por publicación (`Cache::lock`), bloquea si existen fallos pendientes en `automotive_meli_order_sync_failures`, consulta ventas pagadas remotas del `mlm_id` (`GET /orders/search`) antes de reducir, revalida compromisos locales tras el `PUT` y conserva la reserva intacta ante cualquier incertidumbre o venta concurrente. | `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php` |
| **P1 (Puente ChatGPT)** | El ejemplo JSON de `PH5536`, `PH5526` y `R-836` incluido en Fase 5 se reclasifica explícitamente como **material de investigación no importable directamente** (carece de `batch_token` y `automotive_part_id` reales). El lote definitivo importable deberá generarse únicamente desde el exportador real de **ChatGPT Bridge v2.0** cuando exista acceso autorizado al entorno correspondiente. | `docs/autopartes-ml/fase_5_1_cierre_mariadb.md` |

---

## 3. Evidencia verificada del gate en GitHub Actions (Run `48598287528`)

- **Estado final:** `completed` / **`success`** (16/16 pasos en verde).
- **Duración total del job:** `~1 minuto 06 segundos` (`16:53:01Z` → `16:54:07Z`) sobre cuota gratuita de GitHub Actions (`$0.00 USD`). *(Nota: el endpoint `/billing/actions` requiere token de organización/usuario con scope `billing`, no expuesto por `GITHUB_TOKEN`, por lo que el consumo reportado corresponde al tiempo medido del job: ~2 minutos redondeados de cuota gratuita).*
- **PHP efectivo:** `PHP 8.4.28 (cli) (built: Nov 21 2026 08:43:41) (NTS)` — `composer check-platform-reqs` aprobado.
- **MariaDB efectiva:** `10.5.29-MariaDB-ubu2004` en ambas conexiones (`autopartes_core_test` con `core_test_user` y `autopartes_hmo_test` con `autopartes_test_user`) — `GUARD_AND_MARIADB_10_5_29_VERIFIED`.
- **Migraciones MariaDB 10.5.29:**
  - Migración limpia core + autopartes (`000001`..`000012`): **EXITOSA**.
  - Actualización aditiva desde pre-Fase-1 (`000001`..`000006` → `000007`..`000012`) en `autopartes_hmo_upgrade_test`: **EXITOSA**.

### Resultados diferenciados por motor

| Suite | Motor efectivo | Resultado | Aserciones | Fallos | Omitidas |
|---|---|---|---:|---:|---:|
| `AutopartesMeliMariaDbRegressionTest` | **MariaDB 10.5.29** | 1 aprobada *(nota)* | 12 | 0 | 0 |
| `AutopartesMeliMariaDbConcurrencyTest` | **MariaDB 10.5.29** | 11 aprobadas *(nota)* | 63 | 0 | 0 |
| Fases 1–5 + Navegación + Escáner | **SQLite dual aislado** | 42 aprobadas | 752 | 0 | 0 |
| Pruebas unitarias JS (`node --test`) | Node.js 20 | 17 aprobadas | — | 0 | 0 |
| Compilación Frontend (`npm run build`) | Vite v6.4.1 | Exitosa (`4.51s`) | — | 0 | 0 |

> *(Nota transparente de CI)*: PHPUnit emitió advertencia no bloqueante `file_get_contents(.env): Failed to open stream` en el runner porque el repositorio no versiona `.env`; todas las aserciones se ejecutaron con **0 fallos y 0 pruebas omitidas**.

### Resultados por escenario de concurrencia multiproceso (MariaDB 10.5.29)

| # | Escenario (`AutopartesMeliMariaDbConcurrencyTest`) | Resultado en Run `48598287528` |
|---|---|---|
| 00 | Verificación exacta `10.5.29` y usuarios SQL separados | Aprobado |
| 01 | Publicaciones simultáneas del mismo SKU (`UNIQUE`) | Aprobado (1 creada, 1 bloqueada) |
| 02 | Asignaciones en dos cuentas ML sobre última unidad (`qty=1`) | Aprobado (1 asignada, 1 bloqueada, sin sobreventa) |
| 03 | Venta POS y asignación ML simultáneas sobre última unidad | Aprobado (1 ganadora, 1 bloqueada, invariantes OK) |
| 04 | Dos pedidos ML simultáneos sobre el último cupo (`allocated=1`) | Aprobado (1 comprometido, 1 bloqueado) |
| 05 | Pago y cancelación simultáneos del mismo pedido (P0-06) | Aprobado (cancelado atómicamente, 0 comprometido) |
| 06 | Despacho físico y liberación de cupo simultáneos | Aprobado (físico=2, invariantes OK) |
| 07 | Devoluciones parciales duplicadas simultáneas con misma `receipt_key` (P0-05) | Aprobado (1 solo movimiento `RETURN`, físico 2→3) |
| 08 | Dos ejecuciones IA entre sucursales distintas (cuota global Groq) | Aprobado (1 adquirida, 1 bloqueada por concurrencia=1) |
| 09 | Ediciones concurrentes de una ficha aprobada (`draft_version`) | Aprobado (1 aplicada, 1 conflicto stale) |
| 10 | Reducción remota simultánea con pedidos pendientes (P0-09) | Aprobado (0 reducidas, reserva conservada en 3) |

---

## 4. Preparación del piloto y nota sobre Puente ChatGPT (P1)

- **Candidato inicial:** `PH5536` (existencia física HMO: `62`, cupo propuesto piloto: **`1` unidad**, disponible POS: `61`).
- **Borradores en espera:** `PH5526` (`18` físicas) y `R-836` (`28` físicas).
- No se han inventado marca, fabricante, condición física, GTIN, compatibilidades, precios de canal ni fotografías; no existen reservas productivas ni llamadas reales a Mercado Libre o Groq.
- El JSON de investigación mostrado en Fase 5 es **exclusivamente material de investigación manual (NO importable directamente)**. Cuando se autorice el entorno operativo en modo solo lectura, el lote definitivo se generará desde el exportador real de **ChatGPT Bridge v2.0** con `batch_token` y `automotive_part_id` reales.

---

## 5. Plan actualizado de despliegue y respuesta ante emergencias (NO ejecutado)

### Orden correcto de contención ante incidente con publicaciones activas
1. **Bloquear nuevas exposiciones sin cortar control operativo:**
   - `AUTOPARTES_MELI_PUBLISH_ENABLED=false`
   - `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED=false`
   - `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE=false`
2. **Mantener activos los mecanismos autorizados de pausa y conciliación de pedidos:**
   - Mantener `AUTOPARTES_MELI_WRITES_ENABLED=true` **únicamente** mientras se ejecutan pausas remotas autorizadas (`PUT /items/{mlm_id}` con `status=paused`).
   - Mantener `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=true` mientras existan publicaciones activas o ventas recientes pendientes de sincronizar/conciliar.
3. **Confirmar pausa remota** en todas las publicaciones activas del piloto.
4. **Conciliar compromisos y fallos pendientes** (`php artisan autopartes:meli-recover-orders` y revisión de `automotive_meli_order_sync_failures`).
5. **Conservar reservas y registros históricos** hasta cerrar toda discrepancia; **nunca ejecutar `migrate:rollback` destructivo** sobre tablas con auditoría de cupos, pedidos o devoluciones.
6. Solo después de confirmar 0 publicaciones activas y 0 pedidos pendientes, deshabilitar `AUTOPARTES_MELI_WRITES_ENABLED=false` y `AUTOPARTES_MELI_ENABLED=false`.

---

## 6. Hallazgos pendientes antes de autorizar Fase 6 / despliegue

- Revisión independiente del commit y de los logs del Run `48598287528`.
- Autorización explícita para despliegue controlado en modo solo lectura (Etapa 1) y posterior exportación real de `PH5536` mediante ChatGPT Bridge v2.0 para completar su ficha comercial, condición física, fotografías y precio de canal ML con aprobación humana.
- *(Mejora cosmética menor opcional)*: crear `.env` temporal en CI (`cp .env.example .env`) si se desea suprimir el warning de `file_get_contents(.env)` en la salida de PHPUnit.

---

## 7. Archivos creados y modificados en Fase 5.1

- **Creados:**
  - `database/migrations/autopartes/2026_12_09_000012_add_phase5_1_return_receipts_and_order_recovery_tables.php`
  - `app/Models/AutomotiveMeliOrderReturnReceipt.php`
  - `app/Models/AutomotiveMeliOrderSyncFailure.php`
  - `app/Services/Autopartes/Meli/AutomotiveMeliOrderRecoveryService.php`
  - `app/Console/Commands/AutopartesMeliRecoverOrdersCommand.php`
  - `app/Http/Controllers/Autopartes/MeliOrderOperationsController.php`
  - `tests/Feature/AutopartesMeliMariaDbRegressionTest.php`
  - `docs/autopartes-ml/fase_5_1_cierre_mariadb.md`
- **Modificados:**
  - `.github/workflows/autopartes-meli-mariadb.yml`
  - `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php`
  - `app/Services/Autopartes/Meli/AutomotiveMeliOrderService.php`
  - `app/Jobs/ProcessMeliOrderNotification.php`
  - `routes/autopartes.php`
  - `tests/Feature/AutopartesMeliMariaDbConcurrencyTest.php`
  - `tests/Feature/AutopartesMeliPhase5StabilizationTest.php`
  - `tests/Feature/AutopartesMeliPhase1PanelTest.php`
  - `tests/Feature/AutopartesMeliPhase2AiTest.php`
  - `tests/Feature/AutopartesMeliPhase3MediaAndHardeningTest.php`
  - `tests/Feature/AutopartesMeliPhase4PublishAndStockTest.php`

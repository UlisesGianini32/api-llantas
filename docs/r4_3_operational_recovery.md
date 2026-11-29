# R4.3 — Recuperación Operativa Prioritaria de MRPOOLHMO

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama base de producción:** `deploy/autopartes-hmo-r6` (`d6d06c0`)
- **Rama de trabajo:** `fix/r4-3-operational-recovery`
- **Base R4.2 integrada:** `origin/feature/ops-queue-quarantine-r4-2` (`0df76d6`, `8f0d601`)
- **Objetivo:** Restablecer de forma segura las automatizaciones esenciales de Mercado Libre y SYSCOM en un servidor con 1.6 GiB de RAM, manteniendo suspendidas de forma reversible las reservas, reconciliaciones, fulfillment y descuentos automáticos de inventario interno hasta concluir el inventario físico.

---

## 1. Resumen de cambios

### A. Integración de cuarentena selectiva reversible (R4.2)
Se integraron mediante fast-forward limpio los 2 commits de `origin/feature/ops-queue-quarantine-r4-2` (`0df76d6`, `8f0d601`):
- `app/Console/Commands/OpsQueuesQuarantineCommand.php`
- `app/Services/System/QueueRecovery/QueueQuarantineService.php`
- `app/Services/System/QueueRecovery/QueueQuarantinePolicy.php`
- `app/Services/System/QueueRecovery/QueueQuarantineManifest.php`
- `tests/Feature/OpsQueuesQuarantineTest.php` (+ volumen y MariaDB)

### B. Suspensión reversible del inventario automático por ventas ML
Reutilizando la bandera canónica existente `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false` (`config('inventory.meli_order_reservations.automatic')`), se cerraron todas las rutas automáticas que podían mutar inventario o encolar reconciliaciones:
- `app/Jobs/ReconcileInventoryMeliOrderReservationsJob.php`: corto-circuito inmediato al inicio de `handle()` cuando `automatic=false`, impidiendo que jobs históricos (incluyendo pre-R3) modifiquen inventario o disparen `SyncInventoryMeliStockLinkJob`.
- `app/Services/InventoryMeliOrderReconciliationCoordinator.php`: guardia en `recoverUnconfirmedOutboxDispatches()` (además de `recoverStuckReconciliations()`) para no reencolar reconciliaciones mientras esté suspendido.
- `app/Services/StockService.php`: `applyStockFromMeliOrderIfNeeded()` se omite limpiamente cuando `automatic=false`, evitando descuentos automáticos en `products`, `llantas` y `producto_compuestos` para ventas ML secundarias.
- `app/Services/MeliSharedStockOrderService.php`: `reconcile()` se omite cuando `automatic=false`, evitando movimientos de stock compartido y envíos de `PushMeliSharedStockGroupJob`.
- `app/Console/Commands/InventoryMeliFulfillShippedOrdersCommand.php`: bloquea el fulfillment automático de reservas cuando `automatic=false` (conserva `--dry-run` y permite solo cumplimiento manual puntual con `--force --order=<ORDER_ID>`).

**Intactos durante la suspensión:** recepción y actualización de `meli_orders`, movimientos manuales de almacén (`InventoryMovement`), ajustes manuales de stock ML, rentabilidad/comisiones, pedidos SYSCOM, impresión/etiquetas AMS, preguntas, mensajes y reclamos. No se eliminan reservas ni movimientos existentes.

### C. Modo de recuperación operativa del scheduler
- Nuevo `config/scheduler.php` y actualización de `routes/console.php` + `.env.example`.
- Con `SCHEDULER_OPERATIONAL_RECOVERY_MODE=true`:
  - **Se mantienen activas solo las 8 tareas esenciales:**
    1. `meli:refresh-token` (cada 10 min)
    2. `meli:sync-questions --pages=4` (cada 2 min)
    3. `meli:sync-claims --status=opened --days=0` (cada 5 min)
    4. `meli:sync-orders --all-accounts --today` (cada 5 min)
    5. `syscom:sync-orders-from-ml --max=50` (cada 10 min)
    6. `syscom:cancel-orders-from-ml --max=50` (cada 10 min)
    7. `ams:refresh-ready-to-print --max=300` (cada 10 min)
    8. `system:heartbeat` (cada minuto)
  - **Se deshabilitan por defecto (reactivables individualmente vía `.env`):**
    - `meli:sync-stock`, `meli:sync-full-stock`, `syscom:sync-stock-fast` (escritura de stock/precios a ML)
    - `meli:sync-orders --all-accounts --days=14` y `--days=60` (barridos históricos)
    - `meli:beauty-scheduled-prices`, `meli-price-manager:sync-categories`, `purchasing:sync-meli-photo-sku-index`
  - **Protección de RAM (1.6 GiB):** todas las tareas llevan `withoutOverlapping(...)` con TTL acotado y en modo recuperación `SCHEDULER_ALLOW_BACKGROUND_PROCESSES=false` evita `runInBackground()` para impedir picos de múltiples procesos PHP simultáneos.

### D. Protección de pedidos SYSCOM
- `config/syscom.php`, `app/Services/SyscomOrderFromMeliService.php`, `app/Console/Commands/SyscomSyncOrdersFromMeliCommand.php`, `app/Http/Controllers/SyscomOrdersController.php`:
  - **Filtro temporal estricto:** `SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER` (fecha de corte ISO-8601) y `SYSCOM_ORDERS_FROM_MELI_MAX_AGE_HOURS` (default `72`). Evita recrear pedidos históricos ya atendidos manualmente.
  - **Asociación de cuenta vendedora:** exige `meli_account_id` válido (`SYSCOM_ORDERS_FROM_MELI_REQUIRE_ACCOUNT=true`), permite acotar cuentas con `SYSCOM_ORDERS_FROM_MELI_ACCOUNT_IDS`, resuelve el `User` de cada cuenta y ordena por `id DESC` (recientes primero).
  - **Fail-closed ante respuestas ambiguas:** excepciones de red/timeout, respuestas HTTP `5xx` y respuestas `2xx` sin folio detectable marcan `syscom_order_error` con el prefijo `AMBIGUOUS_MANUAL_VERIFY:` y **bloquean cualquier reintento automático** hasta verificación manual en el portal SYSCOM.
  - **Nuevas opciones CLI en `syscom:sync-orders-from-ml`:** `--account=`, `--since=`, `--max-age-hours=`, `--order_id=`, `--dry-run`.

---

## 2. Configuraciones necesarias en `.env` de producción

Agregar o confirmar en `.env` (sin exponer credenciales):

```dotenv
# 1. Suspensión temporal del inventario automático ML
INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false
INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC_AFTER=

# 2. Seguridad de precios programados Beauty (requisito R4.2)
MELI_BEAUTY_SCHEDULED_PRICES_ENABLED=false
MELI_BEAUTY_PROMOTIONAL_PRICES_ENABLED=false
MELI_BEAUTY_SCHEDULED_PRICES_SCHEDULER_ENABLED=false

# 3. Modo de recuperación operativa del scheduler (R4.3)
SCHEDULER_OPERATIONAL_RECOVERY_MODE=true
SCHEDULER_ALLOW_BACKGROUND_PROCESSES=false
SCHEDULER_SYSCOM_ORDERS_MAX=50

# 4. Protección de pedidos SYSCOM (fijar fecha de corte al momento de activar)
SYSCOM_ORDERS_FROM_MELI_ENABLED=true
SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER=2026-11-28T00:00:00-07:00
SYSCOM_ORDERS_FROM_MELI_MAX_AGE_HOURS=72
SYSCOM_ORDERS_FROM_MELI_REQUIRE_ACCOUNT=true
# Opcional: restringir a IDs locales de meli_accounts (CSV). Vacío = todas las cuentas vinculadas.
SYSCOM_ORDERS_FROM_MELI_ACCOUNT_IDS=

# 5. Cola database consistente con timeouts de worker
DB_QUEUE_RETRY_AFTER=7300
```

> Después de editar `.env`, ejecutar siempre `php artisan config:clear && php artisan config:cache`.

---

## 3. Resultados de pruebas

Ejecutadas localmente en PHP 8.4.26 / PHPUnit 11.5.46 (SQLite `:memory:`, mocks HTTP sin compras reales):

| Suite | Resultado | Detalle |
| --- | --- | --- |
| `tests/Feature/R43OperationalRecoveryTest.php` | **9 / 9 OK** | Recepción sin jobs, jobs históricos inocuos, bloqueo de descuentos/stock compartido/fulfillment, movimientos manuales, SYSCOM con mocks y anti-duplicados, bloqueo de antiguos/cuentas, fail-closed ante 5xx/timeout, scheduler en modo recuperación |
| `tests/Feature/OpsQueuesQuarantineTest.php` | **11 / 11 OK** | Selección exacta, dry-run, manifiesto SHA-256, apply por lotes, restore, concurrencia, preservación de otras clases y reservados |
| `tests/Feature/InventoryMeliOrderReservationAutomationTest.php` | **12 / 12 OK** | Banderas y cutover R1/R3 sin regresiones |
| `tests/Feature/InventoryMeliFulfillShippedOrdersCommandTest.php` | **2 / 2 OK** | Fulfillment con automatización activa sin regresiones |
| `tests/Feature/SyscomOrdersTest.php` | **6 / 6 OK** | Controlador, extracción de folios y auto-reparación sin regresiones |
| `tests/Feature/InventoryMeliOrderReservationR33HardeningTest.php` | **7 / 7 OK** | Hardening R3.3 sin regresiones |
| `tests/Feature/InventoryMeliOrderReservationR3IdempotencyTest.php` | **25 / 25 OK** | Idempotencia durable R3 sin regresiones |

Total combinado verificado: **72 pruebas, 0 fallos, 0 errores**.

---

## 4. Commits y rama

- **Rama publicada:** `fix/r4-3-operational-recovery`
- **Base:** `origin/deploy/autopartes-hmo-r6` (`d6d06c0`)
- **Commits incluidos:**
  1. `0df76d6` — `feat(ops): add selective reversible job quarantine command (R4.2)`
  2. `8f0d601` — `test(ops): add quarantine functional, 100k volume, and MariaDB tests (R4.2)`
  3. Commit(s) R4.3 generados en esta rama (ver sección de entrega final para SHA exacto).

---

## 5. Pull Request

Si `gh` no está autenticado en este equipo, abrir el PR desde:
`https://github.com/UlisesGianini32/api-llantas/compare/deploy/autopartes-hmo-r6...fix/r4-3-operational-recovery`

*(No fusionar sin autorización explícita).*

---

## 6. Comandos exactos de despliegue (cuando se autorice)

```bash
# En el servidor de producción (después de fusionar el PR a deploy/autopartes-hmo-r6)
cd /var/www/api-llantas

# 1. Confirmar que el worker y el scheduler siguen detenidos antes del despliegue
sudo supervisorctl status
sudo crontab -l | grep schedule:run

# 2. Traer cambios sin perder nada local
git status -sb
git fetch origin --prune
git pull --ff-only origin deploy/autopartes-hmo-r6

# 3. Dependencias (no hay migraciones nuevas en R4.3)
composer install --no-dev --optimize-autoloader --no-interaction

# 4. Actualizar .env con los valores de la Sección 2 y recargar caché de configuración
php artisan config:clear
php artisan config:cache

# 5. Verificar programación activa del scheduler antes de reactivar cron
php artisan schedule:list

# 6. Previsualizar SYSCOM en dry-run (sin llamadas a SYSCOM)
php artisan syscom:sync-orders-from-ml --dry-run --max=50
```

---

## 7. Comandos exactos de cuarentena (R4.2)

> **Prerrequisito obligatorio:** `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false`, `MELI_BEAUTY_SCHEDULED_PRICES_SCHEDULER_ENABLED=false`, worker detenido y `df -h` confirmando >= 2 GB libres.

```bash
# 0. Verificar espacio en disco y obtener MAX(id) actual de jobs (cota superior histórica)
df -h /var/www/api-llantas/storage
# Consultar MAX(id) en MariaDB (solo lectura) y asignarlo a HIST_END_ID:
# SELECT MAX(id), COUNT(*) FROM jobs WHERE queue = 'meli';
export HIST_END_ID=<MAX_ID_OBSERVADO>
export INCIDENT_ID="INC-20261128-R43"
export QDIR="/var/www/api-llantas/storage/app/queue-recovery/${INCIDENT_ID}"
mkdir -p "${QDIR}" && chmod 700 "${QDIR}"

# 1. DRY-RUN (solo lectura) — genera manifiesto NDJSON y muestra manifest_sha256
php artisan ops:queues-quarantine \
  --dry-run \
  --job="App\Jobs\ReconcileInventoryMeliOrderReservationsJob" \
  --source-queue=meli \
  --target-queue=quarantine_reservations_20261127 \
  --start-id=0 \
  --end-id="${HIST_END_ID}" \
  --historical-upper-bound="${HIST_END_ID}" \
  --chunk=500 \
  --incident="${INCIDENT_ID}" \
  --manifest="${QDIR}/reservations-manifest.ndjson" \
  --completion-marker="${QDIR}/reservations-dryrun-done.json"

# 2. Crear sentinel JSON de ventana de mantenimiento (fail-closed)
cat <<EOF > "${QDIR}/maintenance-window.json"
{
  "window_id": "${INCIDENT_ID}-W1",
  "incident_id": "${INCIDENT_ID}",
  "created_at_utc": "$(date -u +%Y-%m-%dT%H:%M:%SZ)",
  "expires_at_utc": "$(date -u -d '+4 hours' +%Y-%m-%dT%H:%M:%SZ)",
  "operator": "ops"
}
EOF
chmod 600 "${QDIR}/maintenance-window.json"

# 3. APPLY selectivo por lotes (traslada SOLO ReconcileInventoryMeliOrderReservationsJob a quarantine_reservations_20261127)
# Reemplazar <MANIFEST_SHA256> por el valor exacto impreso en el paso 1
php artisan ops:queues-quarantine \
  --apply \
  --job="App\Jobs\ReconcileInventoryMeliOrderReservationsJob" \
  --source-queue=meli \
  --target-queue=quarantine_reservations_20261127 \
  --chunk=500 \
  --sleep-ms=200 \
  --max-runtime=1800 \
  --manifest="${QDIR}/reservations-manifest.ndjson" \
  --expected-manifest-sha256="<MANIFEST_SHA256>" \
  --audit-log="${QDIR}/reservations-audit.ndjson" \
  --checkpoint="${QDIR}/reservations-checkpoint.json" \
  --maintenance-window="${INCIDENT_ID}-W1" \
  --maintenance-lock-file="${QDIR}/maintenance-window.json" \
  --confirm="${INCIDENT_ID}"

# 4. Si se detiene por --max-runtime o señal, reanudar agregando --resume
# (mismo comando anterior añadiendo --resume)
```

> **Preservación garantizada:** `ops:queues-quarantine` nunca ejecuta `DELETE`, nunca toca `reserved_at IS NOT NULL`, nunca toca clases distintas a la autorizada y registra cada lote en `audit-log` y `checkpoint`.

---

## 8. Procedimiento de recuperación del scheduler y worker

### Fase 1: Reactivar Scheduler en modo recuperación (sin worker todavía)
1. Confirmar `php artisan schedule:list` muestra **únicamente** las 8 tareas esenciales.
2. Ejecutar manualmente una pasada de verificación en frío:
   - `php artisan meli:refresh-token`
   - `php artisan meli:sync-orders --all-accounts --today`
   - `php artisan syscom:sync-orders-from-ml --dry-run --max=50`
3. Descomentar la línea de `schedule:run` en `crontab` de root.
4. Monitorear durante 15–30 minutos:
   - `free -m` (RAM libre)
   - `tail -f storage/logs/laravel.log`
   - Confirmar que `SELECT queue, COUNT(*) FROM jobs GROUP BY queue;` **no crece** en `meli` con `ReconcileInventoryMeliOrderReservationsJob`.

### Fase 2: Arranque controlado del Worker (solo después de completar cuarentena)
> **NO iniciar el worker** mientras permanezcan millones de `ReconcileInventoryMeliOrderReservationsJob` activos en la cola `meli`.

1. Verificar en MariaDB qué jobs quedan en `jobs` para `queue IN ('default', 'meli')`:
   - Confirmar que no existen jobs obsoletos de actualización masiva de stock o precios (`ProcessMeliBeautyScheduledPriceJob`, etc.). Si los hay, poner en cuarentena primero con `--job="App\Jobs\ProcessMeliBeautyScheduledPriceJob"` (`target-queue=quarantine_beauty_20261127`).
2. Configurar Supervisor con **1 solo proceso (`numprocs=1`)** inicialmente:
   ```ini
   command=php /var/www/api-llantas/artisan queue:work database --queue=default,meli --sleep=3 --tries=3 --timeout=120 --memory=256 --max-jobs=500 --max-time=3600
   numprocs=1
   stopwaitsecs=130
   ```
   - `timeout=120` < `lease_seconds=300` < `DB_QUEUE_RETRY_AFTER=7300` (evita doble ejecución y `MaxAttemptsExceeded`).
   - `--memory=256` protege el servidor de 1.6 GiB RAM.
3. Iniciar el worker y monitorear durante 30 minutos:
   - `sudo supervisorctl start <worker-name>`
   - `free -m`, `top -b -n 1 | head -n 20`
   - `SELECT queue, COUNT(*) FROM jobs GROUP BY queue;` y `SELECT COUNT(*) FROM failed_jobs;`

---

## 9. Procedimiento de reversión

### A. Reversión inmediata de configuración (sin tocar código)
1. Detener worker si hay anomalía: `sudo supervisorctl stop <worker-name>`.
2. Comentar `schedule:run` en crontab si es necesario.
3. Si se requiriera revertir la cuarentena de jobs (solo si fuera necesario):
   ```bash
   php artisan ops:queues-quarantine \
     --restore \
     --job="App\Jobs\ReconcileInventoryMeliOrderReservationsJob" \
     --manifest="${QDIR}/reservations-manifest.ndjson" \
     --expected-manifest-sha256="<MANIFEST_SHA256>" \
     --audit-log="${QDIR}/reservations-audit.ndjson" \
     --checkpoint="${QDIR}/reservations-restore-checkpoint.json" \
     --maintenance-window="${INCIDENT_ID}-W1" \
     --maintenance-lock-file="${QDIR}/maintenance-window.json" \
     --confirm="${INCIDENT_ID}"
   ```
4. Para revertir el código en producción (solo si hiciera falta): `git revert` del commit de merge del PR en `deploy/autopartes-hmo-r6`.

### B. Reactivación futura del inventario automático (al concluir el inventario físico)
1. Fijar en `.env` la nueva fecha de corte ISO-8601 con zona horaria:
   ```dotenv
   INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC_AFTER=2026-XX-XXT00:00:00-07:00
   INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=true
   ```
2. Ejecutar `php artisan config:clear && php artisan config:cache`.
3. Reactivar progresivamente las tareas no esenciales del scheduler usando los toggles `SCHEDULER_RUN_*` o pasando `SCHEDULER_OPERATIONAL_RECOVERY_MODE=false`.

---

## 10. Riesgos pendientes

1. **Jobs remanentes de otras clases en `meli`:** Antes de iniciar el worker, inspeccionar la distribución por clase de los ~13,780 jobs que no son `ReconcileInventoryMeliOrderReservationsJob` (podrían incluir `ProcessMeliBeautyScheduledPriceJob` o `SyncInventoryMeliStockLinkJob` obsoletos).
2. **Espacio en disco durante cuarentena de 2.75M filas:** El manifiesto NDJSON y audit log para 2.75M filas pueden ocupar ~1.2–1.8 GB en total; con ~16 GB libres alcanza con holgura, pero debe monitorearse `df -h` y el tamaño de `ibdata1`/undo logs de MariaDB durante `--apply`.
3. **Cuentas SYSCOM sin `meli_account_id`:** Cualquier orden histórica o malformada sin `meli_account_id` será omitida automáticamente por seguridad; si hubiera un caso legítimo excepcional, puede atenderse manualmente con `syscom:sync-orders-from-ml --order_id=<ID>`.
4. **Órdenes marcadas `AMBIGUOUS_MANUAL_VERIFY:`:** Requieren revisión en el portal de SYSCOM (buscando `ML-<order_id>`) antes de asignar folio manual o usar el botón de reintento del panel.
5. **Pruebas MariaDB 10.5.29:** En esta máquina personal no hay instancia local de MariaDB configurada; las pruebas MariaDB (`*MariaDbTest.php`) se mantienen intactas y listas para correr en entorno con MariaDB 10.5.29.

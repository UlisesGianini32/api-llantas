# R4.3 / R4.3.1 — Recuperación Operativa Prioritaria de MRPOOLHMO

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama base de producción:** `deploy/autopartes-hmo-r6` (`d6d06c0`)
- **Rama de trabajo:** `fix/r4-3-operational-recovery`
- **Base R4.2 integrada:** `origin/feature/ops-queue-quarantine-r4-2` (`0df76d6`, `8f0d601`)
- **Entorno real de producción:**
  - **Ruta:** `/var/www/vhosts/mrpoolhmo.com/httpdocs`
  - **PHP CLI:** `/opt/plesk/php/8.4/bin/php`
  - **Base de datos:** `api_llantas`
  - **Worker Supervisor:** `laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00`

> **Principio operativo:** La recuperación se divide en **dos etapas independientes**. La **Etapa A** recupera el scheduler esencial (tokens, preguntas, reclamos, pedidos del día, etiquetas AMS, pedidos SYSCOM y heartbeat) **sin iniciar el worker y sin esperar la cuarentena** de los ~2.75 millones de jobs históricos. La **Etapa B** ejecuta la cuarentena selectiva R4.2 y el arranque controlado del worker.

---

## 1. Resumen de cambios (R4.3 + R4.3.1)

### A. Integración de cuarentena selectiva reversible (R4.2)
Se integraron mediante fast-forward limpio los 2 commits de `origin/feature/ops-queue-quarantine-r4-2` (`0df76d6`, `8f0d601`):
- `app/Console/Commands/OpsQueuesQuarantineCommand.php`
- `app/Services/System/QueueRecovery/QueueQuarantineService.php`
- `app/Services/System/QueueRecovery/QueueQuarantinePolicy.php`
- `app/Services/System/QueueRecovery/QueueQuarantineManifest.php`
- `tests/Feature/OpsQueuesQuarantineTest.php` (+ volumen y MariaDB)

### B. Suspensión reversible del inventario automático interno por ventas ML
Reutilizando `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false` (`config('inventory.meli_order_reservations.automatic')`):
- `app/Jobs/ReconcileInventoryMeliOrderReservationsJob.php`: corto-circuito inmediato al inicio de `handle()` para que jobs históricos (incluyendo pre-R3) no muten inventario ni disparen `SyncInventoryMeliStockLinkJob`.
- `app/Services/InventoryMeliOrderReconciliationCoordinator.php`: guardia en `recoverUnconfirmedOutboxDispatches()` y `recoverStuckReconciliations()` para impedir nuevos encolados.
- `app/Services/StockService.php`: bloquea descuentos automáticos en `products`, `llantas` y `producto_compuestos` para ventas ML secundarias.
- `app/Services/MeliSharedStockOrderService.php`: omite reconciliación de stock compartido y envío de `PushMeliSharedStockGroupJob`.
- `app/Console/Commands/InventoryMeliFulfillShippedOrdersCommand.php`: bloquea fulfillment automático de reservas (mantiene `--dry-run` y cumplimiento manual puntual con `--force --order=<ORDER_ID>`).

**Intactos durante la suspensión:** recepción/actualización de ventas ML, movimientos manuales de almacén (`InventoryMovement`), ajustes manuales de stock ML, rentabilidad/comisiones, pedidos SYSCOM, etiquetas AMS, preguntas, mensajes y reclamos.

### C. Separación entre inventario interno y stock/precios SYSCOM (`syscom:sync-stock-fast`)
- `syscom:sync-stock-fast` (`App\Console\Commands\SyscomSyncStockFastCommand`) consulta únicamente la API de SYSCOM por lotes de hasta 300 IDs, actualiza `syscom_products`/`syscom_meli_queue` y alinea publicaciones SYSCOM en Mercado Libre cuando detecta cambios. **No toca** `inventory_movements`, `inventory_reservations`, `ReconcileInventoryMeliOrderReservationsJob` ni `StockService`.
- Por lo tanto, puede reactivarse de forma **totalmente independiente** del inventario interno mediante `SCHEDULER_RUN_SYSCOM_STOCK_FAST=true` (manteniendo `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false`, `SCHEDULER_RUN_STOCK_SYNC=false` y `SCHEDULER_RUN_FULL_STOCK_SYNC=false`).
- **Recomendación operativa:** iniciar Etapa A con `SCHEDULER_RUN_SYSCOM_STOCK_FAST=false` (default de modo recuperación) durante los primeros 30 minutos para validar RAM y estabilidad, y luego habilitar `SCHEDULER_RUN_SYSCOM_STOCK_FAST=true` si se requiere mantener stock/precios de publicaciones SYSCOM actualizados cada hora sin reactivar inventario interno.

### D. Modo de recuperación del scheduler + exclusión global entre tareas pesadas
- `config/scheduler.php`, `app/Support/SchedulerGlobalLock.php`, `routes/console.php`:
  - Con `SCHEDULER_OPERATIONAL_RECOVERY_MODE=true` solo se programan las 8 tareas esenciales (`meli:refresh-token`, `meli:sync-questions --pages=4`, `meli:sync-claims --status=opened --days=0`, `meli:sync-orders --all-accounts --today`, `syscom:sync-orders-from-ml --max=50`, `syscom:cancel-orders-from-ml --max=50`, `ams:refresh-ready-to-print --max=300`, `system:heartbeat`).
  - `SCHEDULER_ALLOW_BACKGROUND_PROCESSES=false` desactiva `runInBackground()`.
  - `SCHEDULER_GLOBAL_SERIALIZATION_LOCK=true` (default en modo recuperación) aplica `SchedulerGlobalLock` (`scheduler:r43:heavy-task-lock`, TTL 300s) a todas las tareas pesadas para evitar que invocaciones consecutivas de cron (`schedule:run` cada minuto) ejecuten simultáneamente **distintos** comandos pesados en 1.6 GiB de RAM. `system:heartbeat` queda fuera del lock para que el monitoreo nunca se detenga.

### E. Protección estricta de pedidos SYSCOM (R4.3 + R4.3.1)
- `config/syscom.php`, `app/Services/SyscomOrderFromMeliService.php`, `app/Console/Commands/SyscomSyncOrdersFromMeliCommand.php`, `app/Http/Controllers/SyscomOrdersController.php`:
  - **Filtro temporal estricto:** `SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER` + `SYSCOM_ORDERS_FROM_MELI_MAX_AGE_HOURS=72`, ordenando por `id DESC`.
  - **Sin fallback silencioso de usuario:** si una orden no tiene `meli_account_id` o su `MeliAccount` no tiene `user` asociado, se omite explícitamente con advertencia en lugar de usar un usuario arbitrario de la BD (salvo `--user_id=` explícito).
  - **Rechazo estricto de `orden_compra` / `ML-*` como folio:** `extractFolioFromSyscomResponse()` ya **no** lee `orden_compra` y rechaza cualquier valor `ML-*` o igual a `orden_compra`. Si SYSCOM responde 2xx solo con `orden_compra`, 5xx o timeout/error de red, se marca `AMBIGUOUS_MANUAL_VERIFY:` y se bloquean reintentos automáticos hasta verificación remota manual.

---

## 2. Configuraciones necesarias en `.env` (producción)

Archivo: `/var/www/vhosts/mrpoolhmo.com/httpdocs/.env` (sin exponer credenciales):

```dotenv
# 1. Suspensión temporal del inventario automático interno
INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false
INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC_AFTER=

# 2. Seguridad de precios programados Beauty (requisito R4.2)
MELI_BEAUTY_SCHEDULED_PRICES_ENABLED=false
MELI_BEAUTY_PROMOTIONAL_PRICES_ENABLED=false
MELI_BEAUTY_SCHEDULED_PRICES_SCHEDULER_ENABLED=false

# 3. Modo de recuperación operativa del scheduler (R4.3 / R4.3.1)
SCHEDULER_OPERATIONAL_RECOVERY_MODE=true
SCHEDULER_ALLOW_BACKGROUND_PROCESSES=false
SCHEDULER_GLOBAL_SERIALIZATION_LOCK=true
SCHEDULER_GLOBAL_LOCK_TTL_SECONDS=300
SCHEDULER_SYSCOM_ORDERS_MAX=50
# Opcional tras validar Etapa A estable (independiente del inventario interno):
# SCHEDULER_RUN_SYSCOM_STOCK_FAST=true

# 4. Protección de pedidos SYSCOM (ajustar fecha de corte al momento exacto de activar Etapa A)
SYSCOM_ORDERS_FROM_MELI_ENABLED=true
SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER=2026-11-28T23:30:00-07:00
SYSCOM_ORDERS_FROM_MELI_MAX_AGE_HOURS=72
SYSCOM_ORDERS_FROM_MELI_REQUIRE_ACCOUNT=true
SYSCOM_ORDERS_FROM_MELI_ACCOUNT_IDS=

# 5. Cola database consistente con timeouts de worker (Etapa B)
DB_QUEUE_RETRY_AFTER=7300
```

### Verificación obligatoria para ventas posteriores al corte ya atendidas manualmente en SYSCOM
Antes de reactivar `schedule:run` en Etapa A:
1. Ejecutar `--dry-run` para listar exactamente qué órdenes pagadas entrarían en la ventana de `SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER`:
   ```bash
   /opt/plesk/php/8.4/bin/php /var/www/vhosts/mrpoolhmo.com/httpdocs/artisan syscom:sync-orders-from-ml --dry-run --max=50
   ```
2. Para **cada orden listada**, verificar en el portal web de SYSCOM (Pedidos / Carrito) buscando por orden de compra `ML-<order_id>` o por SKU + fecha si ya fue capturada manualmente.
3. Si alguna orden ya tiene pedido manual en SYSCOM:
   - Registrar su folio real desde el panel de pedidos SYSCOM (o fijar `syscom_order_folio` + `syscom_order_synced_at` para ese `order_id`), **o**
   - Ajustar `SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER` a una marca de tiempo estrictamente posterior al último pedido ya atendido manualmente y volver a ejecutar `config:clear && config:cache` + `--dry-run`.
4. Confirmar que `--dry-run` solo muestre órdenes genuinamente pendientes de crear en SYSCOM antes de descomentar `schedule:run`.

---

## 3. ETAPA A — Despliegue y recuperación del scheduler esencial (SIN worker y SIN esperar cuarentena)

```bash
cd /var/www/vhosts/mrpoolhmo.com/httpdocs

# 1. Confirmar que el worker y el cron siguen detenidos
sudo supervisorctl status laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00
sudo crontab -l | grep schedule:run

# 2. Actualizar código (tras fusionar el PR a deploy/autopartes-hmo-r6)
git status -sb
git fetch origin --prune
git pull --ff-only origin deploy/autopartes-hmo-r6

# 3. Dependencias (no hay migraciones nuevas en R4.3/R4.3.1)
/opt/plesk/php/8.4/bin/php $(which composer) install --no-dev --optimize-autoloader --no-interaction

# 4. Aplicar variables de la Sección 2 en .env y recargar caché de configuración
/opt/plesk/php/8.4/bin/php artisan config:clear
/opt/plesk/php/8.4/bin/php artisan config:cache

# 5. Verificar que schedule:list muestre SOLO las 8 tareas esenciales
/opt/plesk/php/8.4/bin/php artisan schedule:list

# 6. Verificar órdenes SYSCOM elegibles sin realizar llamadas remotas
/opt/plesk/php/8.4/bin/php artisan syscom:sync-orders-from-ml --dry-run --max=50

# 7. Prueba manual controlada de comandos esenciales antes de habilitar cron
/opt/plesk/php/8.4/bin/php artisan meli:refresh-token
/opt/plesk/php/8.4/bin/php artisan meli:sync-questions --pages=4
/opt/plesk/php/8.4/bin/php artisan meli:sync-orders --all-accounts --today
/opt/plesk/php/8.4/bin/php artisan ams:refresh-ready-to-print --max=300
/opt/plesk/php/8.4/bin/php artisan system:heartbeat

# 8. Verificar que NO se crearon nuevos jobs de reconciliación en api_llantas.jobs
# (solo lectura en MariaDB: SELECT queue, COUNT(*) FROM api_llantas.jobs GROUP BY queue;)

# 9. Descomentar la línea de schedule:run en crontab de root (el worker SIGUE detenido)
#    * * * * * cd /var/www/vhosts/mrpoolhmo.com/httpdocs && /opt/plesk/php/8.4/bin/php artisan schedule:run >> /dev/null 2>&1

# 10. Monitorear 15-30 min: RAM libre, logs y crecimiento de cola
free -m
tail -n 100 storage/logs/laravel.log
```

*(Opcional tras 30 min estables de Etapa A: activar `SCHEDULER_RUN_SYSCOM_STOCK_FAST=true` + `config:clear && config:cache` para reanudar stock/precios SYSCOM cada hora sin tocar inventario interno).*

---

## 4. ETAPA B — Cuarentena selectiva R4.2 y arranque controlado del worker

> **Prerrequisitos obligatorios:**
> - `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false` y `MELI_BEAUTY_SCHEDULED_PRICES_SCHEDULER_ENABLED=false`
> - Worker `laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00` detenido (`STOPPED`)
> - `df -h /var/www/vhosts/mrpoolhmo.com/httpdocs/storage` con >= 3 GB libres

### B.1. Cuarentena selectiva de `ReconcileInventoryMeliOrderReservationsJob`
Todas las opciones coinciden exactamente con `App\Console\Commands\OpsQueuesQuarantineCommand` y el sentinel JSON con `App\Services\System\QueueRecovery\QueueWorkerDetector::assertMaintenanceGateActive()`:

```bash
cd /var/www/vhosts/mrpoolhmo.com/httpdocs

# 0. Verificar espacio en disco y obtener cota superior histórica en api_llantas.jobs
df -h /var/www/vhosts/mrpoolhmo.com/httpdocs/storage
# En MariaDB (solo lectura):
# SELECT MAX(id) AS max_id, COUNT(*) AS total FROM api_llantas.jobs WHERE queue = 'meli';

export HIST_END_ID=<MAX_ID_OBSERVADO>
export INCIDENT_ID="INC-20261128-R43"
export QDIR="/var/www/vhosts/mrpoolhmo.com/httpdocs/storage/app/queue-recovery/${INCIDENT_ID}"
mkdir -p "${QDIR}" && chmod 700 "${QDIR}"

# 1. DRY-RUN (solo lectura) — genera manifiesto NDJSON y muestra manifest_sha256
/opt/plesk/php/8.4/bin/php artisan ops:queues-quarantine \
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

# 2. Crear sentinel JSON de ventana de mantenimiento (esquema exacto de QueueWorkerDetector)
cat <<EOF > "${QDIR}/maintenance-window.json"
{
  "window_id": "${INCIDENT_ID}-W1",
  "incident_id": "${INCIDENT_ID}",
  "expires_at": "$(date -u -d '+4 hours' +%Y-%m-%dT%H:%M:%SZ)",
  "workers_halted_confirmed": true,
  "approved_by": "ops"
}
EOF
chmod 600 "${QDIR}/maintenance-window.json"

# 3. APPLY por lotes (sustituir <MANIFEST_SHA256> con el valor impreso en el paso 1)
/opt/plesk/php/8.4/bin/php artisan ops:queues-quarantine \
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

# 4. Si se detiene por --max-runtime o señal, reanudar agregando --resume al comando anterior
```

### B.2. Arranque controlado del worker (solo al terminar B.1)
1. Inspeccionar en `api_llantas.jobs` las clases remanentes en `queue IN ('default', 'meli')`. Si existen jobs antiguos de `ProcessMeliBeautyScheduledPriceJob`, aplicar el mismo flujo R4.2 con `--job="App\Jobs\ProcessMeliBeautyScheduledPriceJob"` y `--target-queue=quarantine_beauty_20261127`.
2. Verificar la configuración de Supervisor para `laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00` (1 proceso, memoria acotada, timeout < retry_after):
   ```ini
   command=/opt/plesk/php/8.4/bin/php /var/www/vhosts/mrpoolhmo.com/httpdocs/artisan queue:work database --queue=default,meli --sleep=3 --tries=3 --timeout=120 --memory=256 --max-jobs=500 --max-time=3600
   numprocs=1
   stopwaitsecs=130
   ```
3. Iniciar el worker y monitorear 30 minutos:
   ```bash
   sudo supervisorctl start laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00
   sudo supervisorctl status laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00
   free -m
   tail -n 100 /var/www/vhosts/mrpoolhmo.com/httpdocs/storage/logs/laravel.log
   ```

---

## 5. Resultados de pruebas y estado de MariaDB local

- **PHPUnit (PHP 8.4.26 / SQLite `:memory:`, mocks HTTP sin compras reales):**
  - `tests/Feature/R43OperationalRecoveryTest.php`: **12 / 12 OK** (incluye rechazo de `orden_compra` como folio, no-fallback de usuario SYSCOM, `SchedulerGlobalLock` entre tareas distintas y habilitación independiente de `syscom:sync-stock-fast`).
  - `tests/Feature/OpsQueuesQuarantineTest.php`: **11 / 11 OK**
  - `tests/Feature/InventoryMeliOrderReservationAutomationTest.php`: **12 / 12 OK**
  - `tests/Feature/InventoryMeliFulfillShippedOrdersCommandTest.php`: **2 / 2 OK**
  - `tests/Feature/SyscomOrdersTest.php`: **6 / 6 OK**
  - `tests/Feature/InventoryMeliOrderReservationR33HardeningTest.php`: **7 / 7 OK**
  - `tests/Feature/InventoryMeliOrderReservationR3IdempotencyTest.php`: **25 / 25 OK**
  - **Total:** **75 pruebas, 0 fallos, 0 errores**.
- **MariaDB local:** En esta computadora personal el puerto `3306` responde localmente, pero **no** están configuradas las variables opt-in `R4_MARIADB_TEST_HOST` / `R2_MARIADB_TEST_HOST` ni la base de pruebas dedicada `r4_2_quarantine_test` (puerto `3309` cerrado). Siguiendo las restricciones, no se alteró la instancia local en `3306` ni se montó infraestructura adicional; `OpsQueuesQuarantineMariaDbTest.php` queda listo para ejecutarse donde exista MariaDB 10.5.29 de pruebas.

---

## 6. Procedimiento de reversión y reactivación futura

- **Reversión inmediata:** detener `laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00` (`sudo supervisorctl stop ...`) y/o comentar `schedule:run` en crontab.
- **Reversión de cuarentena (solo si fuera necesario):** ejecutar `ops:queues-quarantine --restore` con el mismo `--manifest`, `--expected-manifest-sha256`, `--audit-log`, `--maintenance-window`, `--maintenance-lock-file` y `--confirm`.
- **Reactivación futura del inventario automático (al terminar el inventario físico):**
  1. Configurar `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC_AFTER=<ISO-8601-CON-ZONA>` e `INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=true`.
  2. Ejecutar `/opt/plesk/php/8.4/bin/php artisan config:clear && /opt/plesk/php/8.4/bin/php artisan config:cache`.
  3. Reactivar gradualmente los toggles `SCHEDULER_RUN_*` o pasar `SCHEDULER_OPERATIONAL_RECOVERY_MODE=false`.

---

## 7. Riesgos pendientes

1. **Jobs remanentes (~13,780) en `api_llantas.jobs`:** auditar su distribución por clase antes de iniciar `laravel-worker-mrpoolhmo:laravel-worker-mrpoolhmo_00` en Etapa B.
2. **Ventas manuales recientes en SYSCOM:** realizar obligatoriamente el `--dry-run` y la verificación en portal SYSCOM antes de activar `schedule:run` en Etapa A.
3. **Espacio en disco en Etapa B:** monitorear `df -h` durante la cuarentena de 2.75M filas (~1.2–1.8 GB de artefactos NDJSON + undo logs de MariaDB).
4. **Órdenes marcadas `AMBIGUOUS_MANUAL_VERIFY:`:** requieren verificación manual en portal SYSCOM por `ML-<order_id>` antes de reintentar o asignar folio.
5. **Pruebas MariaDB 10.5.29:** pendientes de correr en un entorno con `R4_MARIADB_TEST_HOST` configurado.

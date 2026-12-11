# FASE 6A — Preparación del despliegue controlado de Autopartes Mercado Libre

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Pull Request (abierto, SIN merge, SIN auto-merge):** https://github.com/UlisesGianini32/api-llantas/pull/25
- **Rama origen:** `feature/autopartes-hmo-meli`
- **Rama destino productiva:** `deploy/autopartes-hmo-r6` (`d3cbfa1cad30c438590341f56a614af9fbdb46e8`)
- **SHA de código validado en CI MariaDB 10.5.29:** `b9a8e0732fb459594ab0380998234fd13eea0c37`
- **GitHub Actions Run aprobado:** `48677725683` (Job `149620080922`) — https://github.com/UlisesGianini32/api-llantas/actions/runs/48677725683
- **PHP efectivo en CI:** `8.4.28` (`composer check-platform-reqs` aprobado)
- **MariaDB efectiva en CI:** `10.5.29-MariaDB-ubu2004`
- **Presupuesto adicional:** `$0.00 USD`
- **Estado:** Preparado para revisión y autorización. **NO se realizó merge, despliegue, migraciones productivas, cambios de permisos ni publicaciones reales.**

---

## 1. Comparativa contra `deploy/autopartes-hmo-r6` y verificación de aislamiento

- **Base remota actual:** `d3cbfa1cad30c438590341f56a614af9fbdb46e8` (**0 commits detrás**, **0 conflictos**).
- **Migraciones nuevas (exclusivas de conexión `autopartes`):** `000007` a `000012` (todas aditivas; validadas en MariaDB 10.5.29 tanto en esquema vacío como en actualización desde `000006`).
- **Archivos compartidos modificados (7 archivos acotados):**
  - `app/Jobs/ProcessMeliOrderNotification.php` (hook mínimo protegido por 4 feature flags y `try/catch`; cero impacto en SYSCOM/llantas/belleza).
  - `app/Services/Autopartes/AutopartesLoginRedirector.php`
  - `app/Services/Autopartes/BranchCatalogAccess.php`
  - `config/autopartes.php`
  - `resources/js/lib/autopartesCapabilities.js`
  - `routes/autopartes.php`
  - `tests/Unit/autopartesLayoutNavigation.test.js`
- **Ausencia confirmada de cambios** en SYSCOM, llantas, belleza, rentabilidad, `FormulaEngine`, `price_rules` y las 21 columnas inmutables del Excel.

---

## 2. Correcciones puntuales realizadas en Fase 6A (Sección 3)

| Punto | Corrección implementada | Archivo(s) |
|---|---|---|
| **3.1 — Protección global vs preparación local** | Se agregó `AUTOPARTES_MELI_ALLOW_LOCAL_PREP_WHEN_EXTERNAL_BLOCKED` (`false` por defecto) y se separó `isLocalPreparationEnabled()` de `isExternalChannelAllowed()` en `AutomotiveMeliCatalogService` y `AutopartesLoginRedirector`. Permite habilitar exclusivamente panel local, ChatGPT Bridge, edición de borradores, candidatos locales de fotos y vista previa local **manteniendo `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true`**, lo cual sigue bloqueando toda consulta/escritura externa, Groq real, cargas ML, publicación y pedidos externos. | `config/autopartes.php`, `app/Services/Autopartes/Meli/AutomotiveMeliCatalogService.php`, `app/Services/Autopartes/AutopartesLoginRedirector.php` |
| **3.2 — Unificación de variables** | `stock_sync_allow_remote_increase` lee `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE` con alias retrocompatible `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_INCREASE` (ambas `false` por defecto). | `config/autopartes.php` |
| **3.3 & 3.4 — Stock sync y reducción de cupos** | `stock_sync_enabled` y `active_quota_reduction_enabled` permanecen en `false` por defecto. Se eliminó el bypass por mensaje de mock (`No matching fake`) en `reduceActivePublicationQuotaSafely()`; ante cualquier fallo o incertidumbre en la conciliación remota, se conservan siempre las reservas. | `config/autopartes.php`, `app/Services/Autopartes/Meli/AutomotiveMeliReservationService.php` |
| **3.5 — Prueba POS real en MariaDB** | Se agregó `test_03b_real_pos_sale_service_and_meli_allocation_on_last_unit` en `AutopartesMeliMariaDbConcurrencyTest`, enfrentando en procesos PHP independientes sobre MariaDB 10.5.29 al servicio real `AutomotivePosSaleService::confirmSale()` contra `AutomotiveMeliReservationService::allocateChannelQuota()` sobre la última unidad física (`quantity=1`). | `tests/Feature/AutopartesMeliMariaDbConcurrencyTest.php` |
| **3.6 — Panel operativo de pedidos y aislamiento** | Se creó `resources/js/Components/Autopartes/MeliOrdersPanel.jsx` integrado en `Meli/Index.jsx` para operar despachos físicos, devoluciones parciales (`return_receipt_key`) y recuperación de fallos desde UI (deshabilitado mientras `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=false`). Se endureció `MeliOrderOperationsController` para aislar fallos por sucursal y cuenta autorizada. | `resources/js/Components/Autopartes/MeliOrdersPanel.jsx`, `resources/js/Pages/Autopartes/Meli/Index.jsx`, `app/Http/Controllers/Autopartes/MeliOrderOperationsController.php` |

---

## 3. Resultados de pruebas verificados (Run `48677725683`)

- **MariaDB 10.5.29 — Regresión efectiva (`AutopartesMeliMariaDbRegressionTest`):** **1 aprobada, 0 fallos, 0 omitidas**.
- **MariaDB 10.5.29 — Concurrencia multiproceso real (`AutopartesMeliMariaDbConcurrencyTest`):** **12 aprobadas (incluyendo POS real `AutomotivePosSaleService::confirmSale()` vs ML), 0 fallos, 0 omitidas**.
- **SQLite dual aislado — Regresión funcional (Fases 1–5 + navegación + escáner):** **42 aprobadas (764 assertions), 0 fallos**.
- **Pruebas JS (`node --test`):** **17 aprobadas, 0 fallos**.
- **Compilación Vite (`npm run build`):** **exitosa (`935` módulos)**.

---

## 4. Configuración exacta de feature flags para el lanzamiento inicial local

Verificada 1 a 1 contra `config/autopartes.php`. Mantiene `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true` para proteger el resto de canales externos mientras Ulises prepara el catálogo localmente:

```dotenv
# Mantener protección global externa activa
AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true

# Habilitar exclusivamente preparación comercial local
AUTOPARTES_MELI_ENABLED=true
AUTOPARTES_MELI_ALLOW_LOCAL_PREP_WHEN_EXTERNAL_BLOCKED=true
AUTOPARTES_MELI_CHATGPT_BRIDGE_ENABLED=true
AUTOPARTES_MELI_MEDIA_MANAGER_ENABLED=true
AUTOPARTES_MELI_PUBLISH_PREVIEW_ENABLED=true

# Mantener ESTRICTAMENTE DESHABILITADO todo lo externo / escrituras / publicación / stock / pedidos
AUTOPARTES_MELI_AI_ENABLED=false
AUTOPARTES_MELI_AI_KILL_SWITCH=true
AUTOPARTES_MELI_CATEGORIES_ENABLED=false
AUTOPARTES_MELI_MEDIA_EXTERNAL_FETCH_ENABLED=false
AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED=false
AUTOPARTES_MELI_PUBLISH_VALIDATE_ENABLED=false
AUTOPARTES_MELI_WRITES_ENABLED=false
AUTOPARTES_MELI_PUBLISH_ENABLED=false
AUTOPARTES_MELI_BULK_PUBLISH_ENABLED=false
AUTOPARTES_MELI_STOCK_SYNC_ENABLED=false
AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE=false
AUTOPARTES_MELI_STOCK_SYNC_ALLOW_INCREASE=false
AUTOPARTES_MELI_ACTIVE_QUOTA_REDUCTION_ENABLED=false
AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=false
```

---

## 5. Comandos para Plesk (`/var/www/vhosts/mrpoolhmo.com/httpdocs`) — NO ejecutados

### A. Preflight de solo lectura (cero escrituras, sin imprimir secretos)

```bash
cd /var/www/vhosts/mrpoolhmo.com/httpdocs
git branch --show-current
git rev-parse HEAD
git status -s
df -h /var/www/vhosts/mrpoolhmo.com/httpdocs /tmp
free -h
php -v
composer --version
node -v && npm -v
php artisan queue:monitor autopartes_database:autopartes || true
php artisan schedule:list | head -n 30
php artisan tinker --execute='
  $info = App\Support\AutopartesConnectionGuard::assertDedicatedConnectionSafe();
  echo json_encode([
    "driver" => $info["driver"],
    "host" => $info["host"],
    "port" => $info["port"],
    "database" => $info["database"],
    "username" => $info["username"],
    "version" => DB::connection("autopartes")->selectOne("SELECT VERSION() AS v")->v ?? null,
  ], JSON_PRETTY_PRINT) . PHP_EOL;
'
php artisan migrate:status --database=autopartes --path=database/migrations/autopartes
```

### B. Respaldos previos obligatorios (ejecutar solo tras verificar espacio suficiente en `df -h`)

```bash
export BACKUP_DIR="/var/www/vhosts/mrpoolhmo.com/private/backups/autopartes_f6a_$(date +%Y%m%d_%H%M%S)"
mkdir -p "$BACKUP_DIR"
cd /var/www/vhosts/mrpoolhmo.com/httpdocs

# 1. Registrar SHA productivo anterior y manifest de archivos modificados localmente
git rev-parse HEAD > "$BACKUP_DIR/previous_prod_sha.txt"
git status --porcelain > "$BACKUP_DIR/previous_git_status.txt"
cp config/autopartes.php "$BACKUP_DIR/autopartes.config.php.bak"

# 2. Respaldo lógico de la base dedicada de autopartes (leyendo credenciales desde .env sin imprimirlas)
php -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $c = config("database.connections.autopartes");
  $out = getenv("BACKUP_DIR") . "/autopartes_db.sql.gz";
  $cmd = sprintf(
    "MYSQL_PWD=%s mysqldump --single-transaction --routines --triggers -h %s -P %s -u %s %s | gzip > %s",
    escapeshellarg($c["password"]),
    escapeshellarg($c["host"]),
    escapeshellarg((string)$c["port"]),
    escapeshellarg($c["username"]),
    escapeshellarg($c["database"]),
    escapeshellarg($out)
  );
  passthru($cmd, $rc);
  exit($rc);
'
ls -lh "$BACKUP_DIR"
```

### C. Despliegue controlado posterior mediante GitHub (NO ejecutar hasta aprobar merge)

> **Prohibido** usar `git reset --hard`, `git clean -fd` o reiniciar colas indiscriminadamente.

```bash
cd /var/www/vhosts/mrpoolhmo.com/httpdocs
git fetch origin deploy/autopartes-hmo-r6
# Verificar que el commit objetivo coincide exactamente con el SHA aprobado tras merge del PR #25:
git log --oneline HEAD..origin/deploy/autopartes-hmo-r6

# Fast-forward seguro preservando cualquier archivo local no rastreado:
git merge --ff-only origin/deploy/autopartes-hmo-r6

# Ejecutar composer install SOLO si cambió composer.lock (en este PR NO cambió composer.lock):
# composer install --no-dev --optimize-autoloader --no-interaction

# Migraciones aditivas dedicadas 000007..000012 (exclusivamente sobre conexión autopartes):
php artisan migrate --database=autopartes --path=database/migrations/autopartes --force

# Compilar frontend con el usuario propietario del vhost:
npm ci --prefer-offline && npm run build

# Regenerar únicamente cachés necesarias:
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan config:cache
php artisan route:cache

# Verificación HTTP básica:
curl -sS -o /dev/null -w "HTTP %{http_code}\n" https://mrpoolhmo.com/
```

---

## 6. Comandos idempotentes propuestos de permisos mínimos (NO ejecutados)

Permisos verificados en `App\Services\Autopartes\BranchCatalogAccess`. Se conceden **únicamente** los permisos de preparación comercial local (SIN `MELI_PUBLISH`, `MELI_PUBLISH_BULK`, `MELI_QUOTA_MANAGE`, `MELI_PUBLICATIONS_MANAGE` ni `MELI_RECONCILE`):

```bash
# 1. Identificar membresías activas de sucursal HMO (solo lectura)
php artisan tinker --execute='
  $hmo = App\Models\AutomotiveBranch::where("code", "HMO")->firstOrFail();
  App\Models\AutomotiveBranchMembership::where("branch_id", $hmo->id)->where("is_active", true)->get()
    ->each(fn($m) => echo "membership_id={$m->id} user_id={$m->user_id}\n");
'

# 2. Conceder permisos mínimos de preparación comercial a un USER_ID específico (idempotente; reemplazar TARGET_USER_ID)
php artisan tinker --execute='
  $userId = TARGET_USER_ID;
  $hmo = App\Models\AutomotiveBranch::where("code", "HMO")->firstOrFail();
  $membership = App\Models\AutomotiveBranchMembership::where("branch_id", $hmo->id)
    ->where("user_id", $userId)->where("is_active", true)->firstOrFail();
  $caps = [
    App\Services\Autopartes\BranchCatalogAccess::MELI_VIEW,
    App\Services\Autopartes\BranchCatalogAccess::MELI_EDIT,
    App\Services\Autopartes\BranchCatalogAccess::MELI_MEDIA_VIEW,
    App\Services\Autopartes\BranchCatalogAccess::MELI_MEDIA_MANAGE,
    App\Services\Autopartes\BranchCatalogAccess::MELI_PREVIEW,
  ];
  foreach ($caps as $cap) {
    App\Models\AutomotiveBranchCapability::firstOrCreate([
      "branch_user_id" => $membership->id,
      "capability" => $cap,
    ]);
  }
  echo "OK: permisos mínimos de preparación local concedidos a user_id={$userId}\n";
'
```

---

## 7. Primera prueba comercial tras autorización (sin reservas ni publicaciones aún)

1. Abrir `/autopartes/HMO/mercado-libre` y seleccionar cuenta ML autorizada.
2. Filtrar existencias disponibles y seleccionar `PH5536` (candidato principal, 62 físicas), `PH5526` (18 físicas) y `R-836` (28 físicas).
3. Exportar mediante **ChatGPT Bridge v2.0** desde el panel (genera `batch_token` e `automotive_part_id` reales del entorno; sin costos internos ni credenciales).
4. Investigar fichas con ChatGPT Plus (`$0.00 USD`), importar resultados y revisar campo por campo en la vista de diferencias.
5. **Requisito para la futura primera publicación real (1 sola unidad de `PH5536`):** verificar previamente identidad/marca, condición física, categoría MLM, atributos obligatorios, fotografías autorizadas, peso/dimensiones, precio canal ML aprobado, cuenta seleccionada, stock disponible, procesamiento efectivo de pedidos y mecanismo de pausa/recuperación.

---

## 8. Plan de rollback no destructivo y emergencia

### Caso A — Rollback del lanzamiento local (0 publicaciones activas)
1. En `.env`, establecer `AUTOPARTES_MELI_ENABLED=false` y `AUTOPARTES_MELI_ALLOW_LOCAL_PREP_WHEN_EXTERNAL_BLOCKED=false`.
2. Ejecutar `php artisan config:clear && php artisan config:cache`.
3. Conservar todas las tablas `000007`..`000012` y borradores creados (**nunca ejecutar `migrate:rollback` destructivo**).

### Caso B — Emergencia futura (cuando existan publicaciones activas)
1. Bloquear nuevas exposiciones: `AUTOPARTES_MELI_PUBLISH_ENABLED=false`, `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED=false`, `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE=false`.
2. **Mantener activos** `AUTOPARTES_MELI_WRITES_ENABLED=true` (solo para pausar) y `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=true` mientras existan publicaciones activas o ventas pendientes de sincronizar.
3. Confirmar pausa remota (`status=paused`) en todas las publicaciones activas y conciliar fallos/pedidos pendientes (`php artisan autopartes:meli-recover-orders`).
4. Conservar reservas y auditoría hasta cerrar toda discrepancia; solo al llegar a 0 compromisos pendientes apagar `AUTOPARTES_MELI_WRITES_ENABLED=false` y `AUTOPARTES_MELI_ENABLED=false`.

---

## 9. Bloqueos pendientes

1. Revisión independiente y aprobación humana del **PR #25** (`https://github.com/UlisesGianini32/api-llantas/pull/25`).
2. Ejecución autorizada del preflight de solo lectura (Sección 5.A) y respaldos (Sección 5.B) en Plesk.
3. Autorización explícita posterior para ejecutar el merge, despliegue local (Etapa 1) y concesión de permisos mínimos al usuario HMO.

# FASE 6A — Preparación del despliegue controlado de Autopartes Mercado Libre (Cierre PR #25)

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Pull Request (abierto, SIN merge, SIN auto-merge):** https://github.com/UlisesGianini32/api-llantas/pull/25
- **Rama origen:** `feature/autopartes-hmo-meli`
- **Rama destino productiva:** `deploy/autopartes-hmo-r6` (`d3cbfa1cad30c438590341f56a614af9fbdb46e8`)
- **Presupuesto adicional:** `$0.00 USD`
- **Estado:** Listo para revisión final y autorización de merge/lanzamiento local. **NO se realizó merge, despliegue, migraciones productivas, cambios de permisos ni publicaciones reales.**

---

## 1. Comparativa contra `deploy/autopartes-hmo-r6` y aislamiento

- **Base remota actual:** `d3cbfa1cad30c438590341f56a614af9fbdb46e8` (**0 commits detrás**, **0 conflictos**).
- **Migraciones nuevas (exclusivas de conexión `autopartes`):** `000007` a `000012` (todas aditivas; validadas en MariaDB 10.5.29 en esquema vacío y en actualización aditiva desde `000006`).
- **Ausencia confirmada de cambios** en SYSCOM, llantas, belleza, rentabilidad, `FormulaEngine`, `price_rules` y las 21 columnas inmutables del Excel.

---

## 2. Correcciones de cierre PR #25 (P1-01 a P1-04)

| Punto | Corrección aplicada |
|---|---|
| **P1-01 — Permisos ChatGPT Bridge y aprobaciones independientes** | Se incorporó `BranchCatalogAccess::MELI_AI_RUN` (`automotive.meli.ai.run`) al conjunto mínimo de preparación local para habilitar el botón y endpoint `Exportar a ChatGPT`, manteniendo **Groq deshabilitado** (`AUTOPARTES_MELI_AI_ENABLED=false`, `AUTOPARTES_MELI_AI_KILL_SWITCH=true`). Se documentan por separado los permisos independientes de aprobación comercial/precio de canal (`MELI_APPROVE`) y aprobación de fotografías (`MELI_MEDIA_APPROVE`), sin concederlos automáticamente ni conceder publicación/cupos/despacho. |
| **P1-02 — Bloqueo efectivo de consultas externas (incluyendo GET)** | Con `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true`, `AutomotiveMeliMediaService::searchCandidatesForPart()` omite `queryMeliCatalogProducts()` y entrega únicamente candidatos locales, referencias y enlaces de búsqueda asistida. Se aplicó bloqueo explícito antes de cualquier HTTP externo en `AutomotiveMeliCategoryGateway::categorizePart()`, `AutomotiveMeliMediaService::uploadToMercadoLibre()`, `MeliAiController::enrichBatch()/categorizeBatch()`, `AutomotiveMeliPublishService::publishSingle()/reconcilePublication()` y `AutomotiveMeliStockSyncService::syncBatch()`. Verificado con prueba `test_p1_01_and_p1_02_local_prep_and_chatgpt_bridge_work_with_zero_external_http` usando `Http::preventStrayRequests()` y `Http::assertNothingSent()`. |
| **P1-03 — Respaldo verificable y privado** | Procedimiento endurecido con `set -euo pipefail`, `umask 077`, directorio privado fuera de `httpdocs` (`chmod 700`), verificación previa de espacio en disco, archivo temporal de credenciales `chmod 600` con `trap` de limpieza (cero credenciales en argumentos/logs/consola), verificación `PIPESTATUS` de `mysqldump`/`mariadb-dump` y `gzip`, validación no vacía (`-s`), `gzip -t`, `sha256sum`, respaldo privado de `.env` (`chmod 600`) y respaldo completo de `git diff` + archivos no rastreados legítimos. |
| **P1-04 — Despliegue fijado al SHA autorizado** | El script recibe explícitamente `AUTHORIZED_SHA`, valida coincidencia exacta contra `origin/deploy/autopartes-hmo-r6` (aborta ante cualquier diferencia), comprueba `git merge-base --is-ancestor HEAD "$AUTHORIZED_SHA"`, detecta conflictos con cambios locales sin descartarlos, ejecuta `git merge --ff-only "$AUTHORIZED_SHA"`, verifica que todas las banderas externas sigan en `false` antes de activar, usa el binario PHP 8.4 y el usuario propietario del vhost verificados en preflight y ejecuta migraciones exclusivamente con `--database=autopartes`. |

---

## 3. Configuración exacta de feature flags para el lanzamiento inicial local

Verificada 1 a 1 contra `config/autopartes.php`. Mantiene `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true` (cero consultas o escrituras externas, incluso GET):

```dotenv
# Mantener protección global externa activa (bloquea GET/POST/PUT externos)
AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true

# Habilitar exclusivamente preparación comercial local
AUTOPARTES_MELI_ENABLED=true
AUTOPARTES_MELI_ALLOW_LOCAL_PREP_WHEN_EXTERNAL_BLOCKED=true
AUTOPARTES_MELI_CHATGPT_BRIDGE_ENABLED=true
AUTOPARTES_MELI_MEDIA_MANAGER_ENABLED=true
AUTOPARTES_MELI_PUBLISH_PREVIEW_ENABLED=true

# Mantener ESTRICTAMENTE DESHABILITADO todo lo externo / Groq / ML / publicación / stock / pedidos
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

## 4. Comandos propuestos para Plesk (`/var/www/vhosts/mrpoolhmo.com/httpdocs`) — NO ejecutados

### A. Preflight definitivo de solo lectura (cero escrituras, sin imprimir secretos)

```bash
set -euo pipefail
cd /var/www/vhosts/mrpoolhmo.com/httpdocs

echo "=== VHOST OWNER & BINARIES ==="
stat -c '%U:%G' /var/www/vhosts/mrpoolhmo.com/httpdocs
PHP_BIN="$(command -v /opt/plesk/php/8.4/bin/php || command -v php8.4 || command -v php)"
echo "PHP_BIN=$PHP_BIN"
"$PHP_BIN" -v
composer --version
node -v && npm -v

echo "=== GIT STATUS ==="
git branch --show-current
git rev-parse HEAD
git status -s

echo "=== RESOURCES ==="
df -h /var/www/vhosts/mrpoolhmo.com /tmp
free -h

echo "=== QUEUES & SCHEDULER ==="
"$PHP_BIN" artisan queue:monitor autopartes_database:autopartes || true
"$PHP_BIN" artisan schedule:list | head -n 30

echo "=== AUTOPARTES DEDICATED DB & MIGRATIONS ==="
"$PHP_BIN" artisan tinker --execute='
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
"$PHP_BIN" artisan migrate:status --database=autopartes --path=database/migrations/autopartes
```

### B. Respaldo verificable y privado (P1-03 — NO ejecutar hasta autorizar)

```bash
#!/usr/bin/env bash
set -euo pipefail
umask 077

APP_DIR="/var/www/vhosts/mrpoolhmo.com/httpdocs"
PHP_BIN="${PHP_BIN:-$(command -v /opt/plesk/php/8.4/bin/php || command -v php8.4 || command -v php)}"
DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump)"
BACKUP_ROOT="/var/www/vhosts/mrpoolhmo.com/private/backups"
BACKUP_DIR="${BACKUP_ROOT}/autopartes_f6a_$(date +%Y%m%d_%H%M%S)"

# 1. Verificar espacio libre mínimo (al menos 1 GB disponible)
AVAIL_KB="$(df -Pk /var/www/vhosts/mrpoolhmo.com | awk 'NR==2 {print $4}')"
if [ "${AVAIL_KB}" -lt 1048576 ]; then
  echo "ERROR: Espacio insuficiente en disco (${AVAIL_KB} KB disponibles; mínimo requerido 1048576 KB)." >&2
  exit 1
fi

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_ROOT}" "${BACKUP_DIR}"
cd "${APP_DIR}"

# 2. Preservar SHA productivo, cambios locales legítimos y .env en privado
git rev-parse HEAD > "${BACKUP_DIR}/previous_prod_sha.txt"
git status --porcelain > "${BACKUP_DIR}/previous_git_status.txt"
git diff > "${BACKUP_DIR}/local_tracked_changes.patch"
git ls-files --others --exclude-standard -z | xargs -0 -r tar -czf "${BACKUP_DIR}/local_untracked_files.tar.gz"
install -m 600 "${APP_DIR}/.env" "${BACKUP_DIR}/dot_env.bak"
install -m 600 "${APP_DIR}/config/autopartes.php" "${BACKUP_DIR}/autopartes.config.php.bak"

# 3. Respaldo de BD dedicada sin exponer credenciales en argumentos de proceso ni consola
DEFAULTS_FILE="$(mktemp "${BACKUP_DIR}/.my_cnf_XXXXXX")"
chmod 600 "${DEFAULTS_FILE}"
trap 'rm -f "${DEFAULTS_FILE}"' EXIT

"$PHP_BIN" -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $c = config("database.connections.autopartes");
  $ini = "[client]\n"
    . "host=" . $c["host"] . "\n"
    . "port=" . $c["port"] . "\n"
    . "user=" . $c["username"] . "\n"
    . "password=\"" . addcslashes((string) $c["password"], "\\\"") . "\"\n";
  file_put_contents($argv[1], $ini);
  echo $c["database"];
' "${DEFAULTS_FILE}" > "${BACKUP_DIR}/autopartes_db_name.txt"

AUTO_DB="$(cat "${BACKUP_DIR}/autopartes_db_name.txt")"
DUMP_OUT="${BACKUP_DIR}/autopartes_db.sql.gz"

"${DUMP_BIN}" --defaults-extra-file="${DEFAULTS_FILE}" \
  --single-transaction --routines --triggers "${AUTO_DB}" \
  | gzip -c > "${DUMP_OUT}"
PIPE_RC=("${PIPESTATUS[@]}")
if [ "${PIPE_RC[0]}" -ne 0 ] || [ "${PIPE_RC[1]}" -ne 0 ]; then
  echo "ERROR: Falló el respaldo (${DUMP_BIN} rc=${PIPE_RC[0]}, gzip rc=${PIPE_RC[1]})." >&2
  exit 1
fi

# 4. Verificar integridad: archivo no vacío, gzip -t y SHA-256
test -s "${DUMP_OUT}"
gzip -t "${DUMP_OUT}"
(cd "${BACKUP_DIR}" && sha256sum autopartes_db.sql.gz dot_env.bak previous_prod_sha.txt local_tracked_changes.patch > SHA256SUMS.txt)
chmod 600 "${DUMP_OUT}" "${BACKUP_DIR}/SHA256SUMS.txt"
echo "RESPALDO VERIFICADO OK EN: ${BACKUP_DIR}"
```

### C. Despliegue controlado fijado al SHA exacto autorizado (P1-04 — NO ejecutar hasta aprobar merge)

> Reemplazar `<AUTHORIZED_MERGE_SHA>` y `<VHOST_USER>` con el SHA exacto del merge aprobado del PR #25 y el usuario propietario verificado en el preflight. **Prohibido** usar `git reset --hard` o `git clean`.

```bash
#!/usr/bin/env bash
set -euo pipefail

APP_DIR="/var/www/vhosts/mrpoolhmo.com/httpdocs"
AUTHORIZED_SHA="<AUTHORIZED_MERGE_SHA>"
VHOST_USER="<VHOST_USER>"
PHP_BIN="/opt/plesk/php/8.4/bin/php"

if [ "$(id -un)" != "${VHOST_USER}" ]; then
  echo "ERROR: Ejecutar exclusivamente como usuario propietario del vhost (${VHOST_USER})." >&2
  exit 1
fi
test -x "${PHP_BIN}"

cd "${APP_DIR}"
git fetch origin deploy/autopartes-hmo-r6

REMOTE_SHA="$(git rev-parse origin/deploy/autopartes-hmo-r6)"
if [ "${REMOTE_SHA}" != "${AUTHORIZED_SHA}" ]; then
  echo "ERROR: origin/deploy/autopartes-hmo-r6 (${REMOTE_SHA}) no coincide con AUTHORIZED_SHA (${AUTHORIZED_SHA}). Abortando." >&2
  exit 1
fi

if ! git merge-base --is-ancestor HEAD "${AUTHORIZED_SHA}"; then
  echo "ERROR: HEAD actual no es ancestro de ${AUTHORIZED_SHA}. Abortando para no perder commits locales." >&2
  exit 1
fi

# Detectar cambios locales rastreados que puedan colisionar (nunca descartarlos)
CHANGED_LOCAL="$(git diff --name-only)"
if [ -n "${CHANGED_LOCAL}" ]; then
  INCOMING="$(git diff --name-only HEAD "${AUTHORIZED_SHA}")"
  OVERLAP="$(comm -12 <(printf '%s\n' "${CHANGED_LOCAL}" | sort) <(printf '%s\n' "${INCOMING}" | sort) || true)"
  if [ -n "${OVERLAP}" ]; then
    echo "ERROR: Cambios locales colisionan con archivos entrantes:" >&2
    echo "${OVERLAP}" >&2
    exit 1
  fi
fi

# Verificar que las banderas externas estén en false ANTES de activar el código nuevo
"${PHP_BIN}" artisan tinker --execute='
  $mustBeFalse = [
    "autopartes.meli.ai_enabled",
    "autopartes.meli.categories_enabled",
    "autopartes.meli.media_external_fetch_enabled",
    "autopartes.meli.media_upload_enabled",
    "autopartes.meli.meli_writes_enabled",
    "autopartes.meli.publish_enabled",
    "autopartes.meli.bulk_publish_enabled",
    "autopartes.meli.stock_sync_enabled",
    "autopartes.meli.orders_processing_enabled",
  ];
  foreach ($mustBeFalse as $k) {
    if ((bool) config($k, false)) {
      fwrite(STDERR, "ERROR: La bandera externa {$k} debe ser false antes de desplegar.\n");
      exit(1);
    }
  }
  echo "EXTERNAL_FLAGS_SAFE_OK\n";
'

# Fast-forward fijado al SHA exacto autorizado
git merge --ff-only "${AUTHORIZED_SHA}"

# Migraciones aditivas exclusivamente sobre la conexión dedicada autopartes
"${PHP_BIN}" artisan migrate --database=autopartes --path=database/migrations/autopartes --force

# Compilar frontend con el usuario propietario del vhost
npm ci --prefer-offline && npm run build

# Regenerar únicamente cachés necesarias
"${PHP_BIN}" artisan config:clear
"${PHP_BIN}" artisan route:clear
"${PHP_BIN}" artisan view:clear
"${PHP_BIN}" artisan config:cache
"${PHP_BIN}" artisan route:cache

curl -sS -o /dev/null -w "HTTP %{http_code}\n" https://mrpoolhmo.com/
```

---

## 5. Permisos mínimos corregidos para preparación comercial local (P1-01 — NO ejecutados)

### A. Permisos mínimos obligatorios para preparación local y ChatGPT Bridge (sin Groq)
Incluye `MELI_AI_RUN` (requerido por `MeliAiController::exportChatGpt` y el botón `Exportar a ChatGPT` del panel), mientras `AUTOPARTES_MELI_AI_ENABLED=false` y `AUTOPARTES_MELI_AI_KILL_SWITCH=true` impiden cualquier uso de Groq:

- `automotive.meli.view` (`BranchCatalogAccess::MELI_VIEW`)
- `automotive.meli.edit` (`BranchCatalogAccess::MELI_EDIT`)
- `automotive.meli.ai.run` (`BranchCatalogAccess::MELI_AI_RUN`)
- `automotive.meli.media.view` (`BranchCatalogAccess::MELI_MEDIA_VIEW`)
- `automotive.meli.media.manage` (`BranchCatalogAccess::MELI_MEDIA_MANAGE`)
- `automotive.meli.preview` (`BranchCatalogAccess::MELI_PREVIEW`)

### B. Permisos independientes de aprobación (NO incluidos en el conjunto mínimo; conceder solo a quien tenga autoridad de aprobación)
- `automotive.meli.approve` (`BranchCatalogAccess::MELI_APPROVE`) — aprobación comercial de ficha y precio de canal ML.
- `automotive.meli.media.approve` (`BranchCatalogAccess::MELI_MEDIA_APPROVE`) — aprobación de derechos/identidad de fotografías.

### C. Permisos expresamente EXCLUIDOS en el lanzamiento local
- `MELI_MEDIA_UPLOAD`, `MELI_VALIDATE`, `MELI_PUBLISH`, `MELI_PUBLISH_BULK`, `MELI_PAUSE`, `MELI_PUBLICATIONS_MANAGE`, `MELI_RECONCILE`, `MELI_QUOTA_MANAGE`.

```bash
# Comando idempotente propuesto (reemplazar TARGET_USER_ID; NO ejecutar todavía)
/opt/plesk/php/8.4/bin/php artisan tinker --execute='
  $userId = TARGET_USER_ID;
  $hmo = App\Models\AutomotiveBranch::where("code", "HMO")->firstOrFail();
  $membership = App\Models\AutomotiveBranchMembership::where("branch_id", $hmo->id)
    ->where("user_id", $userId)->where("is_active", true)->firstOrFail();
  $caps = [
    App\Services\Autopartes\BranchCatalogAccess::MELI_VIEW,
    App\Services\Autopartes\BranchCatalogAccess::MELI_EDIT,
    App\Services\Autopartes\BranchCatalogAccess::MELI_AI_RUN,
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
  echo "OK: permisos mínimos de preparación local (incluyendo ChatGPT Bridge) concedidos a user_id={$userId}\n";
'
```

---

## 6. Plan de rollback no destructivo y emergencia

- **Lanzamiento local (0 publicaciones activas):** establecer `AUTOPARTES_MELI_ENABLED=false` y `AUTOPARTES_MELI_ALLOW_LOCAL_PREP_WHEN_EXTERNAL_BLOCKED=false` en `.env`, ejecutar `config:clear && config:cache`, conservar intactas las tablas `000007`..`000012` (nunca `migrate:rollback` destructivo).
- **Emergencia futura (con publicaciones activas):** bloquear primero nuevas publicaciones e incrementos (`AUTOPARTES_MELI_PUBLISH_ENABLED=false`, `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED=false`, `AUTOPARTES_MELI_STOCK_SYNC_ALLOW_REMOTE_INCREASE=false`), mantener `AUTOPARTES_MELI_WRITES_ENABLED=true` (solo para pausar) y `AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=true` hasta pausar remotamente y conciliar todos los compromisos pendientes.

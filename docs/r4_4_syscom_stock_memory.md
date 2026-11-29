# R4.4 — Optimización de memoria y recuperación de sincronización SYSCOM → Mercado Libre

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama base de producción:** `deploy/autopartes-hmo-r6` (`719de79d88f8bfe3b1b59dc55bc5ddc56d191521`)
- **Rama de trabajo:** `fix/r4-4-syscom-stock-memory`
- **Entorno real de producción (Plesk):**
  - **Ruta:** `/var/www/vhosts/mrpoolhmo.com/httpdocs`
  - **PHP CLI:** `/opt/plesk/php/8.4/bin/php` (límite **128 MiB**, sin subir `memory_limit`)
  - **Base de datos:** `api_llantas` (MariaDB)
  - **RAM del servidor:** 1.6 GiB | **Worker:** detenido | **Inventario automático interno:** suspendido (`INVENTORY_MELI_ORDER_RESERVATIONS_AUTOMATIC=false`)

---

## 1. Causa raíz confirmada

El agotamiento de memoria (`Allowed memory size of 268435456 bytes exhausted` en `Illuminate/Database/Connection.php:411`) ocurría por la combinación de tres fugas de memoria acumulativas:

1. **Carga completa en `SyscomSyncStockFastCommand::resolveProducts()`:** ejecutaba `SyscomMeliQueue::whereNotNull('mlm')->with('product')->get()`, cargando simultáneamente los ~4,828 registros de cola y los ~4,828 modelos `SyscomProduct` completos (incluyendo columnas JSON/texto grandes: `raw_list`, `raw_detail`, `descripcion`, `imagenes`, `categorias`, `existencia`). Además, durante el ciclo mutaba `$product->raw_detail = $item` sobre los modelos retenidos en `$products`, manteniendo todos los payloads en RAM hasta terminar la corrida y **sin liberarlos** antes de invocar la fase Mercado Libre.
2. **Segunda carga completa + `meli_publications.raw` en `MeliSyncService::syncSyscomPublications()`:** mientras `$products` seguía vivo en el stack del comando, `syncSyscomPublications()` volvía a ejecutar `SyscomMeliQueue::with('product')->get()` y acto seguido `MeliPublication::where('user_id', ...)->whereIn('mlm', $mlms)->get()` sobre los ~4,828 MLMs simultáneamente (trayendo la columna `raw` completa de cada publicación en `PDOStatement::fetchAll()`, línea 411 de `Connection.php`), superando incluso los 256 MiB.
3. **Omisión de recuperación tras fallo parcial:** cuando la fase ML fallaba tras actualizar `syscom_products`, la siguiente ejecución veía `changed === 0` y omitía Mercado Libre sin detectar cambios locales pendientes.

---

## 2. Cambios realizados

### A. `app/Console/Commands/SyscomSyncStockFastCommand.php`
- **Streaming real por lotes desde BD (`chunkById`):** reemplaza `resolveProducts()->get()` por una consulta `SyscomProduct::query()->select([...])` con `whereExists` sobre `syscom_meli_queues`:
  - Deduplicación garantizada en SQL (1 consulta a SYSCOM por producto aunque tenga múltiples publicaciones/cuentas).
  - Proyección mínima de 8 columnas (`id`, `syscom_producto_id`, `modelo`, `stock_hermosillo`, `total_existencia`, `precio_lista`, `precio_especial`, `precio_descuento`), sin cargar `raw_list`, `raw_detail` ni `descripcion`.
  - Actualización directa por `DB::table('syscom_products')->where('id', ...)->update(...)` y liberación inmediata de cada payload (`unset` + `gc_collect_cycles()`).
  - Preserva lotes de hasta 300 IDs, reglas de stock Hermosillo y conservación de stock/precios previos cuando la API omite un producto.
- **Estado durable de recuperación sin migraciones ni jobs de cola (R4.4 + R4.4.1):**
  - La actualización de `syscom_products` y el marcado de pendientes en `syscom_meli_queues` (`last_stock_synced_at = null` ante cambio de stock, `last_price_synced_at = null` ante cambio de precio) ocurren **atómicamente en `DB::transaction()`** sobre **todas las cuentas** que comparten ese producto (incluso si se usa `--user_id`).
  - Los productos sin cambios actualizan `syscom_products.last_synced_at` sin limpiar timestamps de `syscom_meli_queues`, evitando barridos completos innecesarios cada hora.
  - La detección de pendientes evalúa `last_stock_synced_at IS NULL OR last_price_synced_at IS NULL`.
  - Si alguna publicación falla durante `--sync-ml-only` o `--force-sync-ml`, ambos timestamps se limpian explícitamente para que quede pendiente en la siguiente corrida.
  - Extracción de precios con fallback bajo demanda a `raw_list` únicamente cuando algún campo de precio viene en `0` tanto en la API como en la columna local, preservando paridad exacta con `SyscomPrecioExtractor`.
  - Contabilización explícita de omitidas (`omitidas_sin_usuario`, `omitidas_sin_producto`, `omitidas_precio_invalido`): si existen fallidas u omitidas no procesables, el comando advierte **recuperación incompleta** y devuelve código de error.
- **Nuevas opciones CLI explícitas de recuperación:**
  - `--sync-ml-only`: omite la API de SYSCOM y reconcilia directamente las publicaciones SYSCOM en Mercado Libre.
  - `--force-sync-ml`: fuerza la fase ML completa tras SYSCOM aunque `changed === 0`.
  - `--force-put`: ignora el skip no-op basado en `meli_publications.raw` y envía `PUT` autoritativo a Mercado Libre (recomendado cuando se sospeche que el snapshot local esté desactualizado).
  - `--ml-chunk=100`: tamaño de lote de publicaciones en fase ML (`1..250`).

### B. `app/Services/MeliSyncService.php`
- **`countPendingSyscomPublications(?int $userId = null): int`:** cuenta publicaciones pendientes en SQL sin cargar modelos.
- **`syncSyscomPublicationsOnly(?int $userId = null, int $chunkSize = 100, bool $onlyPending = false): array`:** compatible con llamadas sin argumentos; procesa por `user_id` distinto y en lotes de `chunkById($chunkSize)` (default `100`):
  - Carga únicamente columnas necesarias de `syscom_meli_queues`, `syscom_products` (fallback puntual de `raw_list`/`raw_detail` solo si las 3 columnas numéricas de precio están en 0) y `meli_publications` del lote actual (`≤ 100` filas).
  - Preserva cuenta vendedora (`runWithMeliUser`), reglas de precio (auto, manual, `par`/`juego4`), pausado por falta de stock Hermosillo, reactivación y protección contra PUTs innecesarios (`rowMatchesPublication`).
  - Marca `last_stock_synced_at` y `last_price_synced_at` **únicamente** para los MLMs confirmados (HTTP 200 o no-op confirmado); los que fallan quedan pendientes para reintento automático en la próxima corrida.
- **`applyItemUpdatesConcurrent()`:** procesa en sublotes acotados de máximo 100 filas y devuelve estadísticas detalladas (`confirmed_mlms`, `skipped_noop`, `updated`, `failed`).

### C. Scheduler y aislamiento
- Sin cambios en `routes/console.php` ni en `config/scheduler.php`: se conserva `SCHEDULER_RUN_SYSCOM_STOCK_FAST`, la ejecución horaria al minuto 5, el lock global y `flock`.
- No se generan jobs en `jobs`, no se toca el worker, no se reactiva el inventario automático interno y no se tocan publicaciones ajenas a SYSCOM.

---

## 3. Consumo de memoria antes y después

| Escenario | Límite PHP | Resultado | Pico de memoria |
| --- | --- | --- | --- |
| **Antes (producción, 4,828 productos)** | `128M` / `256M` | **Fatal OOM** en `Connection.php:411` | **> 256 MiB** (abortado) |
| **Después (prueba sintética, 5,000 productos + 5,000 publicaciones con JSON representativos, SQLite `:memory:` en el mismo proceso PHP)** | **`128M`** | **OK (5,000 procesados, 200 PUTs ML)** | **82.00 MiB** total (incluye PHPUnit + ~35–40 MiB de SQLite `:memory:`; en MariaDB el heap PHP estimado es **~40–50 MiB**) |

---

## 4. Resultados de pruebas

Ejecutadas estrictamente con `php -d memory_limit=128M` (PHP 8.4.26 / PHPUnit 11.5.46, 100% mocks sin llamadas externas ni compras reales):

| Suite | Resultado | Detalle |
| --- | --- | --- |
| `tests/Feature/R44SyscomStockMemoryTest.php` | **4 / 4 OK** | Deduplicación multi-publicación/multi-cuenta, pausado/reactivación/manual, conservación ante omitidos, no mutación de ajenos/inventario/cola, recuperación tras fallo parcial HTTP 500 con `changed=0`, `--sync-ml-only`, y dataset sintético de **5,000 productos dentro de `128M` (pico 82.00 MiB)** |
| `tests/Feature/MeliSyncStockOwnershipTest.php` | **5 / 5 OK** | Sin regresiones en `applyItemUpdatesConcurrent` ni ownership de stock |
| `tests/Feature/R43OperationalRecoveryTest.php` | **12 / 12 OK** | Sin regresiones en suspensión de inventario, scheduler ni SYSCOM |

**Total:** **21 / 21 pruebas OK (144 aserciones)** bajo `memory_limit=128M`.

---

## 5. Commit final y rama

- **Rama:** `fix/r4-4-syscom-stock-memory` (base `origin/deploy/autopartes-hmo-r6` @ `719de79`)
- **Commit final:** ver reporte de entrega tras `git push`.

---

## 6. Enlace para crear el PR

https://github.com/UlisesGianini32/api-llantas/compare/deploy/autopartes-hmo-r6...fix/r4-4-syscom-stock-memory

*(No fusionar sin autorización explícita).*

---

## 7. Comandos exactos de despliegue en Plesk (tras fusionar el PR)

```bash
cd /var/www/vhosts/mrpoolhmo.com/httpdocs

# 1. Verificar estado limpio y traer cambios de deploy/autopartes-hmo-r6
git status -sb
git fetch origin --prune
git pull --ff-only origin deploy/autopartes-hmo-r6

# 2. No hay migraciones nuevas; refrescar autoload y caché de configuración
/opt/plesk/php/8.4/bin/php $(which composer) dump-autoload --optimize --no-interaction
/opt/plesk/php/8.4/bin/php artisan config:clear
/opt/plesk/php/8.4/bin/php artisan config:cache
```

---

## 8. Comando para recuperar las publicaciones SYSCOM pendientes (incidencia actual de 712 productos)

Ejecutar con el límite estándar de **128 MiB** (sin subir `memory_limit`) y con el worker detenido:

```bash
cd /var/www/vhosts/mrpoolhmo.com/httpdocs

# 1. Reconciliar directamente las publicaciones SYSCOM ya actualizadas en BD sin re-consultar SYSCOM API
#    (usa el snapshot local meli_publications.raw para omitir publicaciones ya alineadas)
/opt/plesk/php/8.4/bin/php -d memory_limit=128M artisan syscom:sync-stock-fast --sync-ml-only --ml-chunk=100

# 1b. Si se sospecha que meli_publications.raw está desactualizado respecto a ML real
#     (por cambios manuales en ML o fallos previos), usar --force-put para enviar PUT autoritativo:
/opt/plesk/php/8.4/bin/php -d memory_limit=128M artisan syscom:sync-stock-fast --sync-ml-only --force-put --ml-chunk=100

# 2. (Opcional) Verificar una corrida completa normal con límite estricto de 128 MiB
/opt/plesk/php/8.4/bin/php -d memory_limit=128M artisan syscom:sync-stock-fast --chunk=150 --ml-chunk=100

# 3. Una vez validado, habilitar en .env si aún está apagado:
#    SCHEDULER_RUN_SYSCOM_STOCK_FAST=true
#    y recargar configuración:
/opt/plesk/php/8.4/bin/php artisan config:clear
/opt/plesk/php/8.4/bin/php artisan config:cache
```

---

## 9. Riesgos pendientes

1. **Límites de velocidad (429) de Mercado Libre al reconciliar los 712 productos iniciales:** si algún PUT recibe 429/5xx durante `--sync-ml-only`, quedará sin `last_stock_synced_at` actualizado y se reintentará automáticamente en la siguiente corrida horaria (o volviendo a correr `--sync-ml-only`).
2. **Consultas `PriceRule` por publicación en `SyscomProductPricingService::resolveRule()`:** el servicio de precios consulta `price_rules` por publicación; no afecta memoria (3 filas), pero en 4,828 publicaciones representa consultas rápidas de lectura a MariaDB.
3. **Tamaño de `meli_publications.raw`:** cada lote de `--ml-chunk=100` carga a lo sumo 100 filas de `meli_publications`; si en el futuro las publicaciones crecieran significativamente en tamaño JSON, puede reducirse a `--ml-chunk=50` sin cambiar código.

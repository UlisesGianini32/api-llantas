# FASE 1 — Implementación de protección escalonada de rentabilidad SYSCOM

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama base:** `origin/deploy/autopartes-hmo-r6` (`730cb7cdb8900664db3aef51577ee86bddcf0db0`)
- **Rama de implementación:** `feature/syscom-tiered-profit-protection`
- **Estado:** Implementado y validado con PHPUnit en PHP 8.4.24. **No fusionado, no desplegado, todos los feature flags desactivados por defecto (`false`).**

---

## 1. Archivos modificados y agregados

### Modificados (quirúrgicos, 100% retrocompatibles con flags en `false`)
- `config/syscom.php` — agrega el bloque `meli_profit_protection` con los 3 feature flags en `false`, umbral de envío gratis (`299`), TTL de cotizaciones, control de rate-limit/errores y rangos configurables de utilidad mínima.
- `app/Services/SyscomProductPricingService.php` — aplica `costo_total = costo * piezas` a los clamps de `par` y `juego4` únicamente cuando `SYSCOM_MELI_FIX_MULTI_PIECE_COST_FLOOR=true`; con el flag en `false`, el comportamiento es bit a bit idéntico al commit productivo `730cb7c`. No realiza llamadas HTTP a ML desde rutas operativas de stock.

### Nuevos
- `app/Services/Syscom/SyscomTieredProfitConfig.php` — lectura de feature flags y validación estricta de rangos contiguos (rechaza rangos no crecientes, utilidades negativas, JSON inválido o ausencia de tramo final abierto).
- `app/Services/Syscom/SyscomReadOnlyStateReader.php` — lector estrictamente de solo lectura para tabla `cache` vía `SELECT` directo (sin `Cache::get()`, evitando `DELETE` automático en `DatabaseStore`), validación de TC vigente (`syscom.tc.{kind}`) y lectura de regla fiscal verificada por `meli_account_id` (`historical_account_tax_rule` en caché o `meli_account_tax_profiles` activo).
- `app/Services/Syscom/SyscomMeliTariffQuoteService.php` — cotizador `GET`-only separado de la sincronización operativa: consulta `shipping_options/free` → `listing_prices` con `quantity=1`, exige moneda `MXN`, `listing_type_id` exacto, `billable_weight > 0` y correspondencia de escenario antes de marcar `VERIFIED`, maneja HTTP 403/429 con circuit breaker, nunca renueva tokens y nunca duplica cargos incluidos en `sale_fee_amount`.
- `app/Services/Syscom/SyscomTieredPriceResolver.php` — resolvedor financiero multi-iteración con redondeo hacia arriba al centavo (`ceil`), validación posterior al máximo `max(precio_fórmula, piso)` y bloqueo fail-closed (`BLOCKED_FREEZE_REDUCTION`) ante cualquier dato faltante, ambiguo, caducado o `UNVERIFIED`.
- `app/Services/Syscom/SyscomMeliPriceTransitionService.php` — transición conjunta `price` + `shipping.free_shipping` protegida por feature flags y lock de concurrencia por `(meli_account_id, mlm)`, respaldo individual previo inmutable, verificación `GET /items/{mlm}` posterior y rollback automático inmediato ante respuestas parciales o inconsistentes.
- `app/Console/Commands/SyscomSimulateTieredPricingCommand.php` — comando Artisan `syscom:simulate-tiered-pricing` 100% de solo lectura, en lotes `chunkById(50)` (apto para 128 MiB) con exportación atómica a CSV.
- `tests/Feature/SyscomTieredProfitProtectionTest.php` — suite integral de 10 pruebas cubriendo todos los escenarios obligatorios.

### Intactos (requisitos innegociables verificados)
- `FormulaEngine.php`, tabla `price_rules` (`llanta: costo * 1.50`, `par: (costo * 2) * 1.35`, `juego4: (costo * 4) * 1.30`), `SYSCOM_IVA_PCT`, tipo de cambio, precios manuales (`price_mode = 'manual'`), `routes/console.php` (cero tareas programadas nuevas) y workers.

---

## 2. Arquitectura implementada

1. **Separación de cotización y sincronización operativa:** `syscom:sync-stock-fast` y `MeliSyncService` no hacen llamadas remotas de cotización tarifaria por producto. La cotización (`SyscomMeliTariffQuoteService`) se ejecuta de forma independiente y cacheada con vigencia (`quote_ttl_minutes`).
2. **Solo lectura sin efectos secundarios:** `SyscomReadOnlyStateReader` y `syscom:simulate-tiered-pricing` operan con `SET SESSION TRANSACTION READ ONLY` en MariaDB/MySQL, nunca invocan `Cache::get()` ni `priceFor()`/`resolveRule()`, y nunca renuevan tokens OAuth.
3. **Fail-closed por defecto:** ante identidad ambigua (`1,122` cruces detectados en Fase 0), perfil fiscal faltante, TC caducado/fallback, cotización `UNVERIFIED`, HTTP 403/429, `billable_weight` inválido, estado no actualizable, moneda distinta de `MXN` o precio manual, el resolvedor bloquea cualquier reducción automática.

---

## 3. Feature flags (todos desactivados por defecto)

| Variable `.env` | Default | Efecto cuando está en `true` |
| :--- | :---: | :--- |
| `SYSCOM_MELI_TIERED_PROFIT_ENABLED` | `false` | Habilita la protección escalonada de rentabilidad y transiciones controladas. |
| `SYSCOM_MELI_FIX_MULTI_PIECE_COST_FLOOR` | `false` | Corrige el piso de `par` y `juego4` para evaluar `costo * piezas` sin alterar las fórmulas. |
| `SYSCOM_MELI_ALLOW_BUYER_SHIPPING_UNDER_THRESHOLD` | `false` | Habilita evaluación y transición con `free_shipping=false` por debajo de `\$299` únicamente cuando el escenario esté verificado. |

---

## 4. Configuración de rangos (utilidad neta mínima según costo total MXN con IVA)

Configurable en `config/syscom.php` (`meli_profit_protection.tiers`) o mediante `SYSCOM_MELI_PROFIT_TIERS_JSON` (sin hardcodear costos logísticos por costo del producto):

| Rango (`key`) | Costo total MXN con IVA | Utilidad neta mínima |
| :--- | :---: | :---: |
| `hasta_50` | `<= \$50.00` | `\$25.00` |
| `50_a_100` | `\$50.00 < costo <= \$100.00` | `\$35.00` |
| `100_a_250` | `\$100.00 < costo <= \$250.00` | `\$50.00` |
| `250_a_500` | `\$250.00 < costo <= \$500.00` | `\$70.00` |
| `500_a_1000` | `\$500.00 < costo <= \$1,000.00` | `\$85.00` |
| `mas_de_1000` | `> \$1,000.00` | `\$100.00` |

---

## 5. Comando Artisan de simulación (100% solo lectura)

```bash
/opt/plesk/php/8.4/bin/php -d memory_limit=128M artisan syscom:simulate-tiered-pricing \
  --account=<MELI_ACCOUNT_ID> \
  --range=100_a_250 \
  --limit=50 \
  --csv=/tmp/syscom_sim_f1.csv
```

Opciones soportadas:
- `--account=` (filtrar por `meli_account_id`)
- `--mlm=` (repetible, filtrar por uno o más MLM)
- `--range=` (`hasta_50|50_a_100|100_a_250|250_a_500|500_a_1000|mas_de_1000`)
- `--limit=` (`1..500`, default `50`)
- `--csv=` (exportación atómica `tmp -> rename`)
- `--live-quotes` (opcional, `GET`-only a `shipping_options/free` y `listing_prices` sin renovar tokens; sin esta opción opera exclusivamente sobre cotizaciones verificadas en caché con cero HTTP salientes).

---

## 6. Pruebas ejecutadas y resultados

Entorno: **PHP 8.4.24 / PHPUnit 11.5.46 / SQLite `:memory:`** (sin llamadas reales a Mercado Libre ni cambios en producción).

- `php -l` en los 9 archivos modificados/nuevos: **0 errores de sintaxis**.
- `tests/Feature/SyscomTieredProfitProtectionTest.php`: **10 / 10 PASS** (cubre las 3 fórmulas, precios manuales, flags desactivados, fronteras de costo, fronteras tarifarias y revalidación post-`max()`, `par`/`juego4` + `quantity=1`, cotizaciones incompletas HTTP 200, perfiles fiscales faltantes, TC caducado sin `DELETE`, identidad ambigua, HTTP 403/429 + circuit breaker, redondeo seguro, transición conjunta, rollback automático ante respuesta parcial, lock de concurrencia, memoria < 128 MiB y cero escrituras en simulación).
- `tests/Feature/R44SyscomStockMemoryTest.php` (regresión operativa + benchmark 5,000 productos < 128 MiB): **11 / 11 PASS**.
- **Total ejecutado:** `OK (21 tests, 149 assertions)` en `4.75s`, pico de memoria `66.00 MB`.

---

## 7. Riesgos pendientes

1. **Verificación real de costos logísticos bajo `\$299` con `free_shipping=false`:** los 10 escenarios candidatos de Fase 0 quedaron `UNVERIFIED` (`\$31.73`, `\$39.45`, `\$46.00`) porque `/shipping_options/free` cotiza envío gratis y requiere validación con piloto real de 1–2 publicaciones antes de activar `SYSCOM_MELI_ALLOW_BUYER_SHIPPING_UNDER_THRESHOLD=true`.
2. **1,122 cruces ambiguos en `meli_publications`:** permanecen excluidos automáticamente (fail-closed) hasta limpiar/deduplicar la relación `(user_id, mlm)`.
3. **Hallazgo registrado para *Rentabilidad y Comisiones* (fuera del alcance de esta PR):** en el Bloque C de Fase 0, el caso `SYSCOM-204118` mostró precio publicado `\$318.72`, importe recibido `\$199.69` y `precio_venta` en CSV `\$199.69` (posible confusión de `total_amount` / neto recibido vs precio bruto de venta en `meli_orders.raw`). Queda documentado para revisión posterior en el módulo de Rentabilidad y Comisiones; no se utilizó el Bloque C como evidencia de utilidad conciliada.

---

## 8. Plan de despliegue desactivado (cuando se apruebe el PR)

1. Revisar y aprobar el PR en GitHub hacia `deploy/autopartes-hmo-r6`.
2. Desplegar manteniendo los 3 feature flags en `false` en `.env` productivo (`php artisan config:clear && php artisan config:cache`).
3. Confirmar cero cambios de comportamiento en `syscom:sync-stock-fast` y ejecutar `syscom:simulate-tiered-pricing --limit=50` como usuario web (`mrpoolhmo.com_ht1jk7cwxsn`, `128M`) para validar en modo solo lectura.

---

## 9. Plan de piloto de 1–2 publicaciones

1. Seleccionar **1–2 publicaciones activas `UNIQUE`** de una cuenta con perfil fiscal verificado, stock Hermosillo > 0, `price_mode = 'auto'` y costo en rango `100_a_250` (sin cruces ambiguos).
2. Ejecutar `syscom:simulate-tiered-pricing --mlm=<MLM> --live-quotes` y verificar `VERIFIED` + utilidad neta estimada `>= \$50`.
3. Respaldar `{ original_price, original_free_shipping, original_shipping_mode, original_logistic_type }` y ejecutar una única transición controlada con `SyscomMeliPriceTransitionService::applyTransition()` verificando el estado real en `GET /items/{mlm}` y en el simulador web de ML.
4. Si Mercado Libre rechaza desactivar `free_shipping` o deja un estado inconsistente, el servicio ejecuta rollback automático inmediato. Monitorear durante 7 días las ventas reales antes de ampliar alcance.

---

## 10. Commit y Pull Request

- **Rama:** `feature/syscom-tiered-profit-protection`
- **Base:** `deploy/autopartes-hmo-r6`
- **Commit:** *(ver hash en la entrega del PR)*

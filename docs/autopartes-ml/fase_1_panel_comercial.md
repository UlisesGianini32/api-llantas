# FASE 1 — Panel Comercial de Autopartes Mercado Libre

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama base productiva:** `deploy/autopartes-hmo-r6` (`d3cbfa1cad30c438590341f56a614af9fbdb46e8`)
- **Rama Fase 0 publicada:** `docs/autopartes-ml-fase-0` (`1829cf9a50b7a3042954d7da82043fe3863f8b8c`)
  - Enlace directo: https://github.com/UlisesGianini32/api-llantas/blob/docs/autopartes-ml-fase-0/docs/autopartes-ml/fase_0_auditoria_y_arquitectura.md
- **Rama de implementación Fase 1:** `feature/autopartes-hmo-meli`
- **Presupuesto adicional:** `$0.00 USD` (sin proveedores de pago, sin llamadas externas, sin consumo de cuotas)

---

## 1. Resumen de Implementación

Se implementó el panel comercial aislado de **Autopartes Mercado Libre** dentro del módulo **Autopartes Hermosillo**, siguiendo la ergonomía y patrones operativos del módulo **SYSCOM Mercado Libre** (`resources/js/Pages/Syscom/Index.jsx`), manteniendo aislamiento total de base de datos (`autopartes`), permisos explícitos por sucursal, banderas de seguridad desactivadas por defecto y preservación estricta de las 21 columnas inmutables del Excel original.

---

## 2. Archivos Creados y Modificados

### Archivos creados
1. `database/migrations/autopartes/2026_12_08_000007_create_automotive_meli_drafts_table.php` — Migración aditiva en la conexión dedicada `autopartes` (protegida con `AutopartesConnectionGuard::assertSafeForSchemaChange`).
2. `app/Models/AutomotiveMeliDraft.php` — Modelo Eloquent sobre `AutopartesModel` con constantes de estado comercial, fotografías y publicación.
3. `app/Services/Autopartes/Ai/AutomotiveAiProvider.php` — Contrato común de proveedor de IA listo para Fase 2 (`Groq GPT-OSS-120B` / `20B` e importación semiautomática de ChatGPT Plus).
4. `app/Services/Autopartes/Meli/AutomotiveMeliCatalogService.php` — Servicio de consultas paginadas en servidor, KPIs sin N+1, consulta de existencias vía `AutomotiveStockService`, evaluación de precio vía `AutomotivePriceService`, cuentas ML accesibles vía `MeliAccountAccessService` y guardado transaccional de fichas comerciales.
5. `app/Http/Controllers/Autopartes/MeliController.php` — Controlador Inertia (`index`, `edit`, `update`) con validación estricta de feature flags, RBAC por sucursal y pertenencia de cuenta ML.
6. `resources/js/Pages/Autopartes/Meli/Index.jsx` — Panel comercial principal con KPIs, buscador, filtro por defecto de stock disponible vs catálogo completo, selector de cuenta ML, pestañas de estado, selección múltiple, tabla de 16 columnas, paginación del lado del servidor y acciones de fases futuras explícitamente deshabilitadas.
7. `resources/js/Pages/Autopartes/Meli/Edit.jsx` — Editor de ficha comercial con consulta de stock real y precio MXN (solo lectura), formulario editable para `automotive_meli_drafts`, acciones de Fases 2–3 deshabilitadas y vista de solo lectura de las 21 columnas del Excel original.
8. `tests/Feature/AutopartesMeliPhase1PanelTest.php` — Suite de pruebas de aislamiento, RBAC, feature flags, stock real, filtros, paginación y preservación de las 21 columnas del Excel.
9. `docs/autopartes-ml/fase_1_panel_comercial.md` — Este documento.

### Archivos modificados
1. `config/autopartes.php` — Configuración `autopartes.meli.*` con todas las banderas en `false` por defecto, proveedor principal `groq` (`openai/gpt-oss-120b`), `ai_allow_paid_providers=false` y códigos piloto (`PH5536`, `PH5526`, `R-836`).
2. `app/Services/Autopartes/BranchCatalogAccess.php` — Nuevas capacidades explícitas `automotive.meli.view` y `automotive.meli.edit`.
3. `app/Services/Autopartes/AutopartesLoginRedirector.php` — Rutas y estado `meli_panel_enabled` en el contexto de navegación de sucursal.
4. `routes/autopartes.php` — Rutas `autopartes.meli.index`, `autopartes.meli.edit` y `autopartes.meli.update`.
5. `resources/js/lib/autopartesCapabilities.js` — Capacidades `MELI_VIEW` / `MELI_EDIT` y entrada de menú `Mercado Libre` condicionada a `meli_panel_enabled` y permisos del usuario.
6. `tests/Unit/autopartesLayoutNavigation.test.js` — Caso de prueba unitario para visibilidad condicionada de `Mercado Libre` en el menú lateral.

### Módulos NO modificados (verificado)
- SYSCOM (`Syscom*`, `MeliPublish*`), llantas, belleza, `FormulaEngine`, `price_rules`, rentabilidad y pedidos: **0 modificaciones**.
- `automotive_catalog_rows.cells` (21 columnas originales del Excel): **100% inmutable**.

---

## 3. Componentes Reutilizados de SYSCOM y Autopartes

- **Patrones visuales y operativos de SYSCOM (`resources/js/Pages/Syscom/Index.jsx`):**
  - Tarjetas de KPIs superiores clicables como filtro rápido.
  - Barra de búsqueda + selector de cuenta Mercado Libre + pestañas de estado con contadores.
  - Tabla comercial densa con selección múltiple, barra de acciones en lote, estados por columna y paginación en servidor.
- **Componentes y servicios existentes de Autopartes reutilizados directamente:**
  - `AutopartesLayout` / `Pages/Autopartes/Layout.jsx` (`Pagination`, `card`, `field`, `button`, `secondaryButton`).
  - `AutomotiveStockService::stockSummaryForPartIds()` para existencias físicas, reservadas y disponibles (nunca `Qty` del Excel).
  - `AutomotivePriceService::evaluateSellability()` para lectura del precio MXN aprobado de sucursal.
  - `BranchCatalogAccess` para RBAC estricto por sucursal.
  - `MeliAccountAccessService` para listar únicamente cuentas ML autorizadas al usuario (sin exponer tokens).
  - `AutomotiveSourceSchema::HEADERS` para mostrar la referencia de 21 columnas del Excel.

---

## 4. Modelo de Datos (`automotive_meli_drafts`)

Ubicación: base de datos dedicada **`autopartes`** (sin FKs cross-DB hacia la base principal).

- **Trazabilidad:**
  - `automotive_part_id` (FK a `automotive_parts.id`, que enlaza con `source_row_id` en `automotive_catalog_rows`).
  - `branch_id` (FK a `automotive_branches.id`).
  - `meli_account_id` (referencia lógica nullable a `meli_accounts.id`).
  - `meli_account_scope` (`0` = ficha base de sucursal; `>0` = ficha específica de cuenta ML).
  - Índice único: `(automotive_part_id, branch_id, meli_account_scope)`.
- **Información comercial enriquecida:**
  - `commercial_title`, `commercial_brand`, `commercial_mpn`, `commercial_description`, `universal_code`.
  - `meli_category_id`, `meli_category_name`, `meli_category_path`.
  - `attributes_json`, `compatibilities_json`.
  - `primary_image_url`, `media_count`, `media_status` (`pending`, `ready`, `error`).
  - `commercial_status` (`draft`, `in_review`, `ready`, `blocked`).
  - `publish_status` (`not_published`, `queued`, `published`, `error`), `mlm_id`, `ml_permalink`, `last_error`, `last_error_at`, `updated_by`.
- **Índices:**
  - `(branch_id, meli_account_scope, commercial_status)`
  - `(branch_id, meli_account_scope, publish_status)`
  - `(branch_id, meli_account_scope, meli_category_id)`
  - `(mlm_id)`

---

## 5. Rutas

Bajo el grupo `auth` + `RequireAutopartesEnabled` y prefijo `/autopartes/{branch:code}`:

| Método | URI | Nombre | Acción |
| --- | --- | --- | --- |
| `GET` | `/autopartes/{branch:code}/mercado-libre` | `autopartes.meli.index` | `MeliController@index` |
| `GET` | `/autopartes/{branch:code}/mercado-libre/{part}/editar` | `autopartes.meli.edit` | `MeliController@edit` |
| `PUT` | `/autopartes/{branch:code}/mercado-libre/{part}` | `autopartes.meli.update` | `MeliController@update` |

---

## 6. Permisos (RBAC por Sucursal)

Registrados en `BranchCatalogAccess::ALL_CAPABILITIES` y `resources/js/lib/autopartesCapabilities.js`:

- `automotive.meli.view` — Consultar panel comercial y ficha de solo lectura.
- `automotive.meli.edit` — Crear y actualizar fichas comerciales locales en `automotive_meli_drafts`.

Verificados en backend (`MeliController`) y reflejados en frontend (`canEdit`, `capabilities`). **No se concedió ningún permiso en producción.**

---

## 7. Feature Flags

Definidos en `config/autopartes.php` (todos deshabilitados por defecto):

| Variable `.env` | Valor por defecto | Propósito |
| --- | --- | --- |
| `AUTOPARTES_MELI_ENABLED` | `false` | Habilita el panel comercial Fase 1 (también respeta `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true`). |
| `AUTOPARTES_MELI_AI_ENABLED` | `false` | Reservada para Fase 2 (Groq GPT-OSS-120B / 20B). |
| `AUTOPARTES_MELI_AI_PROVIDER` | `groq` | Proveedor automático principal gratuito. |
| `AUTOPARTES_MELI_AI_GROQ_MODEL` | `openai/gpt-oss-120b` | Modelo principal (alternativa `openai/gpt-oss-20b`). |
| `AUTOPARTES_MELI_CHATGPT_BRIDGE_ENABLED` | `false` | Reservada para Fase 2 (exportación/importación ChatGPT Plus). |
| `AUTOPARTES_MELI_MEDIA_ENABLED` | `false` | Reservada para Fase 2 (catálogo ML, cámara celular, portapapeles, URL autorizada). |
| `AUTOPARTES_MELI_PUBLISH_ENABLED` | `false` | Reservada para Fase 3 (publicación individual). |
| `AUTOPARTES_MELI_BULK_PUBLISH_ENABLED` | `false` | Reservada para Fase 3 (publicación masiva). |

---

## 8. Migraciones

- `database/migrations/autopartes/2026_12_08_000007_create_automotive_meli_drafts_table.php`
  - **No ejecutada en producción.** Validada en entorno aislado de pruebas con base dual (`sqlite` principal + `autopartes` dedicada).

---

## 9. Capturas de la Nueva Interfaz

No se generaron capturas en vivo en esta fase porque no se levantó ni modificó un servidor productivo ni se ejecutaron migraciones en producción. La interfaz completa (`Index.jsx` y `Edit.jsx`) fue compilada y validada mediante `vite build` y pruebas Inertia automatizadas.

---

## 10. Pruebas Ejecutadas y Resultados Reales

1. **PHPUnit (entorno dual aislado SQLite core + SQLite `autopartes`, `Http::fake()`):**
   - `tests/Feature/AutopartesMeliPhase1PanelTest.php` — **5 passed**
     - Feature flags (`AUTOPARTES_MELI_ENABLED=false` y `AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true` → 404).
     - RBAC por sucursal, solo lectura vs edición, aislamiento entre sucursales (`HMO` vs `OBR`) y validación de cuentas ML autorizadas (sin exponer tokens).
     - Existencias consultadas estrictamente desde `AutomotiveStockService` (ignorando `Qty=999` del Excel) y filtro por defecto `stock_scope=available` vs `stock_scope=all`.
     - KPIs, pestañas de estado (`categorized`, `pending_category`, `pending_media`, `pending_price`, `ready`, `published`, `error`), búsqueda y paginación en servidor.
     - Edición de ficha comercial en `automotive_meli_drafts` preservando byte a byte las 21 columnas en `automotive_catalog_rows.cells`, aislamiento de tablas y `Http::assertNothingSent()`.
   - `tests/Feature/AutopartesGlobalHamburgerNavigationTest.php` — **4 passed**
   - `tests/Feature/AutopartesMobileAndGunScanningTest.php` — **10 passed**
   - **Total PHPUnit:** **19 passed (445 assertions), 0 failed**.

2. **Pruebas unitarias Frontend (Node.js):**
   - `tests/Unit/autopartesLayoutNavigation.test.js` + `tests/Unit/autopartesReceptionModal.test.js`
   - **Total JS:** **15 passed, 0 failed**.

3. **Compilación Frontend:**
   - `npm.cmd run build` (Vite 6.4.1) — **exitosa sin errores**.

---

## 11. Bloqueos Pendientes (Alcance de Fases Posteriores)

- **Fase 2 (pendiente de autorización):**
  - Implementación del cliente `Groq` (`openai/gpt-oss-120b` / `openai/gpt-oss-20b`) bajo `AutomotiveAiProvider` con control de cuotas y corte automático.
  - Puente semiautomático de exportación de prompts e importación validada con diff para ChatGPT Plus.
  - Predictor oficial de categorías de Mercado Libre y gestor de fotografías (catálogo ML, fabricantes autorizados, captura móvil, portapapeles, URL autorizada).
- **Fase 3 (pendiente de autorización):**
  - Vista previa real de publicación, publicación individual/masiva controlada y sincronización de reservas de inventario.
- **Operación:**
  - Ejecución controlada de la migración en la base dedicada `autopartes` y asignación explícita de `automotive.meli.view` / `automotive.meli.edit` únicamente cuando se autorice el despliegue.

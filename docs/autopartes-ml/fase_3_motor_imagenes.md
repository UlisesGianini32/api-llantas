# FASE 3 — Motor Inteligente de Fotografías de Autopartes Mercado Libre ($0 USD)

- **Repositorio:** `UlisesGianini32/api-llantas`
- **Rama de trabajo:** `feature/autopartes-hmo-meli`
- **SHA base revisado (Fase 2):** `2178944a3e53f5ae11f0461a296b665b254ed4bb`
- **Rama productiva:** `deploy/autopartes-hmo-r6`
- **Presupuesto adicional:** `$0.00 USD` (sin proveedores de pago, sin almacenamiento permanente de originales en Plesk)

---

## 1. Correcciones de Revisión Independiente (PASO 3.0)

| Hallazgo | Estado | Implementación |
| --- | --- | --- |
| **P1-01** — Autorización de cuentas ML en propuestas | **Resuelto** | `AutomotiveAiProposalReviewService` revalida `MeliAccountAccessService::hasAccess()` contra `meli_account_scope`/`meli_account_id` y la consistencia propuesta ↔ borrador ↔ sucursal en cada revisión y refresco. Revocar acceso tras generar la propuesta bloquea con HTTP 403. |
| **P1-02** — Aplicación completa de información enriquecida | **Resuelto** | `APPLYABLE_FIELDS` ampliado a `verified_brand`, `verified_manufacturer`, `attributes_json`, `compatibilities_json`, `universal_code`, `ai_missing_info_json`, `ai_contradictions_json`. Distingue `documental`, `candidate_source`, `verified_evidence`, `human_approved` en `field_evidences_json`; rechaza marcar `verified_brand` con `candidate_source`; flujo auditado `resolveContradiction()` en `resolved_contradictions_json`. |
| **P1-03** — Elegibilidad comercial estricta | **Resuelto** | `AutomotiveMeliCommercialValidator` exige `verified_brand` (no solo candidata), `identity_status = verified`, `category_validated_at` vigente (TTL configurable), `attributes_consulted_at` presente y `missing_attributes_json` vacío, sin contradicciones, GTIN verificado si `gtin_required`, fotografías aprobadas, elegibilidad de `AutomotivePriceService`/`AutomotiveStockService` y cuenta ML autorizada. Sincronizado con `readyConditionSql()` y KPIs. |
| **P1-04** — Cuotas globales de Groq entre sucursales | **Resuelto** | Tabla estable `automotive_ai_quota_locks` por `quota_scope` (`ai_quota_scope_key`, nunca la API key) con `lockForUpdate()`, concurrencia global 1 entre sucursales, recuperación de runs abandonados (`ai_stale_run_timeout_seconds`), contabilización de cada intento HTTP incluyendo reintentos (`http_attempts`), reserva preventiva de tokens (`reserved_tokens`), límites por minuto y diarios de solicitudes y tokens, y pausa global temporal ante `Retry-After` / `x-ratelimit-*`. |
| **P1-05** — Conflictos de edición e idempotencia | **Resuelto** | No basta `confirm_stale_override=true`: exige regenerar diferencias (`POST .../refrescar`) y confirmar `reviewed_draft_version === $draft->draft_version` dentro de transacción `lockForUpdate()`. Protege campos aprobados y es idempotente al reenviar propuestas ya cerradas. |
| **P2-01** — MariaDB 10.5.29 aislada | **Bloqueo documentado** | Este equipo Windows no dispone de `mariadbd.exe`. Validación de migraciones `000007`, `000008` y `000009` + concurrencia sobre MariaDB 10.5.29 aislada permanece como requisito obligatorio previo al despliegue. |

---

## 2. Arquitectura Implementada y Fuentes Gratuitas

### Prioridad de fuentes ($0 USD)
1. **Prioridad A — Catálogo oficial Mercado Libre (`/products/search` solo GET):**
   - `AutomotiveMeliMediaService::searchCandidatesForPart()` comprueba coincidencia exacta por `PART_NUMBER`/`MPN` o `GTIN` verificado. Nunca asocia automáticamente solo por similitud de título (marca `identity_unconfirmed`).
2. **Prioridad B — Fabricantes y referencias autorizadas:**
   - Importación CSV/Excel/PIES (`importManufacturerReferencesCsv()`) con columnas `brand`, `mpn`, `url`, `source`, `authorization`, validando cada URL contra SSRF.
   - Reutiliza candidatos registrados mediante ChatGPT Bridge.
3. **Prioridad C — Búsqueda asistida gratuita:**
   - Botón `Buscar en Internet (asistido) ↗` que abre búsquedas por marca y MPN en nueva pestaña para regresar y pegar URL autorizada o fotografía. Claramente diferenciada de la búsqueda automática integrada; cero scraping de Google Images; Groq nunca simula acceso a Internet.

### Limitaciones reales de búsqueda
- No todos los números de parte de autopartes existen en el catálogo oficial de Mercado Libre México.
- Los fabricantes externos requieren inclusión explícita de su dominio en `AUTOPARTES_MELI_MEDIA_ALLOWED_HOSTS` y confirmación de derechos de uso (`authorization_status = authorized`) antes de descargar o aprobar.
- Para piezas sin ficha de fabricante ni catálogo ML, el flujo principal recomendado es la **captura rápida desde celular**.

---

## 3. Flujos de Captura Móvil, Portapapeles, Normalización y Carga a Mercado Libre

- **Flujo rápido móvil (PASO 3.3):** Modal `📷 Captura móvil` → escanear/escribir código de barras, SKU o MPN (`POST /mercado-libre/fotos/buscar-codigo`, solo lectura, **cero movimientos de inventario**) → abrir editor `#fotos` → seleccionar tipo de toma (`product`, `label`, `packaging`) → cámara trasera (`capture="environment"`) → normalización en navegador → vista previa → cargar a ML cuando esté autorizado.
- **Portapapeles, archivos y URLs (PASO 3.4):** Soporte `Ctrl+V` (`clipboard_paste`), arrastrar y soltar, selección múltiple, pegado de URL HTTPS autorizada, reordenamiento, foto principal (`is_primary`) y eliminación.
- **Normalización en navegador (PASO 3.5 — `resources/js/lib/autopartesImageNormalizer.js`):**
  - Canvas API con `createImageBitmap({ imageOrientation: 'from-image' })` para corregir EXIF, eliminar metadatos al exportar JPEG, lienzo blanco configurable (`1200×1200`, ~92% ocupación) **conservando estrictamente proporciones sin deformación**, detección de imágenes `< 500px` y hash SHA-256 en navegador para detectar duplicados.
- **Carga a Mercado Libre sin almacenamiento permanente en Plesk (PASO 3.6):**
  - Flujo `Navegador → Laravel (memoria / temporal efímero eliminado en finally) → POST https://api.mercadolibre.com/pictures/items/upload`.
  - Credenciales exclusivamente en backend (`MeliAccount.access_token`).
  - Persiste únicamente `picture_id`, `secure_url`, `source_url`, `sha256`, `width`, `height`, `size_bytes`, `mime_type`, `authorization_status`, `approval_status`, orden y auditoría (`audit_log_json`). No comparte `picture_id` entre cuentas ML.
  - Incluye `AutomotiveMeliMediaService::cleanupAbandonedTempFiles()` para limpieza de temporales abandonados.
  - Las fotos propias aún no enviadas a ML permanecen únicamente en la sesión activa del navegador (staging local en memoria), sin simular persistencia en Plesk.

---

## 4. Seguridad de Imágenes Externas (`ExternalImageSecurityService`)

- Solo **HTTPS** (puerto 443), sin credenciales en URL.
- **Allowlist estricta de hosts** (`AUTOPARTES_MELI_MEDIA_ALLOWED_HOSTS`).
- Bloqueo de `localhost`, `*.local`, `*.internal`, IPv4/IPv6 privadas y reservadas, y hosts de metadatos (`169.254.169.254`, `metadata.google.internal`).
- **Protección DNS rebinding:** resuelve DNS y valida que todas las IPs sean públicas antes de conectar y en cada salto de redirección (máx. 3 redirecciones con `withoutRedirecting()`, sin reenviar cookies ni tokens).
- **Validación binaria real:** `finfo` (`image/jpeg`, `image/png`, `image/webp`), `getimagesizefromstring()`, límite de tamaño (`8MB`), límite de píxeles contra bombas de descompresión (`25M px`) y dimensión mínima (`500px`).
- El frontend nunca renderiza URLs externas no confiables en `<img>`; únicamente muestra `secure_url` de Mercado Libre o previews locales `blob:` de la sesión.

---

## 5. Modelo de Datos, Migraciones, Rutas, Permisos y Feature Flags

### Migración aditiva (conexión dedicada `autopartes`)
- `database/migrations/autopartes/2026_12_09_000009_add_phase3_media_and_global_quota_tables.php` (no ejecutada en producción):
  - Crea `automotive_ai_quota_locks`.
  - Extiende `automotive_ai_runs` (`quota_scope`, `http_attempts`, `reserved_tokens`).
  - Extiende `automotive_meli_drafts` (`category_validated_at`, `attributes_consulted_at`, `gtin_required`, `field_evidences_json`, `resolved_contradictions_json`).
  - Extiende `automotive_meli_media_candidates` (`meli_account_id`, `picture_id`, `secure_url`, `sha256`, `width`, `height`, `size_bytes`, `mime_type`, `shot_type`, `authorization_status`, `rights_evidence`, `approval_status`, `sort_order`, `is_primary`, `uploaded_at`, `last_error`, `audit_log_json`).

### Rutas agregadas (`routes/autopartes.php`)
- `POST /mercado-libre/{part}/propuestas/{proposal}/refrescar` (`autopartes.meli.proposals.refresh`)
- `POST /mercado-libre/{part}/contradicciones/resolver` (`autopartes.meli.contradictions.resolve`)
- `POST /mercado-libre/fotos/buscar` (`autopartes.meli.media.search`)
- `POST /mercado-libre/fotos/importar-fabricantes` (`autopartes.meli.media.import_manufacturers`)
- `POST /mercado-libre/fotos/buscar-codigo` (`autopartes.meli.media.lookup`)
- `POST /mercado-libre/{part}/fotos/url` (`autopartes.meli.media.register_url`)
- `POST /mercado-libre/{part}/fotos/cargar` (`autopartes.meli.media.upload`)
- `POST /mercado-libre/{part}/fotos/reordenar` (`autopartes.meli.media.reorder`)
- `POST /mercado-libre/{part}/fotos/{candidate}/aprobar` (`autopartes.meli.media.approve`)
- `POST /mercado-libre/{part}/fotos/{candidate}/rechazar` (`autopartes.meli.media.reject`)
- `POST /mercado-libre/{part}/fotos/{candidate}/principal` (`autopartes.meli.media.primary`)
- `DELETE /mercado-libre/{part}/fotos/{candidate}` (`autopartes.meli.media.destroy`)

### Permisos nuevos (`BranchCatalogAccess`)
- `automotive.meli.media.view`
- `automotive.meli.media.manage`
- `automotive.meli.media.approve`
- `automotive.meli.media.upload`

### Feature flags separados (`config/autopartes.php`, todos `false` por defecto)
- `AUTOPARTES_MELI_MEDIA_MANAGER_ENABLED=false` (gestor local de fotografías)
- `AUTOPARTES_MELI_MEDIA_EXTERNAL_FETCH_ENABLED=false` (descarga de fuentes externas autorizadas)
- `AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED=false` (carga real a Mercado Libre)
- `AUTOPARTES_MELI_PUBLISH_ENABLED=false` (publicación real, reservada Fase 4)

---

## 6. Resultados Reales de Pruebas

- **PHPUnit (base dual aislada SQLite + `Http::fake()`):**
  - `AutopartesMeliPhase3MediaAndHardeningTest`: **5 passed** (P1-01..P1-05, cuotas globales entre sucursales, reintentos, recuperación de runs abandonados, SSRF/DNS rebinding/redirecciones/MIME falso/tamaño mínimo, coincidencia exacta ML vs título, CSV fabricantes, lookup móvil sin movimientos, carga simulada a ML, duplicados SHA-256, principal, 429/500, aislamiento de cuentas, temporales eliminados, feature flags).
  - `AutopartesMeliPhase2AiTest`: **7 passed**.
  - `AutopartesMeliPhase1PanelTest`: **5 passed**.
  - `AutopartesGlobalHamburgerNavigationTest`: **4 passed**.
  - `AutopartesMobileAndGunScanningTest`: **10 passed**.
  - **Total PHPUnit:** **31 passed (607 assertions), 0 failed**.
- **Node.js unit tests:** **17 passed, 0 failed** (incluyendo `autopartesImageNormalizer.test.js` verificando cero deformación y rechazo `< 500px`).
- **Compilación frontend (`npm.cmd run build`):** Vite 6.4.1 exitosa (`933` módulos en `9.57s`).
- **Capturas de interfaz:** No se levantó servidor productivo ni se ejecutaron migraciones en producción; interfaz validada vía Inertia y Vite build.

---

## 7. Bloqueos Pendientes

1. **P2-01 (MariaDB 10.5.29 aislada):** Ejecutar migraciones `000007`, `000008` y `000009` + pruebas de concurrencia en entorno MariaDB aislado antes de cualquier despliegue.
2. **Fase 4 (pendiente de autorización):** Publicación real individual/masiva en Mercado Libre, vinculación de publicaciones y sincronización de inventario/reservas/pedidos.

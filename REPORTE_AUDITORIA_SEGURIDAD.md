# Reporte de Auditoría y Mejora de Seguridad — SIGMURH

**Rama de trabajo:** `feature/mejoras-seguridad`  
**Fecha:** 2026-12-04  
**Entorno verificado:** PHP 8.2.12 (CLI) sobre copia de pruebas local (`sigmurh-web`).

---

## 1. Resumen Ejecutivo

Se realizó una auditoría de seguridad integral sobre el backend PHP/MySQL (`api/`), configuración web (`.htaccess`) y frontend (`frontend/assets/js/`) del sistema **SIGMURH**, priorizando vulnerabilidades de mayor impacto y aplicando correcciones directas en código sin introducir dependencias externas.

### Hallazgos principales y estado
- **Control de Acceso (RBAC) y Escalamiento de Privilegios:** Corregidos fallos críticos de lógica en `usuarios/crear.php`, variables indefinidas en `usuarios/restablecer_password.php`, `usuarios/eliminar.php`, `usuarios/cambiar_estado.php`, validación de roles en `usuarios/actualizar.php`, y aislamiento por centro (IDOR) en `centros/crear.php`, `centros/editar.php`, `centros/detalle.php` y `centros/listar.php`.
- **Path Traversal y Eliminación Arbitraria de Archivos:** Endurecido `eliminarArchivoRaiz()` en `api/core/helpers.php` mediante `validarRutaUploadRelativa()` y validación canónica con `realpath()` restringida a `uploads/`. Validación de rutas en `centros/crear.php`, `nube/centros/crear.php`, `empleados/crear.php`, `empleados/editar.php` y subida de APK en `app_movil/subir.php`.
- **Sesiones, Tokens y Autenticación:** Invalidación automática de sesiones activas al restablecer/cambiar contraseña o desactivar un usuario; decodificación estricta (`base64_decode(..., true)`) en `validateRefreshToken()`.
- **Exposición de Errores, Rutas Internas y Datos Sensibles:** Eliminación de detalles internos de BD (`host`, `port`, `dbname`, mensajes PDO/Runtime) en respuestas HTTP 500 (`api/config/database.php`, `auth/login.php`, `app_movil/get_activa.php`, `alertas/cron_sincronizar.php`, `assistant/chat.php`), `display_errors = 0` en HTTP (`api/core/cors.php` y `.htaccess`), bloqueo de ejecución HTTP directa de routers internos (`action_router.php`, `operation_router.php`), paso de `GEMINI_API_KEY` por cabecera HTTP en lugar de query string, y supresión de PII/costos (`e.telefono`, `h.costo`) en `consulta_publica/detalle_unidad.php`.
- **XSS (Cross-Site Scripting):** Corrección de inyección DOM/Stored XSS en `frontend/assets/js/unidades.js`, `ui.js`, `ai-chat.js` y restricción de esquemas `data:image/*` en `config.js`.
- **SQL Injection y CSRF:** El sistema ya utiliza consultas preparadas PDO con `ATTR_EMULATE_PREPARES => false` y `ORDER BY` con listas blancas; se añadió límite máximo de paginación (`limit <= 1000`) en listados principales para mitigar DoS. La arquitectura Bearer token en `Authorization` (sin cookies de sesión) junto con lista blanca de `Origin` en `cors.php` mitiga CSRF clásico.

---

## 2. Lista de Vulnerabilidades Encontradas y Remediadas

| ID | Vulnerabilidad | Riesgo | Ubicación | Remediación aplicada |
|----|----------------|--------|-----------|----------------------|
| **SEC-01** | Bug de llaves en control de flujo RBAC: rama `administrador_sistema` inalcanzable y falta de lista blanca de roles en rama `nube` | **Crítico** | `api/services/usuarios/crear.php` | Corregida estructura `if / elseif / else`, forzado `id_centro` para `administrador`, `requireCentroContext` y roles `['administrador','mecanico']` para `administrador_sistema`, y lista blanca estricta para `nube`. |
| **SEC-02** | Variable indefinida `$userData` en validaciones RBAC multi-centro | **Alto** | `api/services/usuarios/restablecer_password.php`, `eliminar.php`, `cambiar_estado.php`, `actualizar.php` | Reemplazado por `$currentUser` / verificación directa `(int)$targetUser['id_centro'] !== $centroContext` y lista blanca de roles globales en `actualizar.php`. |
| **SEC-03** | Broken Access Control / IDOR en gestión de centros operativos | **Alto** | `api/services/centros/crear.php`, `editar.php`, `detalle.php`, `listar.php` | Restringido `centros/crear.php` a `['administrador_sistema']`; en `editar.php`, `detalle.php` y `listar.php`, el rol `administrador` solo puede operar/ver su propio `id_centro`. |
| **SEC-04** | Path Traversal y eliminación arbitraria de archivos mediante `eliminarArchivoRaiz()` y entradas `imagen`/`foto` sin validar | **Alto** | `api/core/helpers.php`, `centros/crear.php`, `nube/centros/crear.php`, `empleados/crear.php`, `empleados/editar.php`, `usuarios/eliminar.php`, `usuarios/actualizar.php` | Creada `validarRutaUploadRelativa()` y endurecida `eliminarArchivoRaiz()` con `realpath()` verificando pertenencia estricta a `uploads/` y bloqueando archivos de control (`.htaccess`, `.gitkeep`, `index.html`). |
| **SEC-05** | Subida de APK sin validación de método HTTP, versión ni firma mágica | **Alto** | `api/services/app_movil/subir.php` | Añadido `requireMethod('POST')`, validación regex de `version`, límite de 150 MB, verificación de firma ZIP/APK (`PK\x03\x04`) y uso de `eliminarArchivoRaiz()`. |
| **SEC-06** | Sesiones activas no revocadas tras cambio/restablecimiento de contraseña o desactivación de cuenta | **Medio** | `api/services/usuarios/cambiar_password.php`, `restablecer_password.php`, `cambiar_estado.php` | Revocación/expiración inmediata de sesiones en tabla `sesiones` (`estado = 'cerrada'` / `'expirada'`). |
| **SEC-07** | Stored/DOM XSS en historial de préstamos, avatar de perfil, mensajes de error IA y esquema `data:` | **Medio** | `frontend/assets/js/unidades.js`, `ui.js`, `ai-chat.js`, `config.js` | Escapado HTML (`UI.escapeHtml`), construcción segura de `<img>` vía DOM en `ui.js`, y restricción de `data:` a `data:image/(png|jpeg|jpg|webp|gif);base64,`. |
| **SEC-08** | Exposición de errores SQL/internos, rutas de configuración y clave API en URL | **Medio** | `api/config/database.php`, `api/core/cors.php`, `.htaccess`, `auth/login.php`, `app_movil/get_activa.php`, `alertas/cron_sincronizar.php`, `assistant/chat.php` | Respuestas 500 genéricas en HTTP (detalles solo en `error_log`), `display_errors = 0` en HTTP, cabecera `Permissions-Policy`, y envío de `GEMINI_API_KEY` vía header `x-goog-api-key`. |
| **SEC-09** | Acceso HTTP directo a routers internos del asistente y ejecución de DDL al cargar | **Medio** | `api/services/assistant/action_router.php`, `api/services/assistant/operation_router.php` | Bloqueo HTTP `403` cuando el script es invocado directamente como punto de entrada. |
| **SEC-10** | Exposición de PII (`telefono`) y costos (`costo`) en consulta pública de unidad | **Medio** | `api/services/consulta_publica/detalle_unidad.php` | Eliminados `e.telefono` y `h.costo` de las consultas del endpoint público y añadido filtro `h.id_centro = :id_centro`. |
| **SEC-11** | Decodificación Base64 no estricta en `validateRefreshToken()` | **Bajo** | `api/core/helpers.php` | Añadido parámetro `strict = true` en `base64_decode($refreshToken, true)`. |
| **SEC-12** | Paginación `limit` sin cota superior (riesgo de agotamiento de memoria/DoS) | **Bajo** | `api/services/herramientas/listar.php`, `refacciones/listar.php`, `unidades/listar.php` | Cota máxima aplicada: `if ($limit > 1000) $limit = 1000;`. |

---

## 3. Revisión de SQL Injection, CSRF, Sesiones y Credenciales

- **SQL Injection:** Se auditaron las consultas en `api/core/` y `api/services/`. Todas las entradas de usuario se vinculan mediante consultas preparadas PDO (`ATTR_EMULATE_PREPARES => false`), las cláusulas `ORDER BY` usan mapas/switch cerrados (`TrazabilidadService.php`) y los identificadores de centro se fuerzan a `(int)`.
- **CSRF y CORS:** La aplicación web autentica mediante cabecera `Authorization: Bearer <token>` almacenada en `localStorage` (no usa cookies de sesión para autenticar peticiones API) y `api/core/cors.php` valida el `Origin` contra el host actual, hosts locales en desarrollo o `CORS_EXTRA_ORIGINS`, sin habilitar `Access-Control-Allow-Credentials: true`. Esto previene ataques CSRF tradicionales basados en cookies.
- **Credenciales y secretos:** No se detectaron credenciales reales de BD ni llaves privadas commiteadas en `api/config/database.php`, `secrets.example.php` o `.env.example`. El secreto HMAC de refresh tokens se lee de `SIGMURH_REFRESH_SECRET` (entorno / `secrets.php`) o se genera localmente en `api/logs/.refresh_secret.key` (protegido por `.htaccess` y `.gitignore`).

---

## 4. Archivos Modificados

- `.htaccess`
- `api/config/database.php`
- `api/core/cors.php`
- `api/core/helpers.php`
- `api/services/alertas/cron_sincronizar.php`
- `api/services/app_movil/get_activa.php`
- `api/services/app_movil/subir.php`
- `api/services/assistant/action_router.php`
- `api/services/assistant/chat.php`
- `api/services/assistant/operation_router.php`
- `api/services/auth/login.php`
- `api/services/centros/crear.php`
- `api/services/centros/detalle.php`
- `api/services/centros/editar.php`
- `api/services/centros/listar.php`
- `api/services/consulta_publica/detalle_unidad.php`
- `api/services/empleados/crear.php`
- `api/services/empleados/editar.php`
- `api/services/herramientas/listar.php`
- `api/services/nube/centros/crear.php`
- `api/services/refacciones/listar.php`
- `api/services/unidades/listar.php`
- `api/services/usuarios/actualizar.php`
- `api/services/usuarios/cambiar_estado.php`
- `api/services/usuarios/cambiar_password.php`
- `api/services/usuarios/crear.php`
- `api/services/usuarios/eliminar.php`
- `api/services/usuarios/restablecer_password.php`
- `frontend/assets/js/ai-chat.js`
- `frontend/assets/js/config.js`
- `frontend/assets/js/ui.js`
- `frontend/assets/js/unidades.js`
- `REPORTE_AUDITORIA_SEGURIDAD.md` (nuevo)

---

## 5. Pruebas Realizadas y Resultados

> **Nota sobre el entorno:** Durante la ejecución en esta copia local, los servicios Apache (puerto 80) y MySQL (puerto 3306) no estaban iniciados, por lo que no se ejecutaron pruebas end-to-end contra base de datos viva. Todas las verificaciones realizadas se ejecutaron en PHP 8.2.12 CLI.

1. **Verificación de sintaxis PHP (`php -l`):**
   - Ejecutado sobre todos los archivos PHP modificados en `api/`.
   - **Resultado:** `No syntax errors detected` en todos los archivos verificados.
2. **Pruebas unitarias y de seguridad en PHP CLI (`verify_security.php`):**
   - Validación de `validarRutaUploadRelativa()` y `eliminarArchivoRaiz()` frente a payloads de Path Traversal (`../../api/config/database.php`, `uploads/centros/../../.htaccess`, bytes nulos, esquemas `http://`, protección de `.htaccess`/`.gitkeep`, y eliminación legítima de archivo temporal en `uploads/centros/`).
   - Validación de `corsOriginAllowed()` (mismo origen permitido, origen externo y `file://` rechazados).
   - Validación de ciclo completo HMAC en `generateRefreshToken()` / `validateRefreshToken()` incluyendo rechazo estricto de tokens manipulados.
   - **Resultado:** **16/16 pruebas superadas (`16 passed, 0 failed`)**.
3. **Auditoría estática automatizada:**
   - Matriz completa de `requireAuth()` y contexto de centro en los endpoints de `api/services/`.
   - Escaneo de interpolación SQL dinámica, fugas de `getMessage()` y sinks XSS (`innerHTML` / `outerHTML` / `insertAdjacentHTML`) en `frontend/assets/js/*.js`.

# Reporte de Adaptabilidad Móvil y Diseño Responsive — SIGMURH

**Rama de trabajo:** `feature/diseno-responsive`  
**Fecha:** 2026-12-04  
**Objetivo:** Mejorar la adaptabilidad de SIGMURH para teléfonos móviles, tablets y computadoras de escritorio manteniendo la identidad visual, reutilizando la hoja de estilos `frontend/assets/css/responsive.css` y sin modificar la lógica de negocio ni los endpoints.

---

## 1. Hallazgos Principales y Correcciones Implementadas

### 1.1 Navegación Móvil y Encabezados
- **Superposición y contraste en `consulta_publica.html` (< 992px):** El botón `Acceso Personal` estaba envuelto en `.nav-menu.show`, lo que activaba el menú desplegable absoluto de móvil sobre el título `Consulta de Unidades` y dejaba texto rojo oscuro sobre fondo terracota oscuro. Se reemplazó por `.navbar-public-actions` y `.btn-public-access` con texto blanco de alto contraste, alineado en una sola fila sin superposición.
- **Selector de centro operativo (`#centerSwitcher`):** En `< 992px`, la regla general `.nav-dropdown .dropdown-menu` sobrescribía la posición del menú de `#centerSwitcher` con `right: 0; left: auto;`, desplazándolo fuera del borde izquierdo en pantallas de 360px/390px. Se fijó su posicionamiento centrado (`position: fixed; left: 50%; transform: translateX(-50%); width: min(360px, calc(100vw - 24px));`) en `responsive.css`.
- **Compactación en 360px:** Se ajustó el tamaño del logo, marca y espaciado en `@media (max-width: 575.98px)` para que marca, selector de centro, notificaciones, perfil y botón hamburguesa convivan sin desbordar ni partir la barra superior.

### 1.2 Tablas con Desbordamiento
- **`frontend/assets/js/hybrid-architecture.js`:** La tabla relacional `.table-structured` dentro de `.split-card-body` carecía de contenedor `.table-responsive`; se envolvió en `<div class="table-responsive">`.
- **`frontend/assets/js/reportes.js`:** La tabla generada dinámicamente para reportes no tenía `.table-responsive`; se envolvió en `<div class="table-responsive">`.
- **Paginación y barras de herramientas:** En `< 768px`, las barras de paginación (`nav[aria-label]`, `.pagination`) ahora permiten `flex-wrap: wrap` con espacio táctil cómodo para evitar desbordamientos en 360px/390px.

### 1.3 Formularios, Campos de Entrada y Botones
- **Rangos de fechas en filtros (`resumen.html`, `trazabilidad.html`):** Los `.input-group` con dos `input[type="date"]` lado a lado se apilan al 100% de ancho en `@media (max-width: 575.98px)` para evitar recorte en 360px.
- **Grupo de entrada de contraseña en `login.html`:** Se corrigió el `border-radius` de `.login-card .input-group .form-control:last-child` y se unificó el borde de `#togglePassword` para eliminar la separación visual observada entre el campo y el botón del ojo tanto en 360px como en 1440px.
- **Buscador público (`consulta_publica.html` y `index.html`):** Se ajustó el padding y tamaño de fuente (`16px`) de `.search-input` en móvil y el texto del placeholder en `consulta_publica.html` para mejorar la lectura en 360px. En `index.html`, `#centroPublicoDropdown` cambió de `min-width: 320px` a `width: min(320px, calc(100vw - 2rem))`.
- **Pestañas `.nav-pills.mb-4`:** En `< 768px`, se cambió `justify-content: flex-start !important;` cuando hay scroll horizontal para evitar que las pestañas iniciales queden recortadas a la izquierda.

### 1.4 Ventanas Modales y Cuadros de Diálogo
- **Cobertura de `.modal-container`:** Múltiples vistas (`unidades.html`, `servicios.html`, `empleados.html`, `resumen.html`, `trazabilidad.html`, `refacciones.html` y el selector global `UI.SelectorEmpleados` en `ui.js`) utilizan `.modal-overlay > .modal-container`, clase que no estaba contemplada en `responsive.css`.
- Se integró `.modal-overlay .modal-container` en las reglas de `@media (max-width: 575.98px)` (pantalla completa `100dvh`, encabezado fijo y cuerpo con scroll táctil) y `@media (min-width: 576px) and (max-width: 767.98px)` (`max-height: 92dvh`, ancho `calc(100% - 2rem)`).

### 1.5 Interacción Táctil, Legibilidad, Superposiciones y Orden de Cascada
- **Áreas táctiles (`>= 44px`):** Se restauró `.menu-toggle` de `35px` a `44px x 44px` en `< 992px`; se aseguraron `44px x 44px` en `#notificationsToggle`, `#profileToggle`, `#centerSwitcherToggle` (altura `44px`), `.modal-close`, `.btn-close` y `.btn-public-access`; y `>= 40px` en `.btn-action-card`, `.table-tc .btn.rounded-circle` y `.pagination .page-link` en móvil.
- **Legibilidad en iOS/móvil:** Se incluyeron `.form-control-sm` y `.form-select-sm` en la regla `font-size: 16px !important;` para evitar zoom automático al enfocar campos.
- **Protección contra superposición de FABs:** Se añadió `padding-bottom: 5.5rem !important;` en `main.container` y `main.container-fluid` en `< 768px` para que los botones flotantes (`.fab`, `.fab-container`, `.fab-emp`) no tapen las últimas filas o botones.
- **Corrección de `.hide-desktop`:** Se eliminó la regla errónea que ocultaba `.hide-desktop` también en `@media (max-width: 767.98px)`.
- **Orden de carga CSS y viewport:** Se reubicó `responsive.css` después de los `<style>` internos en 5 vistas donde estaba siendo sobrescrito, y se agregó `<meta name="viewport">` en `reporte_imprimible.html`.

---

## 2. Lista de Vistas y Archivos Corregidos

### Archivos modificados directamente
1. `frontend/assets/css/responsive.css` — Capa responsive centralizada (navegación, `#centerSwitcher`, `.modal-container`, formularios de fecha, paginación, áreas táctiles, FAB spacing, corrección `.hide-desktop`).
2. `frontend/consulta_publica.html` — Corrección de navbar (`.navbar-public-actions` y `.btn-public-access`), contraste de botón y placeholder en 360px.
3. `frontend/index.html` — Ancho adaptable en `#centroPublicoDropdown`.
4. `frontend/login.html` — Borde continuo en `#togglePassword` dentro de `.input-group`.
5. `frontend/reporte_imprimible.html` — Incorporación de `<meta name="viewport">`.
6. `frontend/centros.html` — Reordenamiento de `responsive.css` después de `<style>`.
7. `frontend/centro_detalle.html` — Reordenamiento de `responsive.css` después de `<style>`.
8. `frontend/nube_perfil.html` — Reordenamiento de `responsive.css` después de `<style>`.
9. `frontend/perfil.html` — Reordenamiento de `responsive.css` después de `<style>`.
10. `frontend/usuarios.html` — Reordenamiento de `responsive.css` después de `<style>`.
11. `frontend/assets/js/hybrid-architecture.js` — Envoltura `.table-responsive` en tabla relacional MySQL.
12. `frontend/assets/js/reportes.js` — Envoltura `.table-responsive` en tabla dinámica de reportes.

### Vistas beneficiadas por la capa centralizada (`responsive.css`)
- `dashboard.html`, `unidades.html`, `servicios.html`, `empleados.html`, `herramientas.html`, `refacciones.html`, `resumen.html`, `trazabilidad.html`, `notificaciones.html`, `nube_dashboard.html`, `nube_centros.html`, `nube_admins.html`, `app_movil.html` (modales `.modal-container`, `#centerSwitcher`, áreas táctiles de navbar/tablas, rangos de fecha, paginación y espaciado inferior para FABs).

---

## 3. Resoluciones Probadas

Las pruebas en navegador en vivo (servidor PHP local en `http://127.0.0.1:8089`) se ejecutaron sobre las vistas públicas (`consulta_publica.html`, `login.html`, `index.html`) en las cinco resoluciones solicitadas. *(Nota: las vistas que requieren sesión autenticada contra MySQL fueron auditadas a nivel de código HTML/CSS/JS, ya que el servicio de base de datos local no se encontraba activo para iniciar sesión).*

| Vista | 360x800 | 390x844 | 768x1024 | 1024x768 | 1440x900 (Escritorio) |
| :--- | :---: | :---: | :---: | :---: | :---: |
| `consulta_publica.html` | Sin desbordamiento (`360/360`), navbar sin superposición | Sin desbordamiento (`390.4/390`), correcto | Sin desbordamiento (`768/768`), correcto | Sin desbordamiento (`1024/1024`), correcto | Sin desbordamiento (`1440/1440`), diseño intacto |
| `login.html` | Sin desbordamiento (`360/360`), tarjeta centrada y legible | Sin desbordamiento (`390.4/390`), correcto | — | — | Sin desbordamiento (`1440/1440`), diseño intacto |
| `index.html` | Sin scroll horizontal (`hScrolled: false`), tarjetas apiladas | Sin scroll horizontal (`hScrolled: false`), correcto | Sin scroll horizontal (`hScrolled: false`), grid 3 cols | Sin scroll horizontal (`hScrolled: false`), correcto | Sin scroll horizontal (`hScrolled: false`), diseño intacto |

---

## 4. Evidencias (Antes y Después)

### Antes (estado inicial detectado en 360x800)
- `consulta_publica.html` (360x800): El botón `Acceso Personal` envolvía el menú sobre `Consulta de Unidades` con bajo contraste.  
  Captura: `C:\Users\28dec\.gemini\antigravity\brain\8f332ef6-3d2b-4bf0-a6bf-cc6b8bd7b8e2\browser_sandbox\screenshots\step_4_shot_1.png`
- `login.html` (360x800): Separación visual en el borde derecho del grupo de contraseña.  
  Captura: `C:\Users\28dec\.gemini\antigravity\brain\8f332ef6-3d2b-4bf0-a6bf-cc6b8bd7b8e2\browser_sandbox\screenshots\step_2_shot_1.png`

### Después (verificado tras las correcciones)
- `consulta_publica.html` (360x800, 390x844, 1440x900): Navbar en una sola fila de 60px (70px en escritorio), botón `Acceso Personal` blanco de alto contraste y cero superposición.  
  - 360x800: `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_2_shot_1.png`  
  - 390x844: `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_4_shot_1.png`  
  - 1440x900: `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_4_shot_2.png`
- `login.html` (360x800): Grupo de contraseña con borde continuo y sin desbordamiento.  
  - 360x800: `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_7_shot_1.png`
- `index.html` (360x800, 768x1024, 1440x900): Buscador, píldoras de filtro, tarjetas de acceso rápido y sección móvil adaptadas sin scroll horizontal.  
  - 360x800 (inicio): `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_10_shot_1.png`  
  - 360x800 (tarjetas): `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_16_shot_1.png`  
  - 768x1024: `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_10_shot_2.png`  
  - 1440x900: `C:\Users\28dec\.gemini\antigravity\brain\5162b7b9-b667-4ce1-ba6f-2cd2fb09ace7\browser_sandbox\screenshots\step_10_shot_3.png`

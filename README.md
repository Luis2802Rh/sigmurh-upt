# SIGMURH — Plataforma Web y Backend REST

Sistema Integral de Gestión de Mantenimiento, Unidades, Refacciones y Herramientas (**SIGMURH**). Incluye el panel administrativo/operativo Web, consulta pública y la API REST consumida tanto por la interfaz Web como por la aplicación móvil Flutter.

---

## Requisitos del Entorno

- **PHP** >= 7.4 o PHP 8.x (extensiones `pdo`, `pdo_mysql`, `curl`, `openssl`, `mbstring`, `json`, `gd`, `fileinfo`)
- **MySQL** 8.0+ o **MariaDB** 10.4+
- **Servidor Web**: Apache (XAMPP / Laragon / Linux cPanel) con `mod_rewrite` habilitado

---

## Instalación Rápida al Clonar el Proyecto

### 1. Clonar el repositorio
Ubica el proyecto dentro de la carpeta pública de tu servidor (por ejemplo `htdocs/sigmurh` en XAMPP o en la raíz `public_html/`):

```bash
git clone <URL_DE_TU_REPOSITORIO> sigmurh
```

### 2. Importar la estructura de la Base de Datos
1. Crea una base de datos vacía en MySQL / MariaDB (por ejemplo `sigmurh` con cotejamiento `utf8mb4_unicode_ci`).
2. Importa el archivo **`database/sigmurh_estructura.sql`** desde phpMyAdmin o por terminal:

```bash
mysql -u root -p sigmurh < database/sigmurh_estructura.sql
```

> El script crea las **36 tablas**, **6 triggers** automáticos de inventario/trazabilidad, un **Centro Operativo Principal** (`id_centro = 1`), categorías iniciales y un usuario administrador de arranque para tu primer ingreso:
> - **Usuario:** `admin` (`admin@sigmurh.local`)
> - **Contraseña inicial:** `Admin1234!` *(cámbiala inmediatamente al iniciar sesión, o crea un usuario propio con `php api/cli/crear_admin.php`)*.

### 3. Configurar tus credenciales de Base de Datos
Por seguridad, el repositorio viene **vacío de credenciales**. Tienes dos formas de conectar tu MySQL:

- **Opción recomendada (ignorada por Git):**
  Copia `api/config/secrets.example.php` como **`api/config/secrets.php`** y rellena `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` y `DB_PASS`.
- **Opción directa:**
  Edita los comentarios marcados en **`api/config/database.php`** dentro del bloque `$local` o `$production`.

### 4. Verificar el entorno (opcional por terminal)
```bash
php api/cli/verificar_entorno.php
```

---

## Mapa de Archivos de Configuración (¿Dónde va cada cosa?)

| Integración | Estado | Archivo donde se configura | Notas |
| :--- | :--- | :--- | :--- |
| **MySQL / MariaDB** | Obligatorio | `api/config/secrets.php` *(copiar de `secrets.example.php`)* o `api/config/database.php` | Única configuración requerida para operar todo el sistema. |
| **Secreto de Sesiones (HMAC)** | Automático / Opcional | `api/config/secrets.php` (`SIGMURH_REFRESH_SECRET`) | Si se deja vacío, el sistema genera automáticamente una llave local única en `api/logs/.refresh_secret.key`. |
| **Firebase Push Backend (FCM v1)** | Opcional | `api/config/secrets.php` + archivo JSON basado en `api/config/firebase-service-account.example.json` | Guardar el JSON real fuera de `public_html` (ej. `../sigmurh_secrets/`). |
| **Firebase Push Navegador Web** | Opcional | `frontend/assets/js/firebase/firebase-config.js`, `frontend/assets/js/firebase/firebase-messaging.js` y `frontend/firebase-messaging-sw.js` | Si se dejan vacíos, la plataforma web opera sin errores con alertas internas. |
| **MongoDB Atlas (Híbrido)** | Opcional | `../sigmurh_private/config_mongo.php` *(basado en `api/config/mongodb.example.php`)* | Desactivado por defecto (`MONGO_ENABLED = false`); MySQL funciona como base primaria autónoma. |
| **Asistente IA (Gemini)** | Opcional | `api/config/secrets.php` (`GEMINI_API_KEY`) | Habilita el chat de consulta asistida si se proporciona una API Key. |

---

## Estructura Principal del Proyecto

```text
sigmurh-web/
├── api/
│   ├── cli/                 # Utilidades por consola (verificar_entorno.php, crear_admin.php, procesar_outbox.php)
│   ├── config/              # Conexión MySQL (database.php) y plantillas *.example.* sin credenciales
│   ├── core/                # Autenticación Bearer, CORS, validaciones, alertas y adaptadores
│   └── services/            # Endpoints REST organizados por módulo operativo
├── database/
│   └── sigmurh_estructura.sql # Esquema completo (36 tablas + 6 triggers + arranque mínimo)
├── frontend/
│   ├── assets/              # Estilos CSS, módulos JS e iconografía
│   └── *.html               # Vistas operativas, administrativas, consulta pública y login
├── uploads/                 # Directorios vacíos protegidos para evidencias y fotografías
├── .env.example             # Variables de entorno de referencia
├── .gitignore               # Reglas para evitar subir secretos, llaves o archivos subidos
├── .htaccess                # Reglas de seguridad Apache y cabeceras HTTP
└── index.php                # Enrutador automático portable hacia /frontend/
```

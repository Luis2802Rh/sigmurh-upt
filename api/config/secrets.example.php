<?php
/**
 * ============================================================================
 * SIGMURH — PLANTILLA DE CONFIGURACIÓN Y CREDENCIALES (api/config/secrets.example.php)
 * ============================================================================
 * INSTRUCCIONES:
 *   1. Haz una copia de este archivo en esta misma carpeta con el nombre:
 *      `api/config/secrets.php`
 *      (El archivo `secrets.php` ya está en `.gitignore` para que jamás se suba a GitHub).
 *   2. Rellena únicamente los datos de tu base de datos MySQL/MariaDB.
 *   3. Las integraciones externas (Firebase Push, MongoDB Atlas, Gemini IA) son
 *      100% OPCIONALES: puedes dejarlas vacías y el sistema funcionará por completo.
 * ============================================================================
 */

return [
    // ========================================================================
    // 1. CONEXIÓN PRINCIPAL A MYSQL / MARIADB (OBLIGATORIO)
    // ========================================================================
    'DB_HOST' => '127.0.0.1', // <-- Servidor MySQL ('127.0.0.1' o 'localhost')
    'DB_PORT' => '3306',      // <-- Puerto MySQL ('3306' estándar, o '3307' si lo cambiaste en XAMPP)
    'DB_NAME' => '',          // <-- COLOCA AQUÍ EL NOMBRE DE TU BASE DE DATOS (ej. 'sigmurh')
    'DB_USER' => '',          // <-- COLOCA AQUÍ TU USUARIO DE MYSQL (ej. 'root' en local)
    'DB_PASS' => '',          // <-- COLOCA AQUÍ TU CONTRASEÑA DE MYSQL ('' vacía por defecto en XAMPP)

    // Entorno activo: 'development' (local) | 'staging' (pruebas) | 'production' (servidor público)
    'APP_ENV'      => 'development',
    'APP_TIMEZONE' => 'America/Mexico_City',

    // ========================================================================
    // 2. SEGURIDAD DE SESIONES Y TOKENS (OPCIONAL — SE AUTOGENERA SI ESTÁ VACÍO)
    // ========================================================================
    // Cadena aleatoria de al menos 64 caracteres hexadecimales para firmar Refresh Tokens.
    // Puedes generarla con: php -r "echo bin2hex(random_bytes(32));"
    'SIGMURH_REFRESH_SECRET'        => '', // <-- OPCIONAL: Tu clave secreta HMAC-SHA256
    'SIGMURH_REFRESH_SECRET_LEGACY' => '', // <-- OPCIONAL: Clave anterior durante rotación de secretos
    'SIGMURH_CRON_SECRET'           => '', // <-- OPCIONAL: Token secreto si disparas tareas programadas vía HTTP

    // ========================================================================
    // 3. NOTIFICACIONES PUSH FIREBASE CLOUD MESSAGING - FCM HTTP v1 (OPCIONAL)
    // ========================================================================
    // Si lo dejas vacío y con DRY_RUN = true, las alertas internas web/móvil funcionan sin Firebase.
    'FIREBASE_PROJECT_ID'           => '',   // <-- OPCIONAL: ID de tu proyecto en Firebase Console
    'FIREBASE_SERVICE_ACCOUNT_PATH' => '',   // <-- OPCIONAL: Ruta absoluta al JSON de Service Account (fuera de public_html)
    'SIGMURH_FCM_DRY_RUN'           => true, // <-- Cambia a `false` cuando configures tu Service Account real

    // ========================================================================
    // 4. BASE DOCUMENTAL HÍBRIDA MONGODB ATLAS (OPCIONAL)
    // ========================================================================
    // Con `false`, SIGMURH opera 100% sobre MySQL sin requerir MongoDB ni extensión ext-mongodb.
    'MONGO_ENABLED'             => false,
    'MONGO_OUTBOX_ENABLED'      => false,
    'SIGMURH_MONGO_CONFIG_PATH' => '', // <-- OPCIONAL: Ruta a `config_mongo.php` (ver `mongodb.example.php`)

    // ========================================================================
    // 5. ASISTENTE IA CON GOOGLE GEMINI (OPCIONAL)
    // ========================================================================
    'GEMINI_API_KEY' => '', // <-- OPCIONAL: Coloca aquí tu API Key de Google AI Studio (Gemini)
];

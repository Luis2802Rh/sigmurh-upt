<?php
/**
 * ============================================================================
 * ARCHIVO ÚNICO DE CONEXIÓN A BASE DE DATOS — SIGMURH
 * Ubicación: api/config/database.php
 * ============================================================================
 * TODO el sistema (Web y App Móvil) se conecta a MySQL/MariaDB a través de
 * esta clase (Database::getConnection()).
 *
 * ¿CÓMO CONFIGURAR TU CONEXIÓN AL CLONAR EL REPOSITORIO?
 * Tienes 2 opciones (usa la que prefieras):
 *   Opción A (Recomendada para Git): Copia `api/config/secrets.example.php` a
 *            `api/config/secrets.php` (ignorado por Git) y pon ahí tus datos.
 *   Opción B (Directa): Rellena abajo el bloque `$local` (o `$production`)
 *            con tu servidor, nombre de base de datos, usuario y contraseña.
 * ============================================================================
 */

if (!class_exists('Database')) {
    class Database
    {
        private static ?PDO $connection = null;

        /**
         * Perfiles de conexión por entorno (Local, Staging y Producción).
         * Dejados vacíos por seguridad para el repositorio público.
         */
        public static function getProfiles(): array
        {
            // ================================================================
            // 1) CONEXIÓN LOCAL (Ej. XAMPP / Laragon / Docker en tu equipo)
            //    Se selecciona automáticamente al entrar desde localhost o 127.0.0.1
            // ================================================================
            $local = [
                'host'   => '127.0.0.1', // <-- Servidor MySQL local (ej. '127.0.0.1' o 'localhost')
                'port'   => '3306',      // <-- Puerto MySQL (normalmente '3306', o '3307' en algunos XAMPP)
                'dbname' => '',          // <-- COLOCA AQUÍ EL NOMBRE DE TU BASE DE DATOS (ej. 'sigmurh')
                'user'   => '',          // <-- COLOCA AQUÍ TU USUARIO MYSQL (ej. 'root' en local)
                'pass'   => '',          // <-- COLOCA AQUÍ TU CONTRASEÑA MYSQL (vacía '' por defecto en XAMPP)
            ];

            // ================================================================
            // 2) CONEXIÓN STAGING / PRUEBAS (Servidor de pruebas opcional)
            // ================================================================
            $staging = [
                'host'   => 'localhost', // <-- Servidor MySQL de tu entorno de pruebas
                'port'   => '3306',      // <-- Puerto MySQL
                'dbname' => '',          // <-- COLOCA AQUÍ EL NOMBRE DE LA BD DE PRUEBAS
                'user'   => '',          // <-- COLOCA AQUÍ EL USUARIO MYSQL DE PRUEBAS
                'pass'   => '',          // <-- COLOCA AQUÍ LA CONTRASEÑA MYSQL DE PRUEBAS
            ];

            // ================================================================
            // 3) CONEXIÓN PRODUCCIÓN (Hosting / VPS / Servidor en la nube)
            // ================================================================
            $production = [
                'host'   => 'localhost', // <-- Servidor MySQL de producción
                'port'   => '3306',      // <-- Puerto MySQL estándar
                'dbname' => '',          // <-- COLOCA AQUÍ EL NOMBRE DE LA BD DE PRODUCCIÓN
                'user'   => '',          // <-- COLOCA AQUÍ EL USUARIO MYSQL DE PRODUCCIÓN
                'pass'   => '',          // <-- COLOCA AQUÍ LA CONTRASEÑA MYSQL DE PRODUCCIÓN
            ];

            return [
                // ============================================================
                // MODO DE SELECCIÓN:
                //   'auto'       -> Detecta automáticamente según el dominio o APP_ENV:
                //                     * localhost / 127.0.0.1 / red local => usa 'local'
                //                     * cualquier otro dominio público    => usa 'production'
                //   También puedes fijar manualmente: 'local', 'staging' o 'production'
                // ============================================================
                'modo'       => 'auto',
                'local'      => $local,
                'staging'    => $staging,
                'production' => $production,
            ];
        }

        /**
         * Detecta qué perfil ('local' | 'staging' | 'production') corresponde usar.
         */
        public static function resolveActiveProfileName(?array $profiles = null): string
        {
            $profiles = $profiles ?? self::getProfiles();
            $modo = strtolower(trim((string)($profiles['modo'] ?? 'auto')));

            if (in_array($modo, ['local', 'staging', 'production'], true)) {
                return $modo;
            }

            // Soporte por variable de entorno o api/config/secrets.php
            $envOverride = strtolower(trim((string)(getenv('APP_ENV') ?: '')));
            if ($envOverride === '' && is_file(__DIR__ . '/secrets.php')) {
                $loadedSecEnv = @include __DIR__ . '/secrets.php';
                if (is_array($loadedSecEnv) && !empty($loadedSecEnv['APP_ENV'])) {
                    $envOverride = strtolower(trim((string)$loadedSecEnv['APP_ENV']));
                }
            }
            if (in_array($envOverride, ['development', 'local'], true)) {
                return 'local';
            }
            if ($envOverride === 'staging') {
                return 'staging';
            }
            if ($envOverride === 'production') {
                return 'production';
            }

            $rawHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
            $hostOnly = $rawHost;
            if (strpos($hostOnly, ':') !== false && substr($hostOnly, 0, 1) !== '[') {
                $parts = explode(':', $hostOnly, 2);
                $hostOnly = $parts[0];
            }

            if ($hostOnly === '' && PHP_SAPI === 'cli') {
                return (PHP_OS_FAMILY === 'Windows') ? 'local' : 'production';
            }

            if (
                $hostOnly === 'localhost'
                || $hostOnly === '127.0.0.1'
                || $hostOnly === '::1'
                || substr($hostOnly, -10) === '.localhost'
                || strpos($hostOnly, '192.168.') === 0
                || strpos($hostOnly, '10.') === 0
            ) {
                return 'local';
            }

            return 'production';
        }

        /**
         * Obtiene el arreglo de conexión activo combinando getProfiles(), secrets.php y variables de entorno.
         */
        public static function getActiveConfig(): array
        {
            $profiles = self::getProfiles();
            $profileName = self::resolveActiveProfileName($profiles);
            $cfg = $profiles[$profileName] ?? $profiles['local'];

            $sec = [];
            $secFile = __DIR__ . '/secrets.php';
            if (is_file($secFile)) {
                $loadedSec = require $secFile;
                if (is_array($loadedSec)) {
                    $sec = $loadedSec;
                }
            }

            $envPrefix = ($profileName === 'local')
                ? 'DB_LOCAL_'
                : (($profileName === 'staging') ? 'DB_STAGING_' : 'DB_PROD_');

            foreach (['host' => 'HOST', 'port' => 'PORT', 'dbname' => 'NAME', 'user' => 'USER', 'pass' => 'PASS'] as $field => $suffix) {
                $vSpecific = getenv($envPrefix . $suffix);
                if (($vSpecific === false || $vSpecific === '') && isset($sec[$envPrefix . $suffix]) && (string)$sec[$envPrefix . $suffix] !== '' && strpos((string)$sec[$envPrefix . $suffix], '<') === false) {
                    $vSpecific = (string)$sec[$envPrefix . $suffix];
                }
                $vGeneric = getenv('DB_' . $suffix);
                if (($vGeneric === false || $vGeneric === '') && isset($sec['DB_' . $suffix]) && (string)$sec['DB_' . $suffix] !== '' && strpos((string)$sec['DB_' . $suffix], '<') === false) {
                    $vGeneric = (string)$sec['DB_' . $suffix];
                }
                if ($vSpecific !== false && $vSpecific !== '') {
                    $cfg[$field] = (string)$vSpecific;
                } elseif ($vGeneric !== false && $vGeneric !== '' && ($field === 'host' || $field === 'port' || trim((string)$cfg[$field]) === '')) {
                    $cfg[$field] = (string)$vGeneric;
                }
            }

            $cfg['profile'] = $profileName;
            return $cfg;
        }

        /**
         * Establece y devuelve la conexión PDO a MySQL/MariaDB.
         */
        public static function getConnection(): PDO
        {
            if (self::$connection !== null) {
                return self::$connection;
            }

            require_once __DIR__ . '/../core/polyfills.php';

            $cfg         = self::getActiveConfig();
            $profileName = $cfg['profile'];
            $host        = trim((string)($cfg['host'] ?? 'localhost'));
            $port        = trim((string)($cfg['port'] ?? '3306'));
            $dbName      = trim((string)($cfg['dbname'] ?? ''));
            $username    = trim((string)($cfg['user'] ?? ''));
            $password    = (string)($cfg['pass'] ?? '');

            if ($dbName === '' || $username === '') {
                $faltantes = [];
                if ($dbName === '') {
                    $faltantes[] = 'dbname (nombre de la base de datos)';
                }
                if ($username === '') {
                    $faltantes[] = 'user (usuario MySQL)';
                }
                $msg = "Base de datos aún no configurada para el perfil '{$profileName}'. "
                     . "Completa " . implode(' y ', $faltantes) . " en `api/config/secrets.php` (copiando `secrets.example.php`) o en `api/config/database.php`.";
                error_log("[Database] " . $msg);
                http_response_code(500);
                header('Content-Type: application/json; charset=UTF-8');
                $publicMsg = (PHP_SAPI === 'cli') ? $msg : 'Error de configuración del servidor. Contacte al administrador.';
                echo json_encode([
                    'success' => false,
                    'message' => $publicMsg,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $pdoOptions = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
            ];

            $attempts = [
                ['host' => $host, 'port' => $port],
            ];
            if (strtolower($host) === 'localhost') {
                $attempts[] = ['host' => '127.0.0.1', 'port' => $port];
            } elseif ($host === '127.0.0.1' && $profileName !== 'local') {
                $attempts[] = ['host' => 'localhost', 'port' => $port];
            }
            if ($profileName === 'local' && $port === '3307') {
                $attempts[] = ['host' => $host, 'port' => '3306'];
            } elseif ($profileName === 'local' && $port === '3306') {
                $attempts[] = ['host' => $host, 'port' => '3307'];
            }

            $lastException = null;
            foreach ($attempts as $attempt) {
                $tryHost = $attempt['host'];
                $tryPort = $attempt['port'];
                $dsn = "mysql:host={$tryHost};port={$tryPort};dbname={$dbName};charset=utf8mb4";

                try {
                    self::$connection = new PDO($dsn, $username, $password, $pdoOptions);

                    $systemTz    = date_default_timezone_get();
                    $systemTime  = new DateTime('now', new DateTimeZone($systemTz));
                    $mysqlOffset = $systemTime->format('P');
                    self::$connection->exec("SET time_zone = " . self::$connection->quote($mysqlOffset));

                    return self::$connection;
                } catch (PDOException $e) {
                    $lastException = $e;
                    if (strpos($e->getMessage(), '[2002]') === false) {
                        break;
                    }
                }
            }

            $realError = $lastException ? $lastException->getMessage() : 'Error desconocido al crear instancia PDO.';
            $fullMessage = "Error de conexión MySQL [{$profileName}] (host={$host}:{$port}, bd={$dbName}): {$realError}";

            error_log($fullMessage);
            http_response_code(500);
            header('Content-Type: application/json; charset=UTF-8');
            $publicMsg = (PHP_SAPI === 'cli') ? $fullMessage : 'Error interno al conectar con la base de datos.';
            echo json_encode([
                'success' => false,
                'message' => $publicMsg,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

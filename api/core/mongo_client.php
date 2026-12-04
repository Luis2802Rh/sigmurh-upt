<?php
/**
 * ============================================================================
 * SIGMURH — FASE 3: CAPA CENTRALIZADA DE INTEGRACIÓN CON MONGODB ATLAS
 * Archivo: api/core/mongo_client.php
 * ============================================================================
 * Responsabilidades:
 *   1. Conexión reutilizable (Singleton) con MongoDB Atlas vía TLS usando la
 *      extensión oficial 'mongodb' y la librería 'mongodb/mongodb'.
 *   2. Carga de credenciales desde variables de entorno o archivo privado
 *      fuera del DocumentRoot (`sigmurh_private/config_mongo.php`).
 *   3. Sanitización estricta de errores y cadenas (jamás expone contraseñas,
 *      URIs con credenciales ni tokens completos).
 *   4. Tolerancia a fallos (Outbox Pattern en tabla MySQL 'mongo_outbox'):
 *      si MongoDB no está disponible temporalmente, la transacción MySQL
 *      jamás se rompe; el documento se encola y se sincroniza al recuperar
 *      conectividad.
 *   5. Preservación íntegra de los documentos académicos de Fase 2
 *      (metadata_academica.entorno = 'academico_fase2') y etiquetado de
 *      operaciones reales de Fase 3 con origen = 'sigmurh_fase3' y tipos BSON
 *      nativos (MongoDB\BSON\UTCDateTime).
 * ============================================================================
 */

require_once __DIR__ . '/polyfills.php';
require_once __DIR__ . '/mongo_legacy_driver.php';

if (!class_exists('SigmurhMongoDataApiCollection')) {
    /**
     * Adaptador liviano sobre MongoDB Atlas Data API (HTTPS 443 vía cURL)
     * para hostings compartidos donde `ext-mongodb` o el puerto TCP 27017 estén bloqueados.
     */
    class SigmurhMongoDataApiCollection
    {
        private $baseUrl;
        private $apiKey;
        private $dataSource;
        private $database;
        private $collection;
        private $timeoutSec;

        public function __construct(string $baseUrl, string $apiKey, string $dataSource, string $database, string $collection, int $timeoutMs = 5000)
        {
            $this->baseUrl = rtrim($baseUrl, '/');
            $this->apiKey = $apiKey;
            $this->dataSource = $dataSource;
            $this->database = $database;
            $this->collection = $collection;
            $this->timeoutSec = max(4, (int)ceil($timeoutMs / 1000));
        }

        private function encodeEjson($val)
        {
            if ($val instanceof \MongoDB\BSON\UTCDateTime) {
                $dt = $val->toDateTime();
                $dt->setTimezone(new \DateTimeZone('UTC'));
                return ['$date' => $dt->format('Y-m-d\TH:i:s\Z')];
            }
            if (is_array($val)) {
                if (count($val) === 1 && isset($val['__bson_utc_ms'])) {
                    return ['$date' => gmdate('Y-m-d\TH:i:s\Z', (int)floor(((int)$val['__bson_utc_ms']) / 1000))];
                }
                $out = [];
                foreach ($val as $k => $v) {
                    $out[$k] = $this->encodeEjson($v);
                }
                return $out;
            }
            return $val;
        }

        private function request(string $action, array $payload = []): array
        {
            $body = array_merge([
                'dataSource' => $this->dataSource,
                'database'   => $this->database,
                'collection' => $this->collection,
            ], $this->encodeEjson($payload));

            $ch = curl_init($this->baseUrl . '/action/' . $action);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'api-key: ' . $this->apiKey,
                ],
                CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
                CURLOPT_TIMEOUT        => $this->timeoutSec,
                CURLOPT_CONNECTTIMEOUT => min(4, $this->timeoutSec),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($raw === false || $code < 200 || $code >= 300) {
                throw new \RuntimeException("Atlas Data API error (HTTP {$code}): " . ($err ?: (string)$raw));
            }
            $decoded = json_decode((string)$raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        public function createIndex(array $keys, array $options = []): string
        {
            return (string)($options['name'] ?? 'data_api_idx');
        }

        public function find(array $filter = [], array $options = []): array
        {
            $payload = ['filter' => (object)$filter];
            if (!empty($options['sort'])) {
                $payload['sort'] = $options['sort'];
            }
            if (!empty($options['limit'])) {
                $payload['limit'] = (int)$options['limit'];
            }
            if (!empty($options['projection'])) {
                $payload['projection'] = $options['projection'];
            }
            $res = $this->request('find', $payload);
            return is_array($res['documents'] ?? null) ? $res['documents'] : [];
        }

        public function findOne(array $filter = [], array $options = []): ?array
        {
            $payload = ['filter' => (object)$filter];
            if (!empty($options['projection'])) {
                $payload['projection'] = $options['projection'];
            }
            $res = $this->request('findOne', $payload);
            return is_array($res['document'] ?? null) ? $res['document'] : null;
        }

        public function updateOne(array $filter, array $update, array $options = [])
        {
            $res = $this->request('updateOne', [
                'filter' => (object)$filter,
                'update' => $update,
                'upsert' => !empty($options['upsert']),
            ]);
            return new SigmurhMongoWriteResult(
                isset($res['upsertedId']) ? 1 : 0,
                (int)($res['matchedCount'] ?? 0)
            );
        }

        public function updateMany(array $filter, array $update, array $options = []): array
        {
            return $this->request('updateMany', [
                'filter' => (object)$filter,
                'update' => $update,
                'upsert' => !empty($options['upsert']),
            ]);
        }

        public function countDocuments(array $filter = []): int
        {
            $res = $this->request('aggregate', [
                'pipeline' => [
                    ['$match' => (object)$filter],
                    ['$count' => 'n'],
                ],
            ]);
            $docs = $res['documents'] ?? [];
            return isset($docs[0]['n']) ? (int)$docs[0]['n'] : 0;
        }

        public function aggregate(array $pipeline): array
        {
            $res = $this->request('aggregate', ['pipeline' => $pipeline]);
            return is_array($res['documents'] ?? null) ? $res['documents'] : [];
        }
    }
}

if (!class_exists('SigmurhMongo')) {
    class SigmurhMongo
    {
        private static $client = null;
        private static $database = null;
        private static $extManager = null;
        private static $pureWireClient = null;
        private static $activeDriverMode = 'none';
        private static $config = null;
        private static $connectionAttempted = false;
        private static $connected = false;
        private static $lastPingMs = null;
        private static $lastError = null;
        private static $simulateOffline = false;
        private static $autoloadLoaded = false;

        /**
         * Activa o desactiva la simulación controlada de fallo de conexión a MongoDB
         * (Utilizado exclusivamente en las pruebas automatizadas de tolerancia a fallos F.1)
         */
        public static function setSimulateOffline(bool $offline): void
        {
            self::$simulateOffline = $offline;
            if ($offline) {
                self::$connected = false;
                self::$lastError = 'Simulación controlada de desconexión MongoDB activa (modo prueba F.1).';
            } else {
                // Permitir reconexión limpia
                self::$connectionAttempted = false;
                self::$lastError = null;
            }
        }

        public static function isSimulatedOffline(): bool
        {
            if (self::$simulateOffline) {
                return true;
            }
            $envSim = getenv('MONGO_SIMULATE_OFFLINE');
            return ($envSim === '1' || strtolower((string)$envSim) === 'true');
        }

        /**
         * Sanitiza cualquier texto de error o URI para nunca revelar credenciales ni tokens
         */
        public static function sanitizeText(string $text, string $secretPassword = ''): string
        {
            $clean = preg_replace('/mongodb(\+srv)?:\/\/([^:]+):([^@]+)@/i', 'mongodb$1://$2:***@', $text);
            if ($secretPassword !== '' && strlen($secretPassword) >= 3) {
                $clean = str_replace($secretPassword, '***', $clean);
            }
            // Enmascarar posibles passwords en parámetros
            $clean = preg_replace('/(password|pwd|pass)\s*[:=]\s*[^\s,;]+/i', '$1=***', $clean);
            return $clean;
        }

        /**
         * Enmascara un token FCM para auditoría o logs seguros
         */
        public static function maskToken(?string $token): string
        {
            if ($token === null || $token === '') {
                return 'sin_token';
            }
            $len = strlen($token);
            if ($len <= 12) {
                return substr($token, 0, 4) . '...';
            }
            return substr($token, 0, 8) . '...' . substr($token, -6);
        }

        /**
         * Carga el autoloader de Composer donde reside MongoDB\Client.
         * En PHP < 8.1 omite preventivamente autoloaders cuyo platform_check.php exige PHP >= 8.1
         * (ya que platform_check.php emitiría HTTP 500 antes de lanzar excepción).
         */
        private static function loadAutoloader(): void
        {
            if (self::$autoloadLoaded || class_exists('MongoDB\\Client')) {
                self::$autoloadLoaded = true;
                return;
            }

            require_once dirname(__DIR__) . '/config/paths.php';
            $rootPath = sigmurhProjectRoot();
            $candidates = array_merge(
                sigmurhResolvePrivateCandidates('sigmurh_private', 'vendor/autoload.php'),
                [
                    $rootPath . '/vendor/autoload.php',
                ]
            );

            foreach ($candidates as $path) {
                if (@is_file($path)) {
                    $platformCheck = dirname($path) . '/composer/platform_check.php';
                    if (PHP_VERSION_ID < 80100 && @is_file($platformCheck)) {
                        $pcContent = (string)@file_get_contents($platformCheck);
                        if (strpos($pcContent, '80100') !== false || strpos($pcContent, '80200') !== false) {
                            self::$lastError = 'Librería Composer instalada requiere PHP >= 8.1 (entorno actual PHP ' . PHP_VERSION . '). Operando en modo MySQL primario.';
                            continue;
                        }
                    }
                    try {
                        require_once $path;
                        break;
                    } catch (\Throwable $e) {
                        self::$lastError = 'Autoloader de Composer no compatible con esta versión de PHP: ' . self::sanitizeText($e->getMessage());
                    }
                }
            }
            self::$autoloadLoaded = true;
        }

        /**
         * Verifica de forma segura si existe la tabla mongo_outbox en la conexión PDO actual.
         */
        public static function outboxTableExists(?PDO $pdo): bool
        {
            if ($pdo === null) {
                return false;
            }
            try {
                $st = $pdo->query("SHOW TABLES LIKE 'mongo_outbox'");
                return $st !== false && (bool)$st->fetch();
            } catch (\Throwable $e) {
                return false;
            }
        }

        private static function parseBoolFlag($raw, bool $default): bool
        {
            if ($raw === null || $raw === false || $raw === '') {
                return $default;
            }
            if (is_bool($raw)) {
                return $raw;
            }
            $norm = strtolower(trim((string)$raw));
            if (in_array($norm, ['1', 'true', 'yes', 'on', 'si'], true)) {
                return true;
            }
            if (in_array($norm, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            return $default;
        }

        /**
         * Carga la configuración desde variables de entorno o archivo privado fuera de public_html / htdocs
         */
        public static function getConfig(): array
        {
            if (self::$config !== null) {
                return self::$config;
            }

            $rootPath = dirname(__DIR__, 2);
            $envFile = dirname(__DIR__) . '/config/env.php';
            $envCfg = is_file($envFile) ? require $envFile : ['env' => 'development'];
            $envName   = $envCfg['env'] ?? 'development';
            $isProd    = ($envName === 'production');
            $isStaging = ($envName === 'staging');
            $isLocal   = ($envName === 'development');

            $sec = [];
            $secretsFile = dirname(__DIR__) . '/config/secrets.php';
            if (is_file($secretsFile)) {
                $loadedSec = require $secretsFile;
                if (is_array($loadedSec)) {
                    $sec = $loadedSec;
                }
            }

            $customPath = getenv('SIGMURH_MONGO_CONFIG_PATH') ?: '';
            if ($customPath === '' && !empty($sec['SIGMURH_MONGO_CONFIG_PATH']) && is_string($sec['SIGMURH_MONGO_CONFIG_PATH'])) {
                $customPath = $sec['SIGMURH_MONGO_CONFIG_PATH'];
            }

            require_once dirname(__DIR__) . '/config/paths.php';
            // Conexión centralizada vía carpeta privada `sigmurh_private/config_mongo.php`:
            //   - En entorno local: `../sigmurh_private/config_mongo.php`
            //   - En servidor / hosting: `../sigmurh_private/config_mongo.php` (junto a public_html / htdocs)
            //     (con respaldo en `./sigmurh_private/config_mongo.php` protegido por .htaccess si open_basedir lo restringe)
            $privateFiles = [];
            if ($customPath !== '') {
                $privateFiles[] = $customPath;
            } else {
                if ($isStaging) {
                    $privateFiles = array_merge(
                        sigmurhResolvePrivateCandidates('sigmurh_private', 'config_mongo_staging.php'),
                        [sigmurhProjectRoot() . '/sigmurh_private/config_mongo_staging.php']
                    );
                }
                $privateFiles = array_merge(
                    $privateFiles,
                    sigmurhResolvePrivateCandidates('sigmurh_private', 'config_mongo.php'),
                    [sigmurhProjectRoot() . '/sigmurh_private/config_mongo.php'],
                    [dirname(__DIR__) . '/config/mongodb.php']
                );
            }

            $fileConfig = [];
            $loadedSource = '';
            foreach ($privateFiles as $file) {
                if ((@is_readable($file) || @file_exists($file)) && @is_file($file)) {
                    ob_start();
                    $loaded = @include $file;
                    ob_end_clean();
                    if (is_array($loaded) && (!empty($loaded['username']) || !empty($loaded['data_api_url']))) {
                        $fileConfig = $loaded;
                        $loadedSource = str_replace('\\', '/', $file);
                        break;
                    }
                }
            }

            // Valores vacíos por defecto: coloca tus credenciales en `../sigmurh_private/config_mongo.php` o `api/config/secrets.php`
            $defaultUri = '';
            $defaultDb  = 'sigmurh_docs';
            $defaultEntorno = $isLocal
                ? 'sigmurh_dev'
                : ($isStaging ? 'sigmurh_staging' : 'sigmurh_produccion');

            $uri = getenv('MONGO_ATLAS_URI') ?: ($sec['MONGO_ATLAS_URI'] ?? ($fileConfig['uri'] ?? $defaultUri));
            $dbName = getenv('MONGO_ATLAS_DB') ?: ($sec['MONGO_ATLAS_DB'] ?? ($fileConfig['database'] ?? $defaultDb));
            $username = getenv('MONGO_ATLAS_USER') ?: ($sec['MONGO_ATLAS_USER'] ?? ($fileConfig['username'] ?? ''));
            $password = getenv('MONGO_ATLAS_PASS') ?: ($sec['MONGO_ATLAS_PASS'] ?? ($fileConfig['password'] ?? ''));
            $dataApiUrl = getenv('MONGO_DATA_API_URL') ?: ($sec['MONGO_DATA_API_URL'] ?? ($fileConfig['data_api_url'] ?? ''));
            $dataApiKey = getenv('MONGO_DATA_API_KEY') ?: ($sec['MONGO_DATA_API_KEY'] ?? ($fileConfig['data_api_key'] ?? ''));
            $dataSource = getenv('MONGO_DATA_SOURCE') ?: ($sec['MONGO_DATA_SOURCE'] ?? ($fileConfig['data_source'] ?? ($fileConfig['cluster'] ?? 'SIGMURH')));
            $timeoutMs = (int)(getenv('MONGO_ATLAS_TIMEOUT_MS') ?: ($fileConfig['options']['connectTimeoutMS'] ?? 4500));
            $entorno = getenv('MONGO_ATLAS_ENTORNO_FASE3')
                ?: ($sec['MONGO_ATLAS_ENTORNO_FASE3'] ?? ($fileConfig['entorno_escritura'] ?? $defaultEntorno));

            $hasDataApi = trim((string)$dataApiUrl) !== '' && trim((string)$dataApiKey) !== '';

            $hasDirectCreds = trim((string)$uri) !== '' && trim((string)$username) !== '' && trim((string)$password) !== '';

            // Se activa automáticamente si existen credenciales Atlas (funciona en PHP 7.4 y 8.x vía ext-mongodb o Wire Protocol en PHP puro)
            $rawMongoEnabled = getenv('MONGO_ENABLED');
            if ($rawMongoEnabled === false || $rawMongoEnabled === '') {
                if (defined('MONGO_ENABLED')) {
                    $rawMongoEnabled = constant('MONGO_ENABLED');
                } else {
                    $rawMongoEnabled = $sec['MONGO_ENABLED'] ?? ($fileConfig['enabled'] ?? null);
                }
            }
            $mongoEnabled = self::parseBoolFlag($rawMongoEnabled, extension_loaded('mongodb') || $hasDirectCreds || $hasDataApi);

            // Control de encolado y lectura documental en Outbox: activo por defecto para garantizar
            // registro y consulta documental aún en hostings compartidos donde el puerto 27017 esté restringido.
            $rawOutboxEnabled = getenv('MONGO_OUTBOX_ENABLED');
            if ($rawOutboxEnabled === false || $rawOutboxEnabled === '') {
                if (defined('MONGO_OUTBOX_ENABLED')) {
                    $rawOutboxEnabled = constant('MONGO_OUTBOX_ENABLED');
                } else {
                    $rawOutboxEnabled = $sec['MONGO_OUTBOX_ENABLED'] ?? ($fileConfig['outbox_enabled'] ?? null);
                }
            }
            $outboxEnabled = self::parseBoolFlag($rawOutboxEnabled, true);

            $rawMaxPending = getenv('MONGO_OUTBOX_MAX_PENDING');
            if ($rawMaxPending === false || $rawMaxPending === '') {
                if (defined('MONGO_OUTBOX_MAX_PENDING')) {
                    $rawMaxPending = constant('MONGO_OUTBOX_MAX_PENDING');
                } else {
                    $rawMaxPending = $sec['MONGO_OUTBOX_MAX_PENDING'] ?? ($fileConfig['outbox_max_pending'] ?? 1500);
                }
            }
            $maxPending = max(1, (int)$rawMaxPending);

            self::$config = [
                'env'                => $envName,
                'is_prod'            => $isProd,
                'is_staging'         => $isStaging,
                'enabled'            => $mongoEnabled,
                'outbox_enabled'     => $outboxEnabled,
                'outbox_max_pending' => $maxPending,
                'cluster'            => $fileConfig['cluster'] ?? 'SIGMURH',
                'database'           => trim((string)$dbName),
                'username'           => trim((string)$username),
                'password'           => (string)$password,
                'uri'                => trim((string)$uri),
                'data_api_url'       => rtrim(trim((string)$dataApiUrl), '/'),
                'data_api_key'       => trim((string)$dataApiKey),
                'data_source'        => trim((string)$dataSource),
                'timeoutMs'          => $timeoutMs,
                'entorno'            => $entorno,
                'config_loaded'      => ($loadedSource !== ''),
                'uses_sigmurh_private' => (strpos($loadedSource, 'sigmurh_private/') !== false),
            ];

            return self::$config;
        }

        public static function isOutboxEnabled(): bool
        {
            if (self::isSimulatedOffline()) {
                return true;
            }
            $cfg = self::getConfig();
            return !empty($cfg['outbox_enabled']);
        }

        /**
         * Obtiene o inicializa la conexión con MongoDB Atlas
         */
        public static function connect(): bool
        {
            if (self::isSimulatedOffline()) {
                self::$connected = false;
                self::$lastError = 'Simulación controlada de desconexión MongoDB activa.';
                return false;
            }

            if (self::$connected && (self::$database !== null || self::$extManager !== null || self::$pureWireClient !== null || !empty(self::getConfig()['data_api_url']))) {
                return true;
            }

            if (self::$connectionAttempted && !self::$connected) {
                return false;
            }

            self::$connectionAttempted = true;
            $cfg = self::getConfig();

            if (empty($cfg['enabled'])) {
                self::$lastError = 'Sin conexión con la base de datos no relacional (MongoDB Atlas deshabilitado en configuración para este entorno, PHP ' . PHP_VERSION . '). El sistema opera normalmente con MySQL.';
                self::$connected = false;
                return false;
            }

            $hasCreds = trim((string)$cfg['database']) !== '' && $cfg['uri'] !== '' && $cfg['username'] !== '' && $cfg['password'] !== '';
            $forcePureWire = getenv('MONGO_FORCE_PURE_PHP_WIRE') === '1';

            // 1. Vía A: PHP >= 8.1 con ext-mongodb + Composer MongoDB\Client
            if (!$forcePureWire && extension_loaded('mongodb')) {
                self::loadAutoloader();
                if (class_exists('MongoDB\\Client') && $hasCreds) {
                    try {
                        $uriOptions = [
                            'username'                 => $cfg['username'],
                            'password'                 => $cfg['password'],
                            'tls'                      => true,
                            'connectTimeoutMS'         => $cfg['timeoutMs'],
                            'serverSelectionTimeoutMS' => $cfg['timeoutMs'],
                            'socketTimeoutMS'          => max(6000, $cfg['timeoutMs'] * 2),
                            'appname'                  => 'SIGMURH-Fase3-Hybrid',
                        ];

                        $t0 = microtime(true);
                        self::$client = new \MongoDB\Client($cfg['uri'], $uriOptions);
                        self::$database = self::$client->selectDatabase($cfg['database']);
                        self::$database->command(['ping' => 1]);
                        self::$lastPingMs = round((microtime(true) - $t0) * 1000, 2);
                        self::$activeDriverMode = 'composer_mongodb_client';
                        self::$connected = true;
                        self::$lastError = null;
                        return true;
                    } catch (\Throwable $e) {
                        self::$database = null;
                        self::$lastError = self::sanitizeText($e->getMessage(), $cfg['password']);
                        error_log('[SIGMURH Mongo Client Error] ' . self::$lastError);
                    }
                }

                // 2. Vía B: PHP 7.4 / 8.0 con ext-mongodb nativa (MongoDB\Driver\Manager directo, SIN Composer)
                if (class_exists('MongoDB\\Driver\\Manager') && $hasCreds) {
                    try {
                        $uriOptions = [
                            'username'                 => $cfg['username'],
                            'password'                 => $cfg['password'],
                            'tls'                      => true,
                            'connectTimeoutMS'         => $cfg['timeoutMs'],
                            'serverSelectionTimeoutMS' => $cfg['timeoutMs'],
                            'socketTimeoutMS'          => max(6000, $cfg['timeoutMs'] * 2),
                            'appname'                  => 'SIGMURH-PHP74-ExtDriver',
                        ];

                        $t0 = microtime(true);
                        $mgr = new \MongoDB\Driver\Manager($cfg['uri'], $uriOptions);
                        $mgr->executeCommand($cfg['database'], new \MongoDB\Driver\Command(['ping' => 1]));
                        self::$extManager = $mgr;
                        self::$lastPingMs = round((microtime(true) - $t0) * 1000, 2);
                        self::$activeDriverMode = 'ext_mongodb_manager_php74';
                        self::$connected = true;
                        self::$lastError = null;
                        return true;
                    } catch (\Throwable $e) {
                        self::$extManager = null;
                        self::$lastError = self::sanitizeText($e->getMessage(), $cfg['password']);
                        error_log('[SIGMURH Mongo ExtManager Error] ' . self::$lastError);
                    }
                }
            }

            // 3. Vía C: PHP Puro (PHP 7.4 / 8.x SIN ext-mongodb ni Composer) vía MongoDB Wire Protocol TLS:27017
            $extMongoOriginalError = self::$lastError;
            if ($hasCreds && extension_loaded('openssl')) {
                try {
                    $hosts = SigmurhPurePhpMongoWireClient::resolveAtlasHosts($cfg['uri']);
                    if (!empty($hosts)) {
                        $wire = new SigmurhPurePhpMongoWireClient(
                            $hosts,
                            $cfg['database'],
                            $cfg['username'],
                            $cfg['password'],
                            (int)$cfg['timeoutMs']
                        );
                        $pingMs = $wire->connectAndAuthenticate();
                        self::$pureWireClient = $wire;
                        self::$lastPingMs = $pingMs;
                        self::$activeDriverMode = 'pure_php_wire_tls';
                        self::$connected = true;
                        self::$lastError = null;
                        return true;
                    }
                } catch (\Throwable $e) {
                    self::$pureWireClient = null;
                    $wireErr = self::sanitizeText($e->getMessage(), $cfg['password']);
                    self::$lastError = $extMongoOriginalError
                        ? ($wireErr . ' | Detalle ext-mongodb: ' . $extMongoOriginalError)
                        : $wireErr;
                    error_log('[SIGMURH Mongo PureWire Error] ' . self::$lastError);
                }
            }

            // 4. Vía D (opcional legacy): Endpoint HTTP JSON personalizado si existiera configurado
            if (!empty($cfg['data_api_url']) && !empty($cfg['data_api_key']) && trim((string)$cfg['database']) !== '') {
                try {
                    $t0 = microtime(true);
                    $probe = new SigmurhMongoDataApiCollection(
                        $cfg['data_api_url'],
                        $cfg['data_api_key'],
                        $cfg['data_source'] ?: 'SIGMURH',
                        $cfg['database'],
                        'eventos_sigmurh',
                        (int)$cfg['timeoutMs']
                    );
                    $probe->findOne(['_id' => '__ping__']);
                    self::$lastPingMs = round((microtime(true) - $t0) * 1000, 2);
                    self::$activeDriverMode = 'http_json_bridge';
                    self::$connected = true;
                    self::$lastError = null;
                    return true;
                } catch (\Throwable $e) {
                    self::$connected = false;
                    self::$lastError = self::sanitizeText($e->getMessage(), $cfg['data_api_key']);
                    error_log('[SIGMURH Mongo HTTP Bridge Error] ' . self::$lastError);
                    return false;
                }
            }

            if (!$hasCreds) {
                $openBase = trim((string)ini_get('open_basedir'));
                if ($openBase !== '') {
                    self::$lastError = "No se pudo leer ../sigmurh_private/config_mongo.php fuera de htdocs (open_basedir restringe acceso a: {$openBase}). Verifica la ruta de sigmurh_private o habilita acceso en PHP Selector.";
                } else {
                    self::$lastError = "No se encontró ../sigmurh_private/config_mongo.php fuera de htdocs (o faltan credenciales de MongoDB Atlas).";
                }
            } elseif (empty(self::$lastError)) {
                self::$lastError = "No fue posible abrir conexión saliente al puerto TCP 27017 de MongoDB Atlas desde este hosting (PHP " . PHP_VERSION . ").";
            }

            self::$connected = false;
            return false;
        }

        /**
         * Comprueba si MongoDB Atlas está disponible
         */
        public static function isAvailable(): bool
        {
            return self::connect();
        }

        /**
         * Devuelve una instancia de colección de MongoDB (Composer, ExtDriver PHP 7.4 o Pure PHP Wire) o null si no hay conexión
         */
        public static function getCollection(string $collectionName)
        {
            if (!self::connect()) {
                return null;
            }
            if (self::$database !== null) {
                return self::$database->selectCollection($collectionName);
            }
            $cfg = self::getConfig();
            if (self::$extManager !== null) {
                return new SigmurhMongoExtDriverCollection(self::$extManager, $cfg['database'], $collectionName);
            }
            if (self::$pureWireClient !== null) {
                return self::$pureWireClient->selectCollection($collectionName);
            }
            if (!empty($cfg['data_api_url']) && !empty($cfg['data_api_key'])) {
                return new SigmurhMongoDataApiCollection(
                    $cfg['data_api_url'],
                    $cfg['data_api_key'],
                    $cfg['data_source'] ?: 'SIGMURH',
                    $cfg['database'],
                    $collectionName,
                    (int)$cfg['timeoutMs']
                );
            }
            return null;
        }

        public static function collection(string $collectionName)
        {
            return self::getCollection($collectionName);
        }

        /**
         * Estado de diagnóstico seguro (sin exponer secretos)
         */
        public static function getStatus(?PDO $pdo = null): array
        {
            $cfg = self::getConfig();
            $available = self::isAvailable();
            $outboxTable = self::outboxTableExists($pdo);
            $outboxPending = 0;

            if ($pdo !== null && $outboxTable) {
                try {
                    $st = $pdo->query("SELECT COUNT(*) FROM mongo_outbox WHERE estado = 'pendiente'");
                    $outboxPending = (int)$st->fetchColumn();
                } catch (\Throwable $e) {
                    $outboxPending = 0;
                }
            }

            return [
                'connected'          => $available,
                'available'          => $available,
                'enabled'            => !empty($cfg['enabled']),
                'outbox_enabled'     => self::isOutboxEnabled(),
                'outbox_table_exists'=> $outboxTable,
                'outbox_max_pending' => (int)($cfg['outbox_max_pending'] ?? 500),
                'php_version'        => PHP_VERSION,
                'driver_mode'        => self::$activeDriverMode,
                'cluster'            => $cfg['cluster'],
                'database'           => $cfg['database'],
                'entorno_escritura'  => $cfg['entorno'],
                'config_loaded'      => !empty($cfg['config_loaded']),
                'config_via_sigmurh_private' => !empty($cfg['uses_sigmurh_private']),
                'ping_ms'            => self::$lastPingMs,
                'latency_ms'         => self::$lastPingMs,
                'ext_mongodb'        => extension_loaded('mongodb'),
                'lib_client'         => class_exists('MongoDB\\Client'),
                'simulated_offline'  => self::isSimulatedOffline(),
                'outbox_pending'     => $outboxPending,
                'error'              => self::$lastError,
            ];
        }

        /**
         * Crea o verifica los índices requeridos en eventos_sigmurh y notificaciones
         */
        public static function ensureIndexes(): array
        {
            $result = ['eventos_sigmurh' => [], 'notificaciones' => [], 'evidencias_servicios' => []];
            if (!self::connect()) {
                return $result;
            }

            try {
                $colEv = self::getCollection('eventos_sigmurh');
                if ($colEv) {
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['id_centro' => 1, 'categoria' => 1, 'timestamp' => -1],
                        ['name' => 'idx_eventos_centro_cat_fecha']
                    );
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['id_centro' => 1, 'timestamp' => -1],
                        ['name' => 'idx_eventos_centro_timestamp']
                    );
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['id_centro' => 1, 'categoria' => 1],
                        ['name' => 'idx_eventos_centro_categoria']
                    );
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['referencia_relacional.id_entidad' => 1],
                        ['name' => 'idx_eventos_entidad_relacional']
                    );
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['referencia_relacional.tipo_entidad' => 1, 'referencia_relacional.id_entidad' => 1],
                        ['name' => 'idx_eventos_relacional_compuesto']
                    );
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['id_centro' => 1, 'referencia_relacional.tipo_entidad' => 1, 'referencia_relacional.id_entidad' => 1],
                        ['name' => 'idx_eventos_centro_tipo_entidad']
                    );
                    $result['eventos_sigmurh'][] = $colEv->createIndex(
                        ['id_centro' => 1, 'metadata_academica.tag_idempotencia' => 1],
                        ['name' => 'idx_eventos_centro_idemp']
                    );
                }

                $colNot = self::getCollection('notificaciones');
                if ($colNot) {
                    $result['notificaciones'][] = $colNot->createIndex(
                        ['id_centro' => 1, 'estado_envio' => 1, 'fecha_creacion' => -1],
                        ['name' => 'idx_notif_centro_estado_fecha']
                    );
                    $result['notificaciones'][] = $colNot->createIndex(
                        ['id_centro' => 1, 'destinatarios.rol_destino' => 1],
                        ['name' => 'idx_notif_centro_rol_destino']
                    );
                    $result['notificaciones'][] = $colNot->createIndex(
                        ['id_notificacion_mysql' => 1],
                        ['name' => 'idx_notif_mysql_id_simple']
                    );
                    $result['notificaciones'][] = $colNot->createIndex(
                        ['id_centro' => 1, 'id_notificacion_mysql' => 1],
                        ['name' => 'idx_notif_centro_mysql_id']
                    );
                    $result['notificaciones'][] = $colNot->createIndex(
                        ['id_centro' => 1, 'metadata.modulo' => 1, 'metadata.id_relacionado' => 1],
                        ['name' => 'idx_notif_centro_modulo_rel']
                    );
                    $result['notificaciones'][] = $colNot->createIndex(
                        ['id_centro' => 1, 'metadata_academica.tag_idempotencia' => 1],
                        ['name' => 'idx_notif_centro_idemp']
                    );
                }

                $colEvi = self::getCollection('evidencias_servicios');
                if ($colEvi) {
                    $result['evidencias_servicios'][] = $colEvi->createIndex(
                        ['id_centro' => 1, 'id_servicio' => 1],
                        ['name' => 'idx_evidencias_centro_servicio']
                    );
                    $result['evidencias_servicios'][] = $colEvi->createIndex(
                        ['id_centro' => 1, 'id_servicio' => 1, 'etapa_servicio' => 1],
                        ['name' => 'idx_evidencias_centro_serv_etapa']
                    );
                }
            } catch (\Throwable $e) {
                $cfg = self::getConfig();
                error_log('[SIGMURH Mongo ensureIndexes] ' . self::sanitizeText($e->getMessage(), $cfg['password']));
            }

            return $result;
        }

        /**
         * Convierte fechas string/int/null en MongoDB\BSON\UTCDateTime (o marcador BSON UTC ms en PHP puro)
         */
        public static function toBsonDate($dateInput = null)
        {
            if (class_exists('MongoDB\\BSON\\UTCDateTime') && $dateInput instanceof \MongoDB\BSON\UTCDateTime) {
                return $dateInput;
            }
            if (is_array($dateInput) && count($dateInput) === 1 && isset($dateInput['__bson_utc_ms'])) {
                $ms = (int)$dateInput['__bson_utc_ms'];
                return class_exists('MongoDB\\BSON\\UTCDateTime') ? new \MongoDB\BSON\UTCDateTime($ms) : $dateInput;
            }

            $ms = null;
            if (is_numeric($dateInput)) {
                $ms = (int)$dateInput * 1000;
            } elseif (is_string($dateInput) && $dateInput !== '') {
                $ts = strtotime($dateInput);
                if ($ts !== false) {
                    $ms = $ts * 1000;
                }
            }
            if ($ms === null) {
                $ms = (int)round(microtime(true) * 1000);
            }

            if (class_exists('MongoDB\\BSON\\UTCDateTime')) {
                return new \MongoDB\BSON\UTCDateTime($ms);
            }
            return ['__bson_utc_ms' => $ms];
        }

        /**
         * Convierte recursivamente un documento BSON de MongoDB a arreglo asociativo limpio para JSON
         */
        public static function normalizeBsonDocument($value)
        {
            if (class_exists('MongoDB\\BSON\\ObjectId') && $value instanceof \MongoDB\BSON\ObjectId) {
                return (string)$value;
            }
            if (class_exists('MongoDB\\BSON\\UTCDateTime') && $value instanceof \MongoDB\BSON\UTCDateTime) {
                $dt = $value->toDateTime();
                $dt->setTimezone(new \DateTimeZone(date_default_timezone_get() ?: 'America/Monterrey'));
                return $dt->format('Y-m-d H:i:s');
            }
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value);
            }
            if (is_array($value)) {
                if (count($value) === 1 && isset($value['$oid'])) {
                    return (string)$value['$oid'];
                }
                if (count($value) === 1 && isset($value['__bson_utc_ms'])) {
                    $sec = (int)floor(((int)$value['__bson_utc_ms']) / 1000);
                    $dt = new \DateTime('@' . $sec);
                    $dt->setTimezone(new \DateTimeZone(date_default_timezone_get() ?: 'America/Monterrey'));
                    return $dt->format('Y-m-d H:i:s');
                }
                if (count($value) === 1 && isset($value['$date'])) {
                    $ts = is_string($value['$date']) ? strtotime($value['$date']) : (is_numeric($value['$date']) ? (int)floor(((float)$value['$date']) / 1000) : false);
                    return $ts !== false ? date('Y-m-d H:i:s', $ts) : (string)$value['$date'];
                }
            }
            if ((class_exists('MongoDB\\Model\\BSONDocument') && $value instanceof \MongoDB\Model\BSONDocument)
                || (class_exists('MongoDB\\Model\\BSONArray') && $value instanceof \MongoDB\Model\BSONArray)
                || is_array($value)
                || ($value instanceof \Traversable)) {
                $arr = [];
                foreach ($value as $k => $v) {
                    $arr[$k] = self::normalizeBsonDocument($v);
                }
                return $arr;
            }
            return $value;
        }

        public static function bsonToArray($value): array
        {
            $res = self::normalizeBsonDocument($value);
            return is_array($res) ? $res : [];
        }

        /**
         * Encola una operación en la tabla MySQL mongo_outbox cuando Atlas no está disponible
         * o como parte del patrón Transactional Outbox dentro de una transacción MySQL activa.
         * Respeta MONGO_OUTBOX_ENABLED, verifica existencia de tabla y aplica cota máxima MONGO_OUTBOX_MAX_PENDING.
         */
        public static function enqueueOutbox(?PDO $pdo, int $idCentro, string $coleccion, string $claveIdempotencia, array $filtro, array $documento, string $errorMsg = ''): bool
        {
            if ($pdo === null || !self::isOutboxEnabled() || !self::outboxTableExists($pdo)) {
                return false;
            }
            try {
                $cfg = self::getConfig();
                $maxPending = (int)($cfg['outbox_max_pending'] ?? 500);
                $keyTrunc = (string)substr($claveIdempotencia, 0, 190);

                // Prevención de acumulación ilimitada: si se alcanzó el tope de pendientes,
                // solo permitir actualizar una clave ya existente sin insertar filas nuevas.
                $stCnt = $pdo->query("SELECT COUNT(*) FROM mongo_outbox WHERE estado = 'pendiente'");
                $currentPending = $stCnt ? (int)$stCnt->fetchColumn() : 0;
                if ($currentPending >= $maxPending) {
                    $stEx = $pdo->prepare("SELECT 1 FROM mongo_outbox WHERE coleccion = :col AND clave_idempotencia = :key LIMIT 1");
                    $stEx->execute([':col' => $coleccion, ':key' => $keyTrunc]);
                    if (!$stEx->fetchColumn()) {
                        return false;
                    }
                }

                // Convertir UTCDateTime a string ISO para serialización JSON en outbox
                $serializableDoc = self::prepareForJsonOutbox($documento);
                $serializableFilter = self::prepareForJsonOutbox($filtro);

                $stmt = $pdo->prepare("
                    INSERT INTO mongo_outbox (id_centro, coleccion, operacion, clave_idempotencia, filtro_json, documento_json, estado, intentos, ultimo_error, fecha_creacion)
                    VALUES (:id_centro, :col, 'upsert', :key, :filtro, :doc, 'pendiente', 0, :err, NOW())
                    ON DUPLICATE KEY UPDATE
                        filtro_json = VALUES(filtro_json),
                        documento_json = VALUES(documento_json),
                        estado = CASE WHEN estado = 'procesado' THEN 'procesado' ELSE 'pendiente' END,
                        ultimo_error = VALUES(ultimo_error)
                ");
                return $stmt->execute([
                    ':id_centro' => $idCentro > 0 ? $idCentro : 1,
                    ':col'       => $coleccion,
                    ':key'       => $keyTrunc,
                    ':filtro'    => json_encode($serializableFilter, JSON_UNESCAPED_UNICODE),
                    ':doc'       => json_encode($serializableDoc, JSON_UNESCAPED_UNICODE),
                    ':err'       => (string)substr($errorMsg, 0, 500),
                ]);
            } catch (\Throwable $e) {
                error_log('[SIGMURH Mongo Outbox Error] ' . $e->getMessage());
                return false;
            }
        }

        /**
         * Despacha inmediatamente un registro específico del Outbox a MongoDB Atlas tras confirmar la transacción MySQL.
         */
        public static function despacharOutboxInmediato(?PDO $pdo, string $claveIdempotencia): bool
        {
            if ($pdo === null || !self::connect()) {
                return false;
            }
            try {
                $stmt = $pdo->prepare("SELECT * FROM mongo_outbox WHERE clave_idempotencia = :k AND estado = 'pendiente' LIMIT 1");
                $stmt->execute([':k' => substr($claveIdempotencia, 0, 190)]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return false;
                }

                $col = self::getCollection($row['coleccion']);
                if (!$col) {
                    return false;
                }

                $filtro = self::restoreFromJsonOutbox(json_decode($row['filtro_json'], true) ?: []);
                $doc = self::restoreFromJsonOutbox(json_decode($row['documento_json'], true) ?: []);

                $setOnInsert = [];
                if ($row['coleccion'] === 'notificaciones' && array_key_exists('lecturas', $doc)) {
                    $setOnInsert['lecturas'] = $doc['lecturas'];
                    unset($doc['lecturas']);
                }
                $updatePayload = ['$set' => $doc];
                if (!empty($setOnInsert)) {
                    $updatePayload['$setOnInsert'] = $setOnInsert;
                }

                $col->updateOne($filtro, $updatePayload, ['upsert' => true]);

                $up = $pdo->prepare("UPDATE mongo_outbox SET estado = 'procesado', fecha_procesado = NOW(), ultimo_error = NULL WHERE id_outbox = :id");
                $up->execute([':id' => (int)$row['id_outbox']]);
                return true;
            } catch (\Throwable $ex) {
                $cfg = self::getConfig();
                $errClean = self::sanitizeText($ex->getMessage(), $cfg['password']);
                $upErr = $pdo->prepare("UPDATE mongo_outbox SET intentos = intentos + 1, ultimo_error = :err WHERE clave_idempotencia = :k");
                $upErr->execute([':err' => substr($errClean, 0, 500), ':k' => substr($claveIdempotencia, 0, 190)]);
                return false;
            }
        }

        /**
         * Reintenta registros de Outbox que hayan quedado en estado 'error' por alcanzar el límite de reintentos.
         */
        public static function reintentarOutboxFallidos(PDO $pdo): int
        {
            try {
                $stmt = $pdo->prepare("UPDATE mongo_outbox SET estado = 'pendiente', intentos = 0 WHERE estado = 'error'");
                $stmt->execute();
                return $stmt->rowCount();
            } catch (\Throwable $e) {
                error_log('[SIGMURH Mongo reintentarOutboxFallidos] ' . $e->getMessage());
                return 0;
            }
        }

        private static function prepareForJsonOutbox($data)
        {
            if ($data instanceof \MongoDB\BSON\UTCDateTime) {
                return ['__bson_utc_ms' => (int)(string)$data];
            }
            if (is_array($data)) {
                $out = [];
                foreach ($data as $k => $v) {
                    $out[$k] = self::prepareForJsonOutbox($v);
                }
                return $out;
            }
            return $data;
        }

        private static function restoreFromJsonOutbox($data)
        {
            if (is_array($data)) {
                if (count($data) === 1 && isset($data['__bson_utc_ms']) && class_exists('MongoDB\\BSON\\UTCDateTime')) {
                    return new \MongoDB\BSON\UTCDateTime((int)$data['__bson_utc_ms']);
                }
                $out = [];
                foreach ($data as $k => $v) {
                    $out[$k] = self::restoreFromJsonOutbox($v);
                }
                return $out;
            }
            return $data;
        }

        /**
         * Sincroniza los documentos pendientes de mongo_outbox hacia MongoDB Atlas
         */
        public static function syncOutbox(PDO $pdo, int $limit = 50): array
        {
            $summary = ['processed' => 0, 'failed' => 0, 'pending_remaining' => 0];
            if (!self::outboxTableExists($pdo)) {
                return $summary;
            }
            if (!self::connect()) {
                $stRem = $pdo->query("SELECT COUNT(*) FROM mongo_outbox WHERE estado = 'pendiente'");
                $summary['pending_remaining'] = (int)$stRem->fetchColumn();
                return $summary;
            }

            try {
                $stmt = $pdo->prepare("SELECT * FROM mongo_outbox WHERE estado = 'pendiente' ORDER BY id_outbox ASC LIMIT :lim");
                $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as $row) {
                    $col = self::getCollection($row['coleccion']);
                    if (!$col) {
                        $summary['failed']++;
                        continue;
                    }

                    $filtro = self::restoreFromJsonOutbox(json_decode($row['filtro_json'], true) ?: []);
                    $doc = self::restoreFromJsonOutbox(json_decode($row['documento_json'], true) ?: []);

                    try {
                        $setOnInsert = [];
                        if ($row['coleccion'] === 'notificaciones' && array_key_exists('lecturas', $doc)) {
                            $setOnInsert['lecturas'] = $doc['lecturas'];
                            unset($doc['lecturas']);
                        }
                        $updatePayload = ['$set' => $doc];
                        if (!empty($setOnInsert)) {
                            $updatePayload['$setOnInsert'] = $setOnInsert;
                        }

                        $col->updateOne($filtro, $updatePayload, ['upsert' => true]);

                        $up = $pdo->prepare("UPDATE mongo_outbox SET estado = 'procesado', fecha_procesado = NOW(), ultimo_error = NULL WHERE id_outbox = :id");
                        $up->execute([':id' => (int)$row['id_outbox']]);
                        $summary['processed']++;
                    } catch (\Throwable $ex) {
                        $cfg = self::getConfig();
                        $errClean = self::sanitizeText($ex->getMessage(), $cfg['password']);
                        $newIntentos = (int)$row['intentos'] + 1;
                        $newEstado = $newIntentos >= 5 ? 'error' : 'pendiente';
                        $upErr = $pdo->prepare("UPDATE mongo_outbox SET intentos = :int, estado = :st, ultimo_error = :err WHERE id_outbox = :id");
                        $upErr->execute([
                            ':int' => $newIntentos,
                            ':st'  => $newEstado,
                            ':err' => substr($errClean, 0, 500),
                            ':id'  => (int)$row['id_outbox']
                        ]);
                        $summary['failed']++;
                    }
                }

                $stRem = $pdo->query("SELECT COUNT(*) FROM mongo_outbox WHERE estado = 'pendiente'");
                $summary['pending_remaining'] = (int)$stRem->fetchColumn();
            } catch (\Throwable $e) {
                error_log('[SIGMURH Mongo syncOutbox] ' . $e->getMessage());
            }

            $summary['procesados'] = $summary['processed'];
            $summary['exitosos'] = $summary['processed'];
            $summary['errores'] = $summary['failed'];
            $summary['fallidos'] = $summary['failed'];
            return $summary;
        }

        /**
         * Registra un evento operativo en la colección 'eventos_sigmurh' de MongoDB Atlas.
         * Nunca interrumpe la operación de MySQL; usa mongo_outbox si Atlas no responde.
         */
        public static function registrarEventoOperativo(?PDO $pdo, array $params): array
        {
            $idCentro = (int)($params['id_centro'] ?? 1);
            if ($idCentro <= 0) {
                $idCentro = 1;
            }

            $categoria = strtolower(trim((string)($params['categoria'] ?? 'sistema')));
            $tipoEvento = strtoupper(trim((string)($params['tipo_evento'] ?? 'EVENTO_OPERATIVO')));

            $actorInput = is_array($params['actor'] ?? null) ? $params['actor'] : [];
            $actor = [
                'id_usuario'  => isset($actorInput['id_usuario']) ? (int)$actorInput['id_usuario'] : null,
                'nombre'      => (string)($actorInput['nombre'] ?? 'Sistema SIGMURH'),
                'rol'         => (string)($actorInput['rol'] ?? 'sistema'),
                'ip_origen'   => (string)($actorInput['ip_origen'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')),
                'dispositivo' => (string)($actorInput['dispositivo'] ?? (php_sapi_name() === 'cli' ? 'php_cli' : 'web_api')),
            ];

            $refInput = is_array($params['referencia_relacional'] ?? null) ? $params['referencia_relacional'] : [];
            $refRelacional = [
                'tipo_entidad' => (string)($refInput['tipo_entidad'] ?? 'general'),
                'id_entidad'   => (int)($refInput['id_entidad'] ?? 0),
            ];

            $detalles = is_array($params['detalles'] ?? null) ? $params['detalles'] : [];
            $tagIdemp = !empty($params['idempotency_key'])
                ? (string)$params['idempotency_key']
                : sprintf('ev_f3_%d_%s_%s_%d_%s', $idCentro, $categoria, $tipoEvento, $refRelacional['id_entidad'], date('YmdHi'));

            $cfg = self::getConfig();
            $bsonNow = self::toBsonDate($params['timestamp'] ?? null);

            $eventoDoc = [
                'id_centro'             => $idCentro,
                'idempotency_key'       => $tagIdemp,
                'categoria'             => $categoria,
                'tipo_evento'           => $tipoEvento,
                'timestamp'             => $bsonNow,
                'actor'                 => $actor,
                'referencia_relacional' => $refRelacional,
                'detalles'              => $detalles,
                'origen'                => 'sigmurh_fase3',
                'metadata_academica'    => [
                    'entorno'          => $cfg['entorno'],
                    'version_fase'     => 3,
                    'institucion'      => 'SIGMURH',
                    'tag_idempotencia' => $tagIdemp,
                    'fecha_registro'   => gmdate('Y-m-d\TH:i:s\Z'),
                ],
            ];

            if (!empty($params['cambios']) && is_array($params['cambios'])) {
                $eventoDoc['cambios'] = $params['cambios'];
            }
            if (!empty($params['auditoria_diff']) && is_array($params['auditoria_diff'])) {
                $eventoDoc['auditoria_diff'] = $params['auditoria_diff'];
            }

            $filtroIdemp = [
                'id_centro'       => $idCentro,
                'idempotency_key' => $tagIdemp,
            ];

            if (empty($cfg['enabled']) && !self::isOutboxEnabled()) {
                return [
                    'success'         => false,
                    'status'          => 'disabled',
                    'queued_outbox'   => false,
                    'idempotency_key' => $tagIdemp,
                    'error'           => 'Modo MySQL primario activo (MongoDB y Outbox deshabilitados).',
                ];
            }

            // Si hay una transacción MySQL activa, garantizamos consistencia atómica
            // persistiendo el evento en mongo_outbox dentro de la misma transacción.
            if ($pdo !== null && $pdo->inTransaction()) {
                $queued = self::enqueueOutbox($pdo, $idCentro, 'eventos_sigmurh', $tagIdemp, $filtroIdemp, $eventoDoc, 'Transaccional MySQL');
                return [
                    'success'         => true,
                    'status'          => $queued ? 'queued_outbox' : (self::isOutboxEnabled() ? 'skipped_cap_reached' : 'disabled'),
                    'queued_outbox'   => $queued,
                    'transactional'   => true,
                    'idempotency_key' => $tagIdemp,
                ];
            }

            if (!self::connect()) {
                $queued = self::enqueueOutbox($pdo, $idCentro, 'eventos_sigmurh', $tagIdemp, $filtroIdemp, $eventoDoc, self::$lastError ?? 'Atlas offline');
                return [
                    'success'         => false,
                    'status'          => $queued ? 'queued_outbox' : (self::isOutboxEnabled() ? 'skipped_cap_reached' : 'disabled'),
                    'queued_outbox'   => $queued,
                    'idempotency_key' => $tagIdemp,
                    'error'           => self::$lastError,
                ];
            }

            try {
                $col = self::getCollection('eventos_sigmurh');
                $res = $col->updateOne($filtroIdemp, ['$set' => $eventoDoc], ['upsert' => true]);
                $docSaved = $col->findOne($filtroIdemp, ['projection' => ['_id' => 1]]);
                $mongoId = $docSaved && isset($docSaved['_id']) ? (string)$docSaved['_id'] : null;

                if ($pdo !== null) {
                    try {
                        $stUp = $pdo->prepare("UPDATE mongo_outbox SET estado = 'procesado', fecha_procesado = NOW(), ultimo_error = NULL WHERE coleccion = 'eventos_sigmurh' AND clave_idempotencia = :k AND estado = 'pendiente'");
                        $stUp->execute([':k' => substr($tagIdemp, 0, 190)]);
                    } catch (\Throwable $ignore) {}
                }

                return [
                    'success'         => true,
                    'queued_outbox'   => false,
                    'mongo_id'        => $mongoId,
                    'upserted'        => $res->getUpsertedCount() > 0,
                    'matched'         => $res->getMatchedCount() > 0,
                    'idempotency_key' => $tagIdemp,
                ];
            } catch (\Throwable $e) {
                $errSanitized = self::sanitizeText($e->getMessage(), $cfg['password']);
                error_log('[SIGMURH Mongo registrarEventoOperativo] ' . $errSanitized);
                $queued = self::enqueueOutbox($pdo, $idCentro, 'eventos_sigmurh', $tagIdemp, $filtroIdemp, $eventoDoc, $errSanitized);
                return [
                    'success'         => false,
                    'queued_outbox'   => $queued,
                    'idempotency_key' => $tagIdemp,
                    'error'           => $errSanitized,
                ];
            }
        }

        /**
         * Registra o actualiza una notificación documental en 'notificaciones' de MongoDB Atlas.
         */
        public static function sincronizarNotificacionDocumental(?PDO $pdo, array $params): array
        {
            $idCentro = (int)($params['id_centro'] ?? 1);
            if ($idCentro <= 0) {
                $idCentro = 1;
            }

            $idNotifMysql = isset($params['id_notificacion_mysql']) && (int)$params['id_notificacion_mysql'] > 0
                ? (int)$params['id_notificacion_mysql']
                : null;
            $idAlertaMysql = isset($params['id_alerta_mysql']) && (int)$params['id_alerta_mysql'] > 0
                ? (int)$params['id_alerta_mysql']
                : null;

            $tipo = strtolower(trim((string)($params['tipo'] ?? 'alerta_operativa')));
            $titulo = trim((string)($params['titulo'] ?? 'Notificación SIGMURH'));
            $mensaje = trim((string)($params['mensaje'] ?? ''));
            $rolDestino = $params['rol_destino'] ?? 'administrador';
            $idUsuarioEsp = isset($params['id_usuario']) && (int)$params['id_usuario'] > 0 ? (int)$params['id_usuario'] : null;

            $modulo = strtolower(trim((string)($params['modulo_destino'] ?? ($params['metadata']['modulo'] ?? 'general'))));
            $idRelacionado = isset($params['id_relacionado']) ? (int)$params['id_relacionado'] : (int)($params['metadata']['id_relacionado'] ?? 0);

            $tagIdemp = !empty($params['idempotency_key'])
                ? (string)$params['idempotency_key']
                : ($idNotifMysql !== null
                    ? "notif_f3_sql_{$idCentro}_{$idNotifMysql}"
                    : ($idAlertaMysql !== null
                        ? "notif_f3_alerta_{$idCentro}_{$idAlertaMysql}"
                        : "notif_f3_{$idCentro}_{$tipo}_{$modulo}_{$idRelacionado}"));

            $cfg = self::getConfig();
            $bsonFecha = self::toBsonDate($params['fecha_creacion'] ?? null);

            $metaExtra = is_array($params['metadata'] ?? null) ? $params['metadata'] : [];
            $metadata = array_merge($metaExtra, [
                'modulo'            => $modulo,
                'id_relacionado'    => $idRelacionado,
                'id_alerta_mysql'   => $idAlertaMysql,
                'prioridad'         => $metaExtra['prioridad'] ?? (in_array($tipo, ['critica', 'stock_bajo', 'herramienta_danada', 'herramienta_extraviada', 'prestamo_vencido'], true) ? 'alta' : 'media'),
                'estado_operativo'  => $metaExtra['estado_operativo'] ?? 'activa',
                'origen'            => 'sigmurh_fase3',
            ]);

            $despachoPush = is_array($params['despacho_push'] ?? null) ? $params['despacho_push'] : [
                'modo'                      => 'pendiente_despacho',
                'total_tokens'              => 0,
                'exitosos'                  => 0,
                'fallidos'                  => 0,
                'tokens_invalidos_purgados' => [],
            ];

            $notifDoc = [
                'id_centro'             => $idCentro,
                'idempotency_key'       => $tagIdemp,
                'id_notificacion_mysql' => $idNotifMysql,
                'tipo'                  => $tipo,
                'titulo'                => $titulo,
                'mensaje'               => $mensaje,
                'destinatarios'         => [
                    'rol_destino'           => $rolDestino,
                    'id_usuario_especifico' => $idUsuarioEsp,
                ],
                'canales'               => $params['canales'] ?? ['push', 'in_app'],
                'estado_envio'          => (string)($params['estado_envio'] ?? 'generada'),
                'despacho_push'         => $despachoPush,
                'metadata'              => $metadata,
                'fecha_creacion'        => $bsonFecha,
                'origen'                => 'sigmurh_fase3',
                'metadata_academica'    => [
                    'entorno'          => $cfg['entorno'],
                    'version_fase'     => 3,
                    'institucion'      => 'SIGMURH',
                    'tag_idempotencia' => $tagIdemp,
                ],
            ];

            $filtroIdemp = [
                'id_centro'       => $idCentro,
                'idempotency_key' => $tagIdemp,
            ];

            if (empty($cfg['enabled']) && !self::isOutboxEnabled()) {
                return [
                    'success'         => false,
                    'status'          => 'disabled',
                    'queued_outbox'   => false,
                    'idempotency_key' => $tagIdemp,
                    'error'           => 'Modo MySQL primario activo (MongoDB y Outbox deshabilitados).',
                ];
            }

            // Si hay una transacción MySQL activa, garantizamos consistencia atómica
            // persistiendo la notificación en mongo_outbox dentro de la misma transacción.
            if ($pdo !== null && $pdo->inTransaction()) {
                $docForOutbox = $notifDoc;
                $docForOutbox['lecturas'] = [];
                $queued = self::enqueueOutbox($pdo, $idCentro, 'notificaciones', $tagIdemp, $filtroIdemp, $docForOutbox, 'Transaccional MySQL');
                return [
                    'success'         => true,
                    'status'          => $queued ? 'queued_outbox' : (self::isOutboxEnabled() ? 'skipped_cap_reached' : 'disabled'),
                    'queued_outbox'   => $queued,
                    'transactional'   => true,
                    'idempotency_key' => $tagIdemp,
                ];
            }

            if (!self::connect()) {
                $docForOutbox = $notifDoc;
                $docForOutbox['lecturas'] = [];
                $queued = self::enqueueOutbox($pdo, $idCentro, 'notificaciones', $tagIdemp, $filtroIdemp, $docForOutbox, self::$lastError ?? 'Atlas offline');
                return [
                    'success'         => false,
                    'status'          => $queued ? 'queued_outbox' : (self::isOutboxEnabled() ? 'skipped_cap_reached' : 'disabled'),
                    'queued_outbox'   => $queued,
                    'idempotency_key' => $tagIdemp,
                    'error'           => self::$lastError,
                ];
            }

            try {
                $col = self::getCollection('notificaciones');
                $res = $col->updateOne(
                    $filtroIdemp,
                    [
                        '$set'         => $notifDoc,
                        '$setOnInsert' => ['lecturas' => []],
                    ],
                    ['upsert' => true]
                );
                $docSaved = $col->findOne($filtroIdemp, ['projection' => ['_id' => 1]]);
                $mongoId = $docSaved && isset($docSaved['_id']) ? (string)$docSaved['_id'] : null;

                if ($pdo !== null) {
                    try {
                        $stUp = $pdo->prepare("UPDATE mongo_outbox SET estado = 'procesado', fecha_procesado = NOW(), ultimo_error = NULL WHERE coleccion = 'notificaciones' AND clave_idempotencia = :k AND estado = 'pendiente'");
                        $stUp->execute([':k' => substr($tagIdemp, 0, 190)]);
                    } catch (\Throwable $ignore) {}
                }

                return [
                    'success'         => true,
                    'queued_outbox'   => false,
                    'mongo_id'        => $mongoId,
                    'upserted'        => $res->getUpsertedCount() > 0,
                    'matched'         => $res->getMatchedCount() > 0,
                    'idempotency_key' => $tagIdemp,
                ];
            } catch (\Throwable $e) {
                $errSanitized = self::sanitizeText($e->getMessage(), $cfg['password']);
                error_log('[SIGMURH Mongo sincronizarNotificacionDocumental] ' . $errSanitized);
                $docForOutbox = $notifDoc;
                $docForOutbox['lecturas'] = [];
                $queued = self::enqueueOutbox($pdo, $idCentro, 'notificaciones', $tagIdemp, $filtroIdemp, $docForOutbox, $errSanitized);
                return [
                    'success'         => false,
                    'queued_outbox'   => $queued,
                    'idempotency_key' => $tagIdemp,
                    'error'           => $errSanitized,
                ];
            }
        }

        /**
         * Actualiza en MongoDB el resultado real o simulado (dry-run) del despacho push FCM
         * diferenciando claramente entre 'aceptada_fcm', 'simulado_dry_run', 'sin_destinatarios' y 'fallo_envio'.
         */
        public static function registrarDespachoPushDocumental(?PDO $pdo, int $idCentro, ?int $idNotifMysql, array $resumenPush): bool
        {
            if (!self::connect() || $idCentro <= 0) {
                return false;
            }

            try {
                $col = self::getCollection('notificaciones');
                if (!$col) {
                    return false;
                }

                $filtro = ['id_centro' => $idCentro];
                if ($idNotifMysql !== null && $idNotifMysql > 0) {
                    $filtro['id_notificacion_mysql'] = $idNotifMysql;
                } elseif (!empty($resumenPush['tag_idempotencia'])) {
                    $filtro['metadata_academica.tag_idempotencia'] = (string)$resumenPush['tag_idempotencia'];
                } else {
                    return false;
                }

                $estadoEnvio = (string)($resumenPush['estado_envio'] ?? 'enviada');
                $despachoDoc = [
                    'modo'                      => (string)($resumenPush['modo'] ?? 'real'),
                    'estado_despacho'           => $estadoEnvio,
                    'usuarios_elegibles'        => (int)($resumenPush['usuarios_elegibles'] ?? 0),
                    'total_tokens'              => (int)($resumenPush['dispositivos_seleccionados'] ?? 0),
                    'dispositivos_excluidos'    => (int)($resumenPush['dispositivos_excluidos'] ?? 0),
                    'exitosos'                  => (int)($resumenPush['exitosos'] ?? 0),
                    'fallidos'                  => (int)($resumenPush['fallidos'] ?? 0),
                    'tokens_enmascarados'       => array_values($resumenPush['tokens_enmascarados'] ?? []),
                    'tokens_invalidos_purgados' => array_values($resumenPush['tokens_invalidos_purgados'] ?? []),
                    'fecha_despacho'            => self::toBsonDate(),
                ];

                $col->updateMany(
                    $filtro,
                    [
                        '$set' => [
                            'estado_envio'  => $estadoEnvio,
                            'despacho_push' => $despachoDoc,
                        ],
                    ]
                );
                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }

        /**
         * Registra la lectura confirmada por un usuario dentro de SIGMURH (distinta de la aceptación de FCM)
         */
        public static function registrarLecturaNotificacion(
            ?PDO $pdo,
            int $idCentro,
            int $idUsuario,
            string $nombreUsuario,
            ?int $idNotificacionMysql = null,
            ?int $idAlertaMysql = null
        ): bool {
            if (!self::connect() || $idCentro <= 0 || $idUsuario <= 0) {
                return false;
            }

            try {
                $col = self::getCollection('notificaciones');
                if (!$col) {
                    return false;
                }

                $orConditions = [];
                if ($idNotificacionMysql !== null && $idNotificacionMysql > 0) {
                    $orConditions[] = ['id_notificacion_mysql' => $idNotificacionMysql];
                }
                if ($idAlertaMysql !== null && $idAlertaMysql > 0) {
                    $orConditions[] = ['metadata.id_alerta_mysql' => $idAlertaMysql];
                }
                if (empty($orConditions)) {
                    return false;
                }

                $filtro = [
                    'id_centro' => $idCentro,
                    '$or'       => $orConditions,
                    'lecturas.id_usuario' => ['$ne' => $idUsuario],
                ];

                $col->updateMany(
                    $filtro,
                    [
                        '$push' => [
                            'lecturas' => [
                                'id_usuario'     => $idUsuario,
                                'nombre_usuario' => $nombreUsuario,
                                'canal_lectura'  => 'sigmurh_app',
                                'fecha_lectura'  => self::toBsonDate(),
                            ],
                        ],
                    ]
                );
                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }

        /**
         * Marca como resuelta una notificación documental en MongoDB cuando se atiende en MySQL
         */
        public static function marcarNotificacionResueltaDocumental(
            ?PDO $pdo,
            int $idCentro,
            ?int $idNotifMysql = null,
            ?int $idAlertaMysql = null,
            ?string $modulo = null,
            ?int $idRelacionado = null,
            string $motivo = 'Condición operativa normalizada en MySQL'
        ): bool {
            if (!self::connect() || $idCentro <= 0) {
                return false;
            }

            try {
                $col = self::getCollection('notificaciones');
                if (!$col) {
                    return false;
                }

                $filtro = ['id_centro' => $idCentro];
                if ($idNotifMysql !== null && $idNotifMysql > 0) {
                    $filtro['id_notificacion_mysql'] = $idNotifMysql;
                } elseif ($idAlertaMysql !== null && $idAlertaMysql > 0) {
                    $filtro['metadata.id_alerta_mysql'] = $idAlertaMysql;
                } elseif ($modulo !== null && $idRelacionado !== null && $idRelacionado > 0) {
                    $filtro['metadata.modulo'] = $modulo;
                    $filtro['metadata.id_relacionado'] = $idRelacionado;
                } else {
                    return false;
                }

                $col->updateMany(
                    $filtro,
                    [
                        '$set' => [
                            'metadata.estado_operativo' => 'resuelta',
                            'metadata.fecha_resolucion' => self::toBsonDate(),
                            'metadata.motivo_resolucion'=> $motivo,
                        ],
                    ]
                );
                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }

        /**
         * Respaldo de lectura documental sobre la tabla `mongo_outbox` cuando el hosting compartido
         * no tiene `ext-mongodb` ni `MONGO_DATA_API_URL` habilitados aún: permite consultar los documentos
         * BSON/JSON registrados en el centro sin perder visibilidad de eventos ni notificaciones.
         */
        private static function fetchOutboxDocuments(int $idCentro, string $coleccion, int $limit = 100): array
        {
            try {
                require_once dirname(__DIR__) . '/config/database.php';
                $pdo = \Database::getConnection();
                if (!self::outboxTableExists($pdo)) {
                    return [];
                }
                $stmt = $pdo->prepare("
                    SELECT id_outbox, id_centro, documento_json, fecha_creacion
                    FROM mongo_outbox
                    WHERE id_centro = :c AND coleccion = :col
                    ORDER BY id_outbox DESC
                    LIMIT :lim
                ");
                $stmt->bindValue(':c', $idCentro, PDO::PARAM_INT);
                $stmt->bindValue(':col', $coleccion, PDO::PARAM_STR);
                $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
                $stmt->execute();
                $docs = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $decoded = json_decode((string)$row['documento_json'], true);
                    if (!is_array($decoded)) {
                        continue;
                    }
                    $decoded['_id'] = $decoded['_id'] ?? ('outbox_' . $row['id_outbox']);
                    $decoded = self::normalizeBsonDocument(self::restoreFromJsonOutbox($decoded));
                    if (empty($decoded['timestamp']) && !empty($row['fecha_creacion'])) {
                        $decoded['timestamp'] = $row['fecha_creacion'];
                    }
                    if (empty($decoded['fecha_creacion']) && !empty($row['fecha_creacion'])) {
                        $decoded['fecha_creacion'] = $row['fecha_creacion'];
                    }
                    $docs[] = $decoded;
                }
                return $docs;
            } catch (\Throwable $ignore) {
                return [];
            }
        }

        /**
         * Consulta eventos y notificaciones documentales en MongoDB vinculados a una entidad relacional de MySQL
         */
        public static function consultarPorEntidadRelacional(int $idCentro, string $tipoEntidad, int $idEntidad, int $limit = 20): array
        {
            $resultado = [
                'connected'      => false,
                'eventos'        => [],
                'notificaciones' => [],
            ];

            if ($idCentro <= 0 || $idEntidad <= 0) {
                return $resultado;
            }

            // Mapear posibles variantes de nombre de entidad (ej. refaccion / refacciones)
            $variantesTipo = [$tipoEntidad];
            if ($tipoEntidad === 'refacciones' || $tipoEntidad === 'refaccion') {
                $variantesTipo = ['refacciones', 'refaccion', 'inventario'];
            } elseif ($tipoEntidad === 'unidades' || $tipoEntidad === 'unidad') {
                $variantesTipo = ['unidades', 'unidad', 'mantenimiento', 'servicios_mecanicos'];
            } elseif ($tipoEntidad === 'herramientas' || $tipoEntidad === 'herramienta') {
                $variantesTipo = ['herramientas', 'herramienta', 'prestamos_herramientas'];
            }

            if (!self::connect()) {
                // Fallback de lectura documental desde mongo_outbox cuando Atlas directo está desconectado
                foreach (self::fetchOutboxDocuments($idCentro, 'eventos_sigmurh', 100) as $ev) {
                    $refTipo = strtolower((string)($ev['referencia_relacional']['tipo_entidad'] ?? ''));
                    $refId = (int)($ev['referencia_relacional']['id_entidad'] ?? 0);
                    $match = (in_array($refTipo, $variantesTipo, true) && $refId === $idEntidad)
                        || (int)($ev['detalles']['id_herramienta'] ?? 0) === $idEntidad
                        || (int)($ev['detalles']['id_refaccion'] ?? 0) === $idEntidad
                        || (int)($ev['detalles']['id_unidad'] ?? 0) === $idEntidad;
                    if ($match) {
                        $resultado['eventos'][] = $ev;
                        if (count($resultado['eventos']) >= $limit) break;
                    }
                }
                foreach (self::fetchOutboxDocuments($idCentro, 'notificaciones', 100) as $nt) {
                    $mod = strtolower((string)($nt['metadata']['modulo'] ?? ''));
                    $relId = (int)($nt['metadata']['id_relacionado'] ?? 0);
                    $match = (in_array($mod, $variantesTipo, true) && $relId === $idEntidad)
                        || (int)($nt['metadata']['id_herramienta'] ?? 0) === $idEntidad;
                    if ($match) {
                        $resultado['notificaciones'][] = $nt;
                        if (count($resultado['notificaciones']) >= $limit) break;
                    }
                }
                $resultado['outbox_fallback'] = true;
                return $resultado;
            }

            $resultado['connected'] = true;

            try {
                $colEv = self::getCollection('eventos_sigmurh');
                if ($colEv) {
                    $filtroEv = [
                        'id_centro' => $idCentro,
                        '$or' => [
                            [
                                'referencia_relacional.tipo_entidad' => ['$in' => $variantesTipo],
                                'referencia_relacional.id_entidad'   => $idEntidad,
                            ],
                            [
                                'detalles.id_herramienta' => $idEntidad,
                            ],
                            [
                                'detalles.id_refaccion' => $idEntidad,
                            ],
                            [
                                'detalles.id_unidad' => $idEntidad,
                            ],
                        ],
                    ];
                    $cursorEv = $colEv->find($filtroEv, ['sort' => ['timestamp' => -1, '_id' => -1], 'limit' => $limit]);
                    foreach ($cursorEv as $doc) {
                        $resultado['eventos'][] = self::normalizeBsonDocument($doc);
                    }
                }

                $colNot = self::getCollection('notificaciones');
                if ($colNot) {
                    $filtroNot = [
                        'id_centro' => $idCentro,
                        '$or' => [
                            [
                                'metadata.modulo'         => ['$in' => $variantesTipo],
                                'metadata.id_relacionado' => $idEntidad,
                            ],
                            [
                                'metadata.id_herramienta' => $idEntidad,
                            ],
                        ],
                    ];
                    $cursorNot = $colNot->find($filtroNot, ['sort' => ['fecha_creacion' => -1, '_id' => -1], 'limit' => $limit]);
                    foreach ($cursorNot as $doc) {
                        $resultado['notificaciones'][] = self::normalizeBsonDocument($doc);
                    }
                }
            } catch (\Throwable $e) {
                $cfg = self::getConfig();
                error_log('[SIGMURH Mongo consultarPorEntidadRelacional] ' . self::sanitizeText($e->getMessage(), $cfg['password']));
            }

            return $resultado;
        }

        /**
         * Obtiene el listado de eventos y notificaciones documentales del centro activo con filtros
         */
        public static function consultarFeedHibridoCentro(int $idCentro, array $filtros = [], int $idUsuarioActual = 0): array
        {
            $response = [
                'connected'      => false,
                'eventos'        => [],
                'notificaciones' => [],
            ];

            if ($idCentro <= 0) {
                return $response;
            }

            $categoria = isset($filtros['categoria']) && $filtros['categoria'] !== '' && $filtros['categoria'] !== 'todas'
                ? strtolower(trim((string)$filtros['categoria']))
                : null;
            $estado = isset($filtros['estado']) && $filtros['estado'] !== '' && $filtros['estado'] !== 'todos'
                ? strtolower(trim((string)$filtros['estado']))
                : null;
            $fechaDesde = !empty($filtros['fecha_desde']) ? (string)$filtros['fecha_desde'] : null;
            $fechaHasta = !empty($filtros['fecha_hasta']) ? (string)$filtros['fecha_hasta'] : null;
            $limit = isset($filtros['limit']) ? max(5, min(100, (int)$filtros['limit'])) : 40;

            if (!self::connect()) {
                $response['eventos'] = array_slice(self::fetchOutboxDocuments($idCentro, 'eventos_sigmurh', $limit), 0, $limit);
                $response['notificaciones'] = array_slice(self::fetchOutboxDocuments($idCentro, 'notificaciones', $limit), 0, $limit);
                $response['outbox_fallback'] = true;
                return $response;
            }

            $response['connected'] = true;

            try {
                // 1. Consultar eventos_sigmurh
                $colEv = self::getCollection('eventos_sigmurh');
                if ($colEv) {
                    $queryEv = ['id_centro' => $idCentro];
                    if ($categoria !== null) {
                        if ($categoria === 'refacciones' || $categoria === 'refaccion' || $categoria === 'inventario') {
                            $queryEv['categoria'] = ['$in' => ['refacciones', 'refaccion', 'inventario']];
                        } elseif ($categoria === 'unidades' || $categoria === 'unidad') {
                            $queryEv['categoria'] = ['$in' => ['unidades', 'unidad', 'mantenimiento']];
                        } elseif ($categoria === 'herramientas' || $categoria === 'herramienta') {
                            $queryEv['categoria'] = ['$in' => ['herramientas', 'herramienta']];
                        } else {
                            $queryEv['categoria'] = $categoria;
                        }
                    }

                    $cursorEv = $colEv->find($queryEv, ['sort' => ['timestamp' => -1, '_id' => -1], 'limit' => $limit]);
                    foreach ($cursorEv as $doc) {
                        $norm = self::normalizeBsonDocument($doc);
                        $tsStr = (string)($norm['timestamp'] ?? '');
                        if ($fechaDesde && $tsStr !== '' && substr($tsStr, 0, 10) < $fechaDesde) {
                            continue;
                        }
                        if ($fechaHasta && $tsStr !== '' && substr($tsStr, 0, 10) > $fechaHasta) {
                            continue;
                        }
                        $response['eventos'][] = $norm;
                    }
                }

                // 2. Consultar notificaciones documentales
                $colNot = self::getCollection('notificaciones');
                if ($colNot) {
                    $queryNot = ['id_centro' => $idCentro];
                    if ($categoria !== null) {
                        if ($categoria === 'refacciones' || $categoria === 'refaccion' || $categoria === 'inventario') {
                            $queryNot['metadata.modulo'] = ['$in' => ['refacciones', 'refaccion', 'inventario']];
                        } elseif ($categoria === 'unidades' || $categoria === 'unidad') {
                            $queryNot['metadata.modulo'] = ['$in' => ['unidades', 'unidad', 'mantenimiento', 'servicios_mecanicos']];
                        } elseif ($categoria === 'herramientas' || $categoria === 'herramienta') {
                            $queryNot['metadata.modulo'] = ['$in' => ['herramientas', 'herramienta', 'prestamos_herramientas']];
                        } else {
                            $queryNot['metadata.modulo'] = $categoria;
                        }
                    }

                    if ($estado !== null) {
                        if ($estado === 'resuelta' || $estado === 'resueltas') {
                            $queryNot['metadata.estado_operativo'] = 'resuelta';
                        } elseif ($estado === 'activa' || $estado === 'activas') {
                            $queryNot['metadata.estado_operativo'] = ['$ne' => 'resuelta'];
                        } else {
                            $queryNot['estado_envio'] = $estado;
                        }
                    }

                    $cursorNot = $colNot->find($queryNot, ['sort' => ['fecha_creacion' => -1, '_id' => -1], 'limit' => $limit]);
                    foreach ($cursorNot as $doc) {
                        $norm = self::normalizeBsonDocument($doc);
                        $fcStr = (string)($norm['fecha_creacion'] ?? '');
                        if ($fechaDesde && $fcStr !== '' && substr($fcStr, 0, 10) < $fechaDesde) {
                            continue;
                        }
                        if ($fechaHasta && $fcStr !== '' && substr($fcStr, 0, 10) > $fechaHasta) {
                            continue;
                        }

                        // Evaluar estado de lectura para el usuario autenticado
                        $leidaUsuario = false;
                        if ($idUsuarioActual > 0 && !empty($norm['lecturas']) && is_array($norm['lecturas'])) {
                            foreach ($norm['lecturas'] as $lec) {
                                if ((int)($lec['id_usuario'] ?? 0) === $idUsuarioActual) {
                                    $leidaUsuario = true;
                                    break;
                                }
                            }
                        }
                        $norm['leida_por_usuario_actual'] = $leidaUsuario;
                        $norm['total_lecturas'] = is_array($norm['lecturas'] ?? null) ? count($norm['lecturas']) : 0;
                        $response['notificaciones'][] = $norm;
                    }
                }
            } catch (\Throwable $e) {
                $cfg = self::getConfig();
                error_log('[SIGMURH Mongo consultarFeedHibridoCentro] ' . self::sanitizeText($e->getMessage(), $cfg['password']));
            }

            return $response;
        }

        /**
         * Ejecuta agregaciones analíticas reales en MongoDB Atlas para obtener indicadores (KPIs)
         * respetando estrictamente los permisos del centro activo.
         */
        public static function obtenerIndicadoresAgregados(int $idCentro, bool $esAdminSistema = false): array
        {
            $indicadores = [
                'connected'               => false,
                'id_centro_consultado'    => $idCentro,
                'eventos_por_categoria'   => [],
                'notificaciones_por_estado'=> [],
                'alertas_por_centro'      => [],
                'incidencias_recientes'   => [],
                'totales'                 => [
                    'eventos_centro'        => 0,
                    'notificaciones_centro' => 0,
                    'evidencias_centro'     => 0,
                ],
            ];

            if ($idCentro <= 0) {
                return $indicadores;
            }

            if (!self::connect()) {
                $evs = self::fetchOutboxDocuments($idCentro, 'eventos_sigmurh', 200);
                $nots = self::fetchOutboxDocuments($idCentro, 'notificaciones', 200);
                $indicadores['totales']['eventos_centro'] = count($evs);
                $indicadores['totales']['notificaciones_centro'] = count($nots);
                $catMap = [];
                foreach ($evs as $ev) {
                    $cat = (string)($ev['categoria'] ?? 'general');
                    $catMap[$cat] = ($catMap[$cat] ?? 0) + 1;
                }
                foreach ($catMap as $c => $cnt) {
                    $indicadores['eventos_por_categoria'][] = ['categoria' => $c, 'total_eventos' => $cnt, 'ultimo_evento' => null];
                }
                foreach (array_slice($evs, 0, 6) as $ev) {
                    $indicadores['incidencias_recientes'][] = [
                        '_id' => $ev['_id'] ?? '',
                        'id_centro' => $idCentro,
                        'categoria' => $ev['categoria'] ?? '',
                        'tipo_evento' => $ev['tipo_evento'] ?? '',
                        'timestamp' => $ev['timestamp'] ?? '',
                        'actor_nombre' => $ev['actor']['nombre'] ?? 'Sistema',
                        'actor_rol' => $ev['actor']['rol'] ?? '',
                        'referencia_relacional' => $ev['referencia_relacional'] ?? [],
                        'detalles' => $ev['detalles'] ?? [],
                        'origen' => 'mongo_outbox_local',
                    ];
                }
                $indicadores['outbox_fallback'] = true;
                return $indicadores;
            }

            $indicadores['connected'] = true;

            try {
                $colEv = self::getCollection('eventos_sigmurh');
                $colNot = self::getCollection('notificaciones');
                $colEvi = self::getCollection('evidencias_servicios');

                if ($colEv) {
                    $indicadores['totales']['eventos_centro'] = $colEv->countDocuments(['id_centro' => $idCentro]);

                    // Agregación 1: Eventos por categoría en el centro activo
                    $aggCat = $colEv->aggregate([
                        ['$match' => ['id_centro' => $idCentro]],
                        ['$group' => [
                            '_id'           => '$categoria',
                            'total_eventos' => ['$sum' => 1],
                            'ultimo_evento' => ['$max' => '$timestamp'],
                        ]],
                        ['$sort' => ['total_eventos' => -1]],
                    ]);
                    foreach ($aggCat as $row) {
                        $norm = self::normalizeBsonDocument($row);
                        $indicadores['eventos_por_categoria'][] = [
                            'categoria'     => (string)($norm['_id'] ?? 'sin_categoria'),
                            'total_eventos' => (int)($norm['total_eventos'] ?? 0),
                            'ultimo_evento' => $norm['ultimo_evento'] ?? null,
                        ];
                    }

                    // Incidencias / eventos recientes del centro
                    $cursorRec = $colEv->find(
                        ['id_centro' => $idCentro],
                        ['sort' => ['timestamp' => -1, '_id' => -1], 'limit' => 6]
                    );
                    foreach ($cursorRec as $doc) {
                        $norm = self::normalizeBsonDocument($doc);
                        $indicadores['incidencias_recientes'][] = [
                            '_id'                   => $norm['_id'] ?? '',
                            'id_centro'             => $norm['id_centro'] ?? $idCentro,
                            'categoria'             => $norm['categoria'] ?? '',
                            'tipo_evento'           => $norm['tipo_evento'] ?? '',
                            'timestamp'             => $norm['timestamp'] ?? '',
                            'actor_nombre'          => $norm['actor']['nombre'] ?? 'Sistema',
                            'actor_rol'             => $norm['actor']['rol'] ?? '',
                            'referencia_relacional' => $norm['referencia_relacional'] ?? [],
                            'detalles'              => $norm['detalles'] ?? [],
                            'origen'                => $norm['origen'] ?? ($norm['metadata_academica']['entorno'] ?? 'sigmurh'),
                        ];
                    }
                }

                if ($colNot) {
                    $indicadores['totales']['notificaciones_centro'] = $colNot->countDocuments(['id_centro' => $idCentro]);

                    // Agregación 2: Notificaciones por estado de envío y lectura en el centro activo
                    $aggEst = $colNot->aggregate([
                        ['$match' => ['id_centro' => $idCentro]],
                        ['$group' => [
                            '_id'             => '$estado_envio',
                            'total'           => ['$sum' => 1],
                            'tokens_exitosos' => ['$sum' => ['$ifNull' => ['$despacho_push.exitosos', 0]]],
                            'total_lecturas'  => ['$sum' => ['$size' => ['$ifNull' => ['$lecturas', []]]]],
                        ]],
                        ['$sort' => ['total' => -1]],
                    ]);
                    foreach ($aggEst as $row) {
                        $norm = self::normalizeBsonDocument($row);
                        $indicadores['notificaciones_por_estado'][] = [
                            'estado_envio'    => (string)($norm['_id'] ?? 'desconocido'),
                            'total'           => (int)($norm['total'] ?? 0),
                            'tokens_exitosos' => (int)($norm['tokens_exitosos'] ?? 0),
                            'total_lecturas'  => (int)($norm['total_lecturas'] ?? 0),
                        ];
                    }

                    // Agregación 3: Alertas/Notificaciones por centro (restringido al centro del usuario salvo admin_sistema)
                    $matchCentros = $esAdminSistema ? [] : ['id_centro' => $idCentro];
                    $pipeCentros = [];
                    if (!empty($matchCentros)) {
                        $pipeCentros[] = ['$match' => $matchCentros];
                    }
                    $pipeCentros[] = [
                        '$group' => [
                            '_id'                  => '$id_centro',
                            'total_notificaciones' => ['$sum' => 1],
                            'tipos_alerta'         => ['$addToSet' => '$tipo'],
                        ],
                    ];
                    $pipeCentros[] = ['$sort' => ['total_notificaciones' => -1]];

                    $aggCen = $colNot->aggregate($pipeCentros);
                    foreach ($aggCen as $row) {
                        $norm = self::normalizeBsonDocument($row);
                        $indicadores['alertas_por_centro'][] = [
                            'id_centro'            => (int)($norm['_id'] ?? 0),
                            'total_notificaciones' => (int)($norm['total_notificaciones'] ?? 0),
                            'tipos_alerta'         => $norm['tipos_alerta'] ?? [],
                        ];
                    }
                }

                if ($colEvi) {
                    $indicadores['totales']['evidencias_centro'] = $colEvi->countDocuments(['id_centro' => $idCentro]);
                }
            } catch (\Throwable $e) {
                $cfg = self::getConfig();
                error_log('[SIGMURH Mongo obtenerIndicadoresAgregados] ' . self::sanitizeText($e->getMessage(), $cfg['password']));
            }

            return $indicadores;
        }

        public static function consultarHistorialEntidad(int $idCentro, string $tipoEntidad, int $idEntidad, int $limit = 20): array
        {
            return self::consultarPorEntidadRelacional($idCentro, $tipoEntidad, $idEntidad, $limit);
        }

        public static function procesarOutboxPendiente(PDO $pdo, int $limit = 25): array
        {
            return self::syncOutbox($pdo, $limit);
        }
    }
}

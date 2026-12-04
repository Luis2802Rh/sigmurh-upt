<?php
/**
 * Configuración de entorno y rutas dinámicas — SIGMURH
 *
 * NOTA:
 *   - Las credenciales de Base de Datos se configuran en `api/config/secrets.php`
 *     o en `api/config/database.php`.
 *   - Las URLs base se detectan automáticamente según el dominio y carpeta donde
 *     esté alojado el proyecto (raíz `/` o cualquier subcarpeta `/sigmurh`).
 */

require_once __DIR__ . '/paths.php';
require_once __DIR__ . '/database.php';

$profiles = Database::getProfiles();
$activeProfile = Database::resolveActiveProfileName($profiles);

if ($activeProfile === 'local') {
    $detectedEnv = 'development';
    $envProfile  = 'local_dev';
} elseif ($activeProfile === 'staging') {
    $detectedEnv = 'staging';
    $envProfile  = 'staging_env';
} else {
    $detectedEnv = 'production';
    $envProfile  = 'production_env';
}

$isLocal   = ($detectedEnv === 'development');
$isStaging = ($detectedEnv === 'staging');
$isProd    = ($detectedEnv === 'production');

// Autodetección portable de carpeta base ('' en raíz '/' o '/subcarpeta' donde se instale)
$explicitBasePath = getenv('APP_BASE_PATH');
$appFolder = sigmurhDetectBasePath(($explicitBasePath !== false && $explicitBasePath !== '') ? (string)$explicitBasePath : null);

$optionalSecrets = [];
$optionalSecretsFile = __DIR__ . '/secrets.php';
if (is_file($optionalSecretsFile)) {
    $loadedOpt = require $optionalSecretsFile;
    if (is_array($loadedOpt)) {
        $optionalSecrets = $loadedOpt;
    }
}

$isHttps = sigmurhIsHttpsRequest(!$isLocal);
$rawHttpHost = $_SERVER['HTTP_HOST'] ?? '';
$cleanHttpHost = sigmurhSanitizeHost($rawHttpHost, '');

// Si se ejecuta desde CLI (ej. cron), puede tomarse PUBLIC_SERVER_URL de secrets.php o entorno
$configuredPublicUrl = trim((string)(getenv('PUBLIC_SERVER_URL') ?: ($optionalSecrets['PUBLIC_SERVER_URL'] ?? '')));

if ($cleanHttpHost !== '') {
    $scheme = $isHttps ? 'https' : ($isLocal ? 'http' : 'https');
    $publicServerUrl = $scheme . '://' . $cleanHttpHost . $appFolder;
} elseif ($configuredPublicUrl !== '') {
    $publicServerUrl = rtrim($configuredPublicUrl, '/');
} else {
    $publicServerUrl = 'http://localhost' . $appFolder;
}
$publicServerUrl = rtrim($publicServerUrl, '/');

// Claves opcionales (solo si se configuran en variables de entorno o en api/config/secrets.php)
$geminiKey = getenv('GEMINI_API_KEY') ?: (string)($optionalSecrets['GEMINI_API_KEY'] ?? '');
$firebaseProjectId = getenv('FIREBASE_PROJECT_ID') ?: (string)($optionalSecrets['FIREBASE_PROJECT_ID'] ?? '');

$rawAllowOutbox = getenv('CRON_ALLOW_OUTBOX_WORKER');
if ($rawAllowOutbox === false || $rawAllowOutbox === '') {
    $rawAllowOutbox = $optionalSecrets['CRON_ALLOW_OUTBOX_WORKER'] ?? true;
}
$allowOutboxWorker = is_bool($rawAllowOutbox)
    ? $rawAllowOutbox
    : in_array(strtolower(trim((string)$rawAllowOutbox)), ['1', 'true', 'yes', 'on'], true);

$rawDryRun = getenv('SIGMURH_FCM_DRY_RUN');
if ($rawDryRun === false || $rawDryRun === '') {
    $rawDryRun = $optionalSecrets['SIGMURH_FCM_DRY_RUN'] ?? ($firebaseProjectId === '');
}
$fcmDryRun = is_bool($rawDryRun)
    ? $rawDryRun
    : in_array(strtolower(trim((string)$rawDryRun)), ['1', 'true', 'yes', 'on'], true);

return [
    'env'         => $detectedEnv,
    'env_profile' => $envProfile,
    'is_local'    => $isLocal,
    'is_staging'  => $isStaging,
    'is_prod'     => $isProd,
    'timezone'    => 'America/Mexico_City',
    'GEMINI_API_KEY' => $geminiKey,
    'app_folder'  => $appFolder,
    'urls' => [
        'server_url'       => $publicServerUrl,
        'frontend_url'     => $publicServerUrl . '/frontend/',
        'api_base_url'     => $publicServerUrl . '/api/services/',
        'uploads_url'      => $publicServerUrl . '/uploads/',
        'api_uploads_url'  => $publicServerUrl . '/api/uploads/',
    ],
    'db_local'   => $profiles['local'],
    'db_staging' => $profiles['staging'],
    'db_prod'    => $profiles['production'],
    'fcm_policy' => [
        'dry_run'             => $fcmDryRun,
        'forbid_prod_project' => false,
        'prod_project_id'     => $firebaseProjectId,
        'staging_project_id'  => $firebaseProjectId,
    ],
    'cron_policy' => [
        'allow_outbox_worker' => $allowOutboxWorker,
    ],
];

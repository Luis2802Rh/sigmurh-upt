<?php
/**
 * Configuración Multi-Entorno Firebase Cloud Messaging (FCM HTTP v1) — SIGMURH
 *
 * NOTA: Firebase es OPCIONAL. Si no configuras un proyecto Firebase, el sistema
 * opera normalmente con su centro interno de alertas en MySQL (modo `dry_run = true`).
 *
 * ¿Dónde configurar Firebase si deseas notificaciones Push reales?
 *   1. En `api/config/secrets.php`, define:
 *      - `'FIREBASE_PROJECT_ID' => 'tu-project-id'`
 *      - `'FIREBASE_SERVICE_ACCOUNT_PATH' => '/ruta/fuera/de/public_html/firebase-service-account.json'`
 *      - `'SIGMURH_FCM_DRY_RUN' => false`
 *   2. Consulta la plantilla de estructura en `api/config/firebase-service-account.example.json`.
 */

$envConfig = require __DIR__ . '/env.php';
$envName   = $envConfig['env'] ?? 'production';
$isStaging = ($envName === 'staging');

$secrets = [];
$secretsFile = __DIR__ . '/secrets.php';
if (is_file($secretsFile)) {
    $loaded = require $secretsFile;
    if (is_array($loaded)) {
        $secrets = $loaded;
    }
}

$frontendBaseUrl = $envConfig['urls']['frontend_url'] ?? 'http://localhost/frontend/';

// ID del proyecto en Google Firebase Console (vacío hasta que el administrador lo configure)
$projectId = trim((string)(getenv('FIREBASE_PROJECT_ID') ?: ($secrets['FIREBASE_PROJECT_ID'] ?? '')));

// Ruta al JSON de cuenta de servicio (se recomienda ubicarlo FUERA del DocumentRoot público)
$saPath = trim((string)(getenv('FIREBASE_SERVICE_ACCOUNT_PATH') ?: ($secrets['FIREBASE_SERVICE_ACCOUNT_PATH'] ?? '')));
if ($saPath !== '') {
    $saPath = str_replace('\\', '/', $saPath);
}

if ($saPath === '') {
    require_once __DIR__ . '/paths.php';
    $candidates = array_merge(
        sigmurhResolvePrivateCandidates('sigmurh_secrets', 'firebase-service-account.json'),
        [sigmurhProjectRoot() . '/sigmurh_secrets/firebase-service-account.json']
    );
    foreach ($candidates as $cand) {
        if (@is_readable($cand) || (@file_exists($cand) && @file_get_contents($cand) !== false)) {
            $saPath = $cand;
            break;
        }
    }
    if ($saPath === '') {
        $saPath = $candidates[0] ?? (sigmurhProjectRoot() . '/../sigmurh_secrets/firebase-service-account.json');
    }
}

$hasConfiguredProject = ($projectId !== '');
$dryRun = !$hasConfiguredProject || (bool)($envConfig['fcm_policy']['dry_run'] ?? true);

return [
    'env'                  => $envName,
    'project_id'           => $projectId,
    'service_account_path' => $saPath,
    'frontend_base_url'    => $frontendBaseUrl,
    'push_enabled'         => $hasConfiguredProject && !$dryRun,
    'dry_run'              => $dryRun,
    'force_dry_run'        => !$hasConfiguredProject,
];

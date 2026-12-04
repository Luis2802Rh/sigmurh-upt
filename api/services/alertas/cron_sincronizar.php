<?php
/**
 * GET/POST /api/services/alertas/cron_sincronizar.php
 * CLI: php api/services/alertas/cron_sincronizar.php
 *
 * Endpoint autónomo para ejecución en cPanel Cron Job / Cron de servidor.
 * Sincroniza alertas de unidades, herramientas y refacciones,
 * y despacha notificaciones Push en tiempo real vía Google FCM HTTP v1.
 */

// Si se ejecuta por línea de comandos (CLI) o por HTTP
$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    // CORS básico para peticiones HTTP. No se refleja el origen: el cron usa
    // un secreto compartido (header X-Sigmurh-Cron-Secret), no cookies.
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Sigmurh-Cron-Secret');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

require_once __DIR__ . '/../../core/polyfills.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../core/notification_dispatcher.php';

// --- Protección del cron cuando se invoca por HTTP ---
// Preferencia: ejecutar por CLI (php api/services/alertas/cron_sincronizar.php).
// Si el hosting solo permite HTTP, se exige el secreto compartido
// SIGMURH_CRON_SECRET (env >> secrets.php) en el header X-Sigurh-Cron-Secret.
if (!$isCli) {
    $cronSecret = getenv('SIGMURH_CRON_SECRET') ?: '';
    if ($cronSecret === '') {
        $secretsFile = __DIR__ . '/../../config/secrets.php';
        if (is_file($secretsFile)) {
            $loadedSecrets = require $secretsFile;
            if (is_array($loadedSecrets) && !empty($loadedSecrets['SIGMURH_CRON_SECRET']) && is_string($loadedSecrets['SIGMURH_CRON_SECRET'])) {
                $cronSecret = $loadedSecrets['SIGMURH_CRON_SECRET'];
            }
        }
    }

    $provided = $_SERVER['HTTP_X_SIGMURH_CRON_SECRET'] ?? '';
    if ($cronSecret === '' || $provided === '' || !hash_equals($cronSecret, $provided)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success' => false,
            'message' => 'Acceso denegado al cron de sincronización. Usa ejecución por CLI o envía el header X-Sigmurh-Cron-Secret correcto.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

try {
    // Mutex no bloqueante para impedir solapamiento de ejecuciones concurrentes de cron en producción
    $cronLockCandidates = [
        rtrim((string)sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sigmurh_cron_sincronizar.lock',
        __DIR__ . '/../../logs/sigmurh_cron_sincronizar.lock',
    ];
    $cronLockFp = false;
    foreach ($cronLockCandidates as $candLock) {
        $fp = @fopen($candLock, 'c+');
        if ($fp !== false) {
            $cronLockFp = $fp;
            break;
        }
    }
    if (!$cronLockFp || !@flock($cronLockFp, LOCK_EX | LOCK_NB)) {
        if ($cronLockFp) {
            @fclose($cronLockFp);
        }
        $skipResp = [
            'success' => true,
            'skipped_concurrent_run' => true,
            'message' => 'Otra instancia de cron_sincronizar se encuentra en ejecución. Ciclo omitido de forma segura.',
            'timestamp' => date('Y-m-d H:i:s'),
        ];
        if ($isCli) {
            echo "[CRON SIGMURH] " . date('Y-m-d H:i:s') . " - SKIP CONCURRENT" . PHP_EOL;
        } else {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode($skipResp, JSON_UNESCAPED_UNICODE);
        }
        exit(0);
    }

    $pdo = Database::getConnection();
    $modulos = [];
    $log = [];

    // 1. Sincronizar alertas de Herramientas (dañadas, extraviadas, en mantenimiento)
    try {
        sincronizarAlertasHerramientas($pdo);
        $modulos[] = 'herramientas';
        $log['herramientas'] = 'OK';
    } catch (\Throwable $e) {
        $log['herramientas_error'] = $e->getMessage();
        error_log("Cron Error (herramientas): " . $e->getMessage());
    }

    // 2. Sincronizar alertas de Refacciones (stock bajo y reabastecidas)
    try {
        resolverAlertasStockBajo($pdo);
        $generadas = generarAlertasStockBajo($pdo);
        $modulos[] = 'refacciones';
        $log['refacciones'] = "OK ($generadas alertas de stock procesadas)";
    } catch (\Throwable $e) {
        $log['refacciones_error'] = $e->getMessage();
        error_log("Cron Error (refacciones): " . $e->getMessage());
    }

    // 3. Sincronizar alertas de Unidades (horas, km, tiempo)
    try {
        sincronizarAlertasUnidades($pdo);
        $modulos[] = 'unidades';
        $log['unidades'] = 'OK';
    } catch (\Throwable $e) {
        $log['unidades_error'] = $e->getMessage();
        error_log("Cron Error (unidades): " . $e->getMessage());
    }

    // 4. Despachar cola de notificaciones push pendientes vía Google FCM HTTP v1
    $dispatchSummary = ['processed' => 0, 'sent' => 0, 'failed' => 0];
    try {
        $dispatcher = new NotificationDispatcher();
        $dispatchSummary = $dispatcher->dispatchPending($pdo, 50);
        $log['push_dispatch'] = $dispatchSummary;
    } catch (\Throwable $e) {
        $log['push_dispatch_error'] = $e->getMessage();
        error_log("Cron Error (push_dispatch): " . $e->getMessage());
    }

    // 5. Despachar cola outbox transaccional de eventos y notificaciones hacia MongoDB Atlas
    $outboxSummary = ['procesados' => 0, 'exitosos' => 0, 'errores' => 0];
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        $outboxSummary = SigmurhMongo::syncOutbox($pdo, 50);
        $log['mongo_outbox_sync'] = $outboxSummary;
    } catch (\Throwable $e) {
        $log['mongo_outbox_error'] = $e->getMessage();
        error_log("Cron Error (mongo_outbox): " . $e->getMessage());
    }

    $response = [
        'success' => true,
        'message' => 'Sincronización de alertas y despacho FCM completado correctamente.',
        'timestamp' => date('Y-m-d H:i:s'),
        'modulos' => $modulos,
        'push_summary' => $dispatchSummary,
        'mongo_outbox_summary' => $outboxSummary,
        'detalles' => $log,
    ];

    if ($isCli) {
        echo "[CRON SIGMURH] " . date('Y-m-d H:i:s') . " - OK | " . json_encode($response, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } else {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
    }
    if (!empty($cronLockFp)) {
        @flock($cronLockFp, LOCK_UN);
        @fclose($cronLockFp);
    }
} catch (\Throwable $ex) {
    if (!empty($cronLockFp)) {
        @flock($cronLockFp, LOCK_UN);
        @fclose($cronLockFp);
    }
    $errResp = [
        'success' => false,
        'message' => 'Error durante la ejecución del cron de sincronización.',
        'error' => $ex->getMessage(),
        'timestamp' => date('Y-m-d H:i:s'),
    ];
    error_log("Cron Fatal Error: " . $ex->getMessage());

    if ($isCli) {
        echo "[CRON ERROR] " . $ex->getMessage() . PHP_EOL;
    } else {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($errResp, JSON_UNESCAPED_UNICODE);
    }
}

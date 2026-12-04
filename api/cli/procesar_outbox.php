<?php
/**
 * SIGMURH — Worker CLI de Producción para Outbox Transaccional (MySQL -> MongoDB Atlas)
 * Ruta canónica para Hostinger Cron: api/cli/procesar_outbox.php
 *
 * Uso en Cron del servidor (cada 5 minutos, sin envío de correos por stdout):
 *   Cron expr: cada 5 min -> /usr/bin/php /home/<USUARIO>/domains/tu-dominio.ejemplo.com/public_html/api/cli/procesar_outbox.php --limit=50 --silencioso >/dev/null 2>&1
 *
 * Uso de monitoreo manual (solo lectura, sin procesar):
 *   php api/cli/procesar_outbox.php --status
 *
 * Uso de recuperación controlada de errores permanentes:
 *   php api/cli/procesar_outbox.php --reintentar --limit=50
 */

require_once __DIR__ . '/../core/cli_guard.php';

define('SIGMURH_CLI_WORKER', true);

$baseDir = dirname(__DIR__, 2);
$logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}

$options = getopt('', ['limit::', 'reintentar', 'silencioso', 'status', 'debug']);
$limit = isset($options['limit']) ? (int)$options['limit'] : 50;
if ($limit <= 0 || $limit > 500) {
    $limit = 50;
}
$reintentar = isset($options['reintentar']);
$silencioso = isset($options['silencioso']);
$soloStatus = isset($options['status']);

// 1. Mutex por archivo exclusivo no bloqueante (compatible con open_basedir en producción)
$lockCandidates = [
    rtrim((string)sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sigmurh_outbox_worker.lock',
    $logDir . DIRECTORY_SEPARATOR . 'sigmurh_outbox_worker.lock',
];

$lockFp = false;
if (!$soloStatus) {
    foreach ($lockCandidates as $candidateLock) {
        $fp = @fopen($candidateLock, 'c+');
        if ($fp !== false) {
            $lockFp = $fp;
            break;
        }
    }

    if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        if ($lockFp) {
            @fclose($lockFp);
        }
        if (!$silencioso) {
            echo '[' . date('Y-m-d H:i:s') . "] [AVISO] Instancia previa de procesar_outbox en ejecución. Omitiendo ciclo.\n";
        }
        exit(0);
    }
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/mongo_client.php';

$logFile = $logDir . DIRECTORY_SEPARATOR . 'outbox_worker.log';

/**
 * Rotación ligera de bitácora (máx 5 MB) para proteger la cuota de disco en hosting compartido.
 */
function rotateOutboxLogIfNeeded(string $logPath, int $maxBytes = 5242880): void
{
    if (@is_file($logPath) && (int)@filesize($logPath) >= $maxBytes) {
        @rename($logPath, $logPath . '.1');
    }
}

function logOutboxProd(string $level, string $msg, string $logPath, bool $silent = false): void
{
    rotateOutboxLogIfNeeded($logPath);
    $ts = date('Y-m-d H:i:s');
    $line = "[{$ts}] [{$level}] {$msg}\n";
    @file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX);
    if (!$silent) {
        echo $line;
    }
}

$startTime = microtime(true);

try {
    $envCfg = require __DIR__ . '/../config/env.php';
    $pdo = Database::getConnection();

    if ($soloStatus) {
        $stats = ['pendientes' => 0, 'errores' => 0, 'procesados' => 0, 'pendiente_mas_antiguo' => null];
        if (SigmurhMongo::outboxTableExists($pdo)) {
            $stats = $pdo->query("
                SELECT
                    SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS pendientes,
                    SUM(CASE WHEN estado = 'error' THEN 1 ELSE 0 END) AS errores,
                    SUM(CASE WHEN estado = 'procesado' THEN 1 ELSE 0 END) AS procesados,
                    MIN(CASE WHEN estado = 'pendiente' THEN fecha_creacion ELSE NULL END) AS pendiente_mas_antiguo
                FROM mongo_outbox
            ")->fetch(PDO::FETCH_ASSOC) ?: $stats;
        }

        $mongoStatus = SigmurhMongo::getStatus($pdo);
        $report = [
            'timestamp'      => date('Y-m-d H:i:s'),
            'env'            => $envCfg['env'] ?? 'unknown',
            'env_profile'    => $envCfg['env_profile'] ?? 'unknown',
            'mongo_connected'=> (bool)($mongoStatus['connected'] ?? false),
            'mongo_database' => $mongoStatus['database'] ?? null,
            'mongo_ping_ms'  => $mongoStatus['ping_ms'] ?? null,
            'mongo_notice'   => $mongoStatus['error'] ?? null,
            'outbox'         => [
                'pendientes'            => (int)($stats['pendientes'] ?? 0),
                'errores_permanentes'   => (int)($stats['errores'] ?? 0),
                'procesados_historico'  => (int)($stats['procesados'] ?? 0),
                'pendiente_mas_antiguo' => $stats['pendiente_mas_antiguo'] ?? null,
            ],
        ];
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    }

    if (($envCfg['env'] ?? '') === 'staging' && empty($envCfg['cron_policy']['allow_outbox_worker'])) {
        logOutboxProd('INFO', 'Worker Outbox pausado en staging: requiere CRON_ALLOW_OUTBOX_WORKER=true y base dedicada sigmurh_staging verificada.', $logFile, $silencioso);
        exit(0);
    }

    if ($reintentar) {
        $requeued = SigmurhMongo::reintentarOutboxFallidos($pdo);
        logOutboxProd('INFO', "Reintento manual solicitado: {$requeued} registros restaurados a 'pendiente'.", $logFile, $silencioso);
    }

    $res = SigmurhMongo::syncOutbox($pdo, $limit);
    $durMs = round((microtime(true) - $startTime) * 1000, 2);

    $pendientes = (int)$pdo->query("SELECT COUNT(*) FROM mongo_outbox WHERE estado = 'pendiente'")->fetchColumn();
    $errores    = (int)$pdo->query("SELECT COUNT(*) FROM mongo_outbox WHERE estado = 'error'")->fetchColumn();

    $summaryLog = sprintf(
        'Ciclo %0.2f ms | Procesados: %d | Exitosos: %d | Errores lote: %d | Pendientes cola: %d | Errores perm: %d',
        $durMs,
        (int)($res['procesados'] ?? 0),
        (int)($res['exitosos'] ?? 0),
        (int)($res['errores'] ?? 0),
        $pendientes,
        $errores
    );

    if ((int)($res['procesados'] ?? 0) > 0 || (int)($res['errores'] ?? 0) > 0 || !$silencioso) {
        logOutboxProd(((int)($res['errores'] ?? 0) > 0) ? 'WARN' : 'INFO', $summaryLog, $logFile, $silencioso);
    }

    if ($lockFp) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    exit(((int)($res['errores'] ?? 0) > 0) ? 1 : 0);
} catch (\Throwable $e) {
    $cfg = SigmurhMongo::getConfig();
    $cleanErr = SigmurhMongo::sanitizeText($e->getMessage(), $cfg['password'] ?? '');
    logOutboxProd('ERROR_FATAL', "Fallo crítico en worker Outbox: {$cleanErr}", $logFile, $silencioso);
    if ($lockFp) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    exit(1);
}

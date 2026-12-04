<?php
/**
 * SIGMURH — Verificador CLI de Entorno para PHP 7.4+ / 8.x / PHP 8.x (Solo Lectura)
 * Uso CLI:
 *   php api/cli/verificar_entorno.php
 */

require_once __DIR__ . '/../core/cli_guard.php';
require_once __DIR__ . '/../core/polyfills.php';
require_once __DIR__ . '/../core/helpers.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/fcm_push.php';
require_once __DIR__ . '/../core/mongo_client.php';

$envCfg = require __DIR__ . '/../config/env.php';
$rootDir = dirname(__DIR__, 2);

$checks = [];
$addCheck = static function (string $area, string $item, string $status, string $detail) use (&$checks): void {
    $checks[] = ['area' => $area, 'item' => $item, 'status' => $status, 'detail' => $detail];
};

// 1. PHP (>= 7.4.0 compatible con PHP 7.4+ / 8.x y XAMPP PHP 8.2)
$phpOk = PHP_VERSION_ID >= 70400;
$addCheck('PHP', 'Versión PHP (>= 7.4.0 soportado)', $phpOk ? 'OK' : 'FAIL', PHP_VERSION . ' (' . PHP_SAPI . ' en ' . PHP_OS_FAMILY . ')');
$addCheck('PHP', 'Entorno detectado (env.php)', 'INFO', $envCfg['env']);

foreach (['pdo', 'pdo_mysql', 'curl', 'openssl', 'mbstring', 'json', 'fileinfo', 'gd'] as $ext) {
    $addCheck('PHP_EXT', "ext-{$ext}", extension_loaded($ext) ? 'OK' : 'FAIL', extension_loaded($ext) ? 'cargada' : 'NO cargada');
}
$mongoExtVer = extension_loaded('mongodb')
    ? (phpversion('mongodb') ?: 'cargada')
    : 'No cargada (modo opcional activo: MySQL opera como fuente primaria sin bloqueo)';
$addCheck('PHP_EXT', 'ext-mongodb (opcional en PHP 7.4)', 'INFO', $mongoExtVer);

// 2. Permisos de directorios
foreach (['uploads', 'api/uploads', 'api/logs'] as $relDir) {
    $abs = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
    $writable = is_dir($abs) && is_writable($abs);
    $addCheck('PERMISOS', $relDir, $writable ? 'OK' : 'FAIL', $writable ? 'existe y escribible' : 'no existe o sin permisos de escritura');
}

// 3. Secretos de sesión
try {
    $sec = getRefreshSecret();
    $legacy = getLegacyRefreshSecret();
    $addCheck('SEGURIDAD', 'SIGMURH_REFRESH_SECRET', strlen($sec) >= 32 ? 'OK' : 'WARN', 'configurado (longitud=' . strlen($sec) . ')' . ($legacy ? ' + LEGACY activo' : ''));
} catch (\Throwable $e) {
    $addCheck('SEGURIDAD', 'SIGMURH_REFRESH_SECRET', 'FAIL', $e->getMessage());
}

// 4. Firebase / FCM Dry-Run
$saReadable = fcmIsConfigured();
$dryRun = fcmIsDryRun();
$addCheck('FCM', 'Modo Dry-Run (SIGMURH_FCM_DRY_RUN)', 'INFO', $dryRun ? 'ACTIVO (envíos reales bloqueados)' : 'DESACTIVADO (envíos reales habilitados)');
$addCheck('FCM', 'Service Account fuera de public_html', $saReadable ? 'OK' : 'WARN', $saReadable ? 'legible' : 'no legible en ruta configurada');

// 5. MySQL y Esquema
try {
    $pdo = Database::getConnection();
    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $dbVer  = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    $addCheck('MYSQL', 'Conexión PDO', 'OK', "BD={$dbName} | Motor={$dbVer}");

    $coreCols = [
        ['sesiones', 'id_centro_activo', true],
        ['sesiones', 'estado', true],
        ['fcm_tokens', 'id_centro', false],
        ['fcm_tokens', 'id_sesion', false],
        ['fcm_tokens', 'dispositivo_id', false],
        ['notification_queue', 'id_centro', false],
        ['push_logs', 'id_centro', false],
        ['mongo_outbox', 'clave_idempotencia', false],
    ];
    $stCol = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    foreach ($coreCols as [$tbl, $col, $mandatory]) {
        $stCol->execute([$tbl, $col]);
        $exists = (int)$stCol->fetchColumn() > 0;
        $status = $exists ? 'OK' : ($mandatory ? 'FAIL' : 'WARN');
        $addCheck('ESQUEMA_MYSQL', "{$tbl}.{$col}", $status, $exists ? 'presente' : ($mandatory ? 'FALTA (obligatoria)' : 'pendiente de migración opcional/incremental'));
    }

    // 6. MongoDB Atlas (100% opcional)
    $mStatus = SigmurhMongo::getStatus($pdo);
    $addCheck(
        'MONGODB',
        'Integración documental (opcional)',
        'INFO',
        !empty($mStatus['connected'])
            ? ("Conectado a '{$mStatus['database']}' (ping {$mStatus['ping_ms']} ms)")
            : ('Desacoplado de MySQL: ' . ($mStatus['error'] ?? 'modo opcional'))
    );
} catch (\Throwable $e) {
    $addCheck('MYSQL', 'Conexión PDO', 'FAIL', SigmurhMongo::sanitizeText($e->getMessage()));
}

echo "============================================================================\n";
echo " SIGMURH — REPORTE DE VERIFICACIÓN DE ENTORNO (" . date('Y-m-d H:i:s') . ")\n";
echo "============================================================================\n";
$fails = 0;
foreach ($checks as $c) {
    if ($c['status'] === 'FAIL') {
        $fails++;
    }
    printf(" [%-4s] %-14s | %-42s | %s\n", $c['status'], $c['area'], $c['item'], $c['detail']);
}
echo "----------------------------------------------------------------------------\n";
echo " Resultado: " . ($fails === 0 ? "APTO (0 fallos bloqueantes)" : "{$fails} fallo(s) bloqueante(s) por resolver") . "\n";
echo "============================================================================\n";
exit($fails === 0 ? 0 : 1);

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

$user = requireAuth(['nube']);
if (strtolower(trim($user['rol'] ?? '')) !== 'nube') {
    errorResponse('Acceso denegado. Únicamente el rol NUBE puede administrar la App Móvil.', 403);
}

$version = $_POST['version'] ?? null;
$notas = $_POST['notas'] ?? '';
$archivo = $_FILES['apk'] ?? null;

if (!$version || !$archivo) {
    errorResponse('Versión y archivo APK son requeridos.', 400);
}

if (isset($archivo['error']) && $archivo['error'] !== UPLOAD_ERR_OK) {
    errorResponse('Error al subir el archivo (Código: ' . $archivo['error'] . '). El archivo podría ser demasiado grande para el servidor.', 400);
}

// Upload logic
$targetDir = __DIR__ . '/../../../uploads/apks/';
if (!is_dir($targetDir)) {
    mkdir($targetDir, 0777, true);
}

$extension = pathinfo($archivo['name'], PATHINFO_EXTENSION);
if (strtolower($extension) !== 'apk') {
    errorResponse('El archivo debe ser una extensión .apk', 400);
}

$fileName = 'sigmurh_v' . str_replace('.', '_', $version) . '_' . time() . '.apk';
$targetPath = $targetDir . $fileName;

if (move_uploaded_file($archivo['tmp_name'], $targetPath)) {
    try {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        // 1. Obtener la ruta del archivo de la versión activa actual para borrarlo físicamente
        $stmt = $pdo->query("SELECT archivo_path FROM app_versiones WHERE activa = 1");
        $oldVersion = $stmt->fetch();
        if ($oldVersion && !empty($oldVersion['archivo_path'])) {
            $oldFilePath = __DIR__ . '/../../../' . $oldVersion['archivo_path'];
            if (file_exists($oldFilePath)) {
                unlink($oldFilePath);
            }
        }

        // 2. Desactivar todas las versiones anteriores y marcar sus rutas como nulas (ya que el archivo se borró)
        $pdo->exec("UPDATE app_versiones SET activa = 0, archivo_path = NULL");

        // 3. Insertar la nueva versión como activa
        $stmt = $pdo->prepare("INSERT INTO app_versiones (version, archivo_path, notas, activa) VALUES (?, ?, ?, 1)");
        $stmt->execute([$version, 'uploads/apks/' . $fileName, $notas]);

        $pdo->commit();
        successResponse('Nueva versión subida y activada automáticamente. Archivos obsoletos eliminados.');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
    errorResponse('Error al registrar la versión en la base de datos.', 500, 'Error interno del servidor');
    }
} else {
    errorResponse('Error al subir el archivo APK.', 500);
}

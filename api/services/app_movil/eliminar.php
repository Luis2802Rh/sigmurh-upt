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

$data = getJsonInput();
$id = $data['id'] ?? null;

if (!$id) {
    errorResponse('ID de versión requerido.', 400);
}

try {
    $pdo = Database::getConnection();
    
    // Obtener info del archivo antes de borrar
    $stmt = $pdo->prepare("SELECT archivo_path FROM app_versiones WHERE id = ?");
    $stmt->execute([$id]);
    $version = $stmt->fetch();
    
    if (!$version) {
        errorResponse('Versión no encontrada.', 404);
    }
    
    // Borrar de la base de datos
    $stmt = $pdo->prepare("DELETE FROM app_versiones WHERE id = ?");
    $stmt->execute([$id]);
    
    // Borrar archivo físico
    $filePath = __DIR__ . '/../../../' . $version['archivo_path'];
    if (file_exists($filePath)) {
        unlink($filePath);
    }
    
    successResponse('Versión y archivo eliminados correctamente.');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al eliminar la versión.', 500, 'Error interno del servidor');
}

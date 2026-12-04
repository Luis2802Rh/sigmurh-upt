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
    $pdo->beginTransaction();
    
    // Desactivar todas
    $pdo->exec("UPDATE app_versiones SET activa = 0");
    
    // Activar la seleccionada
    $stmt = $pdo->prepare("UPDATE app_versiones SET activa = 1 WHERE id = ?");
    $stmt->execute([$id]);
    
    if ($stmt->rowCount() === 0) {
        $pdo->rollBack();
        errorResponse('No se encontró la versión especificada.', 404);
    } else {
        $pdo->commit();
        successResponse('Versión activada correctamente.');
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log($e->getMessage());
    errorResponse('Error al activar la versión.', 500, 'Error interno del servidor');
}

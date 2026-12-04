<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$currentUser = requireAuth(['administrador', 'administrador_sistema', 'nube']);

$id_centro = (int)getQueryParam('id', 0);

if ($id_centro <= 0) {
    errorResponse('ID de centro inválido.', 400);
}

if (strtolower(trim((string)($currentUser['rol'] ?? ''))) === 'administrador') {
    $adminCentro = (int)($currentUser['id_centro'] ?? 0);
    if ($adminCentro <= 0 || $id_centro !== $adminCentro) {
        errorResponse('No tienes permisos para consultar este centro operativo.', 403);
    }
}

try {
    $pdo = Database::getConnection();
    
    $stmt = $pdo->prepare("SELECT id_centro, nombre, direccion, telefono, estado, fecha_registro, imagen FROM centros WHERE id_centro = :id LIMIT 1");
    $stmt->execute([':id' => $id_centro]);
    $centro = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$centro) {
        errorResponse('Centro operativo no encontrado.', 404);
    }
    
    successResponse('Detalle del centro obtenido correctamente.', $centro);
} catch (PDOException $e) {
    error_log('Error obteniendo detalle de centro: ' . $e->getMessage());
    errorResponse('Error al obtener el centro.', 500);
}

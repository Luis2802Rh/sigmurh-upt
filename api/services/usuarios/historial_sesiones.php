<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
requireAuth(['administrador_sistema']);

$id_usuario = isset($_GET['id_usuario']) ? (int)$_GET['id_usuario'] : 0;

if ($id_usuario <= 0) {
    errorResponse('ID de usuario no válido.', 400);
}

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT fecha_creacion, fecha_expiracion, estado, ip, navegador 
        FROM sesiones 
        WHERE id_usuario = :id_usuario 
        ORDER BY fecha_creacion DESC 
        LIMIT 50
    ");
    $stmt->execute([':id_usuario' => $id_usuario]);
    
    successResponse('Historial de sesiones obtenido.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener historial.', 500, 'Error interno del servidor');
}

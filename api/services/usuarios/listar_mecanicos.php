<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);

try {
    $pdo = Database::getConnection();

    $id_centro = getCentroContext($user);
    $stmt = $pdo->prepare("SELECT id_usuario, nombre FROM usuarios WHERE rol = 'mecanico' AND estado = 'activo' AND id_centro = :id_centro ORDER BY nombre ASC");
    $stmt->execute([':id_centro' => $id_centro]);
    successResponse('Mecánicos obtenidos.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener mecánicos.', 500, 'Error interno del servidor');
}

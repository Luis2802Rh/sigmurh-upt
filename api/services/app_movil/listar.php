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

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->query("SELECT * FROM app_versiones ORDER BY fecha_creacion DESC");
    successResponse('Historial de versiones obtenido.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener el historial.', 500, 'Error interno del servidor');
}

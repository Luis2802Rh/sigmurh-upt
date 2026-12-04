<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

try {
    $pdo = Database::getConnection();

    // Consulta únicamente centros activos para acceso público
    $stmt = $pdo->query("SELECT id_centro, nombre, direccion, telefono, imagen, fecha_registro FROM centros WHERE estado = 'activo' ORDER BY nombre ASC");
    $centros = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Centros operativos públicos obtenidos correctamente.', $centros);
} catch (PDOException $e) {
    error_log("Error al listar centros públicos: " . $e->getMessage());
    errorResponse('Error al obtener los centros operativos públicos.', 500, 'Error interno del servidor');
}

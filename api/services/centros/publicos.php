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
    error_log("Error en publicos.php: " . $e->getMessage());
    errorResponse('Error SQL al obtener centros públicos: ' . $e->getMessage(), 500, $e->getMessage());
}

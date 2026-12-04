<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->query("SELECT id_categoria_herramienta, nombre, descripcion, perfil FROM categorias_herramientas ORDER BY nombre ASC LIMIT 1000");
    successResponse('Categorías de herramientas obtenidas.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error SQL al obtener categorías: ' . $e->getMessage(), 500, $e->getMessage());
}

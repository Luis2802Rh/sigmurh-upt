<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
requireAuth(['administrador', 'administrador_sistema']);

try {
    $pdo   = Database::getConnection();
    $solo_activos = getQueryParam('activos', '') === '1';

    if ($solo_activos) {
        $stmt = $pdo->query("SELECT id_centro, nombre, direccion, telefono, estado, imagen, fecha_registro FROM centros WHERE estado = 'activo' ORDER BY nombre ASC");
    } else {
        $stmt = $pdo->query("SELECT id_centro, nombre, direccion, telefono, estado, imagen, fecha_registro FROM centros ORDER BY nombre ASC");
    }

    $items = $stmt->fetchAll();
    listResponse($items, count($items), 1, max(count($items), 1), 0, 'Centros obtenidos correctamente.', 'centros');
} catch (PDOException $e) {
    error_log('Error listando centros: ' . $e->getMessage());
    errorResponse('Error al obtener los centros.', 500);
}

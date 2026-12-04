<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$currentUser = requireAuth(['administrador', 'administrador_sistema']);

try {
    $pdo   = Database::getConnection();
    $solo_activos = getQueryParam('activos', '') === '1';

    $where = [];
    $params = [];
    if ($solo_activos) {
        $where[] = "estado = 'activo'";
    }
    if (strtolower(trim((string)($currentUser['rol'] ?? ''))) === 'administrador') {
        $adminCentro = (int)($currentUser['id_centro'] ?? 0);
        $where[] = "id_centro = :id_centro";
        $params[':id_centro'] = $adminCentro;
    }

    $whereClause = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmt = $pdo->prepare("SELECT id_centro, nombre, direccion, telefono, estado, imagen, fecha_registro FROM centros {$whereClause} ORDER BY nombre ASC");
    $stmt->execute($params);

    $items = $stmt->fetchAll();
    listResponse($items, count($items), 1, max(count($items), 1), 0, 'Centros obtenidos correctamente.', 'centros');
} catch (PDOException $e) {
    error_log('Error listando centros: ' . $e->getMessage());
    errorResponse('Error al obtener los centros.', 500);
}

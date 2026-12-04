<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('GET');
requireAuth(['nube']);

try {
    $pdo = Database::getConnection();
    
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    $estado = isset($_GET['estado']) ? trim($_GET['estado']) : '';

    $where = [];
    $params = [];

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(nombre LIKE :q_nombre OR direccion LIKE :q_direccion OR telefono LIKE :q_telefono)";
        $params[':q_nombre'] = $like;
        $params[':q_direccion'] = $like;
        $params[':q_telefono'] = $like;
    }

    if ($estado !== '' && $estado !== 'todos') {
        $where[] = "estado = :estado";
        $params[':estado'] = $estado;
    }

    $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

    $sql = "SELECT id_centro, nombre, direccion, telefono, estado, fecha_registro, imagen 
            FROM centros 
            $whereClause 
            ORDER BY nombre ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Centros obtenidos correctamente.', $items);
} catch (PDOException $e) {
    error_log('Error en api/services/nube/centros/listar.php: ' . $e->getMessage());
    errorResponse('Error al obtener los centros.', 500);
}

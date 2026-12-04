<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';


$user = requireAuth(['administrador', 'mecanico', 'consulta', 'administrador_sistema']);
$centroFilter = getCentroContext($user);
requireMethod('GET');

try {
    $pdo = Database::getConnection();
    
    $estado = isset($_GET['estado']) && $_GET['estado'] !== 'todas' ? trim($_GET['estado']) : '';
    $tipo_unidad = isset($_GET['tipo_unidad']) && $_GET['tipo_unidad'] !== 'todas' ? trim($_GET['tipo_unidad']) : '';
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    
    $where = [];
    $params = [];
    
    if ($centroFilter !== null && $centroFilter > 0) {
        $where[] = "id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }
    
    if ($estado !== '') {
        $where[] = "estado = :estado";
        $params[':estado'] = $estado;
    }
    
    if ($tipo_unidad !== '') {
        $where[] = "tipo_unidad = :tipo_unidad";
        $params[':tipo_unidad'] = $tipo_unidad;
    }
    
    if ($q !== '') {
        $where[] = "(nombre_unidad LIKE :q1 OR numero_economico LIKE :q2 OR placas LIKE :q3 OR marca LIKE :q4)";
        $val = '%' . $q . '%';
        $params[':q1'] = $val;
        $params[':q2'] = $val;
        $params[':q3'] = $val;
        $params[':q4'] = $val;
    }
    
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
    $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
    if ($limit <= 0) $limit = 50;
    if ($limit > 1000) $limit = 1000;
    if ($offset < 0) $offset = 0;
    $page = isset($_GET['page']) ? (int)$_GET['page'] : (int)floor($offset / $limit) + 1;

    $whereClause = !empty($where) ? " WHERE " . implode(" AND ", $where) : "";

    // Total count for pagination
    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM unidades $whereClause");
    $stmtCount->execute($params);
    $totalCount = (int)$stmtCount->fetchColumn();

    // Optimized select with limit and offset
    $query = "SELECT 
            id_unidad, 
            nombre_unidad, 
            numero_economico, 
            placas, 
            modelo, 
            unidades.*, 
            (SELECT kilometraje 
             FROM servicios_mecanicos 
             WHERE id_unidad = unidades.id_unidad AND kilometraje IS NOT NULL 
             ORDER BY fecha_servicio DESC, id_servicio DESC LIMIT 1) AS kilometraje
        FROM unidades
        $whereClause
        ORDER BY CASE WHEN estado IN ('inactiva', 'baja', 'fuera_servicio', 'fuera_de_servicio') THEN 1 ELSE 0 END ASC, fecha_registro DESC
        LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    listResponse($items, $totalCount, $page, $limit, $offset, 'Unidades obtenidas correctamente.', 'unidades');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener unidades.', 500, 'Error interno del servidor');
}

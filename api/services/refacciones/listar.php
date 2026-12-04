<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

try {
    $pdo = Database::getConnection();
    
    $stock = isset($_GET['stock']) && $_GET['stock'] !== 'todas' ? trim($_GET['stock']) : '';
    $id_categoria = isset($_GET['id_categoria_refaccion']) && $_GET['id_categoria_refaccion'] !== 'todas' ? trim($_GET['id_categoria_refaccion']) : '';
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    
    $where = [];
    $params = [];
    
    if ($centroFilter !== null && $centroFilter > 0) {
        $where[] = "r.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }
    
    if ($stock === 'disponible') {
        $where[] = "r.stock_actual > r.stock_minimo";
    } elseif ($stock === 'bajo') {
        $where[] = "r.stock_actual <= r.stock_minimo AND r.stock_actual > 0";
    } elseif ($stock === 'agotada') {
        $where[] = "r.stock_actual = 0";
    }
    
    if ($id_categoria !== '') {
        $where[] = "r.id_categoria_refaccion = :id_categoria";
        $params[':id_categoria'] = $id_categoria;
    }
    
    if ($q !== '') {
        $where[] = "(r.nombre LIKE :q1 OR r.numero_parte LIKE :q2 OR r.marca LIKE :q3)";
        $params[':q1'] = '%' . $q . '%';
        $params[':q2'] = '%' . $q . '%';
        $params[':q3'] = '%' . $q . '%';
    }
    
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
    $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
    if ($limit <= 0) $limit = 50;
    if ($limit > 1000) $limit = 1000;
    if ($offset < 0) $offset = 0;
    $page = isset($_GET['page']) ? (int)$_GET['page'] : (int)floor($offset / $limit) + 1;

    $whereClause = !empty($where) ? " WHERE " . implode(" AND ", $where) : "";

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM refacciones r LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion $whereClause");
    $stmtCount->execute($params);
    $totalCount = (int)$stmtCount->fetchColumn();

    $query = "SELECT 
            r.id_refaccion, 
            r.id_categoria_refaccion, 
            r.id_proveedor, 
            r.nombre, 
            r.numero_parte, 
            r.marca, 
            r.numero_interno, 
            r.descripcion, 
            r.ubicacion, 
            r.unidad_medida,
            r.stock_actual, 
            r.stock_minimo, 
            r.costo_unitario, 
            r.estado, 
            r.fecha_registro,
            r.foto,
            c.nombre AS categoria
        FROM refacciones r
        LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion
        $whereClause
        ORDER BY r.nombre ASC
        LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    listResponse($items, $totalCount, $page, $limit, $offset, 'Refacciones obtenidas correctamente.', 'refacciones');
} catch (PDOException $e) {
    errorResponse('Error al obtener refacciones.', 500, 'Error interno del servidor.');
}

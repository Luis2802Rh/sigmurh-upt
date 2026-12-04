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

    $estado = isset($_GET['estado']) ? trim($_GET['estado']) : 'todas';
    $q      = isset($_GET['q']) ? trim($_GET['q']) : '';

    $where  = [];
    $params = [];

    if ($centroFilter !== null && $centroFilter > 0) {
        $where[] = "ph.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    if ($estado !== 'todas' && $estado !== '') {
        $where[] = "ph.estado = :estado";
        $params[':estado'] = $estado;
    }

    if ($q !== '') {
        $where[] = "(h.nombre LIKE :q1 OR e.nombre LIKE :q2)";
        $searchTerm = '%' . $q . '%';
        $params[':q1'] = $searchTerm;
        $params[':q2'] = $searchTerm;
    }

    $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

    $page  = isset($_GET['page'])  ? (int)$_GET['page']  : 0;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    $limitClause = " LIMIT 200";
    if ($page > 0 && $limit > 0) {
        $offset = ($page - 1) * $limit;
        $limitClause = " LIMIT $limit OFFSET $offset";
    }

    $sql = "SELECT 
                ph.id_prestamo,
                ph.id_herramienta,
                ph.id_empleado,
                ph.fecha_prestamo,
                ph.fecha_devolucion,
                ph.estado,
                ph.observaciones_prestamo,
                ph.observaciones_devolucion,
                h.nombre AS herramienta,
                h.medida,
                e.nombre AS empleado,
                ue.nombre AS usuario_entrega,
                ur.nombre AS usuario_recibe
            FROM prestamos_herramientas ph
            INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
            LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
            LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
            LEFT JOIN usuarios ur ON ur.id_usuario = ph.id_usuario_recibe
            $whereClause
            ORDER BY ph.fecha_prestamo DESC" . $limitClause;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    successResponse('Préstamos obtenidos correctamente.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener préstamos.', 500, 'Error interno del servidor');
}

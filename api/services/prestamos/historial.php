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
    
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 0;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    $limitClause = "";
    if ($page > 0 && $limit > 0) {
        $offset = ($page - 1) * $limit;
        $limitClause = " LIMIT $limit OFFSET $offset";
    }

    $whereClause = "WHERE ph.estado != 'prestada'";
    $params = [];
    if ($centroFilter !== null) {
        $whereClause .= " AND ph.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("SELECT ph.*, h.nombre AS herramienta, h.medida, e.nombre AS empleado, ue.nombre AS usuario_entrega, ur.nombre AS usuario_recibe
        FROM prestamos_herramientas ph
        INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
        LEFT JOIN usuarios ur ON ur.id_usuario = ph.id_usuario_recibe
        $whereClause
        ORDER BY ph.fecha_prestamo DESC" . $limitClause);
    $stmt->execute($params);
    successResponse('Historial de préstamos obtenido.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener historial de préstamos.', 500, 'Error interno del servidor');
}

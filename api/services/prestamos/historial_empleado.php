<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico', 'consulta']);

$id_empleado = $_GET['id_empleado'] ?? $_GET['id'] ?? null;

if (!$id_empleado) {
    errorResponse('ID de empleado no proporcionado.', 400);
}

try {
    $pdo = Database::getConnection();
    $centroFilter = getCentroContext($user);
    
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 0;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    $limitClause = "";
    if ($page > 0 && $limit > 0) {
        $offset = ($page - 1) * $limit;
        $limitClause = " LIMIT $limit OFFSET $offset";
    }

    $whereCentro = "";
    $params = [':id_empleado' => $id_empleado];
    if ($centroFilter > 0) {
        $whereCentro = " AND ph.id_centro = :centro";
        $params[':centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("SELECT 
            ph.id_prestamo,
            ph.id_herramienta,
            ph.id_empleado,
            ph.fecha_prestamo,
            ph.fecha_devolucion,
            ph.estado,
            ph.observaciones_prestamo,
            ph.observaciones_devolucion,
            COALESCE(ph.observaciones_devolucion, ph.observaciones_prestamo) AS observaciones,
            h.nombre AS herramienta,
            h.nombre AS nombre_herramienta,
            h.medida,
            h.marca,
            h.foto,
            c.nombre AS categoria,
            ue.nombre AS usuario_entrega,
            ur.nombre AS usuario_recibe
        FROM prestamos_herramientas ph
        INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
        LEFT JOIN categorias_herramientas c ON h.id_categoria_herramienta = c.id_categoria_herramienta
        LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
        LEFT JOIN usuarios ur ON ur.id_usuario = ph.id_usuario_recibe
        WHERE ph.id_empleado = :id_empleado" . $whereCentro . "
        ORDER BY ph.fecha_prestamo DESC" . $limitClause);
    $stmt->execute($params);
    
    successResponse('Historial de préstamos del empleado obtenido.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener historial de préstamos del empleado.', 500, 'Error interno del servidor');
}

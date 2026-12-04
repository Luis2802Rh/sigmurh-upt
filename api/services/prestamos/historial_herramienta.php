<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);

if (empty($_GET['id'])) {
    errorResponse('Se requiere el id_herramienta.', 400);
}

$idHerramienta = (int) $_GET['id'];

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
    $params = [':id' => $idHerramienta];
    if ($centroFilter > 0) {
        $whereCentro = " AND ph.id_centro = :centro";
        $params[':centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("SELECT ph.*, h.nombre AS herramienta, h.medida, e.nombre AS empleado, ue.nombre AS usuario_entrega, ur.nombre AS usuario_recibe
        FROM prestamos_herramientas ph
        INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
        LEFT JOIN usuarios ur ON ur.id_usuario = ph.id_usuario_recibe
        WHERE ph.id_herramienta = :id" . $whereCentro . "
        ORDER BY ph.fecha_prestamo DESC" . $limitClause);
    $stmt->execute($params);
    successResponse('Historial de herramienta obtenido.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener historial de herramienta.', 500, 'Error interno del servidor');
}

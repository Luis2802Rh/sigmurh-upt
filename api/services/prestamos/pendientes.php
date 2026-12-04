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
    
    $where = ["ph.estado = 'prestada'"];
    $params = [];

    if ($centroFilter !== null && $centroFilter > 0) {
        $where[] = "ph.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $whereSql = implode(" AND ", $where);
    $stmt = $pdo->prepare("SELECT ph.*, h.nombre AS herramienta, h.medida, e.nombre AS empleado, ue.nombre AS usuario_entrega
        FROM prestamos_herramientas ph
        INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
        WHERE {$whereSql}
        ORDER BY ph.fecha_prestamo DESC");
    $stmt->execute($params);
    successResponse('Préstamos pendientes obtenidos.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener préstamos pendientes.', 500, 'Error interno del servidor');
}

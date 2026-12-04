<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

$user = requireAuth(['administrador', 'administrador_sistema']);
$centroFilter = getCentroContext($user);
requireMethod('GET');

try {
    $pdo = Database::getConnection();
    
    $id_empleado = isset($_GET['id_empleado']) ? (int)$_GET['id_empleado'] : null;
    
    $where = [];
    $params = [];

    if ($centroFilter !== null && $centroFilter > 0) {
        $where[] = "h.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    if ($id_empleado) {
        $where[] = "ha.id_empleado = :id_empleado";
        $params[':id_empleado'] = $id_empleado;
    }
    
    $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";
    
    $query = "SELECT 
                ha.id,
                ha.id_herramienta,
                ha.id_empleado,
                ha.fecha_asignacion,
                ha.observaciones,
                h.id_categoria_herramienta,
                h.id_mecanico,
                h.nombre,
                h.nombre AS herramienta_nombre,
                h.medida,
                h.marca,
                h.marca AS herramienta_marca,
                h.descripcion,
                h.ubicacion,
                h.estado,
                h.estado AS herramienta_estado,
                h.costo,
                h.costo AS precio,
                h.fecha_registro,
                c.nombre AS categoria,
                e.nombre AS empleado_nombre,
                e.puesto AS empleado_puesto,
                u.nombre AS usuario_asigna
              FROM herramientas_asignadas_empleados ha
              INNER JOIN herramientas h ON ha.id_herramienta = h.id_herramienta
              LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta
              INNER JOIN empleados e ON ha.id_empleado = e.id_empleado
              INNER JOIN usuarios u ON ha.id_usuario_asigna = u.id_usuario
              $whereClause
              ORDER BY ha.fecha_asignacion DESC";
              
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    
    $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    successResponse('Listado de herramientas asignadas obtenido correctamente.', $resultados);
    
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener el listado.', 500, 'Error interno del servidor');
}

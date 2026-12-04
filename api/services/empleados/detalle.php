<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

$idEmpleado = (int)getQueryParam('id_empleado', getQueryParam('id', 0));

if ($idEmpleado <= 0) {
    errorResponse('ID de empleado no válido.', 422);
}

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("SELECT id_empleado, nombre, puesto, telefono, estado, foto, id_unidad, id_centro, fecha_registro FROM empleados WHERE id_empleado = ? LIMIT 1");
    $stmt->execute([$idEmpleado]);
    $empleado = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$empleado) {
        errorResponse('Empleado no encontrado.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$empleado['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar un empleado de otro centro operativo.', 403);
    }

    // Explicitly set foto property
    $empleado['foto'] = !empty($empleado['foto']) ? $empleado['foto'] : null;

    // Fetch assigned units with full detail
    $stmtUnidades = $pdo->prepare("
        SELECT u.id_unidad, u.nombre_unidad, u.numero_economico, u.placas, u.marca, u.modelo, 
               u.tipo_unidad, u.estado, u.horas_actuales, u.foto, u.id_centro, 
               c.nombre AS nombre_centro, eu.fecha_vinculacion AS fecha_asignacion
        FROM empleado_unidades eu 
        INNER JOIN unidades u ON eu.id_unidad = u.id_unidad 
        LEFT JOIN centros c ON c.id_centro = u.id_centro
        WHERE eu.id_empleado = ? AND eu.estado = 'activo'
        ORDER BY u.nombre_unidad ASC
    ");
    $stmtUnidades->execute([$idEmpleado]);
    $unidades = $stmtUnidades->fetchAll(PDO::FETCH_ASSOC);

    // Fetch assigned tools with full detail
    $stmtHerr = $pdo->prepare("
        SELECT hae.id AS id_asignacion, h.id_herramienta, h.nombre AS nombre_herramienta, h.nombre, 
               h.marca, h.medida, h.descripcion, h.ubicacion, 
               h.estado, h.foto, h.id_centro, c.nombre AS categoria, cen.nombre AS nombre_centro, 
               hae.fecha_asignacion, hae.observaciones
        FROM herramientas_asignadas_empleados hae
        INNER JOIN herramientas h ON hae.id_herramienta = h.id_herramienta
        LEFT JOIN categorias_herramientas c ON h.id_categoria_herramienta = c.id_categoria_herramienta
        LEFT JOIN centros cen ON cen.id_centro = h.id_centro
        WHERE hae.id_empleado = ?
        ORDER BY h.nombre ASC
    ");
    $stmtHerr->execute([$idEmpleado]);
    $herramientas = $stmtHerr->fetchAll(PDO::FETCH_ASSOC);

    // Fetch loan history
    $stmtPrestamos = $pdo->prepare("
        SELECT p.id_prestamo, h.nombre AS nombre_herramienta, h.marca, p.fecha_prestamo, p.fecha_devolucion, 
               p.estado, p.observaciones_prestamo, p.observaciones_devolucion, 
               COALESCE(p.observaciones_devolucion, p.observaciones_prestamo) AS observaciones
        FROM prestamos_herramientas p
        INNER JOIN herramientas h ON p.id_herramienta = h.id_herramienta
        WHERE p.id_empleado = ?
        ORDER BY p.fecha_prestamo DESC LIMIT 20
    ");
    $stmtPrestamos->execute([$idEmpleado]);
    $prestamos = $stmtPrestamos->fetchAll(PDO::FETCH_ASSOC);

    $empleado['unidades'] = $unidades;
    $empleado['herramientas'] = $herramientas;
    $empleado['prestamos'] = $prestamos;

    successResponse('Detalle de empleado obtenido correctamente.', [
        'empleado' => $empleado
    ]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener detalle de empleado.', 500, 'Error interno del servidor');
}


<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'administrador_sistema']);
$centroFilter = getCentroContext($user);

[$fecha_inicio, $fecha_fin] = requireRangoFechas();

try {
    $pdo = Database::getConnection();
    
    // Préstamos y devoluciones en el rango — Aislamiento por Centro Operativo
    $where = "WHERE (DATE(ph.fecha_prestamo) BETWEEN :inicio1 AND :fin1
       OR DATE(ph.fecha_devolucion) BETWEEN :inicio2 AND :fin2)";
    $params = [
        ':inicio1' => $fecha_inicio,
        ':fin1' => $fecha_fin,
        ':inicio2' => $fecha_inicio,
        ':fin2' => $fecha_fin
    ];
    if ($centroFilter !== null) {
        $where .= " AND ph.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("
        SELECT 
            ph.*, 
            h.nombre AS herramienta_nombre, 
            h.id_herramienta AS herramienta_codigo,
            e.nombre AS empleado_nombre,
            u.nombre AS usuario_entrega_nombre,
            ur.nombre AS usuario_recibe_nombre
        FROM prestamos_herramientas ph
        JOIN herramientas h ON ph.id_herramienta = h.id_herramienta
        LEFT JOIN empleados e ON ph.id_empleado = e.id_empleado
        LEFT JOIN usuarios u ON ph.id_usuario_entrega = u.id_usuario
        LEFT JOIN usuarios ur ON ph.id_usuario_recibe = ur.id_usuario
        $where
        ORDER BY ph.fecha_prestamo DESC
    ");
    
    $stmt->execute($params);
    
    $data = $stmt->fetchAll();
    
    successResponse('Reporte de herramientas generado.', $data);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al generar el reporte de herramientas.', 500, 'Error interno del servidor');
}
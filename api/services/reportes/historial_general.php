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
    
// Historial General (Unión de eventos clave) — Aislamiento por Centro
    $query = "
        (SELECT 
            'mantenimiento' as tipo_evento,
            fecha_servicio as fecha,
            CONCAT('Mantenimiento: ', tipo_mantenimiento, ' - ', concepto) as descripcion,
            usr.nombre as usuario
        FROM servicios_mecanicos s
        LEFT JOIN usuarios usr ON s.id_usuario = usr.id_usuario
        WHERE fecha_servicio BETWEEN :inicio1 AND :fin1" . (($centroFilter !== null) ? "
          AND s.id_centro = :centro1" : "") . ")
        
        UNION ALL
        
        (SELECT 
            'refaccion' as tipo_evento,
            fecha_movimiento as fecha,
            CONCAT('Movimiento Refacción: ', tipo_movimiento, ' (', cantidad, ') - ', r.nombre) as descripcion,
            u.nombre as usuario
        FROM movimientos_refacciones mr
        JOIN refacciones r ON mr.id_refaccion = r.id_refaccion
        LEFT JOIN usuarios u ON mr.id_usuario = u.id_usuario
        WHERE DATE(mr.fecha_movimiento) BETWEEN :inicio2 AND :fin2" . (($centroFilter !== null) ? "
           AND mr.id_centro = :centro2" : "")
 . ")
        
        UNION ALL
        
        (SELECT 
            'herramienta' as tipo_evento,
            fecha_prestamo as fecha,
            CONCAT('Préstamo Herramienta: ', h.nombre) as descripcion,
            u.nombre as usuario
        FROM prestamos_herramientas p
        JOIN herramientas h ON p.id_herramienta = h.id_herramienta
        LEFT JOIN usuarios u ON p.id_usuario_entrega = u.id_usuario
        WHERE DATE(p.fecha_prestamo) BETWEEN :inicio3 AND :fin3" . (($centroFilter !== null) ? "
           AND p.id_centro = :centro3" : "")
 . ")

        ORDER BY fecha DESC
    ";
    
    $params = [
        ':inicio1' => $fecha_inicio, ':fin1' => $fecha_fin,
        ':inicio2' => $fecha_inicio, ':fin2' => $fecha_fin,
        ':inicio3' => $fecha_inicio, ':fin3' => $fecha_fin
    ];
    if ($centroFilter !== null) {
        $params[':centro1'] = $centroFilter;
        $params[':centro2'] = $centroFilter;
        $params[':centro3'] = $centroFilter;
    }
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    
    $data = $stmt->fetchAll();
    
    successResponse('Historial general generado.', $data);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al generar el historial general.', 500, 'Error interno del servidor');
}
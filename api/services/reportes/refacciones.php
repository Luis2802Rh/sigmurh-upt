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

    // Aislamiento por Centro Operativo (movimientos_refacciones no tiene id_centro; se filtra por la refacción).
    $where = "DATE(m.fecha_movimiento) BETWEEN :inicio AND :fin";
    $params = [':inicio' => $fecha_inicio, ':fin' => $fecha_fin];
    if ($centroFilter !== null) {
        $where .= " AND r.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }
    
    // Movimientos de refacciones en el rango
    $stmt = $pdo->prepare("
        SELECT 
            m.*, 
            r.nombre AS refaccion_nombre, 
            r.numero_parte,
            r.unidad_medida,
            u.nombre AS usuario_nombre,
            un.nombre_unidad,
            un.numero_economico
        FROM movimientos_refacciones m
        JOIN refacciones r ON m.id_refaccion = r.id_refaccion
        LEFT JOIN usuarios u ON m.id_usuario = u.id_usuario
        LEFT JOIN unidades un ON m.id_unidad = un.id_unidad
        WHERE $where
        ORDER BY m.fecha_movimiento DESC
    ");
    
    $stmt->execute($params);
    
    $data = $stmt->fetchAll();
    
    successResponse('Reporte de refacciones generado.', $data);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al generar el reporte de refacciones.', 500, 'Error interno del servidor');
}

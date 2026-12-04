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

    // Aislamiento por Centro Operativo: los roles de centro solo ven sus propias unidades.
    $where = "s.fecha_servicio BETWEEN :inicio AND :fin";
    $params = [':inicio' => $fecha_inicio, ':fin' => $fecha_fin];
    if ($centroFilter !== null) {
        $where .= " AND s.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    // Mantenimientos realizados en el rango
    $stmt = $pdo->prepare("
        SELECT 
            s.*, 
            u.nombre_unidad, 
            u.numero_economico,
            usr.nombre AS responsable_nombre
        FROM servicios_mecanicos s
        JOIN unidades u ON s.id_unidad = u.id_unidad
        LEFT JOIN usuarios usr ON s.id_usuario = usr.id_usuario
        WHERE $where
        ORDER BY s.fecha_servicio DESC
    ");
    
    $stmt->execute($params);
    
    $data = $stmt->fetchAll();
    
    successResponse('Reporte de mantenimientos generado.', $data);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al generar el reporte de mantenimientos.', 500, 'Error interno del servidor');
}

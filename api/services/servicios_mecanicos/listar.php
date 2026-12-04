<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema', 'consulta']);
$centroFilter = getCentroContext($user);

try {
    $pdo = Database::getConnection();
    
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 0;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    $limitClause = " LIMIT 200";
    if ($page > 0 && $limit > 0) {
        $offset = ($page - 1) * $limit;
        $limitClause = " LIMIT $limit OFFSET $offset";
    }

    $whereClause = "1=1";
    $params = [];

    // Aislamiento por Centro Operativo: el centro proviene únicamente de la sesión autenticada.
    if ($centroFilter !== null && $centroFilter > 0) {
        $whereClause = "s.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("SELECT 
            s.id_servicio, 
            s.id_unidad, 
            s.id_usuario, 
            s.fecha_servicio, 
            s.concepto, 
            s.tipo_mantenimiento, 
            s.tipo_mantenimiento AS tipo_servicio,
            s.kilometraje,
            s.horas_trabajo,
            s.lectura_control,
            COALESCE(s.horas_trabajo, s.kilometraje) AS km_horas, 
            'completado' AS estado, 
            s.costo_total, 
            u.nombre AS responsable, 
            uni.nombre_unidad
        FROM servicios_mecanicos s
        LEFT JOIN usuarios u ON u.id_usuario = s.id_usuario
        LEFT JOIN unidades uni ON uni.id_unidad = s.id_unidad
        WHERE $whereClause
        ORDER BY s.fecha_servicio DESC, s.id_servicio DESC" . $limitClause);
    $stmt->execute($params);
    successResponse('Servicios obtenidos.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener servicios.', 500, 'Error interno del servidor');
}

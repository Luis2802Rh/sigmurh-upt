<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

// Este endpoint requiere token
$user = requireAuth();
$centroFilter = getCentroContext($user);

$q = isset($_GET['q']) ? trim($_GET['q']) : '';

if ($q === '') {
    errorResponse('Ingresa un término de búsqueda.', 400);
}

$pdo = Database::getConnection();

try {
    $busqueda = '%' . $q . '%';

    $whereClause = "(nombre_unidad LIKE :q1
           OR numero_economico LIKE :q2
           OR placas LIKE :q3
           OR modelo LIKE :q4
           OR marca LIKE :q5
           OR tipo_unidad LIKE :q6
           OR tipo_control LIKE :q7
           OR estado LIKE :q8)";
    
    $params = [
        ':q1' => $busqueda,
        ':q2' => $busqueda,
        ':q3' => $busqueda,
        ':q4' => $busqueda,
        ':q5' => $busqueda,
        ':q6' => $busqueda,
        ':q7' => $busqueda,
        ':q8' => $busqueda
    ];

    if ($centroFilter !== null && $centroFilter > 0) {
        $whereClause .= " AND id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("
        SELECT 
            id_unidad,
            nombre_unidad,
            numero_economico,
            placas,
            modelo,
            marca,
            tipo_unidad,
            tipo_control,
            motor,
            numero_motor,
            descripcion,
            estado,
            foto,
            fecha_registro,
            horas_actuales,
            intervalo_horas,
            intervalo_km,
            intervalo_dias,
            (SELECT kilometraje 
             FROM servicios_mecanicos 
             WHERE id_unidad = unidades.id_unidad AND kilometraje IS NOT NULL 
             ORDER BY fecha_servicio DESC, id_servicio DESC LIMIT 1) AS kilometraje
        FROM unidades
        WHERE $whereClause
        ORDER BY CASE WHEN estado IN ('inactiva', 'baja', 'fuera_servicio', 'fuera_de_servicio') THEN 1 ELSE 0 END ASC, nombre_unidad ASC
        LIMIT 50
    ");

    $stmt->execute($params);

    $unidades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Búsqueda realizada correctamente.', $unidades);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al buscar unidades.', 500, 'Error interno del servidor');
}
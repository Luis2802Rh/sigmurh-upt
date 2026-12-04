<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

$q = isset($_GET['q']) ? trim($_GET['q']) : '';

if ($q === '') {
    errorResponse('Debes enviar el parámetro de búsqueda q.', 422);
}

$pdo = Database::getConnection();

try {
    $busqueda = '%' . $q . '%';

    $whereClause = "(h.nombre LIKE :q1
           OR h.medida LIKE :q2
           OR h.marca LIKE :q3
           OR h.ubicacion LIKE :q4
           OR c.nombre LIKE :q5
           OR u.nombre LIKE :q6)";
    
    $params = [
        ':q1' => $busqueda,
        ':q2' => $busqueda,
        ':q3' => $busqueda,
        ':q4' => $busqueda,
        ':q5' => $busqueda,
        ':q6' => $busqueda
    ];

    if ($centroFilter !== null && $centroFilter > 0) {
        $whereClause .= " AND h.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("
        SELECT 
            h.id_herramienta,
            h.id_categoria_herramienta,
            h.id_mecanico,
            c.nombre AS categoria,
            u.nombre AS mecanico_asignado,
            h.nombre,
            h.medida,
            h.marca,
            h.descripcion,
            h.ubicacion,
            h.estado,
            h.costo,
            h.costo AS precio,
            h.fecha_registro,
            h.foto
        FROM herramientas h
        LEFT JOIN categorias_herramientas c 
            ON h.id_categoria_herramienta = c.id_categoria_herramienta
        LEFT JOIN usuarios u
            ON h.id_mecanico = u.id_usuario
        WHERE $whereClause
        ORDER BY h.nombre ASC
        LIMIT 50
    ");

    $stmt->execute($params);

    $herramientas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Búsqueda realizada correctamente.', $herramientas);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al buscar herramientas.', 500, 'Error interno del servidor');
}
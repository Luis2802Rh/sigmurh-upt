<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

$q = trim((string)getQueryParam('q', ''));

if ($q === '') {
    errorResponse('Debes enviar el parámetro de búsqueda q.', 422);
}

try {
    $pdo = Database::getConnection();
    $busqueda = buildLikeQuery($q);

    $whereClause = "(r.nombre LIKE :q1
           OR r.numero_parte LIKE :q2
           OR r.marca LIKE :q3
           OR r.numero_interno LIKE :q4
           OR c.nombre LIKE :q5
           OR r.descripcion LIKE :q6)";
    $params = [
        ':q1' => $busqueda,
        ':q2' => $busqueda,
        ':q3' => $busqueda,
        ':q4' => $busqueda,
        ':q5' => $busqueda,
        ':q6' => $busqueda,
    ];

    if ($centroFilter !== null && $centroFilter > 0) {
        $whereClause .= " AND r.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("
        SELECT 
            r.*, 
            c.nombre AS categoria
        FROM refacciones r
        LEFT JOIN categorias_refacciones c 
            ON c.id_categoria_refaccion = r.id_categoria_refaccion
        WHERE $whereClause
        ORDER BY r.nombre ASC
        LIMIT 50
    ");

    $stmt->execute($params);

    successResponse('Búsqueda realizada correctamente.', $stmt->fetchAll(PDO::FETCH_ASSOC));

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al buscar refacciones.', 500, 'Error interno del servidor');
}
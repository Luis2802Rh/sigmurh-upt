<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);
$idUnidad = (int)getQueryParam('id_unidad', 0);

if ($idUnidad <= 0) {
    errorResponse('ID de unidad no válido.', 422);
}

try {
    $pdo = Database::getConnection();

    // Aislamiento por Centro Operativo: la unidad debe pertenecer al centro autorizado.
    $stmtUn = $pdo->prepare("SELECT id_centro FROM unidades WHERE id_unidad = :id LIMIT 1");
    $stmtUn->execute([':id' => $idUnidad]);
    $unidad = $stmtUn->fetch();
    if (!$unidad) {
        errorResponse('La unidad no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unidad['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar mantenimientos de una unidad de otro centro operativo.', 403);
    }

    $whereClause = "s.id_unidad = :id_unidad";
    $params = [':id_unidad' => $idUnidad];
    if ($centroFilter !== null && $centroFilter > 0) {
        $whereClause .= " AND s.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("SELECT s.*, u.nombre AS responsable, uni.nombre_unidad, uni.estado AS estado_unidad
        FROM servicios_mecanicos s
        LEFT JOIN usuarios u ON u.id_usuario = s.id_usuario
        LEFT JOIN unidades uni ON uni.id_unidad = s.id_unidad
        WHERE $whereClause
        ORDER BY s.fecha_servicio DESC, s.id_servicio DESC");
    $stmt->execute($params);
    successResponse('Servicios de la unidad obtenidos.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener servicios.', 500, 'Error interno del servidor');
}


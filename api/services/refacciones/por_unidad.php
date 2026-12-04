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

    // Validar pertenencia de la unidad al centro autorizado
    $stmtUn = $pdo->prepare("SELECT id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
    $stmtUn->execute([$idUnidad]);
    $unidad = $stmtUn->fetch();
    if (!$unidad) {
        errorResponse('La unidad no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unidad['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar refacciones de una unidad de otro centro operativo.', 403);
    }

    $whereClause = "ur.id_unidad = :id_unidad";
    $params = [':id_unidad' => $idUnidad];
    if ($centroFilter !== null && $centroFilter > 0) {
        $whereClause .= " AND r.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    $stmt = $pdo->prepare("SELECT r.*, c.nombre AS categoria, ur.observaciones AS observaciones_compatibilidad
        FROM unidad_refaccion ur
        INNER JOIN refacciones r ON r.id_refaccion = ur.id_refaccion
        LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion
        WHERE $whereClause
        ORDER BY r.nombre ASC");
    $stmt->execute($params);
    successResponse('Refacciones compatibles obtenidas.', $stmt->fetchAll());
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener refacciones por unidad.', 500, 'Error interno del servidor');
}


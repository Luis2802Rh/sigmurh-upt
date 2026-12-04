<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);
$id = (int)getQueryParam('id', 0);

if ($id <= 0) {
    errorResponse('ID de refacción no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    if ($centroFilter !== null && $centroFilter > 0) {
        $stmt = $pdo->prepare("SELECT r.*, c.nombre AS categoria FROM refacciones r LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion WHERE r.id_refaccion = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $refaccion = $stmt->fetch();
        if (!$refaccion) {
            errorResponse('Refacción no encontrada.', 404);
        }
        if ((int)$refaccion['id_centro'] !== $centroFilter) {
            errorResponse('No tienes permiso para consultar una refacción de otro centro operativo.', 403);
        }
    } else {
        $stmt = $pdo->prepare("SELECT r.*, c.nombre AS categoria FROM refacciones r LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion WHERE r.id_refaccion = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $refaccion = $stmt->fetch();
        if (!$refaccion) {
            errorResponse('Refacción no encontrada.', 404);
        }
    }

    $unidades = $pdo->prepare("SELECT u.* FROM unidad_refaccion ur INNER JOIN unidades u ON u.id_unidad = ur.id_unidad WHERE ur.id_refaccion = :id ORDER BY u.nombre_unidad ASC");
    $unidades->execute([':id' => $id]);

    $movimientos = $pdo->prepare("
        SELECT m.*, u.nombre AS usuario_nombre, un.nombre_unidad 
        FROM movimientos_refacciones m 
        LEFT JOIN usuarios u ON m.id_usuario = u.id_usuario 
        LEFT JOIN unidades un ON m.id_unidad = un.id_unidad 
        WHERE m.id_refaccion = :id 
        ORDER BY m.fecha_movimiento DESC 
        LIMIT 50
    ");
    $movimientos->execute([':id' => $id]);

    successResponse('Detalle de refacción obtenido.', [
        'refaccion' => $refaccion,
        'unidades_compatibles' => $unidades->fetchAll(),
        'ultimos_movimientos' => $movimientos->fetchAll(),
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener detalle de refacción.', 500, 'Error interno del servidor');
}

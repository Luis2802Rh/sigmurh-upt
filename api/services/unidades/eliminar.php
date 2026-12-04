<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema']);

$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
$id = isset($data['id_unidad']) ? (int)$data['id_unidad'] : 0;

if ($id <= 0) {
    errorResponse('ID de unidad no válido.', 400);
}

try {
    $pdo = Database::getConnection();

    // Verificar pertenencia de la unidad al centro autorizado antes de eliminar.
    $stmtPhoto = $pdo->prepare("SELECT id_centro, foto FROM unidades WHERE id_unidad = ?");
    $stmtPhoto->execute([$id]);
    $unit = $stmtPhoto->fetch(PDO::FETCH_ASSOC);
    if ($unit === false) {
        errorResponse('La unidad especificada no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unit['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para eliminar una unidad de otro centro operativo.', 403);
    }
    $foto = $unit['foto'];
    $id_centro_unidad = (int)$unit['id_centro'];

    // Iniciar transacción
    $pdo->beginTransaction();

    // Registrar log ELIMINACION_UNIDAD (el trigger llenará el snapshot de la unidad antes del delete)
    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
        VALUES (:id_unidad, :id_usuario, 'baja', 'ELIMINACION_UNIDAD', 'Eliminación física de la unidad', :id_centro)");
    $stmtAudit->execute([
        ':id_unidad' => $id,
        ':id_usuario' => $user['id_usuario'],
        ':id_centro' => $id_centro_unidad,
    ]);

    // 1. Eliminar incidencias registradas de la unidad
    $stmtCleanIncidencias = $pdo->prepare("DELETE FROM incidencias WHERE id_unidad = ?");
    $stmtCleanIncidencias->execute([$id]);

    // 2. Eliminar de la base de datos la unidad
    $stmtDelete = $pdo->prepare("DELETE FROM unidades WHERE id_unidad = ? AND id_centro = ?");
    $stmtDelete->execute([$id, $id_centro_unidad]);

    $pdo->commit();

    // Borrar físicamente el archivo de la foto de la unidad
    if (!empty($foto)) {
        $filePath = __DIR__ . '/../../../' . $foto;
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    successResponse('Unidad eliminada correctamente y registros históricos preservados.');
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar la unidad.', 500, 'Error interno del servidor');
}



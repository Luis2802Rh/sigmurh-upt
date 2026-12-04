<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

require_once __DIR__ . '/../../core/centro_alertas.php';

requireMethod('POST');
$user = requireAuth();
$data = getJsonInput();
requireFields($data, ['id_notificacion']);

$id = $data['id_notificacion'];

try {
    $pdo = Database::getConnection();

    $idCentro = requireCentroContext($user);

    if (is_string($id) && str_starts_with($id, 'alert_')) {
        // Alerta unificada: se archiva para este usuario en particular
        $success = centroArchivar($pdo, $user, $id, 'alerta', true);
        if ($success) {
            successResponse('Alerta eliminada.');
        } else {
            errorResponse('Alerta no encontrada.', 404);
        }
    } else if (is_numeric($id)) {
        // Solo se permite DELETE físico sobre notificaciones individuales exclusivas del usuario autenticado;
        // las notificaciones de rol o grupales SIEMPRE se archivan por usuario sin afectar a terceros.
        $stmt = $pdo->prepare("DELETE FROM notificaciones
            WHERE id_notificacion = :id
              AND id_centro = :id_centro
              AND id_usuario = :id_usuario");
        $stmt->execute([
            ':id' => (int)$id,
            ':id_centro' => $idCentro,
            ':id_usuario' => $user['id_usuario'],
        ]);

        if ($stmt->rowCount() === 0) {
            $success = centroArchivar($pdo, $user, (int)$id, 'notificacion', true);
            if ($success) {
                successResponse('Notificación eliminada.');
            } else {
                errorResponse('Notificación no encontrada o sin permiso.', 404);
            }
        } else {
            successResponse('Notificación eliminada.');
        }
    } else {
        errorResponse('ID de notificación no válido.', 422);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al eliminar notificación.', 500, 'Error interno del servidor');
}

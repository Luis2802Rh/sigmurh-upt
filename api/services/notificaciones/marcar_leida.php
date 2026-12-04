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

try {
    $pdo = Database::getConnection();

    if (isset($data['marcar_todas']) && $data['marcar_todas']) {
        centroMarcarTodasLeidas($pdo, $user);
        successResponse('Todas las notificaciones activas fueron marcadas como leídas.');
    }

    $id = $data['id'] ?? $data['id_notificacion'] ?? null;
    $fuente = $data['fuente'] ?? null;

    if ($id !== null && $id !== '') {
        if (!$fuente) {
            if (is_string($id) && str_starts_with($id, 'alert_')) {
                $fuente = 'alerta';
            } elseif (is_string($id) && str_starts_with($id, 'stock_')) {
                $fuente = 'stock_virtual';
            } else {
                $fuente = 'notificacion';
            }
        }
        $ok = centroMarcarLeida($pdo, $user, $id, $fuente);
        if (!$ok) {
            errorResponse('No tienes permiso para acceder o modificar una notificación de otro centro operativo.', 403);
        }
        successResponse('Notificación marcada como leída.');
    }

    centroMarcarTodasLeidas($pdo, $user);
    successResponse('Todas las notificaciones activas fueron marcadas como leídas.');
} catch (\Throwable $e) {
    error_log("Error en marcar_leida.php: " . $e->getMessage());
    errorResponse('Error al actualizar notificaciones.', 500, 'Error interno del servidor');
}

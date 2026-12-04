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

$id = $data['id'] ?? $data['id_notificacion'] ?? $data['id_alerta'] ?? null;
$fuente = $data['fuente'] ?? null;

if ($id === null || $id === '') {
    errorResponse('Se requiere id para dejar de ignorar.', 422);
}

try {
    $pdo = Database::getConnection();

    if (!$fuente) {
        if (is_string($id) && str_starts_with($id, 'alert_')) {
            $fuente = 'alerta';
        } else {
            $fuente = 'notificacion';
        }
    }

    $ok = centroIgnorar($pdo, $user, $id, $fuente, false);
    if ($ok) {
        successResponse('Alerta reactivada correctamente.');
    } else {
        errorResponse('No se pudo reactivar la alerta.', 422);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al reactivar la alerta.', 500, 'Error interno del servidor');
}

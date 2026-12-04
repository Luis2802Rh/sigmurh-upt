<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth();
$token = getBearerToken();
$pdo = Database::getConnection();
$data = getJsonInput();
$fcmTokenInput = isset($data['fcm_token']) ? trim((string)$data['fcm_token']) : (isset($data['token_fcm']) ? trim((string)$data['token_fcm']) : '');

try {
    $idSesion = isset($user['id_sesion']) ? (int)$user['id_sesion'] : 0;

    // Revocar / cerrar la sesión activa en MySQL.
    // Por arquitectura de seguridad (Etapa 5), la revocación de la sesión en `sesiones`
    // basta por sí sola para impedir cualquier envío push futuro al dispositivo asociado,
    // sin necesidad de modificar, desactivar ni eliminar registros en `fcm_tokens` ni `device_tokens`.
    if ($idSesion > 0) {
        $stmt = $pdo->prepare("UPDATE sesiones SET estado = 'cerrada' WHERE id_sesion = :sid AND token = :token");
        $stmt->execute([':sid' => $idSesion, ':token' => $token]);
    } else {
        $stmt = $pdo->prepare("UPDATE sesiones SET estado = 'cerrada' WHERE token = :token");
        $stmt->execute([':token' => $token]);
    }

    successResponse('Sesión cerrada correctamente.');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al cerrar sesión.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo usuarios autenticados
$userData = requireAuth();
requireMethod('POST');

$data = (!empty($_POST) && is_array($_POST)) ? $_POST : getJsonInput();
requireFields($data, ['password_actual', 'password_nueva']);

$pdo = Database::getConnection();

try {
    // 1. Obtener el hash actual del usuario
    $stmt = $pdo->prepare("SELECT password_hash FROM usuarios WHERE id_usuario = ?");
    $stmt->execute([$userData['id_usuario']]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($data['password_actual'], $user['password_hash'])) {
        errorResponse('La contraseña actual es incorrecta.', 400);
    }

    // 2. Validar longitud de la nueva
    if (strlen($data['password_nueva']) < 6) {
        errorResponse('La nueva contraseña debe tener al menos 6 caracteres.', 400);
    }

    // 3. Actualizar
    $newHash = password_hash($data['password_nueva'], PASSWORD_DEFAULT);
    $update = $pdo->prepare("UPDATE usuarios SET password_hash = ? WHERE id_usuario = ?");
    $update->execute([$newHash, $userData['id_usuario']]);

    // 4. Revocar otras sesiones activas del usuario (preservando la sesión actual)
    $currentSessionId = isset($userData['id_sesion']) ? (int)$userData['id_sesion'] : 0;
    if ($currentSessionId > 0) {
        $revokeStmt = $pdo->prepare("UPDATE sesiones SET estado = 'cerrada' WHERE id_usuario = ? AND id_sesion != ? AND estado = 'activa'");
        $revokeStmt->execute([$userData['id_usuario'], $currentSessionId]);
    }

    successResponse('Contraseña actualizada correctamente.');

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar la contraseña.', 500, 'Error interno del servidor');
}

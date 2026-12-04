<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo usuarios autenticados
$userData = requireAuth();
requireMethod('POST');

$data = getJsonInput();
requireFields($data, ['nuevo_correo', 'password_actual']);

$nuevoCorreo = trim($data['nuevo_correo']);
if (!filter_var($nuevoCorreo, FILTER_VALIDATE_EMAIL)) {
    errorResponse('Formato de correo inválido.', 400);
}

$pdo = Database::getConnection();

try {
    // 1. Obtener datos actuales para verificar contraseña
    $stmt = $pdo->prepare("SELECT password_hash FROM usuarios WHERE id_usuario = ?");
    $stmt->execute([$userData['id_usuario']]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($data['password_actual'], $user['password_hash'])) {
        errorResponse('La contraseña actual es incorrecta.', 400);
    }

    // 2. Verificar que el correo no esté en uso
    $stmtCheck = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = ? AND id_usuario != ?");
    $stmtCheck->execute([$nuevoCorreo, $userData['id_usuario']]);
    if ($stmtCheck->fetch()) {
        errorResponse('El correo ya está registrado en otro usuario.', 400);
    }

    // 3. Actualizar
    $update = $pdo->prepare("UPDATE usuarios SET correo = ? WHERE id_usuario = ?");
    $update->execute([$nuevoCorreo, $userData['id_usuario']]);

    successResponse('Correo electrónico actualizado correctamente.', ['correo' => $nuevoCorreo]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar el correo.', 500, 'Error interno del servidor');
}

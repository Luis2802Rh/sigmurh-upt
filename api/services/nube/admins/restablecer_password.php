<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
requireAuth(['nube']);

$data               = getJsonInput();
$id                 = (int)($data['id_usuario'] ?? 0);
$passwordNueva      = $data['password_nueva'] ?? ($data['password'] ?? '');
$confirmarPassword = $data['confirmar_password'] ?? ($data['confirm_password'] ?? '');

if ($id <= 0) {
    errorResponse('ID de usuario no válido.', 422);
}

if (empty($passwordNueva)) {
    errorResponse('La nueva contraseña es obligatoria.', 400);
}

if (!empty($confirmarPassword) && $passwordNueva !== $confirmarPassword) {
    errorResponse('La contraseña y su confirmación no coinciden.', 400);
}

if (strlen($passwordNueva) < 6) {
    errorResponse('La nueva contraseña debe tener al menos 6 caracteres.', 400);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el usuario existe y es un administrador de sistema
    $check = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE id_usuario = :id AND rol = 'administrador_sistema' LIMIT 1");
    $check->execute([':id' => $id]);
    if (!$check->fetch()) {
        errorResponse('Administrador de sistema no encontrado.', 404);
    }

    // 2. Cifrar con password_hash() y actualizar
    $newHash = password_hash($passwordNueva, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("
        UPDATE usuarios
        SET password_hash = :hash
        WHERE id_usuario = :id AND rol = 'administrador_sistema'
    ");
    $stmt->execute([
        ':hash' => $newHash,
        ':id'   => $id
    ]);

    successResponse('Contraseña restablecida correctamente.');

} catch (PDOException $e) {
    error_log('Error restableciendo contraseña de administrador de sistema: ' . $e->getMessage());
    errorResponse('Error al restablecer la contraseña del administrador de sistema.', 500);
}

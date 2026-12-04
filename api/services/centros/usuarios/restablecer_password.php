<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'nube']);

$data               = getJsonInput();
$id                 = (int)($data['id_usuario'] ?? 0);
$id_centro_env      = (int)($data['id_centro'] ?? 0);
$passwordNueva      = $data['password_nueva'] ?? ($data['password'] ?? '');
$confirmarPassword = $data['confirmar_password'] ?? ($data['confirm_password'] ?? '');

if ($user['rol'] === 'administrador_sistema') {
    $id_centro = requireCentroContext($user);
    if ($id_centro_env > 0 && $id_centro_env !== $id_centro) {
        errorResponse('Operación denegada: El centro indicado no coincide con el centro activo de tu sesión.', 403);
    }
} else {
    $id_centro = $id_centro_env;
}

if ($id <= 0 || $id_centro <= 0) {
    errorResponse('El ID de usuario e ID de centro son obligatorios.', 422);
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

    // 1. Verificar que el usuario existe en este centro y es administrador de centro o mecánico
    $check = $pdo->prepare("
        SELECT id_usuario, nombre, rol 
        FROM usuarios 
        WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico') 
        LIMIT 1
    ");
    $check->execute([':id' => $id, ':id_centro' => $id_centro]);
    $userRow = $check->fetch(PDO::FETCH_ASSOC);

    if (!$userRow) {
        errorResponse('Usuario no encontrado en este centro operativo o pertenece a un rol no modificable desde este módulo.', 404);
    }

    // 2. Cifrar con password_hash() y actualizar
    $newHash = password_hash($passwordNueva, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("
        UPDATE usuarios
        SET password_hash = :hash
        WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico')
    ");
    $stmt->execute([
        ':hash'      => $newHash,
        ':id'        => $id,
        ':id_centro' => $id_centro
    ]);

    $roleLabel = ($userRow['rol'] === 'administrador') ? 'Administrador de Centro' : 'Mecánico';

    successResponse("Contraseña restablecida correctamente para el {$roleLabel} '{$userRow['nombre']}'.");

} catch (PDOException $e) {
    error_log('Error restableciendo contraseña de usuario de centro: ' . $e->getMessage());
    errorResponse('Error al restablecer la contraseña del usuario del centro.', 500);
}

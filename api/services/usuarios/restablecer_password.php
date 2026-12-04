<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/audit_helper.php';

requireMethod('POST');
$currentUser = requireAuth(['nube', 'administrador_sistema', 'administrador']);

$data = !empty($_POST) ? $_POST : getJsonInput();
$id_usuario = (int)($data['id_usuario'] ?? 0);
$passwordNueva = $data['password_nueva'] ?? ($data['password'] ?? '');
$confirmarPassword = $data['confirmar_password'] ?? ($data['confirm_password'] ?? '');

if ($id_usuario <= 0) {
    errorResponse('El ID de usuario es obligatorio.', 422);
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

    $check = $pdo->prepare("SELECT id_usuario, nombre, rol, id_centro FROM usuarios WHERE id_usuario = :id LIMIT 1");
    $check->execute([':id' => $id_usuario]);
    $targetUser = $check->fetch(PDO::FETCH_ASSOC);

    if (!$targetUser) {
        errorResponse('Usuario no encontrado.', 404);
    }

    if ($currentUser['rol'] === 'administrador') {
        $adminCentro = (int)($currentUser['id_centro'] ?? 0);
        if ($targetUser['id_centro'] != $adminCentro || $targetUser['rol'] !== 'mecanico') {
            errorResponse('Acceso denegado: Únicamente puedes restablecer la contraseña de Mecánicos de tu centro operativo.', 403);
        }
    } elseif ($currentUser['rol'] === 'administrador_sistema') {
        $centroContext = requireCentroContext($currentUser);
        if (!in_array($targetUser['rol'], ['administrador', 'mecanico'], true)) {
            errorResponse('Acceso denegado: Este módulo únicamente administra usuarios de centro (Administrador/Mecánico).', 403);
        }
        if ((int)$targetUser['id_centro'] !== $centroContext) {
            errorResponse('Acceso denegado: El usuario no pertenece al centro operativo activo de tu sesión.', 403);
        }
    } elseif ($targetUser['rol'] === 'nube' || $targetUser['rol'] === 'administrador_sistema') {
        errorResponse('No se pueden restablecer contraseñas de cuentas de nivel sistema desde este módulo.', 403);
    }

    $newHash = password_hash($passwordNueva, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("UPDATE usuarios SET password_hash = :hash WHERE id_usuario = :id");
    $stmt->execute([
        ':hash' => $newHash,
        ':id'   => $id_usuario
    ]);

    // Revocar sesiones activas del usuario tras el restablecimiento de contraseña
    $stmtRevoke = $pdo->prepare("UPDATE sesiones SET estado = 'cerrada' WHERE id_usuario = :id AND estado = 'activa'");
    $stmtRevoke->execute([':id' => $id_usuario]);

    if ($targetUser['rol'] === 'mecanico') {
        logMecanicoAudit($pdo, $currentUser, $id_usuario, $targetUser['nombre'], 'cambio_password', 'RESTABLECER_PASSWORD_MECANICO', "Restablecimiento de contraseña para el mecánico: {$targetUser['nombre']}", "Contraseña actualizada por el administrador de centro", 'activo', (int)$targetUser['id_centro']);
    }

    successResponse("Contraseña restablecida correctamente para '{$targetUser['nombre']}'.");

} catch (PDOException $e) {
    error_log('Error en usuarios/restablecer_password.php: ' . $e->getMessage());
    errorResponse('Error al restablecer la contraseña.', 500);
}


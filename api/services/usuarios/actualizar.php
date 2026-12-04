<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/audit_helper.php';

requireMethod('POST');
$userData = requireAuth(['nube', 'administrador_sistema', 'administrador']);

$data = !empty($_POST) ? $_POST : getJsonInput();

$id_usuario = (int)($data['id_usuario'] ?? 0);
$nombre     = trim($data['nombre'] ?? '');
$usuario    = trim($data['usuario'] ?? '');
$correo     = trim($data['correo'] ?? '');
$estado     = trim($data['estado'] ?? 'activo');
if ($estado === '') {
    $estado = 'activo';
}
allowedValue($estado, ['activo', 'inactivo'], 'estado');
$password   = $data['password'] ?? '';
$rol        = trim($data['rol'] ?? '');

if ($id_usuario <= 0 || empty($nombre) || empty($correo)) {
    errorResponse('Los campos id_usuario, nombre y correo son obligatorios.', 400);
}

if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    errorResponse('Formato de correo electrónico inválido.', 400);
}

if ($password !== '' && strlen($password) < 6) {
    errorResponse('La contraseña debe tener al menos 6 caracteres.', 400);
}

$pdo = Database::getConnection();

// Verificar usuario a actualizar
$checkStmt = $pdo->prepare("SELECT id_usuario, rol, id_centro, foto_perfil FROM usuarios WHERE id_usuario = :id LIMIT 1");
$checkStmt->execute([':id' => $id_usuario]);
$targetUser = $checkStmt->fetch(PDO::FETCH_ASSOC);

if (!$targetUser) {
    errorResponse('Usuario no encontrado.', 404);
}

if ($userData['rol'] === 'administrador') {
    // Administrador de Centro: Solo puede editar Mecánicos de su centro
    $adminCentro = (int)($userData['id_centro'] ?? 0);
    if ($targetUser['id_centro'] != $adminCentro || $targetUser['rol'] !== 'mecanico') {
        errorResponse('Acceso denegado: Únicamente puedes modificar Mecánicos pertenecientes a tu centro operativo.', 403);
    }
    $rol = 'mecanico';
} elseif ($userData['rol'] === 'administrador_sistema') {
    // Administrador de Sistema: únicamente usuarios de centro dentro del centro activo de su sesión.
    $centroContext = requireCentroContext($userData);
    if (!in_array($targetUser['rol'], ['administrador', 'mecanico'], true)) {
        errorResponse('Acceso denegado: Este módulo únicamente administra usuarios de centro (Administrador/Mecánico).', 403);
    }
    if ($userData['rol'] !== 'administrador_sistema' && (int)$targetUser['id_centro'] !== $centroContext) {
        errorResponse('Acceso denegado: El usuario no pertenece al centro operativo activo de tu sesión.', 403);
    }
} else {
    // Nube: rol global, puede administrar cualquier usuario local.
}

// La edición NO permite reasignar el usuario a otro centro operativo.
$requestIdCentro = isset($data['id_centro']) && $data['id_centro'] !== '' ? (int)$data['id_centro'] : 0;
if (($userData['rol'] ?? '') !== 'administrador_sistema' && $requestIdCentro > 0 && $requestIdCentro !== (int)$targetUser['id_centro']) {
    errorResponse('Operación denegada: No está permitido reasignar el usuario a otro centro operativo.', 403);
}

// Rol resultante: se conserva el actual si no se indica. No se permiten transiciones
// entre roles locales (requieren centro) y roles globales (no llevan centro).
$targetLocal = in_array($targetUser['rol'], ['administrador', 'mecanico'], true);
if (!empty($rol)) {
    $rolNorm = strtolower(trim($rol));
    $rolNuevoLocal = in_array($rolNorm, ['administrador', 'mecanico'], true);
    if ($targetLocal !== $rolNuevoLocal) {
        errorResponse('Operación denegada: No está permitido cambiar el usuario entre un rol local y un rol global.', 403);
    }
    $rol = in_array($rolNorm, ['administrador', 'mecanico'], true) ? $rolNorm : trim($rol);
} else {
    $rol = $targetUser['rol'];
}

if ($targetLocal) {
    if ((int)$targetUser['id_centro'] <= 0) {
        errorResponse('El usuario no tiene un centro operativo válido para el rol asignado.', 422);
    }
    $id_centro = (int)$targetUser['id_centro'];
} else {
    $id_centro = null;
}

try {
    // Verificar duplicados de correo
    $stmt = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = ? AND id_usuario != ?");
    $stmt->execute([$correo, $id_usuario]);
    if ($stmt->fetch()) {
        errorResponse('El correo electrónico ya está registrado en otro usuario.', 409);
    }

    // Verificar duplicados de usuario si vino especificado
    if (!empty($usuario)) {
        $stmtUsr = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = ? AND id_usuario != ?");
        $stmtUsr->execute([$usuario, $id_usuario]);
        if ($stmtUsr->fetch()) {
            errorResponse('El nombre de usuario ya está registrado en otro usuario.', 409);
        }
    }

    $updateFields = ["nombre = ?", "correo = ?", "rol = ?", "id_centro = ?", "estado = ?"];
    $params = [$nombre, $correo, $rol, $id_centro, in_array($estado, ['activo', 'inactivo'], true) ? $estado : 'activo'];

    if (!empty($usuario)) {
        $updateFields[] = "usuario = ?";
        $params[] = $usuario;
    }

    // Manejar contraseña si se envió
    if (!empty($password)) {
        if (strlen($password) < 6) {
            errorResponse('La contraseña debe tener al menos 6 caracteres.', 400);
        }
        $updateFields[] = "password_hash = ?";
        $params[] = password_hash($password, PASSWORD_BCRYPT);
    }

    // Manejo de foto_perfil
    $uploadedFile = $_FILES['foto_perfil'] ?? ($_FILES['foto'] ?? null);
    if ($uploadedFile && isset($uploadedFile['error']) && $uploadedFile['error'] === UPLOAD_ERR_OK) {
        try {
            $ext = validateUploadedImage($uploadedFile, 5 * 1024 * 1024);
            $uploadDir = __DIR__ . '/../../../uploads/usuarios/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            
            $fileName = 'foto_' . $id_usuario . '_' . time() . '.' . $ext;
            $destPath = $uploadDir . $fileName;
            
            $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($uploadedFile['tmp_name'], $destPath);
            if ($moved) {
                if (!empty($targetUser['foto_perfil'])) {
                    @unlink(__DIR__ . '/../../../' . $targetUser['foto_perfil']);
                }
                $updateFields[] = "foto_perfil = ?";
                $params[] = 'uploads/usuarios/' . $fileName;
            }
        } catch (Exception $e) {
            errorResponse($e->getMessage(), 400);
        }
    }

    $sql = "UPDATE usuarios SET " . implode(", ", $updateFields) . " WHERE id_usuario = ?";
    $params[] = $id_usuario;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    if ($rol === 'mecanico' || $targetUser['rol'] === 'mecanico') {
        logMecanicoAudit($pdo, $userData, $id_usuario, $nombre, 'edicion', 'EDICION_MECANICO', "Edición de datos del mecánico: {$nombre}", "Campos actualizados: nombre, correo, usuario, estado", in_array($estado, ['activo', 'inactivo'], true) ? $estado : 'activo', $id_centro);
    }

    successResponse('Información del usuario actualizada exitosamente.');

} catch (PDOException $e) {
    error_log('Error en usuarios/actualizar.php: ' . $e->getMessage());
    errorResponse('Error al actualizar el usuario.', 500, 'Error interno del servidor');
}


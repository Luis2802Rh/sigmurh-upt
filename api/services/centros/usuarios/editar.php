<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../core/helpers.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'nube']);

$inputData = !empty($_POST) ? $_POST : getJsonInput();

$id            = (int)($inputData['id_usuario'] ?? 0);
$id_centro_enviado = (int)($inputData['id_centro'] ?? 0);
$nombre        = trim($inputData['nombre'] ?? '');
$usuario       = trim($inputData['usuario'] ?? '');
$correo        = trim($inputData['correo'] ?? '');
$estado        = trim($inputData['estado'] ?? 'activo');
$eliminarFoto  = !empty($inputData['eliminar_foto']) && ($inputData['eliminar_foto'] === 'true' || $inputData['eliminar_foto'] === '1' || $inputData['eliminar_foto'] === true);

if (empty($nombre) || empty($usuario) || empty($correo)) {
    errorResponse('El nombre, usuario y correo son obligatorios.', 400);
}
if (!in_array($estado, ['activo', 'inactivo'], true)) {
    $estado = 'activo';
}
if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    errorResponse('El formato del correo electrónico no es válido.', 400);
}

// El centro se resuelve desde el contexto autenticado; la edición no reasigna
// usuarios a otro centro (el UPDATE restringe por id_centro y no lo modifica).
if ($user['rol'] === 'administrador_sistema') {
    $id_centro = requireCentroContext($user);
    if ($id_centro_enviado > 0 && $id_centro_enviado !== $id_centro) {
        errorResponse('Operación denegada: El centro indicado no coincide con el centro activo de tu sesión.', 403);
    }
} else {
    $id_centro = $id_centro_enviado;
}

if ($id <= 0 || $id_centro <= 0) {
    errorResponse('El ID de usuario e ID de centro son obligatorios.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el usuario existe, pertenece al id_centro especificado y es administrador o mecánico
    $check = $pdo->prepare("
        SELECT id_usuario, rol, id_centro, foto_perfil 
        FROM usuarios 
        WHERE id_usuario = :id 
        LIMIT 1
    ");
    $check->execute([':id' => $id]);
    $anyUser = $check->fetch(PDO::FETCH_ASSOC);

    if (!$anyUser || !in_array($anyUser['rol'], ['administrador', 'mecanico'], true)) {
        errorResponse('Usuario no encontrado en este centro operativo o pertenece a un rol no modificable desde este módulo.', 404);
    }

    // La edición NO permite reasignar el usuario a otro centro operativo.
    if ((int)$anyUser['id_centro'] !== $id_centro) {
        errorResponse('Operación denegada: No está permitido reasignar el usuario a otro centro operativo.', 403);
    }

    $userRow = $anyUser;

    $oldFoto = $userRow['foto_perfil'];
    $newFotoPath = $oldFoto;

    // 2. Verificar duplicados de correo (excluyendo el actual)
    $dupCorreo = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = :correo AND id_usuario != :id LIMIT 1");
    $dupCorreo->execute([':correo' => $correo, ':id' => $id]);
    if ($dupCorreo->fetch()) {
        errorResponse('Ya existe otro usuario registrado con este correo.', 409);
    }

    // 3. Verificar duplicados de nombre de usuario (excluyendo el actual)
    $dupUsuario = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = :usuario AND id_usuario != :id LIMIT 1");
    $dupUsuario->execute([':usuario' => $usuario, ':id' => $id]);
    if ($dupUsuario->fetch()) {
        errorResponse('Ya existe otro usuario registrado con este nombre de usuario.', 409);
    }

    // 4. Procesar Foto de Perfil si fue enviada o si solicitó eliminación
    $uploadedFile = $_FILES['foto_perfil'] ?? ($_FILES['foto'] ?? null);

    if ($uploadedFile && isset($uploadedFile['error']) && $uploadedFile['error'] === UPLOAD_ERR_OK) {
        $ext = validateUploadedImage($uploadedFile, 5 * 1024 * 1024);
        
        $uploadDir = __DIR__ . '/../../../../uploads/usuarios/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        
        $fileName = 'profile_' . $id . '_' . time() . '.' . $ext;
        $destPath = $uploadDir . $fileName;
        
        $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($uploadedFile['tmp_name'], $destPath);
        if (!$moved) {
            errorResponse('Error al guardar la nueva fotografía en el servidor.', 500);
        }
        
        $newFotoPath = 'uploads/usuarios/' . $fileName;

        // Borrar foto anterior si existía
        if (!empty($oldFoto)) {
            $oldFilePath = __DIR__ . '/../../../../' . $oldFoto;
            if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                @unlink($oldFilePath);
            }
        }
    } elseif ($eliminarFoto) {
        $newFotoPath = null;
        if (!empty($oldFoto)) {
            $oldFilePath = __DIR__ . '/../../../../' . $oldFoto;
            if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                @unlink($oldFilePath);
            }
        }
    }

    // 5. Actualizar usuario en BD
    $stmt = $pdo->prepare("
        UPDATE usuarios
        SET nombre = :nombre, usuario = :usuario, correo = :correo, estado = :estado, foto_perfil = :foto_perfil
        WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico')
    ");
    $stmt->execute([
        ':nombre'      => $nombre,
        ':usuario'     => $usuario,
        ':correo'      => $correo,
        ':estado'      => $estado,
        ':foto_perfil' => $newFotoPath,
        ':id'          => $id,
        ':id_centro'   => $id_centro
    ]);

    successResponse('Información de usuario del centro actualizada correctamente.', [
        'id_usuario'  => $id,
        'nombre'      => $nombre,
        'usuario'     => $usuario,
        'correo'      => $correo,
        'estado'      => $estado,
        'foto_perfil' => $newFotoPath
    ]);

} catch (Exception $e) {
    error_log('Error actualizando usuario de centro: ' . $e->getMessage());
    errorResponse('Error al actualizar el usuario del centro operativo.', 500);
}

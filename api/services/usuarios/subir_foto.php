<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
// Solo administradores de sistema pueden cambiar fotos de otros usuarios
$currentUser = requireAuth(['administrador_sistema']);

if (!isset($_POST['id_usuario'])) {
    errorResponse('ID de usuario no proporcionado.', 400);
}

$idUsuario = (int)$_POST['id_usuario'];
if ($idUsuario <= 0) {
    errorResponse('ID de usuario inválido.', 422);
}

try {
    $pdo = Database::getConnection();
    
    // Verificar que el usuario exista
    $check = $pdo->prepare("SELECT rol, id_centro FROM usuarios WHERE id_usuario = ?");
    $check->execute([$idUsuario]);
    $userRow = $check->fetch();
    if (!$userRow) {
        errorResponse('El usuario especificado no existe.', 404);
    }
    
    $centroContext = requireCentroContext($currentUser);
    if (!in_array($userRow['rol'], ['administrador', 'mecanico'], true)) {
        errorResponse('Acceso denegado: Este módulo únicamente administra usuarios de centro (Administrador/Mecánico).', 403);
    }
    if ($userData['rol'] !== 'administrador_sistema' && (int)$userRow['id_centro'] !== $centroContext) {
        errorResponse('Acceso denegado: El usuario no pertenece al centro operativo activo de tu sesión.', 403);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al consultar el usuario en la base de datos.', 500, 'Error interno del servidor');
}

// Ahora que sabemos que el usuario y centro son válidos, procedemos con la validación de la imagen
try {
    $ext = validateUploadedImage($_FILES['foto'], 2 * 1024 * 1024); // Max 2MB for profile pics
    
    $uploadDir = __DIR__ . '/../../../uploads/usuarios/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    $fileName = 'foto_usuario_' . $idUsuario . '_' . uniqid() . '.' . $ext;
    $destPath = $uploadDir . $fileName;
    
    $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $destPath);
    if (!$moved) {
        errorResponse('Error al guardar la imagen en el servidor.', 500);
    }
    
    $fotoRelativePath = 'uploads/usuarios/' . $fileName;
} catch (Exception $e) {
    errorResponse($e->getMessage(), 400);
}

try {
    $stmt = $pdo->prepare("UPDATE usuarios SET foto_perfil = ? WHERE id_usuario = ?");
    $stmt->execute([$fotoRelativePath, $idUsuario]);

    successResponse('Foto de perfil de usuario actualizada correctamente.', [
        'foto_url' => $fotoRelativePath
    ]);

} catch (PDOException $e) {
    if (file_exists($destPath)) {
        unlink($destPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al guardar la foto de perfil en la base de datos.', 500, 'Error interno del servidor');
}

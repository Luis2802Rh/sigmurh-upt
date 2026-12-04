<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$currentUser = requireAuth(['administrador_sistema']);

$data = getJsonInput();

$idUsuario = isset($data['id_usuario']) ? (int)$data['id_usuario'] : 0;
if ($idUsuario <= 0) {
    errorResponse('ID de usuario no válido.', 400);
}

try {
    $pdo = Database::getConnection();
    
    // Obtener la ruta de la foto actual para eliminarla físicamente (opcional)
    $stmtSelect = $pdo->prepare("SELECT rol, id_centro, foto_perfil FROM usuarios WHERE id_usuario = ?");
    $stmtSelect->execute([$idUsuario]);
    $user = $stmtSelect->fetch();
    
    if (!$user) {
        errorResponse('Usuario no encontrado.', 404);
    }
    
    $centroContext = requireCentroContext($currentUser);
    if (!in_array($user['rol'], ['administrador', 'mecanico'], true)) {
        errorResponse('Acceso denegado: Este módulo únicamente administra usuarios de centro (Administrador/Mecánico).', 403);
    }
    if ($userData['rol'] !== 'administrador_sistema' && (int)$user['id_centro'] !== $centroContext) {
        errorResponse('Acceso denegado: El usuario no pertenece al centro operativo activo de tu sesión.', 403);
    }
    
    $fotoActual = $user['foto_perfil'];

    $stmtUpdate = $pdo->prepare("UPDATE usuarios SET foto_perfil = NULL WHERE id_usuario = ?");
    $stmtUpdate->execute([$idUsuario]);

    // Eliminar el archivo físico si existe
    if (!empty($fotoActual)) {
        $filePath = __DIR__ . '/../../../' . $fotoActual;
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    successResponse('Foto de perfil eliminada correctamente.');

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al eliminar la foto de perfil en la base de datos.', 500, 'Error interno del servidor');
}

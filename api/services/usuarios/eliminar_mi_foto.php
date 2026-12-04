<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Permite a cualquier usuario autenticado (incluyendo rol NUBE) eliminar su propia foto
$userData = requireAuth();
requireMethod('POST');

try {
    $pdo = Database::getConnection();
    
    // 1. Consultar foto de perfil actual del usuario
    $stmtSelect = $pdo->prepare("SELECT foto_perfil FROM usuarios WHERE id_usuario = ?");
    $stmtSelect->execute([$userData['id_usuario']]);
    $user = $stmtSelect->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        errorResponse('Usuario no encontrado.', 404);
    }
    
    $fotoActual = $user['foto_perfil'];

    // 2. Actualizar campo foto_perfil a NULL
    $stmtUpdate = $pdo->prepare("UPDATE usuarios SET foto_perfil = NULL WHERE id_usuario = ?");
    $stmtUpdate->execute([$userData['id_usuario']]);

    // 3. Eliminar el archivo físico si existe localmente
    if (!empty($fotoActual)) {
        $filePath = __DIR__ . '/../../../' . ltrim($fotoActual, '/');
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    successResponse('Foto de perfil eliminada correctamente.');

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al eliminar la foto de perfil en la base de datos.', 500, 'Error interno del servidor');
}

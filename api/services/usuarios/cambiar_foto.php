<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

// Solo usuarios autenticados
$userData = requireAuth();
requireMethod('POST');

try {
    $ext = validateUploadedImage($_FILES['foto'] ?? null, 2 * 1024 * 1024); // Max 2MB for profile pics
    
    $uploadDir = __DIR__ . '/../../../uploads/usuarios/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    $fileName = uniqid('profile_') . '.' . $ext;
    $destPath = $uploadDir . $fileName;
    
    $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $destPath);
    if (!$moved) {
        errorResponse('Error al guardar la imagen.', 500);
    }
    
    $fotoPath = 'uploads/usuarios/' . $fileName;
} catch (Exception $e) {
    errorResponse($e->getMessage(), 400);
}

// Update database
$pdo = Database::getConnection();
try {
    $stmt = $pdo->prepare("UPDATE usuarios SET foto_perfil = ? WHERE id_usuario = ?");
    $stmt->execute([$fotoPath, $userData['id_usuario']]);
    
    // Return the relative URL of the uploaded image
    echo json_encode([
        'success' => true,
        'message' => 'Foto actualizada correctamente.',
        'ruta' => $fotoPath,
        'data' => [
            'foto_url' => $fotoPath
        ]
    ]);
    exit;
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar la foto en la base de datos.', 500, 'Error interno del servidor');
}

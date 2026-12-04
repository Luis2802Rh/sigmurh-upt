<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$centroFilter = getCentroContext($user, $_POST);

if (!isset($_POST['id_unidad'])) {
    errorResponse('ID de unidad no proporcionado.', 400);
}

$idUnidad = (int)$_POST['id_unidad'];
if ($idUnidad <= 0) {
    errorResponse('ID de unidad inválido.', 422);
}

// Validar pertenencia al centro ANTES de procesar el archivo
try {
    $pdo = Database::getConnection();
    
    $check = $pdo->prepare("SELECT id_centro, foto FROM unidades WHERE id_unidad = ?");
    $check->execute([$idUnidad]);
    $unit = $check->fetch(PDO::FETCH_ASSOC);
    if ($unit === false) {
        errorResponse('La unidad especificada no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unit['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para modificar una unidad de otro centro operativo.', 403);
    }
    $oldFoto = $unit['foto'];
    $id_centro_unidad = (int)$unit['id_centro'];
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al verificar la unidad en la base de datos.', 500, 'Error interno del servidor');
}

// Centro validado â€” ahora procesamos el archivo
if (!isset($_FILES['foto'])) {
    errorResponse('No se ha adjuntado ningún archivo de fotografía.', 400);
}

try {
    $ext = validateUploadedImage($_FILES['foto']);
    
    $uploadDir = __DIR__ . '/../../../uploads/unidades/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    $fileName = 'foto_unidad_' . $idUnidad . '_' . uniqid() . '.' . $ext;
    $destPath = $uploadDir . $fileName;
    
    $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $destPath);
    if (!$moved) {
        errorResponse('Error al guardar la imagen en el servidor.', 500);
    }
    
    $fotoRelativePath = 'uploads/unidades/' . $fileName;
} catch (Exception $e) {
    errorResponse($e->getMessage(), 400);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("UPDATE unidades SET foto = ? WHERE id_unidad = ? AND id_centro = ?");
    $stmt->execute([$fotoRelativePath, $idUnidad, $id_centro_unidad]);

    // Registrar log CAMBIO_IMAGEN
    $stmtFotoLog = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
        VALUES (:id_unidad, :id_usuario, 'foto', 'CAMBIO_IMAGEN', 'Actualización de imagen de la unidad', :id_centro)");
    $stmtFotoLog->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $user['id_usuario'],
        ':id_centro' => $id_centro_unidad
    ]);

    $pdo->commit();

    // Eliminar físicamente la foto anterior para evitar archivos huérfanos
    if (!empty($oldFoto)) {
        $oldFilePath = __DIR__ . '/../../../' . $oldFoto;
        if (file_exists($oldFilePath)) {
            @unlink($oldFilePath);
        }
    }

    successResponse('Foto de la unidad actualizada correctamente.', [
        'foto_url' => $fotoRelativePath
    ]);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (file_exists($destPath)) {
        unlink($destPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al guardar la foto de la unidad en la base de datos.', 500, 'Error interno del servidor');
}


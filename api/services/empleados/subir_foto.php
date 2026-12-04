<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico']);
$centroFilter = getCentroContext($user, $_POST);

if (!isset($_POST['id_empleado'])) {
    errorResponse('ID de empleado no proporcionado.', 400);
}

$idEmpleado = (int)$_POST['id_empleado'];
if ($idEmpleado <= 0) {
    errorResponse('ID de empleado inválido.', 422);
}

// Validar pertenencia al centro ANTES de procesar el archivo
try {
    $pdo = Database::getConnection();
    
    $check = $pdo->prepare("SELECT foto, nombre, id_centro FROM empleados WHERE id_empleado = ?");
    $check->execute([$idEmpleado]);
    $empRow = $check->fetch(PDO::FETCH_ASSOC);
    if (!$empRow) {
        errorResponse('El empleado especificado no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$empRow['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para actualizar la fotografía de un empleado de otro centro operativo.', 403);
    }
    $oldFoto = $empRow['foto'];
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al verificar el empleado en la base de datos.', 500, 'Error interno del servidor');
}

if (!empty($_POST['eliminar_foto'])) {
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE empleados SET foto = NULL WHERE id_empleado = ? AND id_centro = ?");
        $stmt->execute([$idEmpleado, (int)$empRow['id_centro']]);

        $stmtAuditFoto = $pdo->prepare("INSERT INTO movimientos_empleados 
            (id_empleado, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, id_centro)
            VALUES (:id_empleado, :id_usuario, 'edicion', 'ELIMINAR_IMAGEN', 'Eliminación de fotografía de perfil', 'El usuario ha eliminado la fotografía de perfil del empleado.', :nombre_empleado, :id_centro)");
        $stmtAuditFoto->execute([
            ':id_empleado' => $idEmpleado,
            ':id_usuario' => $user['id_usuario'],
            ':nombre_empleado' => $empRow['nombre'],
            ':id_centro' => (int)$empRow['id_centro']
        ]);

        $pdo->commit();
        if (!empty($oldFoto)) {
            $oldFilePath = __DIR__ . '/../../../' . $oldFoto;
            if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                @unlink($oldFilePath);
            }
        }
        successResponse('Fotografía de perfil eliminada correctamente.', ['foto' => null]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        errorResponse('Error al eliminar la foto.', 500);
    }
}

// Centro validado — ahora procesamos el archivo
if (!isset($_FILES['foto'])) {
    errorResponse('No se ha adjuntado ningún archivo de fotografía.', 400);
}

try {
    $ext = validateUploadedImage($_FILES['foto'], 5 * 1024 * 1024); // Max 5MB
    
    $uploadDir = __DIR__ . '/../../../uploads/empleados/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    $fileName = 'foto_empleado_' . $idEmpleado . '_' . uniqid() . '.' . $ext;
    $destPath = $uploadDir . $fileName;
    
    $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $destPath);
    if (!$moved) {
        errorResponse('Error al guardar la imagen en el servidor.', 500);
    }
    
    $fotoRelativePath = 'uploads/empleados/' . $fileName;
} catch (Exception $e) {
    errorResponse($e->getMessage(), 400);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("UPDATE empleados SET foto = ? WHERE id_empleado = ? AND id_centro = ?");
    $stmt->execute([$fotoRelativePath, $idEmpleado, (int)$empRow['id_centro']]);

    // Registrar log audit en movimientos_empleados
    $stmtUsr = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmtUsr->execute([$user['id_usuario']]);
    $usrInfo = $stmtUsr->fetch(PDO::FETCH_ASSOC);

    $stmtAuditFoto = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, estado_empleado, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, 'edicion', 'CAMBIO_IMAGEN', :motivo, :observaciones, :nombre_empleado, 'activo', :id_centro)");
    $stmtAuditFoto->execute([
        ':id_empleado' => $idEmpleado,
        ':id_usuario' => $user['id_usuario'],
        ':nombre_usuario' => $usrInfo['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $usrInfo['rol'] ?? ($user['rol'] ?? 'administrador'),
        ':motivo' => "Actualización de fotografía de perfil: " . $empRow['nombre'],
        ':observaciones' => "Nueva imagen almacenada en: {$fotoRelativePath}",
        ':nombre_empleado' => $empRow['nombre'],
        ':id_centro' => (int)$empRow['id_centro']
    ]);

    $pdo->commit();

    // Eliminar físicamente la foto anterior para evitar huérfanos
    if (!empty($oldFoto)) {
        $oldFilePath = __DIR__ . '/../../../' . $oldFoto;
        if (file_exists($oldFilePath) && is_file($oldFilePath)) {
            @unlink($oldFilePath);
        }
    }

    successResponse('Fotografía de perfil de empleado actualizada correctamente.', [
        'foto' => $fotoRelativePath,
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
    errorResponse('Error al guardar la foto de perfil en la base de datos.', 500, 'Error interno del servidor');
}


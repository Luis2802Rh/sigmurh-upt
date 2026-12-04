<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico']);
$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;
$data = (!empty($_POST) && is_array($_POST)) ? $_POST : getJsonInput();
$id_centro = requireCentroContext($user, $data);
requireFields($data, ['nombre']);
$estadoEmpleado = isset($data['estado']) && trim((string)$data['estado']) !== '' ? trim((string)$data['estado']) : 'activo';
allowedValue($estadoEmpleado, ['activo', 'inactivo'], 'estado');
$idUnidadInput = optionalPositiveInt($data['id_unidad'] ?? null, 'id_unidad');

$fotoPath = null;
if ($isMultipart && isset($_FILES['foto']) && $_FILES['foto']['error'] === UPLOAD_ERR_OK) {
    try {
        $ext = validateUploadedImage($_FILES['foto'], 5 * 1024 * 1024);
        $uploadDir = __DIR__ . '/../../../uploads/empleados/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        $fileName = 'foto_empleado_' . uniqid() . '.' . $ext;
        $destPath = $uploadDir . $fileName;
        $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $destPath);
        if ($moved) {
            $fotoPath = 'uploads/empleados/' . $fileName;
        }
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();
    
    $stmt = $pdo->prepare("INSERT INTO empleados (nombre, puesto, telefono, estado, id_unidad, foto, id_centro) VALUES (:nombre, :puesto, :telefono, :estado, :id_unidad, :foto, :id_centro)");
    $stmt->execute([
        ':nombre' => trim((string)$data['nombre']),
        ':puesto' => normalizeEmptyToNull($data['puesto'] ?? null),
        ':telefono' => normalizeEmptyToNull($data['telefono'] ?? null),
        ':estado' => $estadoEmpleado,
        ':id_unidad' => $idUnidadInput,
        ':foto' => $fotoPath ?: normalizeEmptyToNull($data['foto'] ?? null),
        ':id_centro' => $id_centro,
    ]);
    
    $idEmpleado = (int)$pdo->lastInsertId();
    
    // Fetch user snapshot
    $stmtUsr = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmtUsr->execute([$user['id_usuario']]);
    $usrInfo = $stmtUsr->fetch(PDO::FETCH_ASSOC);

    // Fetch unit name if assigned
    $nombreUnidad = null;
    if (!empty($data['id_unidad'])) {
        $stmtU = $pdo->prepare("SELECT nombre_unidad FROM unidades WHERE id_unidad = ?");
        $stmtU->execute([(int)$data['id_unidad']]);
        $nombreUnidad = $stmtU->fetchColumn() ?: null;
    }

    // Insert ALTA_EMPLEADO log in movimientos_empleados
    $stmtAuditEmp = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_unidad, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_unidad, 'alta', 'ALTA_EMPLEADO', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_unidad, :id_centro)");
    $stmtAuditEmp->execute([
        ':id_empleado' => $idEmpleado,
        ':id_usuario' => $user['id_usuario'],
        ':nombre_usuario' => $usrInfo['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $usrInfo['rol'] ?? ($user['rol'] ?? 'administrador'),
        ':id_unidad' => !empty($data['id_unidad']) ? (int)$data['id_unidad'] : null,
        ':motivo' => "Alta de nuevo empleado: " . $data['nombre'],
        ':observaciones' => "Alta inicial de expediente de empleado.\nPuesto: " . ($data['puesto'] ?? 'No especificado') . "\nTeléfono: " . ($data['telefono'] ?? 'No especificado') . "\nEstado: " . ($data['estado'] ?? 'activo'),
        ':nombre_empleado' => $data['nombre'],
        ':puesto' => normalizeEmptyToNull($data['puesto'] ?? null),
        ':telefono' => normalizeEmptyToNull($data['telefono'] ?? null),
        ':estado_empleado' => $data['estado'] ?? 'activo',
        ':nombre_unidad' => $nombreUnidad,
        ':id_centro' => $id_centro
    ]);

    // Sync multiple assigned units with center validation
    $unidadesList = [];
    if (isset($data['unidades']) && is_array($data['unidades'])) {
        $unidadesList = array_map('intval', array_filter($data['unidades']));
    } elseif (!empty($data['id_unidad'])) {
        $unidadesList = [(int)$data['id_unidad']];
    }

    if (!empty($unidadesList)) {
        $stmtCheckUnit = $pdo->prepare("SELECT id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
        foreach ($unidadesList as $uId) {
            $stmtCheckUnit->execute([$uId]);
            $uCenter = $stmtCheckUnit->fetchColumn();
            if ($uCenter === false) {
                $pdo->rollBack();
                errorResponse("La unidad #{$uId} no existe.", 404);
            }
            if ((int)$uCenter !== $id_centro) {
                $pdo->rollBack();
                errorResponse("No tienes permiso para asignar una unidad (ID {$uId}) perteneciente a otro centro operativo.", 403);
            }
        }

        $stmtInsertEu = $pdo->prepare("INSERT INTO empleado_unidades (id_empleado, id_unidad, fecha_vinculacion) VALUES (:id_empleado, :id_unidad, NOW()) ON DUPLICATE KEY UPDATE fecha_vinculacion = NOW()");
        foreach ($unidadesList as $uId) {
            $stmtInsertEu->execute([':id_empleado' => $idEmpleado, ':id_unidad' => $uId]);
        }
        $stmtUpdateEmpUnit = $pdo->prepare("UPDATE empleados SET id_unidad = ? WHERE id_empleado = ?");
        $stmtUpdateEmpUnit->execute([$unidadesList[0], $idEmpleado]);
        
        $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_unidad, :id_usuario, 'responsable', 'CAMBIO_RESPONSABLE', :motivo, :observaciones, :id_centro)");
        $stmtAudit->execute([
            ':id_unidad' => $unidadesList[0],
            ':id_usuario' => $user['id_usuario'],
            ':motivo' => "Operador principal asignado al registrar empleado: " . $data['nombre'],
            ':observaciones' => "Empleado ID: {$idEmpleado}",
            ':id_centro' => $id_centro
        ]);
    }

    // Sync multiple assigned tools with center validation
    if (isset($data['herramientas']) && is_array($data['herramientas'])) {
        $herramientasList = array_unique(array_map('intval', array_filter($data['herramientas'])));
        $stmtCheckTool = $pdo->prepare("SELECT id_centro FROM herramientas WHERE id_herramienta = ? LIMIT 1");
        foreach ($herramientasList as $hId) {
            $stmtCheckTool->execute([$hId]);
            $hCenter = $stmtCheckTool->fetchColumn();
            if ($hCenter === false) {
                $pdo->rollBack();
                errorResponse("La herramienta #{$hId} no existe.", 404);
            }
            if ((int)$hCenter !== $id_centro) {
                $pdo->rollBack();
                errorResponse("No tienes permiso para asignar una herramienta (ID {$hId}) perteneciente a otro centro operativo.", 403);
            }
        }

        $stmtInsertTool = $pdo->prepare("INSERT INTO herramientas_asignadas_empleados (id_herramienta, id_empleado, fecha_asignacion, id_usuario_asigna) VALUES (:id_herramienta, :id_empleado, NOW(), :id_usuario)");
        $stmtUpdateToolState = $pdo->prepare("UPDATE herramientas SET estado = 'asignada_empleado' WHERE id_herramienta = ? AND id_centro = ?");

        foreach ($herramientasList as $hId) {
            $stmtInsertTool->execute([
                ':id_herramienta' => $hId,
                ':id_empleado' => $idEmpleado,
                ':id_usuario' => $user['id_usuario']
            ]);
            $stmtUpdateToolState->execute([$hId, $id_centro]);
        }
    }
    
    $pdo->commit();
    successResponse('Empleado registrado correctamente.', [
        'id_empleado' => $idEmpleado,
        'foto' => $fotoPath ?: normalizeEmptyToNull($data['foto'] ?? null)
    ], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar empleado.', 500, 'Error interno del servidor');
}

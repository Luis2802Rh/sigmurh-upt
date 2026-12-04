<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo administradores pueden asignar
$userData = requireAuth(['administrador', 'administrador_sistema']);
requireMethod('POST');

$data = getJsonInput();
requireFields($data, ['id_herramienta', 'id_empleado']);

$id_herramienta = (int)$data['id_herramienta'];
$id_empleado = (int)$data['id_empleado'];
$observaciones = isset($data['observaciones']) ? trim($data['observaciones']) : null;
$id_usuario_asigna = $userData['id_usuario'];

$centroFilter = getCentroContext($userData, $data);

try {
    $pdo = Database::getConnection();
    
    // Iniciar transacción
    $pdo->beginTransaction();
    
    // 1. Verificar existencia y estado de la herramienta
    $stmt = $pdo->prepare("SELECT estado, id_centro FROM herramientas WHERE id_herramienta = ? FOR UPDATE");
    $stmt->execute([$id_herramienta]);
    $herramienta = $stmt->fetch();
    
    if (!$herramienta) {
        $pdo->rollBack();
        errorResponse('La herramienta no existe.', 404);
    }
    
    $hCentro = (int)$herramienta['id_centro'];
    if ($centroFilter !== null && $centroFilter > 0 && $hCentro !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para asignar una herramienta de otro centro operativo.', 403);
    }

    if ($herramienta['estado'] === 'asignada_empleado') {
        $pdo->rollBack();
        errorResponse('La herramienta ya se encuentra asignada permanentemente a un empleado.', 400);
    }
    
    if ($herramienta['estado'] === 'prestada') {
        $pdo->rollBack();
        errorResponse('La herramienta se encuentra prestada actualmente. Debe ser devuelta antes de asignarla permanentemente.', 400);
    }
    
    // 2. Verificar existencia y centro del empleado
    $stmtEmp = $pdo->prepare("SELECT id_empleado, id_centro FROM empleados WHERE id_empleado = ? AND estado = 'activo'");
    $stmtEmp->execute([$id_empleado]);
    $empRow = $stmtEmp->fetch();
    if (!$empRow) {
        $pdo->rollBack();
        errorResponse('El empleado no existe o está inactivo.', 404);
    }

    if ((int)$empRow['id_centro'] !== $hCentro) {
        $pdo->rollBack();
        errorResponse('No se puede asignar una herramienta a un empleado perteneciente a otro centro operativo.', 403);
    }
    
    // 3. Crear asignación
    $queryInsert = "INSERT INTO herramientas_asignadas_empleados 
                    (id_herramienta, id_empleado, observaciones, id_usuario_asigna) 
                    VALUES (?, ?, ?, ?)";
    $stmtInsert = $pdo->prepare($queryInsert);
    $stmtInsert->execute([$id_herramienta, $id_empleado, $observaciones, $id_usuario_asigna]);
    
    $id_asignacion = $pdo->lastInsertId();
    
    // 4. Actualizar estado de herramienta
    $queryUpdate = "UPDATE herramientas SET estado = 'asignada_empleado' WHERE id_herramienta = ?";
    $stmtUpdate = $pdo->prepare($queryUpdate);
    $stmtUpdate->execute([$id_herramienta]);

    // Obtener nombre del empleado
    $stmtEmpName = $pdo->prepare("SELECT nombre FROM empleados WHERE id_empleado = ?");
    $stmtEmpName->execute([$id_empleado]);
    $empleadoNombre = $stmtEmpName->fetchColumn() ?: 'Desconocido';

    // Obtener nombre de la herramienta
    $stmtToolName = $pdo->prepare("SELECT nombre FROM herramientas WHERE id_herramienta = ?");
    $stmtToolName->execute([$id_herramienta]);
    $herramientaNombre = $stmtToolName->fetchColumn() ?: 'Herramienta';

    // Registrar en movimientos_herramientas (ASIGNACION_EMPLEADO)
    $stmtAuditAsign = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'asignacion', 'ASIGNACION_EMPLEADO', :motivo, :observaciones)");
    $stmtAuditAsign->execute([
        ':id_herramienta' => $id_herramienta,
        ':id_usuario' => $userData['id_usuario'],
        ':id_empleado' => $id_empleado,
        ':motivo' => "Asignación fija de herramienta: $herramientaNombre",
        ':observaciones' => "Empleado: $empleadoNombre\nFecha asignación: " . date('Y-m-d H:i:s') . "\nUsuario que asigna: " . ($userData['nombre'] ?? 'Sistema') . "\nObservaciones: " . ($observaciones ?? 'Ninguna')
    ]);

    // Registrar en movimientos_herramientas (CAMBIO_ESTADO_HERRAMIENTA: disponible -> asignada_empleado)
    $stmtAuditEstado = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'ajuste', 'CAMBIO_ESTADO_HERRAMIENTA', :motivo, :observaciones)");
    $stmtAuditEstado->execute([
        ':id_herramienta' => $id_herramienta,
        ':id_usuario' => $userData['id_usuario'],
        ':id_empleado' => $id_empleado,
        ':motivo' => "Cambio de estado (Asignación): $herramientaNombre",
        ':observaciones' => "Estado anterior: Disponible\nEstado nuevo: Asignada a Empleado\nMotivo: Asignación permanente registrada a $empleadoNombre"
    ]);

    // Registrar en movimientos_empleados (ASIGNACION_HERRAMIENTA para la bitácora de empleados)
    $stmtEmpSnap = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
    $stmtEmpSnap->execute([$id_empleado]);
    $eSnap = $stmtEmpSnap->fetch(PDO::FETCH_ASSOC);

    $stmtUsrSnap = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmtUsrSnap->execute([$userData['id_usuario']]);
    $uSnap = $stmtUsrSnap->fetch(PDO::FETCH_ASSOC);

    $stmtToolSnap = $pdo->prepare("SELECT nombre, marca FROM herramientas WHERE id_herramienta = ?");
    $stmtToolSnap->execute([$id_herramienta]);
    $tSnap = $stmtToolSnap->fetch(PDO::FETCH_ASSOC);

    $stmtAuditEmpAsign = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'asignacion', 'ASIGNACION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)");
    $stmtAuditEmpAsign->execute([
        ':id_empleado' => $id_empleado,
        ':id_usuario' => $userData['id_usuario'],
        ':nombre_usuario' => $uSnap['nombre'] ?? ($userData['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $uSnap['rol'] ?? ($userData['rol'] ?? 'administrador'),
        ':id_herramienta' => $id_herramienta,
        ':motivo' => "Asignación fija de herramienta: " . ($tSnap['nombre'] ?? $herramientaNombre),
        ':observaciones' => "Asignación fija realizada al empleado.\nFecha asignación: " . date('Y-m-d H:i:s') . "\nUsuario que asigna: " . ($uSnap['nombre'] ?? 'Sistema') . "\nObservaciones: " . ($observaciones ?? 'Ninguna'),
        ':nombre_empleado' => $eSnap['nombre'] ?? $empleadoNombre,
        ':puesto' => $eSnap['puesto'] ?? null,
        ':telefono' => $eSnap['telefono'] ?? null,
        ':estado_empleado' => $eSnap['estado'] ?? 'activo',
        ':nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
        ':marca_herramienta' => $tSnap['marca'] ?? null,
        ':id_centro' => $hCentro
    ]);
    
    $pdo->commit();
    
    successResponse('Herramienta asignada correctamente al empleado.', [
        'id_asignacion' => $id_asignacion
    ]);
    
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al asignar la herramienta.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo administradores pueden reasignar
$userData = requireAuth(['administrador', 'administrador_sistema']);
requireMethod('POST');

$data = getJsonInput();
requireFields($data, ['id', 'nuevo_id_empleado']);

$id_asignacion = (int)$data['id'];
$nuevo_id_empleado = (int)$data['nuevo_id_empleado'];
$observaciones = isset($data['observaciones']) ? trim($data['observaciones']) : null;

$centroFilter = getCentroContext($userData, $data);

try {
    $pdo = Database::getConnection();
    
    // Iniciar transacción
    $pdo->beginTransaction();
    
    // Verificar que exista la asignación y obtener id_centro de la herramienta
    $stmtCheck = $pdo->prepare("
        SELECT ha.id_empleado, ha.id_herramienta, h.id_centro 
        FROM herramientas_asignadas_empleados ha
        INNER JOIN herramientas h ON ha.id_herramienta = h.id_herramienta
        WHERE ha.id = ? FOR UPDATE
    ");
    $stmtCheck->execute([$id_asignacion]);
    $asignacion = $stmtCheck->fetch();
    
    if (!$asignacion) {
        $pdo->rollBack();
        errorResponse('La asignación no existe.', 404);
    }

    $hCentro = (int)$asignacion['id_centro'];
    if ($centroFilter !== null && $centroFilter > 0 && $hCentro !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para reasignar una herramienta de otro centro operativo.', 403);
    }
    
    if ($asignacion['id_empleado'] == $nuevo_id_empleado) {
        $pdo->rollBack();
        errorResponse('La herramienta ya está asignada a este empleado.', 400);
    }

    // Verificar que exista el nuevo empleado y que pertenezca al mismo centro
    $stmtEmp = $pdo->prepare("SELECT id_empleado, id_centro FROM empleados WHERE id_empleado = ? AND estado = 'activo'");
    $stmtEmp->execute([$nuevo_id_empleado]);
    $newEmpRow = $stmtEmp->fetch();
    if (!$newEmpRow) {
        $pdo->rollBack();
        errorResponse('El nuevo empleado no existe o está inactivo.', 404);
    }

    if ((int)$newEmpRow['id_centro'] !== $hCentro) {
        $pdo->rollBack();
        errorResponse('No se puede reasignar una herramienta a un empleado perteneciente a otro centro operativo.', 403);
    }
    
    // Actualizar la asignación
    $queryUpdate = "UPDATE herramientas_asignadas_empleados SET id_empleado = ?, observaciones = ?, fecha_asignacion = NOW() WHERE id = ?";
    $stmtUpdate = $pdo->prepare($queryUpdate);
    $stmtUpdate->execute([$nuevo_id_empleado, $observaciones, $id_asignacion]);

    // Obtener nombres de los empleados y herramienta
    $stmtEmpName = $pdo->prepare("SELECT nombre FROM empleados WHERE id_empleado = ?");
    
    $stmtEmpName->execute([$asignacion['id_empleado']]);
    $oldEmpNombre = $stmtEmpName->fetchColumn() ?: 'Desconocido';

    $stmtEmpName->execute([$nuevo_id_empleado]);
    $newEmpNombre = $stmtEmpName->fetchColumn() ?: 'Desconocido';

    $stmtToolName = $pdo->prepare("SELECT nombre FROM herramientas WHERE id_herramienta = ?");
    $stmtToolName->execute([$asignacion['id_herramienta']]);
    $herramientaNombre = $stmtToolName->fetchColumn() ?: 'Herramienta';

    // 1. Log DESASIGNACION_EMPLEADO (for old employee)
    $stmtAuditDes = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'asignacion', 'DESASIGNACION_EMPLEADO', :motivo, :observaciones)");
    $stmtAuditDes->execute([
        ':id_herramienta' => $asignacion['id_herramienta'],
        ':id_usuario' => $userData['id_usuario'],
        ':id_empleado' => $asignacion['id_empleado'],
        ':motivo' => "Reasignación de herramienta (Liberación): $herramientaNombre",
        ':observaciones' => "Se liberó del empleado original: $oldEmpNombre debido a reasignación."
    ]);

    // 2. Log ASIGNACION_EMPLEADO (for new employee)
    $stmtAuditAsign = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'asignacion', 'ASIGNACION_EMPLEADO', :motivo, :observaciones)");
    $stmtAuditAsign->execute([
        ':id_herramienta' => $asignacion['id_herramienta'],
        ':id_usuario' => $userData['id_usuario'],
        ':id_empleado' => $nuevo_id_empleado,
        ':motivo' => "Reasignación de herramienta (Nueva Asignación): $herramientaNombre",
        ':observaciones' => "Empleado anterior: $oldEmpNombre\nNuevo empleado: $newEmpNombre\nObservaciones: " . ($observaciones ?? 'Ninguna')
    ]);

    // Audit logs for movimientos_empleados (Bitácora de Empleados: 2 Eventos Independientes)
    $stmtUsrSnap = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmtUsrSnap->execute([$userData['id_usuario']]);
    $uSnap = $stmtUsrSnap->fetch(PDO::FETCH_ASSOC);

    $stmtToolSnap = $pdo->prepare("SELECT nombre, marca FROM herramientas WHERE id_herramienta = ?");
    $stmtToolSnap->execute([$asignacion['id_herramienta']]);
    $tSnap = $stmtToolSnap->fetch(PDO::FETCH_ASSOC);

    $stmtOldESnap = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
    $stmtOldESnap->execute([$asignacion['id_empleado']]);
    $oldESnap = $stmtOldESnap->fetch(PDO::FETCH_ASSOC);

    $stmtNewESnap = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
    $stmtNewESnap->execute([$nuevo_id_empleado]);
    $newESnap = $stmtNewESnap->fetch(PDO::FETCH_ASSOC);

    // Event 1: DESASIGNACION_HERRAMIENTA for old employee
    $stmtAuditEmpDes = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'asignacion', 'DESASIGNACION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)");
    $stmtAuditEmpDes->execute([
        ':id_empleado' => $asignacion['id_empleado'],
        ':id_usuario' => $userData['id_usuario'],
        ':nombre_usuario' => $uSnap['nombre'] ?? ($userData['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $uSnap['rol'] ?? ($userData['rol'] ?? 'administrador'),
        ':id_herramienta' => $asignacion['id_herramienta'],
        ':motivo' => "Reasignación de herramienta (Liberación): " . ($tSnap['nombre'] ?? $herramientaNombre),
        ':observaciones' => "Desasignado por reasignación al empleado: " . ($newESnap['nombre'] ?? $newEmpNombre),
        ':nombre_empleado' => $oldESnap['nombre'] ?? $oldEmpNombre,
        ':puesto' => $oldESnap['puesto'] ?? null,
        ':telefono' => $oldESnap['telefono'] ?? null,
        ':estado_empleado' => $oldESnap['estado'] ?? 'activo',
        ':nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
        ':marca_herramienta' => $tSnap['marca'] ?? null,
        ':id_centro' => $id_centro
    ]);

    // Event 2: ASIGNACION_HERRAMIENTA for new employee
    $stmtAuditEmpAsign = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'asignacion', 'ASIGNACION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)");
    $stmtAuditEmpAsign->execute([
        ':id_empleado' => $nuevo_id_empleado,
        ':id_usuario' => $userData['id_usuario'],
        ':nombre_usuario' => $uSnap['nombre'] ?? ($userData['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $uSnap['rol'] ?? ($userData['rol'] ?? 'administrador'),
        ':id_herramienta' => $asignacion['id_herramienta'],
        ':motivo' => "Reasignación de herramienta (Nueva Asignación): " . ($tSnap['nombre'] ?? $herramientaNombre),
        ':observaciones' => "Reasignado desde empleado anterior: " . ($oldESnap['nombre'] ?? $oldEmpNombre) . "\nObservaciones: " . ($observaciones ?? 'Ninguna'),
        ':nombre_empleado' => $newESnap['nombre'] ?? $newEmpNombre,
        ':puesto' => $newESnap['puesto'] ?? null,
        ':telefono' => $newESnap['telefono'] ?? null,
        ':estado_empleado' => $newESnap['estado'] ?? 'activo',
        ':nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
        ':marca_herramienta' => $tSnap['marca'] ?? null,
        ':id_centro' => $id_centro
    ]);
    
    $pdo->commit();
    
    successResponse('Herramienta reasignada correctamente.');
    
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al reasignar la herramienta.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo administradores
$userData = requireAuth(['administrador', 'administrador_sistema']);
requireMethod('POST'); // Usemos POST para mantener consistencia con getJsonInput si se desea, o DELETE. Lo manejaremos con POST y getJsonInput.

$data = (!empty($_POST) && is_array($_POST)) ? $_POST : getJsonInput();
$centroFilter = getCentroContext($userData, $data);

$id_asignacion  = isset($data['id']) ? (int)$data['id'] : 0;
$id_herramienta = isset($data['id_herramienta']) ? (int)$data['id_herramienta'] : 0;
$id_empleado    = isset($data['id_empleado']) ? (int)$data['id_empleado'] : 0;

if ($id_asignacion <= 0 && $id_herramienta <= 0) {
    errorResponse('Debes proporcionar el ID de la asignación o el ID de la herramienta.', 400);
}

try {
    $pdo = Database::getConnection();
    
    // Iniciar transacción
    $pdo->beginTransaction();
    
    // 1. Obtener la asignación y la herramienta asociada con id_centro
    if ($id_asignacion > 0) {
        $stmtCheck = $pdo->prepare("
            SELECT ha.id, ha.id_herramienta, ha.id_empleado, h.id_centro 
            FROM herramientas_asignadas_empleados ha 
            INNER JOIN herramientas h ON ha.id_herramienta = h.id_herramienta
            WHERE ha.id = ? FOR UPDATE
        ");
        $stmtCheck->execute([$id_asignacion]);
    } else {
        $sqlCheck = "
            SELECT ha.id, ha.id_herramienta, ha.id_empleado, h.id_centro 
            FROM herramientas_asignadas_empleados ha 
            INNER JOIN herramientas h ON ha.id_herramienta = h.id_herramienta
            WHERE ha.id_herramienta = ?";
        $paramsCheck = [$id_herramienta];
        if ($id_empleado > 0) {
            $sqlCheck .= " AND ha.id_empleado = ?";
            $paramsCheck[] = $id_empleado;
        }
        $sqlCheck .= " LIMIT 1 FOR UPDATE";
        $stmtCheck = $pdo->prepare($sqlCheck);
        $stmtCheck->execute($paramsCheck);
    }
    
    $asignacion = $stmtCheck->fetch();
    
    if (!$asignacion) {
        $pdo->rollBack();
        errorResponse('La asignación no existe o ya ha sido removida.', 404);
    }
    
    $id_asignacion  = (int)$asignacion['id'];
    $id_herramienta = (int)$asignacion['id_herramienta'];
    $id_empleado    = (int)$asignacion['id_empleado'];
    $id_centro_h    = (int)$asignacion['id_centro'];

    if ($centroFilter !== null && $centroFilter > 0 && $id_centro_h !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para desasignar una herramienta de otro centro operativo.', 403);
    }
    
    // 2. Eliminar la asignación
    $stmtDelete = $pdo->prepare("DELETE FROM herramientas_asignadas_empleados WHERE id = ?");
    $stmtDelete->execute([$id_asignacion]);
    
    // 3. Restaurar estado de la herramienta a disponible
    $stmtUpdate = $pdo->prepare("UPDATE herramientas SET estado = 'disponible' WHERE id_herramienta = ? AND id_centro = ?");
    $stmtUpdate->execute([$id_herramienta, $id_centro_h]);

    // Obtener nombre del empleado
    $stmtEmpName = $pdo->prepare("SELECT nombre FROM empleados WHERE id_empleado = ?");
    $stmtEmpName->execute([$id_empleado]);
    $empleadoNombre = $stmtEmpName->fetchColumn() ?: 'Desconocido';

    // Obtener nombre de la herramienta
    $stmtToolName = $pdo->prepare("SELECT nombre FROM herramientas WHERE id_herramienta = ?");
    $stmtToolName->execute([$id_herramienta]);
    $herramientaNombre = $stmtToolName->fetchColumn() ?: 'Herramienta';

    // Registrar en movimientos_herramientas (DESASIGNACION_EMPLEADO)
    $stmtAuditDes = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'asignacion', 'DESASIGNACION_EMPLEADO', :motivo, :observaciones)");
    $stmtAuditDes->execute([
        ':id_herramienta' => $id_herramienta,
        ':id_usuario' => $userData['id_usuario'],
        ':id_empleado' => $id_empleado,
        ':motivo' => "Desasignación de herramienta: $herramientaNombre",
        ':observaciones' => "Empleado: $empleadoNombre\nFecha desasignación: " . date('Y-m-d H:i:s') . "\nUsuario que desasigna: " . ($userData['nombre'] ?? 'Sistema')
    ]);

    // Registrar en movimientos_herramientas (CAMBIO_ESTADO_HERRAMIENTA: asignada_empleado -> disponible)
    $stmtAuditEstado = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'ajuste', 'CAMBIO_ESTADO_HERRAMIENTA', :motivo, :observaciones)");
    $stmtAuditEstado->execute([
        ':id_herramienta' => $id_herramienta,
        ':id_usuario' => $userData['id_usuario'],
        ':id_empleado' => $id_empleado,
        ':motivo' => "Cambio de estado (Desasignación): $herramientaNombre",
        ':observaciones' => "Estado anterior: Asignada a Empleado\nEstado nuevo: Disponible\nMotivo: Desasignación/Liberación permanente de la herramienta"
    ]);

    // Registrar en movimientos_empleados (DESASIGNACION_HERRAMIENTA para la bitácora de empleados)
    if (!empty($id_empleado)) {
        $stmtEmpSnap = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
        $stmtEmpSnap->execute([$id_empleado]);
        $eSnap = $stmtEmpSnap->fetch(PDO::FETCH_ASSOC);

        $stmtUsrSnap = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
        $stmtUsrSnap->execute([$userData['id_usuario']]);
        $uSnap = $stmtUsrSnap->fetch(PDO::FETCH_ASSOC);

        $stmtToolSnap = $pdo->prepare("SELECT nombre, marca FROM herramientas WHERE id_herramienta = ?");
        $stmtToolSnap->execute([$id_herramienta]);
        $tSnap = $stmtToolSnap->fetch(PDO::FETCH_ASSOC);

        $stmtAuditEmpDes = $pdo->prepare("INSERT INTO movimientos_empleados 
            (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
            VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'asignacion', 'DESASIGNACION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)");
        $stmtAuditEmpDes->execute([
            ':id_empleado' => $id_empleado,
            ':id_usuario' => $userData['id_usuario'],
            ':nombre_usuario' => $uSnap['nombre'] ?? ($userData['nombre'] ?? 'Sistema'),
            ':rol_usuario' => $uSnap['rol'] ?? ($userData['rol'] ?? 'administrador'),
            ':id_herramienta' => $id_herramienta,
            ':motivo' => "Desasignación de herramienta: " . ($tSnap['nombre'] ?? $herramientaNombre),
            ':observaciones' => "Desasignación/Liberación permanente de la herramienta.\nFecha desasignación: " . date('Y-m-d H:i:s') . "\nUsuario que desasigna: " . ($uSnap['nombre'] ?? 'Sistema'),
            ':nombre_empleado' => $eSnap['nombre'] ?? $empleadoNombre,
            ':puesto' => $eSnap['puesto'] ?? null,
            ':telefono' => $eSnap['telefono'] ?? null,
            ':estado_empleado' => $eSnap['estado'] ?? 'activo',
            ':nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
            ':marca_herramienta' => $tSnap['marca'] ?? null,
            ':id_centro' => $id_centro_h
        ]);
    }
    
    $pdo->commit();
    
    successResponse('Asignación eliminada y herramienta liberada correctamente.');
    
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar la asignación.', 500, 'Error interno del servidor');
}

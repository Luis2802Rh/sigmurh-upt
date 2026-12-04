<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['id_empleado', 'nombre']);
$idEmpleado = requirePositiveInt($data['id_empleado'], 'id_empleado');
$estadoEmpleado = isset($data['estado']) && trim((string)$data['estado']) !== '' ? trim((string)$data['estado']) : 'activo';
allowedValue($estadoEmpleado, ['activo', 'inactivo'], 'estado');

try {
    $pdo = Database::getConnection();
    
    // Fetch old employee data to verify existence and check center context
    $stmtOldEmp = $pdo->prepare("SELECT id_empleado, nombre, puesto, telefono, estado, foto, id_unidad, id_centro FROM empleados WHERE id_empleado = ?");
    $stmtOldEmp->execute([$data['id_empleado']]);
    $oldEmp = $stmtOldEmp->fetch(PDO::FETCH_ASSOC);

    if (!$oldEmp) {
        errorResponse('Empleado no encontrado.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$oldEmp['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para modificar un empleado de otro centro operativo.', 403);
    }

    $empCentro = (int)$oldEmp['id_centro'];
    $oldUnitPrincipal = $oldEmp['id_unidad'];
    $empNombre = $oldEmp['nombre'];

    $oldNombre = $oldEmp['nombre'] ?? '';
    $oldPuesto = $oldEmp['puesto'] ?? '';
    $oldTelefono = $oldEmp['telefono'] ?? '';
    $oldEstado = $oldEmp['estado'] ?? '';
    $oldFoto = $oldEmp['foto'] ?? null;

    $pdo->beginTransaction();

    $newNombre = trim((string)$data['nombre']);
    $newPuesto = normalizeEmptyToNull($data['puesto'] ?? null);
    $newTelefono = normalizeEmptyToNull($data['telefono'] ?? null);
    $newEstado = $estadoEmpleado;
    $newIdUnidad = array_key_exists('id_unidad', $data) ? normalizeEmptyToNull($data['id_unidad']) : $oldUnitPrincipal;
    $newFoto = array_key_exists('foto', $data) ? normalizeEmptyToNull($data['foto']) : $oldFoto;

    // UPDATE con defensa en profundidad (id_empleado e id_centro)
    $sql = "UPDATE empleados SET 
        nombre = :nombre, 
        puesto = :puesto, 
        telefono = :telefono, 
        estado = :estado,
        id_unidad = :id_unidad,
        foto = :foto
        WHERE id_empleado = :id_empleado AND id_centro = :id_centro";
        
    $params = [
        ':id_empleado' => $data['id_empleado'],
        ':id_centro' => $empCentro,
        ':nombre' => $newNombre,
        ':puesto' => $newPuesto,
        ':telefono' => $newTelefono,
        ':estado' => $newEstado,
        ':id_unidad' => $newIdUnidad,
        ':foto' => $newFoto
    ];

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Compute diffs for audit log
    $diffs = [];
    if ($oldNombre !== $newNombre) {
        $diffs[] = "Nombre:\n{$oldNombre} â†’ {$newNombre}";
    }
    if ($oldPuesto !== $newPuesto) {
        $oldPStr = $oldPuesto ?: 'Sin puesto';
        $newPStr = $newPuesto ?: 'Sin puesto';
        $diffs[] = "Puesto:\n{$oldPStr} â†’ {$newPStr}";
    }
    if ($oldTelefono !== $newTelefono) {
        $oldTStr = $oldTelefono ?: 'Sin teléfono';
        $newTStr = $newTelefono ?: 'Sin teléfono';
        $diffs[] = "Teléfono:\n{$oldTStr} â†’ {$newTStr}";
    }
    if ($oldEstado !== $newEstado) {
        $diffs[] = "Estado:\n" . ucfirst($oldEstado) . " â†’ " . ucfirst($newEstado);
    }
    if ((string)$oldUnitPrincipal !== (string)$newIdUnidad) {
        $stmtUOld = $pdo->prepare("SELECT nombre_unidad FROM unidades WHERE id_unidad = ?");
        $stmtUOld->execute([$oldUnitPrincipal]);
        $uOldName = $stmtUOld->fetchColumn() ?: 'Ninguna';
        
        $stmtUNew = $pdo->prepare("SELECT nombre_unidad FROM unidades WHERE id_unidad = ?");
        $stmtUNew->execute([$newIdUnidad]);
        $uNewName = $stmtUNew->fetchColumn() ?: 'Ninguna';
        
        $diffs[] = "Unidad Asignada:\n{$uOldName} â†’ {$uNewName}";
    }

    $observacionesText = !empty($diffs) ? implode("\n\n", $diffs) : "Edición de expediente sin cambios en campos principales";

    // Fetch user snapshot
    $stmtUsr = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmtUsr->execute([$user['id_usuario']]);
    $usrInfo = $stmtUsr->fetch(PDO::FETCH_ASSOC);

    // Insert EDICION_EMPLEADO log in movimientos_empleados
    $stmtAuditEdit = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_unidad, 'edicion', 'EDICION_EMPLEADO', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :id_centro)");
    $stmtAuditEdit->execute([
        ':id_empleado' => (int)$data['id_empleado'],
        ':id_usuario' => $user['id_usuario'],
        ':nombre_usuario' => $usrInfo['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $usrInfo['rol'] ?? ($user['rol'] ?? 'administrador'),
        ':id_unidad' => $newIdUnidad ? (int)$newIdUnidad : null,
        ':motivo' => "Edición de datos del empleado: " . $newNombre,
        ':observaciones' => $observacionesText,
        ':nombre_empleado' => $newNombre,
        ':puesto' => $newPuesto,
        ':telefono' => $newTelefono,
        ':estado_empleado' => $newEstado,
        ':id_centro' => $empCentro
    ]);

    // Sync multiple units if 'unidades' or 'id_unidad' key is provided
    if (array_key_exists('unidades', $data) || array_key_exists('id_unidad', $data)) {
        $newUnits = [];
        if (isset($data['unidades']) && is_array($data['unidades'])) {
            $newUnits = array_unique(array_map('intval', array_filter($data['unidades'])));
        } elseif (!empty($data['id_unidad'])) {
            $newUnits = [(int)$data['id_unidad']];
        }

        // Marcar relaciones activas previas que ya no estén en la nueva lista como 'historico'
        if (!empty($newUnits)) {
            $inClause = implode(',', array_fill(0, count($newUnits), '?'));
            $stmtDeactivate = $pdo->prepare("UPDATE empleado_unidades SET estado = 'historico', fecha_desvinculacion = CURDATE() WHERE id_empleado = ? AND estado = 'activo' AND id_unidad NOT IN ($inClause)");
            $stmtDeactivate->execute(array_merge([$data['id_empleado']], $newUnits));
        } else {
            $stmtDeactivate = $pdo->prepare("UPDATE empleado_unidades SET estado = 'historico', fecha_desvinculacion = CURDATE() WHERE id_empleado = ? AND estado = 'activo'");
            $stmtDeactivate->execute([$data['id_empleado']]);
        }

        if (!empty($newUnits)) {
            $stmtCheckUnit = $pdo->prepare("SELECT id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
            foreach ($newUnits as $uId) {
                $stmtCheckUnit->execute([$uId]);
                $uCenter = $stmtCheckUnit->fetchColumn();
                if ($uCenter === false) {
                    $pdo->rollBack();
                    errorResponse("La unidad #{$uId} no existe.", 404);
                }
                if ((int)$uCenter !== $empCentro) {
                    $pdo->rollBack();
                    errorResponse("No tienes permiso para asignar una unidad (ID {$uId}) perteneciente a otro centro operativo.", 403);
                }
            }

            // Insertar o reactivar relaciones activas
            $stmtUpsert = $pdo->prepare("
                INSERT INTO empleado_unidades (id_empleado, id_unidad, fecha_vinculacion, estado, fecha_desvinculacion) 
                VALUES (:id_empleado, :id_unidad, NOW(), 'activo', NULL)
                ON DUPLICATE KEY UPDATE estado = 'activo', fecha_vinculacion = IF(estado = 'historico', NOW(), fecha_vinculacion), fecha_desvinculacion = NULL
            ");
            foreach ($newUnits as $uId) {
                $stmtUpsert->execute([':id_empleado' => $data['id_empleado'], ':id_unidad' => $uId]);
            }
            // Update principal unit column
            $stmtUpdateEmpUnit = $pdo->prepare("UPDATE empleados SET id_unidad = ? WHERE id_empleado = ? AND id_centro = ?");
            $stmtUpdateEmpUnit->execute([$newUnits[0], $data['id_empleado'], $empCentro]);
        } else {
            $stmtUpdateEmpUnit = $pdo->prepare("UPDATE empleados SET id_unidad = NULL WHERE id_empleado = ? AND id_centro = ?");
            $stmtUpdateEmpUnit->execute([$data['id_empleado'], $empCentro]);
        }
    }

    // Sync multiple tools if 'herramientas' key is provided
    if (array_key_exists('herramientas', $data) && is_array($data['herramientas'])) {
        $targetToolIds = array_unique(array_map('intval', array_filter($data['herramientas'])));

        // Get currently assigned tool IDs
        $stmtCurrTools = $pdo->prepare("SELECT id_herramienta FROM herramientas_asignadas_empleados WHERE id_empleado = ?");
        $stmtCurrTools->execute([$data['id_empleado']]);
        $currentToolIds = array_map('intval', $stmtCurrTools->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $toolsToRemove = array_diff($currentToolIds, $targetToolIds);
        $toolsToAdd    = array_diff($targetToolIds, $currentToolIds);

        if (!empty($toolsToRemove)) {
            $stmtDelAssigned = $pdo->prepare("DELETE FROM herramientas_asignadas_empleados WHERE id_empleado = ? AND id_herramienta = ?");
            $stmtFreeTool    = $pdo->prepare("UPDATE herramientas SET estado = 'disponible' WHERE id_herramienta = ? AND estado = 'asignada_empleado' AND id_centro = ?");
            foreach ($toolsToRemove as $rId) {
                $stmtDelAssigned->execute([$data['id_empleado'], $rId]);
                $stmtFreeTool->execute([$rId, $empCentro]);
            }
        }

        if (!empty($toolsToAdd)) {
            $stmtCheckTool = $pdo->prepare("SELECT id_centro FROM herramientas WHERE id_herramienta = ? LIMIT 1");
            foreach ($toolsToAdd as $aId) {
                $stmtCheckTool->execute([$aId]);
                $hCenter = $stmtCheckTool->fetchColumn();
                if ($hCenter === false) {
                    $pdo->rollBack();
                    errorResponse("La herramienta #{$aId} no existe.", 404);
                }
                if ((int)$hCenter !== $empCentro) {
                    $pdo->rollBack();
                    errorResponse("No tienes permiso para asignar una herramienta (ID {$aId}) perteneciente a otro centro operativo.", 403);
                }
            }

            $stmtInsertTool = $pdo->prepare("INSERT INTO herramientas_asignadas_empleados (id_herramienta, id_empleado, fecha_asignacion, id_usuario_asigna) VALUES (:id_herramienta, :id_empleado, NOW(), :id_usuario)");
            $stmtMarkTool   = $pdo->prepare("UPDATE herramientas SET estado = 'asignada_empleado' WHERE id_herramienta = ? AND id_centro = ?");
            foreach ($toolsToAdd as $aId) {
                $stmtInsertTool->execute([
                    ':id_herramienta' => $aId,
                    ':id_empleado' => $data['id_empleado'],
                    ':id_usuario' => $user['id_usuario']
                ]);
                $stmtMarkTool->execute([$aId, $empCentro]);
            }
        }
    }
    
    $pdo->commit();
    
    successResponse('Empleado actualizado correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar empleado.', 500, 'Error interno del servidor');
}


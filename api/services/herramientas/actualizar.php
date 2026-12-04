<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

require_once __DIR__ . '/../../core/notifications.php';

requireMethod('POST');
$user_performing_action = requireAuth(['administrador', 'mecanico']);
$data = getJsonInput();
$centroFilter = getCentroContext($user_performing_action, $data);
requireFields($data, ['id_herramienta']);

$id = (int)$data['id_herramienta'];
$allowedFields = ['id_categoria_herramienta', 'nombre', 'medida', 'marca', 'descripcion', 'ubicacion', 'estado', 'costo'];
$updates = [];
$params = [':id_herramienta' => $id];

foreach ($allowedFields as $field) {
    if ($field === 'costo') {
        if (array_key_exists('costo', $data) || array_key_exists('precio', $data)) {
            $updates[] = "costo = :costo";
            $params[':costo'] = normalizeEmptyToNull($data['costo'] ?? $data['precio'] ?? null);
        }
    } else {
        if (array_key_exists($field, $data)) {
            $updates[] = "{$field} = :{$field}";
            $params[":{$field}"] = normalizeEmptyToNull($data[$field]);
        }
    }
}

if (empty($updates)) {
    errorResponse('No se enviaron campos para actualizar.', 422);
}

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();
    
    // Fetch tool details before update with lock
    $check = $pdo->prepare("SELECT * FROM herramientas WHERE id_herramienta = ? FOR UPDATE");
    $check->execute([$id]);
    $currentTool = $check->fetch();
    
    if (!$currentTool) {
        $pdo->rollBack();
        errorResponse('La herramienta no existe.', 404);
    }
    if ($user_performing_action['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$currentTool['id_centro'] !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para actualizar una herramienta de otro centro operativo.', 403);
    }

    $tool_name = $currentTool['nombre'];

    $stmt = $pdo->prepare("UPDATE herramientas SET " . implode(', ', $updates) . " WHERE id_herramienta = :id_herramienta AND id_centro = :id_centro");
    $params[':id_centro'] = (int)$currentTool['id_centro'];
    $stmt->execute($params);

    if ($currentTool) {
        $maintChanges = [];
        $estadoChanged = false;
        $oldEstado = $currentTool['estado'];
        $newEstado = $oldEstado;

        // Nombre
        if (array_key_exists('nombre', $data) && $currentTool['nombre'] !== $data['nombre']) {
            $maintChanges[] = "Nombre:\n" . $currentTool['nombre'] . " â†’ " . $data['nombre'];
        }
        
        // Categoría
        if (array_key_exists('id_categoria_herramienta', $data)) {
            $oldCatId = $currentTool['id_categoria_herramienta'] ? (int)$currentTool['id_categoria_herramienta'] : null;
            $newCatId = !empty($data['id_categoria_herramienta']) ? (int)$data['id_categoria_herramienta'] : null;
            if ($oldCatId !== $newCatId) {
                $stmtCat = $pdo->prepare("SELECT nombre FROM categorias_herramientas WHERE id_categoria_herramienta = ?");
                $stmtCat->execute([$oldCatId]);
                $oldCatName = $stmtCat->fetchColumn() ?: 'Ninguna';
                $stmtCat->execute([$newCatId]);
                $newCatName = $stmtCat->fetchColumn() ?: 'Ninguna';
                $maintChanges[] = "Categoría:\n" . $oldCatName . " â†’ " . $newCatName;
            }
        }

        // Medida
        if (array_key_exists('medida', $data)) {
            $oldMedida = normalizeEmptyToNull($currentTool['medida']);
            $newMedida = normalizeEmptyToNull($data['medida'] ?? null);
            if ($oldMedida !== $newMedida) {
                $maintChanges[] = "Medida/Modelo:\n" . ($oldMedida ?? 'Ninguna') . " â†’ " . ($newMedida ?? 'Ninguna');
            }
        }

        // Marca
        if (array_key_exists('marca', $data)) {
            $oldMarca = normalizeEmptyToNull($currentTool['marca']);
            $newMarca = normalizeEmptyToNull($data['marca'] ?? null);
            if ($oldMarca !== $newMarca) {
                $maintChanges[] = "Marca:\n" . ($oldMarca ?? 'Ninguna') . " â†’ " . ($newMarca ?? 'Ninguna');
            }
        }

        // Descripción
        if (array_key_exists('descripcion', $data)) {
            $oldDesc = normalizeEmptyToNull($currentTool['descripcion']);
            $newDesc = normalizeEmptyToNull($data['descripcion'] ?? null);
            if ($oldDesc !== $newDesc) {
                $maintChanges[] = "Descripción modificada.";
            }
        }

        // Ubicación
        if (array_key_exists('ubicacion', $data)) {
            $oldUbi = normalizeEmptyToNull($currentTool['ubicacion']);
            $newUbi = normalizeEmptyToNull($data['ubicacion'] ?? null);
            if ($oldUbi !== $newUbi) {
                $maintChanges[] = "Ubicación:\n" . ($oldUbi ?? 'Ninguna') . " â†’ " . ($newUbi ?? 'Ninguna');
            }
        }

        // Costo
        if (array_key_exists('costo', $data) || array_key_exists('precio', $data)) {
            $oldCosto = floatval($currentTool['costo']);
            $newCosto = normalizarCostoHerramienta($data);
            if (abs($oldCosto - $newCosto) > 0.005) {
                $maintChanges[] = "Costo:\n" . number_format($oldCosto, 2) . " â†’ " . number_format($newCosto, 2);
            }
        }

        // Estado
        if (array_key_exists('estado', $data) && $currentTool['estado'] !== $data['estado']) {
            $estadoChanged = true;
            $newEstado = $data['estado'];
        }

        // Write EDICION_HERRAMIENTA if other fields changed
        if (count($maintChanges) > 0) {
            $stmtAudit = $pdo->prepare("INSERT INTO movimientos_herramientas 
                (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_herramienta, :id_usuario, 'ajuste', 'EDICION_HERRAMIENTA', :motivo, :observaciones, :id_centro)");
            $stmtAudit->execute([
                ':id_herramienta' => $id,
                ':id_usuario' => $user_performing_action['id_usuario'],
                ':motivo' => "Edición de herramienta: " . ($data['nombre'] ?? $currentTool['nombre']),
                ':observaciones' => implode("\n\n", $maintChanges),
                ':id_centro' => (int)$currentTool['id_centro']
            ]);
        }

        // Write CAMBIO_ESTADO_HERRAMIENTA or specific event if state changed
        if ($estadoChanged) {
            // Determine which specific event to fire based on old/new state
            $specificEvent = null;
            if ($newEstado === 'danada') {
                $specificEvent = 'HERRAMIENTA_DANADA';
            } elseif ($newEstado === 'extraviada') {
                $specificEvent = 'HERRAMIENTA_EXTRAVIADA';
            } elseif (in_array($oldEstado, ['danada', 'extraviada', 'mantenimiento']) && $newEstado === 'disponible') {
                $specificEvent = 'HERRAMIENTA_REPARADA';
            }

            // Try to find responsible employee (last loan or permanent assignment)
            $empleadoRelacionadoId = null;
            $empleadoRelacionadoNombre = null;
            try {
                // Check active or last loan
                $stmtLastLoan = $pdo->prepare(
                    "SELECT ph.id_empleado, e.nombre 
                     FROM prestamos_herramientas ph
                     LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
                     WHERE ph.id_herramienta = ? 
                     ORDER BY ph.fecha_prestamo DESC LIMIT 1"
                );
                $stmtLastLoan->execute([$id]);
                $lastLoan = $stmtLastLoan->fetch();
                if ($lastLoan && $lastLoan['id_empleado']) {
                    $empleadoRelacionadoId = (int)$lastLoan['id_empleado'];
                    $empleadoRelacionadoNombre = $lastLoan['nombre'] ?? null;
                }
                // If not in loan, check permanent assignment
                if (!$empleadoRelacionadoId) {
                    $stmtAsign = $pdo->prepare(
                        "SELECT ha.id_empleado, e.nombre 
                         FROM herramientas_asignadas_empleados ha
                         LEFT JOIN empleados e ON e.id_empleado = ha.id_empleado
                         WHERE ha.id_herramienta = ? LIMIT 1"
                    );
                    $stmtAsign->execute([$id]);
                    $asign = $stmtAsign->fetch();
                    if ($asign && $asign['id_empleado']) {
                        $empleadoRelacionadoId = (int)$asign['id_empleado'];
                        $empleadoRelacionadoNombre = $asign['nombre'] ?? null;
                    }
                }
            } catch (PDOException $ignored) {}

            $obsEstado = "Estado anterior: " . ucfirst($oldEstado) . "\nEstado nuevo: " . ucfirst($newEstado)
                . "\nMotivo: " . ($data['motivo_cambio'] ?? $data['motivo'] ?? 'Actualización manual de estado.')
                . ($empleadoRelacionadoNombre ? "\nEmpleado relacionado: " . $empleadoRelacionadoNombre : "");

            if ($specificEvent) {
                // Log only the specific event
                $stmtSpecific = $pdo->prepare("INSERT INTO movimientos_herramientas 
                    (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                    VALUES (:id_herramienta, :id_usuario, :id_empleado, 'ajuste', :tipo_trazabilidad, :motivo, :observaciones, :id_centro)");
                $stmtSpecific->execute([
                    ':id_herramienta' => $id,
                    ':id_usuario' => $user_performing_action['id_usuario'],
                    ':id_empleado' => $empleadoRelacionadoId,
                    ':tipo_trazabilidad' => $specificEvent,
                    ':motivo' => "$specificEvent: " . ($data['nombre'] ?? $currentTool['nombre']),
                    ':observaciones' => $obsEstado,
                    ':id_centro' => (int)$currentTool['id_centro']
                ]);
            } else {
                // Fallback to generic CAMBIO_ESTADO_HERRAMIENTA only if no specific event applies
                $stmtAuditEstado = $pdo->prepare("INSERT INTO movimientos_herramientas 
                    (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                    VALUES (:id_herramienta, :id_usuario, :id_empleado, 'ajuste', 'CAMBIO_ESTADO_HERRAMIENTA', :motivo, :observaciones, :id_centro)");
                $stmtAuditEstado->execute([
                    ':id_herramienta' => $id,
                    ':id_usuario' => $user_performing_action['id_usuario'],
                    ':id_empleado' => $empleadoRelacionadoId,
                    ':motivo' => "Cambio de estado: " . ($data['nombre'] ?? $currentTool['nombre']),
                    ':observaciones' => $obsEstado,
                    ':id_centro' => (int)$currentTool['id_centro']
                ]);
            }
        }
    }

    $pdo->commit();

    if ($estadoChanged) {
        try {
            require_once __DIR__ . '/../../core/mongo_client.php';
            SigmurhMongo::registrarEventoOperativo($pdo, [
                'id_centro'   => (int)$currentTool['id_centro'],
                'categoria'   => 'herramientas',
                'tipo_evento' => $specificEvent ?: 'CAMBIO_ESTADO_HERRAMIENTA',
                'actor'       => [
                    'id_usuario' => (int)$user_performing_action['id_usuario'],
                    'nombre'     => $user_performing_action['nombre'] ?? 'Usuario',
                    'rol'        => $user_performing_action['rol'] ?? 'administrador',
                ],
                'referencia_relacional' => [
                    'tipo_entidad' => 'herramientas',
                    'id_entidad'   => $id,
                ],
                'cambios' => [
                    'estado_anterior' => $oldEstado,
                    'estado_nuevo'    => $newEstado,
                ],
                'detalles' => [
                    'id_herramienta'     => $id,
                    'codigo_herramienta' => 'HERR-' . $id,
                    'nombre_herramienta' => $data['nombre'] ?? $currentTool['nombre'],
                    'estado_anterior'    => $oldEstado,
                    'estado_nuevo'       => $newEstado,
                ],
            ]);
        } catch (\Throwable $mongoErr) {
            error_log("Aviso Mongo en herramientas/actualizar.php: " . $mongoErr->getMessage());
        }
    }

    // Notificación idempotente por cambio de estado crítico de herramienta
    if ($estadoChanged) {
        $userName = $user_performing_action['nombre'] ?? 'Un usuario';
        $notifTipo = null;
        $notifTitulo = null;
        $notifMensaje = null;

        if ($newEstado === 'danada') {
            $notifTipo = 'herramienta_danada';
            $notifTitulo = 'Herramienta Dañada';
            $notifMensaje = "La herramienta <strong>{$tool_name}</strong> ha sido reportada como dañada por <strong>{$userName}</strong>.";
        } elseif ($newEstado === 'extraviada') {
            $notifTipo = 'herramienta_extraviada';
            $notifTitulo = 'Herramienta Extraviada';
            $notifMensaje = "La herramienta <strong>{$tool_name}</strong> ha sido reportada como extraviada por <strong>{$userName}</strong>.";
        } elseif (in_array($oldEstado, ['danada', 'extraviada', 'mantenimiento'], true) && $newEstado === 'disponible') {
            $notifTipo = 'herramienta_reparada';
            $notifTitulo = 'Herramienta Recuperada';
            $notifMensaje = "La herramienta <strong>{$tool_name}</strong> ha sido marcada como disponible nuevamente por <strong>{$userName}</strong>.";
        }
    }

    // Sincronizar alertas de herramientas tras actualización de estado o datos
    try {
        require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
        sincronizarAlertasHerramientas($pdo, (int)$currentTool['id_centro']);
    } catch (\Throwable $alertErr) {
        error_log("Error al sincronizar alertas tras actualizar herramienta: " . $alertErr->getMessage());
    }

    successResponse('Herramienta actualizada correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar herramienta.', 500, 'Error interno del servidor');
}


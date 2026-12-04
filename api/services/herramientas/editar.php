<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);

$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;
$data = $isMultipart ? $_POST : getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['id_herramienta', 'nombre']);
$idHerramienta = requirePositiveInt($data['id_herramienta'], 'id_herramienta');
if (array_key_exists('id_categoria_herramienta', $data)) {
    optionalPositiveInt($data['id_categoria_herramienta'], 'id_categoria_herramienta');
}
if (isset($data['precio']) && trim((string)$data['precio']) !== '') {
    requireNonNegativeNumber($data['precio'], 'precio');
} elseif (isset($data['costo']) && trim((string)$data['costo']) !== '') {
    requireNonNegativeNumber($data['costo'], 'costo');
}

$fotoPath = null;
$hasNewFoto = false;
if ($isMultipart && isset($_FILES['foto'])) {
    try {
        $fotoPath = subirImagenHerramienta($_FILES['foto']);
        $hasNewFoto = true;
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

$eliminarFoto = isset($data['eliminar_foto']) && ((int)$data['eliminar_foto'] === 1 || $data['eliminar_foto'] === 'true');

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    // Consultar herramienta y su asignación activa actual
    $check = $pdo->prepare("SELECT h.*, ha.id AS id_asignacion, ha.id_empleado AS current_id_empleado,
                                   e.nombre AS current_nombre_empleado,
                                   u.nombre AS current_nombre_mecanico,
                                   hau.id AS id_asignacion_unidad, hau.id_unidad AS current_id_unidad,
                                   un.nombre_unidad AS current_nombre_unidad, un.numero_economico AS current_numero_economico
                            FROM herramientas h
                            LEFT JOIN herramientas_asignadas_empleados ha ON ha.id_herramienta = h.id_herramienta
                            LEFT JOIN herramientas_asignadas_unidades hau ON hau.id_herramienta = h.id_herramienta
                            LEFT JOIN unidades un ON un.id_unidad = hau.id_unidad
                            LEFT JOIN empleados e ON e.id_empleado = ha.id_empleado
                            LEFT JOIN usuarios u ON u.id_usuario = h.id_mecanico
                            WHERE h.id_herramienta = ? FOR UPDATE");
    $check->execute([$data['id_herramienta']]);
    $currentTool = $check->fetch(PDO::FETCH_ASSOC);
    
    if (!$currentTool) {
        $pdo->rollBack();
        if ($hasNewFoto) {
            eliminarArchivoRaiz($fotoPath);
        }
        errorResponse('La herramienta no existe.', 404);
    }

    $hCentro = (int)$currentTool['id_centro'];
    if ($centroFilter !== null && $centroFilter > 0 && $hCentro !== $centroFilter) {
        $pdo->rollBack();
        if ($hasNewFoto) {
            eliminarArchivoRaiz($fotoPath);
        }
        errorResponse('No tienes permiso para modificar una herramienta de otro centro operativo.', 403);
    }

    // Permisos para mecánicos
    if ($user['rol'] === 'mecanico') {
        if (intval($currentTool['id_mecanico']) !== intval($user['id_usuario'])) {
            $pdo->rollBack();
            if ($hasNewFoto) {
                eliminarArchivoRaiz($fotoPath);
            }
            errorResponse('No tienes permiso para editar esta herramienta (no está asignada a ti).', 403);
        }
    }

    // 1. Resolver asignación actual
    $currentType = 'oficina';
    $currentHolderId = 0;
    $currentHolderName = 'Oficina';

    if (!empty($currentTool['current_id_unidad'])) {
        $currentType = 'unidad';
        $currentHolderId = (int)$currentTool['current_id_unidad'];
        $currentHolderName = 'Unidad: ' . ($currentTool['current_numero_economico'] ? ("Eco #" . $currentTool['current_numero_economico']) : $currentTool['current_nombre_unidad']);
    } elseif (!empty($currentTool['current_id_empleado'])) {
        $currentType = 'empleado';
        $currentHolderId = (int)$currentTool['current_id_empleado'];
        $currentHolderName = 'Empleado: ' . ($currentTool['current_nombre_empleado'] ?: ('ID ' . $currentHolderId));
    } elseif (!empty($currentTool['id_mecanico']) && (int)$currentTool['id_mecanico'] > 0) {
        $currentType = 'mecanico';
        $currentHolderId = (int)$currentTool['id_mecanico'];
        $currentHolderName = 'Mecánico: ' . ($currentTool['current_nombre_mecanico'] ?: ('ID ' . $currentHolderId));
    }

    // 2. Resolver si hubo un cambio explícito de asignación solicitada por el usuario
    $hasExplicitAssignmentChange = isset($data['cambiar_asignacion'])
        ? ((int)$data['cambiar_asignacion'] === 1 || $data['cambiar_asignacion'] === 'true' || $data['cambiar_asignacion'] === true)
        : false;

    $reqDestino = strtolower(trim($data['nuevo_destino'] ?? $data['h_asignacion'] ?? $data['edit_h_asignacion'] ?? ''));

    // Si no hay solicitud explícita de cambio de asignación o el tipo enviado no es válido, conservar el tipo actual de BD
    if (!$hasExplicitAssignmentChange && (empty($reqDestino) || !in_array($reqDestino, ['oficina', 'mecanico', 'empleado', 'unidad'], true) || $reqDestino === 'oficina')) {
        $nuevoDestino = $currentType;
    } else {
        $nuevoDestino = in_array($reqDestino, ['oficina', 'mecanico', 'empleado', 'unidad'], true) ? $reqDestino : $currentType;
    }

    // Si no hubo cambio explícito, asegurar que se conserven los IDs de asignatarios actuales
    if (!$hasExplicitAssignmentChange) {
        $nuevoDestino = $currentType;
        if ($currentType === 'unidad' && empty($data['id_unidad']) && empty($data['ids_unidades'])) {
            $data['id_unidad'] = $currentHolderId;
        } elseif ($currentType === 'empleado' && empty($data['id_empleado'])) {
            $data['id_empleado'] = $currentHolderId;
        } elseif ($currentType === 'mecanico' && empty($data['id_mecanico'])) {
            $data['id_mecanico'] = $currentHolderId;
        }
    }

    $newType = $nuevoDestino;
    $newHolderId = 0;
    $newHolderName = 'Oficina';
    $finalIdMecanico = null;
    $finalUbicacion = array_key_exists('ubicacion', $data)
        ? normalizeEmptyToNull($data['ubicacion'])
        : normalizeEmptyToNull($currentTool['ubicacion'] ?? null);

    $validStates = ['disponible', 'prestada', 'danada', 'extraviada', 'mantenimiento', 'baja'];
    $reqEstado = strtolower(trim($data['estado'] ?? $data['h_estado'] ?? $data['edit_h_estado'] ?? ''));
    if (in_array($reqEstado, $validStates, true)) {
        $finalEstado = $reqEstado;
    } else {
        $currEstado = strtolower(trim($currentTool['estado'] ?? ''));
        if (in_array($currEstado, $validStates, true)) {
            $finalEstado = $currEstado;
        } else {
            $finalEstado = 'disponible';
        }
    }

    $mecanicosToDuplicate = [];
    $empleadosToDuplicate = [];

    if ($newType === 'mecanico') {
        $rawMecIds = normalizarListaIds($data['ids_mecanicos'] ?? null);
        if (empty($rawMecIds) && !empty($_POST['ids_mecanicos'])) {
            $rawMecIds = normalizarListaIds($_POST['ids_mecanicos']);
        }
        if (empty($rawMecIds) && !empty($data['id_mecanico'])) {
            $rawMecIds = [(int)$data['id_mecanico']];
        }
        $idsMecanicos = array_values(array_unique($rawMecIds));
        if (count($idsMecanicos) === 0) {
            $pdo->rollBack();
            errorResponse('Debe seleccionar un mecánico válido para el nuevo destino.', 422);
        }

        $oldMecId = !empty($currentTool['id_mecanico']) ? (int)$currentTool['id_mecanico'] : null;
        if ($currentType === 'mecanico' && $oldMecId !== null && in_array($oldMecId, $idsMecanicos, true)) {
            $newHolderId = $oldMecId;
            $mecanicosToDuplicate = array_values(array_diff($idsMecanicos, [$oldMecId]));
        } else {
            $newHolderId = $idsMecanicos[0];
            $mecanicosToDuplicate = array_slice($idsMecanicos, 1);
        }

        $stmtMec = $pdo->prepare("SELECT id_usuario, nombre, id_centro FROM usuarios WHERE id_usuario = ? AND estado = 'activo' AND rol = 'mecanico'");
        $stmtMec->execute([$newHolderId]);
        $mecRow = $stmtMec->fetch(PDO::FETCH_ASSOC);
        if (!$mecRow) {
            $pdo->rollBack();
            errorResponse('El mecánico seleccionado no existe o está inactivo.', 404);
        }
        if ($user['rol'] !== 'administrador_sistema' && (int)$mecRow['id_centro'] !== $hCentro) {
            $pdo->rollBack();
            errorResponse('El mecánico seleccionado pertenece a otro Centro Operativo.', 403);
        }
        $finalIdMecanico = $newHolderId;
        $newHolderName = 'Mecánico: ' . $mecRow['nombre'];

    } elseif ($newType === 'empleado') {
        $rawEmpIds = normalizarListaIds($data['ids_empleados'] ?? null);
        if (empty($rawEmpIds) && !empty($_POST['ids_empleados'])) {
            $rawEmpIds = normalizarListaIds($_POST['ids_empleados']);
        }
        if (empty($rawEmpIds) && !empty($data['id_empleado'])) {
            $rawEmpIds = [(int)$data['id_empleado']];
        }
        $idsEmpleados = array_values(array_unique($rawEmpIds));
        if (count($idsEmpleados) === 0) {
            $pdo->rollBack();
            errorResponse('Debe seleccionar un empleado válido para el nuevo destino.', 422);
        }

        $oldEmpId = !empty($currentTool['current_id_empleado']) ? (int)$currentTool['current_id_empleado'] : null;
        if ($currentType === 'empleado' && $oldEmpId !== null && in_array($oldEmpId, $idsEmpleados, true)) {
            $newHolderId = $oldEmpId;
            $empleadosToDuplicate = array_values(array_diff($idsEmpleados, [$oldEmpId]));
        } else {
            $newHolderId = $idsEmpleados[0];
            $empleadosToDuplicate = array_slice($idsEmpleados, 1);
        }

        $stmtEmp = $pdo->prepare("SELECT id_empleado, nombre, id_centro, puesto, telefono, estado FROM empleados WHERE id_empleado = ? AND estado = 'activo'");
        $stmtEmp->execute([$newHolderId]);
        $empRow = $stmtEmp->fetch(PDO::FETCH_ASSOC);
        if (!$empRow) {
            $pdo->rollBack();
            errorResponse('El empleado seleccionado no existe o está inactivo.', 404);
        }
        if ($user['rol'] !== 'administrador_sistema' && (int)$empRow['id_centro'] !== $hCentro) {
            $pdo->rollBack();
            errorResponse('El empleado seleccionado pertenece a otro Centro Operativo.', 403);
        }
        $finalIdMecanico = null;
        $newHolderName = 'Empleado: ' . $empRow['nombre'];

    } elseif ($newType === 'unidad') {
        // Resolver lista de unidades enviadas
        $rawIds = normalizarListaIds($data['ids_unidades'] ?? null);
        if (empty($rawIds) && !empty($_POST['ids_unidades'])) {
            $rawIds = normalizarListaIds($_POST['ids_unidades']);
        }
        if (empty($rawIds) && !empty($data['id_unidad'])) {
            $rawIds = [(int)$data['id_unidad']];
        }
        $idsUnidades = array_values(array_unique($rawIds));
        if (count($idsUnidades) === 0) {
            $pdo->rollBack();
            errorResponse('Debe seleccionar al menos una unidad para el nuevo destino.', 422);
        }
        // Validar que las unidades pertenezcan al mismo centro
        $placeholders = implode(',', array_fill(0, count($idsUnidades), '?'));
        $stmtUnVal = $pdo->prepare("SELECT id_unidad FROM unidades WHERE id_unidad IN ($placeholders) AND id_centro = ?");
        $stmtUnVal->execute([...$idsUnidades, $hCentro]);
        $validUnidades = $stmtUnVal->fetchAll(PDO::FETCH_COLUMN);
        if ($user['rol'] !== 'administrador_sistema' && count($validUnidades) !== count($idsUnidades)) {
            $pdo->rollBack();
            errorResponse('Una o más unidades seleccionadas no pertenecen a este Centro Operativo.', 403);
        }
        $finalIdMecanico = null;
        $newHolderName = 'Unidad(es): ' . implode(', ', $idsUnidades);
        $newHolderId = $idsUnidades[0]; // referencia para evaluar cambio

    } else { // oficina
        $finalIdMecanico = null;
        $newHolderName = 'Oficina';
    }

    // 3. Evaluar si hubo reasignación y preparar lista de unidades adicionales a duplicar
    $unitsToDuplicate = [];
    $assignmentChanged = false;

    if ($newType === 'unidad') {
        $oldUnitId = !empty($currentTool['current_id_unidad']) ? (int)$currentTool['current_id_unidad'] : null;
        if ($oldUnitId !== null && in_array($oldUnitId, $idsUnidades, true)) {
            // La herramienta original ya estaba asignada a una de las unidades seleccionadas.
            // Conservamos esa asignación intacta.
            $unitsToDuplicate = array_diff($idsUnidades, [$oldUnitId]);
            $assignmentChanged = ($currentType !== 'unidad'); // Solo cambia si antes no era tipo unidad
            
            // Obtener el nombre/número económico de la unidad para definir la ubicación de la herramienta original
            $stmtUnitInfo = $pdo->prepare("SELECT nombre_unidad, numero_economico FROM unidades WHERE id_unidad = ? LIMIT 1");
            $stmtUnitInfo->execute([$oldUnitId]);
            $uRow = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);
            $unitLabel = "Unidad " . ($uRow ? ($uRow['numero_economico'] ? "Eco #{$uRow['numero_economico']}" : $uRow['nombre_unidad']) : "ID #$oldUnitId");
            $finalUbicacion = array_key_exists('ubicacion', $data)
                ? normalizeEmptyToNull($data['ubicacion'])
                : normalizeEmptyToNull($currentTool['ubicacion'] ?? null);
        } else {
            // Reasignamos la herramienta original a la primera unidad seleccionada
            $newHolderId = $idsUnidades[0];
            $assignmentChanged = true;
            $unitsToDuplicate = array_slice($idsUnidades, 1);
            
            // Obtener el nombre/número económico de la nueva unidad para definir la ubicación
            $stmtUnitInfo = $pdo->prepare("SELECT nombre_unidad, numero_economico FROM unidades WHERE id_unidad = ? LIMIT 1");
            $stmtUnitInfo->execute([$newHolderId]);
            $uRow = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);
            $unitLabel = "Unidad " . ($uRow ? ($uRow['numero_economico'] ? "Eco #{$uRow['numero_economico']}" : $uRow['nombre_unidad']) : "ID #$newHolderId");
            $finalUbicacion = array_key_exists('ubicacion', $data)
                ? normalizeEmptyToNull($data['ubicacion'])
                : normalizeEmptyToNull($currentTool['ubicacion'] ?? null);
        }
    } else {
        $assignmentChanged = ($currentType !== $newType) ||
                              ($newType === 'mecanico' && $currentHolderId !== $newHolderId) ||
                              ($newType === 'empleado' && $currentHolderId !== $newHolderId);
    }

    if ($assignmentChanged) {
        // A1) Desvincular asignación a Unidad previa si aplica
        if ($currentType === 'unidad' && !empty($currentTool['id_asignacion_unidad'])) {
            $stmtDelAsigU = $pdo->prepare("DELETE FROM herramientas_asignadas_unidades WHERE id_herramienta = ?");
            $stmtDelAsigU->execute([$data['id_herramienta']]);
        }

        // A2) Desvincular asignación a Empleado previo
        if ($currentType === 'empleado' && !empty($currentTool['id_asignacion'])) {
            $stmtDelAsig = $pdo->prepare("DELETE FROM herramientas_asignadas_empleados WHERE id_herramienta = ?");
            $stmtDelAsig->execute([$data['id_herramienta']]);

            $stmtAuditDes = $pdo->prepare("INSERT INTO movimientos_herramientas 
                (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_herramienta, :id_usuario, :id_empleado, 'asignacion', 'DESASIGNACION_EMPLEADO', :motivo, :observaciones, :id_centro)");
            $stmtAuditDes->execute([
                ':id_herramienta' => $data['id_herramienta'],
                ':id_usuario' => $user['id_usuario'],
                ':id_empleado' => $currentHolderId,
                ':motivo' => "Reasignación inteligente (Liberación automática): " . $data['nombre'],
                ':observaciones' => "Desvinculada automáticamente de: $currentHolderName para reasignar a: $newHolderName",
                ':id_centro' => $hCentro
            ]);

            $stmtAuditEmpDes = $pdo->prepare("INSERT INTO movimientos_empleados 
                (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
                VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'asignacion', 'DESASIGNACION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, 'activo', :nombre_herramienta, :marca_herramienta, :id_centro)");
            $stmtAuditEmpDes->execute([
                ':id_empleado' => $currentHolderId,
                ':id_usuario' => $user['id_usuario'],
                ':nombre_usuario' => $user['nombre'] ?? 'Sistema',
                ':rol_usuario' => $user['rol'] ?? 'administrador',
                ':id_herramienta' => $data['id_herramienta'],
                ':motivo' => "Reasignación inteligente (Liberación automática): " . $data['nombre'],
                ':observaciones' => "Desvinculación automática previa a la asignación a: $newHolderName",
                ':nombre_empleado' => $currentTool['current_nombre_empleado'] ?: ('Empleado ID ' . $currentHolderId),
                ':puesto' => 'Empleado',
                ':telefono' => null,
                ':nombre_herramienta' => $data['nombre'],
                ':marca_herramienta' => $data['marca'] ?? null,
                ':id_centro' => $hCentro
            ]);
        }

        // B1) Crear asignación a nuevo Empleado
        if ($newType === 'empleado' && $newHolderId > 0) {
            $obsAsig = trim($data['observaciones_reasignacion'] ?? $data['observaciones'] ?? $data['edit_h_asignacion_obs'] ?? '');
            $stmtNewAsig = $pdo->prepare("INSERT INTO herramientas_asignadas_empleados 
                (id_herramienta, id_empleado, fecha_asignacion, observaciones) 
                VALUES (?, ?, NOW(), ?)");
            $stmtNewAsig->execute([$data['id_herramienta'], $newHolderId, $obsAsig ?: 'Reasignación inteligente desde edición']);

            $stmtAuditAsig = $pdo->prepare("INSERT INTO movimientos_herramientas 
                (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_herramienta, :id_usuario, :id_empleado, 'asignacion', 'ASIGNACION_EMPLEADO', :motivo, :observaciones, :id_centro)");
            $stmtAuditAsig->execute([
                ':id_herramienta' => $data['id_herramienta'],
                ':id_usuario' => $user['id_usuario'],
                ':id_empleado' => $newHolderId,
                ':motivo' => "Reasignación inteligente (Nueva asignación): " . $data['nombre'],
                ':observaciones' => "Asignación directa desde edición. Responsable anterior: $currentHolderName",
                ':id_centro' => $hCentro
            ]);

            $stmtAuditEmpAsig = $pdo->prepare("INSERT INTO movimientos_empleados 
                (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
                VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'asignacion', 'ASIGNACION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, 'activo', :nombre_herramienta, :marca_herramienta, :id_centro)");
            $stmtAuditEmpAsig->execute([
                ':id_empleado' => $newHolderId,
                ':id_usuario' => $user['id_usuario'],
                ':nombre_usuario' => $user['nombre'] ?? 'Sistema',
                ':rol_usuario' => $user['rol'] ?? 'administrador',
                ':id_herramienta' => $data['id_herramienta'],
                ':motivo' => "Reasignación inteligente (Nueva asignación): " . $data['nombre'],
                ':observaciones' => "Asignada automáticamente desde edición. Responsable anterior: $currentHolderName",
                ':nombre_empleado' => $empRow['nombre'] ?? ('Empleado ID ' . $newHolderId),
                ':puesto' => $empRow['puesto'] ?? null,
                ':telefono' => $empRow['telefono'] ?? null,
                ':nombre_herramienta' => $data['nombre'],
                ':marca_herramienta' => $data['marca'] ?? null,
                ':id_centro' => $hCentro
            ]);
        }

        // B2) Crear asignación a nueva Unidad (para la herramienta original)
        if ($newType === 'unidad') {
            $obsAsigU = trim($data['observaciones_reasignacion'] ?? $data['observaciones'] ?? $data['edit_h_asignacion_obs'] ?? '');
            $targetUnitId = ($oldUnitId !== null && in_array($oldUnitId, $idsUnidades, true)) ? $oldUnitId : $idsUnidades[0];
            
            // Insertar si no existía ya la asignación para la herramienta original
            $stmtCheckAsig = $pdo->prepare("SELECT id FROM herramientas_asignadas_unidades WHERE id_herramienta = ?");
            $stmtCheckAsig->execute([$data['id_herramienta']]);
            if (!$stmtCheckAsig->fetch()) {
                $stmtInsU = $pdo->prepare(
                    "INSERT INTO herramientas_asignadas_unidades (id_herramienta, id_unidad, fecha_asignacion, observaciones) 
                     VALUES (?, ?, NOW(), ?)"
                );
                $stmtInsU->execute([
                    $data['id_herramienta'],
                    $targetUnitId,
                    $obsAsigU ?: 'Asignación desde edición de herramienta'
                ]);
            }
        }

        // C) Registrar movimiento unificado de Reasignación en trazabilidad
        $obsUnified = trim($data['observaciones_reasignacion'] ?? $data['observaciones'] ?? $data['edit_h_asignacion_obs'] ?? '');
        $stmtAuditReasig = $pdo->prepare("INSERT INTO movimientos_herramientas 
            (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_herramienta, :id_usuario, :id_empleado, 'reasignacion', 'REASIGNACION_HERRAMIENTA', :motivo, :observaciones, :id_centro)");
        $stmtAuditReasig->execute([
            ':id_herramienta' => $data['id_herramienta'],
            ':id_usuario' => $user['id_usuario'],
            ':id_empleado' => $newType === 'empleado' ? $newHolderId : null,
            ':motivo' => "Reasignación de herramienta: " . $data['nombre'],
            ':observaciones' => "Responsable anterior: $currentHolderName\nResponsable nuevo: $newHolderName\nObservaciones: " . ($obsUnified ?: 'Sin observaciones'),
            ':id_centro' => $hCentro
        ]);
    }

    // B3) Procesar Unidades Adicionales a Duplicar (fuera del bloque de cambio de asignación general, ya que puede que la herramienta principal no haya cambiado su unidad)
    $duplicationWarnings = [];

    if (!empty($unitsToDuplicate)) {
        $obsAsigU = trim($data['observaciones_reasignacion'] ?? $data['observaciones'] ?? $data['edit_h_asignacion_obs'] ?? '');
        $fotoParaDup = $hasNewFoto ? $fotoPath : ($eliminarFoto ? null : ($currentTool['foto'] ?? null));

        foreach ($unitsToDuplicate as $idUni) {
            // Obtener el nombre/número económico de la unidad para definir la ubicación de la herramienta duplicada
            $stmtUnitInfo = $pdo->prepare("SELECT nombre_unidad, numero_economico FROM unidades WHERE id_unidad = ? LIMIT 1");
            $stmtUnitInfo->execute([$idUni]);
            $uRow = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);
            $unitLabel = "Unidad " . ($uRow ? ($uRow['numero_economico'] ? "Eco #{$uRow['numero_economico']}" : $uRow['nombre_unidad']) : "ID #$idUni");
            
            // Duplicar el registro de la herramienta
            $stmtDup = $pdo->prepare(
                "INSERT INTO herramientas 
                    (id_categoria_herramienta, id_centro, id_mecanico, nombre, medida, marca, descripcion,
                     ubicacion, estado, costo, fecha_registro, foto)
                 VALUES (:id_cat, :id_cen, NULL, :nom, :med, :mar, :desc, :ubi, :est, :costo, NOW(), :foto)"
            );
            $stmtDup->execute([
                ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
                ':id_cen' => $hCentro,
                ':nom'    => $data['nombre'],
                ':med'    => normalizeEmptyToNull($data['medida'] ?? null),
                ':mar'    => normalizeEmptyToNull($data['marca'] ?? null),
                ':desc'   => normalizeEmptyToNull($data['descripcion'] ?? null),
                ':ubi'    => $finalUbicacion,
                ':est'    => $finalEstado,
                ':costo'  => normalizarCostoHerramienta($data),
                ':foto'   => $fotoParaDup
            ]);
            $nuevoId = (int)$pdo->lastInsertId();

            // Vincular el duplicado con la unidad
            $stmtInsUDup = $pdo->prepare(
                "INSERT INTO herramientas_asignadas_unidades (id_herramienta, id_unidad, fecha_asignacion, observaciones) 
                 VALUES (?, ?, NOW(), ?)"
            );
            $stmtInsUDup->execute([
                $nuevoId,
                $idUni,
                $obsAsigU ?: 'Asignación desde edición de herramienta'
            ]);

            // Auditoría del duplicado
            $stmtAuditDup = $pdo->prepare("INSERT INTO movimientos_herramientas 
                (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_h, :id_u, 'asignacion', 'ASIGNACION_UNIDAD', :motivo, :obs, :id_c)");
            $stmtAuditDup->execute([
                ':id_h' => $nuevoId,
                ':id_u' => $user['id_usuario'],
                ':motivo' => "Asignación de herramienta a $unitLabel (Duplicado inteligente)",
                ':obs' => $obsAsigU ?: "Asignación desde edición de herramienta",
                ':id_c' => $hCentro
            ]);
        }
    }

    // B4) Procesar Mecánicos Adicionales a Duplicar
    if (!empty($mecanicosToDuplicate)) {
        $fotoParaDup = $hasNewFoto ? $fotoPath : ($eliminarFoto ? null : ($currentTool['foto'] ?? null));
        foreach ($mecanicosToDuplicate as $mIdDup) {
            $stmtMecInfo = $pdo->prepare("SELECT nombre, id_centro FROM usuarios WHERE id_usuario = ? AND id_centro = ? AND rol = 'mecanico' AND estado = 'activo' LIMIT 1");
            $stmtMecInfo->execute([$mIdDup, $hCentro]);
            $mRow = $stmtMecInfo->fetch(PDO::FETCH_ASSOC);
            if (!$mRow) {
                $duplicationWarnings[] = "No se pudo duplicar para el mecánico ID {$mIdDup} (no existe, inactivo o diferente centro).";
                continue;
            }

            $mecLabel = "Mecánico: " . $mRow['nombre'];
            $stmtDupM = $pdo->prepare(
                "INSERT INTO herramientas 
                    (id_categoria_herramienta, id_centro, id_mecanico, nombre, medida, marca, descripcion,
                     ubicacion, estado, costo, fecha_registro, foto)
                 VALUES (:id_cat, :id_cen, :id_mec, :nom, :med, :mar, :desc, :ubi, 'disponible', :costo, NOW(), :foto)"
            );
            $stmtDupM->execute([
                ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
                ':id_cen' => $hCentro,
                ':id_mec' => $mIdDup,
                ':nom'    => $data['nombre'],
                ':med'    => normalizeEmptyToNull($data['medida'] ?? null),
                ':mar'    => normalizeEmptyToNull($data['marca'] ?? null),
                ':desc'   => normalizeEmptyToNull($data['descripcion'] ?? null),
                ':ubi'    => $finalUbicacion,
                ':costo'  => normalizarCostoHerramienta($data),
                ':foto'   => $fotoParaDup
            ]);
            $nuevoIdM = (int)$pdo->lastInsertId();

            $stmtAuditDupM = $pdo->prepare("INSERT INTO movimientos_herramientas 
                (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_h, :id_u, 'asignacion', 'ASIGNACION_MECANICO', :motivo, :obs, :id_c)");
            $stmtAuditDupM->execute([
                ':id_h' => $nuevoIdM,
                ':id_u' => $user['id_usuario'],
                ':motivo' => "Asignación de herramienta a $mecLabel (Duplicado inteligente)",
                ':obs' => "Asignación desde edición de herramienta",
                ':id_c' => $hCentro
            ]);
        }
    }

    // B5) Procesar Empleados Adicionales a Duplicar
    if (!empty($empleadosToDuplicate)) {
        $obsAsigE = trim($data['observaciones_reasignacion'] ?? $data['observaciones'] ?? $data['edit_h_asignacion_obs'] ?? '');
        $fotoParaDup = $hasNewFoto ? $fotoPath : ($eliminarFoto ? null : ($currentTool['foto'] ?? null));
        foreach ($empleadosToDuplicate as $eIdDup) {
            $stmtEmpInfo = $pdo->prepare("SELECT nombre, puesto, id_centro FROM empleados WHERE id_empleado = ? AND id_centro = ? AND estado = 'activo' LIMIT 1");
            $stmtEmpInfo->execute([$eIdDup, $hCentro]);
            $eRow = $stmtEmpInfo->fetch(PDO::FETCH_ASSOC);
            if (!$eRow) {
                $duplicationWarnings[] = "No se pudo duplicar para el empleado ID {$eIdDup} (no existe, inactivo o diferente centro).";
                continue;
            }

            $empLabel = "Empleado: " . $eRow['nombre'];
            $stmtDupE = $pdo->prepare(
                "INSERT INTO herramientas 
                    (id_categoria_herramienta, id_centro, id_mecanico, nombre, medida, marca, descripcion,
                     ubicacion, estado, costo, fecha_registro, foto)
                 VALUES (:id_cat, :id_cen, NULL, :nom, :med, :mar, :desc, :ubi, 'asignada_empleado', :costo, NOW(), :foto)"
            );
            $stmtDupE->execute([
                ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
                ':id_cen' => $hCentro,
                ':nom'    => $data['nombre'],
                ':med'    => normalizeEmptyToNull($data['medida'] ?? null),
                ':mar'    => normalizeEmptyToNull($data['marca'] ?? null),
                ':desc'   => normalizeEmptyToNull($data['descripcion'] ?? null),
                ':ubi'    => $finalUbicacion,
                ':costo'  => normalizarCostoHerramienta($data),
                ':foto'   => $fotoParaDup
            ]);
            $nuevoIdE = (int)$pdo->lastInsertId();

            $stmtInsEDup = $pdo->prepare(
                "INSERT INTO herramientas_asignadas_empleados (id_herramienta, id_empleado, fecha_asignacion, observaciones) 
                 VALUES (?, ?, NOW(), ?)"
            );
            $stmtInsEDup->execute([$nuevoIdE, $eIdDup, $obsAsigE ?: 'Asignación desde edición de herramienta']);

            $stmtAuditDupE = $pdo->prepare("INSERT INTO movimientos_herramientas 
                (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_h, :id_u, :id_e, 'asignacion', 'ASIGNACION_EMPLEADO', :motivo, :obs, :id_c)");
            $stmtAuditDupE->execute([
                ':id_h' => $nuevoIdE,
                ':id_u' => $user['id_usuario'],
                ':id_e' => $eIdDup,
                ':motivo' => "Asignación fija de herramienta a $empLabel (Duplicado inteligente)",
                ':obs' => $obsAsigE ?: "Asignación desde edición de herramienta",
                ':id_c' => $hCentro
            ]);
        }
    }

    // D) Si la ubicación cambió sin cambio de asignación, registrar cambio de ubicación en trazabilidad
    $oldUbi = $currentTool['ubicacion'] ?? '';
    $newUbi = $finalUbicacion ?? '';
    if ($oldUbi !== $newUbi && !$assignmentChanged) {
        $stmtAuditUbi = $pdo->prepare("INSERT INTO movimientos_herramientas 
            (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_herramienta, :id_usuario, :id_empleado, 'ajuste', 'CAMBIO_UBICACION', :motivo, :observaciones, :id_centro)");
        $stmtAuditUbi->execute([
            ':id_herramienta' => $data['id_herramienta'],
            ':id_usuario' => $user['id_usuario'],
            ':id_empleado' => $newType === 'empleado' ? $newHolderId : null,
            ':motivo' => "Cambio de ubicación: " . $data['nombre'],
            ':observaciones' => "Ubicación anterior: " . ($oldUbi ?: 'Sin ubicación') . "\nUbicación nueva: " . ($newUbi ?: 'Sin ubicación'),
            ':id_centro' => $hCentro
        ]);
    }

    // 4. Actualizar tabla herramientas
    $fotoFieldSql = "";
    if ($hasNewFoto) {
        $fotoFieldSql = ", foto = :foto";
    } elseif ($eliminarFoto) {
        $fotoFieldSql = ", foto = NULL";
    }

    $stmt = $pdo->prepare("UPDATE herramientas SET 
        id_categoria_herramienta = :id_cat,
        id_mecanico = :id_mec,
        nombre = :nombre,
        medida = :medida,
        marca = :marca,
        descripcion = :descripcion,
        ubicacion = :ubicacion,
        estado = :estado,
        costo = :costo,
        fecha_registro = :fecha
        $fotoFieldSql
        WHERE id_herramienta = :id AND id_centro = :id_centro");

    $fechaRegistro = !empty($data['fecha_registro']) ? $data['fecha_registro'] . ' 00:00:00' : date('Y-m-d H:i:s');

    $execParams = [
        ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
        ':id_mec' => $finalIdMecanico,
        ':nombre' => $data['nombre'],
        ':medida' => normalizeEmptyToNull($data['medida'] ?? null),
        ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
        ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
        ':ubicacion' => $finalUbicacion,
        ':estado' => $finalEstado,
        ':costo' => normalizarCostoHerramienta($data),
        ':fecha' => $fechaRegistro,
        ':id' => $data['id_herramienta'],
        ':id_centro' => $hCentro
    ];
    if ($hasNewFoto) {
        $execParams[':foto'] = $fotoPath;
    }

    $stmt->execute($execParams);

    $pdo->commit();

    // Borrar foto física previa de forma segura si fue reemplazada o removida (y no la usa ningún duplicado)
    if (($hasNewFoto || $eliminarFoto) && !empty($currentTool['foto'])) {
        eliminarArchivoRaizSiSinUso($pdo, $currentTool['foto']);
    }

    // Sincronizar alertas de herramientas tras edición (post-commit)
    try {
        require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
        sincronizarAlertasHerramientas($pdo);
    } catch (\Throwable $alertErr) {
        error_log("Error al sincronizar alertas tras editar herramienta: " . $alertErr->getMessage());
    }

    $msgSuccess = 'Herramienta y asignación actualizadas correctamente.';
    if (!empty($duplicationWarnings)) {
        $msgSuccess .= ' Sin embargo, hubo advertencias durante la asignación múltiple: ' . implode(' ', $duplicationWarnings);
    }
    successResponse($msgSuccess);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($hasNewFoto) {
        eliminarArchivoRaiz($fotoPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar herramienta.', 500, 'Error interno del servidor');
}

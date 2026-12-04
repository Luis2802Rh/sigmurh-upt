<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico']);
$centroFilter = getCentroContext($user);

// Soporte híbrido: Si la petición viene en FormData (con un campo 'data' en JSON),
// decodificamos el JSON desde $_POST['data']. Si no, leemos php://input como JSON tradicional.
$data = [];
if (isset($_POST['data'])) {
    $data = json_decode($_POST['data'], true);
    if (!is_array($data)) {
        errorResponse('El campo "data" debe ser un JSON válido.', 400);
    }
} else {
    $data = getJsonInput();
}

// El cliente móvil/web puede enviar id_mantenimiento o id_servicio
$idServicio = isset($data['id_mantenimiento']) ? (int)$data['id_mantenimiento'] : (isset($data['id_servicio']) ? (int)$data['id_servicio'] : 0);

if ($idServicio <= 0) {
    errorResponse('ID de servicio mecánico no válido.', 422);
}

requireFields($data, ['id_unidad', 'fecha_servicio', 'concepto']);

$idUnidad = requirePositiveInt($data['id_unidad'], 'id_unidad');
$fechaServicioValidada = optionalValidDate($data['fecha_servicio'], 'fecha_servicio');
$proximoServicioFechaValidada = optionalValidDate($data['proximo_servicio_fecha'] ?? null, 'proximo_servicio_fecha');
$tipo = $data['tipo_mantenimiento'] ?? 'preventivo';
allowedValue($tipo, ['preventivo', 'correctivo', 'predictivo'], 'tipo_mantenimiento');

try {
    $pdo = Database::getConnection();
    
    // Iniciar transacción
    $pdo->beginTransaction();

    // 1. Obtener y bloquear el servicio mecánico original (Evita Condiciones de Carrera)
    $stmtGetSvc = $pdo->prepare("SELECT * FROM servicios_mecanicos WHERE id_servicio = ? LIMIT 1 FOR UPDATE");
    $stmtGetSvc->execute([$idServicio]);
    $oldSvc = $stmtGetSvc->fetch();
    if (!$oldSvc) {
        $pdo->rollBack();
        errorResponse('El servicio mecánico no existe.', 404);
    }

    // Aislamiento por Centro Operativo: el servicio debe pertenecer al centro autenticado (o global para admin sistema/nube cuando $centroFilter es 0).
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$oldSvc['id_centro'] !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para modificar un mantenimiento de otro centro operativo.', 403);
    }

    $oldUnitId = (int)$oldSvc['id_unidad'];
    $oldTipoMantenimiento = $oldSvc['tipo_mantenimiento'];

    // Verificar si la unidad existe, su tipo de control y su centro
    $stmtUnidad = $pdo->prepare("SELECT tipo_control, id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
    $stmtUnidad->execute([$idUnidad]);
    $unidad = $stmtUnidad->fetch();
    if (!$unidad) {
        $pdo->rollBack();
        errorResponse('La unidad no existe.', 404);
    }

    // La nueva unidad debe pertenecer al mismo centro operativo del mantenimiento.
    if ($user['rol'] !== 'administrador_sistema' && ((int)$unidad['id_centro'] !== (int)$oldSvc['id_centro'] || ($centroFilter !== null && $centroFilter > 0 && (int)$unidad['id_centro'] !== $centroFilter))) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para asignar el mantenimiento a una unidad de otro centro operativo.', 403);
    }
    $tipoControl = $unidad['tipo_control'];

    // ──────────────────────────────────────────────────────────
    // 1.1 PROTEGER INVENTARIO Y VALIDAR STOCK (SÓLO SI EXISTE EL CAMPO "refacciones")
    // ──────────────────────────────────────────────────────────
    $hasRefaccionesKey = array_key_exists('refacciones', $data);
    $oldRefs = [];
    $newRefs = [];
    $allRefIds = [];
    $diffs = [];

    if ($hasRefaccionesKey) {
        $stmtOldRefs = $pdo->prepare("SELECT id_refaccion, cantidad_usada FROM servicio_refacciones WHERE id_servicio = ?");
        $stmtOldRefs->execute([$idServicio]);
        while ($row = $stmtOldRefs->fetch(PDO::FETCH_ASSOC)) {
            $oldRefs[(int)$row['id_refaccion']] = (float)$row['cantidad_usada'];
        }

        // Defensa de integridad: una refacción debe tener UNA sola fila en el pivote.
        // Si existen filas duplicadas (datos legados), se consolidan sumando la cantidad
        // y el subtotal en la primera fila. Así el UPDATE por id_refaccion no sobrescribe
        // todas las filas con el total agregado ni la eliminación restituye el stock 2 veces.
        $stmtDupPivot = $pdo->prepare("SELECT id_servicio_refaccion, id_refaccion, cantidad_usada, subtotal FROM servicio_refacciones WHERE id_servicio = ? ORDER BY id_refaccion, id_servicio_refaccion");
        $stmtDupPivot->execute([$idServicio]);
        $groupedPivot = [];
        foreach ($stmtDupPivot->fetchAll(PDO::FETCH_ASSOC) as $rowPivot) {
            $groupedPivot[(int)$rowPivot['id_refaccion']][] = $rowPivot;
        }
        $stmtKeepPivot = $pdo->prepare("UPDATE servicio_refacciones SET cantidad_usada = ?, subtotal = ? WHERE id_servicio_refaccion = ?");
        $stmtDropPivot = $pdo->prepare("DELETE FROM servicio_refacciones WHERE id_servicio_refaccion = ?");
        foreach ($groupedPivot as $rowsRef) {
            $nRows = count($rowsRef);
            if ($nRows <= 1) continue;
            $totalQty = 0.0;
            $totalSub = 0.0;
            foreach ($rowsRef as $rowRef) {
                $totalQty += (float)$rowRef['cantidad_usada'];
                $totalSub += (float)$rowRef['subtotal'];
            }
            $stmtKeepPivot->execute([round($totalQty, 4), round($totalSub, 2), $rowsRef[0]['id_servicio_refaccion']]);
            for ($i = 1; $i < $nRows; $i++) {
                $stmtDropPivot->execute([$rowsRef[$i]['id_servicio_refaccion']]);
            }
        }

        // Agrupar y consolidar las refacciones de la petición
        $newRefs = [];
        $processedNewRefs = [];
        $stmtGetBase = $pdo->prepare("SELECT id_refaccion, nombre, stock_actual, id_centro, unidad_medida FROM refacciones WHERE id_refaccion = ? LIMIT 1 FOR UPDATE");

        if (is_array($data['refacciones'])) {
            foreach ($data['refacciones'] as $ref) {
                if (!isset($ref['id_refaccion'])) continue;
                $idRef = (int)$ref['id_refaccion'];
                
                $stmtGetBase->execute([$idRef]);
                $refRow = $stmtGetBase->fetch();
                if (!$refRow) {
                    $pdo->rollBack();
                    errorResponse("La refacción con ID {$idRef} no existe.", 404);
                }
                // Aislamiento estricto por centro: la refacción debe pertenecer al mismo
                // centro que el servicio mecánico (protege el inventario de cada centro).
                if ($user['rol'] !== 'administrador_sistema' && (int)$refRow['id_centro'] !== (int)$oldSvc['id_centro']) {
                    $pdo->rollBack();
                    errorResponse("La refacción \"{$refRow['nombre']}\" pertenece a otro centro operativo.", 403);
                }
                
                $baseUnit = normalizeUnit($refRow['unidad_medida'] ?? 'pz');
                $rawMovUnit = $ref['unidad_medida'] ?? $ref['unidad'] ?? $baseUnit;
                $movUnit = validarUnidadMedida($rawMovUnit);
                
                if (!unitsAreCompatible($movUnit, $baseUnit)) {
                    $pdo->rollBack();
                    errorResponse("La unidad de consumo '{$rawMovUnit}' no es compatible con la unidad base '{$refRow['unidad_medida']}' de la refacción '{$refRow['nombre']}'.", 422);
                }
                
                $factor = getUnitConversionFactor($movUnit, $baseUnit);
                $cantUsadaOriginal = (float)($ref['cantidad_usada'] ?? 1);
                $cantBase = convertirCantidadBaseValidada($cantUsadaOriginal, $movUnit, $baseUnit, $refRow['nombre']);
                
                $newRefs[$idRef] = round(($newRefs[$idRef] ?? 0.0) + $cantBase, 4);
                
                if (!isset($processedNewRefs[$idRef])) {
                    $processedNewRefs[$idRef] = [
                        'unidad_original' => $movUnit,
                        'cantidad_original' => $cantUsadaOriginal,
                        'factor' => $factor,
                        'cantidad_base' => $cantBase,
                        'precio_unitario' => (float)($ref['precio_unitario'] ?? $ref['costo_unitario'] ?? 0),
                        'observaciones' => normalizeEmptyToNull($ref['observaciones'] ?? null)
                    ];
                } else {
                    // Múltiples consumos de la misma refacción: consolidar la cantidad
                    // para que el pivote conserve una lectura original coherente.
                    $processedNewRefs[$idRef]['cantidad_base'] = round($processedNewRefs[$idRef]['cantidad_base'] + $cantBase, 4);
                    $processedNewRefs[$idRef]['cantidad_original'] = round($processedNewRefs[$idRef]['cantidad_base'] / $processedNewRefs[$idRef]['factor'], 4);
                    $processedNewRefs[$idRef]['precio_unitario'] = (float)($ref['precio_unitario'] ?? $ref['costo_unitario'] ?? $processedNewRefs[$idRef]['precio_unitario']);
                }
            }
        }

        // Consolidar todos los IDs involucrados
        $allRefIds = array_unique(array_merge(array_keys($oldRefs), array_keys($newRefs)));
        sort($allRefIds);

        // Validar stock para cada refacción que aumente su cantidad
        $stmtRefCheck = $pdo->prepare("SELECT id_refaccion, nombre, stock_actual, unidad_medida FROM refacciones WHERE id_refaccion = ? LIMIT 1 FOR UPDATE");
        foreach ($allRefIds as $idRef) {
            $oldQty = $oldRefs[$idRef] ?? 0.0;
            $newQty = $newRefs[$idRef] ?? 0.0;
            $diff = round($newQty - $oldQty, 4);

            if ($diff > 0) {
                // Requiere consumir más de esta refacción. Validamos stock disponible.
                $stmtRefCheck->execute([$idRef]);
                $refRow = $stmtRefCheck->fetch();
                if (!$refRow) {
                    $pdo->rollBack();
                    errorResponse("La refacción con ID {$idRef} no existe.", 404);
                }
                $currentStock = (float)$refRow['stock_actual'];
                if ($diff > $currentStock) {
                    $pdo->rollBack();
                    errorResponse(
                        "Stock insuficiente para \"{$refRow['nombre']}\". " .
                        "Requerido adicional: {$diff} {$refRow['unidad_medida']} · Disponible: {$currentStock} {$refRow['unidad_medida']}.",
                        422,
                        'Stock insuficiente'
                    );
                }
            }
            $diffs[$idRef] = $diff;
        }
    }

    // ──────────────────────────────────────────────────────────
    // 2. ACTUALIZACIÓN DEL SERVICIO MECÁNICO
    // ──────────────────────────────────────────────────────────
    // Calcular costos
    $costoMano = (float)($data['costo_mano_obra'] ?? 0);
    $costoRef = 0.0;
    if ($hasRefaccionesKey) {
        if (is_array($data['refacciones'])) {
            foreach ($newRefs as $idRef => $totalCantidad) {
                $precioUnitario = 0.0;
                foreach ($data['refacciones'] as $ref) {
                    if ((int)$ref['id_refaccion'] === $idRef) {
                        $precioUnitario = (float)($ref['precio_unitario'] ?? $ref['costo_unitario'] ?? 0);
                        break;
                    }
                }
                $costoRef += $totalCantidad * $precioUnitario;
            }
        }
    } else {
        $costoRef = (float)($oldSvc['costo_refacciones'] ?? 0);
    }
    $costoTotal = (float)($data['costo_total'] ?? ($costoMano + $costoRef));

    $horasTrabajo = null;
    $kilometraje = null;
    $proximoServicioHoras = null;
    $proximoServicioKm = null;

    if ($tipoControl === 'horas' || $tipoControl === 'mixto') {
        $horasTrabajo = isset($data['horas_trabajo']) && $data['horas_trabajo'] !== '' ? (float)$data['horas_trabajo'] : null;
        $proximoServicioHoras = isset($data['proximo_servicio_horas']) && $data['proximo_servicio_horas'] !== '' ? (float)$data['proximo_servicio_horas'] : null;
    }
    if ($tipoControl === 'kilometraje' || $tipoControl === 'mixto') {
        $kilometraje = isset($data['kilometraje']) && $data['kilometraje'] !== '' ? (int)$data['kilometraje'] : null;
        $proximoServicioKm = isset($data['proximo_servicio_km']) && $data['proximo_servicio_km'] !== '' ? (int)$data['proximo_servicio_km'] : null;
    }
    
    // Para unidades por tiempo/dias
    $lecturaControl = null;
    if (isset($data['lectura_control']) && $data['lectura_control'] !== '') {
        $lecturaControl = $data['lectura_control'];
    }

    $idUsuario = null;
    if (isset($data['id_usuario'])) {
        $idUsuario = (int)$data['id_usuario'];
        $stmtResp = $pdo->prepare("SELECT id_centro FROM usuarios WHERE id_usuario = ? LIMIT 1");
        $stmtResp->execute([$idUsuario]);
        $respRow = $stmtResp->fetch();
        
        if (!$respRow) {
            errorResponse("El usuario responsable seleccionado no existe.", 404);
        }
        
        if ($user['rol'] !== 'administrador_sistema' && (int)$respRow['id_centro'] !== $id_centro) {
            if ($idUsuario !== (int)$user['id_usuario']) {
                errorResponse("No tienes permiso para asignar a un usuario de otro centro como responsable.", 403);
            }
        }
    }

    $stmtUpdateSvc = $pdo->prepare("UPDATE servicios_mecanicos SET
        id_unidad = :id_unidad,
        id_usuario = COALESCE(:id_usuario, id_usuario),
        fecha_servicio = :fecha_servicio,
        concepto = :concepto,
        tipo_mantenimiento = :tipo_mantenimiento,
        horas_trabajo = :horas_trabajo,
        kilometraje = :kilometraje,
        lectura_control = :lectura_control,
        observaciones = :observaciones,
        costo_mano_obra = :costo_mano_obra,
        costo_refacciones = :costo_refacciones,
        costo_total = :costo_total,
        proximo_servicio_horas = :proximo_servicio_horas,
        proximo_servicio_km = :proximo_servicio_km,
        proximo_servicio_fecha = :proximo_servicio_fecha
        WHERE id_servicio = :id_servicio AND id_centro = :id_centro");

    $stmtUpdateSvc->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $idUsuario,
        ':fecha_servicio' => $data['fecha_servicio'],
        ':concepto' => $data['concepto'],
        ':tipo_mantenimiento' => $tipo,
        ':horas_trabajo' => $horasTrabajo,
        ':kilometraje' => $kilometraje,
        ':lectura_control' => $lecturaControl,
        ':observaciones' => normalizeEmptyToNull($data['observaciones'] ?? null),
        ':costo_mano_obra' => $costoMano,
        ':costo_refacciones' => $costoRef,
        ':costo_total' => $costoTotal,
        ':proximo_servicio_horas' => $proximoServicioHoras,
        ':proximo_servicio_km' => $proximoServicioKm,
        ':proximo_servicio_fecha' => normalizeEmptyToNull($data['proximo_servicio_fecha'] ?? null),
        ':id_servicio' => $idServicio,
        ':id_centro' => (int)$oldSvc['id_centro']
    ]);

    // Compare and log EDICION_MANTENIMIENTO
    $maintChanges = [];
    if ($oldSvc['concepto'] !== $data['concepto']) {
        $maintChanges[] = "Concepto:\n" . $oldSvc['concepto'] . " → " . $data['concepto'];
    }
    if ($oldSvc['fecha_servicio'] !== $data['fecha_servicio']) {
        $maintChanges[] = "Fecha:\n" . $oldSvc['fecha_servicio'] . " → " . $data['fecha_servicio'];
    }
    if ($oldSvc['tipo_mantenimiento'] !== $tipo) {
        $maintChanges[] = "Tipo:\n" . ucfirst($oldSvc['tipo_mantenimiento']) . " → " . ucfirst($tipo);
    }
    if ($oldSvc['horas_trabajo'] != $horasTrabajo) {
        $maintChanges[] = "Horas:\n" . ($oldSvc['horas_trabajo'] ?? 'Ninguna') . " → " . ($horasTrabajo ?? 'Ninguna');
    }
    if ($oldSvc['kilometraje'] != $kilometraje) {
        $maintChanges[] = "Kilómetros:\n" . ($oldSvc['kilometraje'] ?? 'Ninguno') . " → " . ($kilometraje ?? 'Ninguno');
    }
    $newObs = normalizeEmptyToNull($data['observaciones'] ?? null);
    if ($oldSvc['observaciones'] !== $newObs) {
        $maintChanges[] = "Observaciones modificadas.";
    }
    if ($idUsuario !== null && (int)$oldSvc['id_usuario'] !== $idUsuario) {
        $stmtUser = $pdo->prepare("SELECT nombre FROM usuarios WHERE id_usuario = ?");
        $stmtUser->execute([$oldSvc['id_usuario']]);
        $oldName = $stmtUser->fetchColumn() ?: 'Desconocido';
        
        $stmtUser->execute([$idUsuario]);
        $newName = $stmtUser->fetchColumn() ?: 'Desconocido';
        
        $maintChanges[] = "Responsable:\n" . $oldName . " → " . $newName;
    }
    
    if (count($maintChanges) > 0) {
        $stmtUnitInfo = $pdo->prepare("SELECT nombre_unidad, numero_economico, placas FROM unidades WHERE id_unidad = ? LIMIT 1");
        $stmtUnitInfo->execute([$idUnidad]);
        $uInfo = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);
        
        $stmtResp = $pdo->prepare("SELECT nombre FROM usuarios WHERE id_usuario = ?");
        $stmtResp->execute([$idUsuario ?? $oldSvc['id_usuario']]);
        $respName = $stmtResp->fetchColumn() ?: 'Desconocido';

        $stmtMaintAudit = $pdo->prepare("INSERT INTO movimientos_mantenimientos 
            (id_mantenimiento, id_centro, id_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_unidad, numero_economico, placas, tipo_mantenimiento, responsable, costo_total, concepto)
            VALUES (:id_mantenimiento, :id_centro, :id_usuario, :id_unidad, 'ajuste', 'EDICION_MANTENIMIENTO', :motivo, :observaciones, :nombre_unidad, :numero_economico, :placas, :tipo_mantenimiento, :responsable, :costo_total, :concepto)");
        $stmtMaintAudit->execute([
            ':id_mantenimiento' => $idServicio,
            ':id_centro' => (int)$oldSvc['id_centro'],
            ':id_usuario' => $user['id_usuario'],
            ':id_unidad' => $idUnidad,
            ':motivo' => "Edición de mantenimiento: " . $data['concepto'],
            ':observaciones' => implode("\n\n", $maintChanges),
            ':nombre_unidad' => $uInfo ? $uInfo['nombre_unidad'] : null,
            ':numero_economico' => $uInfo ? $uInfo['numero_economico'] : null,
            ':placas' => $uInfo ? $uInfo['placas'] : null,
            ':tipo_mantenimiento' => $tipo,
            ':responsable' => $respName,
            ':costo_total' => $costoTotal,
            ':concepto' => $data['concepto']
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // 2.1 INCONSISTENCIAS DE CAMBIO DE UNIDAD EN LEDGER (MOVIMIENTOS)
    // ──────────────────────────────────────────────────────────
    if ($oldUnitId !== $idUnidad) {
        $stmtUpdateMovs = $pdo->prepare("UPDATE movimientos_refacciones SET id_unidad = ? WHERE id_unidad = ? AND id_centro = ? AND (motivo LIKE ? OR motivo LIKE ? OR motivo LIKE ?)");
        $stmtUpdateMovs->execute([
            $idUnidad,
            $oldUnitId,
            (int)$oldSvc['id_centro'],
            "%servicio mecánico #$idServicio%",
            "%servicio #$idServicio%",
            "%mantenimiento #$idServicio%"
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // 3. PROCESAR MOVIMIENTOS E INVENTARIO (CON DISPARADORES DE STOCK) - SOLO SI EXISTE EL CAMPO "refacciones"
    // ──────────────────────────────────────────────────────────
    if ($hasRefaccionesKey) {
        $insertMov = $pdo->prepare("INSERT INTO movimientos_refacciones 
            (id_refaccion, id_usuario, id_unidad, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, observaciones, stock_antes, stock_despues, tipo_trazabilidad, origen, id_servicio, modulo, id_centro)
            VALUES (:id_refaccion, :id_usuario, :id_unidad, :tipo_movimiento, :cantidad, :unidad_original, :cantidad_original, :motivo, :observaciones, :stock_antes, :stock_despues, :tipo_trazabilidad, 'Edición', :id_servicio, 'servicios', :id_centro)");

        $insertSvcRef = $pdo->prepare("INSERT INTO servicio_refacciones (id_servicio, id_refaccion, cantidad_usada, unidad_original, cantidad_original, precio_unitario, subtotal, observaciones)
            VALUES (:id_servicio, :id_refaccion, :cantidad_usada, :unidad_original, :cantidad_original, :precio_unitario, :subtotal, :observaciones)");

        $updateSvcRef = $pdo->prepare("UPDATE servicio_refacciones SET 
            cantidad_usada = :cantidad_usada, 
            unidad_original = :unidad_original,
            cantidad_original = :cantidad_original,
            precio_unitario = :precio_unitario, 
            subtotal = :subtotal, 
            observaciones = :observaciones
            WHERE id_servicio = :id_servicio AND id_refaccion = :id_refaccion");

        $deleteSvcRef = $pdo->prepare("DELETE FROM servicio_refacciones WHERE id_servicio = ? AND id_refaccion = ?");
        $stmtStockLock = $pdo->prepare("SELECT stock_actual, unidad_medida FROM refacciones WHERE id_refaccion = ? FOR UPDATE");
        
        $stmtMaintRefAudit = $pdo->prepare("INSERT INTO movimientos_mantenimientos 
            (id_mantenimiento, id_centro, id_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, tipo_mantenimiento, responsable, costo_total, concepto)
            VALUES (:id_mantenimiento, :id_centro, :id_usuario, :id_unidad, 'refacciones', :tipo_trazabilidad, :motivo, :observaciones, :tipo_mantenimiento, :responsable, :costo_total, :concepto)");
        $stmtRefName = $pdo->prepare("SELECT nombre FROM refacciones WHERE id_refaccion = ? LIMIT 1");
        $stmtOldOrigUnit = $pdo->prepare("SELECT unidad_original FROM servicio_refacciones WHERE id_servicio = ? AND id_refaccion = ? LIMIT 1");

        foreach ($allRefIds as $idRef) {
            $oldQty = $oldRefs[$idRef] ?? 0.0;
            $newQty = $newRefs[$idRef] ?? 0.0;
            $diff = $diffs[$idRef];

            // Obtener datos unitarios y observaciones de la petición para esta refacción
            $precioUnitario = 0.0;
            $obsRef = null;
            $pRef = $processedNewRefs[$idRef] ?? null;

            if ($pRef !== null) {
                $precioUnitario = $pRef['precio_unitario'];
                $obsRef = $pRef['observaciones'];
            }
            $subtotal = $newQty * $precioUnitario;

            if ($diff !== 0) {
                $stmtStockLock->execute([$idRef]);
                $rowStock = $stmtStockLock->fetch();
                $stockAntes = (float)$rowStock['stock_actual'];
                $uni = normalizeUnit($rowStock['unidad_medida'] ?? 'pz');

                // Si la parte es nueva en el servicio, o si se modifica la cantidad:
                $movUnit = $uni;
                $factor = 1.0;
                if ($pRef !== null) {
                    $movUnit = $pRef['unidad_original'];
                    $factor = $pRef['factor'];
                } elseif ($diff < 0) {
                    // Refacción removida del servicio: la devolución se registra en la
                    // unidad original del consumo (no en la unidad base) para conservar
                    // la trazabilidad tal como el usuario la registró.
                    $stmtOldOrigUnit->execute([$idServicio, $idRef]);
                    $oldOrigUnit = $stmtOldOrigUnit->fetchColumn();
                    if (!empty($oldOrigUnit)) {
                        $movUnit = $oldOrigUnit;
                        $factor = getUnitConversionFactor($movUnit, $uni);
                    }
                }
                $diffOriginal = abs($diff) / $factor;

                if ($diff > 0) {
                    // Consume adicional
                    $stockDespues = $stockAntes - $diff;
                    $insertMov->execute([
                        ':id_refaccion' => $idRef,
                        ':id_usuario' => $user['id_usuario'],
                        ':id_unidad' => $idUnidad,
                        ':tipo_movimiento' => 'salida',
                        ':cantidad' => $diff,
                        ':unidad_original' => $movUnit,
                        ':cantidad_original' => $diffOriginal,
                        ':motivo' => "Consumo adicional por edición de mantenimiento #{$idServicio}",
                        ':observaciones' => $obsRef,
                        ':stock_antes' => $stockAntes,
                        ':stock_despues' => $stockDespues,
                        ':tipo_trazabilidad' => 'USO_EN_MANTENIMIENTO',
                        ':id_servicio' => $idServicio,
                        ':id_centro' => (int)$oldSvc['id_centro']
                    ]);
                } elseif ($diff < 0) {
                    // Devuelve al almacén
                    $qtyDev = abs($diff);
                    $stockDespues = $stockAntes + $qtyDev;
                    $insertMov->execute([
                        ':id_refaccion' => $idRef,
                        ':id_usuario' => $user['id_usuario'],
                        ':id_unidad' => $idUnidad,
                        ':tipo_movimiento' => 'entrada',
                        ':cantidad' => $qtyDev,
                        ':unidad_original' => $movUnit,
                        ':cantidad_original' => $diffOriginal,
                        ':motivo' => "Devolución por edición de mantenimiento #{$idServicio}",
                        ':observaciones' => $obsRef,
                        ':stock_antes' => $stockAntes,
                        ':stock_despues' => $stockDespues,
                        ':tipo_trazabilidad' => 'DEVOLUCION_MANTENIMIENTO',
                        ':id_servicio' => $idServicio,
                        ':id_centro' => (int)$oldSvc['id_centro']
                    ]);
                }
            }

            // Actualizar la tabla pivote de servicio_refacciones
            // Comparaciones en coma flotante (valores son decimales); `==` evita que
            // 0.0 nunca coincida con 0 y rompa los casos de alta/baja de una refacción.
            if ((float)$oldQty <= 0 && (float)$newQty > 0) {
                // Añadir nueva refacción al servicio
                $insertSvcRef->execute([
                    ':id_servicio' => $idServicio,
                    ':id_refaccion' => $idRef,
                    ':cantidad_usada' => $newQty,
                    ':unidad_original' => $pRef['unidad_original'],
                    ':cantidad_original' => $pRef['cantidad_original'],
                    ':precio_unitario' => $precioUnitario,
                    ':subtotal' => $subtotal,
                    ':observaciones' => $obsRef
                ]);

                $stmtRefName->execute([$idRef]);
                $refNombre = $stmtRefName->fetchColumn() ?: "Refacción #{$idRef}";
                $stmtMaintRefAudit->execute([
                    ':id_mantenimiento' => $idServicio,
                    ':id_centro' => (int)$oldSvc['id_centro'],
                    ':id_usuario' => $user['id_usuario'],
                    ':id_unidad' => $idUnidad,
                    ':tipo_trazabilidad' => 'REFACCIONES_AGREGADAS',
                    ':motivo' => "Refacción agregada: +{$pRef['cantidad_original']} {$pRef['unidad_original']} ({$refNombre})",
                    ':observaciones' => "Refacción ID: {$idRef}\nCantidad agregada: {$pRef['cantidad_original']} {$pRef['unidad_original']}\nCantidad base: {$newQty} {$uni}",
                    ':tipo_mantenimiento' => $tipo,
                    ':responsable' => $user['nombre'] ?? $user['usuario'] ?? 'Sistema',
                    ':costo_total' => $costoTotal,
                    ':concepto' => $data['concepto']
                ]);
            } elseif ((float)$oldQty > 0 && (float)$newQty > 0) {
                // Actualizar refacción existente en el servicio
                $updateSvcRef->execute([
                    ':id_servicio' => $idServicio,
                    ':id_refaccion' => $idRef,
                    ':cantidad_usada' => $newQty,
                    ':unidad_original' => $pRef['unidad_original'],
                    ':cantidad_original' => $pRef['cantidad_original'],
                    ':precio_unitario' => $precioUnitario,
                    ':subtotal' => $subtotal,
                    ':observaciones' => $obsRef
                ]);

                if ($diff !== 0) {
                    $stmtRefName->execute([$idRef]);
                    $refNombre = $stmtRefName->fetchColumn() ?: "Refacción #{$idRef}";
                    // Obtener unidades anteriores de la base de datos
                    $stmtOldSvcRow = $pdo->prepare("SELECT unidad_original, cantidad_original FROM servicio_refacciones WHERE id_servicio = ? AND id_refaccion = ?");
                    $stmtOldSvcRow->execute([$idServicio, $idRef]);
                    $oldSvcRow = $stmtOldSvcRow->fetch();
                    $oldUnitOrig = $oldSvcRow['unidad_original'] ?? $uni;
                    $oldQtyOrig = (float)($oldSvcRow['cantidad_original'] ?? $oldQty);

                    $diffStr = $diff > 0 ? "+{$diff}" : (string)$diff;
                    $obsText = "Anterior: {$oldQtyOrig} {$oldUnitOrig} ({$oldQty} {$uni})\nNuevo: {$pRef['cantidad_original']} {$pRef['unidad_original']} ({$newQty} {$uni})\nDiferencia base: {$diffStr} {$uni}";
                    
                    $stmtMaintRefAudit->execute([
                        ':id_mantenimiento' => $idServicio,
                        ':id_centro' => (int)$oldSvc['id_centro'],
                        ':id_usuario' => $user['id_usuario'],
                        ':id_unidad' => $idUnidad,
                        ':tipo_trazabilidad' => 'REFACCIONES_MODIFICADAS',
                        ':motivo' => "Refacción modificada: {$refNombre}",
                        ':observaciones' => $obsText,
                        ':tipo_mantenimiento' => $tipo,
                        ':responsable' => $user['nombre'] ?? $user['usuario'] ?? 'Sistema',
                        ':costo_total' => $costoTotal,
                        ':concepto' => $data['concepto']
                    ]);
                }
            } elseif ((float)$oldQty > 0 && (float)$newQty <= 0) {
                // Remover refacción del servicio por completo
                $deleteSvcRef->execute([$idServicio, $idRef]);

                $stmtRefName->execute([$idRef]);
                $refNombre = $stmtRefName->fetchColumn() ?: "Refacción #{$idRef}";
                $stmtMaintRefAudit->execute([
                    ':id_mantenimiento' => $idServicio,
                    ':id_centro' => (int)$oldSvc['id_centro'],
                    ':id_usuario' => $user['id_usuario'],
                    ':id_unidad' => $idUnidad,
                    ':tipo_trazabilidad' => 'REFACCIONES_ELIMINADAS',
                    ':motivo' => "Refacción eliminada: -{$oldQty} {$refNombre}",
                    ':observaciones' => "Refacción ID: {$idRef}\nCantidad devuelta al almacén: {$oldQty}",
                    ':tipo_mantenimiento' => $tipo,
                    ':responsable' => $user['nombre'] ?? $user['usuario'] ?? 'Sistema',
                    ':costo_total' => $costoTotal,
                    ':concepto' => $data['concepto']
                ]);
            }
        }
    }

    // ──────────────────────────────────────────────────────────
    // 3.1 SINCRONIZACIÓN DE EMPLEADOS ASIGNADOS AL MANTENIMIENTO
    // ──────────────────────────────────────────────────────────
    if (array_key_exists('empleados', $data)) {
        $stmtDelEmp = $pdo->prepare("DELETE FROM servicio_empleados WHERE id_servicio = ?");
        $stmtDelEmp->execute([$idServicio]);

        if (is_array($data['empleados']) && !empty($data['empleados'])) {
            $empAcumulados = [];
            $checkEmp = $pdo->prepare("SELECT id_empleado, nombre, id_centro FROM empleados WHERE id_empleado = ? LIMIT 1");
            $stmtInsEmp = $pdo->prepare("INSERT INTO servicio_empleados (id_servicio, id_empleado, observaciones, id_centro) VALUES (:id_servicio, :id_empleado, :observaciones, :id_centro)");
            $idCentroSvc = (int)$oldSvc['id_centro'];

            foreach ($data['empleados'] as $emp) {
                $idEmp = is_array($emp) ? (int)($emp['id_empleado'] ?? 0) : (int)$emp;
                if ($idEmp <= 0) continue;
                if (isset($empAcumulados[$idEmp])) continue;

                $checkEmp->execute([$idEmp]);
                $empRow = $checkEmp->fetch();
                if (!$empRow) {
                    $pdo->rollBack();
                    errorResponse("El empleado con ID {$idEmp} no existe.", 442);
                }
                if ($user['rol'] !== 'administrador_sistema' && (int)$empRow['id_centro'] !== $idCentroSvc) {
                    $pdo->rollBack();
                    errorResponse("El empleado \"{$empRow['nombre']}\" pertenece a otro centro operativo.", 403);
                }

                $obsEmp = is_array($emp) ? normalizeEmptyToNull($emp['observaciones'] ?? null) : null;
                $stmtInsEmp->execute([
                    ':id_servicio' => $idServicio,
                    ':id_empleado' => $idEmp,
                    ':observaciones' => $obsEmp,
                    ':id_centro' => $idCentroSvc
                ]);
                $empAcumulados[$idEmp] = true;
            }
        }
    }

    // ──────────────────────────────────────────────────────────
    // 5. SINCRONIZACIÓN DE HORAS/ALERTAS Y COMMIT
    // ──────────────────────────────────────────────────────────
    if ($horasTrabajo !== null) {
        sincronizarHorasActualesUnidad($pdo, $idUnidad, $horasTrabajo);
    }

    // Recalcular alertas preventivas considerando cambios de unidad
    if ($tipo === 'preventivo' || $oldTipoMantenimiento === 'preventivo') {
        resolverAlertasTrasServicio($pdo, $idUnidad);
        generarAlertasMantenimientoPreventivo($pdo, $idUnidad);
        if ($oldUnitId !== $idUnidad) {
            generarAlertasMantenimientoPreventivo($pdo, $oldUnitId);
        }
    }

    // Registrar log de auditoría del servicio actualizado en movimientos_unidades
    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, id_servicio, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_unidad, :id_usuario, :id_servicio, 'mantenimiento_ajuste', 'SERVICIO_MECANICO_ACTUALIZADO', :motivo, :observaciones, :id_centro)");
    $stmtAudit->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $user['id_usuario'],
        ':id_servicio' => $idServicio,
        ':motivo' => "Mantenimiento actualizado: " . $data['concepto'],
        ':observaciones' => "Concepto: " . $data['concepto'] . "\nCosto Mano de Obra: $" . $costoMano . "\nCosto Refacciones: $" . $costoRef . "\nCosto Total: $" . $costoTotal,
        ':id_centro' => (int)$oldSvc['id_centro']
    ]);

    if ($oldUnitId !== $idUnidad) {
        $stmtAuditOld = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, id_servicio, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
            VALUES (:id_unidad, :id_usuario, :id_servicio, 'mantenimiento_baja', 'SERVICIO_MECANICO_ELIMINADO', :motivo, :id_centro)");
        $stmtAuditOld->execute([
            ':id_unidad' => $oldUnitId,
            ':id_usuario' => $user['id_usuario'],
            ':id_servicio' => $idServicio,
            ':motivo' => "Mantenimiento movido a otra unidad (ID nuevo: $idUnidad): " . $data['concepto'],
            ':id_centro' => (int)$oldSvc['id_centro']
        ]);
    }

    $pdo->commit();

    // Actualizar las alertas de stock bajo y unidades al instante
    try {
        $refsToUpdate = [];
        if (isset($oldRefs)) {
            $refsToUpdate = array_merge($refsToUpdate, array_keys($oldRefs));
        }
        if (isset($newRefs)) {
            $refsToUpdate = array_merge($refsToUpdate, array_keys($newRefs));
        }
        $refsToUpdate = array_unique($refsToUpdate);
        if (!empty($refsToUpdate)) {
            foreach ($refsToUpdate as $rId) {
                resolverAlertasStockBajo($pdo, (int)$rId);
                generarAlertasStockBajo($pdo, (int)$rId);
            }
        }
        sincronizarAlertasUnidades($pdo);
        generarAlertasMantenimientoPreventivo($pdo, $idUnidad);
    } catch (\Throwable $alertErr) {
        error_log("Error al procesar alertas tras editar servicio mecánico: " . $alertErr->getMessage());
    }

    successResponse('Servicio mecánico actualizado correctamente.');

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error SQL en servicios_mecanicos/editar.php: " . $e->getMessage());
    errorResponse('Error al actualizar el servicio mecánico.', 500);
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse($e->getMessage(), 422, 'Error al actualizar servicio mecánico');
}

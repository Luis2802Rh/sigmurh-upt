<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$data = getJsonInput();
requireFields($data, ['id_unidad', 'fecha_servicio', 'concepto']);
$idUnidad = requirePositiveInt($data['id_unidad'], 'id_unidad');
$fechaServicio = optionalValidDate($data['fecha_servicio'], 'fecha_servicio');
$proximoServicioFecha = optionalValidDate($data['proximo_servicio_fecha'] ?? null, 'proximo_servicio_fecha');
$conceptoServicio = trim((string)$data['concepto']);
// El id_centro se obtiene únicamente de la sesión autenticada.
$id_centro = requireCentroContext($user, $data);

$tipo = $data['tipo_mantenimiento'] ?? 'preventivo';
allowedValue($tipo, ['preventivo', 'correctivo', 'predictivo'], 'tipo_mantenimiento');

try {
    $pdo = Database::getConnection();
    
    // Fetch unit to check tipo_control y VERIFICAR pertenencia al centro autorizado
    $stmtUnidad = $pdo->prepare("SELECT tipo_control, id_centro, estado FROM unidades WHERE id_unidad = ? LIMIT 1");
    $stmtUnidad->execute([$idUnidad]);
    $unidad = $stmtUnidad->fetch();
    if (!$unidad) {
        errorResponse('La unidad no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && (int)$unidad['id_centro'] !== $id_centro) {
        errorResponse('No tienes permiso para registrar mantenimiento de una unidad de otro centro operativo.', 403);
    }
    $tipoControl = $unidad['tipo_control']; // 'horas', 'kilometraje', 'tiempo', 'mixto'

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("INSERT INTO servicios_mecanicos
        (id_unidad, id_usuario, fecha_servicio, concepto, tipo_mantenimiento, horas_trabajo, kilometraje, lectura_control, observaciones, costo_mano_obra, costo_refacciones, costo_total, proximo_servicio_horas, proximo_servicio_km, proximo_servicio_fecha, id_centro)
        VALUES
        (:id_unidad, :id_usuario, :fecha_servicio, :concepto, :tipo_mantenimiento, :horas_trabajo, :kilometraje, :lectura_control, :observaciones, :costo_mano_obra, :costo_refacciones, :costo_total, :proximo_servicio_horas, :proximo_servicio_km, :proximo_servicio_fecha, :id_centro)");

    $costoMano = optionalNonNegativeNumber($data['costo_mano_obra'] ?? null, 'costo_mano_obra', 0.0);
    $costoRef = optionalNonNegativeNumber($data['costo_refacciones'] ?? null, 'costo_refacciones', 0.0);
    $costoTotal = optionalNonNegativeNumber($data['costo_total'] ?? null, 'costo_total', $costoMano + $costoRef);

    // Filter values based on tipo_control to prevent corruption of readings
    $horasTrabajo = null;
    $kilometraje = null;
    $lecturaControl = null;
    $proximoServicioHoras = null;
    $proximoServicioKm = null;

    if ($tipoControl === 'horas' || $tipoControl === 'mixto') {
        $horasTrabajo = (isset($data['horas_trabajo']) && trim((string)$data['horas_trabajo']) !== '')
            ? requireNonNegativeNumber($data['horas_trabajo'], 'horas_trabajo')
            : null;
        $proximoServicioHoras = (isset($data['proximo_servicio_horas']) && trim((string)$data['proximo_servicio_horas']) !== '')
            ? requireNonNegativeNumber($data['proximo_servicio_horas'], 'proximo_servicio_horas')
            : null;
    }
    if ($tipoControl === 'kilometraje' || $tipoControl === 'mixto') {
        $kilometraje = (isset($data['kilometraje']) && trim((string)$data['kilometraje']) !== '')
            ? (int)requireNonNegativeNumber($data['kilometraje'], 'kilometraje')
            : null;
        $proximoServicioKm = (isset($data['proximo_servicio_km']) && trim((string)$data['proximo_servicio_km']) !== '')
            ? (int)requireNonNegativeNumber($data['proximo_servicio_km'], 'proximo_servicio_km')
            : null;
    }
    
    // For anything else (dias, meses, mixto textual, etc.)
    if (isset($data['lectura_control']) && $data['lectura_control'] !== '') {
        $lecturaControl = $data['lectura_control'];
    }

    $id_responsable = $user['id_usuario'];
    if (!empty($data['id_usuario'])) {
        $id_responsable_req = (int)$data['id_usuario'];
        // Validar que el id_usuario responsable existe y pertenece al centro autorizado
        $stmtResp = $pdo->prepare("SELECT id_centro FROM usuarios WHERE id_usuario = ? LIMIT 1");
        $stmtResp->execute([$id_responsable_req]);
        $respRow = $stmtResp->fetch();
        
        if (!$respRow) {
            errorResponse("El usuario responsable seleccionado no existe.", 404);
        }
        
        // Si el que registra no es administrador_sistema y el usuario seleccionado es de otro centro, denegar (Regla 5)
        // El administrador_sistema puede seleccionarse a sí mismo o a cualquiera, y si alguien del centro se selecciona, está bien.
        // Pero el administrador_sistema también podría pertenecer a otro centro, así que si el usuario que registra es administrador_sistema, dejamos que pase.
        if ($user['rol'] !== 'administrador_sistema' && (int)$respRow['id_centro'] !== $id_centro) {
            // El usuario autenticado SÍ puede seleccionarse a sí mismo incluso si su centro no coincide?
            // "Si el usuario autenticado es administrador_sistema, debe poder actuar como responsable..."
            // Si NO es admin_sistema, validamos.
            if ($id_responsable_req !== (int)$user['id_usuario']) {
                errorResponse("No tienes permiso para asignar a un usuario de otro centro como responsable.", 403);
            }
        }
        $id_responsable = $id_responsable_req;
    }

    $stmt->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $id_responsable,
        ':fecha_servicio' => $fechaServicio,
        ':concepto' => $conceptoServicio,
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
        ':proximo_servicio_fecha' => $proximoServicioFecha,
        ':id_centro' => $id_centro,
    ]);

    $idServicio = (int)$pdo->lastInsertId();

    // ── Asignación de Múltiples Empleados ──
    if (!empty($data['empleados']) && is_array($data['empleados'])) {
        $empAcumulados = [];
        $checkEmp = $pdo->prepare("SELECT id_empleado, nombre, id_centro FROM empleados WHERE id_empleado = ? LIMIT 1");
        $stmtInsEmp = $pdo->prepare("INSERT INTO servicio_empleados (id_servicio, id_empleado, observaciones, id_centro) VALUES (:id_servicio, :id_empleado, :observaciones, :id_centro)");

        foreach ($data['empleados'] as $emp) {
            $idEmp = is_array($emp) ? (int)($emp['id_empleado'] ?? 0) : (int)$emp;
            if ($idEmp <= 0) continue;
            if (isset($empAcumulados[$idEmp])) continue; // Evitar duplicados dentro del mismo servicio

            $checkEmp->execute([$idEmp]);
            $empRow = $checkEmp->fetch();
            if (!$empRow) {
                $pdo->rollBack();
                errorResponse("El empleado con ID {$idEmp} no existe.", 442);
            }
            if ($user['rol'] !== 'administrador_sistema' && (int)$empRow['id_centro'] !== $id_centro) {
                $pdo->rollBack();
                errorResponse("El empleado \"{$empRow['nombre']}\" pertenece a otro centro operativo.", 403);
            }

            $obsEmp = is_array($emp) ? normalizeEmptyToNull($emp['observaciones'] ?? null) : null;
            $stmtInsEmp->execute([
                ':id_servicio' => $idServicio,
                ':id_empleado' => $idEmp,
                ':observaciones' => $obsEmp,
                ':id_centro' => $id_centro
            ]);
            $empAcumulados[$idEmp] = true;
        }
    }

    if (!empty($data['refacciones']) && is_array($data['refacciones'])) {

        // ── Validación backend: agrupar por id_refaccion y verificar stock total ──
        // Segunda línea de defensa contra el bypass por filas duplicadas.
        // El frontend ya lo filtra, pero el backend valida de forma independiente.
        $refAcumuladas = [];
        $refStocks = [];
        $processedRefs = [];

        $checkStock = $pdo->prepare(
            "SELECT id_refaccion, nombre, stock_actual, id_centro, unidad_medida FROM refacciones WHERE id_refaccion = ? LIMIT 1 FOR UPDATE"
        );

        foreach ($data['refacciones'] as $ref) {
            if (!isset($ref['id_refaccion'])) continue;
            $idRef = (int)$ref['id_refaccion'];
            
            $checkStock->execute([$idRef]);
            $refRow = $checkStock->fetch();
            if (!$refRow) {
                $pdo->rollBack();
                errorResponse("La refacción con ID {$idRef} no existe.", 404);
            }
            if ($user['rol'] !== 'administrador_sistema' && (int)$refRow['id_centro'] !== $id_centro) {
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
            // Validación de redondeo: rechaza consumos invisibles (0.00 en base)
            // y evita el doble descuento por clamps (p. ej. 0.005 kg -> 0.01 kg).
            $cantUsadaOriginal = (float)($ref['cantidad_usada'] ?? 1);
            $cantBase = convertirCantidadBaseValidada($cantUsadaOriginal, $movUnit, $baseUnit, $refRow['nombre']);

            $refAcumuladas[$idRef] = round(($refAcumuladas[$idRef] ?? 0.0) + $cantBase, 4);
            
            if (!isset($refStocks[$idRef])) {
                $refStocks[$idRef] = [
                    'stock' => (float)$refRow['stock_actual'],
                    'unidad' => $baseUnit,
                    'nombre' => $refRow['nombre']
                ];
            }

            $processedRefs[] = [
                'id_refaccion' => $idRef,
                'cantidad_original' => $cantUsadaOriginal,
                'unidad_original' => $movUnit,
                'cantidad_base' => $cantBase,
                'precio_unitario' => (float)($ref['precio_unitario'] ?? $ref['costo_unitario'] ?? 0),
                'observaciones' => normalizeEmptyToNull($ref['observaciones'] ?? null)
            ];
        }

        // Verificar stock total acumulado
        foreach ($refAcumuladas as $idRef => $totalCantidad) {
            $currentStock = $refStocks[$idRef]['stock'];
            if ($totalCantidad > $currentStock) {
                $pdo->rollBack();
                errorResponse(
                    "Stock insuficiente para \"{$refStocks[$idRef]['nombre']}\". " .
                    "Solicitado: {$totalCantidad} {$refStocks[$idRef]['unidad']} · Disponible: {$currentStock} {$refStocks[$idRef]['unidad']}.",
                    422,
                    'Stock insuficiente'
                );
            }
        }

        $insertRef = $pdo->prepare("INSERT INTO servicio_refacciones (id_servicio, id_refaccion, cantidad_usada, unidad_original, cantidad_original, precio_unitario, subtotal, observaciones)
            VALUES (:id_servicio, :id_refaccion, :cantidad_usada, :unidad_original, :cantidad_original, :precio_unitario, :subtotal, :observaciones)");
            
        $insertMov = $pdo->prepare("INSERT INTO movimientos_refacciones 
            (id_refaccion, id_usuario, id_unidad, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, observaciones, stock_antes, stock_despues, tipo_trazabilidad, origen, id_servicio, modulo, id_centro)
            VALUES (:id_refaccion, :id_usuario, :id_unidad, 'salida', :cantidad, :unidad_original, :cantidad_original, :motivo, :observaciones, :stock_antes, :stock_despues, 'USO_EN_MANTENIMIENTO', 'Mantenimiento', :id_servicio, 'servicios', :id_centro)");

        // Llevar registro de stock cambiante localmente en este bucle
        $runningStocks = [];
        foreach ($refStocks as $idRef => $info) {
            $runningStocks[$idRef] = $info['stock'];
        }

        // Múltiples consumos de la misma refacción se CONSOLIDAN en una sola fila
        // del pivote (una refacción = una línea por servicio). De lo contrario,
        // editar.php (UPDATE por id_refaccion) sobrescribiría todas las filas con el
        // total agregado y eliminar.php restituiría el stock más de una vez.
        $pivotRefs = [];

        foreach ($processedRefs as $pRef) {
            $idRef = $pRef['id_refaccion'];
            $cantBase = $pRef['cantidad_base'];
            $precioUnitario = $pRef['precio_unitario'];

            if (!isset($pivotRefs[$idRef])) {
                $pivotRefs[$idRef] = [
                    'id_refaccion' => $idRef,
                    'cantidad_base' => 0.0,
                    'subtotal' => 0.0,
                    'unidad_original' => $pRef['unidad_original'],
                    'factor' => getUnitConversionFactor($pRef['unidad_original'], $refStocks[$idRef]['unidad']),
                    'observaciones' => $pRef['observaciones'],
                ];
            }
            $pivotRefs[$idRef]['cantidad_base'] = round($pivotRefs[$idRef]['cantidad_base'] + $cantBase, 4);
            $pivotRefs[$idRef]['subtotal'] = round($pivotRefs[$idRef]['subtotal'] + ($cantBase * $precioUnitario), 2);

            $stockAntes = $runningStocks[$idRef];
            $stockDespues = $stockAntes - $cantBase;
            $runningStocks[$idRef] = $stockDespues;

            $insertMov->execute([
                ':id_refaccion' => $idRef,
                ':id_usuario'   => $user['id_usuario'],
                ':id_unidad'    => (int)$data['id_unidad'],
                ':cantidad'     => $cantBase,
                ':unidad_original' => $pRef['unidad_original'],
                ':cantidad_original' => $pRef['cantidad_original'],
                ':motivo'       => 'Uso en servicio mecánico #' . $idServicio . ' (Unidad: ' . $refStocks[$idRef]['unidad'] . ')',
                ':observaciones' => $pRef['observaciones'],
                ':stock_antes'  => $stockAntes,
                ':stock_despues' => $stockDespues,
                ':id_servicio'  => $idServicio,
                ':id_centro'    => $id_centro
            ]);
        }

        foreach ($pivotRefs as $pRef) {
            $cantBase = $pRef['cantidad_base'];
            $precioUnitario = $cantBase > 0 ? round($pRef['subtotal'] / $cantBase, 4) : 0.0;
            $cantOriginal = round($cantBase / $pRef['factor'], 4);

            $insertRef->execute([
                ':id_servicio'    => $idServicio,
                ':id_refaccion'   => $pRef['id_refaccion'],
                ':cantidad_usada' => $cantBase,
                ':unidad_original' => $pRef['unidad_original'],
                ':cantidad_original' => $cantOriginal,
                ':precio_unitario' => $precioUnitario,
                ':subtotal'       => $pRef['subtotal'],
                ':observaciones'  => $pRef['observaciones'],
            ]);
        }
    }

    if ($horasTrabajo !== null) {
        if ((float)$horasTrabajo < 0) {
            $pdo->rollBack();
            errorResponse('Las horas de trabajo no pueden ser negativas.', 422);
        }
        sincronizarHorasActualesUnidad($pdo, $idUnidad, $horasTrabajo);
    }

    $oldEstadoUnidad = $unidad['estado'] ?? 'activa';
    if ($tipo === 'correctivo' || $tipo === 'predictivo') {
        if ($oldEstadoUnidad !== 'en_mantenimiento') {
            $stmtUpdEstado = $pdo->prepare("UPDATE unidades SET estado = 'en_mantenimiento' WHERE id_unidad = ? AND id_centro = ?");
            $stmtUpdEstado->execute([$idUnidad, $id_centro]);

            $stmtStateLog = $pdo->prepare("INSERT INTO movimientos_unidades 
                (id_unidad, id_usuario, id_servicio, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_unidad, :id_usuario, :id_servicio, 'estado', 'CAMBIO_ESTADO_UNIDAD', :motivo, :observaciones, :id_centro)");
            $stmtStateLog->execute([
                ':id_unidad' => $idUnidad,
                ':id_usuario' => $user['id_usuario'],
                ':id_servicio' => $idServicio,
                ':motivo' => "Cambio automático de estado a: en_mantenimiento por servicio " . $tipo,
                ':observaciones' => "Servicio registrado: " . $data['concepto'],
                ':id_centro' => $id_centro
            ]);
        }
    } elseif ($tipo === 'preventivo') {
        if ($oldEstadoUnidad === 'en_mantenimiento') {
            $stmtUpdEstado = $pdo->prepare("UPDATE unidades SET estado = 'activa' WHERE id_unidad = ? AND id_centro = ?");
            $stmtUpdEstado->execute([$idUnidad, $id_centro]);

            $stmtStateLog = $pdo->prepare("INSERT INTO movimientos_unidades 
                (id_unidad, id_usuario, id_servicio, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
                VALUES (:id_unidad, :id_usuario, :id_servicio, 'estado', 'CAMBIO_ESTADO_UNIDAD', :motivo, :observaciones, :id_centro)");
            $stmtStateLog->execute([
                ':id_unidad' => $idUnidad,
                ':id_usuario' => $user['id_usuario'],
                ':id_servicio' => $idServicio,
                ':motivo' => "Restauración automática de estado a: activa por mantenimiento preventivo",
                ':observaciones' => "Servicio preventivo concluido: " . $data['concepto'],
                ':id_centro' => $id_centro
            ]);
        }
        resolverAlertasTrasServicio($pdo, $idUnidad);
    }

    // Registrar log de auditoría del servicio en movimientos_unidades
    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, id_servicio, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_unidad, :id_usuario, :id_servicio, 'mantenimiento_alta', 'SERVICIO_MECANICO_REGISTRADO', :motivo, :observaciones, :id_centro)");
    $stmtAudit->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $user['id_usuario'],
        ':id_servicio' => $idServicio,
        ':motivo' => "Mantenimiento " . ($tipo === 'preventivo' ? 'preventivo' : ($tipo === 'predictivo' ? 'predictivo' : 'correctivo')) . " registrado: " . $data['concepto'],
        ':observaciones' => "Concepto: " . $data['concepto'] . "\nCosto Mano de Obra: $" . $costoMano . "\nCosto Refacciones: $" . $costoRef . "\nCosto Total: $" . $costoTotal,
        ':id_centro' => $id_centro
    ]);

    // Registrar log de auditoría del servicio en movimientos_mantenimientos
    $stmtMaintAudit = $pdo->prepare("INSERT INTO movimientos_mantenimientos 
        (id_mantenimiento, id_centro, id_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, tipo_mantenimiento, responsable, costo_total, concepto)
        VALUES (:id_mantenimiento, :id_centro, :id_usuario, :id_unidad, 'alta', 'ALTA_MANTENIMIENTO', :motivo, :observaciones, :tipo_mantenimiento, :responsable, :costo_total, :concepto)");
    $stmtMaintAudit->execute([
        ':id_mantenimiento' => $idServicio,
        ':id_centro' => $id_centro,
        ':id_usuario' => $user['id_usuario'],
        ':id_unidad' => $idUnidad,
        ':motivo' => "Mantenimiento registrado: " . $data['concepto'],
        ':observaciones' => "Concepto: " . $data['concepto'] . "\nCosto Mano de Obra: $" . $costoMano . "\nCosto Refacciones: $" . $costoRef . "\nCosto Total: $" . $costoTotal . "\nObservaciones iniciales: " . ($data['observaciones'] ?? 'Ninguna'),
        ':tipo_mantenimiento' => $tipo,
        ':responsable' => $user['nombre'] ?? $user['usuario'] ?? 'Sistema',
        ':costo_total' => $costoTotal,
        ':concepto' => $data['concepto']
    ]);

    $pdo->commit();

    // Registrar evento operativo en MongoDB Atlas (post-commit)
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => (int)$id_centro,
            'categoria'       => 'mantenimiento',
            'tipo_evento'     => 'ALTA_MANTENIMIENTO',
            'idempotency_key' => "ev_serv_mec_f3_{$id_centro}_{$idServicio}",
            'actor'           => [
                'id_usuario' => (int)$user['id_usuario'],
                'nombre'     => $user['nombre'] ?? 'Usuario',
                'rol'        => $user['rol'] ?? 'mecanico',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => 'unidades',
                'id_entidad'   => (int)$idUnidad,
            ],
            'detalles' => [
                'id_servicio'        => $idServicio,
                'id_unidad'          => (int)$idUnidad,
                'concepto'           => $data['concepto'],
                'tipo_mantenimiento' => $tipo,
                'costo_mano_obra'    => $costoMano,
                'costo_refacciones'  => $costoRef,
                'costo_total'        => $costoTotal,
                'horas_trabajo'      => $horasTrabajo,
                'kilometraje'        => $kilometraje,
            ],
        ]);
    } catch (\Throwable $mongoErr) {
        error_log("Aviso Mongo en servicios_mecanicos/crear.php: " . $mongoErr->getMessage());
    }

    // Generar o resolver alertas al instante (eventos reales POST-commit)
    try {
        if (!empty($processedRefs)) {
            foreach ($processedRefs as $pRef) {
                resolverAlertasStockBajo($pdo, $pRef['id_refaccion']);
                generarAlertasStockBajo($pdo, $pRef['id_refaccion']);
            }
        }
        sincronizarAlertasUnidades($pdo);
        generarAlertasMantenimientoPreventivo($pdo, $idUnidad);
    } catch (\Throwable $alertErr) {
        error_log("Error al procesar alertas en crear.php: " . $alertErr->getMessage());
    }

    successResponse('Servicio mecánico registrado correctamente.', [
        'id_servicio' => $idServicio,
        'id_mantenimiento' => $idServicio,
        'id' => $idServicio
    ], 201);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar servicio mecánico.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['id_refaccion', 'tipo_movimiento', 'cantidad']);

$tipo = $data['tipo_movimiento'];
allowedValue($tipo, ['entrada', 'salida', 'ajuste'], 'tipo_movimiento');
$cantidad = (float)$data['cantidad'];
if ($tipo === 'ajuste') {
    if ($cantidad < 0) {
        errorResponse('El nuevo stock no puede ser negativo.', 422);
    }
} else {
    if ($cantidad <= 0) {
        errorResponse('La cantidad debe ser mayor a cero.', 422);
    }
}

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    // 1. Obtener y bloquear la refacción original para auditoría y consistencia
    $stmtStock = $pdo->prepare("SELECT stock_actual, nombre, id_centro, unidad_medida FROM refacciones WHERE id_refaccion = :id FOR UPDATE");
    $stmtStock->execute([':id' => (int)$data['id_refaccion']]);
    $refaccion = $stmtStock->fetch();

    if (!$refaccion) {
        $pdo->rollBack();
        errorResponse('La refacción no existe.', 404);
    }

    if ($centroFilter === null || $centroFilter <= 0 || (int)$refaccion['id_centro'] !== (int)$centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para registrar movimientos en una refacción de otro centro operativo.', 403);
    }

    $baseUnit = normalizeUnit($refaccion['unidad_medida'] ?? 'pz');
    $movUnit = isset($data['unidad_medida']) ? validarUnidadMedida($data['unidad_medida']) : $baseUnit;

    if (!unitsAreCompatible($movUnit, $baseUnit)) {
        $pdo->rollBack();
        errorResponse("La unidad del movimiento '{$movUnit}' no es compatible con la unidad base '{$baseUnit}' de la refacción.", 422);
    }

    $factor = getUnitConversionFactor($movUnit, $baseUnit);
    if ($tipo === 'ajuste') {
        // Ajuste = nuevo stock absoluto (puede ser 0); solo validar representabilidad.
        if ($cantidad != round($cantidad, 2)) {
            $pdo->rollBack();
            errorResponse("La cantidad {$cantidad} {$movUnit} tiene más de 2 decimales y no es representable en el inventario (precisión de 2 decimales). Usa la unidad base ({$baseUnit}) o reduce la precisión.", 422, 'Cantidad con demasiada precisión');
        }
        $cantidadBase = round($cantidad * $factor, 4);
    } else {
        // Validación de redondeo: evita movimientos invisibles (0.00 en base)
        // y dobles descuentos por precisión DECIMAL(…,2).
        $cantidadBase = convertirCantidadBaseValidada($cantidad, $movUnit, $baseUnit, $refaccion['nombre']);
    }

    $stockAntes = (float)$refaccion['stock_actual'];
    $dbTipoMov = $tipo;
    $dbCantidad = $cantidadBase;
    $stockDespues = $stockAntes;
    $tipoTrazabilidad = 'ENTRADA_STOCK';

    if ($tipo === 'entrada') {
        $stockDespues = $stockAntes + $cantidadBase;
        $tipoTrazabilidad = 'ENTRADA_STOCK';
    } elseif ($tipo === 'salida') {
        if ($cantidadBase > $stockAntes) {
            $pdo->rollBack();
            errorResponse("No hay suficiente stock. Stock disponible: " . $stockAntes . " " . $baseUnit, 400);
        }
        $stockDespues = $stockAntes - $cantidadBase;
        $tipoTrazabilidad = 'SALIDA_STOCK';
    } elseif ($tipo === 'ajuste') {
        $diff = $cantidadBase - $stockAntes;
        if ($diff > 0) {
            $dbTipoMov = 'entrada';
            $dbCantidad = $diff;
            $stockDespues = $cantidadBase;
            $tipoTrazabilidad = 'ENTRADA_STOCK';
        } elseif ($diff < 0) {
            $dbTipoMov = 'salida';
            $dbCantidad = abs($diff);
            $stockDespues = $cantidadBase;
            $tipoTrazabilidad = 'SALIDA_STOCK';
        } else {
            // Ajuste sin cambios (corrección administrativa o chequeo de inventario físico)
            $dbTipoMov = 'ajuste';
            $dbCantidad = 0;
            $stockDespues = $cantidadBase;
            $tipoTrazabilidad = 'ENTRADA_STOCK';
        }
    }

    // 2. Insertar el movimiento en la bitácora de trazabilidad
    $stmt = $pdo->prepare("INSERT INTO movimientos_refacciones
        (id_refaccion, id_usuario, id_unidad, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, observaciones, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro)
        VALUES (:id_refaccion, :id_usuario, :id_unidad, :tipo_movimiento, :cantidad, :unidad_original, :cantidad_original, :motivo, :observaciones, :stock_antes, :stock_despues, :tipo_trazabilidad, :origen, 'refacciones', :id_centro)");
        
    $stmt->execute([
        ':id_refaccion' => (int)$data['id_refaccion'],
        ':id_usuario' => $user['id_usuario'],
        ':id_unidad' => normalizeEmptyToNull($data['id_unidad'] ?? null),
        ':tipo_movimiento' => $dbTipoMov,
        ':cantidad' => $dbCantidad,
        ':unidad_original' => $movUnit,
        ':cantidad_original' => $cantidad,
        ':motivo' => normalizeEmptyToNull($data['motivo'] ?? null),
        ':observaciones' => normalizeEmptyToNull($data['observaciones'] ?? null),
        ':stock_antes' => $stockAntes,
        ':stock_despues' => $stockDespues,
        ':tipo_trazabilidad' => $tipoTrazabilidad,
        ':origen' => ($tipo === 'ajuste' ? 'Ajuste' : 'Inventario'),
        ':id_centro' => (int)$refaccion['id_centro']
    ]);

    $idMovimiento = (int)$pdo->lastInsertId();

    // NOTA: Ya no actualizamos el stock de refacciones directamente en PHP para tipo 'ajuste'
    // porque el mapeo a 'entrada' o 'salida' dispara el trigger de forma automática y consistente.
    
    $pdo->commit();

    // Registrar evento operativo en MongoDB Atlas (post-commit, tolerante a fallos)
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => (int)$refaccion['id_centro'],
            'categoria'       => 'refacciones',
            'tipo_evento'     => ($tipo === 'ajuste' ? 'AJUSTE_INVENTARIO_FISICO' : 'MOVIMIENTO_INVENTARIO_' . strtoupper($dbTipoMov)),
            'idempotency_key' => "ev_mov_ref_f3_{$refaccion['id_centro']}_{$idMovimiento}",
            'actor'           => [
                'id_usuario' => (int)$user['id_usuario'],
                'nombre'     => $user['nombre'] ?? 'Usuario',
                'rol'        => $user['rol'] ?? 'mecanico',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => 'refacciones',
                'id_entidad'   => (int)$data['id_refaccion'],
            ],
            'auditoria_diff' => [
                'campo_modificado' => 'stock_actual',
                'valor_anterior'   => $stockAntes,
                'valor_nuevo'      => $stockDespues,
                'motivo'           => $data['motivo'] ?? 'Movimiento de inventario',
            ],
            'detalles' => [
                'id_movimiento'    => $idMovimiento,
                'id_refaccion'     => (int)$data['id_refaccion'],
                'nombre_refaccion' => $refaccion['nombre'],
                'tipo_movimiento'  => $tipo,
                'cantidad'         => $cantidad,
                'unidad_medida'    => $movUnit,
                'stock_antes'      => $stockAntes,
                'stock_despues'    => $stockDespues,
                'observaciones'    => $data['observaciones'] ?? null,
            ],
        ]);
    } catch (\Throwable $mongoErr) {
        error_log("Aviso Mongo en movimiento.php: " . $mongoErr->getMessage());
    }

    // Generar o resolver alertas de stock bajo al instante
    try {
        require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
        resolverAlertasStockBajo($pdo, (int)$data['id_refaccion']);
        generarAlertasStockBajo($pdo, (int)$data['id_refaccion']);
    } catch (\Throwable $alertErr) {
        error_log("Error al procesar alertas instantaneas de stock: " . $alertErr->getMessage());
    }

    successResponse('Movimiento de refacción registrado correctamente.', [
        'id_movimiento' => $idMovimiento,
        'stock_antes'   => $stockAntes,
        'stock_actual'  => $stockDespues,
    ], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar movimiento.', 500, 'Error interno del servidor');
}


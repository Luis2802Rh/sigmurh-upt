<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$id_centro = requireCentroContext($user);

$data = getJsonInput();

requireFields($data, ['id_refaccion', 'cantidad']);

$idRefaccionOrigen = (int)$data['id_refaccion'];
if ($idRefaccionOrigen <= 0) {
    errorResponse('ID de refacción no válido.', 422);
}

if (!isset($data['cantidad']) || !is_numeric($data['cantidad'])) {
    errorResponse('La cantidad de copias debe ser un número entero válido.', 422);
}

$cantidad = (int)$data['cantidad'];
if ($cantidad <= 0) {
    errorResponse('La cantidad de copias debe ser mayor a cero.', 422);
}

if ($cantidad > 20) {
    errorResponse('No se pueden crear más de 20 copias por cada solicitud.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar existencia y pertenencia al centro autorizado
    $stmtOrigen = $pdo->prepare("SELECT * FROM refacciones WHERE id_refaccion = :id LIMIT 1");
    $stmtOrigen->execute([':id' => $idRefaccionOrigen]);
    $refaccionOrigen = $stmtOrigen->fetch(PDO::FETCH_ASSOC);

    if (!$refaccionOrigen) {
        errorResponse('La refacción original especificada no existe.', 404);
    }

    if ((int)$refaccionOrigen['id_centro'] !== $id_centro) {
        errorResponse('No tienes permiso para duplicar una refacción perteneciente a otro centro operativo.', 403);
    }

    // 2. Obtener compatibilidades con unidades del mismo centro
    $stmtCompatOrigen = $pdo->prepare("
        SELECT ur.id_unidad, ur.observaciones 
        FROM unidad_refaccion ur 
        INNER JOIN unidades u ON u.id_unidad = ur.id_unidad 
        WHERE ur.id_refaccion = :id_ref AND u.id_centro = :id_centro_origen
    ");
    $stmtCompatOrigen->execute([
        ':id_ref' => $idRefaccionOrigen,
        ':id_centro_origen' => $refaccionOrigen['id_centro']
    ]);
    $compatidadesOrigen = $stmtCompatOrigen->fetchAll(PDO::FETCH_ASSOC);

    $pdo->beginTransaction();

    $stmtInsert = $pdo->prepare("INSERT INTO refacciones
        (id_categoria_refaccion, id_proveedor, nombre, numero_parte, marca, numero_interno, descripcion, ubicacion, unidad_medida, stock_actual, stock_minimo, costo_unitario, estado, foto, id_centro)
        VALUES
        (:id_categoria_refaccion, :id_proveedor, :nombre, :numero_parte, :marca, :numero_interno, :descripcion, :ubicacion, :unidad_medida, 0, :stock_minimo, :costo_unitario, :estado, :foto, :id_centro)");

    $stmtMov = $pdo->prepare("INSERT INTO movimientos_refacciones 
        (id_refaccion, id_usuario, nombre_usuario, rol_usuario, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, observaciones, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro, nombre_refaccion, numero_parte, marca, ubicacion, stock_minimo)
        VALUES
        (:id_refaccion, :id_usuario, :nombre_usuario, :rol_usuario, 'entrada', 1, :unidad_original, 1, :motivo, :observaciones, 0, 1, 'DUPLICACION_REFACCION', 'Inventario', 'refacciones', :id_centro, :nombre_refaccion, :numero_parte, :marca, :ubicacion, :stock_minimo)");

    $stmtInsertCompat = $pdo->prepare("INSERT INTO unidad_refaccion (id_unidad, id_refaccion, observaciones)
        VALUES (:id_unidad, :id_refaccion, :observaciones)
        ON DUPLICATE KEY UPDATE observaciones = VALUES(observaciones)");

    $nuevasRefacciones = [];

    for ($i = 1; $i <= $cantidad; $i++) {
        $nombreCopia = $refaccionOrigen['nombre'] . " (Copia {$i})";
        $numeroParteCopia = !empty($refaccionOrigen['numero_parte']) ? $refaccionOrigen['numero_parte'] . "-C{$i}" : null;
        $numeroInternoCopia = !empty($refaccionOrigen['numero_interno']) ? $refaccionOrigen['numero_interno'] . "-C{$i}" : null;

        $targetUnit = validarUnidadMedida($refaccionOrigen['unidad_medida'] ?? 'pz');
        
        $fotoPath = null;
        if (!empty($refaccionOrigen['foto'])) {
            $originalPath = __DIR__ . '/../../../' . $refaccionOrigen['foto'];
            if (file_exists($originalPath)) {
                $ext = pathinfo($originalPath, PATHINFO_EXTENSION);
                if (!$ext) $ext = 'jpg';
                $newFileName = 'foto_refaccion_' . uniqid('', true) . '.' . $ext;
                $newPath = __DIR__ . '/../../../uploads/refacciones/' . $newFileName;
                if (copy($originalPath, $newPath)) {
                    $fotoPath = 'uploads/refacciones/' . $newFileName;
                }
            }
        }

        $stmtInsert->execute([
            ':id_categoria_refaccion' => normalizeEmptyToNull($refaccionOrigen['id_categoria_refaccion']),
            ':id_proveedor' => normalizeEmptyToNull($refaccionOrigen['id_proveedor']),
            ':nombre' => $nombreCopia,
            ':numero_parte' => $numeroParteCopia,
            ':marca' => normalizeEmptyToNull($refaccionOrigen['marca']),
            ':numero_interno' => $numeroInternoCopia,
            ':descripcion' => normalizeEmptyToNull($refaccionOrigen['descripcion']),
            ':ubicacion' => normalizeEmptyToNull($refaccionOrigen['ubicacion']),
            ':unidad_medida' => $targetUnit,
            ':stock_minimo' => (float)($refaccionOrigen['stock_minimo'] ?? 1.0),
            ':costo_unitario' => (float)($refaccionOrigen['costo_unitario'] ?? 0),
            ':estado' => $refaccionOrigen['estado'] ?? 'activa',
            ':foto' => $fotoPath,
            ':id_centro' => $refaccionOrigen['id_centro'],
        ]);

        $idNuevoRef = (int)$pdo->lastInsertId();

        // Registrar entrada de inventario y movimiento de trazabilidad
        $stmtMov->execute([
            ':id_refaccion' => $idNuevoRef,
            ':id_usuario' => $user['id_usuario'],
            ':nombre_usuario' => $user['nombre'] ?? null,
            ':rol_usuario' => $user['rol'] ?? null,
            ':unidad_original' => $targetUnit,
            ':motivo' => "Duplicación controlada a partir de refacción originaria ID #{$idRefaccionOrigen}",
            ':observaciones' => "Copia {$i} de {$cantidad} creada a partir de refacción originaria: {$refaccionOrigen['nombre']}",
            ':id_centro' => $refaccionOrigen['id_centro'],
            ':nombre_refaccion' => $nombreCopia,
            ':numero_parte' => $numeroParteCopia,
            ':marca' => $refaccionOrigen['marca'],
            ':ubicacion' => $refaccionOrigen['ubicacion'],
            ':stock_minimo' => $refaccionOrigen['stock_minimo'],
        ]);

        // Copiar compatibilidades con unidades
        if (!empty($compatidadesOrigen)) {
            foreach ($compatidadesOrigen as $compat) {
                $stmtInsertCompat->execute([
                    ':id_unidad' => (int)$compat['id_unidad'],
                    ':id_refaccion' => $idNuevoRef,
                    ':observaciones' => $compat['observaciones']
                ]);
            }
        }

        $nuevasRefacciones[] = [
            'id_refaccion' => $idNuevoRef,
            'nombre' => $nombreCopia,
            'numero_parte' => $numeroParteCopia,
            'stock_actual' => 1
        ];
    }

    $pdo->commit();

    // Evaluar alertas para las refacciones creadas
    try {
        foreach ($nuevasRefacciones as $nueva) {
            resolverAlertasStockBajo($pdo, $nueva['id_refaccion']);
            generarAlertasStockBajo($pdo, $nueva['id_refaccion']);
        }
    } catch (\Throwable $alertErr) {
        error_log("Error al procesar alertas tras duplicar: " . $alertErr->getMessage());
    }

    successResponse("Se generaron {$cantidad} copia(s) de la refacción correctamente.", [
        'refaccion_origen_id' => $idRefaccionOrigen,
        'cantidad_copias' => $cantidad,
        'nuevas_refacciones' => $nuevasRefacciones
    ], 201);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error en duplicación de refacciones: " . $e->getMessage());
    errorResponse('Error al duplicar las refacciones.', 500, 'Error interno del servidor');
}

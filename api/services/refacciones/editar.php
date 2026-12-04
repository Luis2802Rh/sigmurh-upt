<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico']);
$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;
$data = $isMultipart ? $_POST : getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['id_refaccion', 'nombre']);
$idRefaccion = requirePositiveInt($data['id_refaccion'], 'id_refaccion');
$idCategoriaRef = array_key_exists('id_categoria_refaccion', $data)
    ? optionalPositiveInt($data['id_categoria_refaccion'], 'id_categoria_refaccion')
    : null;
if (isset($data['estado']) && trim((string)$data['estado']) !== '') {
    allowedValue(trim((string)$data['estado']), ['activa', 'inactiva'], 'estado');
}
if (isset($data['costo_unitario']) && trim((string)$data['costo_unitario']) !== '') {
    requireNonNegativeNumber($data['costo_unitario'], 'costo_unitario');
}

$fotoPath = null;
$hasNewFoto = false;
if ($isMultipart && isset($_FILES['foto'])) {
    try {
        $ext = validateUploadedImage($_FILES['foto']);
        
        $uploadDir = __DIR__ . '/../../../uploads/refacciones/';
        if (!is_dir($uploadDir)) {
            if (!mkdir($uploadDir, 0777, true)) {
                errorResponse('Error al crear directorio de subida.', 500);
            }
        }
        
        $fileName = 'foto_refaccion_' . uniqid() . '.' . $ext;
        $targetPath = $uploadDir . $fileName;
        $moved = (php_sapi_name() === 'cli') ? file_put_contents($targetPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $targetPath);
        if ($moved) {
            $fotoPath = 'uploads/refacciones/' . $fileName;
            $hasNewFoto = true;
        } else {
            errorResponse('No se pudo guardar la imagen de la refacción.', 500);
        }
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

$eliminarFoto = isset($data['eliminar_foto']) && ((int)$data['eliminar_foto'] === 1 || $data['eliminar_foto'] === 'true');

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();
    
    // Check if it exists and lock the row
    $check = $pdo->prepare("SELECT * FROM refacciones WHERE id_refaccion = ? FOR UPDATE");
    $check->execute([$data['id_refaccion']]);
    $currentRef = $check->fetch();
    if (!$currentRef) {
        $pdo->rollBack();
        if ($hasNewFoto && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
            unlink(__DIR__ . '/../../../' . $fotoPath);
        }
        errorResponse('La refacción no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$currentRef['id_centro'] !== $centroFilter) {
        $pdo->rollBack();
        if ($hasNewFoto && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
            unlink(__DIR__ . '/../../../' . $fotoPath);
        }
        errorResponse('No tienes permiso para modificar una refacción de otro centro operativo.', 403);
    }

    $oldStock = (float)$currentRef['stock_actual'];
    $oldUnidad = normalizeUnit($currentRef['unidad_medida'] ?? 'pz');
    $newUnidad = isset($data['unidad_medida']) ? validarUnidadMedida($data['unidad_medida']) : $oldUnidad;
    $factor = 1.0;

    if ($oldUnidad !== $newUnidad) {
        $checkMov = $pdo->prepare("SELECT COUNT(*) FROM movimientos_refacciones WHERE id_refaccion = ?");
        $checkMov->execute([$data['id_refaccion']]);
        $hasMovs = $checkMov->fetchColumn() > 1; // More than just ALTA_REFACCION
        
        if (!unitsAreCompatible($oldUnidad, $newUnidad)) {
            if ($hasMovs) {
                $pdo->rollBack();
                if ($hasNewFoto && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
                    unlink(__DIR__ . '/../../../' . $fotoPath);
                }
                errorResponse('No se puede cambiar la unidad de medida a una unidad incompatible porque ya existen movimientos registrados.', 400);
            }
            // Si no hay movimientos adicionales, se permite el cambio directo de unidad incompatible (ej: pz -> ml)
            // Actualizamos la unidad en el movimiento de ALTA inicial para mantener consistencia
            $stmtUpdateAltaUnit = $pdo->prepare("UPDATE movimientos_refacciones SET unidad_original = :newUnit WHERE id_refaccion = :id AND tipo_trazabilidad = 'ALTA_REFACCION'");
            $stmtUpdateAltaUnit->execute([':newUnit' => $newUnidad, ':id' => $data['id_refaccion']]);
        } else {
            // Unidades compatibles (L â†” ml, kg â†” g), aplicamos conversión controlada a todo el histórico y stock actual
            $factor = getUnitConversionFactor($oldUnidad, $newUnidad);
            
            // Convertir cantidades de movimientos anteriores
            $stmtConvMov = $pdo->prepare("UPDATE movimientos_refacciones SET cantidad = cantidad * :factor1, stock_antes = stock_antes * :factor2, stock_despues = stock_despues * :factor3 WHERE id_refaccion = :id");
            $stmtConvMov->execute([':factor1' => $factor, ':factor2' => $factor, ':factor3' => $factor, ':id' => $data['id_refaccion']]);

            // Convertir cantidades de servicios anteriores
            $stmtConvSvc = $pdo->prepare("UPDATE servicio_refacciones SET cantidad_usada = cantidad_usada * :factor WHERE id_refaccion = :id");
            $stmtConvSvc->execute([':factor' => $factor, ':id' => $data['id_refaccion']]);
            
            // Actualizar el stock actual en la tabla principal de refacciones
            $stmtConvStock = $pdo->prepare("UPDATE refacciones SET stock_actual = stock_actual * :factor WHERE id_refaccion = :id");
            $stmtConvStock->execute([':factor' => $factor, ':id' => $data['id_refaccion']]);
            
            $oldStock = $oldStock * $factor;
        }
    }

    $newStock = (isset($data['stock_actual']) && trim((string)$data['stock_actual']) !== '')
        ? requireNonNegativeNumber($data['stock_actual'], 'stock_actual')
        : $oldStock;
    $newStockMinimo = (isset($data['stock_minimo']) && trim((string)$data['stock_minimo']) !== '')
        ? requireNonNegativeNumber($data['stock_minimo'], 'stock_minimo')
        : (float)$currentRef['stock_minimo'] * $factor;

    // 1. Log EDICION_REFACCION if any catalog fields changed
    $diffs = [];
    $fields = [
        'nombre' => 'Nombre',
        'numero_parte' => 'Número de parte',
        'marca' => 'Marca',
        'numero_interno' => 'Compatibilidad',
        'ubicacion' => 'Ubicación',
        'stock_minimo' => 'Stock mínimo',
        'costo_unitario' => 'Costo unitario',
        'descripcion' => 'Descripción',
        'estado' => 'Estado',
        'id_categoria_refaccion' => 'Categoría',
        'id_proveedor' => 'Proveedor',
        'unidad_medida' => 'Unidad de medida'
    ];
    
    foreach ($fields as $field => $label) {
        // Solo auditar campos que se envían explícitamente en la petición;
        // evita registrar diffs falsos (p. ej. "Unidad de medida L â†’ (vacío)")
        // por campos omitidos en ediciones parciales o de solo stock.
        if (!array_key_exists($field, $data)) {
            continue;
        }
        $oldVal = isset($currentRef[$field]) ? trim((string)$currentRef[$field]) : '';
        $newVal = trim((string)$data[$field]);
        
        if ($oldVal !== $newVal) {
            $diffs[] = "$label\nAntes:\n" . ($oldVal !== '' ? $oldVal : '(vacío)') . "\n\nDespués:\n" . ($newVal !== '' ? $newVal : '(vacío)');
        }
    }
    
    if (count($diffs) > 0) {
        $diffString = implode("\n\n", $diffs);
        $stmtEditLog = $pdo->prepare("INSERT INTO movimientos_refacciones 
            (id_refaccion, id_usuario, tipo_movimiento, cantidad, motivo, observaciones, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro)
            VALUES (:id_refaccion, :id_usuario, 'ajuste', 0, 'Edición de datos del catálogo', :observaciones, :stock_antes, :stock_despues, 'EDICION_REFACCION', 'Catálogo', 'refacciones', :id_centro)");
        try {
            $stmtEditLog->execute([
                ':id_refaccion' => (int)$data['id_refaccion'],
                ':id_usuario' => $user['id_usuario'],
                ':observaciones' => $diffString,
                ':stock_antes' => $oldStock,
                ':stock_despues' => $oldStock,
                ':id_centro' => (int)$currentRef['id_centro']
            ]);
        } catch (PDOException $ex) {
            throw new PDOException("Error in stmtEditLog execute: " . $ex->getMessage());
        }
    }

    // 2. Log ENTRADA_STOCK / SALIDA_STOCK if stock has changed
    if ($oldStock !== $newStock) {
        $diff = $newStock - $oldStock;
        $dbTipoMov = $diff > 0 ? 'entrada' : 'salida';
        $tipoTraz = $diff > 0 ? 'ENTRADA_STOCK' : 'SALIDA_STOCK';
        $motivo = 'Corrección administrativa de stock (Edición de refacción)';
        
        $stmtMov = $pdo->prepare("INSERT INTO movimientos_refacciones 
            (id_refaccion, id_usuario, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro)
            VALUES (:id_refaccion, :id_usuario, :tipo_movimiento, :cantidad, :unidad_original, :cantidad_original, :motivo, :stock_antes, :stock_despues, :tipo_trazabilidad, 'Inventario', 'refacciones', :id_centro)");
            
        try {
            $stmtMov->execute([
                ':id_refaccion' => (int)$data['id_refaccion'],
                ':id_usuario' => $user['id_usuario'],
                ':tipo_movimiento' => $dbTipoMov,
                ':cantidad' => abs($diff),
                ':unidad_original' => normalizeUnit($newUnidad),
                ':cantidad_original' => abs($diff),
                ':motivo' => $motivo,
                ':stock_antes' => $oldStock,
                ':stock_despues' => $newStock,
                ':tipo_trazabilidad' => $tipoTraz,
                ':id_centro' => (int)$currentRef['id_centro']
            ]);
        } catch (PDOException $ex) {
            throw new PDOException("Error in stmtMov execute: " . $ex->getMessage());
        }
    }

    $fotoFieldSql = "";
    if ($hasNewFoto) {
        $fotoFieldSql = ", foto = :foto";
    } elseif ($eliminarFoto) {
        $fotoFieldSql = ", foto = NULL";
    }

    // Remove stock_actual from direct UPDATE (let the trigger update it via movements_refacciones trigger if changed)
    $stmt = $pdo->prepare("UPDATE refacciones SET 
        id_categoria_refaccion = :id_categoria_refaccion, 
        nombre = :nombre, 
        numero_parte = :numero_parte, 
        marca = :marca, 
        numero_interno = :numero_interno, 
        descripcion = :descripcion, 
        ubicacion = :ubicacion, 
        unidad_medida = :unidad_medida,
        stock_minimo = :stock_minimo, 
        costo_unitario = :costo_unitario, 
        estado = :estado
        $fotoFieldSql
        WHERE id_refaccion = :id_refaccion AND id_centro = :id_centro");

    $execParams = [
        ':id_refaccion' => (int)$data['id_refaccion'],
        ':id_centro' => (int)$currentRef['id_centro'],
        ':id_categoria_refaccion' => normalizeEmptyToNull($data['id_categoria_refaccion'] ?? null),
        ':nombre' => $data['nombre'],
        ':numero_parte' => normalizeEmptyToNull($data['numero_parte'] ?? null),
        ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
        ':numero_interno' => normalizeEmptyToNull($data['numero_interno'] ?? null),
        ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
        ':ubicacion' => normalizeEmptyToNull($data['ubicacion'] ?? null),
        ':unidad_medida' => $newUnidad,
        ':stock_minimo' => $newStockMinimo,
        ':costo_unitario' => (float)($data['costo_unitario'] ?? 0),
        ':estado' => $data['estado'] ?? 'activa',
    ];
    if ($hasNewFoto) {
        $execParams[':foto'] = $fotoPath;
    }

    try {
        $stmt->execute($execParams);
    } catch (PDOException $ex) {
        throw new PDOException("Error in stmt UPDATE execute: " . $ex->getMessage());
    }
    
    $pdo->commit();

    // Auto-resolver o generar alertas de stock bajo al instante tras actualizar la refacción
    try {
        require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
        resolverAlertasStockBajo($pdo, (int)$data['id_refaccion']);
        generarAlertasStockBajo($pdo, (int)$data['id_refaccion']);
    } catch (\Throwable $alertErr) {
        error_log("Error al procesar alertas de stock tras edicion: " . $alertErr->getMessage());
    }

    // Physically delete old photo if we are replacing or deleting it
    if (($hasNewFoto || $eliminarFoto) && !empty($currentRef['foto'])) {
        $oldFile = __DIR__ . '/../../../' . $currentRef['foto'];
        if (file_exists($oldFile)) {
            @unlink($oldFile);
        }
    }

    successResponse('Refacción actualizada correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($hasNewFoto && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
        unlink(__DIR__ . '/../../../' . $fotoPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar refacción.', 500, 'Error interno del servidor');
}


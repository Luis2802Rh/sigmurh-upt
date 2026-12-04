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
$data = $isMultipart ? $_POST : ((!empty($_POST) && is_array($_POST)) ? $_POST : getJsonInput());
$id_centro = requireCentroContext($user, $data);
requireFields($data, ['nombre']);
$nombreRef = trim((string)$data['nombre']);
$idCategoriaRef = optionalPositiveInt($data['id_categoria_refaccion'] ?? null, 'id_categoria_refaccion');
$rawStockActual = $data['stock_actual'] ?? $data['stock'] ?? null;
$stockActual = optionalNonNegativeNumber($rawStockActual, 'stock_actual', 0.0);
$stockMinimo = optionalNonNegativeNumber($data['stock_minimo'] ?? null, 'stock_minimo', 1.0);
$rawCostoUnitario = $data['costo_unitario'] ?? $data['costo'] ?? null;
$costoUnitario = optionalNonNegativeNumber($rawCostoUnitario, 'costo_unitario', 0.0);
$rawUnidad = $data['unidad_medida'] ?? 'pz';
$unidadMedida = validarUnidadMedida($rawUnidad);
$estadoRef = isset($data['estado']) && trim((string)$data['estado']) !== '' ? trim((string)$data['estado']) : 'activa';
allowedValue($estadoRef, ['activa', 'inactiva'], 'estado');

$fotoPath = null;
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
        } else {
            errorResponse('No se pudo guardar la imagen de la refacción.', 500);
        }
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("INSERT INTO refacciones
        (id_categoria_refaccion, nombre, numero_parte, marca, numero_interno, descripcion, ubicacion, unidad_medida, stock_actual, stock_minimo, costo_unitario, estado, foto, id_centro)
        VALUES
        (:id_categoria_refaccion, :nombre, :numero_parte, :marca, :numero_interno, :descripcion, :ubicacion, :unidad_medida, :stock_actual, :stock_minimo, :costo_unitario, :estado, :foto, :id_centro)");

    $stmt->execute([
        ':id_categoria_refaccion' => $idCategoriaRef,
        ':nombre' => $nombreRef,
        ':numero_parte' => normalizeEmptyToNull($data['numero_parte'] ?? $data['codigo'] ?? null),
        ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
        ':numero_interno' => normalizeEmptyToNull($data['numero_interno'] ?? null),
        ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
        ':ubicacion' => normalizeEmptyToNull($data['ubicacion'] ?? null),
        ':unidad_medida' => $unidadMedida,
        ':stock_actual' => 0,
        ':stock_minimo' => $stockMinimo,
        ':costo_unitario' => $costoUnitario,
        ':estado' => $estadoRef,
        ':foto' => $fotoPath,
        ':id_centro' => $id_centro
    ]);

    $idRef = (int)$pdo->lastInsertId();

    // Log ALTA_REFACCION movement
    $dbTipoMov = $stockActual > 0 ? 'entrada' : 'ajuste';
    $motivo = isset($data['descripcion']) && !empty($data['descripcion']) ? $data['descripcion'] : 'Alta inicial de refacción';
    
    $stmtMov = $pdo->prepare("INSERT INTO movimientos_refacciones 
        (id_refaccion, id_usuario, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro)
        VALUES (:id_refaccion, :id_usuario, :tipo_movimiento, :cantidad, :unidad_original, :cantidad_original, :motivo, 0, :stock_despues, 'ALTA_REFACCION', 'Inventario', 'refacciones', :id_centro)");
    $stmtMov->execute([
        ':id_refaccion' => $idRef,
        ':id_usuario' => $user['id_usuario'],
        ':tipo_movimiento' => $dbTipoMov,
        ':cantidad' => $stockActual,
        ':unidad_original' => $unidadMedida,
        ':cantidad_original' => $stockActual,
        ':motivo' => $motivo,
        ':stock_despues' => $stockActual,
        ':id_centro' => $id_centro
    ]);

    $pdo->commit();

    // Generar o resolver alertas de stock bajo al instante (consistente con editar/movimiento/duplicar)
    try {
        require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
        resolverAlertasStockBajo($pdo, $idRef);
        generarAlertasStockBajo($pdo, $idRef);
    } catch (\Throwable $alertErr) {
        error_log("Error al procesar alertas instantaneas de stock: " . $alertErr->getMessage());
    }

    successResponse('Refacción registrada correctamente.', ['id_refaccion' => $idRef], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($fotoPath && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
        unlink(__DIR__ . '/../../../' . $fotoPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar refacción.', 500, 'Error interno del servidor');
}

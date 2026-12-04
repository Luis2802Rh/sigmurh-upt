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
$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;
$data = $isMultipart ? $_POST : getJsonInput();
// El id_centro se obtiene únicamente de la sesión autenticada.
// NUNCA se confía en un id_centro enviado en el formulario/body.
$id_centro = requireCentroContext($user);
requireFields($data, ['nombre_unidad']);

$allowedTipoUnidad = ['revolvedora', 'camion', 'camioneta', 'maquinaria', 'otro'];
$allowedTipoControl = ['horas', 'kilometraje', 'tiempo', 'mixto'];
$allowedEstado = ['activa', 'inactiva', 'en_mantenimiento', 'fuera_servicio'];

$tipoUnidad = $data['tipo_unidad'] ?? 'otro';
$tipoControl = $data['tipo_control'] ?? 'tiempo';
$estado = $data['estado'] ?? 'activa';
allowedValue($tipoUnidad, $allowedTipoUnidad, 'tipo_unidad');
allowedValue($tipoControl, $allowedTipoControl, 'tipo_control');
allowedValue($estado, $allowedEstado, 'estado');

$fotoPath = null;
if ($isMultipart && isset($_FILES['foto'])) {
    try {
        $ext = validateUploadedImage($_FILES['foto']);
        
        $uploadDir = __DIR__ . '/../../../uploads/unidades/';
        if (!is_dir($uploadDir)) {
            if (!mkdir($uploadDir, 0777, true)) {
                errorResponse('Error al crear directorio de subida.', 500);
            }
        }
        
        $fileName = 'foto_unidad_' . uniqid() . '.' . $ext;
        $targetPath = $uploadDir . $fileName;
        $moved = (php_sapi_name() === 'cli') ? file_put_contents($targetPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $targetPath);
        if ($moved) {
            $fotoPath = 'uploads/unidades/' . $fileName;
        } else {
            errorResponse('No se pudo guardar la imagen de la unidad.', 500);
        }
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

try {
    $pdo = Database::getConnection();
    $intervaloHoras = normalizarIntervalo($data['intervalo_horas'] ?? null);
    $intervaloKm = normalizarIntervalo($data['intervalo_km'] ?? null);
    $intervaloDias = normalizarIntervalo($data['intervalo_dias'] ?? null);
    $horasActuales = normalizarHorasPositivas($data['horas_actuales'] ?? null);
    validarIntervalosPorTipoControl($tipoControl, $intervaloHoras, $intervaloKm, $intervaloDias);

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("INSERT INTO unidades
        (nombre_unidad, numero_economico, placas, modelo, marca, tipo_unidad, tipo_control,
         intervalo_horas, intervalo_km, intervalo_dias, horas_actuales,
         motor, numero_motor, descripcion, estado, foto, id_centro)
        VALUES
        (:nombre_unidad, :numero_economico, :placas, :modelo, :marca, :tipo_unidad, :tipo_control,
         :intervalo_horas, :intervalo_km, :intervalo_dias, :horas_actuales,
         :motor, :numero_motor, :descripcion, :estado, :foto, :id_centro)");

    $stmt->execute([
        ':nombre_unidad' => $data['nombre_unidad'],
        ':numero_economico' => normalizeEmptyToNull($data['numero_economico'] ?? null),
        ':placas' => normalizeEmptyToNull($data['placas'] ?? null),
        ':modelo' => normalizeEmptyToNull($data['modelo'] ?? null),
        ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
        ':tipo_unidad' => $tipoUnidad,
        ':tipo_control' => $tipoControl,
        ':intervalo_horas' => $intervaloHoras,
        ':intervalo_km' => $intervaloKm,
        ':intervalo_dias' => $intervaloDias,
        ':horas_actuales' => $horasActuales,
        ':motor' => normalizeEmptyToNull($data['motor'] ?? null),
        ':numero_motor' => normalizeEmptyToNull($data['numero_motor'] ?? null),
        ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
        ':estado' => $estado,
        ':foto' => $fotoPath,
        ':id_centro' => $id_centro,
    ]);

    $idUnidad = (int)$pdo->lastInsertId();
    
    // Insertar log de auditoría ALTA_UNIDAD
    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
        VALUES (:id_unidad, :id_usuario, 'alta', 'ALTA_UNIDAD', 'Alta de unidad en el catálogo', :id_centro)");
    $stmtAudit->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $user['id_usuario'],
        ':id_centro' => $id_centro,
    ]);
    
    $pdo->commit();

    try {
        generarAlertasMantenimientoPreventivo($pdo, $idUnidad);
    } catch (\Throwable $alertErr) {
        error_log("Error al generar alertas preventivas post-commit en crear unidad: " . $alertErr->getMessage());
    }

    successResponse('Unidad registrada correctamente.', ['id_unidad' => $idUnidad], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($fotoPath && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
        unlink(__DIR__ . '/../../../' . $fotoPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar unidad.', 500, 'Error interno del servidor');
}

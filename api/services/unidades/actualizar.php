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
$centroFilter = getCentroContext($user);

$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;
$data = $isMultipart ? $_POST : getJsonInput();

requireFields($data, ['id_unidad']);

$id = (int)$data['id_unidad'];
if ($id <= 0) {
    errorResponse('ID de unidad no válido.', 422);
}

$allowedFields = ['nombre_unidad', 'numero_economico', 'placas', 'modelo', 'marca', 'tipo_unidad', 'tipo_control', 'motor', 'numero_motor', 'descripcion', 'estado'];
$intervalFields = ['intervalo_horas', 'intervalo_km', 'intervalo_dias'];
$lecturaFields = ['horas_actuales'];
$updates = [];
$params = [':id_unidad' => $id];

foreach ($allowedFields as $field) {
    if (array_key_exists($field, $data)) {
        $updates[] = "{$field} = :{$field}";
        $params[":{$field}"] = normalizeEmptyToNull($data[$field]);
    }
}

foreach ($intervalFields as $field) {
    if (array_key_exists($field, $data)) {
        $updates[] = "{$field} = :{$field}";
        $params[":{$field}"] = normalizarIntervalo($data[$field]);
    }
}

foreach ($lecturaFields as $field) {
    if (array_key_exists($field, $data)) {
        $valor = normalizarHorasPositivas($data[$field]);
        if ($data[$field] !== null && $data[$field] !== '' && $valor === null) {
            errorResponse('Las horas actuales deben ser un número mayor o igual a cero.', 422);
        }
        $updates[] = "{$field} = :{$field}";
        $params[":{$field}"] = $valor;
    }
}

$fotoPath = null;
$hasNewFoto = false;
if ($isMultipart && isset($_FILES['foto'])) {
    try {
        $ext = validateUploadedImage($_FILES['foto']);
        
        $uploadDir = __DIR__ . '/../../../uploads/unidades/';
        if (!is_dir($uploadDir)) {
            if (!mkdir($uploadDir, 0777, true)) {
                errorResponse('Error al crear directorio de subida.', 500);
            }
        }
        
        $fileName = 'foto_unidad_' . $id . '_' . uniqid() . '.' . $ext;
        $targetPath = $uploadDir . $fileName;
        $moved = (php_sapi_name() === 'cli') ? file_put_contents($targetPath, 'mock_image_content') : move_uploaded_file($_FILES['foto']['tmp_name'], $targetPath);
        if ($moved) {
            $fotoPath = 'uploads/unidades/' . $fileName;
            $hasNewFoto = true;
        } else {
            errorResponse('No se pudo guardar la imagen de la unidad.', 500);
        }
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

$eliminarFoto = isset($data['eliminar_foto']) && ((int)$data['eliminar_foto'] === 1 || $data['eliminar_foto'] === 'true' || $data['eliminar_foto'] === 1);

if ($hasNewFoto) {
    $updates[] = "foto = :foto";
    $params[":foto"] = $fotoPath;
} elseif ($eliminarFoto) {
    $updates[] = "foto = NULL";
}

if (empty($updates)) {
    errorResponse('No se enviaron campos para actualizar.', 422);
}

try {
    $pdo = Database::getConnection();

    // Verificar pertenencia de la unidad al centro autorizado antes de editar.
    $stmtU = $pdo->prepare('SELECT * FROM unidades WHERE id_unidad = :id LIMIT 1');
    $stmtU->execute([':id' => $id]);
    $actual = $stmtU->fetch(PDO::FETCH_ASSOC) ?: [];

    if (!$actual) {
        errorResponse('La unidad especificada no existe.', 404);
    }

    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$actual['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para modificar una unidad de otro centro operativo.', 403);
    }

    $tipoControlVal = array_key_exists('tipo_control', $data)
        ? (string)$data['tipo_control']
        : (string)($actual['tipo_control'] ?? 'tiempo');
    $ih = array_key_exists('intervalo_horas', $data)
        ? normalizarIntervalo($data['intervalo_horas'])
        : normalizarIntervalo($actual['intervalo_horas'] ?? null);
    $ik = array_key_exists('intervalo_km', $data)
        ? normalizarIntervalo($data['intervalo_km'])
        : normalizarIntervalo($actual['intervalo_km'] ?? null);
    $idias = array_key_exists('intervalo_dias', $data)
        ? normalizarIntervalo($data['intervalo_dias'])
        : normalizarIntervalo($actual['intervalo_dias'] ?? null);
    validarIntervalosPorTipoControl($tipoControlVal, $ih, $ik, $idias);

    // Comparar campos para generar la bitácora
    $fields = [
        'nombre_unidad' => 'Nombre',
        'numero_economico' => 'Número Económico',
        'placas' => 'Placas',
        'modelo' => 'Modelo',
        'marca' => 'Marca',
        'tipo_control' => 'Tipo de Control',
        'intervalo_horas' => 'Intervalo de Horas',
        'intervalo_km' => 'Intervalo de Kilómetros',
        'intervalo_dias' => 'Intervalo de Días',
        'horas_actuales' => 'Horas Actuales',
        'motor' => 'Motor',
        'numero_motor' => 'Número de Motor',
        'descripcion' => 'Descripción',
        'estado' => 'Estado'
    ];

    $diffs = [];
    $hasEstadoChange = false;
    $hasControlChange = false;
    $hasIntervalChange = false;

    foreach ($fields as $field => $label) {
        if (array_key_exists($field, $data)) {
            $oldVal = isset($actual[$field]) ? trim((string)$actual[$field]) : '';
            $newVal = trim((string)$data[$field]);
            
            if ($field === 'horas_actuales') {
                $oldVal = $actual[$field] !== null ? (float)$actual[$field] : '';
                $newVal = $data[$field] !== null && $data[$field] !== '' ? (float)$data[$field] : '';
            }

            if ($oldVal != $newVal) {
                $diffs[] = "$label\nAntes:\n" . ($oldVal !== '' ? $oldVal : '(vacío)') . "\n\nDespués:\n" . ($newVal !== '' ? $newVal : '(vacío)');
                if ($field === 'estado') {
                    $hasEstadoChange = true;
                }
                if ($field === 'tipo_control') {
                    $hasControlChange = true;
                }
                if ($field === 'intervalo_horas' || $field === 'intervalo_km' || $field === 'intervalo_dias') {
                    $hasIntervalChange = true;
                }
            }
        }
    }

    $pdo->beginTransaction();

    $sql = "UPDATE unidades SET " . implode(', ', $updates) . " WHERE id_unidad = :id_unidad AND id_centro = :id_centro";
    $params[':id_centro'] = (int)$actual['id_centro'];
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $id_centro_unidad = (int)$actual['id_centro'];

    // Guardar logs de auditoría
    if (count($diffs) > 0) {
        $diffString = implode("\n\n", $diffs);

        $stmtEditLog = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_unidad, :id_usuario, 'ajuste', 'EDICION_UNIDAD', 'Modificación de propiedades de la unidad', :observaciones, :id_centro)");
        $stmtEditLog->execute([
            ':id_unidad' => $id,
            ':id_usuario' => $user['id_usuario'],
            ':observaciones' => $diffString,
            ':id_centro' => $id_centro_unidad
        ]);

        if ($hasEstadoChange) {
            $stmtEstadoLog = $pdo->prepare("INSERT INTO movimientos_unidades 
                (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
                VALUES (:id_unidad, :id_usuario, 'estado', 'CAMBIO_ESTADO_UNIDAD', :motivo, :id_centro)");
            $stmtEstadoLog->execute([
                ':id_unidad' => $id,
                ':id_usuario' => $user['id_usuario'],
                ':motivo' => "Cambio de estado a: " . $data['estado'],
                ':id_centro' => $id_centro_unidad
            ]);
        }

        if ($hasControlChange) {
            $stmtControlLog = $pdo->prepare("INSERT INTO movimientos_unidades 
                (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
                VALUES (:id_unidad, :id_usuario, 'control', 'CAMBIO_TIPO_INTERVALO', :motivo, :id_centro)");
            $stmtControlLog->execute([
                ':id_unidad' => $id,
                ':id_usuario' => $user['id_usuario'],
                ':motivo' => "Cambio de tipo de control a: " . $data['tipo_control'],
                ':id_centro' => $id_centro_unidad
            ]);
        }

        if ($hasIntervalChange) {
            $stmtIntervalLog = $pdo->prepare("INSERT INTO movimientos_unidades 
                (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
                VALUES (:id_unidad, :id_usuario, 'ajuste_intervalo', 'CAMBIO_INTERVALO_MANTENIMIENTO', 'Cambio en intervalos de mantenimiento preventivo', :id_centro)");
            $stmtIntervalLog->execute([
                ':id_unidad' => $id,
                ':id_usuario' => $user['id_usuario'],
                ':id_centro' => $id_centro_unidad
            ]);
        }
    }

    if ($hasNewFoto || $eliminarFoto) {
        $stmtFotoLog = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
            VALUES (:id_unidad, :id_usuario, 'foto', 'CAMBIO_IMAGEN', :motivo, :id_centro)");
        $stmtFotoLog->execute([
            ':id_unidad' => $id,
            ':id_usuario' => $user['id_usuario'],
            ':motivo' => $hasNewFoto ? 'Actualización de imagen de la unidad' : 'Eliminación de la imagen de la unidad',
            ':id_centro' => $id_centro_unidad
        ]);
    }

    $pdo->commit();

    // Generar alertas preventivas post-commit (evento real de actualización de unidad)
    try {
        generarAlertasMantenimientoPreventivo($pdo, $id);
    } catch (\Throwable $alertErr) {
        error_log("Error al generar alertas preventivas post-commit: " . $alertErr->getMessage());
    }

    successResponse('Unidad actualizada correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($hasNewFoto && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
        unlink(__DIR__ . '/../../../' . $fotoPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar unidad.', 500, 'Error interno del servidor');
}


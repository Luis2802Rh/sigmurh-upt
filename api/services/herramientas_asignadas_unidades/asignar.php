<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$id_centro = requireCentroContext($user);

$data = getJsonInput();
requireFields($data, ['id_herramienta']);

$idHerramientaOrigen = (int)$data['id_herramienta'];
if ($idHerramientaOrigen <= 0) {
    errorResponse('ID de herramienta no válido.', 422);
}

// Resolver IDs de unidades recibidas (puede ser id_unidad escalar o un arreglo ids_unidades)
$unidadesIds = [];
if (!empty($data['ids_unidades']) && is_array($data['ids_unidades'])) {
    foreach ($data['ids_unidades'] as $uid) {
        $val = (int)$uid;
        if ($val > 0 && !in_array($val, $unidadesIds, true)) {
            $unidadesIds[] = $val;
        }
    }
} elseif (!empty($data['id_unidad']) && (int)$data['id_unidad'] > 0) {
    $unidadesIds[] = (int)$data['id_unidad'];
}

if (empty($unidadesIds)) {
    errorResponse('Debe seleccionar al menos una unidad para la asignación.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Obtener detalles de la herramienta de origen y validar pertenencia al centro
    $stmtH = $pdo->prepare("SELECT * FROM herramientas WHERE id_herramienta = ? LIMIT 1");
    $stmtH->execute([$idHerramientaOrigen]);
    $herramientaOrigen = $stmtH->fetch(PDO::FETCH_ASSOC);

    if (!$herramientaOrigen) {
        errorResponse('La herramienta de origen especificada no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && (int)$herramientaOrigen['id_centro'] !== $id_centro) {
        errorResponse('No tienes permiso para asignar una herramienta pertenecientes a otro centro operativo.', 403);
    }

    // 2. Validar que todas las unidades existan y pertenezcan al centro operativo
    $placeholders = implode(',', array_fill(0, count($unidadesIds), '?'));
    $stmtUnits = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, id_centro FROM unidades WHERE id_unidad IN ($placeholders)");
    $stmtUnits->execute($unidadesIds);
    $unidadesRows = $stmtUnits->fetchAll(PDO::FETCH_ASSOC);

    if (count($unidadesRows) !== count($unidadesIds)) {
        errorResponse('Una o más de las unidades seleccionadas no existen.', 404);
    }

    foreach ($unidadesRows as $uRow) {
        if ($user['rol'] !== 'administrador_sistema' && (int)$uRow['id_centro'] !== $id_centro) {
            errorResponse('No puedes asignar la herramienta a unidades pertenecientes a otro centro operativo.', 403);
        }
    }

    // Mapa auxiliar de unidades por id_unidad
    $unidadesMap = [];
    foreach ($unidadesRows as $uRow) {
        $unidadesMap[(int)$uRow['id_unidad']] = $uRow;
    }

    $pdo->beginTransaction();

    $obsInput = trim($data['observaciones'] ?? '');
    $asignacionesRealizadas = [];

    // Preparar statements de asignación y duplicación
    $stmtCheckAsig = $pdo->prepare("SELECT id FROM herramientas_asignadas_unidades WHERE id_herramienta = ?");
    $stmtInsAsig = $pdo->prepare("INSERT INTO herramientas_asignadas_unidades (id_herramienta, id_unidad, id_usuario_asigna, observaciones, fecha_asignacion) VALUES (?, ?, ?, ?, NOW())");
    
    $stmtInsTool = $pdo->prepare("INSERT INTO herramientas
        (id_categoria_herramienta, id_mecanico, nombre, medida, marca, descripcion, ubicacion, estado, costo, fecha_registro, foto, id_centro)
        VALUES
        (:id_cat, NULL, :nombre, :medida, :marca, :descripcion, :ubicacion, 'disponible', :costo, NOW(), :foto, :id_centro)");

    $stmtAuditMov = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_h, :id_u, 'asignacion', 'ASIGNACION_UNIDAD', :motivo, :obs, :id_c)");

    foreach ($unidadesIds as $index => $uId) {
        $uInfo = $unidadesMap[$uId];
        $unitLabel = "Unidad " . ($uInfo['numero_economico'] ? "Eco #{$uInfo['numero_economico']}" : $uInfo['nombre_unidad']);

        if ($index === 0) {
            // La primera unidad usa la herramienta originaria (o genera copia si ya está asignada a otra unidad)
            $stmtCheckAsig->execute([$idHerramientaOrigen]);
            $alreadyAssigned = $stmtCheckAsig->fetchColumn();

            if ($alreadyAssigned) {
                // Si la herramienta originaria ya estaba asignada a otra unidad, se crea una copia independiente para esta unidad
                $nombreCopia = $herramientaOrigen['nombre'];
                $stmtInsTool->execute([
                    ':id_cat' => normalizeEmptyToNull($herramientaOrigen['id_categoria_herramienta']),
                    ':nombre' => $nombreCopia,
                    ':medida' => normalizeEmptyToNull($herramientaOrigen['medida']),
                    ':marca' => normalizeEmptyToNull($herramientaOrigen['marca']),
                    ':descripcion' => normalizeEmptyToNull($herramientaOrigen['descripcion']),
                    ':ubicacion' => normalizeEmptyToNull($herramientaOrigen['ubicacion']),
                    ':costo' => (float)($herramientaOrigen['costo'] ?? 0),
                    ':foto' => normalizeEmptyToNull($herramientaOrigen['foto']),
                    ':id_centro' => $id_centro
                ]);
                $targetToolId = (int)$pdo->lastInsertId();
            } else {
                // Asignar directamente la herramienta originaria
                $targetToolId = $idHerramientaOrigen;
                // Desvincular de mecánico si existía previa asignación a mecánico
                $pdo->prepare("UPDATE herramientas SET id_mecanico = NULL WHERE id_herramienta = ?")->execute([$targetToolId]);
            }
        } else {
            // Para las subsecuentes unidades, se crean herramientas independientes duplicadas de forma automatizada
            $nombreCopia = $herramientaOrigen['nombre'];
            $stmtInsTool->execute([
                ':id_cat' => normalizeEmptyToNull($herramientaOrigen['id_categoria_herramienta']),
                ':nombre' => $nombreCopia,
                ':medida' => normalizeEmptyToNull($herramientaOrigen['medida']),
                ':marca' => normalizeEmptyToNull($herramientaOrigen['marca']),
                ':descripcion' => normalizeEmptyToNull($herramientaOrigen['descripcion']),
                ':ubicacion' => normalizeEmptyToNull($herramientaOrigen['ubicacion']),
                ':costo' => (float)($herramientaOrigen['costo'] ?? 0),
                ':foto' => normalizeEmptyToNull($herramientaOrigen['foto']),
                ':id_centro' => $id_centro
            ]);
            $targetToolId = (int)$pdo->lastInsertId();
        }

        // Registrar asignación en tabla intermedia
        $obsText = $obsInput ?: "Asignación directa a $unitLabel";
        $stmtInsAsig->execute([$targetToolId, $uId, $user['id_usuario'], $obsText]);

        // Registrar movimiento de trazabilidad
        $stmtAuditMov->execute([
            ':id_h' => $targetToolId,
            ':id_u' => $user['id_usuario'],
            ':motivo' => "Asignación de herramienta a $unitLabel",
            ':obs' => $obsText,
            ':id_c' => $id_centro
        ]);

        $asignacionesRealizadas[] = [
            'id_herramienta' => $targetToolId,
            'id_unidad' => $uId,
            'unidad_nombre' => $uInfo['nombre_unidad'],
            'numero_economico' => $uInfo['numero_economico']
        ];
    }

    $pdo->commit();

    successResponse("Asignación de herramienta a la(s) unidad(es) procesada exitosamente.", [
        'cantidad_unidades' => count($unidadesIds),
        'asignaciones' => $asignacionesRealizadas
    ], 201);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error al asignar herramienta a unidad: " . $e->getMessage());
    errorResponse('Error interno al procesar la asignación a la unidad.', 500, 'Error interno del servidor');
}

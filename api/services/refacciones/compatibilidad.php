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
requireFields($data, ['id_unidad', 'id_refaccion']);

try {
    $pdo = Database::getConnection();
    
    // Obtener y validar el id_centro de la refacción
    $stmtRefInfo = $pdo->prepare("
        SELECT 
            r.id_centro,
            r.nombre AS ref_nombre,
            r.numero_parte AS ref_num_parte,
            COALESCE(c.nombre, 'Sin Categoría') AS ref_categoria
        FROM refacciones r
        LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion
        WHERE r.id_refaccion = ?
    ");
    $stmtRefInfo->execute([(int)$data['id_refaccion']]);
    $refDetails = $stmtRefInfo->fetch(PDO::FETCH_ASSOC);
    if (!$refDetails) {
        errorResponse('La refacción no existe.', 404);
    }

    // Obtener y validar el id_centro de la unidad
    $stmtUnitInfo = $pdo->prepare("SELECT id_centro, nombre_unidad, numero_economico FROM unidades WHERE id_unidad = ?");
    $stmtUnitInfo->execute([(int)$data['id_unidad']]);
    $unitDetails = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);
    if (!$unitDetails) {
        errorResponse('La unidad no existe.', 404);
    }

    // Aislamiento Multi-Centro: No permitir vincular refacción y unidad de centros distintos
    if ($user['rol'] !== 'administrador_sistema' && (int)$refDetails['id_centro'] !== (int)$unitDetails['id_centro']) {
        errorResponse('No se puede asociar una refacción con una unidad perteneciente a otro centro operativo.', 403);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unitDetails['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para registrar compatibilidad para una refacción de otro centro operativo.', 403);
    }

    $refNombre = $refDetails['ref_nombre'] ?? "Refacción #{$data['id_refaccion']}";
    $refNumParte = $refDetails['ref_num_parte'] ?? 'S/N';
    $refCategoria = $refDetails['ref_categoria'] ?? 'Sin Categoría';

    $unitNombre = $unitDetails['nombre_unidad'] ?? "Unidad #{$data['id_unidad']}";
    $unitNumEco = $unitDetails['numero_economico'] ?? '';

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("INSERT INTO unidad_refaccion (id_unidad, id_refaccion, observaciones)
        VALUES (:id_unidad, :id_refaccion, :observaciones)
        ON DUPLICATE KEY UPDATE observaciones = VALUES(observaciones)");
    $stmt->execute([
        ':id_unidad' => (int)$data['id_unidad'],
        ':id_refaccion' => (int)$data['id_refaccion'],
        ':observaciones' => normalizeEmptyToNull($data['observaciones'] ?? null),
    ]);

    $obsDetalladas = "Refacción: {$refNombre}\nNúmero de parte: {$refNumParte}\nCategoría: {$refCategoria}\nID Refacción: {$data['id_refaccion']}";

    // Registrar log de auditoría en la unidad
    $stmtAuditUnit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_unidad, :id_usuario, 'compatibilidad_alta', 'COMPATIBILIDAD_REFACCION_AGREGADA', :motivo, :observaciones, :id_centro)");
    $stmtAuditUnit->execute([
        ':id_unidad' => (int)$data['id_unidad'],
        ':id_usuario' => $user['id_usuario'],
        ':motivo' => "Compatibilidad registrada: {$refNombre} (No. Parte: {$refNumParte})",
        ':observaciones' => $obsDetalladas,
        ':id_centro' => (int)$refDetails['id_centro']
    ]);

    // Registrar log de auditoría en la refacción
    $stmtAuditRef = $pdo->prepare("INSERT INTO movimientos_refacciones
        (id_refaccion, id_usuario, id_unidad, cantidad, stock_antes, stock_despues, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        SELECT 
            :id_refaccion, :id_usuario, :id_unidad, 0, stock_actual, stock_actual, 'ajuste', 'COMPATIBILIDAD_UNIDAD_AGREGADA', :motivo, :observaciones, id_centro
        FROM refacciones WHERE id_refaccion = :id_refaccion2");
    $stmtAuditRef->execute([
        ':id_refaccion' => (int)$data['id_refaccion'],
        ':id_usuario' => $user['id_usuario'],
        ':id_unidad' => (int)$data['id_unidad'],
        ':motivo' => "Compatibilidad registrada con unidad: {$unitNombre}" . ($unitNumEco ? " [Eco: {$unitNumEco}]" : ""),
        ':observaciones' => "Unidad: {$unitNombre}\nNo. Económico: {$unitNumEco}\nRefacción: {$refNombre}\nNúmero de parte: {$refNumParte}\nCategoría: {$refCategoria}",
        ':id_refaccion2' => (int)$data['id_refaccion']
    ]);

    $pdo->commit();

    successResponse('Compatibilidad registrada correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar compatibilidad.', 500, 'Error interno del servidor');
}


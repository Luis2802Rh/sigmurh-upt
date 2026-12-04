<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['id_unidad', 'id_refaccion']);

try {
    $pdo = Database::getConnection();
    
    // Obtener detalles completos de la refacción y categoría para la bitácora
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

    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$refDetails['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para desvincular una refacción de otro centro operativo.', 403);
    }

    $refNombre = $refDetails['ref_nombre'] ?? "Refacción #{$data['id_refaccion']}";
    $refNumParte = $refDetails['ref_num_parte'] ?? 'S/N';
    $refCategoria = $refDetails['ref_categoria'] ?? 'Sin Categoría';

    // Obtener nombre y número económico de la unidad para trazabilidad cruzada
    $stmtUnitInfo = $pdo->prepare("SELECT nombre_unidad, numero_economico FROM unidades WHERE id_unidad = ?");
    $stmtUnitInfo->execute([(int)$data['id_unidad']]);
    $unitDetails = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);

    $unitNombre = $unitDetails['nombre_unidad'] ?? "Unidad #{$data['id_unidad']}";
    $unitNumEco = $unitDetails['numero_economico'] ?? '';

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("DELETE FROM unidad_refaccion 
        WHERE id_unidad = :id_unidad AND id_refaccion = :id_refaccion");
    $stmt->execute([
        ':id_unidad' => (int)$data['id_unidad'],
        ':id_refaccion' => (int)$data['id_refaccion']
    ]);
    
    $deleted = $stmt->rowCount() > 0;
    
    if ($deleted) {
        $obsDetalladas = "Refacción: {$refNombre}\nNúmero de parte: {$refNumParte}\nCategoría: {$refCategoria}\nID Refacción: {$data['id_refaccion']}";

        // Registrar log de auditoría en la unidad
        $stmtAuditUnit = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_unidad, :id_usuario, 'compatibilidad_baja', 'COMPATIBILIDAD_REFACCION_ELIMINADA', :motivo, :observaciones, :id_centro)");
        $stmtAuditUnit->execute([
            ':id_unidad' => (int)$data['id_unidad'],
            ':id_usuario' => $user['id_usuario'],
            ':motivo' => "Compatibilidad desvinculada: {$refNombre} (No. Parte: {$refNumParte})",
            ':observaciones' => $obsDetalladas,
            ':id_centro' => (int)$refDetails['id_centro']
        ]);

        // Registrar log de auditoría en la refacción
        $stmtAuditRef = $pdo->prepare("INSERT INTO movimientos_refacciones
            (id_refaccion, id_usuario, id_unidad, cantidad, stock_antes, stock_despues, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            SELECT 
                :id_refaccion, :id_usuario, :id_unidad, 0, stock_actual, stock_actual, 'ajuste', 'COMPATIBILIDAD_UNIDAD_ELIMINADA', :motivo, :observaciones, id_centro
            FROM refacciones WHERE id_refaccion = :id_refaccion2");
        $stmtAuditRef->execute([
            ':id_refaccion' => (int)$data['id_refaccion'],
            ':id_usuario' => $user['id_usuario'],
            ':id_unidad' => (int)$data['id_unidad'],
            ':motivo' => "Compatibilidad desvinculada con unidad: {$unitNombre}" . ($unitNumEco ? " [Eco: {$unitNumEco}]" : ""),
            ':observaciones' => "Unidad: {$unitNombre}\nNo. Económico: {$unitNumEco}\nRefacción: {$refNombre}\nNúmero de parte: {$refNumParte}\nCategoría: {$refCategoria}",
            ':id_refaccion2' => (int)$data['id_refaccion']
        ]);
    }

    $pdo->commit();
    
    if ($deleted) {
        successResponse('Compatibilidad eliminada correctamente.');
    } else {
        errorResponse('No se encontró el vínculo a eliminar.', 404);
    }
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar compatibilidad.', 500, 'Error interno del servidor');
}


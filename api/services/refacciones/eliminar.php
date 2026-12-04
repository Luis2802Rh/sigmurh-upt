<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'administrador_sistema']);

$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
$id = isset($data['id_refaccion']) ? (int)$data['id_refaccion'] : 0;

if ($id <= 0) {
    errorResponse('ID de refacción no válido.', 400);
}

try {
    $pdo = Database::getConnection();

    // Obtener ruta de la foto física para borrarla y detalles para auditoría
    $stmtRef = $pdo->prepare("SELECT nombre, numero_parte, marca, numero_interno, ubicacion, stock_actual, stock_minimo, foto, id_centro, unidad_medida FROM refacciones WHERE id_refaccion = ?");
    $stmtRef->execute([$id]);
    $refInfo = $stmtRef->fetch(PDO::FETCH_ASSOC);

    if (!$refInfo) {
        errorResponse('La refacción no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$refInfo['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para eliminar una refacción de otro centro operativo.', 403);
    }
    $foto = $refInfo['foto'];

    // Iniciar transacción
    $pdo->beginTransaction();

    $motivo = isset($data['motivo']) && !empty($data['motivo']) ? $data['motivo'] : 'Eliminación física del catálogo';
    
    // Get compatibility (list of associated unit names)
    $stmtCompat = $pdo->prepare("
        SELECT GROUP_CONCAT(u.nombre_unidad SEPARATOR ', ')
        FROM unidad_refaccion ur
        JOIN unidades u ON ur.id_unidad = u.id_unidad
        WHERE ur.id_refaccion = ?
    ");
    $stmtCompat->execute([$id]);
    $compatString = $stmtCompat->fetchColumn();
    if (!$compatString) $compatString = $refInfo['numero_interno'];

    $targetUnit = normalizeUnit($refInfo['unidad_medida'] ?? 'pz');

    // Insert ELIMINACION_REFACCION log (snapshot values passed explicitly)
    $stmtMov = $pdo->prepare("INSERT INTO movimientos_refacciones 
        (id_refaccion, id_usuario, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, nombre_refaccion, numero_parte, marca, compatibilidad, ubicacion, stock_minimo, id_centro)
        VALUES (:id_refaccion, :id_usuario, 'ajuste', 0, :unidad_original, 0, :motivo, :stock_antes, :stock_despues, 'ELIMINACION_REFACCION', 'Catálogo', 'refacciones', :nombre, :numero_parte, :marca, :compatibilidad, :ubicacion, :stock_minimo, :id_centro)");

    $stmtMov->execute([
        ':id_refaccion' => $id,
        ':id_usuario' => $user['id_usuario'],
        ':unidad_original' => $targetUnit,
        ':motivo' => $motivo,
        ':stock_antes' => (float)$refInfo['stock_actual'],
        ':stock_despues' => (float)$refInfo['stock_actual'],
        ':nombre' => $refInfo['nombre'],
        ':numero_parte' => $refInfo['numero_parte'],
        ':marca' => $refInfo['marca'],
        ':compatibilidad' => $compatString,
        ':ubicacion' => $refInfo['ubicacion'],
        ':stock_minimo' => (float)$refInfo['stock_minimo'],
        ':id_centro' => (int)$refInfo['id_centro']
    ]);

    // ── Verificación de dependencias ANTES de eliminar ──────────────────────
    // 1. ¿Está asociada a algún servicio mecánico (consumida en mantenimientos)?
    $stmtDepServ = $pdo->prepare(
        "SELECT COUNT(*) FROM servicio_refacciones WHERE id_refaccion = ?"
    );
    $stmtDepServ->execute([$id]);
    $totalServicios = (int)$stmtDepServ->fetchColumn();

    if ($totalServicios > 0) {
        $pdo->rollBack();
        errorResponse(
            "No se puede eliminar la refacción \"{$refInfo['nombre']}\": " .
            "está registrada en $totalServicios servicio(s) de mantenimiento. " .
            "Si ya no se usa, puede marcarla como inactiva en lugar de eliminarla.",
            409,
            'Dependencia en servicios de mantenimiento'
        );
    }

    // 2. ¿Está vinculada a alguna unidad como refacción compatible?
    //    (unidad_refaccion es un catálogo de compatibilidad, no bloquea pero se informa)
    $stmtDepUnit = $pdo->prepare(
        "SELECT COUNT(*) FROM unidad_refaccion WHERE id_refaccion = ?"
    );
    $stmtDepUnit->execute([$id]);
    $totalUnidades = (int)$stmtDepUnit->fetchColumn();

    if ($totalUnidades > 0) {
        $pdo->rollBack();
        errorResponse(
            "No se puede eliminar la refacción \"{$refInfo['nombre']}\": " .
            "está vinculada como refacción compatible en $totalUnidades unidad(es). " .
            "Desvincúlela de las unidades antes de eliminarla del catálogo.",
            409,
            'Dependencia en catálogo de compatibilidad de unidades'
        );
    }
    // â”€â”€ Fin de verificación de dependencias â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    // Limpiar alertas de stock bajo pendientes de esta refacción (evitar huérfanos)
    try {
        $stmtCancelAlert = $pdo->prepare("
            UPDATE alertas
            SET estado = 'atendida',
                fecha_atendida = NOW()
            WHERE tipo_alerta IN ('stock_bajo', 'inventario')
              AND id_refaccion = ?
              AND estado IN ('pendiente', 'vista')
        ");
        $stmtCancelAlert->execute([$id]);

        $stmtCancelNot = $pdo->prepare("
            UPDATE notificaciones
            SET estado_resolucion = 'resuelta',
                leido = 1
            WHERE modulo_destino = 'refacciones'
              AND id_relacionado = ?
              AND estado_resolucion = 'pendiente'
        ");
        $stmtCancelNot->execute([$id]);
    } catch (\Throwable $ae) {
        error_log('Advertencia: no se pudieron limpiar alertas al eliminar refacción ID ' . $id . ': ' . $ae->getMessage());
    }

    // Eliminar de la base de datos (defensa en profundidad: id_refaccion e id_centro)
    $stmtDelete = $pdo->prepare("DELETE FROM refacciones WHERE id_refaccion = ? AND id_centro = ?");
    $stmtDelete->execute([$id, (int)$refInfo['id_centro']]);

    $pdo->commit();

    // Borrar físicamente el archivo del servidor
    if (!empty($foto)) {
        $filePath = __DIR__ . '/../../../' . $foto;
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    successResponse('Refacción eliminada correctamente.');
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar la refacción.', 500, 'Error interno del servidor');
}


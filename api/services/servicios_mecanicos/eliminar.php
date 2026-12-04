<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
// 1. Exclusivo para administrador_sistema
$user = requireAuth(['administrador_sistema']);
$centroFilter = getCentroContext($user);

$data = [];
if (isset($_POST['data'])) {
    $data = json_decode($_POST['data'], true);
    if (!is_array($data)) {
        errorResponse('El campo "data" debe ser un JSON válido.', 400);
    }
} else {
    $data = getJsonInput();
    if (empty($data)) {
        $data = $_POST;
    }
}
$id = $data['id_servicio'] ?? $data['id'] ?? null;

if (!$id) {
    errorResponse('ID de servicio requerido.', 400);
}

try {
    $pdo = Database::getConnection();
    
    // Iniciar transacción
    $pdo->beginTransaction();
    
    // 0. Obtener rutas de evidencias para eliminación física después del commit
    $stmtEvs = $pdo->prepare("SELECT archivo FROM evidencias_servicios WHERE id_servicio = ?");
    $stmtEvs->execute([$id]);
    $filesToDelete = [];
    while ($row = $stmtEvs->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row['archivo'])) {
            $filesToDelete[] = __DIR__ . '/../../../' . $row['archivo'];
        }
    }
    $totalFotos = count($filesToDelete);

    // 0.1 Obtener datos del servicio para registrar devoluciones de stock, alertas y auditoría
    $stmtGetSvc = $pdo->prepare("
        SELECT s.id_unidad, s.id_centro, u.nombre_unidad, s.tipo_mantenimiento, s.concepto, s.costo_total, usr.nombre AS responsable_original 
        FROM servicios_mecanicos s
        LEFT JOIN unidades u ON u.id_unidad = s.id_unidad
        LEFT JOIN usuarios usr ON usr.id_usuario = s.id_usuario
        WHERE s.id_servicio = ? 
        LIMIT 1 
        FOR UPDATE
    ");
    $stmtGetSvc->execute([$id]);
    $svc = $stmtGetSvc->fetch();

    if (!$svc) {
        $pdo->rollBack();
        errorResponse('El mantenimiento no existe o ya ha sido eliminado.', 404);
    }

    // Aislamiento por Centro Operativo: solo se elimina un mantenimiento del centro autenticado (o global para admin sistema/nube cuando $centroFilter es 0).
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$svc['id_centro'] !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para eliminar un mantenimiento de otro centro operativo.', 403);
    }

    $idUnidad = (int)$svc['id_unidad'];
    $nombreUnidad = $svc['nombre_unidad'] ?? "Unidad #$idUnidad";
    $tipoMantenimiento = $svc['tipo_mantenimiento'];
    $responsableOriginal = $svc['responsable_original'] ?? 'No registrado';

    // 0.2 Devolver refacciones al almacén (insertando movimientos que disparan la actualización de stock)
    $stmtRefs = $pdo->prepare("SELECT id_refaccion, cantidad_usada, unidad_original, cantidad_original FROM servicio_refacciones WHERE id_servicio = ?");
    $stmtRefs->execute([$id]);
    
    $totalRefaccionesDevueltas = 0.0;
    $insertMov = $pdo->prepare("
        INSERT INTO movimientos_refacciones (id_refaccion, id_usuario, id_unidad, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, stock_antes, stock_despues, tipo_trazabilidad, origen, id_servicio, modulo, id_centro)
        VALUES (:id_refaccion, :id_usuario, :id_unidad, 'entrada', :cantidad, :unidad_original, :cantidad_original, :motivo, :stock_antes, :stock_despues, 'DEVOLUCION_MANTENIMIENTO', 'Eliminación', :id_servicio, 'servicios', :id_centro)
    ");
    
    $stmtStockLock = $pdo->prepare("SELECT stock_actual FROM refacciones WHERE id_refaccion = ? FOR UPDATE");
    
    $motivoDevolucion = "Devolución automática por eliminación administrativa del mantenimiento #$id";

    while ($row = $stmtRefs->fetch(PDO::FETCH_ASSOC)) {
        $idRef = (int)$row['id_refaccion'];
        $cant = (float)$row['cantidad_usada'];
        $origUnit = $row['unidad_original'] ?? 'pz';
        $origCant = (float)($row['cantidad_original'] ?? $cant);
        $totalRefaccionesDevueltas += $cant;
        
        $stmtStockLock->execute([$idRef]);
        $stockAntes = (float)$stmtStockLock->fetchColumn();
        $stockDespues = $stockAntes + $cant;
        
        $insertMov->execute([
            ':id_refaccion' => $idRef,
            ':id_usuario' => $user['id_usuario'],
            ':id_unidad' => $idUnidad,
            ':cantidad' => $cant,
            ':unidad_original' => $origUnit,
            ':cantidad_original' => $origCant,
            ':motivo' => $motivoDevolucion,
            ':stock_antes' => $stockAntes,
            ':stock_despues' => $stockDespues,
            ':id_servicio' => $id,
            ':id_centro' => (int)$svc['id_centro']
        ]);
    }

    // 0.3 Registrar en la tabla de auditoría de eliminaciones
    $ipDireccion = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    
    $stmtAudit = $pdo->prepare("
        INSERT INTO auditoria_eliminaciones 
        (id_usuario, usuario, rol, ip_direccion, id_mantenimiento, unidad, tipo_mantenimiento, responsable_original, refacciones_devueltas, fotos_eliminadas, motivo)
        VALUES (:id_usuario, :usuario, :rol, :ip_direccion, :id_mantenimiento, :unidad, :tipo_mantenimiento, :responsable_original, :refacciones_devueltas, :fotos_eliminadas, 'Eliminación administrativa')
    ");
    
    $stmtAudit->execute([
        ':id_usuario' => $user['id_usuario'],
        ':usuario' => $user['nombre'] ?? $user['usuario'],
        ':rol' => $user['rol'],
        ':ip_direccion' => $ipDireccion,
        ':id_mantenimiento' => $id,
        ':unidad' => $nombreUnidad,
        ':tipo_mantenimiento' => $tipoMantenimiento,
        ':responsable_original' => $responsableOriginal,
        ':refacciones_devueltas' => $totalRefaccionesDevueltas,
        ':fotos_eliminadas' => $totalFotos
    ]);

    // Registrar log de auditoría del servicio eliminado en movimientos_unidades
    $stmtAuditUnit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, id_servicio, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_unidad, :id_usuario, :id_servicio, 'mantenimiento_baja', 'SERVICIO_MECANICO_ELIMINADO', :motivo, :observaciones, :id_centro)");
    $stmtAuditUnit->execute([
        ':id_unidad' => $idUnidad,
        ':id_usuario' => $user['id_usuario'],
        ':id_servicio' => $id,
        ':motivo' => "Mantenimiento eliminado: " . ($svc['concepto'] ?? 'Sin concepto'),
        ':observaciones' => "Mantenimiento ID: $id\nTipo: $tipoMantenimiento\nResponsable original: $responsableOriginal",
        ':id_centro' => (int)$svc['id_centro']
    ]);

    // Registrar en la nueva tabla movimientos_mantenimientos
    $stmtMaintAudit = $pdo->prepare("INSERT INTO movimientos_mantenimientos 
        (id_mantenimiento, id_centro, id_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_unidad, numero_economico, placas, tipo_mantenimiento, responsable, costo_total, concepto)
        VALUES (:id_mantenimiento, :id_centro, :id_usuario, :id_unidad, 'baja', 'ELIMINACION_MANTENIMIENTO', :motivo, :observaciones, :nombre_unidad, :numero_economico, :placas, :tipo_mantenimiento, :responsable, :costo_total, :concepto)");
    
    $stmtUnitInfo = $pdo->prepare("SELECT numero_economico, placas FROM unidades WHERE id_unidad = ? LIMIT 1");
    $stmtUnitInfo->execute([$idUnidad]);
    $uInfo = $stmtUnitInfo->fetch(PDO::FETCH_ASSOC);

    $stmtMaintAudit->execute([
        ':id_mantenimiento' => $id,
        ':id_centro' => $svc['id_centro'],
        ':id_usuario' => $user['id_usuario'],
        ':id_unidad' => $idUnidad,
        ':motivo' => "Mantenimiento eliminado: " . ($svc['concepto'] ?? 'Sin concepto'),
        ':observaciones' => "Mecánico/Responsable original: " . $responsableOriginal . "\nRefacciones devueltas: " . $totalRefaccionesDevueltas . " piezas.",
        ':nombre_unidad' => $nombreUnidad,
        ':numero_economico' => $uInfo ? $uInfo['numero_economico'] : null,
        ':placas' => $uInfo ? $uInfo['placas'] : null,
        ':tipo_mantenimiento' => $tipoMantenimiento,
        ':responsable' => $responsableOriginal,
        ':costo_total' => $svc['costo_total'] ?? null,
        ':concepto' => $svc['concepto'] ?? 'Sin concepto'
    ]);

    // 1. Eliminar evidencias asociadas en BD (para asegurar cascada limpia)
    $stmtDelEvs = $pdo->prepare("DELETE FROM evidencias_servicios WHERE id_servicio = ?");
    $stmtDelEvs->execute([$id]);

    // 2. Eliminar refacciones asociadas primero
    $stmtDelRefs = $pdo->prepare("DELETE FROM servicio_refacciones WHERE id_servicio = ?");
    $stmtDelRefs->execute([$id]);
    
    // 3. Eliminar de servicios_mecanicos (defensa en profundidad: limita por centro)
    if ($centroFilter !== null && $centroFilter > 0) {
        $stmtDelSvc = $pdo->prepare("DELETE FROM servicios_mecanicos WHERE id_servicio = ? AND id_centro = ?");
        $stmtDelSvc->execute([$id, $centroFilter]);
    } else {
        $stmtDelSvc = $pdo->prepare("DELETE FROM servicios_mecanicos WHERE id_servicio = ? AND id_centro = ?");
        $stmtDelSvc->execute([$id, (int)$svc['id_centro']]);
    }
    
    $pdo->commit();

    // 4. Regenerar alertas preventivas si el mantenimiento eliminado era preventivo
    if ($tipoMantenimiento === 'preventivo') {
        try {
            require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
            generarAlertasMantenimientoPreventivo($pdo, $idUnidad);
        } catch (\Throwable $alertErr) {
            error_log("Error al procesar alertas tras eliminar: " . $alertErr->getMessage());
        }
    }

    // 5. Eliminar físicamente los archivos después del commit exitoso
    foreach ($filesToDelete as $filePath) {
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    successResponse('Mantenimiento eliminado correctamente de forma administrativa.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al realizar la eliminación administrativa del mantenimiento.', 500, 'Error interno del servidor');
}


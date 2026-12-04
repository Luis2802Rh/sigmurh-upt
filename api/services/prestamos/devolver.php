<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/notifications.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['estado']);

$idPrestamoInput = isset($data['id_prestamo']) ? (int)$data['id_prestamo'] : 0;
$idHerramientaInput = isset($data['id_herramienta']) ? (int)$data['id_herramienta'] : 0;

if ($idPrestamoInput <= 0 && $idHerramientaInput <= 0) {
    errorResponse('Faltan campos obligatorios: se requiere id_prestamo o id_herramienta.', 422);
}

$estado = $data['estado'];
allowedValue($estado, ['devuelta', 'danada', 'extraviada'], 'estado');
$estadoHerramienta = $estado === 'devuelta' ? 'disponible' : $estado;

// Normalizar campo de observaciones: acepta tanto 'observaciones' como 'observaciones_devolucion'
$observaciones = $data['observaciones_devolucion'] ?? $data['observaciones'] ?? null;

$idHerramienta = null; // para notificación post-commit
$idPrestamoReal = 0;

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    $prestamo = false;
    if ($idPrestamoInput > 0) {
        $prestamoStmt = $pdo->prepare("SELECT id_prestamo, id_herramienta, id_empleado, id_centro FROM prestamos_herramientas WHERE id_prestamo = :id AND estado = 'prestada' LIMIT 1 FOR UPDATE");
        $prestamoStmt->execute([':id' => $idPrestamoInput]);
        $prestamo = $prestamoStmt->fetch(PDO::FETCH_ASSOC);

        // Si el cliente envió también id_herramienta y no coincide con la del préstamo (p. ej. fallback móvil que envió id_herramienta como id_prestamo),
        // descartar esta coincidencia y buscar por id_herramienta.
        if ($prestamo && $idHerramientaInput > 0 && (int)$prestamo['id_herramienta'] !== $idHerramientaInput) {
            $prestamo = false;
        }
    }

    if (!$prestamo && $idHerramientaInput > 0) {
        $sqlByTool = "SELECT id_prestamo, id_herramienta, id_empleado, id_centro
                      FROM prestamos_herramientas
                      WHERE id_herramienta = :id_h AND estado = 'prestada'";
        $paramsByTool = [':id_h' => $idHerramientaInput];
        if ($centroFilter !== null && $centroFilter > 0) {
            $sqlByTool .= " AND id_centro = :id_c";
            $paramsByTool[':id_c'] = $centroFilter;
        }
        $sqlByTool .= " ORDER BY id_prestamo DESC LIMIT 1 FOR UPDATE";
        $stmtByTool = $pdo->prepare($sqlByTool);
        $stmtByTool->execute($paramsByTool);
        $prestamo = $stmtByTool->fetch(PDO::FETCH_ASSOC);
    }

    if (!$prestamo) {
        $pdo->rollBack();
        errorResponse('Préstamo no encontrado o ya cerrado.', 404);
    }

    $idPrestamoReal = (int)$prestamo['id_prestamo'];
    $idCentroPrestamo = (int)$prestamo['id_centro'];
    if ($centroFilter !== null && $centroFilter > 0 && $idCentroPrestamo !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para registrar una devolución de un préstamo de otro centro operativo.', 403);
    }

    // Bloquear también la fila de la herramienta para evitar condiciones de carrera
    $lockTool = $pdo->prepare("SELECT id_herramienta FROM herramientas WHERE id_herramienta = :id AND id_centro = :id_centro LIMIT 1 FOR UPDATE");
    $lockTool->execute([':id' => (int)$prestamo['id_herramienta'], ':id_centro' => $idCentroPrestamo]);

    $updatePrestamo = $pdo->prepare("UPDATE prestamos_herramientas
        SET estado = :estado, fecha_devolucion = NOW(), id_usuario_recibe = :id_usuario_recibe, observaciones_devolucion = :observaciones
        WHERE id_prestamo = :id_prestamo AND id_centro = :id_centro AND estado = 'prestada'");
    $updatePrestamo->execute([
        ':estado'             => $estado,
        ':id_usuario_recibe'  => $user['id_usuario'],
        ':observaciones'      => normalizeEmptyToNull($observaciones),
        ':id_prestamo'        => $idPrestamoReal,
        ':id_centro'          => $idCentroPrestamo
    ]);

    if ($updatePrestamo->rowCount() === 0) {
        $pdo->rollBack();
        errorResponse('El préstamo ya fue procesado previamente.', 409);
    }

    $updateHerramienta = $pdo->prepare("UPDATE herramientas SET estado = :estado WHERE id_herramienta = :id_herramienta AND id_centro = :id_centro");
    $updateHerramienta->execute([
        ':estado'         => $estadoHerramienta,
        ':id_herramienta' => $prestamo['id_herramienta'],
        ':id_centro'      => $idCentroPrestamo
    ]);

    $idHerramienta = $prestamo['id_herramienta'];

// Obtener nombre del empleado
    $empleadoNombre = consultarNombreEmpleado($pdo, $prestamo['id_empleado'] ?? null);

    // Obtener nombre de la herramienta
    $herramientaNombre = consultarNombreHerramienta($pdo, (int)$idHerramienta);

    // Registrar en movimientos_herramientas (DEVOLUCION_HERRAMIENTA)
    registrarMovimientoHerramienta($pdo, [
        'id_herramienta'    => (int)$idHerramienta,
        'id_usuario'        => $user['id_usuario'],
        'id_empleado'       => $prestamo['id_empleado'] ?? null,
        'tipo_movimiento'   => 'devolucion',
        'tipo_trazabilidad' => 'DEVOLUCION_HERRAMIENTA',
        'motivo'            => "Devolución de herramienta: $herramientaNombre",
        'observaciones'     => "Empleado: $empleadoNombre\nEstado recibido: " . ucfirst($estado) . "\nUsuario que recibe: " . ($user['nombre'] ?? 'Sistema') . "\nObservaciones devolución: " . ($observaciones ?? 'Ninguna'),
        'id_centro'         => $idCentroPrestamo
    ]);

    // Registrar CAMBIO_ESTADO_HERRAMIENTA (prestada → estado final)
    registrarMovimientoHerramienta($pdo, [
        'id_herramienta'    => (int)$idHerramienta,
        'id_usuario'        => $user['id_usuario'],
        'id_empleado'       => $prestamo['id_empleado'] ?? null,
        'tipo_movimiento'   => 'ajuste',
        'tipo_trazabilidad' => 'CAMBIO_ESTADO_HERRAMIENTA',
        'motivo'            => "Cambio de estado (Devolución): $herramientaNombre",
        'observaciones'     => "Estado anterior: Prestada\nEstado nuevo: " . ucfirst($estadoHerramienta) . "\nMotivo: Devolución registrada por $empleadoNombre",
        'id_centro'         => $idCentroPrestamo
    ]);

    // Si fue devuelta como dañada o extraviada → registrar evento específico
    if ($estadoHerramienta === 'danada' || $estadoHerramienta === 'extraviada') {
        $specificEventDev = ($estadoHerramienta === 'danada') ? 'HERRAMIENTA_DANADA' : 'HERRAMIENTA_EXTRAVIADA';
        registrarMovimientoHerramienta($pdo, [
            'id_herramienta'    => (int)$idHerramienta,
            'id_usuario'        => $user['id_usuario'],
            'id_empleado'       => $prestamo['id_empleado'] ?? null,
            'tipo_movimiento'   => 'ajuste',
            'tipo_trazabilidad' => $specificEventDev,
            'motivo'            => "$specificEventDev: $herramientaNombre",
            'observaciones'     => "Estado anterior: Prestada\nEstado nuevo: " . ucfirst($estadoHerramienta)
                . "\nEmpleado responsable: $empleadoNombre\nObservaciones: " . ($observaciones ?? 'Ninguna'),
            'id_centro'         => $idCentroPrestamo
        ]);
    }


    // Registrar en movimientos_empleados (DEVOLUCION_HERRAMIENTA para la bitácora de empleados)
    if (!empty($prestamo['id_empleado'])) {
        $stmtEmpSnap = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
        $stmtEmpSnap->execute([$prestamo['id_empleado']]);
        $eSnap = $stmtEmpSnap->fetch(PDO::FETCH_ASSOC);

        $stmtUsrSnap = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
        $stmtUsrSnap->execute([$user['id_usuario']]);
        $uSnap = $stmtUsrSnap->fetch(PDO::FETCH_ASSOC);

        $stmtToolSnap = $pdo->prepare("SELECT nombre, marca FROM herramientas WHERE id_herramienta = ?");
        $stmtToolSnap->execute([(int)$idHerramienta]);
        $tSnap = $stmtToolSnap->fetch(PDO::FETCH_ASSOC);

        $stmtAuditEmpDev = $pdo->prepare("INSERT INTO movimientos_empleados 
            (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
            VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'devolucion', 'DEVOLUCION_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)");
        $stmtAuditEmpDev->execute([
            ':id_empleado' => (int)$prestamo['id_empleado'],
            ':id_usuario' => $user['id_usuario'],
            ':nombre_usuario' => $uSnap['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
            ':rol_usuario' => $uSnap['rol'] ?? ($user['rol'] ?? 'administrador'),
            ':id_herramienta' => (int)$idHerramienta,
            ':motivo' => "Devolución de herramienta: " . ($tSnap['nombre'] ?? $herramientaNombre),
            ':observaciones' => "Devolución de préstamo recibida.\nEstado recibido: " . ucfirst($estado) . "\nUsuario recibe: " . ($uSnap['nombre'] ?? 'Sistema') . "\nObservaciones devolución: " . ($observaciones ?? 'Ninguna'),
            ':nombre_empleado' => $eSnap['nombre'] ?? $empleadoNombre,
            ':puesto' => $eSnap['puesto'] ?? null,
            ':telefono' => $eSnap['telefono'] ?? null,
            ':estado_empleado' => $eSnap['estado'] ?? 'activo',
            ':nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
            ':marca_herramienta' => $tSnap['marca'] ?? null,
            ':id_centro' => $idCentroPrestamo
        ]);
    }

    $pdo->commit();

    // Registrar evento operativo en MongoDB Atlas (post-commit)
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        $tipoEvDev = $estado === 'danada'
            ? 'HERRAMIENTA_DANADA'
            : ($estado === 'extraviada' ? 'HERRAMIENTA_EXTRAVIADA' : 'DEVOLUCION_HERRAMIENTA');
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => $idCentroPrestamo,
            'categoria'       => 'herramientas',
            'tipo_evento'     => $tipoEvDev,
            'idempotency_key' => "ev_devolucion_f3_{$idCentroPrestamo}_{$idPrestamoReal}",
            'actor'           => [
                'id_usuario' => (int)$user['id_usuario'],
                'nombre'     => $user['nombre'] ?? 'Usuario',
                'rol'        => $user['rol'] ?? 'mecanico',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => 'herramientas',
                'id_entidad'   => (int)$idHerramienta,
            ],
            'detalles' => [
                'id_prestamo'        => $idPrestamoReal,
                'id_herramienta'     => (int)$idHerramienta,
                'codigo_herramienta' => 'HERR-' . (int)$idHerramienta,
                'nombre_herramienta' => $herramientaNombre,
                'estado_devolucion'  => $estado,
                'estado_herramienta' => $estadoHerramienta,
                'id_empleado'        => $prestamo['id_empleado'] ? (int)$prestamo['id_empleado'] : null,
                'nombre_empleado'    => $empleadoNombre,
                'observaciones'      => $observaciones,
            ],
        ]);
    } catch (\Throwable $mongoErr) {
        error_log('[devolver.php] Aviso Mongo: ' . $mongoErr->getMessage());
    }
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[devolver.php] ' . $e->getMessage());
    errorResponse('Error al registrar devolución.', 500, 'Error interno del servidor');
}

// Sincronización de alertas post-commit (crea alerta si dañada/extraviada o auto-resuelve si volvió a disponible)
if ($idHerramienta !== null) {
    try {
        sincronizarAlertasHerramientas($pdo, $idCentroPrestamo);
    } catch (Exception $e) {
        error_log('[devolver.php] Error al sincronizar notificación: ' . $e->getMessage());
    }
}

successResponse('Devolución registrada correctamente.', [
    'id_prestamo'        => $idPrestamoReal,
    'id_herramienta'     => (int)$idHerramienta,
    'estado_prestamo'    => $estado,
    'estado_herramienta' => $estadoHerramienta,
    'fecha_devolucion'   => date('Y-m-d H:i:s'),
]);

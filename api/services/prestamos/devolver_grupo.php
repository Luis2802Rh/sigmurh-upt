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

$items = $data['items'] ?? null;
$idGrupo = $data['id_grupo_prestamo'] ?? null;

if (empty($items) && empty($idGrupo)) {
    errorResponse('Debe especificar un id_grupo_prestamo o una lista de ítems para devolver.', 422);
}

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    // Si se envió un id_grupo_prestamo sin lista detallada de ítems, obtener los préstamos pendientes del grupo
    if (empty($items) && !empty($idGrupo)) {
        $estadoGlobal = $data['estado'] ?? 'devuelta';
        allowedValue($estadoGlobal, ['devuelta', 'danada', 'extraviada'], 'estado');
        $obsGlobal = $data['observaciones_devolucion'] ?? $data['observaciones'] ?? null;

        $stmtGrp = $pdo->prepare("SELECT id_prestamo FROM prestamos_herramientas WHERE id_grupo_prestamo = ? AND estado = 'prestada' FOR UPDATE");
        $stmtGrp->execute([$idGrupo]);
        $rowsGrp = $stmtGrp->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rowsGrp)) {
            $pdo->rollBack();
            errorResponse('No se encontraron préstamos pendientes para el grupo especificado.', 404);
        }

        $items = [];
        foreach ($rowsGrp as $r) {
            $items[] = [
                'id_prestamo' => (int)$r['id_prestamo'],
                'estado' => $estadoGlobal,
                'observaciones' => $obsGlobal
            ];
        }
    }

    $devolucionesProcesadas = [];
    $eventosMongoPendientes = [];
    $hasAlerts = false;

    // Obtener datos del usuario que recibe
    $uSnap = consultarSnapshotUsuario($pdo, (int)$user['id_usuario']);
    $userName = $uSnap['nombre'] ?? ($user['nombre'] ?? 'Sistema');
    $userRol = $uSnap['rol'] ?? ($user['rol'] ?? 'administrador');

    foreach ($items as $item) {
        $idPrestamo = (int)($item['id_prestamo'] ?? 0);
        $estado = $item['estado'] ?? 'devuelta';
        allowedValue($estado, ['devuelta', 'danada', 'extraviada'], 'estado');
        $estadoHerramienta = $estado === 'devuelta' ? 'disponible' : $estado;
        $obsDev = normalizeEmptyToNull($item['observaciones_devolucion'] ?? $item['observaciones'] ?? null);

        if ($idPrestamo <= 0) continue;

        // Consultar préstamo
        $stmtP = $pdo->prepare("SELECT id_herramienta, id_empleado, id_centro, id_grupo_prestamo FROM prestamos_herramientas WHERE id_prestamo = ? AND estado = 'prestada' FOR UPDATE");
        $stmtP->execute([$idPrestamo]);
        $pRow = $stmtP->fetch(PDO::FETCH_ASSOC);

        if (!$pRow) {
            $pdo->rollBack();
            errorResponse("El préstamo ID {$idPrestamo} no existe o ya se encuentra devuelto.", 404);
        }

        $hCentro = (int)$pRow['id_centro'];
        if ($centroFilter !== null && $centroFilter > 0 && $hCentro !== $centroFilter) {
            $pdo->rollBack();
            errorResponse("No tienes permiso para registrar devoluciones del centro operativo {$hCentro}.", 403);
        }

        // Actualizar préstamo (verificando estado = 'prestada' para concurrencia)
        $stmtUpdP = $pdo->prepare("UPDATE prestamos_herramientas 
            SET estado = :estado, fecha_devolucion = NOW(), id_usuario_recibe = :id_recibe, observaciones_devolucion = :obs
            WHERE id_prestamo = :id AND id_centro = :id_centro AND estado = 'prestada'");
        $stmtUpdP->execute([
            ':estado' => $estado,
            ':id_recibe' => $user['id_usuario'],
            ':obs' => $obsDev,
            ':id' => $idPrestamo,
            ':id_centro' => $hCentro
        ]);

        if ($stmtUpdP->rowCount() === 0) {
            $pdo->rollBack();
            errorResponse("El préstamo ID {$idPrestamo} ya fue procesado previamente.", 409);
        }

        // Actualizar herramienta
        $stmtUpdH = $pdo->prepare("UPDATE herramientas SET estado = :estado WHERE id_herramienta = :id AND id_centro = :id_centro");
        $stmtUpdH->execute([
            ':estado' => $estadoHerramienta,
            ':id' => $pRow['id_herramienta'],
            ':id_centro' => $hCentro
        ]);

        // Datos complementarios para trazabilidad
        $empRow = consultarSnapshotEmpleado($pdo, (int)$pRow['id_empleado']);
        $empNombre = $empRow['nombre'] ?? 'Desconocido';

        $toolRow = consultarSnapshotHerramienta($pdo, (int)$pRow['id_herramienta']);
        $toolNombre = $toolRow['nombre'] ?? 'Herramienta';
        $toolMarca = $toolRow['marca'] ?? null;

        // Audit movimientos_herramientas (DEVOLUCION_HERRAMIENTA)
        registrarMovimientoHerramienta($pdo, [
            'id_herramienta'    => (int)$pRow['id_herramienta'],
            'id_usuario'        => $user['id_usuario'],
            'id_empleado'       => $pRow['id_empleado'] ?? null,
            'tipo_movimiento'   => 'devolucion',
            'tipo_trazabilidad' => 'DEVOLUCION_HERRAMIENTA',
            'motivo'            => "Devolución de herramienta: $toolNombre",
            'observaciones'     => "Empleado: $empNombre\nEstado recibido: " . ucfirst($estado) . "\nUsuario que recibe: $userName\nObservaciones devolución: " . ($obsDev ?? 'Ninguna'),
            'id_centro'         => $hCentro
        ]);

        // Audit CAMBIO_ESTADO_HERRAMIENTA
        registrarMovimientoHerramienta($pdo, [
            'id_herramienta'    => (int)$pRow['id_herramienta'],
            'id_usuario'        => $user['id_usuario'],
            'id_empleado'       => $pRow['id_empleado'] ?? null,
            'tipo_movimiento'   => 'ajuste',
            'tipo_trazabilidad' => 'CAMBIO_ESTADO_HERRAMIENTA',
            'motivo'            => "Cambio de estado (Devolución): $toolNombre",
            'observaciones'     => "Estado anterior: Prestada\nEstado nuevo: " . ucfirst($estadoHerramienta) . "\nDevuelta por: $empNombre",
            'id_centro'         => $hCentro
        ]);

        // Si fue dañada o extraviada -> evento específico y alerta
        if ($estadoHerramienta === 'danada' || $estadoHerramienta === 'extraviada') {
            $hasAlerts = true;
            $specificEvent = ($estadoHerramienta === 'danada') ? 'HERRAMIENTA_DANADA' : 'HERRAMIENTA_EXTRAVIADA';
            registrarMovimientoHerramienta($pdo, [
                'id_herramienta'    => (int)$pRow['id_herramienta'],
                'id_usuario'        => $user['id_usuario'],
                'id_empleado'       => $pRow['id_empleado'] ?? null,
                'tipo_movimiento'   => 'ajuste',
                'tipo_trazabilidad' => $specificEvent,
                'motivo'            => "$specificEvent: $toolNombre",
                'observaciones'     => "Estado anterior: Prestada\nEstado nuevo: " . ucfirst($estadoHerramienta) . "\nEmpleado responsable: $empNombre\nObservaciones: " . ($obsDev ?? 'Ninguna'),
                'id_centro'         => $hCentro
            ]);
        }

        // Audit movimientos_empleados
        if (!empty($pRow['id_empleado'])) {
            registrarMovimientoEmpleado($pdo, [
                'id_empleado'        => (int)$pRow['id_empleado'],
                'id_usuario'         => $user['id_usuario'],
                'nombre_usuario'     => $userName,
                'rol_usuario'        => $userRol,
                'id_herramienta'     => (int)$pRow['id_herramienta'],
                'tipo_movimiento'    => 'devolucion',
                'tipo_trazabilidad'  => 'DEVOLUCION_HERRAMIENTA',
                'motivo'             => "Devolución de herramienta: $toolNombre",
                'observaciones'      => "Devolución recibida.\nEstado recibido: " . ucfirst($estado) . "\nUsuario recibe: $userName\nObservaciones: " . ($obsDev ?? 'Ninguna'),
                'nombre_empleado'    => $empNombre,
                'puesto'             => $empRow['puesto'] ?? null,
                'telefono'           => $empRow['telefono'] ?? null,
                'estado_empleado'    => $empRow['estado'] ?? 'activo',
                'nombre_herramienta' => $toolNombre,
                'marca_herramienta'  => $toolMarca,
                'id_centro'          => $hCentro
            ]);
        }

        $devolucionesProcesadas[] = $idPrestamo;
        $eventosMongoPendientes[] = [
            'id_centro'          => $hCentro,
            'id_prestamo'        => $idPrestamo,
            'id_herramienta'     => (int)$pRow['id_herramienta'],
            'nombre_herramienta' => $toolNombre,
            'estado_devolucion'  => $estado,
            'estado_herramienta' => $estadoHerramienta,
            'id_empleado'        => !empty($pRow['id_empleado']) ? (int)$pRow['id_empleado'] : null,
            'nombre_empleado'    => $empNombre,
            'observaciones'      => $obsDev,
        ];
    }

    $pdo->commit();

    // Registrar eventos operativos en MongoDB Atlas (post-commit)
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        foreach ($eventosMongoPendientes as $evItem) {
            $tipoEvDev = $evItem['estado_devolucion'] === 'danada'
                ? 'HERRAMIENTA_DANADA'
                : ($evItem['estado_devolucion'] === 'extraviada' ? 'HERRAMIENTA_EXTRAVIADA' : 'DEVOLUCION_HERRAMIENTA');
            SigmurhMongo::registrarEventoOperativo($pdo, [
                'id_centro'       => $evItem['id_centro'],
                'categoria'       => 'herramientas',
                'tipo_evento'     => $tipoEvDev,
                'idempotency_key' => "ev_devolucion_f3_{$evItem['id_centro']}_{$evItem['id_prestamo']}",
                'actor'           => [
                    'id_usuario' => (int)$user['id_usuario'],
                    'nombre'     => $userName,
                    'rol'        => $userRol,
                ],
                'referencia_relacional' => [
                    'tipo_entidad' => 'herramientas',
                    'id_entidad'   => $evItem['id_herramienta'],
                ],
                'detalles' => [
                    'id_prestamo'        => $evItem['id_prestamo'],
                    'id_herramienta'     => $evItem['id_herramienta'],
                    'codigo_herramienta' => 'HERR-' . $evItem['id_herramienta'],
                    'nombre_herramienta' => $evItem['nombre_herramienta'],
                    'estado_devolucion'  => $evItem['estado_devolucion'],
                    'estado_herramienta' => $evItem['estado_herramienta'],
                    'id_empleado'        => $evItem['id_empleado'],
                    'nombre_empleado'    => $evItem['nombre_empleado'],
                    'observaciones'      => $evItem['observaciones'],
                ],
            ]);
        }
    } catch (\Throwable $mongoErr) {
        error_log('[devolver_grupo.php] Aviso Mongo: ' . $mongoErr->getMessage());
    }

    try {
        sincronizarAlertasHerramientas($pdo, $centroFilter > 0 ? $centroFilter : null);
    } catch (\Throwable $alertErr) {
        error_log('[devolver_grupo.php] Error al sincronizar alertas: ' . $alertErr->getMessage());
    }

    successResponse('Devolución del grupo procesada correctamente.', [
        'total_procesadas' => count($devolucionesProcesadas),
        'id_prestamos' => $devolucionesProcesadas
    ]);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[devolver_grupo.php] ' . $e->getMessage());
    errorResponse('Error al registrar la devolución del grupo.', 500);
}

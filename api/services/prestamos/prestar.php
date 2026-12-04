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
requireFields($data, ['id_herramienta']);
$idHerramienta = requirePositiveInt($data['id_herramienta'], 'id_herramienta');
$idEmpleadoVal = optionalPositiveInt($data['id_empleado'] ?? null, 'id_empleado');
$fechaPrestamoInput = optionalValidDate($data['fecha_prestamo'] ?? null, 'fecha_prestamo');

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    if ($centroFilter !== null) {
        $check = $pdo->prepare("SELECT estado, id_centro, nombre FROM herramientas WHERE id_herramienta = :id AND id_centro = :id_centro LIMIT 1 FOR UPDATE");
        $check->execute([':id' => (int)$data['id_herramienta'], ':id_centro' => $centroFilter]);
    } else {
        $check = $pdo->prepare("SELECT estado, id_centro, nombre FROM herramientas WHERE id_herramienta = :id LIMIT 1 FOR UPDATE");
        $check->execute([':id' => (int)$data['id_herramienta']]);
    }
    $herramienta = $check->fetch();

    if (!$herramienta) {
        $pdo->rollBack();
        errorResponse('Herramienta no encontrada o sin permisos.', 404);
    }

    $id_centro_herramienta = (int)$herramienta['id_centro'];

    if ($centroFilter !== null && $centroFilter > 0 && $id_centro_herramienta !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para prestar una herramienta de otro centro operativo.', 403);
    }

    if (!empty($data['id_empleado'])) {
        $stmtCheckEmp = $pdo->prepare("SELECT id_centro, estado FROM empleados WHERE id_empleado = ? LIMIT 1 FOR UPDATE");
        $stmtCheckEmp->execute([(int)$data['id_empleado']]);
        $empRow = $stmtCheckEmp->fetch(PDO::FETCH_ASSOC);
        if (!$empRow) {
            $pdo->rollBack();
            errorResponse('El empleado especificado no existe.', 404);
        }
        if ($empRow['estado'] !== 'activo') {
            $pdo->rollBack();
            errorResponse('El empleado especificado se encuentra inactivo y no puede recibir herramientas.', 409);
        }
        if ((int)$empRow['id_centro'] !== $id_centro_herramienta) {
            $pdo->rollBack();
            errorResponse('No se puede registrar el préstamo porque el empleado y la herramienta pertenecen a centros operativos distintos.', 403);
        }
    }

    // Verificar que no exista un préstamo abierto activo en prestamos_herramientas para esta unidad física
    $stmtOpenLoan = $pdo->prepare("SELECT id_prestamo FROM prestamos_herramientas WHERE id_herramienta = :id AND estado = 'prestada' LIMIT 1 FOR UPDATE");
    $stmtOpenLoan->execute([':id' => (int)$data['id_herramienta']]);
    if ($stmtOpenLoan->fetchColumn()) {
        $pdo->rollBack();
        errorResponse('La herramienta ya cuenta con un préstamo activo pendiente de devolución.', 409);
    }

    if ($herramienta['estado'] !== 'disponible') {
        $pdo->rollBack();
        errorResponse('La herramienta no está disponible para préstamo.', 409);
    }

    $fechaPrestamo = $fechaPrestamoInput ? ($fechaPrestamoInput . ' ' . date('H:i:s')) : date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("INSERT INTO prestamos_herramientas
        (id_herramienta, id_empleado, id_usuario_entrega, estado, observaciones_prestamo, fecha_prestamo, id_centro)
        VALUES (:id_herramienta, :id_empleado, :id_usuario_entrega, 'prestada', :observaciones_prestamo, :fecha_prestamo, :id_centro)");
    $stmt->execute([
        ':id_herramienta' => (int)$data['id_herramienta'],
        ':id_empleado' => normalizeEmptyToNull($data['id_empleado'] ?? null),
        ':id_usuario_entrega' => $user['id_usuario'],
        ':observaciones_prestamo' => normalizeEmptyToNull($data['observaciones_prestamo'] ?? null),
        ':fecha_prestamo' => $fechaPrestamo,
        ':id_centro' => $id_centro_herramienta,
    ]);

    $idPrestamo = (int)$pdo->lastInsertId();

    $update = $pdo->prepare("UPDATE herramientas SET estado = 'prestada' WHERE id_herramienta = :id");
    $update->execute([':id' => (int)$data['id_herramienta']]);

    // Obtener nombre del empleado
    $empleadoNombre = consultarNombreEmpleado($pdo, $data['id_empleado'] ?? null);

    // Obtener nombre de la herramienta
    $herramientaNombre = consultarNombreHerramienta($pdo, (int)$data['id_herramienta']);

    // Registrar en movimientos_herramientas (PRESTAMO_HERRAMIENTA)
    registrarMovimientoHerramienta($pdo, [
        'id_herramienta'    => (int)$data['id_herramienta'],
        'id_usuario'        => $user['id_usuario'],
        'id_empleado'       => $data['id_empleado'] ?? null,
        'tipo_movimiento'   => 'prestamo',
        'tipo_trazabilidad' => 'PRESTAMO_HERRAMIENTA',
        'motivo'            => "Préstamo de herramienta: $herramientaNombre",
        'observaciones'     => "Empleado: $empleadoNombre\nFecha préstamo: $fechaPrestamo\nUsuario que entrega: " . ($user['nombre'] ?? 'Sistema') . "\nObservaciones: " . ($data['observaciones_prestamo'] ?? 'Ninguna'),
        'id_centro'         => $id_centro_herramienta
    ]);

    // Registrar en movimientos_herramientas (CAMBIO_ESTADO_HERRAMIENTA: disponible -> prestada)
    registrarMovimientoHerramienta($pdo, [
        'id_herramienta'    => (int)$data['id_herramienta'],
        'id_usuario'        => $user['id_usuario'],
        'id_empleado'       => $data['id_empleado'] ?? null,
        'tipo_movimiento'   => 'ajuste',
        'tipo_trazabilidad' => 'CAMBIO_ESTADO_HERRAMIENTA',
        'motivo'            => "Cambio de estado (Préstamo): $herramientaNombre",
        'observaciones'     => "Estado anterior: Disponible\nEstado nuevo: Prestada\nMotivo: Préstamo registrado a $empleadoNombre",
        'id_centro'        => $id_centro_herramienta
    ]);

    // Registrar en movimientos_empleados (PRESTAMO_HERRAMIENTA para la bitácora de empleados)
    $idEmp = normalizeEmptyToNull($data['id_empleado'] ?? null);
    if ($idEmp !== null) {
        $eSnap = consultarSnapshotEmpleado($pdo, (int)$idEmp);
        $uSnap = consultarSnapshotUsuario($pdo, (int)$user['id_usuario']);
        $tSnap = consultarSnapshotHerramienta($pdo, (int)$data['id_herramienta']);

        registrarMovimientoEmpleado($pdo, [
            'id_empleado'        => $idEmp,
            'id_usuario'         => $user['id_usuario'],
            'nombre_usuario'     => $uSnap['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
            'rol_usuario'        => $uSnap['rol'] ?? ($user['rol'] ?? 'administrador'),
            'id_herramienta'     => (int)$data['id_herramienta'],
            'tipo_movimiento'    => 'prestamo',
            'tipo_trazabilidad'  => 'PRESTAMO_HERRAMIENTA',
            'motivo'             => "Préstamo de herramienta: " . ($tSnap['nombre'] ?? $herramientaNombre),
            'observaciones'      => "Herramienta facilitada en préstamo temporal al empleado.\nFecha préstamo: $fechaPrestamo\nUsuario entrega: " . ($uSnap['nombre'] ?? 'Sistema') . "\nObservaciones: " . ($data['observaciones_prestamo'] ?? 'Ninguna'),
            'nombre_empleado'    => $eSnap['nombre'] ?? $empleadoNombre,
            'puesto'             => $eSnap['puesto'] ?? null,
            'telefono'           => $eSnap['telefono'] ?? null,
            'estado_empleado'    => $eSnap['estado'] ?? 'activo',
            'nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
            'marca_herramienta'  => $tSnap['marca'] ?? null,
            'id_centro'          => $id_centro_herramienta
        ]);
    }

    $pdo->commit();

    // Registrar evento operativo en MongoDB Atlas (post-commit)
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => $id_centro_herramienta,
            'categoria'       => 'herramientas',
            'tipo_evento'     => 'PRESTAMO_HERRAMIENTA',
            'idempotency_key' => "ev_prestamo_f3_{$id_centro_herramienta}_{$idPrestamo}",
            'actor'           => [
                'id_usuario' => (int)$user['id_usuario'],
                'nombre'     => $user['nombre'] ?? 'Usuario',
                'rol'        => $user['rol'] ?? 'mecanico',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => 'herramientas',
                'id_entidad'   => (int)$data['id_herramienta'],
            ],
            'detalles' => [
                'id_prestamo'        => $idPrestamo,
                'id_herramienta'     => (int)$data['id_herramienta'],
                'codigo_herramienta' => 'HERR-' . (int)$data['id_herramienta'],
                'nombre_herramienta' => $herramientaNombre,
                'id_empleado'        => $idEmp ? (int)$idEmp : null,
                'nombre_empleado'    => $empleadoNombre,
                'fecha_prestamo'     => $fechaPrestamo,
                'observaciones'      => $data['observaciones_prestamo'] ?? null,
            ],
        ]);
    } catch (\Throwable $mongoErr) {
        error_log("Aviso Mongo en prestar.php: " . $mongoErr->getMessage());
    }

    successResponse('Préstamo registrado correctamente.', ['id_prestamo' => $idPrestamo], 201);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar préstamo.', 500, 'Error interno del servidor');
}

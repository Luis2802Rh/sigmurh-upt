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
$centroId = requireCentroContext($user);

requireFields($data, ['id_herramienta']);
$idHerramienta = requirePositiveInt($data['id_herramienta'], 'id_herramienta');
// Puede venir 'id_empleado' o un objeto 'nuevo_empleado' con 'nombre', 'cargo'

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    $id_empleado = null;
    $empleadoNombre = '';

    if (isset($data['id_empleado']) && $data['id_empleado'] !== '' && $data['id_empleado'] !== null) {
        $id_empleado = requirePositiveInt($data['id_empleado'], 'id_empleado');
        $stmtChkEmp = $pdo->prepare("SELECT nombre, estado, id_centro FROM empleados WHERE id_empleado = :id LIMIT 1 FOR UPDATE");
        $stmtChkEmp->execute([':id' => $id_empleado]);
        $empCheck = $stmtChkEmp->fetch(PDO::FETCH_ASSOC);
        if (!$empCheck) {
            throw new Exception("El empleado especificado no existe.", 404);
        }
        if ($empCheck['estado'] !== 'activo') {
            throw new Exception("El empleado especificado se encuentra inactivo.", 409);
        }
        if ((int)$empCheck['id_centro'] !== (int)$centroId) {
            throw new Exception("No se puede registrar el préstamo: el empleado pertenece a otro centro operativo.", 403);
        }
        $empleadoNombre = $empCheck['nombre'];
    } elseif (!empty($data['nuevo_empleado']) && !empty($data['nuevo_empleado']['nombre'])) {
        // Registrar empleado on-the-fly (en el centro operativo de la sesión)
        $stmtEmp = $pdo->prepare("INSERT INTO empleados (nombre, puesto, estado, id_centro) VALUES (:nombre, :puesto, 'activo', :id_centro)");
        $stmtEmp->execute([
            ':nombre' => trim($data['nuevo_empleado']['nombre']),
            ':puesto' => trim($data['nuevo_empleado']['cargo'] ?? ''),
            ':id_centro' => $centroId
        ]);
        $id_empleado = (int)$pdo->lastInsertId();
        $empleadoNombre = trim($data['nuevo_empleado']['nombre']);
    } else {
        throw new Exception("Se requiere id_empleado o datos de nuevo_empleado.");
    }

    // Verificar herramienta del centro operativo de la sesión (fail-closed)
    $check = $pdo->prepare("SELECT estado, id_centro, nombre FROM herramientas WHERE id_herramienta = :id AND id_centro = :id_centro LIMIT 1 FOR UPDATE");
    $check->execute([':id' => (int)$data['id_herramienta'], ':id_centro' => $centroId]);
    $herramienta = $check->fetch();

    if (!$herramienta) {
        throw new Exception("Herramienta no encontrada en tu centro operativo.", 404);
    }
    $stmtOpenLoan = $pdo->prepare("SELECT id_prestamo FROM prestamos_herramientas WHERE id_herramienta = :id AND estado = 'prestada' LIMIT 1 FOR UPDATE");
    $stmtOpenLoan->execute([':id' => (int)$data['id_herramienta']]);
    if ($stmtOpenLoan->fetchColumn()) {
        throw new Exception("La herramienta ya cuenta con un préstamo activo pendiente de devolución.", 409);
    }
    if ($herramienta['estado'] !== 'disponible') {
        throw new Exception("La herramienta no está disponible para préstamo.", 409);
    }

    $id_centro_herramienta = (int)$herramienta['id_centro'];
    $herramientaNombre = $herramienta['nombre'];

    // Registrar préstamo
    $fechaPrestamo = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("INSERT INTO prestamos_herramientas (id_herramienta, id_empleado, id_usuario_entrega, estado, observaciones_prestamo, fecha_prestamo, id_centro) VALUES (:id_herramienta, :id_empleado, :id_usuario_entrega, 'prestada', :observaciones, :fecha_prestamo, :id_centro)");
    $stmt->execute([
        ':id_herramienta' => (int)$data['id_herramienta'],
        ':id_empleado' => $id_empleado,
        ':id_usuario_entrega' => $user['id_usuario'],
        ':observaciones' => normalizeEmptyToNull($data['observaciones'] ?? null),
        ':fecha_prestamo' => $fechaPrestamo,
        ':id_centro' => $id_centro_herramienta
    ]);

    $id_prestamo = (int)$pdo->lastInsertId();

    $update = $pdo->prepare("UPDATE herramientas SET estado = 'prestada' WHERE id_herramienta = :id");
    $update->execute([':id' => (int)$data['id_herramienta']]);

    // Trazabilidad: movimientos_herramientas (PRESTAMO_HERRAMIENTA)
    $stmtAuditPrestamo = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'prestamo', 'PRESTAMO_HERRAMIENTA', :motivo, :observaciones, :id_centro)");
    $stmtAuditPrestamo->execute([
        ':id_herramienta' => (int)$data['id_herramienta'],
        ':id_usuario' => $user['id_usuario'],
        ':id_empleado' => $id_empleado,
        ':motivo' => "Préstamo rápido de herramienta: $herramientaNombre",
        ':observaciones' => "Empleado: " . ($empleadoNombre ?: $id_empleado) . "\nFecha préstamo: $fechaPrestamo\nUsuario que entrega: " . ($user['nombre'] ?? 'Sistema'),
        ':id_centro' => $id_centro_herramienta
    ]);

    // Trazabilidad: movimientos_herramientas (CAMBIO_ESTADO_HERRAMIENTA: disponible -> prestada)
    $stmtAuditEstado = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, 'ajuste', 'CAMBIO_ESTADO_HERRAMIENTA', :motivo, :observaciones, :id_centro)");
    $stmtAuditEstado->execute([
        ':id_herramienta' => (int)$data['id_herramienta'],
        ':id_usuario' => $user['id_usuario'],
        ':id_empleado' => $id_empleado,
        ':motivo' => "Cambio de estado (Préstamo): $herramientaNombre",
        ':observaciones' => "Estado anterior: Disponible\nEstado nuevo: Prestada\nMotivo: Préstamo rápido registrado",
        ':id_centro' => $id_centro_herramienta
    ]);

    // Trazabilidad: movimientos_empleados (bitácora del empleado)
    $stmtEmpSnap = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
    $stmtEmpSnap->execute([$id_empleado]);
    $eSnap = $stmtEmpSnap->fetch(PDO::FETCH_ASSOC);

    $stmtUsrSnap = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmtUsrSnap->execute([$user['id_usuario']]);
    $uSnap = $stmtUsrSnap->fetch(PDO::FETCH_ASSOC);

    $stmtToolSnap = $pdo->prepare("SELECT nombre, marca FROM herramientas WHERE id_herramienta = ?");
    $stmtToolSnap->execute([(int)$data['id_herramienta']]);
    $tSnap = $stmtToolSnap->fetch(PDO::FETCH_ASSOC);

    $stmtAuditEmpPrestamo = $pdo->prepare("INSERT INTO movimientos_empleados 
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, 'prestamo', 'PRESTAMO_HERRAMIENTA', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)");
    $stmtAuditEmpPrestamo->execute([
        ':id_empleado' => $id_empleado,
        ':id_usuario' => $user['id_usuario'],
        ':nombre_usuario' => $uSnap['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
        ':rol_usuario' => $uSnap['rol'] ?? ($user['rol'] ?? 'administrador'),
        ':id_herramienta' => (int)$data['id_herramienta'],
        ':motivo' => "Préstamo rápido de herramienta: " . ($tSnap['nombre'] ?? $herramientaNombre),
        ':observaciones' => "Herramienta facilitada en préstamo temporal al empleado.\nFecha préstamo: $fechaPrestamo\nUsuario entrega: " . ($uSnap['nombre'] ?? 'Sistema'),
        ':nombre_empleado' => $eSnap['nombre'] ?? $empleadoNombre,
        ':puesto' => $eSnap['puesto'] ?? null,
        ':telefono' => $eSnap['telefono'] ?? null,
        ':estado_empleado' => $eSnap['estado'] ?? 'activo',
        ':nombre_herramienta' => $tSnap['nombre'] ?? $herramientaNombre,
        ':marca_herramienta' => $tSnap['marca'] ?? null,
        ':id_centro' => $id_centro_herramienta
    ]);

    $pdo->commit();

    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => $id_centro_herramienta,
            'categoria'       => 'herramientas',
            'tipo_evento'     => 'PRESTAMO_HERRAMIENTA',
            'idempotency_key' => "ev_prestamo_rapido_f3_{$id_centro_herramienta}_{$id_prestamo}",
            'actor'           => [
                'id_usuario'  => (int)$user['id_usuario'],
                'nombre'      => $user['nombre'] ?? 'Usuario',
                'rol'         => $user['rol'] ?? 'mecanico',
                'dispositivo' => 'flutter_android',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => 'herramientas',
                'id_entidad'   => (int)$data['id_herramienta'],
            ],
            'detalles' => [
                'id_prestamo'        => $id_prestamo,
                'id_herramienta'     => (int)$data['id_herramienta'],
                'codigo_herramienta' => 'HERR-' . (int)$data['id_herramienta'],
                'nombre_herramienta' => $herramientaNombre,
                'id_empleado'        => $id_empleado,
                'nombre_empleado'    => $eSnap['nombre'] ?? $empleadoNombre,
                'fecha_prestamo'     => $fechaPrestamo,
            ],
        ]);
    } catch (\Throwable $mongoErr) {
        error_log("Aviso Mongo en prestamo_rapido.php: " . $mongoErr->getMessage());
    }

    successResponse('Préstamo rápido registrado.', ['id_prestamo' => $id_prestamo, 'id_empleado' => $id_empleado], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error SQL en prestamo_rapido.php: " . $e->getMessage());
    errorResponse('Error al registrar el préstamo rápido.', 500);
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $code = $e->getCode() ?: 500;
    if ($code < 400 || $code > 599) $code = 400;
    errorResponse($e->getMessage(), $code);
}

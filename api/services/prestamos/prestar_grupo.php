<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);

requireFields($data, ['id_herramientas', 'id_empleado']);

$idHerramientas = $data['id_herramientas'];
if (!is_array($idHerramientas) || empty($idHerramientas)) {
    errorResponse('Debe especificar al menos una herramienta para realizar el préstamo múltiple.', 422);
}

// Eliminar duplicados en el array de entrada
$idHerramientas = array_values(array_unique(array_map('intval', $idHerramientas)));
$idEmpleado = (int)$data['id_empleado'];
$observaciones = normalizeEmptyToNull($data['observaciones_prestamo'] ?? $data['observaciones'] ?? null);

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    // 1. Validar existencia, estado y centro del empleado
    $stmtEmp = $pdo->prepare("SELECT id_empleado, nombre, puesto, telefono, estado, id_centro FROM empleados WHERE id_empleado = ? AND estado = 'activo' FOR UPDATE");
    $stmtEmp->execute([$idEmpleado]);
    $empRow = $stmtEmp->fetch(PDO::FETCH_ASSOC);

    if (!$empRow) {
        $pdo->rollBack();
        errorResponse('El empleado especificado no existe o no se encuentra activo.', 404);
    }

    $empCentro = (int)$empRow['id_centro'];
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && $empCentro !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No se puede procesar el préstamo: el empleado pertenece a otro centro operativo.', 403);
    }

    // Usar el id_centro validado del contexto / empleado
    $hCentro = $empCentro;

    // 2. Bloquear y validar individualmente TODAS las herramientas antes de realizar modificaciones
    $toolsMap = [];
    foreach ($idHerramientas as $hId) {
        if ($hId <= 0) continue;
        $stmtTool = $pdo->prepare("SELECT id_herramienta, nombre, marca, medida, estado, id_centro FROM herramientas WHERE id_herramienta = ? FOR UPDATE");
        $stmtTool->execute([$hId]);
        $tRow = $stmtTool->fetch(PDO::FETCH_ASSOC);

        if (!$tRow) {
            $pdo->rollBack();
            errorResponse("La herramienta ID {$hId} no existe en el sistema.", 404);
        }

        if ((int)$tRow['id_centro'] !== $hCentro) {
            $pdo->rollBack();
            errorResponse("La herramienta '{$tRow['nombre']}' pertenece a un centro operativo distinto.", 403);
        }

        $stmtOpenGrp = $pdo->prepare("SELECT id_prestamo FROM prestamos_herramientas WHERE id_herramienta = ? AND estado = 'prestada' LIMIT 1 FOR UPDATE");
        $stmtOpenGrp->execute([$hId]);
        if ($stmtOpenGrp->fetchColumn()) {
            $pdo->rollBack();
            errorResponse("No se pudo completar el préstamo: la herramienta '{$tRow['nombre']}' ya cuenta con un préstamo activo.", 409);
        }

        if ($tRow['estado'] !== 'disponible') {
            $pdo->rollBack();
            errorResponse("No se pudo completar el préstamo: la herramienta '{$tRow['nombre']}' ya no está disponible (Estado actual: " . ucfirst($tRow['estado']) . ").", 409);
        }

        $toolsMap[$hId] = $tRow;
    }

    if (empty($toolsMap)) {
        $pdo->rollBack();
        errorResponse('No se encontraron herramientas válidas para prestar.', 422);
    }

    // Generar un id_grupo_prestamo único para asociar este préstamo en lote
    $idGrupo = 'GRP_' . uniqid() . '_' . time();
    $fechaPrestamo = !empty($data['fecha_prestamo']) ? $data['fecha_prestamo'] . ' ' . date('H:i:s') : date('Y-m-d H:i:s');
    
    // Obtener datos del usuario que entrega
    $uSnap = consultarSnapshotUsuario($pdo, (int)$user['id_usuario']);
    $userName = $uSnap['nombre'] ?? ($user['nombre'] ?? 'Sistema');
    $userRol = $uSnap['rol'] ?? ($user['rol'] ?? 'administrador');

    $prestamosCreados = [];

    // 3. Procesar atómicamente cada herramienta del grupo
    foreach ($toolsMap as $hId => $tRow) {
        $hNombre = $tRow['nombre'];
        $hMarca = $tRow['marca'] ?? null;

        // A) Insertar registro en prestamos_herramientas
        $stmtInsPrestamo = $pdo->prepare("INSERT INTO prestamos_herramientas
            (id_herramienta, id_empleado, id_usuario_entrega, estado, observaciones_prestamo, fecha_prestamo, id_centro, id_grupo_prestamo)
            VALUES (:id_herramienta, :id_empleado, :id_usuario_entrega, 'prestada', :observaciones, :fecha, :id_centro, :id_grupo)");
        $stmtInsPrestamo->execute([
            ':id_herramienta' => $hId,
            ':id_empleado' => $idEmpleado,
            ':id_usuario_entrega' => $user['id_usuario'],
            ':observaciones' => $observaciones,
            ':fecha' => $fechaPrestamo,
            ':id_centro' => $hCentro,
            ':id_grupo' => $idGrupo
        ]);
        $idPrestamo = (int)$pdo->lastInsertId();
        $prestamosCreados[] = $idPrestamo;

        // B) Actualizar estado de herramienta
        $stmtUpdTool = $pdo->prepare("UPDATE herramientas SET estado = 'prestada' WHERE id_herramienta = ?");
        $stmtUpdTool->execute([$hId]);

        // C) Registrar trazabilidad en movimientos_herramientas (PRESTAMO_HERRAMIENTA)
        registrarMovimientoHerramienta($pdo, [
            'id_herramienta'    => $hId,
            'id_usuario'        => $user['id_usuario'],
            'id_empleado'       => $idEmpleado,
            'tipo_movimiento'   => 'prestamo',
            'tipo_trazabilidad' => 'PRESTAMO_HERRAMIENTA',
            'motivo'            => "Préstamo múltiple de herramienta: $hNombre",
            'observaciones'     => "Grupo de préstamo: $idGrupo\nEmpleado: {$empRow['nombre']}\nFecha préstamo: $fechaPrestamo\nUsuario que entrega: $userName\nObservaciones: " . ($observaciones ?? 'Ninguna'),
            'id_centro'         => $hCentro
        ]);

        // D) Registrar CAMBIO_ESTADO_HERRAMIENTA (disponible -> prestada)
        registrarMovimientoHerramienta($pdo, [
            'id_herramienta'    => $hId,
            'id_usuario'        => $user['id_usuario'],
            'id_empleado'       => $idEmpleado,
            'tipo_movimiento'   => 'ajuste',
            'tipo_trazabilidad' => 'CAMBIO_ESTADO_HERRAMIENTA',
            'motivo'            => "Cambio de estado (Préstamo múltiple): $hNombre",
            'observaciones'     => "Estado anterior: Disponible\nEstado nuevo: Prestada\nGrupo: $idGrupo\nResponsable: {$empRow['nombre']}",
            'id_centro'         => $hCentro
        ]);

        // E) Registrar trazabilidad en movimientos_empleados
        registrarMovimientoEmpleado($pdo, [
            'id_empleado'        => $idEmpleado,
            'id_usuario'         => $user['id_usuario'],
            'nombre_usuario'     => $userName,
            'rol_usuario'        => $userRol,
            'id_herramienta'     => $hId,
            'tipo_movimiento'    => 'prestamo',
            'tipo_trazabilidad'  => 'PRESTAMO_HERRAMIENTA',
            'motivo'             => "Préstamo múltiple de herramienta: $hNombre",
            'observaciones'      => "Herramienta prestada en lote (Grupo $idGrupo).\nFecha préstamo: $fechaPrestamo\nUsuario entrega: $userName\nObservaciones: " . ($observaciones ?? 'Ninguna'),
            'nombre_empleado'    => $empRow['nombre'],
            'puesto'             => $empRow['puesto'] ?? null,
            'telefono'           => $empRow['telefono'] ?? null,
            'estado_empleado'    => $empRow['estado'] ?? 'activo',
            'nombre_herramienta' => $hNombre,
            'marca_herramienta'  => $hMarca,
            'id_centro'          => $hCentro
        ]);
    }

    $pdo->commit();

    successResponse('Préstamo múltiple registrado correctamente.', [
        'id_grupo_prestamo' => $idGrupo,
        'total_herramientas' => count($prestamosCreados),
        'id_prestamos' => $prestamosCreados
    ], 201);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[prestar_grupo.php] ' . $e->getMessage());
    errorResponse('Error interno al registrar el préstamo múltiple.', 500);
}

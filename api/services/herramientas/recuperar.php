<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');

$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);

$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
requireFields($data, ['id_herramienta', 'accion']);

$idHerramienta = intval($data['id_herramienta']);
$accion = trim($data['accion']);

if (!in_array($accion, ['recuperada', 'repuesta', 'reparada'])) {
    errorResponse('La acción debe ser recuperada, repuesta o reparada.', 400);
}

// Datos opcionales solicitados por el ciclo de vida (reposición/reparación/recuperación)
$fechaAccion = (isset($data['fecha']) && $data['fecha'] !== '') ? trim($data['fecha']) : null;
$responsable = (isset($data['responsable']) && trim($data['responsable']) !== '') ? trim($data['responsable']) : null;

$pdo = null;

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    // Verificar que la herramienta exista con bloqueo de fila (FOR UPDATE)
    $check = $pdo->prepare("
        SELECT id_herramienta, nombre, estado, id_mecanico, id_centro
        FROM herramientas
        WHERE id_herramienta = :id_herramienta
        LIMIT 1 FOR UPDATE
    ");
    $check->execute([
        ':id_herramienta' => $idHerramienta
    ]);

    $herramienta = $check->fetch(PDO::FETCH_ASSOC);

    if (!$herramienta) {
        $pdo->rollBack();
        errorResponse('La herramienta no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$herramienta['id_centro'] !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para recuperar o reponer una herramienta de otro centro operativo.', 403);
    }

    // Si es mecánico, solo puede recuperar/reponer herramientas asignadas a él
    if ($user['rol'] === 'mecanico') {
        if (empty($herramienta['id_mecanico']) || intval($herramienta['id_mecanico']) !== intval($user['id_usuario'])) {
            $pdo->rollBack();
            errorResponse('No tienes permiso para modificar esta herramienta porque no está asignada a ti.', 403);
        }
    }

    // Solo permitir recuperar o reponer si está dañada o extraviada
    if (!in_array($herramienta['estado'], ['danada', 'extraviada'])) {
        $pdo->rollBack();
        errorResponse('Solo se pueden recuperar o reponer herramientas dañadas o extraviadas.', 400);
    }

    /*
    |--------------------------------------------------------------------------
    | 1. Registrar evento en historial
    |--------------------------------------------------------------------------
    | Importante: El trigger 'trg_herramienta_prestada' en la base de datos 
    | pone la herramienta como 'prestada' automáticamente tras un INSERT.
    | Por eso realizamos el log PRIMERO y el cambio a 'disponible' DESPUÉS.
    */
    $observacionDefault = ($accion === 'reparada')
        ? 'Herramienta reparada por: ' . $user['nombre'] . '.'
        : (($accion === 'repuesta')
            ? 'Herramienta repuesta por: ' . $user['nombre'] . '.'
            : 'Herramienta recuperada por: ' . $user['nombre'] . '.');

    $precio = isset($data['precio']) && $data['precio'] !== '' ? (float)$data['precio'] : (isset($data['costo']) && $data['costo'] !== '' ? (float)$data['costo'] : null);

    $observaciones = !empty($data['observaciones'])
        ? trim($data['observaciones'])
        : $observacionDefault;

    if ($responsable !== null) {
        $observaciones .= ' Responsable: ' . $responsable . '.';
    }
    if ($precio !== null) {
        $observaciones .= ' (Costo de reposición/reparación: $' . number_format($precio, 2) . ')';
    }

    $id_centro_herramienta = (int)$herramienta['id_centro'];

    $log = $pdo->prepare("
        INSERT INTO prestamos_herramientas 
            (
                id_herramienta,
                id_usuario_entrega,
                id_usuario_recibe,
                fecha_prestamo,
                fecha_devolucion,
                estado,
                observaciones_prestamo,
                observaciones_devolucion,
                id_centro
            )
        VALUES 
            (
                :id_herramienta,
                :id_usuario_entrega,
                :id_usuario_recibe,
                NOW(),
                NOW(),
                :estado,
                :observaciones_prestamo,
                :observaciones_devolucion,
                :id_centro
            )
    ");

    $log->execute([
        ':id_herramienta' => $idHerramienta,
        ':id_usuario_entrega' => $user['id_usuario'],
        ':id_usuario_recibe' => $user['id_usuario'],
        ':estado' => $accion,
        ':observaciones_prestamo' => $observaciones,
        ':observaciones_devolucion' => $observaciones,
        ':id_centro' => $id_centro_herramienta
    ]);

    /*
    |--------------------------------------------------------------------------
    | 2. Cambiar estado de la herramienta a disponible
    |--------------------------------------------------------------------------
    | Sobrescribimos el efecto del trigger para que quede realmente disponible.
    */
    if ($precio !== null) {
        $stmt = $pdo->prepare("
            UPDATE herramientas
            SET estado = 'disponible', costo = :precio
            WHERE id_herramienta = :id_herramienta AND id_centro = :id_centro
        ");
        $stmt->execute([
            ':id_herramienta' => $idHerramienta,
            ':precio' => $precio,
            ':id_centro' => $id_centro_herramienta
        ]);
    } else {
        $stmt = $pdo->prepare("
            UPDATE herramientas
            SET estado = 'disponible'
            WHERE id_herramienta = :id_herramienta AND id_centro = :id_centro
        ");
        $stmt->execute([
            ':id_herramienta' => $idHerramienta,
            ':id_centro' => $id_centro_herramienta
        ]);
    }

    // Trazabilidad del ciclo de vida: movimiento específico de la acción (reparación/
    // reposición/recuperación) y el cambio de estado correspondiente.
    $fechaMov = ($fechaAccion !== null) ? $fechaAccion . ' 12:00:00' : date('Y-m-d H:i:s');

    $stmtLastEmp = $pdo->prepare("SELECT id_empleado FROM prestamos_herramientas WHERE id_herramienta = :id_herramienta ORDER BY id_prestamo DESC LIMIT 1");
    $stmtLastEmp->execute([':id_herramienta' => $idHerramienta]);
    $empCol = $stmtLastEmp->fetchColumn();
    $idEmpleadoRel = ($empCol !== false && $empCol !== null) ? (int)$empCol : null;

    $nombreHerramienta = $herramienta['nombre'] ?? 'Herramienta';

    $tipoTraza = ($accion === 'reparada') ? 'REPARACION_HERRAMIENTA' : (($accion === 'repuesta') ? 'REPOSICION_HERRAMIENTA' : 'RECUPERACION_HERRAMIENTA');
    $motivoVida = ($accion === 'reparada') ? "Reparación de herramienta: $nombreHerramienta" : (($accion === 'repuesta') ? "Reposición de herramienta: $nombreHerramienta" : "Recuperación de herramienta: $nombreHerramienta");

    $movVida = $pdo->prepare("
        INSERT INTO movimientos_herramientas
            (id_herramienta, id_usuario, id_empleado, fecha_movimiento, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, :fecha_movimiento, 'ajuste', :tipo_trazabilidad, :motivo, :observaciones, :id_centro)");
    $movVida->execute([
        ':id_herramienta' => (int)$idHerramienta,
        ':id_usuario' => $user['id_usuario'],
        ':id_empleado' => $idEmpleadoRel,
        ':fecha_movimiento' => $fechaMov,
        ':tipo_trazabilidad' => $tipoTraza,
        ':motivo' => $motivoVida,
        ':observaciones' => "Estado anterior: " . $herramienta['estado']
            . "\nEstado nuevo: disponible"
            . "\nAcción: " . strtoupper($accion)
            . "\nResponsable: " . ($responsable ?: ($user['nombre'] ?: 'Sistema'))
            . "\nFecha: " . $fechaMov
            . "\n" . $observaciones,
        ':id_centro' => $id_centro_herramienta,
    ]);

    $movCambio = $pdo->prepare("
        INSERT INTO movimientos_herramientas
            (id_herramienta, id_usuario, id_empleado, fecha_movimiento, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, :fecha_movimiento, 'ajuste', 'CAMBIO_ESTADO_HERRAMIENTA', :motivo, :observaciones, :id_centro)");
    $movCambio->execute([
        ':id_herramienta' => (int)$idHerramienta,
        ':id_usuario' => $user['id_usuario'],
        ':id_empleado' => $idEmpleadoRel,
        ':fecha_movimiento' => $fechaMov,
        ':motivo' => "Cambio de estado ($accion): $nombreHerramienta",
        ':observaciones' => "Estado anterior: " . $herramienta['estado'] . "\nEstado nuevo: disponible",
        ':id_centro' => $id_centro_herramienta,
    ]);

    $pdo->commit();

    // Registrar evento operativo en MongoDB Atlas (post-commit)
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'   => $id_centro_herramienta,
            'categoria'   => 'herramientas',
            'tipo_evento' => $tipoTraza,
            'actor'       => [
                'id_usuario' => (int)$user['id_usuario'],
                'nombre'     => $user['nombre'] ?? 'Usuario',
                'rol'        => $user['rol'] ?? 'administrador',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => 'herramientas',
                'id_entidad'   => (int)$idHerramienta,
            ],
            'cambios' => [
                'estado_anterior' => $herramienta['estado'],
                'estado_nuevo'    => 'disponible',
            ],
            'detalles' => [
                'id_herramienta'     => (int)$idHerramienta,
                'codigo_herramienta' => 'HERR-' . (int)$idHerramienta,
                'nombre_herramienta' => $nombreHerramienta,
                'accion'             => $accion,
                'costo_reposicion'   => $precio,
                'observaciones'      => $observaciones,
            ],
        ]);
    } catch (\Throwable $mongoErr) {
        error_log("Aviso Mongo en recuperar.php: " . $mongoErr->getMessage());
    }

    // Sincronizar alertas de herramientas tras recuperación/reposición
    try {
        require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
        sincronizarAlertasHerramientas($pdo, $id_centro_herramienta);
    } catch (\Throwable $alertErr) {
        error_log("Error al sincronizar alertas tras recuperar herramienta: " . $alertErr->getMessage());
    }

    successResponse('Herramienta ' . $accion . ' correctamente.', [
        'id_herramienta' => $idHerramienta,
        'estado_herramienta' => 'disponible',
        'estado_historial' => $accion
    ]);

} catch (PDOException $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log($e->getMessage());
    errorResponse('Error al recuperar o reponer herramienta.', 500, 'Error interno del servidor');
}

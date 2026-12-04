<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);

$idUnidad = isset($data['id_unidad']) ? (int)$data['id_unidad'] : 0;
$estado = $data['estado'] ?? $data['estatus'] ?? '';

if ($idUnidad <= 0 || empty($estado)) {
    errorResponse('Los campos id_unidad y estado son obligatorios.', 400);
}

allowedValue($estado, ['activa', 'inactiva', 'en_mantenimiento', 'fuera_servicio'], 'estado');

try {
    $pdo = Database::getConnection();
    
    // Verificar pertenencia de la unidad al centro autorizado antes de editar.
    $check = $pdo->prepare("SELECT id_centro, estado FROM unidades WHERE id_unidad = ?");
    $check->execute([$idUnidad]);
    $unit = $check->fetch(PDO::FETCH_ASSOC);
    if ($unit === false) {
        errorResponse('La unidad especificada no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unit['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para modificar una unidad de otro centro operativo.', 403);
    }
    $oldEstado = $unit['estado'];
    $id_centro_unidad = (int)$unit['id_centro'];

    if ($oldEstado !== $estado) {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("UPDATE unidades SET estado = :estado WHERE id_unidad = :id_unidad AND id_centro = :id_centro");
        $stmt->execute([
            ':estado' => $estado,
            ':id_unidad' => $idUnidad,
            ':id_centro' => $id_centro_unidad
        ]);

        $diffString = "Estado\nAntes:\n{$oldEstado}\n\nDespués:\n{$estado}";

        // Log EDICION_UNIDAD
        $stmtEditLog = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_unidad, :id_usuario, 'ajuste', 'EDICION_UNIDAD', 'Modificación del estado de la unidad', :observaciones, :id_centro)");
        $stmtEditLog->execute([
            ':id_unidad' => $idUnidad,
            ':id_usuario' => $user['id_usuario'],
            ':observaciones' => $diffString,
            ':id_centro' => $id_centro_unidad
        ]);

        // Log CAMBIO_ESTADO_UNIDAD
        $stmtEstadoLog = $pdo->prepare("INSERT INTO movimientos_unidades 
            (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, id_centro)
            VALUES (:id_unidad, :id_usuario, 'estado', 'CAMBIO_ESTADO_UNIDAD', :motivo, :id_centro)");
        $stmtEstadoLog->execute([
            ':id_unidad' => $idUnidad,
            ':id_usuario' => $user['id_usuario'],
            ':motivo' => "Cambio de estado a: " . $estado,
            ':id_centro' => $id_centro_unidad
        ]);

        $pdo->commit();

        // Registrar evento operativo en MongoDB Atlas (post-commit)
        try {
            require_once __DIR__ . '/../../core/mongo_client.php';
            SigmurhMongo::registrarEventoOperativo($pdo, [
                'id_centro'   => $id_centro_unidad,
                'categoria'   => 'unidades',
                'tipo_evento' => 'CAMBIO_ESTADO_UNIDAD',
                'actor'       => [
                    'id_usuario' => (int)$user['id_usuario'],
                    'nombre'     => $user['nombre'] ?? 'Usuario',
                    'rol'        => $user['rol'] ?? 'administrador',
                ],
                'referencia_relacional' => [
                    'tipo_entidad' => 'unidades',
                    'id_entidad'   => $idUnidad,
                ],
                'cambios' => [
                    'estado_anterior' => $oldEstado,
                    'estado_nuevo'    => $estado,
                ],
                'detalles' => [
                    'id_unidad'       => $idUnidad,
                    'estado_anterior' => $oldEstado,
                    'estado_nuevo'    => $estado,
                    'motivo'          => "Cambio de estado de unidad a {$estado}",
                ],
            ]);
        } catch (\Throwable $mongoErr) {
            error_log("Aviso Mongo en cambiar_estado.php: " . $mongoErr->getMessage());
        }

        // Genera o resuelve alertas correspondientes al estado de la unidad (post-commit),
        // reutilizando la misma lógica idempotente del cron sincronizarAlertasUnidades:
        //   en_mantenimiento -> genera alerta 'mantenimiento' + notificación/FCM
        //   activa          -> resuelve alertas 'unidades' pendientes + notificaciones
        try {
            sincronizarAlertasUnidades($pdo, $idUnidad);
        } catch (\Throwable $alertErr) {
            error_log("Error al sincronizar alertas en cambiar_estado.php: " . $alertErr->getMessage());
        }
    }

    successResponse("El estado de la unidad se actualizó correctamente a {$estado}.");

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar el estado de la unidad.', 500, 'Error interno del servidor');
}


<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/centro_alertas.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$data = getJsonInput();

$id = $data['id'] ?? $data['id_notificacion'] ?? $data['id_alerta'] ?? null;
$fuente = $data['fuente'] ?? null;

if ($id === null || $id === '') {
    errorResponse('Se requiere id de la alerta.', 422);
}

try {
    $pdo = Database::getConnection();

    $idCentro = requireCentroContext($user);

    if (!$fuente) {
        if (is_string($id) && str_starts_with($id, 'alert_')) {
            $fuente = 'alerta';
        } else {
            $fuente = 'notificacion';
        }
    }

    if ($fuente === 'alerta' || (is_string($id) && str_starts_with((string)$id, 'alert_'))) {
        $idAlerta = is_string($id) ? (int)str_replace('alert_', '', $id) : (int)$id;
        
        $stmtCheck = $pdo->prepare("SELECT tipo_alerta FROM alertas WHERE id_alerta = ? AND id_centro = ?");
        $stmtCheck->execute([$idAlerta, $idCentro]);
        $tipoAlerta = $stmtCheck->fetchColumn();

        if ($tipoAlerta === false) {
            errorResponse('No tienes permiso para modificar una alerta de otro centro o la alerta no existe.', 403);
        }

        if ($tipoAlerta && in_array($tipoAlerta, ['mantenimiento', 'stock_bajo', 'alerta_stock'], true)) {
            errorResponse('Esta alerta está ligada a un estado físico (Inventario/Taller) y solo puede resolverse automáticamente cuando el estado real cambie.', 403);
        }

        $estado = $data['estado'] ?? 'atendida';
        if (!in_array($estado, ['atendida', 'cancelada'], true)) {
            $estado = 'atendida';
        }
        $stmt = $pdo->prepare("UPDATE alertas SET estado = :estado, fecha_atendida = COALESCE(fecha_atendida, NOW()) WHERE id_alerta = :id AND id_centro = :id_centro AND estado IN ('pendiente', 'vista')");
        $stmt->execute([':estado' => $estado, ':id' => $idAlerta, ':id_centro' => $idCentro]);

        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::marcarNotificacionResueltaDocumental($pdo, $idCentro, null, $idAlerta, null, null, 'Marcada como resuelta por usuario #' . $user['id_usuario']);
        successResponse('Alerta marcada como resuelta.');
    }

    $idNotif = (int)(is_numeric($id) ? $id : preg_replace('/\D/', '', (string)$id));
    
    $stmtCheck = $pdo->prepare("SELECT tipo FROM notificaciones WHERE id_notificacion = ? AND id_centro = ?");
    $stmtCheck->execute([$idNotif, $idCentro]);
    $tipoNotif = $stmtCheck->fetchColumn();

    if ($tipoNotif === false) {
        errorResponse('No tienes permiso para modificar una notificación de otro centro o la notificación no existe.', 403);
    }

    if ($tipoNotif && in_array($tipoNotif, ['unidades_mantenimiento', 'mantenimiento', 'stock_bajo', 'alerta_stock'], true)) {
        errorResponse('Esta notificación está ligada a un estado físico y solo puede resolverse automáticamente cuando el estado real cambie.', 403);
    }

    $clave = 'notif_' . $idNotif;
    centroUpsertEstadoUsuario($pdo, (int)$user['id_usuario'], $clave, 'leida', 'notificacion', null);
    $stmt = $pdo->prepare("UPDATE notificaciones SET estado_resolucion = 'resuelta'
        WHERE id_notificacion = :id AND id_centro = :id_centro AND estado_resolucion = 'pendiente' AND (id_usuario = :id_usuario OR rol_destino = :rol OR (id_usuario IS NULL AND rol_destino IS NULL))");
    $stmt->execute([':id' => $idNotif, ':id_centro' => $idCentro, ':id_usuario' => $user['id_usuario'], ':rol' => $user['rol']]);

    require_once __DIR__ . '/../../core/mongo_client.php';
    SigmurhMongo::marcarNotificacionResueltaDocumental($pdo, $idCentro, $idNotif, null, null, null, 'Marcada como resuelta por usuario #' . $user['id_usuario']);
    successResponse('Notificación marcada como resuelta.');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al resolver notificación.', 500, 'Error interno del servidor');
}

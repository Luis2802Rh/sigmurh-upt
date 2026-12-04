<?php
/**
 * POST /api/services/notificaciones/register_device.php
 *
 * SIGMURH — Push Notifications Infrastructure (Fase 3 Multi-Center Isolation)
 *
 * Registra, actualiza, desactiva o elimina tokens FCM de dispositivos móviles y web,
 * vinculando explícitamente usuario_id, id_centro, id_sesion y dispositivo_id.
 */

require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth();
$data = getJsonInput();

requireFields($data, ['token']);

$token = trim((string)$data['token']);
if (empty($token)) {
    errorResponse('El token de dispositivo es requerido.', 422);
}

$plataforma = strtolower(trim((string)($data['plataforma'] ?? 'android')));
if (!in_array($plataforma, ['android', 'ios', 'web'], true)) {
    $plataforma = 'android';
}

$dispositivoId = isset($data['dispositivo_id']) ? trim((string)$data['dispositivo_id']) : (isset($data['dispositivo']) ? trim((string)$data['dispositivo']) : null);
$accion = strtolower(trim((string)($data['accion'] ?? 'register')));
$userId = (int)$user['id_usuario'];
$idSesion = isset($user['id_sesion']) && (int)$user['id_sesion'] > 0 ? (int)$user['id_sesion'] : null;

$idCentro = 0;
if (strtolower((string)($user['rol'] ?? '')) !== 'nube') {
    $idCentro = (int)($user['id_centro_activo'] ?? 0);
    if ($idCentro <= 0) {
        $idCentro = (int)($user['id_centro'] ?? 0);
    }
}
$idCentroDb = $idCentro > 0 ? $idCentro : null;

try {
    $pdo = Database::getConnection();
    $hasDeviceTokens = (bool)$pdo->query("SHOW TABLES LIKE 'device_tokens'")->fetch();

    if ($accion === 'deactivate') {
        if ($hasDeviceTokens) {
            $stmt = $pdo->prepare("UPDATE device_tokens SET activo = 0, ultimo_acceso = NOW() WHERE token = ? AND usuario_id = ?");
            $stmt->execute([$token, $userId]);
        }

        try {
            $stmtFcm = $pdo->prepare("UPDATE fcm_tokens SET estado = 'inactivo', fecha_actualizacion = NOW() WHERE token = ? AND id_usuario = ?");
            $stmtFcm->execute([$token, $userId]);
        } catch (Throwable $ignore) {}

        successResponse('Token de dispositivo desactivado correctamente.', [
            'activo'    => false,
            'id_centro' => $idCentroDb,
        ]);
    }

    if ($accion === 'delete') {
        if ($hasDeviceTokens) {
            $stmt = $pdo->prepare("DELETE FROM device_tokens WHERE token = ? AND usuario_id = ?");
            $stmt->execute([$token, $userId]);
        }

        try {
            $stmtFcm = $pdo->prepare("UPDATE fcm_tokens SET estado = 'inactivo', fecha_actualizacion = NOW() WHERE token = ? AND id_usuario = ?");
            $stmtFcm->execute([$token, $userId]);
        } catch (Throwable $ignore) {}

        successResponse('Token de dispositivo eliminado correctamente.', [
            'eliminado' => true,
        ]);
    }

    // Acción por defecto: 'register' o 'update' (Upsert idempotente con contexto de centro y sesión)
    if ($hasDeviceTokens) {
        $hasSessionCols = (bool)$pdo->query("SHOW COLUMNS FROM device_tokens LIKE 'id_sesion'")->fetch();
        if ($hasSessionCols) {
            $stmt = $pdo->prepare("INSERT INTO device_tokens (
                usuario_id, id_centro, id_sesion, plataforma, dispositivo_id, token, activo, ultimo_acceso, fecha_registro
            ) VALUES (
                :user_id, :id_centro, :id_sesion, :plataforma, :dispositivo_id, :token, 1, NOW(), NOW()
            ) ON DUPLICATE KEY UPDATE 
                usuario_id = VALUES(usuario_id),
                id_centro = VALUES(id_centro),
                id_sesion = VALUES(id_sesion),
                plataforma = VALUES(plataforma),
                dispositivo_id = COALESCE(VALUES(dispositivo_id), dispositivo_id),
                activo = 1,
                ultimo_acceso = NOW()");

            $stmt->execute([
                ':user_id'        => $userId,
                ':id_centro'      => $idCentroDb,
                ':id_sesion'      => $idSesion,
                ':plataforma'     => $plataforma,
                ':dispositivo_id' => $dispositivoId,
                ':token'          => $token,
            ]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO device_tokens (
                usuario_id, plataforma, token, activo, ultimo_acceso, fecha_registro
            ) VALUES (
                :user_id, :plataforma, :token, 1, NOW(), NOW()
            ) ON DUPLICATE KEY UPDATE 
                usuario_id = VALUES(usuario_id),
                plataforma = VALUES(plataforma),
                activo = 1,
                ultimo_acceso = NOW()");

            $stmt->execute([
                ':user_id'    => $userId,
                ':plataforma' => $plataforma,
                ':token'      => $token,
            ]);
        }
    }

    successResponse('Token de dispositivo registrado / actualizado correctamente.', [
        'usuario_id'     => $userId,
        'id_centro'      => $idCentroDb,
        'id_sesion'      => $idSesion,
        'plataforma'     => $plataforma,
        'activo'         => true,
        'fecha_registro' => date('Y-m-d H:i:s'),
    ]);

} catch (PDOException $e) {
    error_log("Error en register_device.php: " . $e->getMessage());
    errorResponse('Error al procesar el token de dispositivo.', 500, 'Error interno del servidor');
}

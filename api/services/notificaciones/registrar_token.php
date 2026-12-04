<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/fcm_push.php';

requireMethod('POST');
$user = requireAuth();
$data = getJsonInput();

if (!isset($data['token']) || trim((string)$data['token']) === '') {
    errorResponse('El token FCM es obligatorio.', 422);
}

$token = trim((string)$data['token']);
$activo = !isset($data['activo']) || filter_var($data['activo'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
$dispositivo = isset($data['dispositivo']) ? trim((string)$data['dispositivo']) : null;
$dispositivoId = isset($data['dispositivo_id']) ? trim((string)$data['dispositivo_id']) : ($dispositivo ?: null);
$plataforma = isset($data['plataforma']) ? trim((string)$data['plataforma']) : 'web';
$userAgent = isset($data['user_agent']) ? trim((string)$data['user_agent']) : ($_SERVER['HTTP_USER_AGENT'] ?? null);

if (strlen($token) > 512) {
    errorResponse('Token inválido.', 422);
}

try {
    $pdo = Database::getConnection();

    if (!fcmTokensTableExists($pdo)) {
        errorResponse(
            'La tabla fcm_tokens no existe. Ejecute: php api/sql/run_fcm_migration.php',
            503
        );
    }

    $idUsuario = (int)$user['id_usuario'];
    $idSesion = isset($user['id_sesion']) && (int)$user['id_sesion'] > 0 ? (int)$user['id_sesion'] : null;

    // Determinar el centro activo o asignado desde la sesión autenticada (nunca confiar ciegamente en cliente)
    $idCentro = 0;
    if (strtolower((string)($user['rol'] ?? '')) !== 'nube') {
        $idCentro = (int)($user['id_centro_activo'] ?? 0);
        if ($idCentro <= 0) {
            $idCentro = (int)($user['id_centro'] ?? 0);
        }
    }
    $idCentroDb = $idCentro > 0 ? $idCentro : null;

    if (!$activo) {
        $stmt = $pdo->prepare(
            "UPDATE fcm_tokens SET estado = 'inactivo', fecha_actualizacion = NOW()
             WHERE token = :token AND id_usuario = :id_usuario"
        );
        $stmt->execute([':token' => $token, ':id_usuario' => $idUsuario]);

        // Sincronizar también en device_tokens si existe
        try {
            $stmtDev = $pdo->prepare(
                "UPDATE device_tokens SET activo = 0, ultimo_acceso = NOW()
                 WHERE token = :token AND usuario_id = :id_usuario"
            );
            $stmtDev->execute([':token' => $token, ':id_usuario' => $idUsuario]);
        } catch (Throwable $ignore) {}

        successResponse('Token desactivado.', [
            'activo'    => false,
            'id_centro' => $idCentroDb,
        ]);
    }

    $hasSessionCols = false;
    try {
        $stCol = $pdo->query("SHOW COLUMNS FROM fcm_tokens LIKE 'id_sesion'");
        $hasSessionCols = $stCol !== false && (bool)$stCol->fetch();
    } catch (Throwable $ignore) {}

    $stmt = $pdo->prepare(
        "SELECT id, id_usuario, estado FROM fcm_tokens WHERE token = :token LIMIT 1"
    );
    $stmt->execute([':token' => $token]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        if ($hasSessionCols) {
            $update = $pdo->prepare(
                "UPDATE fcm_tokens SET
                    id_usuario = :id_usuario,
                    id_centro = :id_centro,
                    id_sesion = :id_sesion,
                    dispositivo = :dispositivo,
                    dispositivo_id = :dispositivo_id,
                    plataforma = :plataforma,
                    user_agent = :user_agent,
                    estado = 'activo',
                    fecha_actualizacion = NOW()
                 WHERE token = :token"
            );
            $update->execute([
                ':id_usuario'     => $idUsuario,
                ':id_centro'      => $idCentroDb,
                ':id_sesion'      => $idSesion,
                ':dispositivo'    => $dispositivo,
                ':dispositivo_id' => $dispositivoId,
                ':plataforma'     => $plataforma ?: 'web',
                ':user_agent'     => $userAgent,
                ':token'          => $token,
            ]);
        } else {
            $update = $pdo->prepare(
                "UPDATE fcm_tokens SET
                    id_usuario = :id_usuario,
                    dispositivo = :dispositivo,
                    plataforma = :plataforma,
                    user_agent = :user_agent,
                    estado = 'activo',
                    fecha_actualizacion = NOW()
                 WHERE token = :token"
            );
            $update->execute([
                ':id_usuario'  => $idUsuario,
                ':dispositivo' => $dispositivo,
                ':plataforma'  => $plataforma ?: 'web',
                ':user_agent'  => $userAgent,
                ':token'       => $token,
            ]);
        }
        successResponse('Token actualizado.', [
            'id'        => (int)$existing['id'],
            'id_centro' => $idCentroDb,
            'id_sesion' => $hasSessionCols ? $idSesion : null,
            'activo'    => true,
            'nuevo'     => false,
        ]);
    }

    if ($hasSessionCols) {
        $insert = $pdo->prepare(
            "INSERT INTO fcm_tokens (id_usuario, id_centro, id_sesion, token, dispositivo, dispositivo_id, plataforma, user_agent, estado)
             VALUES (:id_usuario, :id_centro, :id_sesion, :token, :dispositivo, :dispositivo_id, :plataforma, :user_agent, 'activo')"
        );
        $insert->execute([
            ':id_usuario'     => $idUsuario,
            ':id_centro'      => $idCentroDb,
            ':id_sesion'      => $idSesion,
            ':token'          => $token,
            ':dispositivo'    => $dispositivo,
            ':dispositivo_id' => $dispositivoId,
            ':plataforma'     => $plataforma ?: 'web',
            ':user_agent'     => $userAgent,
        ]);
    } else {
        $insert = $pdo->prepare(
            "INSERT INTO fcm_tokens (id_usuario, token, dispositivo, plataforma, user_agent, estado)
             VALUES (:id_usuario, :token, :dispositivo, :plataforma, :user_agent, 'activo')"
        );
        $insert->execute([
            ':id_usuario'  => $idUsuario,
            ':token'       => $token,
            ':dispositivo' => $dispositivo,
            ':plataforma'  => $plataforma ?: 'web',
            ':user_agent'  => $userAgent,
        ]);
    }

    successResponse('Token registrado.', [
        'id'        => (int)$pdo->lastInsertId(),
        'id_centro' => $idCentroDb,
        'id_sesion' => $idSesion,
        'activo'    => true,
        'nuevo'     => true,
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('No se pudo registrar el token.', 500, 'Error interno del servidor');
}

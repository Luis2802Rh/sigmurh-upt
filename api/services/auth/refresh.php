<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/rate_limiter.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');

// Rate limiting por IP para refresco de sesión (replay/abuso).
rateLimitCheck('auth.refresh', 40, 600);

$data = getJsonInput();
$refreshToken = trim($data['refresh_token'] ?? '');

if ($refreshToken === '') {
    errorResponse('Refresh token no proporcionado.', 400);
}

$validated = validateRefreshToken($refreshToken);
if (!$validated) {
    errorResponse('Refresh token inválido o malformado.', 401);
}

$id_usuario = $validated['id_usuario'];
$token = $validated['token'];

$pdo = Database::getConnection();

try {
    $now = date('Y-m-d H:i:s');

    // Transacción con bloqueo de fila (FOR UPDATE) para prevenir condiciones de carrera
    // cuando múltiples pestañas intentan renovar simultáneamente el mismo refresh token.
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT id_sesion, id_usuario, id_centro_activo, fecha_expiracion
        FROM sesiones
        WHERE token = :token AND id_usuario = :id_usuario AND estado = 'activa'
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([':token' => $token, ':id_usuario' => $id_usuario]);
    $sesion = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$sesion) {
        $pdo->rollBack();
        errorResponse('Sesión no encontrada o inactiva.', 401);
    }

    // Respetar la expiración real de la sesión: nunca resucitar sesiones expiradas.
    if (!empty($sesion['fecha_expiracion']) && $sesion['fecha_expiracion'] <= $now) {
        $expireStmt = $pdo->prepare("UPDATE sesiones SET estado = 'expirada' WHERE id_sesion = :id_sesion");
        $expireStmt->execute([':id_sesion' => $sesion['id_sesion']]);
        $pdo->commit();
        errorResponse('La sesión ha expirado. Inicia sesión nuevamente.', 401);
    }

    // Comprobar que el usuario sigue activo
    $userStmt = $pdo->prepare("
        SELECT id_usuario, nombre, usuario, correo, rol, estado, foto_perfil, id_centro
        FROM usuarios
        WHERE id_usuario = :id_usuario AND estado = 'activo'
        LIMIT 1
    ");
    $userStmt->execute([':id_usuario' => $id_usuario]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $pdo->rollBack();
        errorResponse('Usuario inactivo o no existe.', 403);
    }

    // Generar un nuevo token respetando la política de 8 horas para sesiones web
    $newToken = generateToken();
    $expiresAt = date('Y-m-d H:i:s', strtotime('+8 hours'));
    $newRefreshToken = generateRefreshToken($newToken, $id_usuario);

    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $navegador = $_SERVER['HTTP_USER_AGENT'] ?? 'Desconocido';

    // Rotación atómica in-place sobre el mismo id_sesion (bajo FOR UPDATE):
    // invalida inmediatamente el bearer/refresh token anterior mientras preserva
    // intacto el vínculo id_sesion <-> dispositivo FCM y su id_centro_activo,
    // sin necesidad de modificar fcm_tokens ni device_tokens.
    // Compatibilidad con sesiones empresariales previas: si un trabajador de centro único
    // tenía una sesión anterior con id_centro_activo NULL, se normaliza a su centro asignado.
    $idCentroActivo = $sesion['id_centro_activo'] !== null ? (int)$sesion['id_centro_activo'] : null;
    $rolUsuarioNorm = strtolower(trim((string)($user['rol'] ?? '')));
    if (
        ($idCentroActivo === null || $idCentroActivo <= 0)
        && $rolUsuarioNorm !== 'administrador_sistema'
        && $rolUsuarioNorm !== 'nube'
        && isset($user['id_centro'])
        && (int)$user['id_centro'] > 0
    ) {
        $idCentroActivo = (int)$user['id_centro'];
    }

    $update = $pdo->prepare("
        UPDATE sesiones
        SET token = :token,
            ip = :ip,
            navegador = :navegador,
            fecha_expiracion = :fecha_expiracion,
            id_centro_activo = :id_centro_activo,
            estado = 'activa'
        WHERE id_sesion = :id_sesion
    ");
    $update->execute([
        ':token'            => $newToken,
        ':ip'               => $ip,
        ':navegador'        => $navegador,
        ':fecha_expiracion' => $expiresAt,
        ':id_centro_activo' => $idCentroActivo,
        ':id_sesion'        => $sesion['id_sesion'],
    ]);

    $pdo->commit();

    // El contexto renovado incluye el centro activo preservado de la sesión anterior
    $user['id_centro'] = isset($user['id_centro']) ? (int)$user['id_centro'] : null;
    $user['id_centro_activo'] = ($idCentroActivo !== null && $idCentroActivo > 0) ? $idCentroActivo : null;
    $user['nombre_centro'] = null;
    $user['imagen_centro'] = null;

    if ($idCentroActivo !== null && $idCentroActivo > 0) {
        try {
            $stmtC = $pdo->prepare("SELECT nombre, imagen FROM centros WHERE id_centro = :id LIMIT 1");
            $stmtC->execute([':id' => $idCentroActivo]);
            $centroData = $stmtC->fetch(PDO::FETCH_ASSOC);
            if ($centroData) {
                $user['nombre_centro'] = $centroData['nombre'];
                $user['imagen_centro'] = $centroData['imagen'];
            }
        } catch (PDOException $e) {
            error_log("Error al obtener datos del centro en refresh.php: " . $e->getMessage());
        }
    }

    successResponse('Token renovado correctamente.', [
        'token' => $newToken,
        'refresh_token' => $newRefreshToken,
        'expira_en' => $expiresAt,
        'usuario' => $user
    ]);

} catch (RuntimeException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Configuración del servidor incompleta. Contacte al administrador.', 500, 'Configuración de seguridad requerida.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al renovar token.', 500, 'Error interno del servidor');
}

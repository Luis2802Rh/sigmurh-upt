<?php
// Medir tiempo de inicio de sesión
$startTime = microtime(true);

require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/rate_limiter.php';
require_once __DIR__ . '/../../config/database.php';

$envConfig = require __DIR__ . '/../../config/env.php';
$isDev = ($envConfig['env'] === 'development');

if ($isDev) {
    error_log("[AUTH] Inicio login");
}

$data = !empty($_POST) ? $_POST : getJsonInput();

// Validación defensiva para evitar nulos o vacíos en cualquiera de los campos
$correo = isset($data['correo']) && is_string($data['correo']) ? trim($data['correo']) : '';
$usuario = isset($data['usuario']) && is_string($data['usuario']) ? trim($data['usuario']) : '';

// Tomar el primero que no esté vacío como identificador
$identificador = $correo !== '' ? $correo : $usuario;

// Contraseña (nunca usar trim() en la contraseña por si acaso el usuario puso espacios intencionales)
$password = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';

// Rate limiting: por IP (mitiga fuerza bruta distribuida) y por cuenta.
// Límites moderados para no bloquear a usuarios legítimos.
rateLimitCheck('auth.login', 60, 900);              // 60 intentos / 15 min por IP
rateLimitCheck('auth.login_cuenta', 10, 900, $identificador); // 10 intentos / 15 min por cuenta

if ($identificador === '' || $password === '') {
    if ($isDev) {
        error_log("[AUTH] Fallo: Campos obligatorios vacíos.");
    }
    errorResponse('Faltan campos obligatorios: correo y contraseña.', 422);
}

$pdo = Database::getConnection();

try {
    // Optimización SQL: Evitar OR. Usar el índice de correo si tiene '@', sino usar usuario.
    $isEmail = strpos($identificador, '@') !== false;
    
    if ($isEmail) {
        $query = "
            SELECT 
                id_usuario, 
                nombre, 
                usuario, 
                correo, 
                password_hash, 
                rol, 
                estado,
                foto_perfil,
                id_centro
            FROM usuarios 
            WHERE correo = :id 
            LIMIT 1
        ";
    } else {
        $query = "
            SELECT 
                id_usuario, 
                nombre, 
                usuario, 
                correo, 
                password_hash, 
                rol, 
                estado,
                foto_perfil,
                id_centro
            FROM usuarios 
            WHERE usuario = :id 
            LIMIT 1
        ";
    }
    
    $stmt = $pdo->prepare($query);
    $stmt->execute([':id' => $identificador]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        if ($isDev) {
            error_log("[AUTH] Fallo: Usuario no encontrado.");
        }
        errorResponse('Credenciales incorrectas.', 401);
    }
    
    if ($isDev) {
        error_log("[AUTH] Usuario encontrado");
    }

    if (!password_verify($password, $user['password_hash'])) {
        if ($isDev) {
            error_log("[AUTH] Fallo: Password válida - FALSO.");
        }
        errorResponse('Credenciales incorrectas.', 401);
    }

    if ($isDev) {
        error_log("[AUTH] Password válida");
    }

    if ($user['estado'] !== 'activo') {
        if ($isDev) {
            error_log("[AUTH] Fallo: Usuario inactivo.");
        }
        errorResponse('Usuario inactivo. Contacte al administrador.', 403);
    }

    $token = generateToken();
    $expiresAt = date('Y-m-d H:i:s', strtotime('+8 hours'));

    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $navegador = $_SERVER['HTTP_USER_AGENT'] ?? 'Desconocido';

    $idCentroInicialSesion = (strtolower((string)$user['rol']) !== 'administrador_sistema' && $user['id_centro'] !== null && (int)$user['id_centro'] > 0)
        ? (int)$user['id_centro']
        : null;

    $insert = $pdo->prepare("
        INSERT INTO sesiones 
            (id_usuario, token, ip, navegador, fecha_expiracion, id_centro_activo, estado) 
        VALUES 
            (:id_usuario, :token, :ip, :navegador, :fecha_expiracion, :id_centro_activo, 'activa')
    ");

    $insert->execute([
        ':id_usuario'       => $user['id_usuario'],
        ':token'            => $token,
        ':ip'               => $ip,
        ':navegador'        => $navegador,
        ':fecha_expiracion' => $expiresAt,
        ':id_centro_activo' => $idCentroInicialSesion
    ]);

    unset($user['password_hash']);

    $idCentroUsar = $user['id_centro'] !== null ? (int)$user['id_centro'] : null;

    // Administrador de Sistema: restaurar la última selección de centro operativo
    // desde el historial de sesiones del usuario. El centro SIEMPRE proviene del
    // backend (sesiones), NUNCA del frontend (localStorage), así un nuevo login
    // (renovación de sesión) continúa en el mismo centro seleccionado.
    if (strtolower((string)$user['rol']) === 'administrador_sistema') {
        try {
            $stmtPrev = $pdo->prepare(
                "SELECT s.id_centro_activo, c.estado AS centro_estado
                 FROM sesiones s
                 LEFT JOIN centros c ON c.id_centro = s.id_centro_activo
                 WHERE s.id_usuario = :id_usuario
                   AND s.id_centro_activo IS NOT NULL
                   AND s.id_centro_activo > 0
                 ORDER BY s.id_sesion DESC
                 LIMIT 1"
            );
            $stmtPrev->execute([':id_usuario' => $user['id_usuario']]);
            $prevActivo = $stmtPrev->fetch(PDO::FETCH_ASSOC);
            if ($prevActivo && (int)$prevActivo['id_centro_activo'] > 0 && ($prevActivo['centro_estado'] ?? '') === 'activo') {
                $idCentroRestaurado = (int)$prevActivo['id_centro_activo'];
                $updStmt = $pdo->prepare("UPDATE sesiones SET id_centro_activo = :id_centro WHERE token = :token");
                $updStmt->execute([':id_centro' => $idCentroRestaurado, ':token' => $token]);
                $idCentroUsar = $idCentroRestaurado;
            }
        } catch (PDOException $e) {
            error_log("Error al restaurar centro activo en login.php: " . $e->getMessage());
        }
    }

    $user['id_centro_activo'] = $idCentroUsar;
    $user['nombre_centro'] = null;
    $user['imagen_centro'] = null;

    if ($idCentroUsar !== null && $idCentroUsar > 0) {
        try {
            $stmtC = $pdo->prepare("SELECT nombre, imagen FROM centros WHERE id_centro = :id LIMIT 1");
            $stmtC->execute([':id' => $idCentroUsar]);
            $centroData = $stmtC->fetch(PDO::FETCH_ASSOC);
            if ($centroData) {
                $user['nombre_centro'] = $centroData['nombre'];
                $user['imagen_centro'] = $centroData['imagen'];
            }
        } catch (PDOException $e) {
            error_log("Error al obtener datos del centro en login.php: " . $e->getMessage());
        }
    }

    $refreshToken = generateRefreshToken($token, $user['id_usuario']);

    if ($isDev) {
        $endTime = microtime(true);
        $totalTimeMs = round(($endTime - $startTime) * 1000, 2);
        error_log("[AUTH] Tiempo total: {$totalTimeMs}ms");
    }

    successResponse('Inicio de sesión correcto.', [
        'token' => $token,
        'refresh_token' => $refreshToken,
        'expira_en' => $expiresAt,
        'usuario' => $user
    ]);

} catch (RuntimeException $e) {
    error_log("[AUTH] Configuración/Runtime: " . $e->getMessage());
    errorResponse('Error en login: ' . $e->getMessage(), 500, $e->getMessage());
} catch (PDOException $e) {
    error_log("[AUTH] Error DB: " . $e->getMessage());
    errorResponse('Error SQL al iniciar sesión: ' . $e->getMessage(), 500, $e->getMessage());
}
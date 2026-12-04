<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/response.php';

function getBearerToken(): ?string
{
    $headers = [];

    if (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
    }

    $authorization = $headers['Authorization']
        ?? $headers['authorization']
        ?? $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? null;

    if (!$authorization) {
        return null;
    }

    if (preg_match('/Bearer\s+(\S+)/', $authorization, $matches)) {
        return $matches[1];
    }

    return null;
}

function requireAuth(array $allowedRoles = []): array
{
    $token = getBearerToken();

    if (!$token) {
        errorResponse('Se requiere iniciar sesión para acceder a la información.', 401);
    }

    $pdo = Database::getConnection();

    try {
        $stmt = $pdo->prepare(
            "SELECT u.id_usuario, u.nombre, u.usuario, u.correo, u.rol, u.estado, u.foto_perfil, u.id_centro,
                    s.id_sesion, s.id_centro_activo,
                    c.nombre AS nombre_centro, c.imagen AS imagen_centro
             FROM sesiones s
             INNER JOIN usuarios u ON u.id_usuario = s.id_usuario
             LEFT JOIN centros c ON c.id_centro = COALESCE(s.id_centro_activo, u.id_centro)
             WHERE s.token = :token
               AND s.estado = 'activa'
               AND s.fecha_expiracion > :now
               AND u.estado = 'activo'
             LIMIT 1"
        );
        $stmt->execute([
            ':token' => $token,
            ':now' => date('Y-m-d H:i:s')
        ]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        error_log($e->getMessage());
        errorResponse('No se pudo validar la sesión. Verifica que exista la tabla sesiones.', 500, 'Error interno del servidor');
    }

    if (!$user) {
        errorResponse('Su sesión ha expirado o no es válida. Se requiere iniciar sesión para acceder a la información.', 401);
    }

    $userRoleNorm = strtolower(trim((string)($user['rol'] ?? '')));

    // Si es administrador de sistema, tiene acceso total (Superusuario)
    if ($userRoleNorm === 'administrador_sistema') {
        return $user;
    }

    if (!empty($allowedRoles)) {
        $allowedNorm = array_map(static function($r) {
            return strtolower(trim((string)$r));
        }, $allowedRoles);

        if (!in_array($userRoleNorm, $allowedNorm, true)) {
            errorResponse('No tienes permisos para realizar esta acción.', 403);
        }
    }

    return $user;
}

/**
 * Valida de forma centralizada si un rol del usuario cumple con el nivel jerárquico requerido.
 * Jerarquía: nube (4) > administrador_sistema (3) > administrador (2) > mecanico (1)
 *
 * @param string $userRole Rol que tiene el usuario actual
 * @param string $requiredRole Rol mínimo que se requiere para la acción
 * @return bool
 */
function hasRoleLevel(string $userRole, string $requiredRole): bool
{
    $levels = [
        'mecanico' => 1,
        'administrador' => 2,
        'administrador_sistema' => 3,
        'nube' => 4
    ];

    $userRoleNorm = strtolower(trim($userRole));
    $requiredRoleNorm = strtolower(trim($requiredRole));

    $userLevel = $levels[$userRoleNorm] ?? 0;
    $requiredLevel = $levels[$requiredRoleNorm] ?? 999;

    return $userLevel >= $requiredLevel;
}

/**
 * Obtiene el filtro de id_centro para las consultas SELECT.
 * Si es nube, no opera datos -> 403 Forbidden.
 * Si es administrador_sistema, únicamente el centro actualmente seleccionado,
 * guardado en su sesión autenticada (sesiones.id_centro_activo). Si no hay
 * centro seleccionado, devuelve 0 -> el filtro id_centro = 0 no matchea
 * ninguna unidad (listado vacío). NUNCA se confía en un id_centro enviado
 * desde el frontend (GET/POST/body).
 * Si es administrador/mecanico/consulta, únicamente su id_centro asignado
 * (usuarios.id_centro), obtenido de la sesión autenticada.
 *
 * @param array $user Usuario autenticado
 * @param array|null $requestData Ignorado a propósito (solo existe para compatibilidad)
 * @return int|null
 */
function getCentroContext(array $user, ?array $requestData = null): ?int
{
    $rol = strtolower(trim((string)($user['rol'] ?? '')));

    if ($rol === 'nube') {
        errorResponse('El rol nube no está autorizado para operar datos.', 403);
    }

    if ($rol === 'administrador_sistema') {
        // El centro "actualmente seleccionado" se guarda en la sesión
        // autenticada (sesiones.id_centro_activo), NUNCA se recibe del frontend.
        $centroActivo = isset($user['id_centro_activo']) ? (int)$user['id_centro_activo'] : 0;
        return $centroActivo > 0 ? $centroActivo : 0;
    }

    $id_centro = isset($user['id_centro']) ? (int)$user['id_centro'] : null;
    if ($id_centro === null) {
        errorResponse('El usuario no tiene un centro operativo asignado.', 403);
    }
    return $id_centro;
}

/**
 * Obtiene el id_centro obligatorio para operaciones de escritura (INSERT/UPDATE/DELETE).
 * Si es nube, no opera datos -> 403 Forbidden.
 * Si es administrador_sistema, se usa el centro actualmente seleccionado
 * en su sesión autenticada (sesiones.id_centro_activo); si no hay centro
 * seleccionado se rechaza la operación. NUNCA se confía en un id_centro
 * enviado desde el frontend.
 * Si es administrador/mecanico/consulta, únicamente su id_centro asignado.
 *
 * @param array $user Usuario autenticado
 * @param array|null $requestData Ignorado a propósito (solo existe para compatibilidad)
 * @return int
 */
function requireCentroContext(array $user, ?array $requestData = null): int
{
    $rol = strtolower(trim((string)($user['rol'] ?? '')));

    if ($rol === 'nube') {
        errorResponse('El rol nube no está autorizado para operar datos.', 403);
    }

    if ($rol === 'administrador_sistema') {
        // El centro activo proviene de la sesión autenticada, no del frontend.
        $centroActivo = isset($user['id_centro_activo']) ? (int)$user['id_centro_activo'] : 0;
        if ($centroActivo > 0) {
            return $centroActivo;
        }
        errorResponse('Se requiere seleccionar un centro operativo activo para realizar esta operación.', 422);
    }

    $id_centro = isset($user['id_centro']) ? (int)$user['id_centro'] : null;
    if ($id_centro === null) {
        errorResponse('El usuario no tiene un centro operativo asignado.', 403);
    }
    return $id_centro;
}


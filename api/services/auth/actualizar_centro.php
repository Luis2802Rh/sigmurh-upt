<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/mongo_client.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    // Devuelve el centro actualmente activo de la sesión autenticada.
    $user = requireAuth();
    $centroActivo = isset($user['id_centro_activo']) ? (int)$user['id_centro_activo'] : 0;
    $centroAsignado = isset($user['id_centro']) ? (int)$user['id_centro'] : 0;

    $nombre = null;
    $idCentro = $centroActivo > 0 ? $centroActivo : $centroAsignado;
    if ($idCentro > 0) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT nombre FROM centros WHERE id_centro = :id LIMIT 1");
        $stmt->execute([':id' => $idCentro]);
        $nombre = $stmt->fetchColumn() ?: null;
    }

    successResponse('Centro activo obtenido correctamente.', [
        'id_centro' => $idCentro > 0 ? $idCentro : null,
        'nombre' => $nombre,
        'id_centro_activo_sesion' => $centroActivo > 0 ? $centroActivo : null,
        'id_centro_asignado' => $centroAsignado > 0 ? $centroAsignado : null
    ]);
}

// Cambiar el centro actualmente seleccionado (solo administrador del sistema).
requireMethod('POST');

$user = requireAuth(['administrador_sistema']);

$data = getJsonInput();
$idCentro = isset($data['id_centro']) ? (int)$data['id_centro'] : 0;

if ($idCentro <= 0) {
    errorResponse('Se requiere un id_centro válido.', 422);
}

try {
    $pdo = Database::getConnection();

    $stmtCentro = $pdo->prepare("SELECT id_centro, nombre, estado FROM centros WHERE id_centro = :id LIMIT 1");
    $stmtCentro->execute([':id' => $idCentro]);
    $centro = $stmtCentro->fetch();

    if (!$centro || ($centro['estado'] ?? '') !== 'activo') {
        errorResponse('El centro operativo especificado no existe o está inactivo.', 404);
    }

    $centroAnterior = isset($user['id_centro_activo']) ? (int)$user['id_centro_activo'] : null;
    $token = getBearerToken();
    $idUsuario = (int)$user['id_usuario'];
    $idSesion = isset($user['id_sesion']) ? (int)$user['id_sesion'] : 0;

    // Actualizar EXCLUSIVAMENTE el centro activo de ESTA sesión autenticada (aislamiento multi-dispositivo).
    // No se mutan registros en fcm_tokens ni device_tokens: el motor de selección FCM deriva el centro
    // autorizado directamente desde sesiones.id_centro_activo de la sesión vinculada a cada dispositivo.
    if ($idSesion > 0) {
        $stmt = $pdo->prepare("UPDATE sesiones SET id_centro_activo = :id_centro WHERE id_sesion = :sid AND token = :token AND estado = 'activa'");
        $stmt->execute([':id_centro' => $idCentro, ':sid' => $idSesion, ':token' => $token]);
    } else {
        $stmt = $pdo->prepare("UPDATE sesiones SET id_centro_activo = :id_centro WHERE token = :token AND estado = 'activa'");
        $stmt->execute([':id_centro' => $idCentro, ':token' => $token]);
    }

    // Registrar evento operativo en MongoDB Atlas
    SigmurhMongo::registrarEventoOperativo($pdo, [
        'id_centro'   => $idCentro,
        'categoria'   => 'seguridad',
        'tipo_evento' => 'CAMBIO_CENTRO_ACTIVO',
        'actor'       => [
            'id_usuario' => $idUsuario,
            'nombre'     => $user['nombre'] ?? 'Administrador Sistema',
            'rol'        => $user['rol'] ?? 'administrador_sistema',
        ],
        'referencia_relacional' => [
            'tipo_entidad' => 'centros',
            'id_entidad'   => $idCentro,
        ],
        'detalles' => [
            'id_centro_anterior' => $centroAnterior,
            'id_centro_nuevo'    => $idCentro,
            'nombre_centro'      => $centro['nombre'],
            'id_sesion'          => $idSesion,
        ],
    ]);

    successResponse('Centro operativo actualizado correctamente.', [
        'id_centro' => (int)$centro['id_centro'],
        'nombre' => $centro['nombre'],
        'id_centro_anterior' => $centroAnterior,
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar el centro operativo.', 500, 'Error interno del servidor');
}

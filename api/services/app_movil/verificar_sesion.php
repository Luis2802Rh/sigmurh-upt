<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth();

$idCentroUsar = $user['id_centro_activo'] !== null ? (int)$user['id_centro_activo'] : ($user['id_centro'] !== null ? (int)$user['id_centro'] : null);

$nombreCentro = null;
$imagenCentro = null;

if ($idCentroUsar !== null && $idCentroUsar > 0) {
    try {
        $pdo = Database::getConnection();
        $stmtC = $pdo->prepare("SELECT nombre, imagen FROM centros WHERE id_centro = :id LIMIT 1");
        $stmtC->execute([':id' => $idCentroUsar]);
        $centroData = $stmtC->fetch(PDO::FETCH_ASSOC);
        if ($centroData) {
            $nombreCentro = $centroData['nombre'];
            $imagenCentro = $centroData['imagen'];
        }
    } catch (PDOException $e) {
        error_log("Error al obtener centro en verificar_sesion.php: " . $e->getMessage());
    }
}

// Retornar exactamente el contrato JSON completo del usuario
successResponse('Sesión activa.', [
    'usuario' => [
        'id_usuario'       => (int)$user['id_usuario'],
        'nombre'           => $user['nombre'],
        'usuario'          => $user['usuario'] ?? null,
        'correo'           => $user['correo'],
        'rol'              => $user['rol'],
        'estado'           => $user['estado'] ?? 'activo',
        'foto_perfil'      => $user['foto_perfil'] ?? null,
        'id_centro'        => $user['id_centro'] !== null ? (int)$user['id_centro'] : null,
        'nombre_centro'    => $nombreCentro,
        'id_centro_activo' => $idCentroUsar,
        'imagen_centro'    => $imagenCentro
    ]
]);

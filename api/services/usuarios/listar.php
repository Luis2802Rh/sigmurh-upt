<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'nube']);

try {
    $pdo = Database::getConnection();

    if ($user['rol'] === 'administrador') {
        // Administrador de Centro: Solo puede listar Mecánicos de su propio centro
        $id_centro = (int)($user['id_centro'] ?? 0);
        if ($id_centro <= 0) {
            errorResponse('El usuario Administrador no tiene un centro operativo asignado.', 400);
        }

        $stmt = $pdo->prepare("
            SELECT id_usuario, nombre, usuario, correo, rol, estado, foto_perfil, fecha_registro, id_centro 
            FROM usuarios 
            WHERE id_centro = :id_centro AND rol = 'mecanico' 
            ORDER BY nombre ASC
        ");
        $stmt->execute([':id_centro' => $id_centro]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        listResponse($items, count($items), 1, max(count($items), 1), 0, 'Mecánicos del centro obtenidos correctamente.', 'usuarios');
    } else {
        if ($user['rol'] === 'administrador_sistema') {
            $id_centro = requireCentroContext($user);
        } else { // nube
            $id_centro = (int)getQueryParam('id_centro', 0);
            if ($id_centro <= 0) {
                errorResponse('La administración de usuarios debe realizarse especificando el centro operativo correspondiente.', 400);
            }
        }

        $stmt = $pdo->prepare("
            SELECT id_usuario, nombre, usuario, correo, rol, estado, foto_perfil, fecha_registro, id_centro 
            FROM usuarios 
            WHERE id_centro = :id_centro AND rol IN ('administrador', 'mecanico') 
            ORDER BY rol ASC, nombre ASC
        ");
        $stmt->execute([':id_centro' => $id_centro]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        listResponse($items, count($items), 1, max(count($items), 1), 0, 'Usuarios del centro obtenidos correctamente.', 'usuarios');
    }
} catch (PDOException $e) {
    error_log('Error en api/services/usuarios/listar.php: ' . $e->getMessage());
    errorResponse('Error al obtener usuarios.', 500, 'Error interno del servidor');
}

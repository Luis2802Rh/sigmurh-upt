<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'nube']);

$data          = !empty($_POST) ? $_POST : getJsonInput();
$id            = (int)($data['id_usuario'] ?? 0);
$id_centro_env = (int)($data['id_centro'] ?? 0);

if ($user['rol'] === 'administrador_sistema') {
    $id_centro = requireCentroContext($user);
    if ($id_centro_env > 0 && $id_centro_env !== $id_centro) {
        errorResponse('Operación denegada: El centro indicado no coincide con el centro activo de tu sesión.', 403);
    }
} else {
    $id_centro = $id_centro_env;
}

if ($id <= 0 || $id_centro <= 0) {
    errorResponse('El ID de usuario e ID de centro son obligatorios.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el usuario existe en el centro especificado y es administrador o mecánico
    $check = $pdo->prepare("
        SELECT id_usuario, nombre, usuario, rol, foto_perfil 
        FROM usuarios 
        WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico') 
        LIMIT 1
    ");
    $check->execute([':id' => $id, ':id_centro' => $id_centro]);
    $userRow = $check->fetch(PDO::FETCH_ASSOC);

    if (!$userRow) {
        errorResponse('Usuario no encontrado en este centro operativo o pertenece a un rol no eliminable desde este módulo.', 404);
    }

    // 2. Intentar eliminar sesiones y usuario con manejo de integridad
    try {
        $pdo->beginTransaction();

        $delSessions = $pdo->prepare("DELETE FROM sesiones WHERE id_usuario = :id");
        $delSessions->execute([':id' => $id]);

        $delUser = $pdo->prepare("DELETE FROM usuarios WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico')");
        $delUser->execute([':id' => $id, ':id_centro' => $id_centro]);

        $pdo->commit();

        // Borrar foto física si tenía
        if (!empty($userRow['foto_perfil'])) {
            $filePath = __DIR__ . '/../../../../' . $userRow['foto_perfil'];
            if (file_exists($filePath) && is_file($filePath)) {
                @unlink($filePath);
            }
        }

        $roleLabel = ($userRow['rol'] === 'administrador') ? 'Administrador de Centro' : 'Mecánico';
        successResponse("{$roleLabel} '{$userRow['nombre']}' eliminado correctamente.", ['id_usuario' => $id]);

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        
        error_log('No se pudo eliminar usuario de centro por integridad: ' . $e->getMessage());
        errorResponse('No se puede eliminar este usuario porque tiene operaciones u órdenes de servicio vinculadas en este centro. Puede desactivar la cuenta en su lugar.', 400);
    }

} catch (Exception $e) {
    error_log('Error en eliminar usuario de centro: ' . $e->getMessage());
    errorResponse('Error al procesar la eliminación del usuario del centro.', 500);
}

<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../core/helpers.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'nube']);

$data          = !empty($_POST) ? $_POST : getJsonInput();
$id            = (int)($data['id_usuario'] ?? 0);
$id_centro_env = (int)($data['id_centro'] ?? 0);
$estado        = trim($data['estado'] ?? '');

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

allowedValue($estado, ['activo', 'inactivo'], 'estado');

try {
    $pdo = Database::getConnection();

    // Verificar que el usuario existe en este centro y es administrador de centro o mecánico
    $check = $pdo->prepare("
        SELECT id_usuario, nombre, rol 
        FROM usuarios 
        WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico') 
        LIMIT 1
    ");
    $check->execute([':id' => $id, ':id_centro' => $id_centro]);
    $userRow = $check->fetch(PDO::FETCH_ASSOC);

    if (!$userRow) {
        errorResponse('Usuario no encontrado en este centro operativo.', 404);
    }

    $stmt = $pdo->prepare("
        UPDATE usuarios 
        SET estado = :estado 
        WHERE id_usuario = :id AND id_centro = :id_centro AND rol IN ('administrador', 'mecanico')
    ");
    $stmt->execute([
        ':estado'    => $estado,
        ':id'        => $id,
        ':id_centro' => $id_centro
    ]);

    $roleLabel = ($userRow['rol'] === 'administrador') ? 'Administrador de Centro' : 'Mecánico';

    successResponse("Estado del {$roleLabel} '{$userRow['nombre']}' actualizado a '{$estado}'.", [
        'id_usuario' => $id,
        'estado'     => $estado
    ]);

} catch (PDOException $e) {
    error_log('Error cambiando estado de usuario en centro: ' . $e->getMessage());
    errorResponse('Error al cambiar el estado del usuario.', 500);
}

<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../core/helpers.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
requireAuth(['nube']);

$data   = getJsonInput();
$id     = (int)($data['id_usuario'] ?? 0);
$estado = trim($data['estado'] ?? '');

if ($id <= 0) {
    errorResponse('ID de usuario no válido.', 422);
}

allowedValue($estado, ['activo', 'inactivo'], 'estado');

try {
    $pdo = Database::getConnection();

    // Verificar que el usuario existe y es un administrador de sistema
    $check = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE id_usuario = :id AND rol = 'administrador_sistema' LIMIT 1");
    $check->execute([':id' => $id]);
    if (!$check->fetch()) {
        errorResponse('Administrador de sistema no encontrado.', 404);
    }

    $stmt = $pdo->prepare("UPDATE usuarios SET estado = :estado WHERE id_usuario = :id AND rol = 'administrador_sistema'");
    $stmt->execute([
        ':estado' => $estado,
        ':id'     => $id
    ]);

    successResponse('Estado del administrador de sistema actualizado correctamente.', ['id_usuario' => $id, 'estado' => $estado]);

} catch (PDOException $e) {
    error_log('Error cambiando estado del administrador de sistema en nube: ' . $e->getMessage());
    errorResponse('Error al cambiar el estado del administrador de sistema.', 500);
}

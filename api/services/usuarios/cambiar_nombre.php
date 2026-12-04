<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo usuarios autenticados
$userData = requireAuth();
requireMethod('POST');

$data = getJsonInput();
requireFields($data, ['nombre']);

$nombre = trim($data['nombre']);

if (empty($nombre)) {
    errorResponse('El nombre no puede estar vacío o contener solo espacios.', 400);
}

$pdo = Database::getConnection();

try {
    // Actualizar nombre en la base de datos
    $update = $pdo->prepare("UPDATE usuarios SET nombre = ? WHERE id_usuario = ?");
    $update->execute([$nombre, $userData['id_usuario']]);

    successResponse('Nombre actualizado correctamente.', ['nombre' => $nombre]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar el nombre.', 500, 'Error interno del servidor');
}

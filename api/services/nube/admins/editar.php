<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../core/helpers.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
requireAuth(['nube']);

$data = getJsonInput();
$id       = (int)($data['id_usuario'] ?? 0);
$nombre   = trim($data['nombre'] ?? '');
$usuario  = trim($data['usuario'] ?? '');
$correo   = trim($data['correo'] ?? '');

if ($id <= 0) {
    errorResponse('ID de usuario no válido.', 422);
}
if (empty($nombre) || empty($usuario) || empty($correo)) {
    errorResponse('El nombre, usuario y correo son obligatorios.', 400);
}
if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    errorResponse('El formato del correo electrónico no es válido.', 400);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el usuario existe y es administrador de sistema
    $check = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE id_usuario = :id AND rol = 'administrador_sistema' LIMIT 1");
    $check->execute([':id' => $id]);
    if (!$check->fetch()) {
        errorResponse('Administrador de sistema no encontrado.', 404);
    }

    // 2. Verificar duplicado de correo (excluyendo el actual)
    $dupCorreo = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = :correo AND id_usuario != :id LIMIT 1");
    $dupCorreo->execute([':correo' => $correo, ':id' => $id]);
    if ($dupCorreo->fetch()) {
        errorResponse('Ya existe otro usuario registrado con este correo.', 409);
    }

    // 3. Verificar duplicado de nombre de usuario (excluyendo el actual)
    $dupUsuario = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = :usuario AND id_usuario != :id LIMIT 1");
    $dupUsuario->execute([':usuario' => $usuario, ':id' => $id]);
    if ($dupUsuario->fetch()) {
        errorResponse('Ya existe otro usuario registrado con este nombre de usuario.', 409);
    }

    // 4. Actualizar únicamente nombre, usuario y correo
    $stmt = $pdo->prepare("
        UPDATE usuarios
        SET nombre = :nombre, usuario = :usuario, correo = :correo
        WHERE id_usuario = :id AND rol = 'administrador_sistema'
    ");
    $stmt->execute([
        ':nombre'  => $nombre,
        ':usuario' => $usuario,
        ':correo'  => $correo,
        ':id'      => $id
    ]);

    successResponse('Información del administrador de sistema actualizada correctamente.', [
        'id_usuario' => $id,
        'nombre'     => $nombre,
        'usuario'    => $usuario,
        'correo'     => $correo
    ]);

} catch (PDOException $e) {
    error_log('Error actualizando administrador de sistema en nube: ' . $e->getMessage());
    errorResponse('Error al actualizar el administrador de sistema.', 500);
}

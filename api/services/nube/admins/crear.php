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
$nombre             = trim($data['nombre'] ?? '');
$usuario            = trim($data['usuario'] ?? '');
$correo             = trim($data['correo'] ?? '');
$password           = $data['password'] ?? '';
$confirmarPassword  = $data['confirmar_password'] ?? ($data['confirm_password'] ?? '');

if (empty($nombre) || empty($usuario) || empty($correo) || empty($password) || empty($confirmarPassword)) {
    errorResponse('Todos los campos son obligatorios (nombre, usuario, correo, contraseña, confirmación).', 400);
}

if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    errorResponse('El formato del correo electrónico no es válido.', 400);
}

if ($password !== $confirmarPassword) {
    errorResponse('La contraseña y su confirmación no coinciden.', 400);
}

if (strlen($password) < 6) {
    errorResponse('La contraseña debe tener al menos 6 caracteres.', 400);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar duplicados de correo
    $checkCorreo = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = :correo LIMIT 1");
    $checkCorreo->execute([':correo' => $correo]);
    if ($checkCorreo->fetch()) {
        errorResponse('El correo electrónico ya está registrado en el sistema.', 409);
    }

    // 2. Verificar duplicados de usuario
    $checkUsuario = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = :usuario LIMIT 1");
    $checkUsuario->execute([':usuario' => $usuario]);
    if ($checkUsuario->fetch()) {
        errorResponse('El nombre de usuario ya está en uso.', 409);
    }

    // 3. Insertar con asignaciones automáticas (rol = administrador_sistema, id_centro = NULL, estado = activo)
    $stmt = $pdo->prepare("
        INSERT INTO usuarios (nombre, usuario, correo, password_hash, rol, estado, id_centro, fecha_registro)
        VALUES (:nombre, :usuario, :correo, :password_hash, 'administrador_sistema', 'activo', NULL, NOW())
    ");

    $stmt->execute([
        ':nombre'        => $nombre,
        ':usuario'       => $usuario,
        ':correo'        => $correo,
        ':password_hash' => password_hash($password, PASSWORD_BCRYPT),
    ]);

    $newId = (int)$pdo->lastInsertId();

    successResponse('Administrador de sistema registrado correctamente.', [
        'id_usuario' => $newId,
        'usuario'    => $usuario,
        'correo'     => $correo,
        'rol'        => 'administrador_sistema',
        'estado'     => 'activo'
    ], 201);

} catch (PDOException $e) {
    error_log('Error creando administrador de sistema en nube: ' . $e->getMessage());
    errorResponse('Error al registrar el administrador de sistema.', 500);
}

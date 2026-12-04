<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../core/helpers.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'nube']);

$inputData = !empty($_POST) ? $_POST : getJsonInput();

$id_centro_enviado  = (int)($inputData['id_centro'] ?? 0);
$nombre             = trim($inputData['nombre'] ?? '');
$usuario            = trim($inputData['usuario'] ?? '');
$correo             = trim($inputData['correo'] ?? '');
$password           = $inputData['password'] ?? '';
$confirmarPassword  = $inputData['confirmar_password'] ?? ($inputData['confirm_password'] ?? '');
$rol                = trim($inputData['rol'] ?? '');
$estado             = trim($inputData['estado'] ?? 'activo');

if (empty($nombre) || empty($usuario) || empty($correo) || empty($password) || empty($confirmarPassword) || empty($rol)) {
    errorResponse('Todos los campos son obligatorios (nombre, usuario, correo, contraseña, confirmación y rol).', 400);
}

if (!in_array($rol, ['administrador', 'mecanico'], true)) {
    errorResponse('Operación denegada: Este módulo únicamente permite registrar Administradores de Centro o Mecánicos.', 403);
}

if (!in_array($estado, ['activo', 'inactivo'], true)) {
    $estado = 'activo';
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

// El centro se resuelve SIEMPRE desde el contexto autenticado.
// - administrador_sistema: únicamente el centro activo de su sesión (sesiones.id_centro_activo).
//   El request no puede imponer un id_centro distinto.
// - nube: rol global, puede seleccionar cualquier centro existente.
if ($user['rol'] === 'administrador_sistema') {
    $id_centro = requireCentroContext($user);
    if ($id_centro_enviado > 0 && $id_centro_enviado !== $id_centro) {
        errorResponse('Operación denegada: El centro indicado no coincide con el centro activo de tu sesión.', 403);
    }
} else {
    $id_centro = $id_centro_enviado;
}

if ($id_centro <= 0) {
    errorResponse('El ID del centro es obligatorio.', 422);
}

// Process Optional Profile Photo
$fotoPerfilPath = null;
$uploadedFile = $_FILES['foto_perfil'] ?? ($_FILES['foto'] ?? null);

if ($uploadedFile && isset($uploadedFile['error']) && $uploadedFile['error'] === UPLOAD_ERR_OK) {
    try {
        $ext = validateUploadedImage($uploadedFile, 5 * 1024 * 1024); // Max 5MB
        
        $uploadDir = __DIR__ . '/../../../../uploads/usuarios/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        
        $fileName = 'profile_' . time() . '_' . uniqid() . '.' . $ext;
        $destPath = $uploadDir . $fileName;
        
        $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($uploadedFile['tmp_name'], $destPath);
        if (!$moved) {
            errorResponse('Error al guardar la fotografía en el servidor.', 500);
        }
        
        $fotoPerfilPath = 'uploads/usuarios/' . $fileName;
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 400);
    }
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el centro existe
    $checkCentro = $pdo->prepare("SELECT id_centro, nombre FROM centros WHERE id_centro = :id LIMIT 1");
    $checkCentro->execute([':id' => $id_centro]);
    $centroRow = $checkCentro->fetch(PDO::FETCH_ASSOC);
    if (!$centroRow) {
        if ($fotoPerfilPath && file_exists(__DIR__ . '/../../../../' . $fotoPerfilPath)) {
            @unlink(__DIR__ . '/../../../../' . $fotoPerfilPath);
        }
        errorResponse('Centro operativo no encontrado.', 404);
    }

    // 2. Verificar duplicados de correo
    $checkCorreo = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = :correo LIMIT 1");
    $checkCorreo->execute([':correo' => $correo]);
    if ($checkCorreo->fetch()) {
        if ($fotoPerfilPath && file_exists(__DIR__ . '/../../../../' . $fotoPerfilPath)) {
            @unlink(__DIR__ . '/../../../../' . $fotoPerfilPath);
        }
        errorResponse('El correo electrónico ya está registrado en el sistema.', 409);
    }

    // 3. Verificar duplicados de usuario
    $checkUsuario = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = :usuario LIMIT 1");
    $checkUsuario->execute([':usuario' => $usuario]);
    if ($checkUsuario->fetch()) {
        if ($fotoPerfilPath && file_exists(__DIR__ . '/../../../../' . $fotoPerfilPath)) {
            @unlink(__DIR__ . '/../../../../' . $fotoPerfilPath);
        }
        errorResponse('El nombre de usuario ya está en uso.', 409);
    }

    // 4. Insertar usuario vinculado al centro automáticamente
    $stmt = $pdo->prepare("
        INSERT INTO usuarios (nombre, usuario, correo, password_hash, rol, estado, foto_perfil, id_centro, fecha_registro)
        VALUES (:nombre, :usuario, :correo, :password_hash, :rol, :estado, :foto_perfil, :id_centro, NOW())
    ");

    $stmt->execute([
        ':nombre'        => $nombre,
        ':usuario'       => $usuario,
        ':correo'        => $correo,
        ':password_hash' => password_hash($password, PASSWORD_BCRYPT),
        ':rol'           => $rol,
        ':estado'        => $estado,
        ':foto_perfil'   => $fotoPerfilPath,
        ':id_centro'     => $id_centro
    ]);

    $newId = (int)$pdo->lastInsertId();
    $roleLabel = ($rol === 'administrador') ? 'Administrador de Centro' : 'Mecánico';

    successResponse("{$roleLabel} registrado correctamente para '{$centroRow['nombre']}'.", [
        'id_usuario'  => $newId,
        'nombre'      => $nombre,
        'usuario'     => $usuario,
        'correo'      => $correo,
        'rol'         => $rol,
        'estado'      => $estado,
        'foto_perfil' => $fotoPerfilPath,
        'id_centro'   => $id_centro
    ], 201);

} catch (PDOException $e) {
    if ($fotoPerfilPath && file_exists(__DIR__ . '/../../../../' . $fotoPerfilPath)) {
        @unlink(__DIR__ . '/../../../../' . $fotoPerfilPath);
    }
    error_log('Error creando usuario de centro: ' . $e->getMessage());
    errorResponse('Error al registrar el usuario en el centro operativo.', 500);
}

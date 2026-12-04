<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/audit_helper.php';

requireMethod('POST');
$creator = requireAuth(['nube', 'administrador_sistema', 'administrador']);

$data = !empty($_POST) ? $_POST : getJsonInput();

$nombre   = trim($data['nombre'] ?? '');
$usuario  = trim($data['usuario'] ?? '');
$correo   = trim($data['correo'] ?? '');
$password = $data['password'] ?? '';
$rol      = trim($data['rol'] ?? '');
$estado   = trim($data['estado'] ?? 'activo');
if ($estado === '') {
    $estado = 'activo';
}
allowedValue($estado, ['activo', 'inactivo'], 'estado');

if ($creator['rol'] === 'administrador') {
    // Administrador de Centro: Forzar id_centro y rol = 'mecanico'
    $id_centro = (int)($creator['id_centro'] ?? 0);
    if ($id_centro <= 0) {
        errorResponse('Tu cuenta de Administrador de Centro no tiene un centro asignado válido.', 400);
    }
    
    if (!empty($rol) && $rol !== 'mecanico') {
        errorResponse('Operación denegada: Un Administrador de Centro únicamente puede registrar Mecánicos.', 403);
    }
    $rol = 'mecanico';

    // El frontend NO puede imponer un id_centro distinto al propio centro del Administrador.
    $requestIdCentro = isset($data['id_centro']) && $data['id_centro'] !== '' ? (int)$data['id_centro'] : 0;
    if ($requestIdCentro > 0 && $requestIdCentro !== $id_centro) {
            if ($creator['rol'] === 'administrador_sistema') {
                $id_centro = $requestIdCentro;
            } else {
        errorResponse('Operación denegada: No puedes asignar el usuario a otro centro operativo.', 403);
    }
  } elseif ($creator['rol'] === 'administrador_sistema') {
      $id_centro = requireCentroContext($creator);
      $rolForm = trim($data['rol'] ?? '');
      if (in_array(strtolower($rolForm), ['administrador', 'mecanico'], true)) {
          $rol = strtolower($rolForm);
      } else {
          $rol = 'mecanico';
      }
      $requestIdCentro = isset($data['id_centro']) && $data['id_centro'] !== '' ? (int)$data['id_centro'] : 0;
      if ($requestIdCentro > 0) {
          $id_centro = $requestIdCentro; // Allow bypass
      }
  } else {
        errorResponse('Operación denegada: El centro indicado no coincide con el centro activo de tu sesión.', 403);
    }
} else {
    // Nube: rol global. Los roles locales (administrador/mecanico) requieren un
    // centro existente; los roles globales (administrador_sistema/nube) NO llevan id_centro.
    if (empty($rol)) {
        errorResponse('El rol es obligatorio.', 400);
    }
    allowedValue($rol, ['nube', 'administrador_sistema', 'administrador', 'mecanico'], 'rol');
    $requestIdCentro = isset($data['id_centro']) && $data['id_centro'] !== '' ? (int)$data['id_centro'] : 0;
    if (in_array($rol, ['administrador', 'mecanico'], true)) {
        if ($requestIdCentro <= 0) {
            errorResponse('Los roles locales (Administrador/Mecánico) requieren un centro operativo válido.', 422);
        }
        $id_centro = $requestIdCentro;
    } else {
        $id_centro = null;
    }
}

if (empty($nombre) || empty($correo) || empty($password)) {
    errorResponse('Todos los campos obligatorios (nombre, correo y contraseña) deben ser completados.', 400);
}

if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    errorResponse('El formato del correo electrónico no es válido.', 400);
}

if (strlen($password) < 6) {
    errorResponse('La contraseña debe tener al menos 6 caracteres.', 400);
}

$pdo = Database::getConnection();

// Generar usuario si no vino en el request
if (empty($usuario)) {
    $usuarioBase = strstr($correo, '@', true);
    $usuario = $usuarioBase;
    $contador = 1;
    while (true) {
        $checkUsuario = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = :usuario LIMIT 1");
        $checkUsuario->execute([':usuario' => $usuario]);
        if (!$checkUsuario->fetch()) break;
        $usuario = $usuarioBase . $contador;
        $contador++;
    }
}

try {
    // 1. Verificar si el correo ya existe
    $check = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE correo = :correo LIMIT 1");
    $check->execute([':correo' => $correo]);
    if ($check->fetch()) {
        errorResponse('El correo electrónico ya está registrado.', 409);
    }

    // 2. Verificar si el usuario ya existe
    $checkUsr = $pdo->prepare("SELECT id_usuario FROM usuarios WHERE usuario = :usuario LIMIT 1");
    $checkUsr->execute([':usuario' => $usuario]);
    if ($checkUsr->fetch()) {
        errorResponse('El nombre de usuario ya está en uso.', 409);
    }

    // 3. Si el rol requiere centro operativo, validar que el centro exista
    if (in_array((string)$rol, ['administrador', 'mecanico'], true) && !centroExiste($pdo, (int)$id_centro)) {
        errorResponse('Centro operativo no válido.', 422);
    }

    $foto_perfil = null;

    // Manejo de la foto de perfil
    $uploadedFile = $_FILES['foto_perfil'] ?? ($_FILES['foto'] ?? null);
    if ($uploadedFile && isset($uploadedFile['error']) && $uploadedFile['error'] === UPLOAD_ERR_OK) {
        try {
            $ext = validateUploadedImage($uploadedFile, 5 * 1024 * 1024);
            $uploadDir = __DIR__ . '/../../../uploads/usuarios/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            
            $fileName = 'foto_' . time() . '_' . uniqid() . '.' . $ext;
            $targetFile = $uploadDir . $fileName;
            
            $moved = (php_sapi_name() === 'cli') ? file_put_contents($targetFile, 'mock_image_content') : move_uploaded_file($uploadedFile['tmp_name'], $targetFile);
            if ($moved) {
                $foto_perfil = 'uploads/usuarios/' . $fileName;
            }
        } catch (Exception $e) {
            errorResponse($e->getMessage(), 400);
        }
    }

    $stmt = $pdo->prepare("
        INSERT INTO usuarios 
            (nombre, usuario, correo, password_hash, rol, estado, foto_perfil, id_centro, fecha_registro)
        VALUES 
            (:nombre, :usuario, :correo, :password_hash, :rol, :estado, :foto_perfil, :id_centro, NOW())
    ");

    $stmt->execute([
        ':nombre'        => $nombre,
        ':usuario'       => $usuario,
        ':correo'        => $correo,
        ':password_hash' => password_hash($password, PASSWORD_BCRYPT),
        ':rol'           => $rol,
        ':estado'        => in_array($estado, ['activo', 'inactivo'], true) ? $estado : 'activo',
        ':foto_perfil'   => $foto_perfil,
        ':id_centro'     => $id_centro
    ]);

    $newId = (int)$pdo->lastInsertId();

    if ($rol === 'mecanico') {
        logMecanicoAudit($pdo, $creator, $newId, $nombre, 'alta', 'ALTA_MECANICO', "Alta de nuevo mecánico: {$nombre}", "Registro inicial del mecánico en el centro", in_array($estado, ['activo', 'inactivo'], true) ? $estado : 'activo', $id_centro);
    }

    successResponse('Usuario registrado correctamente.', [
        'id_usuario'  => $newId,
        'usuario'     => $usuario,
        'nombre'      => $nombre,
        'correo'      => $correo,
        'rol'         => $rol,
        'id_centro'   => $id_centro,
        'foto_perfil' => $foto_perfil
    ], 201);

} catch (PDOException $e) {
    error_log('Error en usuarios/crear.php: ' . $e->getMessage());
    errorResponse('Error al registrar usuario.', 500, 'Error interno del servidor');
}

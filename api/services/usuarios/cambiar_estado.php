<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/audit_helper.php';

requireMethod('POST');
$currentUser = requireAuth(['nube', 'administrador_sistema', 'administrador']);

$data = !empty($_POST) ? $_POST : getJsonInput();

$id_usuario = isset($data['id_usuario']) ? (int)$data['id_usuario'] : 0;
$estado     = trim($data['estado'] ?? ($data['estatus'] ?? ''));

if ($id_usuario <= 0 || empty($estado)) {
    errorResponse('Los campos id_usuario y estado son obligatorios.', 400);
}

allowedValue($estado, ['activo', 'inactivo'], 'estado');

if ($id_usuario === (int)$currentUser['id_usuario']) {
    errorResponse('No puedes desactivar tu propia cuenta.', 400);
}

try {
    $pdo = Database::getConnection();

    // Check target user
    $check = $pdo->prepare("SELECT id_usuario, nombre, rol, id_centro FROM usuarios WHERE id_usuario = :id LIMIT 1");
    $check->execute([':id' => $id_usuario]);
    $targetUser = $check->fetch(PDO::FETCH_ASSOC);

    if (!$targetUser) {
        errorResponse('Usuario no encontrado.', 404);
    }

    if ($currentUser['rol'] === 'administrador') {
        $adminCentro = (int)($currentUser['id_centro'] ?? 0);
        if ($targetUser['id_centro'] != $adminCentro || $targetUser['rol'] !== 'mecanico') {
            errorResponse('Acceso denegado: Únicamente puedes modificar el estado de Mecánicos de tu centro operativo.', 403);
        }
    } elseif ($currentUser['rol'] === 'administrador_sistema') {
        $centroContext = requireCentroContext($currentUser);
        if (!in_array($targetUser['rol'], ['administrador', 'mecanico'], true)) {
            errorResponse('Acceso denegado: Este módulo únicamente administra usuarios de centro (Administrador/Mecánico).', 403);
        }
        if ((int)$targetUser['id_centro'] !== $centroContext) {
            errorResponse('Acceso denegado: El usuario no pertenece al centro operativo activo de tu sesión.', 403);
        }
    } elseif ($targetUser['rol'] === 'nube' || $targetUser['rol'] === 'administrador_sistema') {
        errorResponse('No se pueden modificar cuentas de nivel sistema desde este módulo.', 403);
    }

    $stmt = $pdo->prepare("UPDATE usuarios SET estado = :estado WHERE id_usuario = :id_usuario");
    $stmt->execute([
        ':estado'     => $estado,
        ':id_usuario' => $id_usuario
    ]);

    if ($estado === 'inactivo') {
        $stmtExpire = $pdo->prepare("UPDATE sesiones SET estado = 'expirada' WHERE id_usuario = :id_usuario AND estado = 'activa'");
        $stmtExpire->execute([':id_usuario' => $id_usuario]);
    }

    if ($targetUser['rol'] === 'mecanico') {
        $tipoTraz = ($estado === 'activo') ? 'ACTIVACION_MECANICO' : 'DESACTIVACION_MECANICO';
        logMecanicoAudit($pdo, $currentUser, $id_usuario, $targetUser['nombre'], $estado, $tipoTraz, "Cambio de estado a {$estado} para mecánico: {$targetUser['nombre']}", "Estado actualizado", $estado, (int)$targetUser['id_centro']);
    }

    successResponse("Estado del usuario '{$targetUser['nombre']}' actualizado a {$estado}.");

} catch (PDOException $e) {
    error_log('Error en cambiar_estado.php: ' . $e->getMessage());
    errorResponse('Error al actualizar el estado del usuario.', 500, 'Error interno del servidor');
}


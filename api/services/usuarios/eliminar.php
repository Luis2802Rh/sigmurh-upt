<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/audit_helper.php';

requireMethod('POST');
$currentUser = requireAuth(['nube', 'administrador_sistema', 'administrador']);

$data = !empty($_POST) ? $_POST : getJsonInput();
$id_usuario = (int)($data['id_usuario'] ?? 0);

if ($id_usuario <= 0) {
    errorResponse('El ID de usuario es obligatorio.', 422);
}

if ($id_usuario === (int)$currentUser['id_usuario']) {
    errorResponse('No puedes eliminar tu propia cuenta.', 400);
}

try {
    $pdo = Database::getConnection();

    $check = $pdo->prepare("SELECT id_usuario, nombre, rol, id_centro, foto_perfil FROM usuarios WHERE id_usuario = :id LIMIT 1");
    $check->execute([':id' => $id_usuario]);
    $targetUser = $check->fetch(PDO::FETCH_ASSOC);

    if (!$targetUser) {
        errorResponse('Usuario no encontrado.', 404);
    }

    if ($currentUser['rol'] === 'administrador') {
        $adminCentro = (int)($currentUser['id_centro'] ?? 0);
        if ($targetUser['id_centro'] != $adminCentro || $targetUser['rol'] !== 'mecanico') {
            errorResponse('Acceso denegado: Únicamente puedes eliminar Mecánicos pertenecientes a tu centro operativo.', 403);
        }
    } elseif ($currentUser['rol'] === 'administrador_sistema') {
        $centroContext = requireCentroContext($currentUser);
        if (!in_array($targetUser['rol'], ['administrador', 'mecanico'], true)) {
            errorResponse('Acceso denegado: Este módulo únicamente administra usuarios de centro (Administrador/Mecánico).', 403);
        }
        if ($userData['rol'] !== 'administrador_sistema' && (int)$targetUser['id_centro'] !== $centroContext) {
            errorResponse('Acceso denegado: El usuario no pertenece al centro operativo activo de tu sesión.', 403);
        }
    } elseif ($targetUser['rol'] === 'nube' || $targetUser['rol'] === 'administrador_sistema') {
        errorResponse('No se pueden eliminar cuentas de nivel sistema desde este módulo.', 403);
    }

    try {
        $pdo->beginTransaction();

        $delSessions = $pdo->prepare("DELETE FROM sesiones WHERE id_usuario = :id");
        $delSessions->execute([':id' => $id_usuario]);

        $delUser = $pdo->prepare("DELETE FROM usuarios WHERE id_usuario = :id");
        $delUser->execute([':id' => $id_usuario]);

        $pdo->commit();

        if ($targetUser['rol'] === 'mecanico') {
            logMecanicoAudit($pdo, $currentUser, $id_usuario, $targetUser['nombre'], 'baja', 'ELIMINACION_MECANICO', "Eliminación permanente de mecánico: {$targetUser['nombre']}", "Registro eliminado de la base de datos por administrador", 'inactivo', (int)$targetUser['id_centro']);
        }

        if (!empty($targetUser['foto_perfil'])) {
            $filePath = __DIR__ . '/../../../' . $targetUser['foto_perfil'];
            if (file_exists($filePath) && is_file($filePath)) {
                @unlink($filePath);
            }
        }

        successResponse("Mecánico '{$targetUser['nombre']}' eliminado correctamente.", ['id_usuario' => $id_usuario]);

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error en eliminar usuario: ' . $e->getMessage());
        errorResponse('No se puede eliminar este usuario porque tiene operaciones u órdenes asociadas. Puede desactivarlo en su lugar.', 400);
    }

} catch (Exception $e) {
    error_log('Error en usuarios/eliminar.php: ' . $e->getMessage());
    errorResponse('Error al procesar la eliminación del usuario.', 500);
}


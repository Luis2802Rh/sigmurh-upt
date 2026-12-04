<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$currentUser = requireAuth(['administrador', 'administrador_sistema']);

$data   = getJsonInput();
$id     = (int)($data['id_centro'] ?? 0);
$estado = trim((string)($data['estado'] ?? ''));

if ($id <= 0) {
    errorResponse('ID de centro no válido.', 422);
}

if (!in_array($estado, ['activo', 'inactivo'], true)) {
    errorResponse('Estado inválido.', 422);
}

if ($currentUser['rol'] === 'administrador') {
    $adminCentro = (int)($currentUser['id_centro'] ?? 0);
    if ($adminCentro <= 0 || $id !== $adminCentro) {
        errorResponse('No tienes permisos para modificar el estado de este centro operativo.', 403);
    }
}

try {
    $pdo = Database::getConnection();

    $check = $pdo->prepare("SELECT id_centro FROM centros WHERE id_centro = :id LIMIT 1");
    $check->execute([':id' => $id]);
    if (!$check->fetch()) {
        errorResponse('Centro no encontrado.', 404);
    }

    $pdo->beginTransaction();

    // 1. Actualizar el estado del centro operativo
    $stmtCentro = $pdo->prepare("UPDATE centros SET estado = :estado WHERE id_centro = :id");
    $stmtCentro->execute([':estado' => $estado, ':id' => $id]);

    // 2. Sincronizar el estado de las cuentas del centro (administrador y mecánico)
    if ($estado === 'inactivo') {
        // Al desactivar: solo los activos pasan a inactivos y se marcan
        $stmtUsuarios = $pdo->prepare("
            UPDATE usuarios 
            SET estado = 'inactivo', suspendido_por_centro = 1 
            WHERE id_centro = :id 
              AND rol IN ('administrador', 'mecanico')
              AND estado = 'activo'
        ");
        $stmtUsuarios->execute([':id' => $id]);

        // 3. Expirar sesiones activas de los usuarios suspendidos por el centro
        $stmtSesiones = $pdo->prepare("
            UPDATE sesiones 
            SET estado = 'expirada' 
            WHERE id_usuario IN (
                SELECT id_usuario 
                FROM usuarios 
                WHERE id_centro = :id 
                  AND suspendido_por_centro = 1
            ) AND estado = 'activa'
        ");
        $stmtSesiones->execute([':id' => $id]);
    } else {
        // Al reactivar: solo los que fueron suspendidos por el centro vuelven a activo
        $stmtUsuarios = $pdo->prepare("
            UPDATE usuarios 
            SET estado = 'activo', suspendido_por_centro = 0 
            WHERE id_centro = :id 
              AND rol IN ('administrador', 'mecanico')
              AND suspendido_por_centro = 1
        ");
        $stmtUsuarios->execute([':id' => $id]);
    }

    $pdo->commit();

    $msg = ($estado === 'inactivo')
        ? 'Centro desactivado correctamente. Las cuentas administrativas y de mecánicos pertenecientes a este centro fueron desactivadas.'
        : 'Centro reactivado correctamente. Las cuentas administrativas y de mecánicos pertenecientes a este centro fueron reactivadas.';

    successResponse($msg, ['id_centro' => $id, 'estado' => $estado]);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Error cambiando estado de centro: ' . $e->getMessage());
    errorResponse('Error al cambiar el estado del centro.', 500);
}


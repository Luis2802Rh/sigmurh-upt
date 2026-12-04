<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
requireAuth(['nube']);

$data   = getJsonInput();
$id     = (int)($data['id_centro'] ?? 0);
$estado = trim((string)($data['estado'] ?? ''));

if ($id <= 0) {
    errorResponse('ID de centro no válido.', 422);
}

allowedValue($estado, ['activo', 'inactivo'], 'estado');

try {
    $pdo = Database::getConnection();

    // Verificar que el centro existe
    $check = $pdo->prepare("SELECT id_centro FROM centros WHERE id_centro = :id LIMIT 1");
    $check->execute([':id' => $id]);
    if (!$check->fetch()) {
        errorResponse('Centro no encontrado.', 404);
    }

    $pdo->beginTransaction();

    // 1. Actualizar el estado del centro operativo
    $stmt = $pdo->prepare("UPDATE centros SET estado = :estado WHERE id_centro = :id");
    $stmt->execute([
        ':estado' => $estado,
        ':id'     => $id
    ]);

    // 2. Sincronizar el estado de las cuentas pertenecientes al centro (administrador y mecánico)
    // Basado EXCLUSIVAMENTE en la relación real de la base de datos: usuarios.id_centro = centros.id_centro
    $stmtUsuarios = $pdo->prepare("
        UPDATE usuarios 
        SET estado = :estado 
        WHERE id_centro = :id 
          AND rol IN ('administrador', 'mecanico')
    ");
    $stmtUsuarios->execute([':estado' => $estado, ':id' => $id]);

    // 3. Si el centro se desactiva, expirar sesiones activas de sus usuarios locales
    if ($estado === 'inactivo') {
        $stmtSesiones = $pdo->prepare("
            UPDATE sesiones 
            SET estado = 'expirada' 
            WHERE id_usuario IN (
                SELECT id_usuario 
                FROM usuarios 
                WHERE id_centro = :id 
                  AND rol IN ('administrador', 'mecanico')
            ) AND estado = 'activa'
        ");
        $stmtSesiones->execute([':id' => $id]);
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
    error_log('Error cambiando estado del centro en nube: ' . $e->getMessage());
    errorResponse('Error al cambiar el estado del centro.', 500);
}


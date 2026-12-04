<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$currentUser = requireAuth(['nube', 'administrador_sistema']);

$data   = getJsonInput();
$id     = (int)($data['id_centro'] ?? 0);

$confirmacion = strtoupper(trim($data['confirmacion'] ?? ''));

if ($id <= 0) {
    errorResponse('ID de centro no válido.', 422);
}

if ($confirmacion !== 'ELIMINAR') {
    errorResponse('Confirmación de seguridad requerida. Debe enviar "ELIMINAR".', 400);
}

try {
    $pdo = Database::getConnection();

    // Verificar si existe y si está inactivo
    $check = $pdo->prepare("SELECT estado FROM centros WHERE id_centro = :id LIMIT 1");
    $check->execute([':id' => $id]);
    $centro = $check->fetch(PDO::FETCH_ASSOC);

    if (!$centro) {
        errorResponse('Centro no encontrado.', 404);
    }

    if ($centro['estado'] !== 'inactivo' && $centro['estado'] !== 'inactiva') {
        errorResponse('No se puede eliminar un centro que no está inactivo.', 409);
    }

    $pdo->beginTransaction();

    // Desactivar restricciones de llaves foráneas temporalmente para garantizar la eliminación masiva
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    // 1. Eliminar datos asociados a los usuarios locales del centro (sesiones, tokens, notificaciones)
    $pdo->prepare("DELETE FROM sesiones WHERE id_usuario IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM fcm_tokens WHERE id_usuario IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM device_tokens WHERE usuario_id IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM push_logs WHERE user_id IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM notification_queue WHERE user_id IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM alertas_usuario_estado WHERE id_usuario IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM alertas_usuario_estado WHERE id_alerta IN (SELECT id_alerta FROM alertas WHERE id_centro = :id)")->execute([':id' => $id]);

    // 2. Eliminar evidencias y detalles de servicios mecánicos
    $pdo->prepare("DELETE FROM evidencias_servicios WHERE id_servicio IN (SELECT id_servicio FROM servicios_mecanicos WHERE id_centro = :id)")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM servicio_refacciones WHERE id_servicio IN (SELECT id_servicio FROM servicios_mecanicos WHERE id_centro = :id)")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM servicio_empleados WHERE id_centro = :id")->execute([':id' => $id]);

    // 3. Eliminar asignaciones y dependencias de unidades
    $pdo->prepare("DELETE FROM herramientas_asignadas_unidades WHERE id_unidad IN (SELECT id_unidad FROM unidades WHERE id_centro = :id)")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM unidad_refaccion WHERE id_unidad IN (SELECT id_unidad FROM unidades WHERE id_centro = :id)")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM incidencias WHERE id_unidad IN (SELECT id_unidad FROM unidades WHERE id_centro = :id1) OR id_empleado IN (SELECT id_empleado FROM empleados WHERE id_centro = :id2) OR id_usuario IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id3 AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id1' => $id, ':id2' => $id, ':id3' => $id]);

    // 4. Eliminar asignaciones y dependencias de empleados
    $pdo->prepare("DELETE FROM herramientas_asignadas_empleados WHERE id_empleado IN (SELECT id_empleado FROM empleados WHERE id_centro = :id)")->execute([':id' => $id]);
    
    // 5. Eliminar movimientos con id_centro
    $pdo->prepare("DELETE FROM movimientos_empleados WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM movimientos_herramientas WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM movimientos_mantenimientos WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM movimientos_refacciones WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM movimientos_unidades WHERE id_centro = :id")->execute([':id' => $id]);
    
    // 6. Eliminar prestamos, alertas y notificaciones
    $pdo->prepare("DELETE FROM prestamos_herramientas WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM alertas WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM notificaciones WHERE id_centro = :id")->execute([':id' => $id]);

    // 7. Eliminar entidades operativas directas
    $pdo->prepare("DELETE FROM servicios_mecanicos WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM empleado_unidades WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM empleados WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM unidades WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM refacciones WHERE id_centro = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM herramientas WHERE id_centro = :id")->execute([':id' => $id]);

    // 8. Limpieza adicional global
    $pdo->prepare("DELETE FROM auditoria_eliminaciones WHERE id_usuario IN (SELECT id_usuario FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema'))")->execute([':id' => $id]);

    // 9. Eliminar usuarios del centro (con precaución)
    $pdo->prepare("DELETE FROM usuarios WHERE id_centro = :id AND rol NOT IN ('nube', 'administrador_sistema')")->execute([':id' => $id]);

    // 10. Finalmente, eliminar el centro
    $pdo->prepare("DELETE FROM centros WHERE id_centro = :id")->execute([':id' => $id]);

    // Reactivar restricciones
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $pdo->commit();

    successResponse('Centro eliminado permanentemente', ['id_centro' => $id]);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Error eliminando centro permanentemente: ' . $e->getMessage());
    errorResponse('Error interno al intentar eliminar el centro.', 500);
} finally {
    if (isset($pdo)) {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}

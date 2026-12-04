<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico']);
$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);

$id_empleado = $data['id_empleado'] ?? null;
$id_unidad = $data['id_unidad'] ?? null;
$fecha_vinculacion = $data['fecha_vinculacion'] ?? date('Y-m-d');

$rolesPermitidos = ['operador_principal', 'operador_secundario', 'responsable', 'mecanico', 'auxiliar', 'operador'];
$rol_asignacion = isset($data['rol_asignacion']) && in_array($data['rol_asignacion'], $rolesPermitidos, true)
    ? $data['rol_asignacion']
    : 'operador';

if (!$id_empleado) {
    errorResponse('Se requiere el ID del empleado.', 400);
}

try {
    $pdo = Database::getConnection();
    
    if (!$id_unidad) {
        errorResponse('Se requiere el ID de la unidad.', 400);
    }

    // Obtener y validar centro del empleado
    $stmtEmp = $pdo->prepare("SELECT id_centro, nombre FROM empleados WHERE id_empleado = ?");
    $stmtEmp->execute([$id_empleado]);
    $empRow = $stmtEmp->fetch(PDO::FETCH_ASSOC);
    if (!$empRow) {
        errorResponse('El empleado no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$empRow['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para vincular un empleado de otro centro operativo.', 403);
    }
    $empNombre = $empRow['nombre'] ?: "Empleado #$id_empleado";
    $empCentro = (int)$empRow['id_centro'];

    // Obtener y validar centro de la unidad
    $stmtUnit = $pdo->prepare("SELECT id_centro FROM unidades WHERE id_unidad = ?");
    $stmtUnit->execute([$id_unidad]);
    $uCenter = $stmtUnit->fetchColumn();
    if ($uCenter === false) {
        errorResponse('La unidad no existe.', 404);
    }
    if ((int)$uCenter !== $empCentro) {
        errorResponse('No se puede vincular un empleado con una unidad perteneciente a otro centro operativo.', 403);
    }
    
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("INSERT INTO empleado_unidades 
        (id_empleado, id_unidad, fecha_vinculacion, rol_asignacion, estado, id_centro)
        VALUES (:id_empleado, :id_unidad, :fecha, :rol, 'activo', :id_centro)
        ON DUPLICATE KEY UPDATE 
            fecha_vinculacion = VALUES(fecha_vinculacion),
            rol_asignacion = VALUES(rol_asignacion),
            estado = 'activo',
            fecha_desvinculacion = NULL,
            id_centro = VALUES(id_centro)");
    $stmt->execute([
        ':id_empleado' => $id_empleado,
        ':id_unidad'   => $id_unidad,
        ':fecha'       => $fecha_vinculacion,
        ':rol'         => $rol_asignacion,
        ':id_centro'   => $empCentro,
    ]);
    
    // Registrar log de auditoría
    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_unidad, :id_usuario, 'asignacion', 'ASIGNACION_EMPLEADO', :motivo, :observaciones, :id_centro)");
    $stmtAudit->execute([
        ':id_unidad' => $id_unidad,
        ':id_usuario' => $user['id_usuario'],
        ':motivo' => "Empleado asignado a unidad: " . $empNombre . " [Rol: $rol_asignacion]",
        ':observaciones' => "ID Empleado: $id_empleado\nFecha vinculación: $fecha_vinculacion\nRol asignación: $rol_asignacion",
        ':id_centro' => $empCentro
    ]);

    $pdo->commit();
    
    successResponse('Unidad vinculada correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al actualizar vinculación.', 500, 'Error interno del servidor');
}


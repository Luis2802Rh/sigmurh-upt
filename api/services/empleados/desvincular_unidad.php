<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico']);
$data = (!empty($_POST) && is_array($_POST)) ? $_POST : getJsonInput();
$centroFilter = getCentroContext($user, $data);

$id_empleado = $data['id_empleado'] ?? null;
$id_unidad = $data['id_unidad'] ?? null;

if (!$id_empleado || !$id_unidad) {
    errorResponse('Se requiere el ID del empleado y de la unidad.', 400);
}

try {
    $pdo = Database::getConnection();

    // Obtener y validar centro del empleado
    $stmtEmp = $pdo->prepare("SELECT id_centro, nombre FROM empleados WHERE id_empleado = ?");
    $stmtEmp->execute([$id_empleado]);
    $empRow = $stmtEmp->fetch(PDO::FETCH_ASSOC);
    if (!$empRow) {
        errorResponse('El empleado no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$empRow['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para desvincular un empleado de otro centro operativo.', 403);
    }

    // Obtener y validar centro de la unidad
    $stmtUni = $pdo->prepare("SELECT id_centro, nombre_unidad FROM unidades WHERE id_unidad = ?");
    $stmtUni->execute([$id_unidad]);
    $uniRow = $stmtUni->fetch(PDO::FETCH_ASSOC);
    if (!$uniRow) {
        errorResponse('La unidad no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$uniRow['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para desvincular una unidad de otro centro operativo.', 403);
    }

    $empNombre = $empRow['nombre'] ?: "Empleado #$id_empleado";
    $uniNombre = $uniRow['nombre_unidad'] ?: "Unidad #$id_unidad";
    $empCentro = (int)$empRow['id_centro'];
    
    $pdo->beginTransaction();

    // 1. Desactivar en tabla pivot empleado_unidades (cambiar a estado historico)
    $stmtPivot = $pdo->prepare(
        "UPDATE empleado_unidades 
         SET estado = 'historico', fecha_desvinculacion = :fecha_desv
         WHERE id_empleado = :id_empleado AND id_unidad = :id_unidad AND estado = 'activo'"
    );
    $stmtPivot->execute([
        ':id_empleado'  => $id_empleado,
        ':id_unidad'    => $id_unidad,
        ':fecha_desv'   => date('Y-m-d'),
    ]);
    $pivotAffected = $stmtPivot->rowCount();

    // 2. Limpiar vinculación directa en la tabla empleados si apunta a esta unidad
    $stmtDirect = $pdo->prepare(
        "UPDATE empleados SET id_unidad = NULL
         WHERE id_empleado = :id_empleado AND id_unidad = :id_unidad"
    );
    $stmtDirect->execute([
        ':id_empleado' => $id_empleado,
        ':id_unidad'   => $id_unidad,
    ]);
    $directAffected = $stmtDirect->rowCount();

    if ($pivotAffected === 0 && $directAffected === 0) {
        $pdo->rollBack();
        errorResponse('No existe una vinculación activa entre este empleado y la unidad.', 404);
    }

    // 3. Registrar log de auditoría en movimientos_unidades
    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_unidad, :id_usuario, 'desasignacion', 'DESASIGNACION_EMPLEADO', :motivo, :observaciones, :id_centro)");
    $stmtAudit->execute([
        ':id_unidad' => $id_unidad,
        ':id_usuario' => $user['id_usuario'],
        ':motivo' => "Desvinculación de empleado: " . $empNombre . " de la unidad: " . $uniNombre . " [Histórico conservado]",
        ':observaciones' => "ID Empleado: $id_empleado | ID Unidad: $id_unidad\nFecha desvinculación: " . date('Y-m-d'),
        ':id_centro' => $empCentro
    ]);

    $pdo->commit();
    
    successResponse('Desvinculación realizada correctamente.');
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar vinculación.', 500, 'Error interno del servidor');
}


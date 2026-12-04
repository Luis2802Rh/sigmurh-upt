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
$id = isset($data['id_empleado']) ? (int)$data['id_empleado'] : 0;

if ($id <= 0) {
    errorResponse('ID de empleado no válido.', 400);
}

try {
    $pdo = Database::getConnection();

    // 1. Validar si tiene unidades/vehículos asignados
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM empleado_unidades WHERE id_empleado = ?");
    $stmt->execute([$id]);
    $countUnidades = (int)$stmt->fetchColumn();
    if ($countUnidades > 0) {
        errorResponse("No es posible eliminar este empleado porque tiene {$countUnidades} unidades asignadas.", 400);
    }

    // 2. Validar si tiene herramientas asignadas
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM herramientas_asignadas_empleados WHERE id_empleado = ?");
    $stmt->execute([$id]);
    $countHerramientas = (int)$stmt->fetchColumn();
    if ($countHerramientas > 0) {
        errorResponse("No es posible eliminar este empleado porque tiene {$countHerramientas} herramientas asignadas.", 400);
    }

    // 3. Validar si tiene préstamos de herramientas activos (estado = 'prestada')
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM prestamos_herramientas WHERE id_empleado = ? AND estado = 'prestada'");
    $stmt->execute([$id]);
    $countPrestamosActivos = (int)$stmt->fetchColumn();
    if ($countPrestamosActivos > 0) {
        errorResponse("No es posible eliminar este empleado porque tiene {$countPrestamosActivos} préstamos de herramientas activos (resguardos pendientes).", 400);
    }

    // Iniciar transacción
    $pdo->beginTransaction();

    // Fetch employee snapshot before deleting
    $stmtEmp = $pdo->prepare("SELECT e.*, u.nombre_unidad FROM empleados e LEFT JOIN unidades u ON e.id_unidad = u.id_unidad WHERE e.id_empleado = ?");
    $stmtEmp->execute([$id]);
    $empSnapshot = $stmtEmp->fetch(PDO::FETCH_ASSOC);

    if (!$empSnapshot) {
        $pdo->rollBack();
        errorResponse('Empleado no encontrado.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$empSnapshot['id_centro'] !== $centroFilter) {
        $pdo->rollBack();
        errorResponse('No tienes permiso para eliminar un empleado de otro centro operativo.', 403);
    }

    if ($empSnapshot) {
        $stmtUsr = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
        $stmtUsr->execute([$user['id_usuario']]);
        $usrInfo = $stmtUsr->fetch(PDO::FETCH_ASSOC);

        $stmtAuditBaja = $pdo->prepare("INSERT INTO movimientos_empleados 
            (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_unidad, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_unidad, id_centro)
            VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_unidad, 'baja', 'BAJA_EMPLEADO', :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_unidad, :id_centro)");
        $stmtAuditBaja->execute([
            ':id_empleado' => $id,
            ':id_usuario' => $user['id_usuario'],
            ':nombre_usuario' => $usrInfo['nombre'] ?? ($user['nombre'] ?? 'Sistema'),
            ':rol_usuario' => $usrInfo['rol'] ?? ($user['rol'] ?? 'administrador'),
            ':id_unidad' => $empSnapshot['id_unidad'] ? (int)$empSnapshot['id_unidad'] : null,
            ':motivo' => "Baja definitiva del empleado: " . $empSnapshot['nombre'],
            ':observaciones' => "Baja del sistema. Expediente eliminado de la tabla principal.\nÚltimo puesto: " . ($empSnapshot['puesto'] ?? 'Sin puesto') . "\nTeléfono: " . ($empSnapshot['telefono'] ?? 'Sin teléfono'),
            ':nombre_empleado' => $empSnapshot['nombre'],
            ':puesto' => $empSnapshot['puesto'],
            ':telefono' => $empSnapshot['telefono'],
            ':estado_empleado' => 'baja',
            ':nombre_unidad' => $empSnapshot['nombre_unidad'],
            ':id_centro' => (int)$empSnapshot['id_centro']
        ]);
    }

    // Eliminar de la base de datos (defensa en profundidad: id_empleado e id_centro)
    $stmtDelete = $pdo->prepare("DELETE FROM empleados WHERE id_empleado = ? AND id_centro = ?");
    $stmtDelete->execute([$id, (int)$empSnapshot['id_centro']]);

    $pdo->commit();

    // Eliminar foto físicamente si existía
    if (!empty($empSnapshot['foto'])) {
        $filePath = __DIR__ . '/../../../' . $empSnapshot['foto'];
        if (file_exists($filePath) && is_file($filePath)) {
            @unlink($filePath);
        }
    }

    successResponse('Empleado eliminado correctamente.');
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar el empleado.', 500, 'Error interno del servidor');
}


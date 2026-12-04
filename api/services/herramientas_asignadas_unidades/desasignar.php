<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$id_centro = requireCentroContext($user);

$data = getJsonInput();

$idAsignacion = isset($data['id_asignacion_unidad']) ? (int)$data['id_asignacion_unidad'] : 0;
$idHerramienta = isset($data['id_herramienta']) ? (int)$data['id_herramienta'] : 0;

if ($idAsignacion <= 0 && $idHerramienta <= 0) {
    errorResponse('Se requiere un ID de asignación o de herramienta válido.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Obtener la asignación actual y verificar pertenencia al centro operativo
    if ($idAsignacion > 0) {
        $stmtCheck = $pdo->prepare("SELECT hau.*, h.id_centro, h.nombre AS herramienta_nombre, u.nombre_unidad, u.numero_economico 
                                    FROM herramientas_asignadas_unidades hau 
                                    INNER JOIN herramientas h ON hau.id_herramienta = h.id_herramienta
                                    INNER JOIN unidades u ON hau.id_unidad = u.id_unidad
                                    WHERE hau.id = ? LIMIT 1");
        $stmtCheck->execute([$idAsignacion]);
    } else {
        $stmtCheck = $pdo->prepare("SELECT hau.*, h.id_centro, h.nombre AS herramienta_nombre, u.nombre_unidad, u.numero_economico 
                                    FROM herramientas_asignadas_unidades hau 
                                    INNER JOIN herramientas h ON hau.id_herramienta = h.id_herramienta
                                    INNER JOIN unidades u ON hau.id_unidad = u.id_unidad
                                    WHERE hau.id_herramienta = ? LIMIT 1");
        $stmtCheck->execute([$idHerramienta]);
    }

    $asigRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$asigRow) {
        errorResponse('La asignación a la unidad no existe o ya fue desvinculada.', 404);
    }
    if ((int)$asigRow['id_centro'] !== $id_centro) {
        errorResponse('No tienes permiso para desasignar herramientas de otro centro operativo.', 403);
    }

    $targetToolId = (int)$asigRow['id_herramienta'];
    $unitLabel = "Unidad " . ($asigRow['numero_economico'] ? "Eco #{$asigRow['numero_economico']}" : $asigRow['nombre_unidad']);

    $pdo->beginTransaction();

    // 2. Eliminar la asignación de la tabla intermedia
    $stmtDel = $pdo->prepare("DELETE FROM herramientas_asignadas_unidades WHERE id = ?");
    $stmtDel->execute([(int)$asigRow['id']]);

    // 3. Revertir la herramienta a Oficina (ubicación Oficina, id_mecanico NULL)
    $stmtRevert = $pdo->prepare("UPDATE herramientas SET id_mecanico = NULL WHERE id_herramienta = ? AND id_centro = ?");
    $stmtRevert->execute([$targetToolId, $id_centro]);

    // 4. Registrar movimiento de trazabilidad
    $stmtAuditDes = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_h, :id_u, 'desasignacion', 'DESASIGNACION_UNIDAD', :motivo, :obs, :id_c)");

    $obsDes = trim($data['observaciones'] ?? '');
    $stmtAuditDes->execute([
        ':id_h' => $targetToolId,
        ':id_u' => $user['id_usuario'],
        ':motivo' => "Desasignación de herramienta de $unitLabel -> Revertida a Oficina",
        ':obs' => $obsDes ?: "Desvinculada de $unitLabel y retornada a catálogo de Oficina",
        ':id_c' => $id_centro
    ]);

    $pdo->commit();

    successResponse("La herramienta fue desasignada de la unidad exitosamente y retornada a Oficina.", [
        'id_herramienta' => $targetToolId,
        'ubicacion_actual' => 'Oficina'
    ]);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error al desasignar herramienta de unidad: " . $e->getMessage());
    errorResponse('Error interno al desasignar la herramienta de la unidad.', 500, 'Error interno del servidor');
}

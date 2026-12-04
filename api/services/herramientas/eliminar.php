<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema']);

$data = getJsonInput();
$centroFilter = getCentroContext($user, $data);
$id = isset($data['id_herramienta']) ? (int)$data['id_herramienta'] : 0;

if ($id <= 0) {
    errorResponse('ID de herramienta no válido.', 400);
}

try {
    $pdo = Database::getConnection();

    // Obtener todos los detalles antes de eliminar
    $stmtTool = $pdo->prepare("SELECT * FROM herramientas WHERE id_herramienta = ?");
    $stmtTool->execute([$id]);
    $tool = $stmtTool->fetch();

    if (!$tool) {
        errorResponse('La herramienta no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$tool['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para eliminar una herramienta de otro centro operativo.', 403);
    }

    $foto = $tool['foto'];

    // Iniciar transacción
    $pdo->beginTransaction();

    // Registrar en movimientos_herramientas (ELIMINACION_HERRAMIENTA)
    $stmtAuditDel = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones)
        VALUES (:id_herramienta, :id_usuario, 'baja', 'ELIMINACION_HERRAMIENTA', :motivo, :observaciones)");
    $stmtAuditDel->execute([
        ':id_herramienta' => $id,
        ':id_usuario' => $user['id_usuario'],
        ':motivo' => "Eliminación de herramienta: " . $tool['nombre'],
        ':observaciones' => "Motivo de eliminación: " . ($data['motivo'] ?? 'Eliminación por el administrador.')
    ]);

    // Eliminar de la base de datos (defensa en profundidad: id_herramienta e id_centro)
    $stmtDelete = $pdo->prepare("DELETE FROM herramientas WHERE id_herramienta = ? AND id_centro = ?");
    $stmtDelete->execute([$id, (int)$tool['id_centro']]);

    $pdo->commit();

    // Borrar físicamente el archivo del servidor de forma segura (si ninguna otra herramienta/duplicado lo usa)
    if (!empty($foto)) {
        eliminarArchivoRaizSiSinUso($pdo, $foto);
    }

    successResponse('Herramienta eliminada correctamente.');
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    errorResponse('Error al eliminar la herramienta.', 500, 'Error interno del servidor');
}


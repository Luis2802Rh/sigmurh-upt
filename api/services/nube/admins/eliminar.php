<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('POST');
requireAuth(['nube']);

$data = getJsonInput();
$id   = (int)($data['id_usuario'] ?? 0);

if ($id <= 0) {
    errorResponse('ID de usuario no válido.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el usuario existe y es un administrador de sistema
    $check = $pdo->prepare("SELECT id_usuario, nombre, usuario FROM usuarios WHERE id_usuario = :id AND rol = 'administrador_sistema' LIMIT 1");
    $check->execute([':id' => $id]);
    $user = $check->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        errorResponse('Administrador de sistema no encontrado.', 404);
    }

    // 2. Verificar que no sea el ÚLTIMO Administrador de Sistema en la base de datos
    $countStmt = $pdo->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'administrador_sistema'");
    $totalAdmins = (int)$countStmt->fetchColumn();

    if ($totalAdmins <= 1) {
        errorResponse('Operación denegada: No es posible eliminar el último Administrador de Sistema del sistema.', 400);
    }

    // 3. Intentar eliminar sesiones y usuario con manejo de integridad
    try {
        $pdo->beginTransaction();

        // Eliminar sesiones activas del usuario
        $delSessions = $pdo->prepare("DELETE FROM sesiones WHERE id_usuario = :id");
        $delSessions->execute([':id' => $id]);

        // Eliminar el usuario administrador de sistema
        $delUser = $pdo->prepare("DELETE FROM usuarios WHERE id_usuario = :id AND rol = 'administrador_sistema'");
        $delUser->execute([':id' => $id]);

        $pdo->commit();

        successResponse("Administrador de sistema '{$user['nombre']}' eliminado correctamente.", ['id_usuario' => $id]);

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        
        // Manejo amigable de FK constraints (ej. error 1451 o 23000)
        error_log('No se pudo eliminar admin por integridad: ' . $e->getMessage());
        errorResponse('No se puede eliminar este administrador porque tiene registros u operaciones vinculadas en el sistema. Puede desactivar su cuenta en su lugar.', 400);
    }

} catch (Exception $e) {
    error_log('Error en eliminar administrador de sistema: ' . $e->getMessage());
    errorResponse('Error al procesar la eliminación del administrador de sistema.', 500);
}

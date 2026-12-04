<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

// Solo administradores
$user = requireAuth(['administrador', 'administrador_sistema']);
requireMethod('POST'); // Usemos POST o PUT con getJsonInput()

$data = getJsonInput();
requireFields($data, ['id', 'observaciones']);

$id_asignacion = (int)$data['id'];
$observaciones = trim($data['observaciones']);

try {
    $pdo = Database::getConnection();
    $idCentro = requireCentroContext($user);

    // Verificar que la asignación exista y pertenezca al centro del usuario
    // (tanto la herramienta como el empleado deben ser del mismo centro).
    $stmtCheck = $pdo->prepare(
        "SELECT hae.id
         FROM herramientas_asignadas_empleados hae
         INNER JOIN herramientas h ON h.id_herramienta = hae.id_herramienta
         INNER JOIN empleados e ON e.id_empleado = hae.id_empleado
         WHERE hae.id = :id
           AND h.id_centro = :centro_h
           AND e.id_centro = :centro_e"
    );
    $stmtCheck->execute([':id' => $id_asignacion, ':centro_h' => $idCentro, ':centro_e' => $idCentro]);
    if (!$stmtCheck->fetch()) {
        errorResponse('La asignación no existe en este centro.', 404);
    }
    
    // Actualizar observaciones
    $queryUpdate = "UPDATE herramientas_asignadas_empleados SET observaciones = ? WHERE id = ?";
    $stmtUpdate = $pdo->prepare($queryUpdate);
    $stmtUpdate->execute([$observaciones, $id_asignacion]);
    
    successResponse('Asignación actualizada correctamente.');
    
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar la asignación.', 500, 'Error interno del servidor');
}

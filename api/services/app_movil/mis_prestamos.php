<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$centroFilter = getCentroContext($user);

try {
    $pdo = Database::getConnection();
    // Préstamos del centro operativo del usuario actual (sesión) que siguen prestados.
    $stmt = $pdo->prepare("
        SELECT ph.id_prestamo, ph.fecha_prestamo, ph.observaciones_prestamo, ph.estado,
               h.id_herramienta, h.nombre AS herramienta, h.medida, h.marca,
               e.nombre AS empleado
        FROM prestamos_herramientas ph
        INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        WHERE ph.estado = 'prestada' 
          AND ph.id_centro = :id_centro
          AND (ph.id_usuario_entrega = :id_usuario OR :rol IN ('administrador', 'administrador_sistema'))
        ORDER BY ph.fecha_prestamo DESC
    ");
    
    $stmt->execute([
        ':id_usuario' => $user['id_usuario'],
        ':rol' => $user['rol'],
        ':id_centro' => $centroFilter
    ]);
    
    successResponse('Préstamos activos obtenidos.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener los préstamos activos.', 500, 'Error interno del servidor');
}

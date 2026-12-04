<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico', 'consulta', 'operador']);
$centroFilter = getCentroContext($user);
$id = (int)getQueryParam('id', 0);

if ($id <= 0) {
    errorResponse('ID de unidad no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT u.id_unidad, u.nombre_unidad, u.numero_economico, u.marca, u.modelo, 
               u.tipo_unidad, u.estado, u.placas, u.motor, u.horas_actuales, 
               u.descripcion, u.foto, u.id_centro, c.nombre AS nombre_centro,
               eu.fecha_vinculacion AS fecha_asignacion, emp.nombre AS nombre_empleado, emp.id_empleado
        FROM unidades u
        LEFT JOIN centros c ON c.id_centro = u.id_centro
        LEFT JOIN empleado_unidades eu ON eu.id_unidad = u.id_unidad AND eu.estado = 'activo'
        LEFT JOIN empleados emp ON emp.id_empleado = eu.id_empleado
        WHERE u.id_unidad = :id LIMIT 1
    ");
    $stmt->execute([':id' => $id]);
    $unidad = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$unidad) {
        errorResponse('Unidad no encontrada.', 404);
    }

    // Verificar pertenencia de la unidad al centro autorizado.
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unidad['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para acceder a una unidad de otro centro operativo.', 403);
    }

    successResponse('Ficha de unidad obtenida correctamente.', $unidad);
} catch (Exception $e) {
    error_log("Error obteniendo ficha de unidad: " . $e->getMessage());
    errorResponse('Ocurrió un error al cargar la información de la unidad.', 500);
}


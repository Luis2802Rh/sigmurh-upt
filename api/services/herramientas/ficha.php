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
    errorResponse('ID de herramienta no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT h.id_herramienta, h.nombre, h.marca, h.medida, 
               h.estado, h.ubicacion, h.descripcion, h.foto, h.id_centro, 
               h.id_categoria_herramienta, h.costo, h.fecha_registro,
               c.nombre AS categoria, cen.nombre AS nombre_centro,
               hae.fecha_asignacion, hae.id AS id_asignacion, emp.nombre AS nombre_empleado, emp.id_empleado
        FROM herramientas h
        LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta
        LEFT JOIN centros cen ON cen.id_centro = h.id_centro
        LEFT JOIN herramientas_asignadas_empleados hae ON hae.id_herramienta = h.id_herramienta
        LEFT JOIN empleados emp ON emp.id_empleado = hae.id_empleado
        WHERE h.id_herramienta = :id LIMIT 1
    ");
    $stmt->execute([':id' => $id]);
    $herramienta = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$herramienta) {
        errorResponse('Herramienta no encontrada.', 404);
    }

    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$herramienta['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar la ficha de una herramienta de otro centro operativo.', 403);
    }

    successResponse('Ficha de herramienta obtenida correctamente.', $herramienta);
} catch (Exception $e) {
    error_log("Error obteniendo ficha ligera de herramienta: " . $e->getMessage());
    errorResponse('Ocurrió un error al cargar la información general de la herramienta.', 500);
}


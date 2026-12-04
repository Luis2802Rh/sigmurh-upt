<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$centroFilter = getCentroContext($user);
requireMethod('GET');

try {
    $pdo = Database::getConnection();
    
    $id_unidad = isset($_GET['id_unidad']) ? (int)$_GET['id_unidad'] : null;
    if (!$id_unidad || $id_unidad <= 0) {
        errorResponse('Se requiere un ID de unidad válido.', 422);
    }

    // Verificar existencia de la unidad y pertenecía al centro
    $stmtU = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
    $stmtU->execute([$id_unidad]);
    $unidad = $stmtU->fetch(PDO::FETCH_ASSOC);

    if (!$unidad) {
        errorResponse('La unidad especificada no existe.', 404);
    }
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unidad['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar información de una unidad de otro centro operativo.', 403);
    }
    
    $query = "SELECT 
                hau.id AS id_asignacion_unidad,
                hau.id_herramienta,
                hau.id_unidad,
                hau.fecha_asignacion,
                hau.observaciones,
                h.id_categoria_herramienta,
                h.nombre AS herramienta_nombre,
                h.medida,
                h.marca AS herramienta_marca,
                h.descripcion,
                h.ubicacion,
                h.estado AS herramienta_estado,
                h.costo AS precio,
                h.fecha_registro,
                h.foto,
                c.nombre AS categoria,
                u.nombre_unidad,
                u.numero_economico,
                us.nombre AS usuario_asigna_nombre
              FROM herramientas_asignadas_unidades hau
              INNER JOIN herramientas h ON hau.id_herramienta = h.id_herramienta
              INNER JOIN unidades u ON hau.id_unidad = u.id_unidad
              LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta
              LEFT JOIN usuarios us ON hau.id_usuario_asigna = us.id_usuario
              WHERE hau.id_unidad = :id_unidad
              ORDER BY h.nombre ASC";
              
    $stmt = $pdo->prepare($query);
    $stmt->execute([':id_unidad' => $id_unidad]);
    $herramientas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Herramientas asignadas a la unidad recuperadas exitosamente.', $herramientas);

} catch (PDOException $e) {
    error_log("Error al listar herramientas de la unidad: " . $e->getMessage());
    errorResponse('Error al consultar herramientas de la unidad.', 500, 'Error interno del servidor');
}


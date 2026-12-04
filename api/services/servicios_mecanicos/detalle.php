<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);
$id = (int)getQueryParam('id', 0);

if ($id <= 0) {
    errorResponse('ID de servicio no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare("SELECT s.*, un.nombre_unidad, u.nombre AS responsable
        FROM servicios_mecanicos s
        LEFT JOIN unidades un ON un.id_unidad = s.id_unidad
        LEFT JOIN usuarios u ON u.id_usuario = s.id_usuario
        WHERE s.id_servicio = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $servicio = $stmt->fetch();

    if (!$servicio) {
        errorResponse('Servicio no encontrado.', 404);
    }

    // Aislamiento por Centro Operativo: solo servicios del centro autenticado (o global para admin sistema/nube cuando $centroFilter es 0).
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$servicio['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar un mantenimiento de otro centro operativo.', 403);
    }

    $refs = $pdo->prepare("SELECT sr.*, r.nombre, r.numero_parte, r.marca, r.costo_unitario, r.unidad_medida
        FROM servicio_refacciones sr
        LEFT JOIN refacciones r ON r.id_refaccion = sr.id_refaccion
        WHERE sr.id_servicio = :id");
    $refs->execute([':id' => $id]);

    $emps = $pdo->prepare("SELECT se.*, e.nombre, e.puesto, e.telefono, e.foto
        FROM servicio_empleados se
        INNER JOIN empleados e ON e.id_empleado = se.id_empleado
        WHERE se.id_servicio = :id ORDER BY e.nombre ASC");
    $emps->execute([':id' => $id]);

    $evidencias = $pdo->prepare("SELECT id_evidencia, archivo, descripcion 
        FROM evidencias_servicios 
        WHERE id_servicio = :id");
    $evidencias->execute([':id' => $id]);

    successResponse('Detalle de servicio obtenido.', [
        'servicio' => $servicio,
        'refacciones_usadas' => $refs->fetchAll(),
        'empleados_asignados' => $emps->fetchAll(),
        'evidencias' => $evidencias->fetchAll(),
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener detalle del servicio.', 500, 'Error interno del servidor');
}



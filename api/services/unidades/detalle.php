<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);
$id = (int)getQueryParam('id', 0);

if ($id <= 0) {
    errorResponse('ID de unidad no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, placas, modelo, marca, tipo_unidad, tipo_control, intervalo_horas, intervalo_km, intervalo_dias, horas_actuales, motor, numero_motor, descripcion, estado, foto, id_centro, fecha_registro, fecha_actualizacion FROM unidades WHERE id_unidad = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $unidad = $stmt->fetch();

    if (!$unidad) {
        errorResponse('Unidad no encontrada.', 404);
    }

    // Verificar pertenencia de la unidad al centro autorizado.
    if ($user['rol'] !== 'administrador_sistema' && $centroFilter !== null && $centroFilter > 0 && (int)$unidad['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para acceder a una unidad de otro centro operativo.', 403);
    }

    $servicios = $pdo->prepare("SELECT s.*, u.nombre AS tecnico, u.nombre AS responsable, s.costo_total AS costo, s.concepto AS descripcion 
        FROM servicios_mecanicos s 
        LEFT JOIN usuarios u ON u.id_usuario = s.id_usuario 
        WHERE s.id_unidad = :id 
        ORDER BY s.fecha_servicio DESC, s.id_servicio DESC LIMIT 10");
    $servicios->execute([':id' => $id]);
    $ultimosServiciosList = $servicios->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($ultimosServiciosList)) {
        $svcIds = array_map('intval', array_column($ultimosServiciosList, 'id_servicio'));
        $inClause = implode(',', $svcIds);
        $stmtSvcRefs = $pdo->query("SELECT sr.*, r.nombre, r.numero_parte, r.marca 
            FROM servicio_refacciones sr 
            INNER JOIN refacciones r ON r.id_refaccion = sr.id_refaccion 
            WHERE sr.id_servicio IN ($inClause)");
        $allSvcRefs = $stmtSvcRefs ? $stmtSvcRefs->fetchAll(PDO::FETCH_ASSOC) : [];

        $stmtSvcEmps = $pdo->query("SELECT se.*, e.nombre, e.puesto 
            FROM servicio_empleados se 
            INNER JOIN empleados e ON e.id_empleado = se.id_empleado 
            WHERE se.id_servicio IN ($inClause)");
        $allSvcEmps = $stmtSvcEmps ? $stmtSvcEmps->fetchAll(PDO::FETCH_ASSOC) : [];

        $groupedRefs = [];
        foreach ($allSvcRefs as $sRef) {
            $idSvc = (int)$sRef['id_servicio'];
            $groupedRefs[$idSvc][] = $sRef;
        }

        $groupedEmps = [];
        foreach ($allSvcEmps as $sEmp) {
            $idSvc = (int)$sEmp['id_servicio'];
            $groupedEmps[$idSvc][] = $sEmp;
        }

        foreach ($ultimosServiciosList as &$svcRow) {
            $idSvc = (int)$svcRow['id_servicio'];
            $svcRow['refacciones_usadas'] = $groupedRefs[$idSvc] ?? [];
            $svcRow['empleados_asignados'] = $groupedEmps[$idSvc] ?? [];
        }
        unset($svcRow);
    }

    $refacciones = $pdo->prepare("SELECT r.*, COALESCE(c.nombre, 'Sin Categoría') AS categoria_nombre FROM unidad_refaccion ur INNER JOIN refacciones r ON r.id_refaccion = ur.id_refaccion LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion WHERE ur.id_unidad = :id ORDER BY r.nombre ASC");
    $refacciones->execute([':id' => $id]);

    $empleados = $pdo->prepare("SELECT e.*, eu.fecha_vinculacion, eu.rol_asignacion, eu.estado AS estado_vinculacion FROM empleado_unidades eu INNER JOIN empleados e ON e.id_empleado = eu.id_empleado WHERE eu.id_unidad = :id AND eu.estado = 'activo' ORDER BY eu.rol_asignacion ASC, e.nombre ASC");
    $empleados->execute([':id' => $id]);

    $empleadosHistoricos = $pdo->prepare("SELECT e.nombre, e.puesto, eu.fecha_vinculacion, eu.fecha_desvinculacion, eu.rol_asignacion FROM empleado_unidades eu INNER JOIN empleados e ON e.id_empleado = eu.id_empleado WHERE eu.id_unidad = :id AND eu.estado = 'historico' ORDER BY eu.fecha_desvinculacion DESC LIMIT 20");
    $empleadosHistoricos->execute([':id' => $id]);

    successResponse('Detalle de unidad obtenido.', [
        'unidad' => $unidad,
        'ultimos_servicios' => $ultimosServiciosList,
        'refacciones_compatibles' => $refacciones->fetchAll(),
        'empleados' => $empleados->fetchAll(),
        'empleados_historicos' => $empleadosHistoricos->fetchAll(),
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener detalle de unidad.', 500, 'Error interno del servidor');
}


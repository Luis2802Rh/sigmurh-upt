<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'administrador_sistema', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);
$id = (int)getQueryParam('id', 0);

if ($id <= 0) {
    errorResponse('ID de herramienta no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    $selectSql = "SELECT h.*, c.nombre AS categoria, c.perfil AS categoria_perfil,
            e_asig.id_empleado AS id_empleado_asignado,
            COALESCE(e_asig.nombre, u_mec.nombre) AS empleado_asignado,
            COALESCE(e_asig.nombre, u_mec.nombre) AS mecanico_asignado,
            COALESCE(e_asig.puesto, u_mec.rol) AS puesto_empleado_asignado,
            hau.id_unidad AS id_unidad,
            hau.id_unidad AS current_id_unidad,
            un.nombre_unidad,
            un.numero_economico,
            p.id_prestamo AS id_prestamo_activo,
            p.id_empleado AS id_empleado_prestamo,
            e_prest.nombre AS prestado_a_nombre,
            p.fecha_prestamo AS fecha_prestamo_activo,
            CASE
                WHEN (e_asig.id_empleado IS NOT NULL AND (LOWER(TRIM(e_asig.puesto)) LIKE '%mecanico%' OR LOWER(TRIM(e_asig.puesto)) LIKE '%mecánico%' OR LOWER(TRIM(u_emp.rol)) = 'mecanico')) OR (h.id_mecanico IS NOT NULL AND LOWER(TRIM(u_mec.rol)) = 'mecanico') THEN 1
                ELSE 0
            END AS es_mecanico_asignado,
            CASE
                WHEN ((e_asig.id_empleado IS NOT NULL AND (LOWER(TRIM(e_asig.puesto)) LIKE '%mecanico%' OR LOWER(TRIM(e_asig.puesto)) LIKE '%mecánico%' OR LOWER(TRIM(u_emp.rol)) = 'mecanico')) OR (h.id_mecanico IS NOT NULL AND LOWER(TRIM(u_mec.rol)) = 'mecanico')) THEN 'mecanico'
                ELSE 'administrativo'
            END AS perfil
        FROM herramientas h
        LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta
        LEFT JOIN herramientas_asignadas_empleados hae ON hae.id_herramienta = h.id_herramienta
        LEFT JOIN herramientas_asignadas_unidades hau ON hau.id_herramienta = h.id_herramienta
        LEFT JOIN unidades un ON un.id_unidad = hau.id_unidad AND un.id_centro = h.id_centro
        LEFT JOIN prestamos_herramientas p ON p.id_herramienta = h.id_herramienta AND p.estado = 'prestada'
        LEFT JOIN empleados e_asig ON e_asig.id_empleado = hae.id_empleado AND e_asig.id_centro = h.id_centro
        LEFT JOIN empleados e_prest ON e_prest.id_empleado = p.id_empleado AND e_prest.id_centro = h.id_centro
        LEFT JOIN usuarios u_mec ON u_mec.id_usuario = h.id_mecanico AND u_mec.id_centro = h.id_centro
        LEFT JOIN usuarios u_emp ON LOWER(TRIM(u_emp.nombre)) = LOWER(TRIM(e_asig.nombre))
        WHERE h.id_herramienta = :id LIMIT 1";

    $stmt = $pdo->prepare($selectSql);
    $stmt->execute([':id' => $id]);
    $herramienta = $stmt->fetch();

    if (!$herramienta) {
        errorResponse('Herramienta no encontrada.', 404);
    }
    if ($centroFilter !== null && $centroFilter > 0 && (int)$herramienta['id_centro'] !== $centroFilter) {
        errorResponse('No tienes permiso para consultar una herramienta de otro centro operativo.', 403);
    }

    $esMec = (int)$herramienta['es_mecanico_asignado'] === 1;
    $herramienta['es_mecanico_asignado'] = (int)$herramienta['es_mecanico_asignado'];
    $herramienta['tipo_clasificacion'] = $herramienta['perfil'];
    if (!empty($herramienta['id_empleado_asignado']) || !empty($herramienta['empleado_asignado'])) {
        $herramienta['empleado_asignado_info'] = [
            'id_empleado' => !empty($herramienta['id_empleado_asignado']) ? (int)$herramienta['id_empleado_asignado'] : null,
            'nombre' => $herramienta['empleado_asignado'],
            'puesto' => $herramienta['puesto_empleado_asignado'],
            'tipo' => $esMec ? 'mecanico' : 'administrativo'
        ];
    } else {
        $herramienta['empleado_asignado_info'] = null;
    }

    $prestamosActivos = [];
    if (!empty($herramienta['id_prestamo_activo'])) {
        $herramienta['prestamo_activo'] = [
            'id_prestamo' => (int)$herramienta['id_prestamo_activo'],
            'id_herramienta' => (int)$herramienta['id_herramienta'],
            'herramienta' => $herramienta['nombre'],
            'id_empleado' => !empty($herramienta['id_empleado_prestamo']) ? (int)$herramienta['id_empleado_prestamo'] : null,
            'nombre_empleado' => $herramienta['prestado_a_nombre'],
            'empleado' => $herramienta['prestado_a_nombre'],
            'fecha_prestamo' => $herramienta['fecha_prestamo_activo'],
            'fecha' => $herramienta['fecha_prestamo_activo'],
            'estado' => 'prestada',
        ];
        $prestamosActivos[] = $herramienta['prestamo_activo'];
    } else {
        $herramienta['prestamo_activo'] = null;
    }

    $historial = $pdo->prepare("SELECT ph.*, e.nombre AS empleado, ue.nombre AS usuario_entrega, ur.nombre AS usuario_recibe
        FROM prestamos_herramientas ph
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
        LEFT JOIN usuarios ur ON ur.id_usuario = ph.id_usuario_recibe
        WHERE ph.id_herramienta = :id
        ORDER BY ph.fecha_prestamo DESC LIMIT 20");
    $historial->execute([':id' => $id]);

    successResponse('Detalle de herramienta obtenido.', [
        'herramienta' => $herramienta,
        'prestamos_activos' => $prestamosActivos,
        'historial_prestamos' => $historial->fetchAll(),
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener detalle de herramienta.', 500, 'Error interno del servidor');
}

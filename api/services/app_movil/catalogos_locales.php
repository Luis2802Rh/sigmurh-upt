<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);

// NUNCA aceptar id_centro enviado desde el cliente (Flutter).
// El Centro Operativo se obtiene strictly de la sesión autenticada.
$centroFilter = getCentroContext($user);

if ($centroFilter === null || $centroFilter <= 0) {
    errorResponse('Se requiere un centro operativo activo para descargar catálogos locales.', 403);
}

try {
    $pdo = Database::getConnection();

    // 1. Unidades activas del centro
    $stmtU = $pdo->prepare("
        SELECT id_unidad, id_centro, numero_economico, marca, modelo, 
               tipo_unidad AS tipo, estado, placas, 
               nombre_unidad, descripcion, foto AS foto_url
        FROM unidades 
        WHERE id_centro = :id_centro AND estado != 'inactivo' AND estado != 'inactiva'
        ORDER BY nombre_unidad ASC
    ");
    $stmtU->execute([':id_centro' => $centroFilter]);
    $unidades = $stmtU->fetchAll(PDO::FETCH_ASSOC);

    // 2. Herramientas disponibles / activas del centro
    $stmtH = $pdo->prepare("
        SELECT h.id_herramienta, h.id_centro, h.nombre, h.estado, 
               c.nombre AS categoria, c.perfil AS categoria_perfil, h.marca, h.medida AS modelo, h.ubicacion, 
               h.descripcion AS observaciones, h.foto AS foto_url, h.id_mecanico,
               e_asig.id_empleado AS id_empleado_asignado,
               COALESCE(e_asig.nombre, u_mec.nombre) AS empleado_asignado,
               COALESCE(e_asig.puesto, u_mec.rol) AS puesto_empleado_asignado,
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
        LEFT JOIN prestamos_herramientas p ON p.id_herramienta = h.id_herramienta AND p.estado = 'prestada'
        LEFT JOIN empleados e_asig ON e_asig.id_empleado = hae.id_empleado AND e_asig.id_centro = h.id_centro
        LEFT JOIN empleados e_prest ON e_prest.id_empleado = p.id_empleado AND e_prest.id_centro = h.id_centro
        LEFT JOIN usuarios u_mec ON u_mec.id_usuario = h.id_mecanico AND u_mec.id_centro = h.id_centro
        LEFT JOIN usuarios u_emp ON LOWER(TRIM(u_emp.nombre)) = LOWER(TRIM(e_asig.nombre))
        WHERE h.id_centro = :id_centro AND h.estado != 'baja'
        AND NOT EXISTS (
            SELECT 1 FROM herramientas_asignadas_empleados hae2
            JOIN empleados e2 ON e2.id_empleado = hae2.id_empleado
            LEFT JOIN usuarios u2 ON LOWER(TRIM(u2.nombre)) = LOWER(TRIM(e2.nombre))
            WHERE hae2.id_herramienta = h.id_herramienta
            AND LOWER(TRIM(e2.puesto)) NOT LIKE '%mecanico%' 
            AND LOWER(TRIM(e2.puesto)) NOT LIKE '%mecánico%'
            AND (u2.rol IS NULL OR LOWER(TRIM(u2.rol)) != 'mecanico')
        )
        AND NOT EXISTS (
            SELECT 1 FROM herramientas_asignadas_unidades hau2
            WHERE hau2.id_herramienta = h.id_herramienta
        )
        ORDER BY h.nombre ASC
    ");
    $stmtH->execute([':id_centro' => $centroFilter]);
    $rawHerramientas = $stmtH->fetchAll(PDO::FETCH_ASSOC);

    $herramientas = array_map(function($h) {
        $esMec = (int)$h['es_mecanico_asignado'] === 1;
        $h['es_mecanico_asignado'] = (int)$h['es_mecanico_asignado'];
        $h['tipo_clasificacion'] = $h['perfil'];
        if (!empty($h['id_empleado_asignado']) || !empty($h['empleado_asignado'])) {
            $h['empleado_asignado_info'] = [
                'id_empleado' => !empty($h['id_empleado_asignado']) ? (int)$h['id_empleado_asignado'] : null,
                'nombre' => $h['empleado_asignado'],
                'puesto' => $h['puesto_empleado_asignado'],
                'tipo' => $esMec ? 'mecanico' : 'administrativo'
            ];
        } else {
            $h['empleado_asignado_info'] = null;
        }

        if (!empty($h['id_prestamo_activo'])) {
            $h['prestamo_activo'] = [
                'id_prestamo' => (int)$h['id_prestamo_activo'],
                'id_empleado' => !empty($h['id_empleado_prestamo']) ? (int)$h['id_empleado_prestamo'] : null,
                'nombre_empleado' => $h['prestado_a_nombre'],
                'fecha_prestamo' => $h['fecha_prestamo_activo']
            ];
        } else {
            $h['prestamo_activo'] = null;
        }
        return $h;
    }, $rawHerramientas);

    // 3. Refacciones activas del centro
    $stmtR = $pdo->prepare("
        SELECT r.id_refaccion, r.id_centro, r.nombre, r.numero_parte AS codigo, 
               c.nombre AS categoria, r.stock_actual AS stock, r.stock_minimo, 
               r.ubicacion, r.descripcion, r.costo_unitario AS costo, 
               r.marca, r.numero_parte, r.numero_interno, r.id_categoria_refaccion AS id_categoria, 
               r.unidad_medida, r.foto AS foto_url
        FROM refacciones r
        LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion
        WHERE r.id_centro = :id_centro AND r.estado != 'inactiva' AND r.estado != 'inactivo'
        ORDER BY r.nombre ASC
    ");
    $stmtR->execute([':id_centro' => $centroFilter]);
    $refacciones = $stmtR->fetchAll(PDO::FETCH_ASSOC);

    // 4. Empleados activos del centro
    $stmtE = $pdo->prepare("
        SELECT id_empleado, id_centro, nombre, puesto, telefono, 
               estado AS estatus, foto AS foto_url
        FROM empleados 
        WHERE id_centro = :id_centro AND estado != 'inactivo' 
        ORDER BY nombre ASC
    ");
    $stmtE->execute([':id_centro' => $centroFilter]);
    $empleados = $stmtE->fetchAll(PDO::FETCH_ASSOC);

    // 5. Servicios mecánicos recientes del centro
    $stmtS = $pdo->prepare("
        SELECT s.id_servicio, s.id_centro, s.id_unidad, s.id_usuario, s.fecha_servicio, 
               s.concepto, s.tipo_mantenimiento, s.kilometraje, s.horas_trabajo, s.costo_total, 
               u.nombre AS responsable, uni.nombre_unidad
        FROM servicios_mecanicos s
        LEFT JOIN usuarios u ON u.id_usuario = s.id_usuario
        LEFT JOIN unidades uni ON uni.id_unidad = s.id_unidad
        WHERE s.id_centro = :id_centro
        ORDER BY s.fecha_servicio DESC, s.id_servicio DESC
        LIMIT 200
    ");
    $stmtS->execute([':id_centro' => $centroFilter]);
    $servicios = $stmtS->fetchAll(PDO::FETCH_ASSOC);

    // 6. Préstamos de herramientas prestadas pertenecientes al centro
    $stmtP = $pdo->prepare("
        SELECT ph.id_prestamo, h.id_centro, ph.id_herramienta, ph.id_empleado, 
               h.nombre AS herramienta, e.nombre AS empleado, ph.fecha_prestamo, 
               ph.observaciones_prestamo AS observaciones, ph.estado
        FROM prestamos_herramientas ph
        INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        WHERE h.id_centro = :id_centro AND ph.estado = 'prestada'
        ORDER BY ph.fecha_prestamo DESC
    ");
    $stmtP->execute([':id_centro' => $centroFilter]);
    $prestamos = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Catálogos locales obtenidos correctamente.', [
        'id_centro'    => $centroFilter,
        'unidades'     => $unidades,
        'herramientas' => $herramientas,
        'refacciones'  => $refacciones,
        'empleados'    => $empleados,
        'servicios'    => $servicios,
        'prestamos'    => $prestamos,
        'timestamp'    => date('Y-m-d H:i:s')
    ]);
} catch (PDOException $e) {
    error_log('Error en catalogos_locales.php: ' . $e->getMessage());
    errorResponse('Error al obtener catálogos locales.', 500, 'Error interno del servidor');
}

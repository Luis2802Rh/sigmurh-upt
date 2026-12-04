<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);

try {
    $pdo = Database::getConnection();
    
    $estado = isset($_GET['estado']) && $_GET['estado'] !== 'todas' ? trim($_GET['estado']) : '';
    $id_categoria = isset($_GET['id_categoria_herramienta']) && $_GET['id_categoria_herramienta'] !== 'todas' ? trim($_GET['id_categoria_herramienta']) : '';
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    
    $where = [];
    $params = [];
    
    if ($estado !== '') {
        $where[] = "h.estado = :estado";
        $params[':estado'] = $estado;
    }
    
    if ($id_categoria !== '') {
        $where[] = "h.id_categoria_herramienta = :id_categoria";
        $params[':id_categoria'] = $id_categoria;
    }
    
    if ($q !== '') {
        $where[] = "(h.nombre LIKE :q1 OR h.marca LIKE :q2 OR c.nombre LIKE :q3)";
        $searchTerm = '%' . $q . '%';
        $params[':q1'] = $searchTerm;
        $params[':q2'] = $searchTerm;
        $params[':q3'] = $searchTerm;
    }
    
    // Filtro por mecánico (solo aplica si se pasa como parámetro GET explícito desde admin)
    if (isset($_GET['id_mecanico']) && $_GET['id_mecanico'] !== '') {
        $where[] = "h.id_mecanico = :id_mecanico_param";
        $params[':id_mecanico_param'] = $_GET['id_mecanico'];
    }

    // Excluir herramientas asignadas a empleados regulares (no mecánicos)
    $where[] = "NOT EXISTS (
        SELECT 1 FROM herramientas_asignadas_empleados hae2
        JOIN empleados e2 ON e2.id_empleado = hae2.id_empleado
        LEFT JOIN usuarios u2 ON LOWER(TRIM(u2.nombre)) = LOWER(TRIM(e2.nombre))
        WHERE hae2.id_herramienta = h.id_herramienta
        AND LOWER(TRIM(e2.puesto)) NOT LIKE '%mecanico%' 
        AND LOWER(TRIM(e2.puesto)) NOT LIKE '%mecánico%'
        AND (u2.rol IS NULL OR LOWER(TRIM(u2.rol)) != 'mecanico')
    )";

    // Excluir herramientas asignadas a unidades del catálogo general
    $where[] = "NOT EXISTS (
        SELECT 1 FROM herramientas_asignadas_unidades hau2
        WHERE hau2.id_herramienta = h.id_herramienta
    )";
    
    $centroFilter = getCentroContext($user);
    if ($centroFilter !== null && $centroFilter > 0) {
        $where[] = "h.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }
    
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
    $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
    if ($limit <= 0) $limit = 50;
    if ($limit > 1000) $limit = 1000;
    if ($offset < 0) $offset = 0;
    $page = isset($_GET['page']) ? (int)$_GET['page'] : (int)floor($offset / $limit) + 1;

    $whereClause = !empty($where) ? " WHERE " . implode(" AND ", $where) : "";

    $stmtCount = $pdo->prepare("SELECT COUNT(DISTINCT h.id_herramienta) FROM herramientas h LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta LEFT JOIN usuarios u ON h.id_mecanico = u.id_usuario $whereClause");
    $stmtCount->execute($params);
    $totalCount = (int)$stmtCount->fetchColumn();

    $query = "SELECT 
            h.id_herramienta, 
            h.id_categoria_herramienta, 
            h.id_mecanico, 
            h.nombre, 
            h.medida, 
            h.marca, 
            h.descripcion, 
            h.ubicacion, 
            h.estado, 
            h.costo,
            h.costo AS precio,
            h.fecha_registro,
            h.foto,
            h.id_centro,
            c.nombre AS categoria, 
            c.perfil AS categoria_perfil,
            e_asig.id_empleado AS id_empleado_asignado,
            COALESCE(e_asig.nombre, u_mec.nombre) AS empleado_asignado,
            COALESCE(e_asig.nombre, u_mec.nombre) AS mecanico_asignado,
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
        $whereClause
        GROUP BY h.id_herramienta
        ORDER BY h.nombre ASC
        LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rawItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $items = array_map(function($item) {
        $esMec = (int)$item['es_mecanico_asignado'] === 1;
        $item['es_mecanico_asignado'] = (int)$item['es_mecanico_asignado'];
        $item['tipo_clasificacion'] = $item['perfil'];
        if (!empty($item['id_empleado_asignado']) || !empty($item['empleado_asignado'])) {
            $item['empleado_asignado_info'] = [
                'id_empleado' => !empty($item['id_empleado_asignado']) ? (int)$item['id_empleado_asignado'] : null,
                'nombre' => $item['empleado_asignado'],
                'puesto' => $item['puesto_empleado_asignado'],
                'tipo' => $esMec ? 'mecanico' : 'administrativo'
            ];
        } else {
            $item['empleado_asignado_info'] = null;
        }

        if (!empty($item['id_prestamo_activo'])) {
            $item['prestamo_activo'] = [
                'id_prestamo' => (int)$item['id_prestamo_activo'],
                'id_empleado' => !empty($item['id_empleado_prestamo']) ? (int)$item['id_empleado_prestamo'] : null,
                'nombre_empleado' => $item['prestado_a_nombre'],
                'fecha_prestamo' => $item['fecha_prestamo_activo']
            ];
        } else {
            $item['prestamo_activo'] = null;
        }
        return $item;
    }, $rawItems);

    // Para el rol mecánico: marcar herramientas que tiene actualmente prestadas o asignadas
    if (isset($user['rol']) && $user['rol'] === 'mecanico') {
        $stmtMias = $pdo->prepare("
            SELECT DISTINCT p.id_herramienta
            FROM prestamos_herramientas p
            INNER JOIN empleados e ON e.id_empleado = p.id_empleado
            INNER JOIN usuarios u ON LOWER(TRIM(u.nombre)) = LOWER(TRIM(e.nombre))
            WHERE u.id_usuario = :id_usuario AND p.estado = 'prestada'
        ");
        $stmtMias->execute([':id_usuario' => $user['id_usuario']]);
        $misIds = array_flip($stmtMias->fetchAll(PDO::FETCH_COLUMN));

        // También las asignadas directamente vía id_mecanico
        $stmtAsig = $pdo->prepare("SELECT id_herramienta FROM herramientas WHERE id_mecanico = ?");
        $stmtAsig->execute([$user['id_usuario']]);
        foreach ($stmtAsig->fetchAll(PDO::FETCH_COLUMN) as $hid) {
            $misIds[$hid] = true;
        }

        foreach ($items as &$item) {
            $item['es_mia'] = isset($misIds[$item['id_herramienta']]) ? true : false;
        }
        unset($item);
    } else {
        foreach ($items as &$item) {
            $item['es_mia'] = false;
        }
        unset($item);
    }

    listResponse($items, $totalCount, $page, $limit, $offset, 'Herramientas obtenidas correctamente.', 'herramientas');
} catch (PDOException $e) {
    errorResponse('Error al obtener herramientas.', 500, 'Error interno del servidor.');
}

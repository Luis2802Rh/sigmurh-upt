<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

try {
    $pdo = Database::getConnection();
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';

    $sql = "
        SELECT e.id_empleado, e.nombre, e.puesto, e.telefono, e.estado, e.foto, e.id_unidad, e.fecha_registro,
               u.id_unidad as joined_id_unidad, u.nombre_unidad as joined_nombre_unidad, u.foto as joined_foto_unidad, u.numero_economico, u.placas, u.marca, u.modelo, u.estado as estado_unidad
        FROM empleados e 
        LEFT JOIN empleado_unidades eu ON e.id_empleado = eu.id_empleado AND eu.estado = 'activo'
        LEFT JOIN unidades u ON eu.id_unidad = u.id_unidad 
    ";

    $conditions = [];
    $params = [];

    if ($centroFilter !== null && $centroFilter > 0) {
        $conditions[] = "e.id_centro = :id_centro";
        $params[':id_centro'] = $centroFilter;
    }

    if ($q !== '') {
        $conditions[] = "(e.nombre LIKE :q1 OR e.puesto LIKE :q2)";
        $val = '%' . $q . '%';
        $params[':q1'] = $val;
        $params[':q2'] = $val;
    }

    if (!empty($conditions)) {
        $sql .= " WHERE " . implode(" AND ", $conditions);
    }
    $sql .= " ORDER BY e.nombre ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $empleadosMap = [];
    foreach ($rows as $row) {
        $id = $row['id_empleado'];
        if (!isset($empleadosMap[$id])) {
            $empleadosMap[$id] = [
                'id_empleado' => (int)$row['id_empleado'],
                'nombre' => $row['nombre'],
                'puesto' => $row['puesto'],
                'telefono' => $row['telefono'],
                'estado' => $row['estado'],
                'foto' => !empty($row['foto']) ? $row['foto'] : null,
                'id_unidad' => $row['id_unidad'] ? (int)$row['id_unidad'] : null,
                'fecha_registro' => $row['fecha_registro'],
                'unidades' => []
            ];
        }
        if ($row['joined_id_unidad']) {
            $empleadosMap[$id]['unidades'][] = [
                'id_unidad' => (int)$row['joined_id_unidad'],
                'nombre_unidad' => $row['joined_nombre_unidad'],
                'foto' => $row['joined_foto_unidad'],
                'numero_economico' => $row['numero_economico'],
                'placas' => $row['placas'],
                'marca' => $row['marca'],
                'modelo' => $row['modelo'],
                'estado' => $row['estado_unidad']
            ];
        }
    }
    
    foreach ($empleadosMap as &$emp) {
        $nombres = array_column($emp['unidades'], 'nombre_unidad');
        $emp['nombre_unidad'] = empty($nombres) ? null : implode(', ', $nombres);
    }

    $items = array_values($empleadosMap);
    listResponse($items, count($items), 1, max(count($items), 1), 0, 'Empleados obtenidos correctamente.', 'empleados');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener empleados.', 500, 'Error interno del servidor');
}

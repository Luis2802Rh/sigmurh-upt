<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

$user = requireAuth(['administrador', 'mecanico', 'consulta', 'administrador_sistema']);
$idCentroAuth = getCentroContext($user);

requireMethod('GET');

$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$tipo = isset($_GET['tipo']) ? trim($_GET['tipo']) : 'todo';
$estado_unidad = isset($_GET['estado_unidad']) ? trim($_GET['estado_unidad']) : '';
$estado_herramienta = isset($_GET['estado_herramienta']) ? trim($_GET['estado_herramienta']) : '';
$categoria_herramienta = isset($_GET['categoria_herramienta']) ? trim($_GET['categoria_herramienta']) : '';
$stock_refaccion = isset($_GET['stock_refaccion']) ? trim($_GET['stock_refaccion']) : '';
$tipo_mantenimiento = isset($_GET['tipo_mantenimiento']) ? trim($_GET['tipo_mantenimiento']) : '';

$tiposPermitidos = ['todo', 'unidades', 'refacciones', 'herramientas', 'mantenimientos', 'empleados'];

if (!in_array($tipo, $tiposPermitidos)) {
    errorResponse('Tipo de búsqueda no válido.', 400);
}

$pdo = Database::getConnection();

// Validación de Centro Operativo
$rol = strtolower(trim((string)($user['rol'] ?? '')));
$idCentroReq = isset($_GET['id_centro']) ? (int)$_GET['id_centro'] : 0;

if ($idCentroReq > 0) {
    if ($rol === 'administrador_sistema') {
        $stmtCheckReq = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
        $stmtCheckReq->execute([$idCentroReq]);
        $centroRowReq = $stmtCheckReq->fetch(PDO::FETCH_ASSOC);

        if (!$centroRowReq || $centroRowReq['estado'] !== 'activo') {
            errorResponse('El centro operativo seleccionado no existe o no está activo.', 404);
        }

        $idCentro = $idCentroReq;

        // Sincronizar el centro activo en la sesión del usuario si se envió un token
        try {
            $token = getBearerToken();
            if ($token) {
                $stmtUpdSesion = $pdo->prepare("UPDATE sesiones SET id_centro_activo = :id_centro WHERE token = :token AND estado = 'activa'");
                $stmtUpdSesion->execute([':id_centro' => $idCentro, ':token' => $token]);
            }
        } catch (Throwable $eIgnore) {}
    } else {
        if ($idCentroReq !== (int)$idCentroAuth) {
            errorResponse('No tienes permiso para consultar información de otro centro operativo.', 403);
        }
        $idCentro = $idCentroAuth;
    }
} else {
    $idCentro = $idCentroAuth;
}

if ($idCentro === null || $idCentro <= 0) {
    errorResponse('No hay centros operativos disponibles o seleccionados.', 404);
}

$stmtCheck = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
$stmtCheck->execute([$idCentro]);
$centroRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

if (!$centroRow || $centroRow['estado'] !== 'activo') {
    errorResponse('El centro operativo seleccionado no existe o no está activo.', 404);
}

$busqueda = '%' . $q . '%';
$resultados = [];

try {

    /*
    |--------------------------------------------------------------------------
    | Buscar unidades
    |--------------------------------------------------------------------------
    */
    if ($tipo === 'todo' || $tipo === 'unidades') {
        $sqlUnidades = "
            SELECT 
                'unidad' AS tipo,
                u.id_unidad AS id,
                u.nombre_unidad AS titulo,
                CONCAT(
                    'Placas: ', IFNULL(u.placas, 'N/A'),
                    ' | No. económico: ', IFNULL(u.numero_economico, 'N/A'),
                    ' | Estado: ', u.estado
                ) AS descripcion,
                u.nombre_unidad,
                u.numero_economico,
                u.placas,
                u.modelo,
                u.marca,
                u.tipo_unidad,
                u.estado,
                u.foto,
                u.tipo_control,
                u.intervalo_horas,
                u.intervalo_km,
                u.intervalo_dias,
                u.id_centro
            FROM unidades u
            WHERE u.id_centro = :id_centro
              AND (u.nombre_unidad LIKE :q1
               OR u.numero_economico LIKE :q2
               OR u.placas LIKE :q3
               OR u.modelo LIKE :q4
               OR u.marca LIKE :q5)
        ";
        
        $paramsUnidades = [
            ':id_centro' => $idCentro,
            ':q1' => $busqueda,
            ':q2' => $busqueda,
            ':q3' => $busqueda,
            ':q4' => $busqueda,
            ':q5' => $busqueda
        ];

        if ($estado_unidad !== '') {
            $sqlUnidades .= " AND u.estado = :estado_unidad";
            $paramsUnidades[':estado_unidad'] = $estado_unidad;
        }

        $sqlUnidades .= " ORDER BY u.nombre_unidad ASC LIMIT 20";

        $stmt = $pdo->prepare($sqlUnidades);
        $stmt->execute($paramsUnidades);

        $resultados = array_merge($resultados, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /*
    |--------------------------------------------------------------------------
    | Buscar refacciones
    |--------------------------------------------------------------------------
    */
    if ($tipo === 'todo' || $tipo === 'refacciones') {
        $sqlRefacciones = "
            SELECT 
                'refaccion' AS tipo,
                r.id_refaccion AS id,
                r.nombre AS titulo,
                CONCAT(
                    'Número de parte: ', IFNULL(r.numero_parte, 'N/A'),
                    ' | Marca: ', IFNULL(r.marca, 'N/A'),
                    ' | Stock: ', r.stock_actual
                ) AS descripcion,
                r.nombre,
                r.numero_parte,
                r.marca,
                r.numero_interno,
                r.stock_actual,
                r.stock_minimo,
                r.ubicacion,
                r.foto,
                r.id_centro,
                c.nombre AS categoria
            FROM refacciones r
            LEFT JOIN categorias_refacciones c
                ON r.id_categoria_refaccion = c.id_categoria_refaccion
            WHERE r.id_centro = :id_centro
              AND (r.nombre LIKE :q1
               OR r.numero_parte LIKE :q2
               OR r.marca LIKE :q3
               OR r.numero_interno LIKE :q4
               OR c.nombre LIKE :q5)
        ";

        $paramsRefacciones = [
            ':id_centro' => $idCentro,
            ':q1' => $busqueda,
            ':q2' => $busqueda,
            ':q3' => $busqueda,
            ':q4' => $busqueda,
            ':q5' => $busqueda
        ];

        if ($stock_refaccion === 'normal') {
            $sqlRefacciones .= " AND r.stock_actual > r.stock_minimo";
        } elseif ($stock_refaccion === 'bajo') {
            $sqlRefacciones .= " AND r.stock_actual <= r.stock_minimo AND r.stock_actual > 0";
        } elseif ($stock_refaccion === 'agotado') {
            $sqlRefacciones .= " AND r.stock_actual = 0";
        }

        $sqlRefacciones .= " ORDER BY r.nombre ASC LIMIT 20";

        $stmt = $pdo->prepare($sqlRefacciones);
        $stmt->execute($paramsRefacciones);

        $resultados = array_merge($resultados, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /*
    |--------------------------------------------------------------------------
    | Buscar herramientas
    |--------------------------------------------------------------------------
    */
    if ($tipo === 'todo' || $tipo === 'herramientas') {
        $sqlHerramientas = "
            SELECT 
                'herramienta' AS tipo,
                h.id_herramienta AS id,
                h.nombre AS titulo,
                CONCAT(
                    'Medida: ', IFNULL(h.medida, 'N/A'),
                    ' | Estado: ', h.estado,
                    ' | Ubicación: ', IFNULL(h.ubicacion, 'N/A')
                ) AS descripcion,
                h.nombre,
                h.medida,
                h.marca,
                h.ubicacion,
                h.estado,
                h.foto,
                h.id_centro,
                c.nombre AS categoria
            FROM herramientas h
            LEFT JOIN categorias_herramientas c
                ON h.id_categoria_herramienta = c.id_categoria_herramienta
            WHERE h.id_centro = :id_centro
              AND h.estado != 'asignada_empleado'
              AND (h.nombre LIKE :q1
               OR h.medida LIKE :q2
               OR h.marca LIKE :q3
               OR h.ubicacion LIKE :q4
               OR c.nombre LIKE :q5)
        ";

        $paramsHerramientas = [
            ':id_centro' => $idCentro,
            ':q1' => $busqueda,
            ':q2' => $busqueda,
            ':q3' => $busqueda,
            ':q4' => $busqueda,
            ':q5' => $busqueda
        ];

        if ($estado_herramienta !== '') {
            $sqlHerramientas .= " AND h.estado = :estado_herramienta";
            $paramsHerramientas[':estado_herramienta'] = $estado_herramienta;
        }

        if ($categoria_herramienta !== '') {
            $sqlHerramientas .= " AND h.id_categoria_herramienta = :categoria_herramienta";
            $paramsHerramientas[':categoria_herramienta'] = $categoria_herramienta;
        }

        $sqlHerramientas .= " ORDER BY h.nombre ASC LIMIT 20";

        $stmt = $pdo->prepare($sqlHerramientas);
        $stmt->execute($paramsHerramientas);

        $resultados = array_merge($resultados, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /*
    |--------------------------------------------------------------------------
    | Buscar mantenimientos / servicios mecánicos
    |--------------------------------------------------------------------------
    */
    if ($tipo === 'todo' || $tipo === 'mantenimientos') {
        $sqlMantenimientos = "
            SELECT 
                'mantenimiento' AS tipo,
                s.id_servicio AS id,
                s.concepto AS titulo,
                CONCAT(
                    'Unidad: ', u.nombre_unidad,
                    ' | Fecha: ', s.fecha_servicio,
                    ' | Tipo: ', s.tipo_mantenimiento
                ) AS descripcion,
                s.concepto,
                s.fecha_servicio,
                s.tipo_mantenimiento,
                s.horas_trabajo,
                s.kilometraje,
                s.observaciones,
                s.id_centro,
                u.id_unidad,
                u.nombre_unidad
            FROM servicios_mecanicos s
            INNER JOIN unidades u
                ON s.id_unidad = u.id_unidad
            WHERE s.id_centro = :id_centro
              AND (s.concepto LIKE :q1
               OR s.observaciones LIKE :q2
               OR s.fecha_servicio LIKE :q3
               OR u.nombre_unidad LIKE :q4
               OR u.numero_economico LIKE :q5
               OR u.placas LIKE :q6)
        ";

        $paramsMantenimientos = [
            ':id_centro' => $idCentro,
            ':q1' => $busqueda,
            ':q2' => $busqueda,
            ':q3' => $busqueda,
            ':q4' => $busqueda,
            ':q5' => $busqueda,
            ':q6' => $busqueda
        ];

        if ($tipo_mantenimiento !== '') {
            $sqlMantenimientos .= " AND s.tipo_mantenimiento = :tipo_mantenimiento";
            $paramsMantenimientos[':tipo_mantenimiento'] = $tipo_mantenimiento;
        }

        $sqlMantenimientos .= " ORDER BY s.fecha_servicio DESC, s.id_servicio DESC LIMIT 20";

        $stmt = $pdo->prepare($sqlMantenimientos);
        $stmt->execute($paramsMantenimientos);

        $resultados = array_merge($resultados, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /*
    |--------------------------------------------------------------------------
    | Buscar empleados
    |--------------------------------------------------------------------------
    */
    if ($tipo === 'empleados') {
        $sqlEmpleados = "
            SELECT 
                'empleado' AS tipo,
                e.id_empleado AS id,
                e.nombre AS titulo,
                CONCAT(
                    'Puesto: ', IFNULL(e.puesto, 'N/A'),
                    ' | Estado: ', e.estado,
                    ' | Teléfono: ', IFNULL(e.telefono, 'N/A')
                ) AS descripcion,
                e.nombre,
                e.puesto,
                e.telefono,
                e.estado,
                e.foto,
                e.id_centro
            FROM empleados e
            WHERE e.id_centro = :id_centro
              AND e.estado = 'activo'
              AND (e.nombre LIKE :q1
               OR e.puesto LIKE :q2
               OR e.telefono LIKE :q3)
            ORDER BY e.nombre ASC LIMIT 20
        ";

        $paramsEmpleados = [
            ':id_centro' => $idCentro,
            ':q1' => $busqueda,
            ':q2' => $busqueda,
            ':q3' => $busqueda
        ];

        $stmt = $pdo->prepare($sqlEmpleados);
        $stmt->execute($paramsEmpleados);

        $resultados = array_merge($resultados, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    successResponse('Búsqueda pública realizada correctamente.', $resultados);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al realizar la búsqueda pública.', 500, 'Error interno del servidor');
}
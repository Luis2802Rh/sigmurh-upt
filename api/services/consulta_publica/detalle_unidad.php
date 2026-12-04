<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/auth.php';

requireMethod('GET');

$id_unidad = isset($_GET['id_unidad']) ? intval($_GET['id_unidad']) : 0;

if ($id_unidad <= 0) {
    errorResponse('ID de unidad inválido.', 400);
}

$pdo = Database::getConnection();

// Validación de Centro Operativo Público
$idCentroReq = isset($_GET['id_centro']) ? (int)$_GET['id_centro'] : (isset($_POST['id_centro']) ? (int)$_POST['id_centro'] : 0);

try {
    // Datos básicos de la unidad
    $stmt = $pdo->prepare("
        SELECT 
            id_unidad,
            nombre_unidad,
            numero_economico,
            placas,
            modelo,
            marca,
            tipo_unidad,
            tipo_control,
            intervalo_horas,
            intervalo_km,
            intervalo_dias,
            estado,
            foto,
            motor,
            numero_motor,
            descripcion,
            fecha_registro,
            id_centro
        FROM unidades
        WHERE id_unidad = :id_unidad
        LIMIT 1
    ");

    $stmt->execute([
        ':id_unidad' => $id_unidad
    ]);

    $unidad = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$unidad) {
        errorResponse('Unidad no encontrada.', 404);
    }

    $empCentro = (int)$unidad['id_centro'];

    // Validar estado del centro
    $stmtCheck = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
    $stmtCheck->execute([$empCentro]);
    $centroRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$centroRow || $centroRow['estado'] !== 'activo') {
        $isAuthed = false;
        try {
            $token = getBearerToken();
            if ($token) {
                $stmtUsr = $pdo->prepare("SELECT u.rol, u.id_centro FROM sesiones s INNER JOIN usuarios u ON u.id_usuario = s.id_usuario WHERE s.token = ? AND s.estado = 'activa' LIMIT 1");
                $stmtUsr->execute([$token]);
                $sessionUser = $stmtUsr->fetch(PDO::FETCH_ASSOC);
                if ($sessionUser) {
                    $uRol = strtolower(trim((string)$sessionUser['rol']));
                    $uCentro = (int)$sessionUser['id_centro'];
                    if ($uRol === 'administrador_sistema' || $uCentro === $empCentro) {
                        $isAuthed = true;
                    }
                }
            }
        } catch (Exception $e) {
            // Ignorar y tratar como no autenticado
        }

        if (!$isAuthed) {
            errorResponse('El centro operativo de esta unidad no está disponible.', 404);
        }
    }

    if ($idCentroReq > 0 && $idCentroReq !== $empCentro) {
        errorResponse('La unidad no pertenece al centro operativo seleccionado.', 404);
    }

    // Últimos servicios de la unidad
    $stmtServicios = $pdo->prepare("
        SELECT 
            id_servicio,
            fecha_servicio,
            concepto,
            tipo_mantenimiento,
            horas_trabajo,
            kilometraje,
            observaciones
        FROM servicios_mecanicos
        WHERE id_unidad = :id_unidad AND id_centro = :id_centro
        ORDER BY fecha_servicio DESC, id_servicio DESC
        LIMIT 10
    ");

    $stmtServicios->execute([
        ':id_unidad' => $id_unidad,
        ':id_centro' => $empCentro
    ]);

    $servicios = $stmtServicios->fetchAll(PDO::FETCH_ASSOC);

    // Refacciones compatibles con la unidad (solo refacciones del mismo centro)
    $stmtRefacciones = $pdo->prepare("
        SELECT 
            r.id_refaccion,
            r.nombre,
            r.numero_parte,
            r.marca,
            r.numero_interno,
            cr.nombre AS categoria,
            ur.observaciones
        FROM unidad_refaccion ur
        INNER JOIN refacciones r 
            ON ur.id_refaccion = r.id_refaccion
        LEFT JOIN categorias_refacciones cr 
            ON r.id_categoria_refaccion = cr.id_categoria_refaccion
        WHERE ur.id_unidad = :id_unidad AND r.id_centro = :id_centro
        ORDER BY r.nombre ASC
    ");

    $stmtRefacciones->execute([
        ':id_unidad' => $id_unidad,
        ':id_centro' => $empCentro
    ]);

    $refacciones = $stmtRefacciones->fetchAll(PDO::FETCH_ASSOC);

    // Empleados asignados a la unidad (sin exponer teléfonos personales en consulta pública)
    $stmtEmpleados = $pdo->prepare("
        SELECT e.id_empleado, e.nombre, e.puesto, eu.fecha_vinculacion as fecha_vinculacion_unidad 
        FROM empleado_unidades eu
        INNER JOIN empleados e ON eu.id_empleado = e.id_empleado
        WHERE eu.id_unidad = :id_unidad AND eu.estado = 'activo' AND e.estado = 'activo' AND e.id_centro = :id_centro
    ");
    $stmtEmpleados->execute([':id_unidad' => $id_unidad, ':id_centro' => $empCentro]);
    $empleados_asignados = $stmtEmpleados->fetchAll(PDO::FETCH_ASSOC);

    // Herramientas asignadas a la unidad (sin exponer costos internos en consulta pública)
    $stmtHerramientas = $pdo->prepare("
        SELECT 
            hau.id AS id_asignacion_unidad,
            hau.id_herramienta,
            hau.fecha_asignacion,
            hau.observaciones,
            h.nombre AS herramienta_nombre,
            h.medida,
            h.marca AS herramienta_marca,
            h.descripcion,
            h.ubicacion,
            h.estado AS herramienta_estado,
            h.foto,
            c.nombre AS categoria
        FROM herramientas_asignadas_unidades hau
        INNER JOIN herramientas h ON hau.id_herramienta = h.id_herramienta
        LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta
        WHERE hau.id_unidad = :id_unidad AND h.id_centro = :id_centro
        ORDER BY h.nombre ASC
    ");
    $stmtHerramientas->execute([':id_unidad' => $id_unidad, ':id_centro' => $empCentro]);
    $herramientas_asignadas = $stmtHerramientas->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Detalle público de unidad obtenido correctamente.', [
        'unidad' => $unidad,
        'ultimos_servicios' => $servicios,
        'refacciones_compatibles' => $refacciones,
        'empleados_asignados' => $empleados_asignados,
        'herramientas_asignadas' => $herramientas_asignadas
    ]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener el detalle público de la unidad.', 500, 'Error interno del servidor');
}
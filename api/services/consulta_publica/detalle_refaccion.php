<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

$id_refaccion = isset($_GET['id_refaccion']) ? intval($_GET['id_refaccion']) : 0;

if ($id_refaccion <= 0) {
    errorResponse('ID de refacción inválido.', 400);
}

$pdo = Database::getConnection();
$idCentroReq = isset($_GET['id_centro']) ? (int)$_GET['id_centro'] : (isset($_POST['id_centro']) ? (int)$_POST['id_centro'] : 0);

try {
    // Datos básicos de la refacción
    $stmt = $pdo->prepare("
        SELECT 
            r.id_refaccion,
            r.nombre,
            r.numero_parte,
            r.marca,
            r.numero_interno,
            r.descripcion,
            r.ubicacion,
            r.stock_actual,
            r.estado,
            r.foto,
            r.id_centro,
            c.nombre AS categoria
        FROM refacciones r
        LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion
        WHERE r.id_refaccion = :id_refaccion
        LIMIT 1
    ");

    $stmt->execute([
        ':id_refaccion' => $id_refaccion
    ]);

    $refaccion = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$refaccion) {
        errorResponse('Refacción no encontrada.', 404);
    }

    $empCentro = (int)$refaccion['id_centro'];

    // Validar estado del centro
    $stmtCheck = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
    $stmtCheck->execute([$empCentro]);
    $centroRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$centroRow || $centroRow['estado'] !== 'activo') {
        errorResponse('El centro operativo de esta refacción no está disponible.', 404);
    }

    if ($idCentroReq > 0 && $idCentroReq !== $empCentro) {
        errorResponse('La refacción no pertenece al centro operativo seleccionado.', 404);
    }

    // Unidades compatibles
    $stmtUnidades = $pdo->prepare("
        SELECT 
            u.id_unidad,
            u.nombre_unidad,
            u.numero_economico,
            u.placas,
            u.marca,
            u.modelo
        FROM unidad_refaccion ur
        INNER JOIN unidades u ON u.id_unidad = ur.id_unidad
        WHERE ur.id_refaccion = :id_refaccion AND u.id_centro = :id_centro
        ORDER BY u.nombre_unidad ASC
    ");

    $stmtUnidades->execute([
        ':id_refaccion' => $id_refaccion,
        ':id_centro' => $empCentro
    ]);

    $unidades = $stmtUnidades->fetchAll(PDO::FETCH_ASSOC);

    // Últimos movimientos (limitado para vista pública y filtrado por centro)
    $stmtMovimientos = $pdo->prepare("
        SELECT 
            m.fecha_movimiento,
            m.tipo_movimiento,
            m.cantidad,
            m.motivo,
            un.nombre_unidad
        FROM movimientos_refacciones m 
        LEFT JOIN unidades un ON m.id_unidad = un.id_unidad 
        WHERE m.id_refaccion = :id_refaccion AND m.id_centro = :id_centro
        ORDER BY m.fecha_movimiento DESC 
        LIMIT 10
    ");

    $stmtMovimientos->execute([
        ':id_refaccion' => $id_refaccion,
        ':id_centro' => $empCentro
    ]);

    $movimientos = $stmtMovimientos->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Detalle público de refacción obtenido correctamente.', [
        'refaccion' => $refaccion,
        'unidades_compatibles' => $unidades,
        'ultimos_movimientos' => $movimientos
    ]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener el detalle público de la refacción.', 500, 'Error interno del servidor');
}

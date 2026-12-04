<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

$id_servicio = isset($_GET['id_servicio']) ? intval($_GET['id_servicio']) : 0;

if ($id_servicio <= 0) {
    errorResponse('ID de servicio inválido.', 400);
}

$pdo = Database::getConnection();
$idCentroReq = isset($_GET['id_centro']) ? (int)$_GET['id_centro'] : (isset($_POST['id_centro']) ? (int)$_POST['id_centro'] : 0);

try {
    $stmt = $pdo->prepare("
        SELECT 
            s.id_servicio,
            s.fecha_servicio,
            s.concepto,
            s.tipo_mantenimiento,
            s.horas_trabajo,
            s.kilometraje,
            s.observaciones,
            s.id_centro,
            un.nombre_unidad,
            un.numero_economico
        FROM servicios_mecanicos s
        INNER JOIN unidades un ON un.id_unidad = s.id_unidad
        WHERE s.id_servicio = :id_servicio 
        LIMIT 1
    ");

    $stmt->execute([
        ':id_servicio' => $id_servicio
    ]);

    $servicio = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$servicio) {
        errorResponse('Servicio no encontrado.', 404);
    }

    $empCentro = (int)$servicio['id_centro'];

    // Validar estado del centro
    $stmtCheck = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
    $stmtCheck->execute([$empCentro]);
    $centroRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$centroRow || $centroRow['estado'] !== 'activo') {
        errorResponse('El centro operativo de este mantenimiento no está disponible.', 404);
    }

    if ($idCentroReq > 0 && $idCentroReq !== $empCentro) {
        errorResponse('El servicio mecánico no pertenece al centro operativo seleccionado.', 404);
    }

    $refs = $pdo->prepare("
        SELECT 
            sr.cantidad_usada AS cantidad,
            r.nombre,
            r.numero_parte,
            r.marca
        FROM servicio_refacciones sr
        INNER JOIN refacciones r ON r.id_refaccion = sr.id_refaccion
        WHERE sr.id_servicio = :id_servicio AND r.id_centro = :id_centro
    ");
    $refs->execute([':id_servicio' => $id_servicio, ':id_centro' => $empCentro]);
    $refacciones_usadas = $refs->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Detalle público de mantenimiento obtenido correctamente.', [
        'servicio' => $servicio,
        'refacciones_usadas' => $refacciones_usadas,
    ]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener el detalle público del mantenimiento.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

$id_herramienta = isset($_GET['id_herramienta']) ? intval($_GET['id_herramienta']) : 0;

if ($id_herramienta <= 0) {
    errorResponse('ID de herramienta inválido.', 400);
}

$pdo = Database::getConnection();
$idCentroReq = isset($_GET['id_centro']) ? (int)$_GET['id_centro'] : (isset($_POST['id_centro']) ? (int)$_POST['id_centro'] : 0);

try {
    // Datos básicos de la herramienta
    $stmt = $pdo->prepare("
        SELECT 
            h.id_herramienta,
            h.nombre,
            h.medida,
            h.marca,
            h.ubicacion,
            h.estado,
            h.foto,
            h.id_centro,
            c.nombre AS categoria
        FROM herramientas h
        LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta
        WHERE h.id_herramienta = :id_herramienta
        LIMIT 1
    ");

    $stmt->execute([
        ':id_herramienta' => $id_herramienta
    ]);

    $herramienta = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$herramienta) {
        errorResponse('Herramienta no encontrada.', 404);
    }

    $empCentro = (int)$herramienta['id_centro'];

    // Validar estado del centro
    $stmtCheck = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
    $stmtCheck->execute([$empCentro]);
    $centroRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$centroRow || $centroRow['estado'] !== 'activo') {
        errorResponse('El centro operativo de esta herramienta no está disponible.', 404);
    }

    if ($idCentroReq > 0 && $idCentroReq !== $empCentro) {
        errorResponse('La herramienta no pertenece al centro operativo seleccionado.', 404);
    }

    // Últimos préstamos de la herramienta
    $stmtPrestamos = $pdo->prepare("
        SELECT 
            ph.id_prestamo,
            ph.fecha_prestamo,
            ph.fecha_devolucion,
            ph.estado,
            e.nombre AS empleado
        FROM prestamos_herramientas ph
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        WHERE ph.id_herramienta = :id_herramienta AND ph.id_centro = :id_centro
        ORDER BY ph.fecha_prestamo DESC 
        LIMIT 10
    ");

    $stmtPrestamos->execute([
        ':id_herramienta' => $id_herramienta,
        ':id_centro' => $empCentro
    ]);

    $prestamos = $stmtPrestamos->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Detalle público de herramienta obtenido correctamente.', [
        'herramienta' => $herramienta,
        'ultimos_prestamos' => $prestamos
    ]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener el detalle público de la herramienta.', 500, 'Error interno del servidor');
}

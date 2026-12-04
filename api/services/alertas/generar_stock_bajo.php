<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/fcm_push.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);

try {
    $pdo = Database::getConnection();
    require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
    
    $idCentro = getCentroContext($user); // Obtener contexto actual
    $filtro = $idCentro !== null && $idCentro > 0 ? " AND id_centro = " . (int)$idCentro : "";

    $stmtCount = $pdo->query("SELECT COUNT(*) FROM refacciones WHERE estado = 'activa' AND stock_actual <= stock_minimo $filtro");
    $totalRevisadas = (int)$stmtCount->fetchColumn();

    $generadas = generarAlertasStockBajo($pdo, null, $idCentro);

    successResponse('Revisión de stock bajo completada.', [
        'refacciones_revisadas' => $totalRevisadas,
        'alertas_generadas' => $generadas,
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al generar alertas de stock bajo.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);

try {
    $pdo = Database::getConnection();
    require_once __DIR__ . '/../../core/alertas_mantenimiento.php';

    $idCentro = getCentroContext($user);
    $filtro = $idCentro !== null && $idCentro > 0 ? " AND id_centro = " . (int)$idCentro : "";

    $stmtCount = $pdo->query("SELECT COUNT(*) FROM prestamos_herramientas WHERE estado = 'prestada' $filtro");
    $totalPrestamos = (int)$stmtCount->fetchColumn();

    sincronizarAlertasHerramientas($pdo, $idCentro);

    successResponse('Revisión de herramientas pendientes completada.', [
        'prestamos_pendientes' => $totalPrestamos,
        'alertas_generadas' => 0,
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al generar alertas de herramientas pendientes.', 500, 'Error interno del servidor');
}

<?php
/**
 * POST /api/services/notificaciones/sincronizar.php
 *
 * Endpoint de sincronización de alertas operativas del sistema.
 * Única llamada POST permitida para generar alertas desde el frontend.
 * Los GET permanecen 100% de solo lectura.
 */
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$idCentro = getCentroContext($user);

try {
    $pdo = Database::getConnection();
    $modulos = [];

    // 1. Herramientas: auto-resolver las sanas, generar alertas para dañadas/extraviadas
    try {
        sincronizarAlertasHerramientas($pdo);
        $modulos[] = 'herramientas';
    } catch (\Throwable $e) {
        error_log("Error sincronizando herramientas: " . $e->getMessage());
    }

    // 2. Stock bajo: auto-resolver reabastecidas, generar para stock bajo
    try {
        resolverAlertasStockBajo($pdo);
        generarAlertasStockBajo($pdo);
        $modulos[] = 'refacciones';
    } catch (\Throwable $e) {
        error_log("Error sincronizando refacciones: " . $e->getMessage());
    }

    // 3. Unidades: alertas preventivas activas
    try {
        sincronizarAlertasUnidades($pdo);
        $modulos[] = 'unidades';
    } catch (\Throwable $e) {
        error_log("Error sincronizando unidades: " . $e->getMessage());
    }

    // 4. Auto-Flush defensivo de notificaciones Push pendientes en cola FCM
    try {
        require_once __DIR__ . '/../../core/notification_dispatcher.php';
        $dispatcher = new NotificationDispatcher();
        $dispatcher->dispatchPending($pdo, 20);
    } catch (\Throwable $e) {
        error_log("Error despachando push en sincronizar.php: " . $e->getMessage());
    }

    successResponse('Sincronización completada.', ['modulos_sincronizados' => $modulos]);
} catch (\Throwable $e) {
    error_log("Error en sincronizar.php: " . $e->getMessage());
    errorResponse('Error en la sincronización.', 500, 'Error interno del servidor');
}

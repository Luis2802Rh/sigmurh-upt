<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../trazabilidad/TrazabilidadService.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);
$esMecanico = ($user['rol'] === 'mecanico');
$centroFilter = getCentroContext($user);

$fecha_inicio = getQueryParam('fecha_inicio') ?: date('Y-m-d', strtotime('-1 month'));
$fecha_fin = getQueryParam('fecha_fin') ?: date('Y-m-d');

try {
    $data = TrazabilidadService::getStats($fecha_inicio, $fecha_fin, $esMecanico, $centroFilter);
    successResponse('Dashboard data retrieved successfully', $data);
} catch (Exception $e) {
    error_log("Error in dashboard_resumen wrapper: " . $e->getMessage());
    errorResponse('Error al cargar datos del dashboard', 500);
}

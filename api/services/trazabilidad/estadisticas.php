<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/TrazabilidadService.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);

$fecha_inicio = getQueryParam('fecha_inicio');
$fecha_fin = getQueryParam('fecha_fin');

if (!$fecha_inicio || !$fecha_fin) {
    errorResponse('Se requieren las fechas de inicio y fin (fecha_inicio, fecha_fin).', 422);
}

$esMecanico = ($user['rol'] === 'mecanico');
$centroFilter = getCentroContext($user);

try {
    $data = TrazabilidadService::getStats($fecha_inicio, $fecha_fin, $esMecanico, $centroFilter);
    successResponse('Estadísticas y gráficas preprocesadas obtenidas correctamente.', $data);
} catch (Exception $e) {
    error_log("Error in /trazabilidad/estadisticas: " . $e->getMessage());
    errorResponse('Error al cargar estadísticas agregadas.', 500, 'Error interno del servidor');
}

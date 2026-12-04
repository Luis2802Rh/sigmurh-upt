<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/InteligenciaOperativaService.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico', 'consulta']);
$idCentro = getCentroContext($user);

$fechaInicio = getQueryParam('fecha_inicio');
$fechaFin = getQueryParam('fecha_fin');

try {
    // Aislamiento por Centro Operativo: roles de centro solo ven sus propias métricas.
    $data = InteligenciaOperativaService::getOperationalMetrics($fechaInicio, $fechaFin, $idCentro);
    successResponse('Métricas e Inteligencia Operativa obtenidas correctamente.', $data);
} catch (Exception $e) {
    error_log("Error in /reportes/inteligencia_operativa: " . $e->getMessage());
    errorResponse('Error al consultar Inteligencia Operativa.', 500, 'Error interno del servidor');
}

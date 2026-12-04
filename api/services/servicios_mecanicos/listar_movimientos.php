<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../trazabilidad/TrazabilidadService.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

if ($centroFilter === null || $centroFilter <= 0) {
    $failClosedLimit = (int)($_GET['limit'] ?? 50);
    $failClosedOffset = (int)($_GET['offset'] ?? 0);
    successResponse('Historial de trazabilidad obtenido correctamente.', [
        'metadata' => [
            'total' => 0,
            'limit' => $failClosedLimit,
            'offset' => $failClosedOffset,
            'page' => 1,
            'pages' => 1,
            'category' => 'mantenimientos'
        ],
        'items' => [],
        'total' => 0,
        'limit' => $failClosedLimit,
        'offset' => $failClosedOffset,
        'movimientos' => []
    ]);
}

// El centro de la sesión autenticada sobrescribe cualquier parámetro del cliente.
$_GET['id_centro'] = (int)$centroFilter;

try {
    $data = TrazabilidadService::getMovements('mantenimientos', $_GET);
    successResponse('Historial de trazabilidad obtenido correctamente.', $data);
} catch (Exception $e) {
    error_log("Error in servicios_mecanicos/listar_movimientos wrapper: " . $e->getMessage());
    errorResponse('Error al consultar historial de movimientos.', 500, 'Error interno del servidor');
}

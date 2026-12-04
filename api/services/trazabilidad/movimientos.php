<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/TrazabilidadService.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico', 'consulta']);
$centroFilter = getCentroContext($user);

$category = $_GET['category'] ?? 'refacciones';
$allowedCategories = ['refacciones', 'unidades', 'mantenimientos', 'herramientas', 'empleados'];
if (!in_array($category, $allowedCategories)) {
    errorResponse('Categoría no válida. Debe ser: ' . implode(', ', $allowedCategories), 400);
}

// Fail-closed multi-centro: el centro SIEMPRE proviene de la sesión autenticada
// (getCentroContext -> id_centro_activo / id_centro del usuario). Si no hay
// centro activo se responde con lista vacía y NUNCA se confía en un id_centro
// proporcionado por el cliente (GET/POST/parámetros).
if ($centroFilter === null || $centroFilter <= 0) {
    $failClosedLimit = (int)($_GET['limit'] ?? 50);
    $failClosedOffset = (int)($_GET['offset'] ?? 0);
    successResponse('Historial de trazabilidad unificado obtenido correctamente.', [
        'metadata' => [
            'total' => 0,
            'limit' => $failClosedLimit,
            'offset' => $failClosedOffset,
            'page' => 1,
            'pages' => 1,
            'category' => $category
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
    $data = TrazabilidadService::getMovements($category, $_GET);
    successResponse('Historial de trazabilidad unificado obtenido correctamente.', $data);
} catch (Exception $e) {
    error_log("Error in /trazabilidad/movimientos: " . $e->getMessage());
    errorResponse('Error al consultar historial de movimientos unificados.', 500, 'Error interno del servidor');
}

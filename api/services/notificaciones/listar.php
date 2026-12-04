<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/centro_alertas.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);

try {
    $pdo = Database::getConnection();
    $filtro = getQueryParam('filtro', 'activas');
    $items = centroObtenerItems($pdo, $user, $filtro);
    $activasItems = ($filtro === 'activas') ? $items : centroObtenerItems($pdo, $user, 'activas');

    $kpis = centroCalcularKPIsEjecutivos($pdo, $user);
    $kpis['no_leidas'] = centroContarNoLeidas($activasItems);
    $kpis['activas_visibles'] = count($activasItems);

    // Compatibilidad: campos legacy para consumidores antiguos
    $legacy = [];
    foreach ($items as $item) {
        $legacy[] = array_merge($item, [
            'id_notificacion' => $item['id_notificacion'] ?? $item['id'],
            'fecha_creacion' => $item['fecha'],
            'usuario_destino_nombre' => $item['entidad'] ?? 'Sistema',
        ]);
    }

    if (isset($_GET['envelope']) && $_GET['envelope'] === 'true') {
        successResponse('Notificaciones recuperadas.', [
            'items' => $legacy,
            'kpis' => $kpis
        ]);
    } else {
        // Enviar legacy array con propiedad kpis adjunta al objeto de respuesta
        jsonResponse(true, 'Notificaciones recuperadas.', $legacy, 200, ['kpis' => $kpis]);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al recuperar notificaciones.', 500, 'Error interno del servidor');
}

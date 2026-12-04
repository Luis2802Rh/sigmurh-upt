<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/notifications.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico']);
$data = getJsonInput();

requireFields($data, ['tipo', 'descripcion']);

$tipo = $data['tipo'];
allowedValue($tipo, ['falla_unidad', 'herramienta_danada', 'herramienta_extraviada', 'error_sistema', 'problema_prestamo', 'accidente', 'otro'], 'tipo');

try {
    $pdo = Database::getConnection();
    $idCentro = requireCentroContext($user);
    
    // Aquí se podría insertar en una tabla de 'incidencias_campo' o reutilizar 'alertas'
    // Como no existe tabla incidencias_campo explícita, inyectamos una notificación general al admin
    // usando la infraestructura existente de notificaciones
    
    NotificationHelper::create(
        'incidencia_campo',
        "Incidencia Reportada: " . ucfirst(str_replace('_', ' ', $tipo)),
        "Reportada por: {$user['nombre']}. Descripción: " . strip_tags($data['descripcion']),
        'administrador', // Enviado a todos los administradores
        null,
        ['id_usuario_reporta' => $user['id_usuario'], 'tipo' => $tipo, 'id_centro' => $idCentro],
        'general',
        null,
        $idCentro
    );

    successResponse('Incidencia reportada correctamente.', null, 201);
} catch (Exception $e) {
    error_log($e->getMessage());
    errorResponse('Error al reportar la incidencia.', 500, 'Error interno del servidor');
}

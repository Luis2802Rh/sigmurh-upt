<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->query("SELECT version, archivo_path, notas, fecha_creacion FROM app_versiones WHERE activa = 1 LIMIT 1");
    $activa = $stmt->fetch();
    
    if ($activa) {
        successResponse('Versión activa obtenida.', $activa);
    } else {
        errorResponse('No hay una versión activa disponible.', 404);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error SQL al obtener versión activa: ' . $e->getMessage(), 500, $e->getMessage());
}

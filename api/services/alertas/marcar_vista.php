<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/centro_alertas.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);
$data = getJsonInput();
requireFields($data, ['id_alerta']);

$idAlerta = (int)$data['id_alerta'];
if ($idAlerta <= 0) {
    errorResponse('ID de alerta no válido.', 422);
}

try {
    $pdo = Database::getConnection();
    $idCentro = requireCentroContext($user);
    $idUsuario = (int)$user['id_usuario'];

    $check = $pdo->prepare("SELECT id_alerta, estado FROM alertas WHERE id_alerta = :id AND id_centro = :id_centro LIMIT 1");
    $check->execute([':id' => $idAlerta, ':id_centro' => $idCentro]);
    $row = $check->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        errorResponse('Alerta no encontrada.', 404);
    }

    centroUpsertEstadoUsuario($pdo, $idUsuario, centroClaveAlerta($idAlerta), 'leida', 'alerta', $idAlerta);

    // Registrar lectura documental en MongoDB Atlas
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::registrarLecturaNotificacion(
            $pdo,
            $idCentro,
            $idUsuario,
            $user['nombre'] ?? $user['usuario'] ?? 'Usuario',
            null,
            $idAlerta
        );
    } catch (\Throwable $mEx) {
        error_log("Aviso Mongo en marcar_vista.php: " . $mEx->getMessage());
    }

    successResponse('Alerta marcada como leída para este usuario.');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al marcar alerta.', 500, 'Error interno del servidor');
}

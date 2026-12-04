<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);
$data = getJsonInput();
requireFields($data, ['id_alerta', 'estado']);

$estado = $data['estado'];
allowedValue($estado, ['atendida', 'cancelada'], 'estado');

try {
    $pdo = Database::getConnection();
    $idCentro = requireCentroContext($user);
    $idAlerta = (int)$data['id_alerta'];

    $stmtCheck = $pdo->prepare("SELECT estado, tipo_alerta FROM alertas WHERE id_alerta = ? AND id_centro = ?");
    $stmtCheck->execute([$idAlerta, $idCentro]);
    $alertaData = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$alertaData) {
        errorResponse('Alerta no encontrada.', 404);
    }

    $estadoActual = $alertaData['estado'];
    $tipoAlerta = $alertaData['tipo_alerta'];

    if (in_array($tipoAlerta, ['mantenimiento', 'stock_bajo', 'alerta_stock'], true)) {
        errorResponse('Esta alerta está ligada a un estado físico (Inventario/Taller) y solo puede resolverse automáticamente cuando el estado real cambie.', 403);
    }

    if ($estadoActual === $estado) {
        successResponse('Alerta actualizada correctamente.');
    }

    if (!in_array($estadoActual, ['pendiente', 'vista'], true)) {
        successResponse('La alerta ya se encuentra resuelta.');
    }

    $stmt = $pdo->prepare("UPDATE alertas SET estado = :estado, fecha_atendida = COALESCE(fecha_atendida, NOW()) WHERE id_alerta = :id_alerta AND id_centro = :id_centro AND estado IN ('pendiente', 'vista')");
    $stmt->execute([
        ':estado' => $estado,
        ':id_alerta' => $idAlerta,
        ':id_centro' => $idCentro,
    ]);

    // Reflejar resolución documental en MongoDB Atlas
    try {
        require_once __DIR__ . '/../../core/mongo_client.php';
        SigmurhMongo::marcarNotificacionResueltaDocumental(
            $pdo,
            $idCentro,
            null,
            $idAlerta,
            null,
            null,
            'Alerta atendida manualmente por ' . ($user['nombre'] ?? 'Usuario')
        );
    } catch (\Throwable $mEx) {
        error_log("Aviso Mongo en atender.php: " . $mEx->getMessage());
    }

    successResponse('Alerta actualizada correctamente.');
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al actualizar alerta.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$id_centro = requireCentroContext($user);

$data = getJsonInput();

requireFields($data, ['id_unidad', 'cantidad']);

$idUnidadOrigen = (int)$data['id_unidad'];
if ($idUnidadOrigen <= 0) {
    errorResponse('ID de unidad no válido.', 422);
}

if (!isset($data['cantidad']) || !is_numeric($data['cantidad'])) {
    errorResponse('La cantidad de copias debe ser un número entero válido.', 422);
}

$cantidad = (int)$data['cantidad'];
if ($cantidad <= 0) {
    errorResponse('La cantidad de copias debe ser mayor a cero.', 422);
}

if ($cantidad > 20) {
    errorResponse('No se pueden crear más de 20 copias por cada solicitud.', 422);
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar existencia y pertenencia al centro autorizado
    $stmtOrigen = $pdo->prepare("SELECT * FROM unidades WHERE id_unidad = :id LIMIT 1");
    $stmtOrigen->execute([':id' => $idUnidadOrigen]);
    $unidadOrigen = $stmtOrigen->fetch(PDO::FETCH_ASSOC);

    if (!$unidadOrigen) {
        errorResponse('La unidad original especificada no existe.', 404);
    }

    if ((int)$unidadOrigen['id_centro'] !== $id_centro) {
        errorResponse('No tienes permiso para duplicar una unidad perteneciente a otro centro operativo.', 403);
    }

    $pdo->beginTransaction();

    $stmtInsert = $pdo->prepare("INSERT INTO unidades
        (nombre_unidad, numero_economico, placas, modelo, marca, tipo_unidad, tipo_control,
         intervalo_horas, intervalo_km, intervalo_dias, horas_actuales,
         motor, numero_motor, descripcion, estado, foto, id_centro)
        VALUES
        (:nombre_unidad, :numero_economico, :placas, :modelo, :marca, :tipo_unidad, :tipo_control,
         :intervalo_horas, :intervalo_km, :intervalo_dias, :horas_actuales,
         :motor, :numero_motor, :descripcion, :estado, :foto, :id_centro)");

    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_unidades 
        (id_unidad, id_usuario, nombre_usuario, rol_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_unidad, numero_economico, modelo, marca, tipo_control, estado_unidad, id_centro)
        VALUES (:id_unidad, :id_usuario, :nombre_usuario, :rol_usuario, 'alta', 'DUPLICACION_UNIDAD', :motivo, :observaciones, :nombre_unidad, :numero_economico, :modelo, :marca, :tipo_control, :estado_unidad, :id_centro)");

    $nuevasUnidades = [];

    for ($i = 1; $i <= $cantidad; $i++) {
        $nombreCopia = $unidadOrigen['nombre_unidad'] . " (Copia {$i})";
        $numeroEcoCopia = !empty($unidadOrigen['numero_economico']) ? $unidadOrigen['numero_economico'] . "-C{$i}" : null;

        $stmtInsert->execute([
            ':nombre_unidad' => $nombreCopia,
            ':numero_economico' => $numeroEcoCopia,
            ':placas' => null, // Blanqueado para evitar duplicidad de placas
            ':modelo' => normalizeEmptyToNull($unidadOrigen['modelo']),
            ':marca' => normalizeEmptyToNull($unidadOrigen['marca']),
            ':tipo_unidad' => $unidadOrigen['tipo_unidad'],
            ':tipo_control' => $unidadOrigen['tipo_control'],
            ':intervalo_horas' => normalizarIntervalo($unidadOrigen['intervalo_horas']),
            ':intervalo_km' => normalizarIntervalo($unidadOrigen['intervalo_km']),
            ':intervalo_dias' => normalizarIntervalo($unidadOrigen['intervalo_dias']),
            ':horas_actuales' => null, // Inicializado en NULL para nuevas unidades
            ':motor' => normalizeEmptyToNull($unidadOrigen['motor']),
            ':numero_motor' => null, // Blanqueado para evitar duplicidad de serie motor
            ':descripcion' => normalizeEmptyToNull($unidadOrigen['descripcion']),
            ':estado' => $unidadOrigen['estado'] ?? 'activa',
            ':foto' => normalizeEmptyToNull($unidadOrigen['foto']),
            ':id_centro' => $id_centro,
        ]);

        $idNuevo = (int)$pdo->lastInsertId();

        $stmtAudit->execute([
            ':id_unidad' => $idNuevo,
            ':id_usuario' => $user['id_usuario'],
            ':nombre_usuario' => $user['nombre'] ?? null,
            ':rol_usuario' => $user['rol'] ?? null,
            ':motivo' => "Duplicación controlada a partir de unidad originaria ID #{$idUnidadOrigen}",
            ':observaciones' => "Copia {$i} de {$cantidad} creada a partir de unidad originaria: {$unidadOrigen['nombre_unidad']}",
            ':nombre_unidad' => $nombreCopia,
            ':numero_economico' => $numeroEcoCopia,
            ':modelo' => $unidadOrigen['modelo'],
            ':marca' => $unidadOrigen['marca'],
            ':tipo_control' => $unidadOrigen['tipo_control'],
            ':estado_unidad' => $unidadOrigen['estado'] ?? 'activa',
            ':id_centro' => $id_centro,
        ]);

        $nuevasUnidades[] = [
            'id_unidad' => $idNuevo,
            'nombre_unidad' => $nombreCopia,
            'numero_economico' => $numeroEcoCopia
        ];
    }

    $pdo->commit();

    // Generar alertas de mantenimiento preventivo post-commit
    foreach ($nuevasUnidades as $nueva) {
        try {
            generarAlertasMantenimientoPreventivo($pdo, $nueva['id_unidad']);
        } catch (\Throwable $alertErr) {
            error_log("Error al generar alertas preventivas post-commit en duplicar unidad: " . $alertErr->getMessage());
        }
    }

    successResponse("Se generaron {$cantidad} copia(s) correctamente.", [
        'unidad_origen_id' => $idUnidadOrigen,
        'cantidad_copias' => $cantidad,
        'nuevas_unidades' => $nuevasUnidades
    ], 201);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error en duplicación de unidades: " . $e->getMessage());
    errorResponse('Error al duplicar las unidades.', 500, 'Error interno del servidor');
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
$id_centro = requireCentroContext($user);

$data = getJsonInput();

requireFields($data, ['id_herramienta', 'cantidad']);

$idHerramientaOrigen = (int)$data['id_herramienta'];
if ($idHerramientaOrigen <= 0) {
    errorResponse('ID de herramienta no válido.', 422);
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
    $stmtOrigen = $pdo->prepare("SELECT * FROM herramientas WHERE id_herramienta = :id LIMIT 1");
    $stmtOrigen->execute([':id' => $idHerramientaOrigen]);
    $herramientaOrigen = $stmtOrigen->fetch(PDO::FETCH_ASSOC);

    if (!$herramientaOrigen) {
        errorResponse('La herramienta original especificada no existe.', 404);
    }

    if ((int)$herramientaOrigen['id_centro'] !== $id_centro) {
        errorResponse('No tienes permiso para duplicar una herramienta perteneciente a otro centro operativo.', 403);
    }

    $pdo->beginTransaction();

    $stmtInsert = $pdo->prepare("INSERT INTO herramientas
        (id_categoria_herramienta, id_mecanico, nombre, medida, marca, descripcion, ubicacion, estado, costo, fecha_registro, foto, id_centro)
        VALUES
        (:id_categoria_herramienta, NULL, :nombre, :medida, :marca, :descripcion, :ubicacion, 'disponible', :costo, NOW(), :foto, :id_centro)");

    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, costo, id_centro)
        VALUES
        (:id_herramienta, :id_usuario, 'alta', 'DUPLICACION_HERRAMIENTA', :motivo, :observaciones, :costo, :id_centro)");

    $nuevasHerramientas = [];

    // Remover sufijo de copia existente si la herramienta original ya era una copia
    $baseName = preg_replace('/\s*\(Copia\s+\d+\)$/i', '', $herramientaOrigen['nombre']);

    for ($i = 1; $i <= $cantidad; $i++) {
        $nombreCopia = $baseName . " (Copia {$i})";
        $costoCopia = (float)($herramientaOrigen['costo'] ?? 0);

        $stmtInsert->execute([
            ':id_categoria_herramienta' => normalizeEmptyToNull($herramientaOrigen['id_categoria_herramienta']),
            ':nombre' => $nombreCopia,
            ':medida' => normalizeEmptyToNull($herramientaOrigen['medida']),
            ':marca' => normalizeEmptyToNull($herramientaOrigen['marca']),
            ':descripcion' => normalizeEmptyToNull($herramientaOrigen['descripcion']),
            ':ubicacion' => normalizeEmptyToNull($herramientaOrigen['ubicacion']) ?? 'Oficina',
            ':costo' => $costoCopia,
            ':foto' => normalizeEmptyToNull($herramientaOrigen['foto']),
            ':id_centro' => $id_centro,
        ]);

        $idNuevoHerr = (int)$pdo->lastInsertId();

        $stmtAudit->execute([
            ':id_herramienta' => $idNuevoHerr,
            ':id_usuario' => $user['id_usuario'],
            ':motivo' => "Duplicación controlada a partir de herramienta originaria ID #{$idHerramientaOrigen}",
            ':observaciones' => "Copia {$i} de {$cantidad} creada a partir de herramienta originaria: {$herramientaOrigen['nombre']}",
            ':costo' => $costoCopia,
            ':id_centro' => $id_centro,
        ]);

        $nuevasHerramientas[] = [
            'id_herramienta' => $idNuevoHerr,
            'nombre' => $nombreCopia,
            'estado' => 'disponible'
        ];
    }

    $pdo->commit();

    successResponse("Se generaron {$cantidad} copia(s) de la herramienta correctamente con estado Disponible.", [
        'herramienta_origen_id' => $idHerramientaOrigen,
        'cantidad_copias' => $cantidad,
        'nuevas_herramientas' => $nuevasHerramientas
    ], 201);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error en duplicación de herramientas: " . $e->getMessage());
    errorResponse('Error al duplicar las herramientas.', 500, 'Error interno del servidor');
}

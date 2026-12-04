<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/alertas_mantenimiento.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador', 'mecanico', 'administrador_sistema', 'consulta']);
$centroFilter = getCentroContext($user);

$idUnidad = (int)getQueryParam('id_unidad', 0);
if ($idUnidad <= 0) {
    errorResponse('Parámetro id_unidad no válido.', 422);
}

try {
    $pdo = Database::getConnection();

    $sql = "SELECT a.id_alerta, a.id_unidad, a.tipo_alerta,
            COALESCE(a.mensaje, a.descripcion, a.titulo) AS mensaje,
            a.titulo, a.estado, a.fecha_alerta,
            u.nombre_unidad, u.numero_economico
        FROM alertas a
        INNER JOIN unidades u ON u.id_unidad = a.id_unidad
        WHERE a.id_unidad = :id
          AND a.tipo_alerta IN ('mantenimiento', 'horas', 'kilometros', 'tiempo')";

    $stmtParams = [':id' => $idUnidad];

    // Aislamiento estricto por Centro Operativo: solo alertas de unidades del centro autenticado.
    if ($centroFilter === null || (int)$centroFilter <= 0) {
        successResponse('Historial de alertas de la unidad.', []);
    }
    $sql .= " AND a.id_centro = :id_centro";
    $stmtParams[':id_centro'] = (int)$centroFilter;

    $sql .= " ORDER BY a.fecha_alerta DESC, a.id_alerta DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($stmtParams);

    successResponse('Historial de alertas de la unidad.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener alertas de la unidad.', 500, 'Error interno del servidor');
}

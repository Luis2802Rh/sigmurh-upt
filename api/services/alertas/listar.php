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

$estado = getQueryParam('estado', null);
$modulo = strtolower(trim((string)getQueryParam('modulo', '')));
$soloPreventivo = in_array($modulo, ['preventivo', 'mantenimiento'], true)
    || getQueryParam('preventivo', '') === '1';

try {
    $pdo = Database::getConnection();

    $idUsuario = (int)$user['id_usuario'];

    $sql = "SELECT a.id_alerta, a.id_unidad, a.tipo_alerta, a.modulo_destino,
            COALESCE(a.mensaje, a.descripcion, a.titulo) AS mensaje,
            a.titulo, a.descripcion, a.estado, a.fecha_alerta, a.fecha_atendida,
            a.id_refaccion, a.id_herramienta, a.id_centro,
            u.nombre_unidad, u.numero_economico, u.tipo_control, u.estado AS unidad_estado,
            r.nombre AS refaccion, r.stock_actual, r.stock_minimo, r.unidad_medida,
            h.nombre AS herramienta, h.estado AS herramienta_estado,
            COALESCE(aue.estado_visual, 'no_leida') AS estado_visual,
            CASE WHEN aue.estado_visual = 'leida' THEN 1 ELSE 0 END AS leida
        FROM alertas a
        LEFT JOIN unidades u ON u.id_unidad = a.id_unidad
        LEFT JOIN refacciones r ON r.id_refaccion = a.id_refaccion
        LEFT JOIN herramientas h ON h.id_herramienta = a.id_herramienta
        LEFT JOIN alertas_usuario_estado aue ON aue.id_alerta = a.id_alerta AND aue.id_usuario = :id_usuario
        WHERE 1=1";

    $params = [':id_usuario' => $idUsuario];

    // Aislamiento estricto por Centro Operativo: sin centro activo válido jamás se exponen alertas.
    if ($centroFilter === null || (int)$centroFilter <= 0) {
        successResponse('Alertas obtenidas correctamente.', []);
    }
    $sql .= " AND a.id_centro = :id_centro";
    $params[':id_centro'] = (int)$centroFilter;

    if ($soloPreventivo) {
        $sql .= " AND a.tipo_alerta IN ('mantenimiento', 'horas', 'kilometros', 'tiempo')";
    }

    $activas = getQueryParam('activas', '') === '1';
    if ($estado) {
        $sql .= " AND a.estado = :estado";
        $params[':estado'] = $estado;
    } elseif ($activas) {
        $sql .= " AND a.estado IN ('pendiente', 'vista')";
    } elseif ($soloPreventivo) {
        $sql .= " AND a.estado IN ('pendiente', 'vista')";
    }

    $sql .= " ORDER BY a.fecha_alerta DESC, a.id_alerta DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $formattedRows = array_map(function($row) {
        $entidad_tipo = 'general';
        $entidad_id = null;
        $entidad_nombre = '';

        if (!empty($row['id_refaccion'])) {
            $entidad_tipo = 'refaccion';
            $entidad_id = (int)$row['id_refaccion'];
            $entidad_nombre = $row['refaccion'] ?? '';
        } elseif (!empty($row['id_herramienta'])) {
            $entidad_tipo = 'herramienta';
            $entidad_id = (int)$row['id_herramienta'];
            $entidad_nombre = $row['herramienta'] ?? '';
        } elseif (!empty($row['id_unidad'])) {
            $entidad_tipo = 'unidad';
            $entidad_id = (int)$row['id_unidad'];
            $entidad_nombre = trim(($row['nombre_unidad'] ?? '') . ' ' . ($row['numero_economico'] ?? ''));
        }

        $metadata = [];
        if ($entidad_tipo === 'refaccion') {
            $metadata['stock_actual'] = (float)($row['stock_actual'] ?? 0);
            $metadata['stock_minimo'] = (float)($row['stock_minimo'] ?? 0);
            $metadata['unidad_medida'] = $row['unidad_medida'] ?? 'pz';
            $metadata['faltante'] = max(0, $metadata['stock_minimo'] - $metadata['stock_actual']);
        } elseif ($entidad_tipo === 'herramienta') {
            $metadata['estado'] = $row['herramienta_estado'] ?? '';
        } elseif ($entidad_tipo === 'unidad') {
            $metadata['numero_economico'] = $row['numero_economico'] ?? '';
            $metadata['estado_actual'] = $row['unidad_estado'] ?? '';
        }

        return [
            'id_alerta' => (int)$row['id_alerta'],
            'id_centro' => (int)$row['id_centro'],
            'tipo_alerta' => $row['tipo_alerta'],
            'modulo_destino' => $row['modulo_destino'] ?? $entidad_tipo,
            'titulo' => $row['titulo'],
            'mensaje' => $row['mensaje'],
            'descripcion' => $row['descripcion'],
            'estado' => $row['estado'], // pendiente, atendida, etc.
            'estado_visual' => $row['estado_visual'], // leida, no_leida
            'leida' => (bool)$row['leida'],
            'fecha_alerta' => $row['fecha_alerta'],
            'fecha_atendida' => $row['fecha_atendida'],
            'entidad_tipo' => $entidad_tipo,
            'entidad_id' => $entidad_id,
            'entidad_nombre' => $entidad_nombre,
            'metadata' => $metadata
        ];
    }, $rows);

    successResponse('Alertas obtenidas correctamente.', $formattedRows);
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener alertas.', 500, 'Error interno del servidor');
}

<?php
/**
 * Centro unificado de alertas operativas (notificaciones + alertas persistentes).
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/alertas_mantenimiento.php';

function centroAlertasTableExists(PDO $pdo): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    // MariaDB no admite placeholders en SHOW TABLES LIKE
    $stmt = $pdo->query("SHOW TABLES LIKE 'alertas_usuario_estado'");
    $exists = (bool)$stmt->fetch();
    return $exists;
}


function centroGetEstadosUsuario(PDO $pdo, int $idUsuario): array
{
    if (!centroAlertasTableExists($pdo)) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT clave_alerta, estado_visual FROM alertas_usuario_estado WHERE id_usuario = ?');
    $stmt->execute([$idUsuario]);
    $map = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $map[$row['clave_alerta']] = $row['estado_visual'];
    }
    return $map;
}

function centroClaveStock(int $idRefaccion): string
{
    return 'stock_' . $idRefaccion;
}

function centroClaveAlerta(int $idAlerta): string
{
    return 'alert_' . $idAlerta;
}

function centroResolverModulo(array $row): array
{
    $tipo = strtolower((string)($row['tipo_alerta'] ?? $row['tipo'] ?? ''));
    $modulo = $row['modulo_destino'] ?? null;
    $idRel = isset($row['id_relacionado']) && is_numeric($row['id_relacionado']) ? (int)$row['id_relacionado'] : 0;

    if ($modulo) {
        if ($modulo === 'herramientas' && !empty($row['id_herramienta'])) {
            return ['herramientas', (int)$row['id_herramienta']];
        }
        if ($modulo === 'unidades' && !empty($row['id_unidad'])) {
            return ['unidades', (int)$row['id_unidad']];
        }
        if ($modulo === 'refacciones' && !empty($row['id_refaccion'])) {
            return ['refacciones', (int)$row['id_refaccion']];
        }
        if ($idRel <= 0) {
            if (!empty($row['id_refaccion'])) {
                $idRel = (int)$row['id_refaccion'];
            } elseif (!empty($row['id_unidad'])) {
                $idRel = (int)$row['id_unidad'];
            } elseif (!empty($row['id_herramienta'])) {
                $idRel = (int)$row['id_herramienta'];
            }
        }
        return [$modulo, $idRel > 0 ? $idRel : null];
    }

    switch ($tipo) {
        case 'alerta_stock':
        case 'stock_bajo':
            return ['refacciones', !empty($row['id_refaccion']) ? (int)$row['id_refaccion'] : null];
        case 'herramienta_pendiente':
        case 'herramienta_danada':
        case 'herramienta_extraviada':
        case 'herramienta_mantenimiento':
        case 'herramienta_recuperada':
        case 'prestamo_pendiente':
            return ['herramientas', !empty($row['id_herramienta']) ? (int)$row['id_herramienta'] : null];
        case 'mantenimiento':
        case 'horas':
        case 'kilometros':
        case 'tiempo':
        case 'unidad_inactiva':
            return ['unidades', !empty($row['id_unidad']) ? (int)$row['id_unidad'] : null];
        default:
            if (!empty($row['id_refaccion'])) {
                return ['refacciones', (int)$row['id_refaccion']];
            }
            if (!empty($row['id_unidad'])) {
                return ['unidades', (int)$row['id_unidad']];
            }
            if (!empty($row['id_herramienta'])) {
                return ['herramientas', (int)$row['id_herramienta']];
            }
            return ['dashboard', null];
    }
}

function centroBuildDestinoUrl(string $modulo, ?int $idRelacionado, string $tipo = ''): string
{
    $base = [
        'refacciones' => 'refacciones.html',
        'unidades' => 'unidades.html',
        'herramientas' => 'herramientas.html',
        'servicios' => 'servicios.html',
        'dashboard' => 'dashboard.html',
        'notificaciones' => 'notificaciones.html',
    ];
    $page = $base[$modulo] ?? 'dashboard.html';
    if ($idRelacionado === null || $idRelacionado <= 0) {
        if ($modulo === 'herramientas' && strpos($tipo, 'prestamo') !== false) {
            return $page . '?tab=prestamos';
        }
        return $page;
    }
    $params = ['id' => $idRelacionado];
    if ($modulo === 'herramientas' && strpos($tipo, 'prestamo') !== false) {
        $params['tab'] = 'prestamos';
    }
    return $page . '?' . http_build_query($params);
}

function centroMapEstadoVisualAlerta(string $estadoAlerta, ?string $estadoUsuario): string
{
    if ($estadoUsuario === 'leida' || $estadoUsuario === 'no_leida' || $estadoUsuario === 'archivada' || $estadoUsuario === 'ignorada') {
        return $estadoUsuario;
    }
    return 'no_leida';
}

function centroMapResolucionAlerta(string $estadoAlerta): string
{
    if (in_array($estadoAlerta, ['atendida', 'cancelada'], true)) {
        return 'resuelta';
    }
    return 'pendiente';
}

function centroMapEstadoVisualNotificacion($leido, ?string $estadoUsuario, ?int $targetUserId = null, ?int $currentUserId = null): string
{
    if ($estadoUsuario === 'leida' || $estadoUsuario === 'no_leida' || $estadoUsuario === 'archivada' || $estadoUsuario === 'ignorada') {
        return $estadoUsuario;
    }
    if ($targetUserId !== null && $currentUserId !== null && (int)$targetUserId === (int)$currentUserId) {
        $v = $leido ?? 0;
        return ($v == 1 || $v === true || $v === '1') ? 'leida' : 'no_leida';
    }
    return 'no_leida';
}

function centroUpsertEstadoUsuario(PDO $pdo, int $idUsuario, string $clave, string $estadoVisual, string $tipoOrigen, ?int $idAlerta = null): void
{
    if (!centroAlertasTableExists($pdo)) {
        return;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO alertas_usuario_estado (id_usuario, clave_alerta, id_alerta, tipo_origen, estado_visual)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE estado_visual = VALUES(estado_visual), fecha_actualizacion = NOW()');
        $stmt->execute([$idUsuario, $clave, $idAlerta, $tipoOrigen, $estadoVisual]);
    } catch (PDOException $e) {
        error_log("Error en centroUpsertEstadoUsuario: " . $e->getMessage());
        throw $e;
    }
}

function centroCalcularGravedad(array $base): array
{
    $tipo = strtolower((string)($base['tipo_alerta'] ?? $base['tipo'] ?? ''));
    $meta = $base['metadata'] ?? [];
    $stockAct = isset($meta['stock_actual']) && $meta['stock_actual'] !== null ? (float)$meta['stock_actual'] : null;
    $stockMin = isset($meta['stock_minimo']) && $meta['stock_minimo'] !== null ? (float)$meta['stock_minimo'] : null;
    $estTool = strtolower((string)($meta['estado'] ?? $meta['estado_inventario'] ?? ''));

    if ($stockAct !== null && $stockAct <= 0.0) {
        return ['prioridad_critica' => 1, 'gravedad' => 'critica', 'etiqueta_gravedad' => 'Stock Agotado'];
    }
    if ($estTool === 'extraviada' || strpos($tipo, 'extraviad') !== false) {
        return ['prioridad_critica' => 2, 'gravedad' => 'critica', 'etiqueta_gravedad' => 'Herramienta Extraviada'];
    }
    if ($estTool === 'danada' || strpos($tipo, 'danad') !== false) {
        return ['prioridad_critica' => 3, 'gravedad' => 'alta', 'etiqueta_gravedad' => 'Herramienta Dañada'];
    }
    if (strpos($tipo, 'prestamo') !== false) {
        return ['prioridad_critica' => 4, 'gravedad' => 'alta', 'etiqueta_gravedad' => 'Préstamo Vencido'];
    }
    if (in_array($tipo, ['horas', 'kilometros', 'tiempo', 'unidad_inactiva', 'mantenimiento'], true) || strpos($tipo, 'vencid') !== false) {
        return ['prioridad_critica' => 4, 'gravedad' => 'alta', 'etiqueta_gravedad' => 'Unidad Vencida'];
    }
    if ($stockAct !== null && $stockMin !== null && $stockAct <= $stockMin) {
        return ['prioridad_critica' => 5, 'gravedad' => 'media', 'etiqueta_gravedad' => 'Stock Bajo'];
    }
    return ['prioridad_critica' => 6, 'gravedad' => 'baja', 'etiqueta_gravedad' => 'Informativa'];
}

function centroCalcularKPIsEjecutivos(PDO $pdo, $userOrId): array
{
    try {
        $idCentro = 0;
        if (is_array($userOrId)) {
            $idCentro = (int)getCentroContext($userOrId);
        } else {
            $idCentro = (int)$userOrId;
        }

        $sqlAlertas = "SELECT
            SUM(CASE WHEN estado IN ('pendiente', 'vista') THEN 1 ELSE 0 END) AS activas_alertas,
            SUM(CASE WHEN estado = 'atendida' THEN 1 ELSE 0 END) AS resueltas_alertas,
            SUM(CASE WHEN tipo_alerta IN ('horas', 'kilometros', 'tiempo') AND estado IN ('pendiente', 'vista') THEN 1 ELSE 0 END) AS criticas_unidades,
            SUM(CASE WHEN tipo_alerta = 'herramienta_pendiente' AND estado = 'atendida' THEN 1 ELSE 0 END) AS herramientas_recuperadas,
            SUM(CASE WHEN tipo_alerta = 'stock_bajo' AND estado = 'atendida' THEN 1 ELSE 0 END) AS refacciones_reabastecidas,
            SUM(CASE WHEN tipo_alerta IN ('horas', 'kilometros', 'tiempo') AND estado = 'atendida' THEN 1 ELSE 0 END) AS mantenimientos_completados,
            COALESCE(AVG(CASE WHEN estado = 'atendida' AND fecha_atendida IS NOT NULL THEN TIMESTAMPDIFF(HOUR, fecha_alerta, fecha_atendida) END), 0) AS avg_res,
            COALESCE(AVG(CASE WHEN estado IN ('pendiente', 'vista') THEN TIMESTAMPDIFF(HOUR, fecha_alerta, NOW()) END), 0) AS avg_open
        FROM alertas WHERE id_centro = :id_centro";
        
        $stmtAlertas = $pdo->prepare($sqlAlertas);
        $stmtAlertas->execute([':id_centro' => $idCentro]);
        $kpiAlertas = $stmtAlertas->fetch(PDO::FETCH_ASSOC) ?: [];

        $stmtAN = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE id_centro = :id_centro AND estado_resolucion = 'pendiente'");
        $stmtAN->execute([':id_centro' => $idCentro]);
        $activasNotifs = (int)$stmtAN->fetchColumn();

        $stmtRN = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE id_centro = :id_centro AND estado_resolucion = 'resuelta'");
        $stmtRN->execute([':id_centro' => $idCentro]);
        $resueltasNotifs = (int)$stmtRN->fetchColumn();

        $stmtSA = $pdo->prepare("SELECT COUNT(*) FROM refacciones WHERE id_centro = :id_centro AND stock_actual = 0 AND estado = 'activa'");
        $stmtSA->execute([':id_centro' => $idCentro]);
        $criticasStockAgotado = (int)$stmtSA->fetchColumn();

        $stmtSB = $pdo->prepare("SELECT COUNT(*) FROM refacciones WHERE id_centro = :id_centro AND stock_actual > 0 AND stock_actual <= stock_minimo AND estado = 'activa'");
        $stmtSB->execute([':id_centro' => $idCentro]);
        $criticasStockBajo = (int)$stmtSB->fetchColumn();

        $stmtH = $pdo->prepare("SELECT COUNT(*) FROM herramientas WHERE id_centro = :id_centro AND estado IN ('extraviada', 'danada')");
        $stmtH->execute([':id_centro' => $idCentro]);
        $criticasHerramientas = (int)$stmtH->fetchColumn();

        $activasAlertas = (int)($kpiAlertas['activas_alertas'] ?? 0);
        $resueltasAlertas = (int)($kpiAlertas['resueltas_alertas'] ?? 0);
        $criticasUnidades = (int)($kpiAlertas['criticas_unidades'] ?? 0);

        $totalActivas = max($activasAlertas, $activasNotifs);
        $totalResueltas = max($resueltasAlertas, $resueltasNotifs);
        $totalCriticas = $criticasStockAgotado + $criticasStockBajo + $criticasHerramientas + $criticasUnidades;

        $avgRes = (float)($kpiAlertas['avg_res'] ?? 0);
        $avgOpen = (float)($kpiAlertas['avg_open'] ?? 0);

        $totalGeneral = $totalActivas + $totalResueltas;
        $porcentajeCumplimiento = $totalGeneral > 0 ? round(($totalResueltas / $totalGeneral) * 100, 1) : 100.0;

        return [
            'alertas_activas' => $totalActivas,
            'alertas_criticas' => $totalCriticas,
            'alertas_resueltas' => $totalResueltas,
            'tiempo_promedio_resolucion_horas' => round($avgRes, 1),
            'porcentaje_cumplimiento' => $porcentajeCumplimiento,
            'tiempo_promedio_abierto_horas' => round($avgOpen, 1),
            'herramientas_recuperadas' => (int)($kpiAlertas['herramientas_recuperadas'] ?? 0),
            'refacciones_reabastecidas' => (int)($kpiAlertas['refacciones_reabastecidas'] ?? 0),
            'mantenimientos_completados' => (int)($kpiAlertas['mantenimientos_completados'] ?? 0),
        ];
    } catch (\Throwable $e) {
        error_log("Error calculando KPIs: " . $e->getMessage());
        return [
            'alertas_activas' => 0,
            'alertas_criticas' => 0,
            'alertas_resueltas' => 0,
            'tiempo_promedio_resolucion_horas' => 0,
            'porcentaje_cumplimiento' => 100,
            'tiempo_promedio_abierto_horas' => 0,
            'herramientas_recuperadas' => 0,
            'refacciones_reabastecidas' => 0,
            'mantenimientos_completados' => 0,
        ];
    }
}

function centroVerificarPropiedadItem(PDO $pdo, int $idCentro, $id, string $fuente): bool
{
    if ($idCentro <= 0) {
        return false;
    }

    if ($fuente === 'stock_virtual' || (is_string($id) && str_starts_with((string)$id, 'stock_'))) {
        $idRef = is_string($id) ? (int)str_replace('stock_', '', $id) : (int)$id;
        if ($idRef <= 0) return false;
        $st = $pdo->prepare("SELECT 1 FROM refacciones WHERE id_refaccion = ? AND id_centro = ? LIMIT 1");
        $st->execute([$idRef, $idCentro]);
        return (bool)$st->fetchColumn();
    }

    if ($fuente === 'alerta' || (is_string($id) && str_starts_with((string)$id, 'alert_'))) {
        $idAlerta = is_string($id) ? (int)str_replace('alert_', '', $id) : (int)$id;
        if ($idAlerta <= 0) return false;
        $st = $pdo->prepare("SELECT 1 FROM alertas WHERE id_alerta = ? AND id_centro = ? LIMIT 1");
        $st->execute([$idAlerta, $idCentro]);
        return (bool)$st->fetchColumn();
    }

    $idNotif = is_string($id) ? (int)str_replace('notif_', '', $id) : (int)$id;
    if ($idNotif <= 0) return false;
    $st = $pdo->prepare("SELECT 1 FROM notificaciones WHERE id_notificacion = ? AND id_centro = ? LIMIT 1");
    $st->execute([$idNotif, $idCentro]);
    return (bool)$st->fetchColumn();
}

function centroCombinarEstadoVisual(string $visA, string $visB): string
{
    $rank = [
        'no_leida'  => 1,
        'leida'     => 2,
        'ignorada'  => 3,
        'archivada' => 4,
    ];
    $rA = $rank[$visA] ?? 1;
    $rB = $rank[$visB] ?? 1;
    return $rA >= $rB ? $visA : $visB;
}

function centroComputarClaveDedup(array $item): ?string
{
    $mod = $item['modulo_destino'] ?? $item['modulo'] ?? null;
    $tipo = strtolower((string)($item['tipo'] ?? $item['tipo_alerta'] ?? ''));
    $titulo = (string)($item['titulo'] ?? '');
    $meta = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
    $esResuelta = (($item['estado_resolucion'] ?? 'pendiente') === 'resuelta');

    if ($tipo === 'prestamo_vencido' || !empty($meta['id_prestamo']) || stripos($titulo, 'Préstamo vencido:') === 0) {
        $idPrestamo = (int)($meta['id_prestamo'] ?? $item['raw_id_relacionado'] ?? 0);
        if ($idPrestamo > 0) {
            return 'prestamo_' . $idPrestamo;
        }
        $idH = (int)($item['id_herramienta'] ?? $item['id_relacionado'] ?? 0);
        return 'prestamo_h_' . $idH . ($esResuelta ? ('_' . substr((string)($item['fecha'] ?? ''), 0, 13)) : '');
    }

    $rel = $item['id_relacionado'] ?? $item['id_herramienta'] ?? $item['id_refaccion'] ?? $item['id_unidad'] ?? null;
    if ($mod && $rel) {
        $sub = in_array($tipo, ['horas', 'kilometros', 'tiempo'], true) ? ('_prev_' . $tipo) : '';
        if ($esResuelta) {
            $bucket = substr((string)($item['fecha_resolucion'] ?? $item['fecha'] ?? ''), 0, 13);
            return $mod . '_' . $rel . $sub . '_res_' . $bucket;
        }
        return $mod . '_' . $rel . $sub;
    }

    return null;
}

function centroResolverClavesPareadas(PDO $pdo, int $idCentro, $id, string $fuente): array
{
    $targets = [];

    if ($fuente === 'stock_virtual' || (is_string($id) && str_starts_with((string)$id, 'stock_'))) {
        $clave = is_string($id) ? (string)$id : centroClaveStock((int)$id);
        $targets[$clave] = ['clave' => $clave, 'tipo_origen' => 'stock_virtual', 'id_alerta' => null];
        return array_values($targets);
    }

    if ($fuente === 'alerta' || (is_string($id) && str_starts_with((string)$id, 'alert_'))) {
        $idAlerta = is_string($id) ? (int)str_replace('alert_', '', $id) : (int)$id;
        $claveA = centroClaveAlerta($idAlerta);
        $targets[$claveA] = ['clave' => $claveA, 'tipo_origen' => 'alerta', 'id_alerta' => $idAlerta];

        $stA = $pdo->prepare("SELECT id_alerta, tipo_alerta, titulo, modulo_destino, id_relacionado, id_unidad, id_refaccion, id_herramienta
                              FROM alertas WHERE id_alerta = ? AND id_centro = ? LIMIT 1");
        $stA->execute([$idAlerta, $idCentro]);
        $rowA = $stA->fetch(PDO::FETCH_ASSOC);
        if ($rowA) {
            $esLoan = stripos((string)($rowA['titulo'] ?? ''), 'Préstamo vencido:') === 0;
            if ($esLoan && !empty($rowA['id_herramienta'])) {
                $idPrestamo = (int)($rowA['id_relacionado'] ?? 0);
                $stN = $pdo->prepare("SELECT id_notificacion, metadata FROM notificaciones
                                      WHERE id_centro = ? AND modulo_destino = 'herramientas' AND id_relacionado = ? AND tipo = 'prestamo_vencido'");
                $stN->execute([$idCentro, (int)$rowA['id_herramienta']]);
                while ($rn = $stN->fetch(PDO::FETCH_ASSOC)) {
                    $m = is_string($rn['metadata'] ?? null) ? (json_decode($rn['metadata'], true) ?: []) : [];
                    if ($idPrestamo <= 0 || (int)($m['id_prestamo'] ?? 0) === $idPrestamo || (int)$rowA['id_herramienta'] === $idPrestamo) {
                        $ck = 'notif_' . (int)$rn['id_notificacion'];
                        $targets[$ck] = ['clave' => $ck, 'tipo_origen' => 'notificacion', 'id_alerta' => null];
                    }
                }
            } else {
                list($modA, $entIdA) = centroResolverModulo($rowA);
                if ($modA && $entIdA) {
                    $stN = $pdo->prepare("SELECT id_notificacion FROM notificaciones
                                          WHERE id_centro = ? AND modulo_destino = ? AND id_relacionado = ? AND tipo != 'prestamo_vencido'");
                    $stN->execute([$idCentro, $modA, (int)$entIdA]);
                    while ($rn = $stN->fetch(PDO::FETCH_ASSOC)) {
                        $ck = 'notif_' . (int)$rn['id_notificacion'];
                        $targets[$ck] = ['clave' => $ck, 'tipo_origen' => 'notificacion', 'id_alerta' => null];
                    }
                }
            }
        }
        return array_values($targets);
    }

    $idNotif = is_string($id) ? (int)str_replace('notif_', '', $id) : (int)$id;
    $claveN = 'notif_' . $idNotif;
    $targets[$claveN] = ['clave' => $claveN, 'tipo_origen' => 'notificacion', 'id_alerta' => null];

    $stN = $pdo->prepare("SELECT id_notificacion, tipo, modulo_destino, id_relacionado, metadata
                          FROM notificaciones WHERE id_notificacion = ? AND id_centro = ? LIMIT 1");
    $stN->execute([$idNotif, $idCentro]);
    $rowN = $stN->fetch(PDO::FETCH_ASSOC);
    if ($rowN && !empty($rowN['modulo_destino']) && !empty($rowN['id_relacionado'])) {
        $modN = (string)$rowN['modulo_destino'];
        $relN = (int)$rowN['id_relacionado'];
        $metaN = is_string($rowN['metadata'] ?? null) ? (json_decode($rowN['metadata'], true) ?: []) : [];

        if (($rowN['tipo'] ?? '') === 'prestamo_vencido') {
            $idPrest = (int)($metaN['id_prestamo'] ?? 0);
            $stA = $pdo->prepare("SELECT id_alerta, id_relacionado FROM alertas
                                  WHERE id_centro = ? AND id_herramienta = ? AND titulo LIKE 'Préstamo vencido:%'");
            $stA->execute([$idCentro, $relN]);
            while ($ra = $stA->fetch(PDO::FETCH_ASSOC)) {
                if ($idPrest <= 0 || (int)$ra['id_relacionado'] === $idPrest || (int)$ra['id_relacionado'] === $relN) {
                    $idA = (int)$ra['id_alerta'];
                    $ck = centroClaveAlerta($idA);
                    $targets[$ck] = ['clave' => $ck, 'tipo_origen' => 'alerta', 'id_alerta' => $idA];
                }
            }
        } else {
            $colMap = ['unidades' => 'id_unidad', 'refacciones' => 'id_refaccion', 'herramientas' => 'id_herramienta'];
            if (isset($colMap[$modN])) {
                $col = $colMap[$modN];
                $stA = $pdo->prepare("SELECT id_alerta FROM alertas
                                      WHERE id_centro = ? AND {$col} = ? AND titulo NOT LIKE 'Préstamo vencido:%'");
                $stA->execute([$idCentro, $relN]);
                while ($ra = $stA->fetch(PDO::FETCH_ASSOC)) {
                    $idA = (int)$ra['id_alerta'];
                    $ck = centroClaveAlerta($idA);
                    $targets[$ck] = ['clave' => $ck, 'tipo_origen' => 'alerta', 'id_alerta' => $idA];
                }
            }
        }
    }

    return array_values($targets);
}

function centroMarcarLeida(PDO $pdo, array $user, $id, string $fuente): bool
{
    require_once __DIR__ . '/mongo_client.php';
    $idUsuario = (int)$user['id_usuario'];
    $nombreUsuario = (string)($user['nombre'] ?? 'Usuario');
    $idCentro = (int)getCentroContext($user);

    if (!centroVerificarPropiedadItem($pdo, $idCentro, $id, $fuente)) {
        return false;
    }

    $inTransaction = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $inTransaction = true;
    }

    try {
        $targets = centroResolverClavesPareadas($pdo, $idCentro, $id, $fuente);
        foreach ($targets as $t) {
            centroUpsertEstadoUsuario($pdo, $idUsuario, $t['clave'], 'leida', $t['tipo_origen'], $t['id_alerta']);
        }

        if ($fuente === 'stock_virtual' || (is_string($id) && str_starts_with((string)$id, 'stock_'))) {
            if ($inTransaction && $pdo->inTransaction()) $pdo->commit();
            return true;
        }

        if ($fuente === 'alerta' || (is_string($id) && str_starts_with((string)$id, 'alert_'))) {
            $idAlerta = is_string($id) ? (int)str_replace('alert_', '', $id) : (int)$id;
            if ($inTransaction && $pdo->inTransaction()) $pdo->commit();
            SigmurhMongo::registrarLecturaNotificacion($pdo, $idCentro, $idUsuario, $nombreUsuario, null, $idAlerta);
            return true;
        }

        $idNotif = is_string($id) ? (int)str_replace('notif_', '', $id) : (int)$id;
        $stmtOnlyUser = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE id_notificacion = :id AND id_usuario = :id_usuario AND id_centro = :id_centro");
        $stmtOnlyUser->execute([':id' => $idNotif, ':id_usuario' => $idUsuario, ':id_centro' => $idCentro]);
        if ($inTransaction && $pdo->inTransaction()) $pdo->commit();
        SigmurhMongo::registrarLecturaNotificacion($pdo, $idCentro, $idUsuario, $nombreUsuario, $idNotif, null);
        return true;
    } catch (\Throwable $ex) {
        if ($inTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

function centroMarcarTodasLeidas(PDO $pdo, array $user): void
{
    $idCentro = getCentroContext($user);
    $inTransaction = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $inTransaction = true;
    }

    try {
        $items = centroObtenerItems($pdo, $user, false);
        foreach ($items as $item) {
            if (($item['estado_visual'] ?? '') === 'no_leida' && ($item['estado_resolucion'] ?? '') === 'pendiente') {
                $idUsuario = (int)$user['id_usuario'];
                $id = $item['id'];
                $fuente = $item['fuente'];

                $targets = centroResolverClavesPareadas($pdo, (int)$idCentro, $id, $fuente);
                foreach ($targets as $t) {
                    centroUpsertEstadoUsuario($pdo, $idUsuario, $t['clave'], 'leida', $t['tipo_origen'], $t['id_alerta']);
                }
                if ($fuente === 'notificacion' && is_numeric($id)) {
                    $stmtOnlyUser = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE id_notificacion = :id AND id_usuario = :id_usuario AND id_centro = :id_centro");
                    $stmtOnlyUser->execute([':id' => (int)$id, ':id_usuario' => $idUsuario, ':id_centro' => $idCentro]);
                }
            }
        }
        if ($inTransaction && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (\Throwable $ex) {
        if ($inTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

function centroItemNormalizado(array $base): array
{
    [$modulo, $idRel] = centroResolverModulo($base);
    $tipo = strtolower((string)($base['tipo_alerta'] ?? $base['tipo'] ?? 'general'));
    $estadoVisual = $base['estado_visual'] ?? 'no_leida';
    $estadoResolucion = $base['estado_resolucion'] ?? 'pendiente';

    $gravData = centroCalcularGravedad($base);

    $fechaCreacion = $base['fecha'] ?? $base['fecha_creacion'] ?? $base['fecha_alerta'] ?? date('Y-m-d H:i:s');
    $fechaResolucion = $base['fecha_atendida'] ?? $base['fecha_resolucion'] ?? null;
    $tiempoAbiertoHoras = null;
    if ($fechaResolucion && $fechaCreacion) {
        $tiempoAbiertoHoras = round((strtotime((string)$fechaResolucion) - strtotime((string)$fechaCreacion)) / 3600, 1);
    } elseif ($fechaCreacion) {
        $tiempoAbiertoHoras = round((time() - strtotime((string)$fechaCreacion)) / 3600, 1);
    }

    $metadata = $base['metadata'] ?? [];
    if (!is_array($metadata)) {
        $metadata = json_decode((string)$metadata, true) ?: [];
    }

    // Inyectar campos contractuales de la alerta dentro de metadata
    $metadata['prioridad'] = $gravData['prioridad_critica'];
    $metadata['prioridad_critica'] = $gravData['prioridad_critica'];
    $metadata['gravedad'] = $gravData['gravedad'];
    $metadata['etiqueta_gravedad'] = $gravData['etiqueta_gravedad'];
    $metadata['tipo'] = $tipo;
    $metadata['tipo_alerta'] = $tipo;
    $metadata['mensaje'] = $base['mensaje'] ?? $base['descripcion'] ?? '';
    $metadata['descripcion'] = $base['descripcion'] ?? $base['mensaje'] ?? '';

    return [
        'id' => $base['id'],
        'fuente' => $base['fuente'],
        'titulo' => $base['titulo'] ?? 'Alerta',
        'mensaje' => $base['mensaje'] ?? $base['descripcion'] ?? '',
        'descripcion' => $base['descripcion'] ?? $base['mensaje'] ?? '',
        'fecha' => $fechaCreacion,
        'fecha_resolucion' => $fechaResolucion,
        'tiempo_abierto_horas' => $tiempoAbiertoHoras,
        'tipo' => $tipo,
        'tipo_alerta' => $tipo,
        'estado_visual' => $estadoVisual,
        'estado_resolucion' => $estadoResolucion,
        'modulo' => $modulo,
        'modulo_destino' => $modulo,
        'id_relacionado' => $idRel,
        'url_resolver' => centroBuildDestinoUrl($modulo, $idRel, $tipo),
        'entidad' => $base['entidad'] ?? null,
        'metadata' => $metadata,
        'id_notificacion' => $base['id_notificacion'] ?? null,
        'id_alerta' => $base['id_alerta'] ?? null,
        'leido' => $estadoVisual === 'leida' ? 1 : 0,
        'leida' => $estadoVisual === 'leida' ? 1 : 0,
        'prioridad' => $gravData['prioridad_critica'],
        'prioridad_critica' => $gravData['prioridad_critica'],
        'gravedad' => $gravData['gravedad'],
        'etiqueta_gravedad' => $gravData['etiqueta_gravedad'],
        'quien_resolvio' => $base['quien_resolvio'] ?? $base['responsable_nombre'] ?? $base['operador_nombre'] ?? 'Administrador',
    ];
}

function centroObtenerItems(PDO $pdo, array $user, $soloActivasOrFiltro = true): array
{
    $filtro = 'activas';
    if (is_string($soloActivasOrFiltro)) {
        $filtro = $soloActivasOrFiltro;
    } elseif ($soloActivasOrFiltro === false) {
        $filtro = 'todas';
    }

    $idCentro = getCentroContext($user);
    if ($idCentro === null || (int)$idCentro <= 0) {
        return [];
    }
    $idUsuario = (int)$user['id_usuario'];
    $rolUsuarioNorm = strtolower(trim((string)($user['rol'] ?? '')));
    $esRolOperativo = in_array($rolUsuarioNorm, ['administrador', 'administrador_sistema', 'mecanico'], true) ? 1 : 0;
    $esAdminSistema = $rolUsuarioNorm === 'administrador_sistema' ? 1 : 0;
    $estadosUsuario = centroGetEstadosUsuario($pdo, $idUsuario);
    $items = [];

    // Query para notificaciones del centro activo únicamente y para roles autorizados
    $sqlNotifs = "SELECT n.*, u_target.nombre AS usuario_destino_nombre
        FROM notificaciones n
        LEFT JOIN usuarios u_target ON n.id_usuario = u_target.id_usuario
        WHERE n.id_centro = :id_centro
          AND ((n.id_usuario = :id_usuario)
           OR (:es_operativo_1 = 1 AND n.rol_destino = :rol)
           OR (:es_admin_sys = 1 AND n.rol_destino IN ('administrador', 'mecanico'))
           OR (:es_operativo_2 = 1 AND n.id_usuario IS NULL AND n.rol_destino IS NULL))";

    if ($filtro === 'activas' || $filtro === 'criticas') {
        $sqlNotifs .= " AND n.estado_resolucion = 'pendiente'";
    } elseif ($filtro === 'resueltas') {
        $sqlNotifs .= " AND n.estado_resolucion = 'resuelta'";
    }

    $sqlNotifs .= " ORDER BY n.fecha_creacion DESC LIMIT 80";

    $stmt = $pdo->prepare($sqlNotifs);
    $stmt->execute([
        ':id_centro'      => $idCentro,
        ':id_usuario'     => $idUsuario,
        ':rol'            => $rolUsuarioNorm,
        ':es_operativo_1' => $esRolOperativo,
        ':es_admin_sys'   => $esAdminSistema,
        ':es_operativo_2' => $esRolOperativo,
    ]);
    $notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($notifs as $n) {
        $resolucion = ($n['estado_resolucion'] ?? 'pendiente') === 'resuelta' ? 'resuelta' : 'pendiente';
        $clave = 'notif_' . $n['id_notificacion'];
        $meta = $n['metadata'] ?? null;
        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?: [];
        }
        $visual = centroMapEstadoVisualNotificacion($n['leido'] ?? 0, $estadosUsuario[$clave] ?? null, $n['id_usuario'] ? (int)$n['id_usuario'] : null, $idUsuario);

        $row = array_merge($n, [
            'metadata' => $meta,
            'id_refaccion' => $meta['id_refaccion'] ?? null,
            'id_unidad' => $meta['id_unidad'] ?? null,
            'id_herramienta' => $meta['id_herramienta'] ?? null,
        ]);
        $norm = centroItemNormalizado([
            'id' => (int)$n['id_notificacion'],
            'id_notificacion' => (int)$n['id_notificacion'],
            'fuente' => 'notificacion',
            'titulo' => $n['titulo'],
            'mensaje' => $n['mensaje'],
            'descripcion' => $n['mensaje'],
            'fecha' => $n['fecha_creacion'],
            'tipo' => $n['tipo'] ?? 'general',
            'modulo_destino' => $n['modulo_destino'] ?? null,
            'id_relacionado' => $n['id_relacionado'] ?? null,
            'estado_visual' => $visual,
            'estado_resolucion' => $resolucion,
            'entidad' => $n['usuario_destino_nombre'] ?? 'Sistema',
            'metadata' => $meta,
        ] + $row);
        $norm['raw_id_relacionado'] = $n['id_relacionado'] ?? null;
        $norm['id_herramienta'] = $row['id_herramienta'] ?? null;
        $norm['id_refaccion'] = $row['id_refaccion'] ?? null;
        $norm['id_unidad'] = $row['id_unidad'] ?? null;

        $items[] = $norm;
    }

    if (in_array($user['rol'], ['administrador', 'administrador_sistema', 'mecanico'], true)) {
        $sqlAlertas = "SELECT a.*,
                u.nombre_unidad, u.numero_economico, u.placas AS unidad_placas,
                u.marca AS unidad_marca, u.modelo AS unidad_modelo, NULL AS unidad_anio,
                u.tipo_unidad AS unidad_tipo, u.tipo_control AS unidad_tipo_control,
                u.motor AS unidad_motor, u.numero_motor AS unidad_numero_motor,
                u.estado AS unidad_estado, u.horas_actuales AS unidad_horometro,
                u.foto AS unidad_foto,
                sm_u.kilometraje AS unidad_kilometraje,
                sm_u.proximo_servicio_horas AS unidad_prox_horometro,
                sm_u.proximo_servicio_km AS unidad_prox_km,
                emp_assigned.operador_nombre,
                emp_assigned.responsable_nombre,

                r.nombre AS refaccion_nombre, r.numero_parte AS refaccion_numero_parte,
                r.numero_interno AS refaccion_numero_interno, r.marca AS refaccion_marca,
                r.ubicacion AS refaccion_ubicacion, r.descripcion AS refaccion_descripcion,
                r.stock_actual AS refaccion_stock_actual, r.stock_minimo AS refaccion_stock_minimo,
                r.fecha_registro AS refaccion_fecha_registro, r.fecha_actualizacion AS refaccion_fecha_actualizacion,
                r.estado AS refaccion_estado,
                cat.nombre AS refaccion_categoria, r.unidad_medida AS refaccion_unidad_medida, c.nombre AS nombre_centro,

                h.nombre AS herramienta_nombre, CONCAT('HERR-', h.id_herramienta) AS herramienta_codigo,
                h.medida AS herramienta_medida, h.marca AS herramienta_marca,
                h.ubicacion AS herramienta_ubicacion, h.descripcion AS herramienta_descripcion,
                h.estado AS herramienta_estado,
                h.fecha_registro AS herramienta_fecha_registro, h.fecha_actualizacion AS herramienta_fecha_actualizacion,
                cat_h.nombre AS herramienta_categoria,
                e_h.nombre AS herramienta_empleado_nombre,
                e_h.id_empleado AS herramienta_empleado_numero,
                e_h.puesto AS herramienta_empleado_area,
                ue_h.nombre AS herramienta_usuario_presto,
                ur_h.nombre AS herramienta_usuario_recibio,
                ph_h.fecha_prestamo AS herramienta_fecha_prestamo,
                ph_h.fecha_devolucion AS herramienta_fecha_devolucion,
                COALESCE(ph_h.observaciones_devolucion, ph_h.observaciones_prestamo) AS herramienta_observaciones
            FROM alertas a
            LEFT JOIN unidades u ON u.id_unidad = a.id_unidad
            LEFT JOIN (
                SELECT sm1.id_unidad, sm1.kilometraje, sm1.proximo_servicio_horas, sm1.proximo_servicio_km
                FROM servicios_mecanicos sm1
                INNER JOIN (
                    SELECT id_unidad, MAX(id_servicio) AS max_id
                    FROM servicios_mecanicos
                    GROUP BY id_unidad
                ) sm2 ON sm1.id_servicio = sm2.max_id
            ) sm_u ON sm_u.id_unidad = a.id_unidad
            LEFT JOIN (
                SELECT sub_eu.id_unidad,
                    MAX(CASE WHEN sub_e.puesto LIKE '%operador%' OR sub_e.puesto LIKE '%chofer%' THEN sub_e.nombre END) AS operador_nombre,
                    MAX(CASE WHEN sub_e.puesto NOT LIKE '%operador%' AND sub_e.puesto NOT LIKE '%chofer%' THEN sub_e.nombre END) AS responsable_nombre
                FROM empleado_unidades sub_eu
                INNER JOIN empleados sub_e ON sub_e.id_empleado = sub_eu.id_empleado
                WHERE sub_e.estado = 'activo'
                GROUP BY sub_eu.id_unidad
            ) emp_assigned ON emp_assigned.id_unidad = a.id_unidad
            LEFT JOIN refacciones r ON r.id_refaccion = a.id_refaccion
            LEFT JOIN categorias_refacciones cat ON cat.id_categoria_refaccion = r.id_categoria_refaccion
            LEFT JOIN herramientas h ON h.id_herramienta = a.id_herramienta
            LEFT JOIN categorias_herramientas cat_h ON cat_h.id_categoria_herramienta = h.id_categoria_herramienta
            LEFT JOIN (
                SELECT p1.*
                FROM prestamos_herramientas p1
                INNER JOIN (
                    SELECT id_herramienta, MAX(id_prestamo) AS max_id
                    FROM prestamos_herramientas
                    GROUP BY id_herramienta
                ) p2 ON p1.id_prestamo = p2.max_id
            ) ph_h ON ph_h.id_herramienta = a.id_herramienta
            LEFT JOIN empleados e_h ON e_h.id_empleado = ph_h.id_empleado
            LEFT JOIN usuarios ue_h ON ue_h.id_usuario = ph_h.id_usuario_entrega
            LEFT JOIN usuarios ur_h ON ur_h.id_usuario = ph_h.id_usuario_recibe
            LEFT JOIN centros c ON c.id_centro = a.id_centro
            WHERE a.id_centro = :id_centro
              AND a.tipo_alerta NOT IN ('horas', 'kilometros', 'tiempo')";

        if ($filtro === 'activas' || $filtro === 'criticas') {
            $sqlAlertas .= " AND a.estado NOT IN ('atendida', 'cancelada')";
        } elseif ($filtro === 'resueltas') {
            $sqlAlertas .= " AND a.estado IN ('atendida', 'cancelada')";
        }

        $sqlAlertas .= " ORDER BY a.fecha_alerta DESC, a.id_alerta DESC LIMIT 80";
        $stmtAlertas = $pdo->prepare($sqlAlertas);
        $stmtAlertas->execute([':id_centro' => $idCentro]);
        $alertas = $stmtAlertas->fetchAll(PDO::FETCH_ASSOC);

        foreach ($alertas as $a) {
            $clave = centroClaveAlerta((int)$a['id_alerta']);
            $visual = centroMapEstadoVisualAlerta($a['estado'], $estadosUsuario[$clave] ?? null);
            $esLoanAlerta = stripos((string)($a['titulo'] ?? ''), 'Préstamo vencido:') === 0;
            $tipoEfectivoA = $esLoanAlerta ? 'prestamo_vencido' : $a['tipo_alerta'];

            $entidad = $a['nombre_unidad']
                ? trim($a['nombre_unidad'] . ' ' . ($a['numero_economico'] ?? ''))
                : ($a['refaccion_nombre'] ?? $a['herramienta_nombre'] ?? null);

            $norm = centroItemNormalizado([
                'id'              => 'alert_' . $a['id_alerta'],
                'id_alerta'       => (int)$a['id_alerta'],
                'fuente'          => 'alerta',
                'titulo'          => $a['titulo'] ?: 'Alerta operativa',
                'mensaje'         => $a['mensaje'] ?: $a['descripcion'],
                'descripcion'     => $a['descripcion'] ?: $a['mensaje'],
                'fecha'           => $a['fecha_alerta'],
                'fecha_atendida'  => $a['fecha_atendida'],
                'tipo_alerta'     => $tipoEfectivoA,
                'tipo'            => $tipoEfectivoA,
                'id_unidad'       => $a['id_unidad'],
                'id_refaccion'    => $a['id_refaccion'],
                'id_herramienta'  => $a['id_herramienta'],
                'modulo_destino'  => $a['modulo_destino'] ?? ($a['id_unidad'] ? 'unidades' : null),
                'id_relacionado'  => $a['id_relacionado'] ?? $a['id_unidad'] ?? null,
                'estado_visual'   => $visual,
                'estado_resolucion' => centroMapResolucionAlerta($a['estado']),
                'entidad'         => $entidad,
                'quien_resolvio'  => $a['responsable_nombre'] ?? $a['operador_nombre'] ?? 'Administrador',
                'metadata'        => [
                    'id_unidad'            => $a['id_unidad'],
                    'numero_economico'     => $a['numero_economico'] ?? '—',
                    'placas'               => $a['unidad_placas'] ?? '—',
                    'nombre_unidad'        => $a['nombre_unidad'] ?? '—',
                    'marca'                => $a['unidad_marca'] ?? $a['refaccion_marca'] ?? $a['herramienta_marca'] ?? '—',
                    'modelo'               => $a['unidad_modelo'] ?? $a['herramienta_medida'] ?? '—',
                    'anio'                 => $a['unidad_anio'] ?? '—',
                    'tipo_unidad'          => $a['unidad_tipo'] ?? '—',
                    'tipo_control'         => $a['unidad_tipo_control'] ?? '—',
                    'motor'                => $a['unidad_motor'] ?? '—',
                    'numero_motor'         => $a['unidad_numero_motor'] ?? '—',
                    'estado_actual'        => $a['unidad_estado'] ?? $a['herramienta_estado'] ?? $a['refaccion_estado'] ?? '—',
                    'horometro_actual'     => $a['unidad_horometro'] !== null ? (float)$a['unidad_horometro'] : null,
                    'kilometraje_actual'   => $a['unidad_kilometraje'] !== null ? (float)$a['unidad_kilometraje'] : null,
                    'proximo_horometro_servicio' => $a['unidad_prox_horometro'] !== null ? (float)$a['unidad_prox_horometro'] : null,
                    'proximo_kilometraje_servicio' => $a['unidad_prox_km'] !== null ? (float)$a['unidad_prox_km'] : null,
                    'horas_restantes'      => ($a['unidad_prox_horometro'] !== null && $a['unidad_horometro'] !== null) ? ((float)$a['unidad_prox_horometro'] - (float)$a['unidad_horometro']) : null,
                    'kms_restantes'        => ($a['unidad_prox_km'] !== null && $a['unidad_kilometraje'] !== null) ? ((float)$a['unidad_prox_km'] - (float)$a['unidad_kilometraje']) : null,
                    'kilometros_restantes' => ($a['unidad_prox_km'] !== null && $a['unidad_kilometraje'] !== null) ? ((float)$a['unidad_prox_km'] - (float)$a['unidad_kilometraje']) : null,
                    'responsable_asignado' => $a['responsable_nombre'] ?? 'Sin asignar',
                    'operador_asignado'    => $a['operador_nombre'] ?? 'Sin asignar',
                    'foto'                 => $a['unidad_foto'] ?? null,

                    'id_refaccion'         => $a['id_refaccion'],
                    'id_herramienta'       => $a['id_herramienta'],
                    'id_prestamo'          => ($esLoanAlerta && !empty($a['id_relacionado'])) ? (int)$a['id_relacionado'] : null,
                    'numero_interno'       => $a['refaccion_numero_interno'] ?? $a['refaccion_numero_parte'] ?? $a['herramienta_codigo'] ?? null,
                    'numero_parte'         => $a['refaccion_numero_parte'] ?? null,
                    'codigo'               => $a['herramienta_codigo'] ?? null,
                    'nombre'               => $a['herramienta_nombre'] ?? $a['refaccion_nombre'] ?? $a['nombre_unidad'] ?? null,
                    'categoria'            => $a['refaccion_categoria'] ?? $a['herramienta_categoria'] ?? null,
                    'medida'               => $a['herramienta_medida'] ?? null,
                    'ubicacion'            => $a['refaccion_ubicacion'] ?? $a['herramienta_ubicacion'] ?? null,
                    'observaciones'        => $a['herramienta_observaciones'] ?? $a['herramienta_descripcion'] ?? $a['refaccion_descripcion'] ?? $a['mensaje'] ?? '—',
                    'stock_actual'         => $a['refaccion_stock_actual'] !== null ? (float)$a['refaccion_stock_actual'] : null,
                    'stock_minimo'         => $a['refaccion_stock_minimo'] !== null ? (float)$a['refaccion_stock_minimo'] : null,
                    'fecha_registro'       => $a['refaccion_fecha_registro'] ?? $a['herramienta_fecha_registro'] ?? null,
                    'fecha_actualizacion'  => $a['refaccion_fecha_actualizacion'] ?? $a['herramienta_fecha_actualizacion'] ?? null,
                    'estado_inventario'    => $a['refaccion_estado'] ?? $a['herramienta_estado'] ?? null,
                    'estado'               => $a['herramienta_estado'] ?? $a['refaccion_estado'] ?? null,
                    'unidad_medida'        => $a['refaccion_unidad_medida'] ?? null,
                    'unidad'               => $a['refaccion_unidad_medida'] ?? null,
                    'nombre_centro'        => $a['nombre_centro'] ?? null,

                    'responsable'          => $a['herramienta_empleado_nombre'] ?? $a['responsable_nombre'] ?? 'Sin asignar',
                    'responsable_nombre'   => $a['herramienta_empleado_nombre'] ?? $a['responsable_nombre'] ?? 'Sin asignar',
                    'responsable_numero'   => !empty($a['herramienta_empleado_numero']) ? ('EMP-' . str_pad($a['herramienta_empleado_numero'], 3, '0', STR_PAD_LEFT)) : '—',
                    'responsable_area'     => $a['herramienta_empleado_area'] ?? 'Producción',
                    'usuario_presto'       => $a['herramienta_usuario_presto'] ?? '—',
                    'usuario_recibio'      => $a['herramienta_usuario_recibio'] ?? '—',
                    'fecha_prestamo'       => $a['herramienta_fecha_prestamo'] ?? '—',
                    'fecha_devolucion'     => $a['herramienta_fecha_devolucion'] ?? '—',
                    'tipo_incidente'       => $tipoEfectivoA,
                ],
            ]);
            $norm['raw_id_relacionado'] = $a['id_relacionado'] ?? null;
            $norm['id_herramienta'] = $a['id_herramienta'] ?? null;
            $norm['id_refaccion'] = $a['id_refaccion'] ?? null;
            $norm['id_unidad'] = $a['id_unidad'] ?? null;

            $items[] = $norm;
        }
    }

    // 1. Deduplicación ANTES del filtrado visual: fusiona pares (alerta, notificacion) de la misma entidad o préstamo
    //    combinando el estado visual individual del usuario para que archivar/ignorar nunca desenmascare el par espejo.
    $dedup = [];
    foreach ($items as $item) {
        $dedupKey = centroComputarClaveDedup($item);
        if ($dedupKey !== null) {
            if (isset($dedup[$dedupKey])) {
                $existing = $dedup[$dedupKey];
                $mergedVisual = centroCombinarEstadoVisual(
                    (string)($existing['estado_visual'] ?? 'no_leida'),
                    (string)($item['estado_visual'] ?? 'no_leida')
                );
                if ($item['fuente'] === 'alerta' && $existing['fuente'] !== 'alerta') {
                    $item['id_notificacion'] = $item['id_notificacion'] ?? $existing['id_notificacion'] ?? null;
                    $item['estado_visual'] = $mergedVisual;
                    $item['leido'] = $mergedVisual === 'leida' ? 1 : 0;
                    $item['leida'] = $mergedVisual === 'leida' ? 1 : 0;
                    $dedup[$dedupKey] = $item;
                } else {
                    $existing['id_notificacion'] = $existing['id_notificacion'] ?? $item['id_notificacion'] ?? null;
                    $existing['id_alerta'] = $existing['id_alerta'] ?? $item['id_alerta'] ?? null;
                    $existing['estado_visual'] = $mergedVisual;
                    $existing['leido'] = $mergedVisual === 'leida' ? 1 : 0;
                    $existing['leida'] = $mergedVisual === 'leida' ? 1 : 0;
                    $dedup[$dedupKey] = $existing;
                }
                continue;
            }
            $dedup[$dedupKey] = $item;
        } else {
            $dedup[] = $item;
        }
    }

    // 2. Aplicar filtrado visual por usuario sobre las tarjetas ya unificadas
    $filtered = [];
    foreach ($dedup as $unified) {
        unset($unified['raw_id_relacionado']);
        $vis = (string)($unified['estado_visual'] ?? 'no_leida');
        if (($filtro === 'activas' || $filtro === 'criticas') && ($vis === 'archivada' || $vis === 'ignorada')) {
            continue;
        }
        if ($filtro === 'archivadas' && $vis !== 'archivada') {
            continue;
        }
        if ($filtro === 'ignoradas' && $vis !== 'ignorada') {
            continue;
        }
        if ($filtro === 'criticas' && ($unified['prioridad_critica'] ?? 6) > 5) {
            continue;
        }
        $filtered[] = $unified;
    }
    $items = $filtered;

    if ($filtro === 'criticas') {
        usort($items, static function ($a, $b) {
            if ($a['prioridad_critica'] !== $b['prioridad_critica']) {
                return $a['prioridad_critica'] <=> $b['prioridad_critica'];
            }
            $ta = strtotime((string)($a['fecha'] ?? '')) ?: 0;
            $tb = strtotime((string)($b['fecha'] ?? '')) ?: 0;
            return $tb <=> $ta;
        });
    } else {
        usort($items, static function ($a, $b) {
            $ta = strtotime((string)($a['fecha'] ?? '')) ?: 0;
            $tb = strtotime((string)($b['fecha'] ?? '')) ?: 0;
            return $tb <=> $ta;
        });
    }

    return array_slice($items, 0, 80);
}

function centroContarNoLeidas(array $items): int
{
    $n = 0;
    foreach ($items as $item) {
        if (($item['estado_visual'] ?? '') === 'no_leida' && ($item['estado_resolucion'] ?? '') === 'pendiente') {
            $n++;
        }
    }
    return $n;
}

function centroArchivar(PDO $pdo, array $user, $id, string $fuente, bool $archivar = true): bool
{
    $idUsuario = (int)$user['id_usuario'];
    $idCentro = (int)getCentroContext($user);
    if (!centroVerificarPropiedadItem($pdo, $idCentro, $id, $fuente)) {
        return false;
    }

    $targets = centroResolverClavesPareadas($pdo, $idCentro, $id, $fuente);
    $delStmt = $pdo->prepare('DELETE FROM alertas_usuario_estado WHERE id_usuario = ? AND clave_alerta = ?');
    foreach ($targets as $t) {
        if ($archivar) {
            centroUpsertEstadoUsuario($pdo, $idUsuario, $t['clave'], 'archivada', $t['tipo_origen'], $t['id_alerta']);
        } else {
            $delStmt->execute([$idUsuario, $t['clave']]);
        }
    }
    return true;
}

function centroIgnorar(PDO $pdo, array $user, $id, string $fuente, bool $ignorar = true): bool
{
    $idUsuario = (int)$user['id_usuario'];
    $idCentro = (int)getCentroContext($user);
    if (!centroVerificarPropiedadItem($pdo, $idCentro, $id, $fuente)) {
        return false;
    }

    $targets = centroResolverClavesPareadas($pdo, $idCentro, $id, $fuente);
    $delStmt = $pdo->prepare('DELETE FROM alertas_usuario_estado WHERE id_usuario = ? AND clave_alerta = ?');
    foreach ($targets as $t) {
        if ($ignorar) {
            centroUpsertEstadoUsuario($pdo, $idUsuario, $t['clave'], 'ignorada', $t['tipo_origen'], $t['id_alerta']);
        } else {
            $delStmt->execute([$idUsuario, $t['clave']]);
        }
    }
    return true;
}

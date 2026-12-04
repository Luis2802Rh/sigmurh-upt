<?php
/**
 * GET /api/services/notificaciones/hibrido_entidad.php
 *
 * SIGMURH — Fase 3: Inspector de Integración SQL (MySQL) + NoSQL (MongoDB Atlas) por Entidad
 * Parámetros GET:
 *   - tipo_entidad: 'refacciones' | 'unidades' | 'herramientas'
 *   - id_entidad: ID entero del registro en MySQL
 *
 * Verifica aislamiento por centro de trabajo (403 si pertenece a otro centro)
 * y retorna en paralelo:
 *   1. El registro transaccional vivo en MySQL (fuente de verdad estructurada) + bitácora SQL reciente.
 *   2. Los documentos vinculados en MongoDB Atlas (eventos_sigmurh y notificaciones).
 */

require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/mongo_client.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);
$idCentro = requireCentroContext($user);

$tipoEntidad = strtolower(trim((string)getQueryParam('tipo_entidad', 'refacciones')));
$idEntidad = (int)getQueryParam('id_entidad', 0);

if (!in_array($tipoEntidad, ['refacciones', 'refaccion', 'unidades', 'unidad', 'herramientas', 'herramienta'], true) || $idEntidad <= 0) {
    errorResponse('Parámetros tipo_entidad e id_entidad válidos son obligatorios.', 422);
}

try {
    $pdo = Database::getConnection();
    $entidadMysql = null;
    $movimientosMysql = [];
    $alertasMysql = [];
    $tipoNorm = 'refacciones';

    if ($tipoEntidad === 'refacciones' || $tipoEntidad === 'refaccion') {
        $tipoNorm = 'refacciones';
        $st = $pdo->prepare("
            SELECT r.*, c.nombre AS nombre_centro, cat.nombre AS categoria_nombre
            FROM refacciones r
            LEFT JOIN centros c ON c.id_centro = r.id_centro
            LEFT JOIN categorias_refacciones cat ON cat.id_categoria_refaccion = r.id_categoria_refaccion
            WHERE r.id_refaccion = :id LIMIT 1
        ");
        $st->execute([':id' => $idEntidad]);
        $entidadMysql = $st->fetch(PDO::FETCH_ASSOC);

        if ($entidadMysql && (int)$entidadMysql['id_centro'] === $idCentro) {
            $stMov = $pdo->prepare("
                SELECT id_movimiento, tipo_movimiento, cantidad, stock_antes, stock_despues, motivo, fecha_movimiento
                FROM movimientos_refacciones
                WHERE id_refaccion = :id AND id_centro = :id_centro
                ORDER BY id_movimiento DESC LIMIT 5
            ");
            $stMov->execute([':id' => $idEntidad, ':id_centro' => $idCentro]);
            $movimientosMysql = $stMov->fetchAll(PDO::FETCH_ASSOC);

            $stAl = $pdo->prepare("
                SELECT id_alerta, tipo_alerta, titulo, estado, fecha_alerta, fecha_atendida
                FROM alertas
                WHERE id_refaccion = :id AND id_centro = :id_centro
                ORDER BY id_alerta DESC LIMIT 5
            ");
            $stAl->execute([':id' => $idEntidad, ':id_centro' => $idCentro]);
            $alertasMysql = $stAl->fetchAll(PDO::FETCH_ASSOC);
        }
    } elseif ($tipoEntidad === 'unidades' || $tipoEntidad === 'unidad') {
        $tipoNorm = 'unidades';
        $st = $pdo->prepare("
            SELECT u.*, c.nombre AS nombre_centro
            FROM unidades u
            LEFT JOIN centros c ON c.id_centro = u.id_centro
            WHERE u.id_unidad = :id LIMIT 1
        ");
        $st->execute([':id' => $idEntidad]);
        $entidadMysql = $st->fetch(PDO::FETCH_ASSOC);

        if ($entidadMysql && (int)$entidadMysql['id_centro'] === $idCentro) {
            $stMov = $pdo->prepare("
                SELECT id_servicio, fecha_servicio, tipo_mantenimiento, concepto, costo_total, horas_trabajo, kilometraje
                FROM servicios_mecanicos
                WHERE id_unidad = :id AND id_centro = :id_centro
                ORDER BY id_servicio DESC LIMIT 5
            ");
            $stMov->execute([':id' => $idEntidad, ':id_centro' => $idCentro]);
            $movimientosMysql = $stMov->fetchAll(PDO::FETCH_ASSOC);

            $stAl = $pdo->prepare("
                SELECT id_alerta, tipo_alerta, titulo, estado, fecha_alerta, fecha_atendida
                FROM alertas
                WHERE id_unidad = :id AND id_centro = :id_centro
                ORDER BY id_alerta DESC LIMIT 5
            ");
            $stAl->execute([':id' => $idEntidad, ':id_centro' => $idCentro]);
            $alertasMysql = $stAl->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        $tipoNorm = 'herramientas';
        $st = $pdo->prepare("
            SELECT h.*, CONCAT('HERR-', h.id_herramienta) AS codigo_unico, c.nombre AS nombre_centro, cat.nombre AS categoria_nombre
            FROM herramientas h
            LEFT JOIN centros c ON c.id_centro = h.id_centro
            LEFT JOIN categorias_herramientas cat ON cat.id_categoria_herramienta = h.id_categoria_herramienta
            WHERE h.id_herramienta = :id LIMIT 1
        ");
        $st->execute([':id' => $idEntidad]);
        $entidadMysql = $st->fetch(PDO::FETCH_ASSOC);

        if ($entidadMysql && (int)$entidadMysql['id_centro'] === $idCentro) {
            $stMov = $pdo->prepare("
                SELECT p.id_prestamo, p.estado, p.fecha_prestamo, p.fecha_devolucion, p.observaciones_prestamo, p.observaciones_devolucion, e.nombre AS empleado_nombre
                FROM prestamos_herramientas p
                LEFT JOIN empleados e ON e.id_empleado = p.id_empleado
                WHERE p.id_herramienta = :id AND p.id_centro = :id_centro
                ORDER BY p.id_prestamo DESC LIMIT 5
            ");
            $stMov->execute([':id' => $idEntidad, ':id_centro' => $idCentro]);
            $movimientosMysql = $stMov->fetchAll(PDO::FETCH_ASSOC);

            $stAl = $pdo->prepare("
                SELECT id_alerta, tipo_alerta, titulo, estado, fecha_alerta, fecha_atendida
                FROM alertas
                WHERE id_herramienta = :id AND id_centro = :id_centro
                ORDER BY id_alerta DESC LIMIT 5
            ");
            $stAl->execute([':id' => $idEntidad, ':id_centro' => $idCentro]);
            $alertasMysql = $stAl->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    if (!$entidadMysql) {
        errorResponse('La entidad solicitada no existe en MySQL.', 404);
    }

    if ((int)$entidadMysql['id_centro'] !== $idCentro) {
        errorResponse('Acceso denegado: la entidad pertenece a otro centro operativo.', 403);
    }

    // Consultar en paralelo los documentos en MongoDB Atlas para esta entidad y centro
    $datosMongo = SigmurhMongo::consultarPorEntidadRelacional($idCentro, $tipoNorm, $idEntidad, 25);

    successResponse('Consulta híbrida SQL + NoSQL ejecutada correctamente.', [
        'tipo_entidad' => $tipoNorm,
        'id_entidad'   => $idEntidad,
        'id_centro'    => $idCentro,
        'mysql_transaccional' => [
            'fuente'              => 'MySQL / MariaDB (sistema_mantenimiento)',
            'rol_arquitectura'    => 'Fuente de verdad transaccional e inventario físico',
            'registro_entidad'    => $entidadMysql,
            'historial_sql'       => $movimientosMysql,
            'alertas_relacionales'=> $alertasMysql,
        ],
        'mongodb_documental' => [
            'fuente'              => 'MongoDB Atlas (' . ((SigmurhMongo::getConfig()['database'] ?? '') !== '' ? SigmurhMongo::getConfig()['database'] : 'modo opcional desconectado') . ')',
            'rol_arquitectura'    => 'Eventos semiestructurados, auditoría flexible y notificaciones omnicanal',
            'conectado'           => $datosMongo['connected'],
            'total_eventos'       => count($datosMongo['eventos']),
            'eventos_sigmurh'     => $datosMongo['eventos'],
            'total_notificaciones'=> count($datosMongo['notificaciones']),
            'notificaciones'      => $datosMongo['notificaciones'],
        ],
    ]);
} catch (\Throwable $e) {
    error_log('[hibrido_entidad.php] ' . $e->getMessage());
    errorResponse('Error al consultar la entidad híbrida.', 500, 'Error interno del servidor');
}

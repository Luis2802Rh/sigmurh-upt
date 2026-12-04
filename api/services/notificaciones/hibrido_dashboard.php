<?php
/**
 * GET /api/services/notificaciones/hibrido_dashboard.php
 *
 * SIGMURH — Fase 3: Endpoint de Visualización de Arquitectura Híbrida (MySQL + MongoDB Atlas)
 * Devuelve para el centro activo de la sesión autenticada:
 *   1. Estado del conector MongoDB Atlas y cola de contingencia (mongo_outbox).
 *   2. Indicadores agregados mediante pipelines reales de MongoDB ($match, $group, $sort).
 *   3. Feed de eventos operativos (eventos_sigmurh) y notificaciones documentales (notificaciones)
 *      filtrados por categoría, estado y rango de fechas.
 *   4. Catálogo resumido de entidades reales en MySQL del centro activo (refacciones, unidades, herramientas)
 *      para el selector interactivo de demostración SQL–NoSQL.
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

try {
    $pdo = Database::getConnection();

    // Obtener información del centro activo en MySQL
    $stmtCentro = $pdo->prepare("SELECT id_centro, nombre, direccion, estado FROM centros WHERE id_centro = :id LIMIT 1");
    $stmtCentro->execute([':id' => $idCentro]);
    $centroInfo = $stmtCentro->fetch(PDO::FETCH_ASSOC) ?: [
        'id_centro' => $idCentro,
        'nombre'    => "Centro #{$idCentro}",
        'estado'    => 'activo',
    ];

    // Intentar sincronizar pendientes del outbox si Atlas está disponible
    if (SigmurhMongo::isAvailable()) {
        SigmurhMongo::syncOutbox($pdo, 20);
    }

    $filtros = [
        'categoria'   => getQueryParam('categoria', 'todas'),
        'estado'      => getQueryParam('estado', 'todos'),
        'fecha_desde' => getQueryParam('fecha_desde', ''),
        'fecha_hasta' => getQueryParam('fecha_hasta', ''),
        'limit'       => (int)getQueryParam('limit', 40),
    ];

    $mongoStatus = SigmurhMongo::getStatus($pdo);
    $esAdminSistema = (strtolower((string)($user['rol'] ?? '')) === 'administrador_sistema');
    $indicadores = SigmurhMongo::obtenerIndicadoresAgregados($idCentro, $esAdminSistema);
    $feed = SigmurhMongo::consultarFeedHibridoCentro($idCentro, $filtros, (int)$user['id_usuario']);

    // Enriquecer alertas_por_centro con el nombre del centro desde MySQL
    $mapaCentros = [];
    foreach ($pdo->query("SELECT id_centro, nombre FROM centros")->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
        $mapaCentros[(int)$cRow['id_centro']] = $cRow['nombre'];
    }
    foreach ($indicadores['alertas_por_centro'] as &$apc) {
        $cid = (int)($apc['id_centro'] ?? 0);
        $apc['nombre_centro'] = $mapaCentros[$cid] ?? "Centro #{$cid}";
    }
    unset($apc);

    // Catálogo de entidades reales en MySQL para el selector de demostración SQL-NoSQL
    $stRef = $pdo->prepare("
        SELECT id_refaccion AS id, nombre, numero_parte, stock_actual, stock_minimo, unidad_medida, estado
        FROM refacciones
        WHERE id_centro = :id_centro
        ORDER BY (stock_actual <= stock_minimo) DESC, id_refaccion ASC
        LIMIT 30
    ");
    $stRef->execute([':id_centro' => $idCentro]);
    $refaccionesCentro = $stRef->fetchAll(PDO::FETCH_ASSOC);

    $stUni = $pdo->prepare("
        SELECT id_unidad AS id, nombre_unidad AS nombre, numero_economico, placas, estado, horas_actuales
        FROM unidades
        WHERE id_centro = :id_centro
        ORDER BY (estado = 'en_mantenimiento') DESC, id_unidad ASC
        LIMIT 30
    ");
    $stUni->execute([':id_centro' => $idCentro]);
    $unidadesCentro = $stUni->fetchAll(PDO::FETCH_ASSOC);

    $stHer = $pdo->prepare("
        SELECT id_herramienta AS id, CONCAT('HERR-', id_herramienta) AS codigo, nombre, marca, medida, estado, ubicacion
        FROM herramientas
        WHERE id_centro = :id_centro
        ORDER BY FIELD(estado, 'danada', 'extraviada', 'prestada', 'disponible'), id_herramienta ASC
        LIMIT 30
    ");
    $stHer->execute([':id_centro' => $idCentro]);
    $herramientasCentro = $stHer->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Datos de arquitectura híbrida recuperados.', [
        'centro_activo'    => $centroInfo,
        'usuario_actual'   => [
            'id_usuario' => (int)$user['id_usuario'],
            'nombre'     => $user['nombre'],
            'rol'        => $user['rol'],
        ],
        'mongo_status'     => $mongoStatus,
        'indicadores'      => $indicadores,
        'feed_documental'  => $feed,
        'catalogo_entidades_mysql' => [
            'refacciones'  => $refaccionesCentro,
            'unidades'     => $unidadesCentro,
            'herramientas' => $herramientasCentro,
        ],
    ]);
} catch (\Throwable $e) {
    error_log('[hibrido_dashboard.php] ' . $e->getMessage());
    errorResponse('Error al consultar el panel híbrido.', 500, 'Error interno del servidor');
}

<?php
/**
 * POST /api/services/notificaciones/hibrido_simular_push.php
 *
 * SIGMURH — Fase 3: Simulador Controlado (Dry-Run) de Selección Multi-Centro FCM
 * y Generación de Evento Híbrido bajo demanda para demostración en interfaz web/móvil.
 *
 * Seguridad:
 *   - Requiere sesión autenticada y valida id_centro activo.
 *   - NUNCA expone tokens FCM completos (solo tokens enmascarados).
 *   - No envía notificaciones invasivas reales a dispositivos de producción (modo dry_run).
 */

require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/fcm_push.php';
require_once __DIR__ . '/../../core/notification_dispatcher.php';
require_once __DIR__ . '/../../core/mongo_client.php';

requireMethod('POST');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);
$idCentro = requireCentroContext($user);
$data = getJsonInput();

$tipoEntidad = strtolower(trim((string)($data['tipo_entidad'] ?? 'refacciones')));
$idEntidad = isset($data['id_entidad']) ? (int)$data['id_entidad'] : 0;
$rolDestino = trim((string)($data['rol_destino'] ?? 'administrador'));
$registrarEnMongo = !isset($data['registrar_mongo']) || (bool)$data['registrar_mongo'];

try {
    $pdo = Database::getConnection();

    // Resolver datos reales de la entidad en MySQL si se proporcionó id_entidad
    $tituloEvento = 'Prueba de Alerta Operativa Multi-Centro';
    $mensajeEvento = 'Verificación de aislamiento de destinatarios y registro documental en MongoDB Atlas.';
    $tipoEventoMongo = 'VERIFICACION_HIBRIDA_CENTRO';
    $tipoNotif = 'verificacion_hibrida';
    $detallesEntidad = [];

    if ($idEntidad > 0) {
        if ($tipoEntidad === 'refacciones' || $tipoEntidad === 'refaccion') {
            $tipoEntidad = 'refacciones';
            $st = $pdo->prepare("SELECT id_refaccion, nombre, numero_parte, stock_actual, stock_minimo, id_centro FROM refacciones WHERE id_refaccion = ? LIMIT 1");
            $st->execute([$idEntidad]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['id_centro'] !== $idCentro) {
                errorResponse('La refacción seleccionada no pertenece al centro activo.', 403);
            }
            $tipoEventoMongo = ((float)$row['stock_actual'] <= (float)$row['stock_minimo']) ? 'STOCK_MINIMO_ALCANZADO' : 'INSPECCION_STOCK_HIBRIDA';
            $tipoNotif = 'stock_bajo';
            $tituloEvento = "Alerta de Stock ({$row['nombre']})";
            $mensajeEvento = "Refacción {$row['nombre']} (Parte: {$row['numero_parte']}) | Stock actual: {$row['stock_actual']} / Mínimo: {$row['stock_minimo']}.";
            $detallesEntidad = [
                'id_refaccion' => (int)$row['id_refaccion'],
                'nombre'       => $row['nombre'],
                'numero_parte' => $row['numero_parte'],
                'stock_actual' => (float)$row['stock_actual'],
                'stock_minimo' => (float)$row['stock_minimo'],
            ];
        } elseif ($tipoEntidad === 'unidades' || $tipoEntidad === 'unidad') {
            $tipoEntidad = 'unidades';
            $st = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, estado, horas_actuales, id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
            $st->execute([$idEntidad]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['id_centro'] !== $idCentro) {
                errorResponse('La unidad seleccionada no pertenece al centro activo.', 403);
            }
            $tipoEventoMongo = 'MONITOREO_ESTADO_UNIDAD';
            $tipoNotif = 'unidades_mantenimiento';
            $tituloEvento = "Estado de Unidad: {$row['nombre_unidad']} ({$row['numero_economico']})";
            $mensajeEvento = "Unidad {$row['nombre_unidad']} en estado '{$row['estado']}' con {$row['horas_actuales']} hrs acumuladas.";
            $detallesEntidad = [
                'id_unidad'        => (int)$row['id_unidad'],
                'nombre_unidad'    => $row['nombre_unidad'],
                'numero_economico' => $row['numero_economico'],
                'estado_actual'    => $row['estado'],
                'horas_actuales'   => (float)$row['horas_actuales'],
            ];
        } elseif ($tipoEntidad === 'herramientas' || $tipoEntidad === 'herramienta') {
            $tipoEntidad = 'herramientas';
            $st = $pdo->prepare("SELECT id_herramienta, nombre, marca, medida, estado, id_centro FROM herramientas WHERE id_herramienta = ? LIMIT 1");
            $st->execute([$idEntidad]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['id_centro'] !== $idCentro) {
                errorResponse('La herramienta seleccionada no pertenece al centro activo.', 403);
            }
            $tipoEventoMongo = 'TRAZABILIDAD_HERRAMIENTA_HIBRIDA';
            $tipoNotif = 'herramienta_' . $row['estado'];
            $tituloEvento = "Control de Herramienta HERR-{$row['id_herramienta']}: {$row['nombre']}";
            $mensajeEvento = "Herramientaindividual HERR-{$row['id_herramienta']} ({$row['nombre']}) en estado '{$row['estado']}'.";
            $detallesEntidad = [
                'id_herramienta'     => (int)$row['id_herramienta'],
                'codigo_herramienta' => 'HERR-' . $row['id_herramienta'],
                'nombre'             => $row['nombre'],
                'marca'              => $row['marca'],
                'estado'             => $row['estado'],
            ];
        }
    }

    // 1. Ejecutar evaluación Dry-Run de destinatarios y dispositivos del centro activo
    $dispatcher = new NotificationDispatcher();
    $dryReport = $dispatcher->evaluateDryRun($pdo, [
        'id_centro'      => $idCentro,
        'tipo'           => $tipoNotif,
        'titulo'         => $tituloEvento,
        'mensaje'        => $mensajeEvento,
        'modulo_destino' => $tipoEntidad,
        'id_relacionado' => $idEntidad,
        'rol_destino'    => $rolDestino,
        'metadata'       => array_merge($detallesEntidad, ['id_centro' => $idCentro]),
    ]);

    // 2. Registrar evento y notificación documental en MongoDB Atlas si está habilitado
    $mongoEventoRes = null;
    $mongoNotifRes = null;
    if ($registrarEnMongo && $idEntidad > 0) {
        $mongoEventoRes = SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => $idCentro,
            'categoria'       => $tipoEntidad,
            'tipo_evento'     => $tipoEventoMongo,
            'idempotency_key' => "ev_demo_ui_f3_{$idCentro}_{$tipoEntidad}_{$idEntidad}_" . date('YmdH'),
            'actor'           => [
                'id_usuario' => (int)$user['id_usuario'],
                'nombre'     => $user['nombre'] ?? 'Usuario',
                'rol'        => $user['rol'] ?? 'administrador',
            ],
            'referencia_relacional' => [
                'tipo_entidad' => $tipoEntidad,
                'id_entidad'   => $idEntidad,
            ],
            'detalles' => array_merge($detallesEntidad, [
                'verificacion_dry_run'       => true,
                'usuarios_elegibles_centro'  => $dryReport['usuarios_elegibles_count'],
                'dispositivos_seleccionados' => $dryReport['dispositivos_seleccionados_count'],
                'dispositivos_excluidos'     => $dryReport['dispositivos_excluidos_count'],
            ]),
        ]);

        $mongoNotifRes = SigmurhMongo::sincronizarNotificacionDocumental($pdo, [
            'id_centro'       => $idCentro,
            'tipo'            => $tipoNotif,
            'titulo'          => $tituloEvento,
            'mensaje'         => $mensajeEvento,
            'rol_destino'     => $rolDestino,
            'modulo_destino'  => $tipoEntidad,
            'id_relacionado'  => $idEntidad,
            'estado_envio'    => 'simulado_dry_run',
            'idempotency_key' => "notif_demo_ui_f3_{$idCentro}_{$tipoEntidad}_{$idEntidad}_" . date('YmdH'),
            'despacho_push'   => [
                'modo'                      => 'dry_run',
                'estado_despacho'           => 'simulado_dry_run',
                'usuarios_elegibles'        => $dryReport['usuarios_elegibles_count'],
                'total_tokens'              => $dryReport['dispositivos_seleccionados_count'],
                'dispositivos_excluidos'    => $dryReport['dispositivos_excluidos_count'],
                'exitosos'                  => 0,
                'fallidos'                  => 0,
                'tokens_enmascarados'       => array_column($dryReport['dispositivos_seleccionados'], 'token_masked'),
                'tokens_invalidos_purgados' => [],
            ],
            'metadata'        => $detallesEntidad,
        ]);
    }

    successResponse('Simulación dry-run multi-centro y sincronización documental completadas.', [
        'dry_run_report'     => $dryReport,
        'mongo_evento'       => $mongoEventoRes,
        'mongo_notificacion' => $mongoNotifRes,
    ]);
} catch (\Throwable $e) {
    error_log('[hibrido_simular_push.php] ' . $e->getMessage());
    errorResponse('Error al ejecutar la simulación dry-run.', 500, 'Error interno del servidor');
}

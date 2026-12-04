<?php
/**
 * SIGMURH — Push Notifications Infrastructure (Fase 3: Multi-Center Isolation & MongoDB Integration)
 *
 * Servicio centralizado de despacho de notificaciones Push.
 * Administra la cola `notification_queue`, la resolución estricta de tokens por centro/sesión/rol,
 * el modo `dry-run` sin envío externo, el payload estandarizado para Flutter y el registro en `push_logs` + MongoDB.
 */

require_once __DIR__ . '/push_adapter.php';
require_once __DIR__ . '/fcm_push.php';
require_once __DIR__ . '/mongo_client.php';

if (!class_exists('NotificationDispatcher')) {
    class NotificationDispatcher
    {
        private PushAdapterInterface $adapter;

        public function __construct(?PushAdapterInterface $adapter = null)
        {
            $this->adapter = $adapter ?: new FirebasePushAdapter();
        }

        /**
         * Construye el payload estandarizado para Flutter y Web, garantizando id_centro explícito.
         */
        public static function buildStandardPayload(array $data): array
        {
            $meta = $data['metadata'] ?? [];
            if (is_string($meta)) {
                $meta = json_decode($meta, true) ?: [];
            }

            $idCentro = !empty($data['id_centro'])
                ? (int)$data['id_centro']
                : (!empty($meta['id_centro']) ? (int)$meta['id_centro'] : 0);

            if ($idCentro > 0) {
                $meta['id_centro'] = $idCentro;
            }

            return [
                'id'             => (string)($data['id'] ?? $data['notification_id'] ?? $data['id_notificacion'] ?? uniqid('notif_')),
                'id_centro'      => $idCentro > 0 ? (string)$idCentro : '',
                'tipo'           => (string)($data['tipo'] ?? 'general'),
                'titulo'         => (string)($data['titulo'] ?? 'Notificación SIGMURH'),
                'mensaje'        => (string)($data['mensaje'] ?? ''),
                'modulo'         => (string)($data['modulo'] ?? $data['modulo_destino'] ?? 'general'),
                'id_relacionado' => (string)($data['id_relacionado'] ?? ''),
                'accion'         => (string)($data['accion'] ?? 'open_detail'),
                'timestamp'      => (string)($data['timestamp'] ?? date('c')),
                'prioridad'      => (string)($data['prioridad'] ?? 'alta'),
                'metadata'       => $meta,
            ];
        }

        /**
         * Registra una notificación en la cola `notification_queue` conservando id_centro.
         */
        public function queueNotification(PDO $pdo, array $data): int
        {
            $notificationId = !empty($data['id_notificacion']) ? (int)$data['id_notificacion'] : (!empty($data['notification_id']) ? (int)$data['notification_id'] : null);
            $userId         = !empty($data['user_id']) ? (int)$data['user_id'] : (!empty($data['id_usuario']) ? (int)$data['id_usuario'] : null);
            $rolDestino     = !empty($data['rol_destino']) ? (string)$data['rol_destino'] : null;
            $titulo         = (string)($data['titulo'] ?? 'Notificación SIGMURH');
            $mensaje        = (string)($data['mensaje'] ?? '');

            $payload = self::buildStandardPayload($data);
            $idCentro = !empty($payload['id_centro']) ? (int)$payload['id_centro'] : null;
            $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);

            $hasIdCentroCol = false;
            try {
                $stChk = $pdo->query("SHOW COLUMNS FROM notification_queue LIKE 'id_centro'");
                $hasIdCentroCol = $stChk !== false && (bool)$stChk->fetch();
            } catch (\Throwable $ignore) {}

            if ($hasIdCentroCol) {
                $stmt = $pdo->prepare("INSERT INTO notification_queue (
                    notification_id, id_centro, user_id, rol_destino, titulo, mensaje, payload_json, estado, intentos, fecha_creacion
                ) VALUES (
                    :notif_id, :id_centro, :user_id, :rol, :titulo, :mensaje, :payload, 'pendiente', 0, NOW()
                )");
                $stmt->execute([
                    ':notif_id'  => $notificationId,
                    ':id_centro' => $idCentro,
                    ':user_id'   => $userId,
                    ':rol'       => $rolDestino,
                    ':titulo'    => $titulo,
                    ':mensaje'   => $mensaje,
                    ':payload'   => $payloadJson,
                ]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO notification_queue (
                    notification_id, user_id, rol_destino, titulo, mensaje, payload_json, estado, intentos, fecha_creacion
                ) VALUES (
                    :notif_id, :user_id, :rol, :titulo, :mensaje, :payload, 'pendiente', 0, NOW()
                )");
                $stmt->execute([
                    ':notif_id' => $notificationId,
                    ':user_id'  => $userId,
                    ':rol'      => $rolDestino,
                    ':titulo'   => $titulo,
                    ':mensaje'  => $mensaje,
                    ':payload'  => $payloadJson,
                ]);
            }

            return (int)$pdo->lastInsertId();
        }

        /**
         * Evalúa en modo DRY-RUN qué usuarios y dispositivos recibirían una notificación,
         * sin realizar peticiones externas a FCM ni revelar tokens completos.
         */
        public function evaluateDryRun(PDO $pdo, array $data): array
        {
            $payload = self::buildStandardPayload($data);
            $idCentro = !empty($payload['id_centro']) ? (int)$payload['id_centro'] : 0;
            $userId = !empty($data['user_id']) ? (int)$data['user_id'] : (!empty($data['id_usuario']) ? (int)$data['id_usuario'] : null);
            $rolDestino = !empty($data['rol_destino']) ? (string)$data['rol_destino'] : null;
            $roles = $rolDestino ? [$rolDestino] : ($data['roles'] ?? ['administrador_sistema', 'administrador', 'mecanico']);
            $skipAuditWrite = !empty($data['skip_audit_write']);

            $dryReport = fcmEvaluateDryRun($pdo, [
                'evento'         => $payload['tipo'] ?: 'ALERTA_OPERATIVA',
                'id_centro'      => $idCentro,
                'id_usuario'     => $userId,
                'roles'          => $roles,
                'modulo'         => $payload['modulo'] ?? null,
                'id_relacionado' => !empty($payload['id_relacionado']) ? (int)$payload['id_relacionado'] : null,
            ]);

            $notifId = !empty($data['id_notificacion']) ? (int)$data['id_notificacion'] : null;
            if (!$skipAuditWrite) {
                $this->logPush(
                    $pdo,
                    $userId,
                    'dry_run_masked',
                    $payload,
                    [
                        'modo'                       => 'dry_run',
                        'estado_detalle'             => 'simulado_dry_run',
                        'usuarios_elegibles'         => $dryReport['usuarios_elegibles_count'],
                        'dispositivos_seleccionados' => $dryReport['dispositivos_seleccionados_count'],
                        'dispositivos_excluidos'     => $dryReport['dispositivos_excluidos_count'],
                    ],
                    'simulado_dry_run',
                    null,
                    $idCentro,
                    $notifId,
                    'dry_run'
                );

                if ($idCentro > 0) {
                    SigmurhMongo::registrarDespachoPushDocumental($pdo, $idCentro, $notifId, [
                        'modo'                       => 'dry_run',
                        'estado_envio'               => 'simulado_dry_run',
                        'usuarios_elegibles'         => $dryReport['usuarios_elegibles_count'],
                        'dispositivos_seleccionados' => $dryReport['dispositivos_seleccionados_count'],
                        'dispositivos_excluidos'     => $dryReport['dispositivos_excluidos_count'],
                        'exitosos'                   => 0,
                        'fallidos'                   => 0,
                        'tokens_enmascarados'        => array_column($dryReport['dispositivos_seleccionados'], 'token_masked'),
                        'tokens_invalidos_purgados'  => [],
                    ]);
                }
            }

            return $dryReport;
        }

        /**
         * Procesa elementos pendientes de la cola `notification_queue` y los envía a través del PushAdapter.
         */
        public function dispatchPending(PDO $pdo, int $limit = 50, bool $dryRun = false): array
        {
            if (!$dryRun) {
                $dryRun = fcmIsDryRun();
            }

            $stmt = $pdo->prepare("SELECT * FROM notification_queue 
                                   WHERE estado = 'pendiente' AND intentos < 5 
                                   ORDER BY id ASC LIMIT :lim");
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $processed = 0;
            $sent = 0;
            $failed = 0;
            $reports = [];

            foreach ($items as $item) {
                $processed++;
                $queueId = (int)$item['id'];
                $notifId = !empty($item['notification_id']) ? (int)$item['notification_id'] : null;
                $userId = !empty($item['user_id']) ? (int)$item['user_id'] : null;
                $rolDestino = !empty($item['rol_destino']) ? (string)$item['rol_destino'] : null;
                $payload = json_decode($item['payload_json'], true) ?: [];
                $idCentro = !empty($item['id_centro'])
                    ? (int)$item['id_centro']
                    : (!empty($payload['id_centro'])
                        ? (int)$payload['id_centro']
                        : (!empty($payload['metadata']['id_centro']) ? (int)$payload['metadata']['id_centro'] : 0));

                if ($idCentro > 0) {
                    $payload['id_centro'] = (string)$idCentro;
                }

                $roles = $rolDestino ? [$rolDestino] : ['administrador_sistema', 'administrador', 'mecanico'];
                $resolution = fcmResolveEligibleRecipientsAndDevices($pdo, [
                    'evento'         => $payload['tipo'] ?? 'ALERTA_COLA',
                    'id_centro'      => $idCentro,
                    'id_usuario'     => $userId,
                    'roles'          => $roles,
                    'modulo'         => $payload['modulo'] ?? null,
                    'id_relacionado' => !empty($payload['id_relacionado']) ? (int)$payload['id_relacionado'] : null,
                ]);

                if ($dryRun) {
                    $reports[] = [
                        'queue_id'                   => $queueId,
                        'id_centro'                  => $idCentro,
                        'usuarios_elegibles_count'   => $resolution['usuarios_elegibles_count'],
                        'dispositivos_seleccionados' => $resolution['dispositivos_seleccionados'],
                        'dispositivos_excluidos'     => $resolution['dispositivos_excluidos'],
                        'estado_diferenciado'        => 'simulado_dry_run',
                    ];
                    continue;
                }

                // Marcar como procesando
                $stmtLock = $pdo->prepare("UPDATE notification_queue SET estado = 'procesando' WHERE id = ?");
                $stmtLock->execute([$queueId]);

                // Re-verificar cada dispositivo justo antes del envío (protección contra concurrencia / cambio de centro en vuelo)
                $devicesByToken = $resolution['_dispositivos_por_token'] ?? [];
                $rolesNorm = $resolution['roles_autorizados'] ?? fcmNormalizeAllowedRoles($roles);
                $tokens = [];
                foreach ($resolution['tokens_limpios'] as $candTok) {
                    $metaDev = $devicesByToken[$candTok] ?? null;
                    if ($metaDev) {
                        $recheck = fcmReverifyDeviceSessionJustBeforeSend(
                            $pdo,
                            (int)($metaDev['id_sesion'] ?? 0),
                            (int)($metaDev['id_usuario'] ?? 0),
                            $idCentro,
                            $rolesNorm
                        );
                        if (!$recheck['allowed']) {
                            continue;
                        }
                    }
                    $tokens[] = $candTok;
                }

                if (empty($tokens)) {
                    $motivo = $idCentro <= 0 ? 'Bloqueado: notificación sin id_centro' : 'Sin dispositivos elegibles en el centro';
                    $stmtUpd = $pdo->prepare("UPDATE notification_queue 
                        SET estado = 'enviado', fecha_envio = NOW(), intentos = intentos + 1, error_msg = :msg 
                        WHERE id = :id");
                    $stmtUpd->execute([':msg' => $motivo, ':id' => $queueId]);

                    $this->logPush($pdo, $userId, null, $payload, ['status' => 'no_eligible_devices'], 'sin_destinatarios', $motivo, $idCentro, $notifId, 'real');

                    if ($idCentro > 0) {
                        SigmurhMongo::registrarDespachoPushDocumental($pdo, $idCentro, $notifId, [
                            'modo'                       => 'real',
                            'estado_envio'               => 'sin_destinatarios',
                            'usuarios_elegibles'         => $resolution['usuarios_elegibles_count'],
                            'dispositivos_seleccionados' => 0,
                            'dispositivos_excluidos'     => $resolution['dispositivos_excluidos_count'],
                            'exitosos'                   => 0,
                            'fallidos'                   => 0,
                            'tokens_enmascarados'        => [],
                            'tokens_invalidos_purgados'  => [],
                        ]);
                    }
                    $sent++;
                    continue;
                }

                $resMulticast = $this->adapter->sendMulticast($tokens, $payload);
                $successCount = (int)($resMulticast['success_count'] ?? 0);
                $failureCount = (int)($resMulticast['failure_count'] ?? 0);
                $isSuccess = $successCount > 0 || !empty($resMulticast['results']);

                $estadoDiferenciado = $successCount > 0 && $failureCount === 0
                    ? 'aceptada_fcm'
                    : ($successCount > 0 ? 'error_parcial' : 'fallo_envio');

                if ($isSuccess) {
                    $stmtUpd = $pdo->prepare("UPDATE notification_queue 
                        SET estado = 'enviado', fecha_envio = NOW(), intentos = intentos + 1 
                        WHERE id = ?");
                    $stmtUpd->execute([$queueId]);
                    $sent++;
                } else {
                    $stmtUpd = $pdo->prepare("UPDATE notification_queue 
                        SET estado = 'error', intentos = intentos + 1, error_msg = :err 
                        WHERE id = :id");
                    $stmtUpd->execute([':err' => substr(json_encode($resMulticast, JSON_UNESCAPED_UNICODE), 0, 500), ':id' => $queueId]);
                    $failed++;
                }

                foreach ($tokens as $token) {
                    $tokenRes = $resMulticast['results'][$token] ?? [];
                    $maskedTok = SigmurhMongo::maskToken($token);
                    $this->logPush(
                        $pdo,
                        $userId,
                        $maskedTok,
                        $payload,
                        $tokenRes['response'] ?? null,
                        (!empty($tokenRes['success']) ? 'aceptada_fcm' : 'fallo_envio'),
                        $tokenRes['error'] ?? null,
                        $idCentro,
                        $notifId,
                        'real'
                    );
                }

                if ($idCentro > 0) {
                    SigmurhMongo::registrarDespachoPushDocumental($pdo, $idCentro, $notifId, [
                        'modo'                       => 'real',
                        'estado_envio'               => $estadoDiferenciado,
                        'usuarios_elegibles'         => $resolution['usuarios_elegibles_count'],
                        'dispositivos_seleccionados' => $resolution['dispositivos_seleccionados_count'],
                        'dispositivos_excluidos'     => $resolution['dispositivos_excluidos_count'],
                        'exitosos'                   => $successCount,
                        'fallidos'                   => $failureCount,
                        'tokens_enmascarados'        => $resolution['tokens_enmascarados'],
                        'tokens_invalidos_purgados'  => [],
                    ]);
                }
            }

            return [
                'processed' => $processed,
                'sent'      => $sent,
                'failed'    => $failed,
                'dry_run'   => $dryRun,
                'reports'   => $reports,
            ];
        }

        /**
         * Envía una notificación directa a un usuario específico (validando su centro).
         */
        public function sendToUser(PDO $pdo, int $userId, array $data): array
        {
            $data['user_id'] = $userId;
            $this->queueNotification($pdo, $data);
            return $this->dispatchPending($pdo, 10);
        }

        /**
         * Envía una notificación a todos los usuarios con un rol determinado dentro del centro indicado.
         */
        public function sendToRole(PDO $pdo, string $role, array $data): array
        {
            $data['rol_destino'] = $role;
            $this->queueNotification($pdo, $data);
            return $this->dispatchPending($pdo, 10);
        }

        /**
         * Envía una notificación a los usuarios elegibles del centro especificado en $data['id_centro'].
         */
        public function sendBroadcast(PDO $pdo, array $data): array
        {
            $this->queueNotification($pdo, $data);
            return $this->dispatchPending($pdo, 50);
        }

        /**
         * Resuelve la lista de tokens activos aplicando todas las reglas de aislamiento multi-centro.
         */
        public function resolveTokens(PDO $pdo, ?int $userId, ?string $rolDestino, ?int $idCentro = null): array
        {
            if ($idCentro === null || $idCentro <= 0) {
                return [];
            }
            $roles = !empty($rolDestino) ? [$rolDestino] : ['administrador_sistema', 'administrador', 'mecanico'];
            $res = fcmResolveEligibleRecipientsAndDevices($pdo, [
                'id_centro'  => $idCentro,
                'id_usuario' => $userId,
                'roles'      => $roles,
            ]);
            return $res['tokens_limpios'];
        }

        /**
         * Registra una entrada en la tabla `push_logs` con token enmascarado y contexto de centro.
         */
        private function logPush(
            PDO $pdo,
            ?int $userId,
            ?string $tokenMasked,
            array $payload,
            $response,
            string $estado,
            ?string $error,
            ?int $idCentro = null,
            ?int $idNotificacion = null,
            string $modoDespacho = 'real'
        ): void {
            try {
                // La columna push_logs.estado es enum('exito','error'); preservamos el estado detallado en respuesta JSON
                $estadoEnum = in_array($estado, ['fallo_envio', 'error', 'error_parcial'], true) ? 'error' : 'exito';
                $respPayload = is_array($response) ? $response : ($response !== null ? ['raw' => $response] : []);
                $respPayload['estado_detalle'] = $estado;

                $hasPushLogsTable = false;
                $hasExtCols = false;
                try {
                    $stTbl = $pdo->query("SHOW TABLES LIKE 'push_logs'");
                    $hasPushLogsTable = $stTbl !== false && (bool)$stTbl->fetch();
                    if ($hasPushLogsTable) {
                        $stChk = $pdo->query("SHOW COLUMNS FROM push_logs LIKE 'modo_despacho'");
                        $hasExtCols = $stChk !== false && (bool)$stChk->fetch();
                    }
                } catch (\Throwable $ignore) {}

                if (!$hasPushLogsTable) {
                    return;
                }

                if ($hasExtCols) {
                    $stmt = $pdo->prepare("INSERT INTO push_logs (
                        user_id, id_centro, id_notificacion, token, payload, respuesta, estado, modo_despacho, error, fecha
                    ) VALUES (
                        :user_id, :id_centro, :id_notif, :token, :payload, :respuesta, :estado, :modo, :error, NOW()
                    )");

                    $stmt->execute([
                        ':user_id'   => $userId,
                        ':id_centro' => $idCentro,
                        ':id_notif'  => $idNotificacion,
                        ':token'     => $tokenMasked !== null ? SigmurhMongo::maskToken($tokenMasked) : null,
                        ':payload'   => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        ':respuesta' => json_encode($respPayload, JSON_UNESCAPED_UNICODE),
                        ':estado'    => $estadoEnum,
                        ':modo'      => $modoDespacho,
                        ':error'     => $error,
                    ]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO push_logs (
                        user_id, token, payload, respuesta, estado, error, fecha
                    ) VALUES (
                        :user_id, :token, :payload, :respuesta, :estado, :error, NOW()
                    )");

                    $stmt->execute([
                        ':user_id'   => $userId,
                        ':token'     => $tokenMasked !== null ? SigmurhMongo::maskToken($tokenMasked) : null,
                        ':payload'   => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        ':respuesta' => json_encode($respPayload, JSON_UNESCAPED_UNICODE),
                        ':estado'    => $estadoEnum,
                        ':error'     => $error,
                    ]);
                }
            } catch (\Throwable $ex) {
                error_log("Error registrando push_log: " . $ex->getMessage());
            }
        }
    }
}

if (!function_exists('queuePushNotification')) {
    function queuePushNotification(PDO $pdo, array $data): int {
        $dispatcher = new NotificationDispatcher();
        return $dispatcher->queueNotification($pdo, $data);
    }
}

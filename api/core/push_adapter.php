<?php
/**
 * SIGMURH v2.0.0 — Push Notifications Infrastructure
 *
 * Archivo: api/core/push_adapter.php
 *
 * Interfaz y Adaptador de Push Notifications desacoplado.
 * Permite cambiar entre proveedores (Firebase FCM, OneSignal, Huawei Push, Web Push)
 * sin modificar la lógica de negocio ni las alertas.
 */

if (!interface_exists('PushAdapterInterface')) {
    interface PushAdapterInterface
    {
        /**
         * Envía un mensaje Push a un token individual de dispositivo.
         *
         * @param string $token Token FCM del dispositivo destino.
         * @param array $payload Payload estandarizado de la notificación.
         * @return array ['success' => bool, 'response' => mixed, 'error' => ?string]
         */
        public function send(string $token, array $payload): array;

        /**
         * Envía un mensaje Push a múltiples tokens en lote.
         *
         * @param array $tokens Lista de tokens destino.
         * @param array $payload Payload estandarizado de la notificación.
         * @return array ['total' => int, 'success_count' => int, 'failure_count' => int, 'results' => array]
         */
        public function sendMulticast(array $tokens, array $payload): array;
    }
}

require_once __DIR__ . '/fcm_push.php';

if (!class_exists('FirebasePushAdapter')) {
    class FirebasePushAdapter implements PushAdapterInterface
    {
        public function __construct(?string $serverKey = null, ?string $projectId = null)
        {
            // Constructor mantenido para retrocompatibilidad
        }

        /**
         * Envía una notificación Push a un dispositivo único vía Firebase (FCM HTTP v1 API).
         */
        public function send(string $token, array $payload): array
        {
            if (empty($token)) {
                return [
                    'success' => false,
                    'response' => null,
                    'error' => 'Token de dispositivo vacío.'
                ];
            }

            if (!empty($payload['topic']) || !empty($payload['condition'])) {
                fcmAssertTopicSendForbidden((string)($payload['topic'] ?? $payload['condition']));
            }

            $idCentroStr = (string)($payload['id_centro'] ?? ($payload['metadata']['id_centro'] ?? ''));
            if ((int)$idCentroStr <= 0) {
                return [
                    'success' => false,
                    'response' => null,
                    'error' => 'Bloqueado: id_centro obligatorio en payload FCM.'
                ];
            }

            if (fcmIsDryRun()) {
                return [
                    'success' => false,
                    'simulated' => true,
                    'dry_run' => true,
                    'response' => ['status' => 'dry_run', 'message' => 'Envío real bloqueado por SIGMURH_FCM_DRY_RUN=true'],
                    'error' => null
                ];
            }

            if (!fcmIsConfigured()) {
                return [
                    'success' => false,
                    'simulated' => true,
                    'response' => ['status' => 'unconfigured', 'message' => 'FCM no configurado o service account ausente'],
                    'error' => 'Configuración de Firebase incompleta'
                ];
            }

            $title = (string)($payload['titulo'] ?? 'Notificación SIGMURH');
            $body = (string)($payload['mensaje'] ?? '');
            
            $data = [
                'id'             => (string)($payload['id'] ?? ''),
                'id_centro'      => $idCentroStr,
                'tipo'           => (string)($payload['tipo'] ?? 'general'),
                'modulo'         => (string)($payload['modulo'] ?? 'general'),
                'id_relacionado' => (string)($payload['id_relacionado'] ?? ''),
                'accion'         => (string)($payload['accion'] ?? 'open'),
                'timestamp'      => (string)($payload['timestamp'] ?? date('c')),
                'prioridad'      => (string)($payload['prioridad'] ?? 'alta'),
                'plataforma'     => (string)($payload['plataforma'] ?? 'android'),
                'metadata'       => is_array($payload['metadata'] ?? null) ? json_encode($payload['metadata'], JSON_UNESCAPED_UNICODE) : (string)($payload['metadata'] ?? ''),
            ];

            try {
                $res = fcmSendToToken($token, $title, $body, $data);
                return [
                    'success' => !empty($res['ok']),
                    'response' => $res,
                    'error' => !empty($res['ok']) ? null : 'No se pudo entregar la notificación push vía FCM HTTP v1'
                ];
            } catch (\Throwable $ex) {
                return [
                    'success' => false,
                    'response' => null,
                    'error' => 'Excepción en envío FCM: ' . $ex->getMessage()
                ];
            }
        }

        /**
         * Envía notificaciones Push en lote a múltiples dispositivos.
         */
        public function sendMulticast(array $tokens, array $payload): array
        {
            $uniqueTokens = array_values(array_unique(array_filter($tokens)));
            $results = [];
            $successCount = 0;
            $failureCount = 0;

            foreach ($uniqueTokens as $token) {
                $res = $this->send($token, $payload);
                $results[$token] = $res;
                if ($res['success']) {
                    $successCount++;
                } else {
                    $failureCount++;
                }
            }

            return [
                'total' => count($uniqueTokens),
                'success_count' => $successCount,
                'failure_count' => $failureCount,
                'results' => $results,
            ];
        }
    }
}

<?php
/**
 * Envío de notificaciones push vía Firebase Cloud Messaging (HTTP v1).
 * Complementa el centro de alertas interno; no lo reemplaza.
 */

require_once __DIR__ . '/polyfills.php';
require_once __DIR__ . '/../config/database.php';

function fcmConfig(): array
{
    static $config = null;
    if ($config === null) {
        $path = __DIR__ . '/../config/firebase.php';
        $config = file_exists($path) ? require $path : [];
    }
    return $config;
}

function fcmIsDryRun(): bool
{
    $cfg = fcmConfig();
    if (!empty($cfg['force_dry_run'])) {
        return true;
    }

    $envDry = getenv('SIGMURH_FCM_DRY_RUN');
    if ($envDry !== false && $envDry !== null && $envDry !== '') {
        return in_array(strtolower(trim((string)$envDry)), ['1', 'true', 'yes', 'on'], true);
    }

    $secretsFile = __DIR__ . '/../config/secrets.php';
    if (is_file($secretsFile)) {
        $s = require $secretsFile;
        if (is_array($s) && array_key_exists('SIGMURH_FCM_DRY_RUN', $s)) {
            $val = $s['SIGMURH_FCM_DRY_RUN'];
            if (is_bool($val)) {
                return $val;
            }
            return in_array(strtolower(trim((string)$val)), ['1', 'true', 'yes', 'on'], true);
        }
    }

    if (array_key_exists('dry_run', $cfg)) {
        return (bool)$cfg['dry_run'];
    }

    return false;
}

/**
 * Política de seguridad Etapa 3: Prohibición estricta de envío de alertas operativas o sensibles
 * mediante topics/conditions de Firebase, ya que FCM no valida vigencia de sesión ni centro activo.
 */
function fcmAssertTopicSendForbidden(?string $topicOrCondition = null): void
{
    throw new \RuntimeException(
        'Envío FCM por topic/condition bloqueado por seguridad: las suscripciones a topics no garantizan sesión activa ni centro seleccionado vigente' .
        ($topicOrCondition ? " ({$topicOrCondition})" : '') . '.'
    );
}

function fcmIsConfigured(): bool
{
    $cfg = fcmConfig();
    if (empty($cfg['push_enabled'])) {
        return false;
    }
    $saPath = $cfg['service_account_path'] ?? '';
    return $saPath !== '' && (is_readable($saPath) || (file_exists($saPath) && @file_get_contents($saPath) !== false));
}

function fcmBase64Url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function fcmLoadServiceAccount(): ?array
{
    if (!fcmIsConfigured()) {
        return null;
    }
    $cfg = fcmConfig();
    $raw = @file_get_contents($cfg['service_account_path']);
    if ($raw === false) {
        return null;
    }
    $json = json_decode($raw, true);
    if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
        return null;
    }
    return $json;
}

function fcmGetAccessToken(): ?string
{
    static $cachedToken = null;
    static $expiresAt = 0;

    if ($cachedToken && time() < $expiresAt - 120) {
        return $cachedToken;
    }

    $sa = fcmLoadServiceAccount();
    if (!$sa) {
        return null;
    }

    $now = time();
    $header = fcmBase64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = fcmBase64Url(json_encode([
        'iss' => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));
    $input = $header . '.' . $claims;

    $signature = '';
    $key = openssl_pkey_get_private($sa['private_key']);
    if (!$key) {
        return null;
    }
    openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);
    if (PHP_VERSION_ID < 80000) {
        openssl_free_key($key);
    }

    $jwt = $input . '.' . fcmBase64Url($signature);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]),
        CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false) {
        error_log('[FCM OAuth cURL Error] ' . curl_error($ch));
    }
    curl_close($ch);

    if ($code !== 200 || !$response) {
        return null;
    }

    $data = json_decode($response, true);
    if (empty($data['access_token'])) {
        return null;
    }

    $cachedToken = $data['access_token'];
    $expiresAt = $now + (int)($data['expires_in'] ?? 3600);
    return $cachedToken;
}

/**
 * @return array{ok:bool, invalid_token?:bool}
 */
function fcmSendToToken(string $token, string $title, string $body, array $data = []): array
{
    if (!empty($data['topic']) || !empty($data['condition'])) {
        fcmAssertTopicSendForbidden((string)($data['topic'] ?? $data['condition']));
    }

    $idCentroPayload = isset($data['id_centro']) ? (int)$data['id_centro'] : 0;
    if ($idCentroPayload <= 0) {
        return ['ok' => false, 'blocked_reason' => 'id_centro_requerido'];
    }

    // Protección absoluta: en modo Dry-Run NUNCA realizar peticiones reales a Google OAuth ni FCM HTTP v1
    if (fcmIsDryRun()) {
        return ['ok' => false, 'dry_run' => true, 'blocked_real_send' => true];
    }

    if (!fcmIsConfigured()) {
        return ['ok' => false];
    }

    $accessToken = fcmGetAccessToken();
    if (!$accessToken) {
        return ['ok' => false];
    }

    $cfg = fcmConfig();
    $projectId = (string)($cfg['project_id'] ?? '');
    if ($projectId === '') {
        return ['ok' => false];
    }

    $dataStrings = [];
    foreach ($data as $k => $v) {
        if ($v === null) {
            continue;
        }
        $dataStrings[(string)$k] = is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    $dataStrings['title'] = $dataStrings['title'] ?? $title;
    $dataStrings['body']  = $dataStrings['body'] ?? $body;

    $link = $dataStrings['url'] ?? ($cfg['frontend_base_url'] ?? '') . 'notificaciones.html';
    $plataforma = strtolower(trim((string)($dataStrings['plataforma'] ?? $data['plataforma'] ?? 'android')));

    if ($plataforma === 'web') {
        $message = [
            'message' => [
                'token' => $token,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $dataStrings,
                'webpush' => [
                    'fcm_options' => [
                        'link' => $link,
                    ],
                ],
            ],
        ];
    } else {
        // Android / Móvil: envío data-only de alta prioridad para que el handler Dart valide
        // sesión activa e id_centro ANTES de renderizar cualquier texto en pantalla de bloqueo.
        $message = [
            'message' => [
                'token' => $token,
                'data' => $dataStrings,
                'android' => [
                    'priority' => 'high',
                ],
            ],
        ];
    }

    $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
        ],
        CURLOPT_POSTFIELDS => json_encode($message, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false) {
        error_log('[FCM Send cURL Error] ' . curl_error($ch));
    }
    curl_close($ch);

    if ($code >= 200 && $code < 300) {
        return ['ok' => true];
    }

    $invalid = false;
    if ($response) {
        $decoded = json_decode($response, true);
        $err = strtolower((string)($decoded['error']['message'] ?? ''));
        if (
            str_contains($err, 'not found')
            || str_contains($err, 'unregistered')
            || str_contains($err, 'invalid')
        ) {
            $invalid = true;
        }
    }

    return ['ok' => false, 'invalid_token' => $invalid];
}

function fcmTokensTableExists(PDO $pdo): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    $stmt = $pdo->query("SHOW TABLES LIKE 'fcm_tokens'");
    $exists = (bool)$stmt->fetch();

    if (!$exists) {
        $sqlFile = __DIR__ . '/../sql/05_fcm_push_tokens.sql';
        if (file_exists($sqlFile)) {
            try {
                $sql = file_get_contents($sqlFile);
                $pdo->exec($sql);
                $exists = true;
                error_log("Tabla fcm_tokens creada automáticamente por auto-recuperación.");
            } catch (PDOException $e) {
                error_log("Error auto-creando fcm_tokens: " . $e->getMessage());
            }
        }
    }
    return $exists;
}

/**
 * Normaliza la lista de roles autorizados para una alerta operativa.
 * Excluye siempre el rol 'nube'. Si un rol operativo ('administrador' o 'mecanico') está permitido
 * y no se exige lista estricta, incluye 'administrador_sistema' (sujeto siempre a centro activo de sesión).
 */
function fcmNormalizeAllowedRoles($rolesPermitidos, bool $strictRoles = false): array
{
    if (is_string($rolesPermitidos)) {
        $rolesPermitidos = [$rolesPermitidos];
    }
    if (!is_array($rolesPermitidos)) {
        $rolesPermitidos = ['administrador_sistema', 'administrador', 'mecanico'];
    }
    $rolesNorm = [];
    foreach ($rolesPermitidos as $r) {
        $rn = strtolower(trim((string)$r));
        if ($rn !== '' && $rn !== 'nube') {
            $rolesNorm[] = $rn;
        }
    }
    $rolesNorm = array_values(array_unique($rolesNorm));

    if (
        !$strictRoles
        && !in_array('administrador_sistema', $rolesNorm, true)
        && (in_array('administrador', $rolesNorm, true) || in_array('mecanico', $rolesNorm, true))
    ) {
        $rolesNorm[] = 'administrador_sistema';
    }

    return $rolesNorm;
}

/**
 * Verifica que la entidad origen de la alerta pertenezca realmente al centro objetivo (Condición 1).
 */
function fcmVerifyEntityBelongsToCentro(PDO $pdo, int $idCentro, ?string $modulo, ?int $idRelacionado, bool $strictExist = false): array
{
    if ($idCentro <= 0) {
        return ['valid' => false, 'reason' => 'id_centro_invalido'];
    }

    // Validar que el centro objetivo exista y esté activo (si la tabla centros está presente)
    try {
        $hasCentros = (bool)$pdo->query("SHOW TABLES LIKE 'centros'")->fetch();
        if ($hasCentros) {
            $cntCentros = (int)$pdo->query("SELECT COUNT(*) FROM centros")->fetchColumn();
            if ($cntCentros > 0) {
                $stC = $pdo->prepare("SELECT estado FROM centros WHERE id_centro = ? LIMIT 1");
                $stC->execute([$idCentro]);
                $cRow = $stC->fetch(PDO::FETCH_ASSOC);
                if (!$cRow || ($cRow['estado'] ?? '') !== 'activo') {
                    return ['valid' => false, 'reason' => "centro_objetivo_inexistente_o_inactivo ({$idCentro})"];
                }
            }
        }
    } catch (\Throwable $ignore) {}

    $mod = strtolower(trim((string)($modulo ?? '')));
    $idRel = (int)($idRelacionado ?? 0);
    if ($mod === '' || $idRel <= 0) {
        return ['valid' => true, 'reason' => null];
    }

    $tableMap = [
        'unidades'     => ['table' => 'unidades',     'pk' => 'id_unidad'],
        'unidad'       => ['table' => 'unidades',     'pk' => 'id_unidad'],
        'refacciones'  => ['table' => 'refacciones',  'pk' => 'id_refaccion'],
        'refaccion'    => ['table' => 'refacciones',  'pk' => 'id_refaccion'],
        'herramientas' => ['table' => 'herramientas', 'pk' => 'id_herramienta'],
        'herramienta'  => ['table' => 'herramientas', 'pk' => 'id_herramienta'],
    ];

    if (!isset($tableMap[$mod])) {
        return ['valid' => true, 'reason' => null];
    }

    try {
        $tbl = $tableMap[$mod]['table'];
        $pk = $tableMap[$mod]['pk'];
        $stE = $pdo->prepare("SELECT id_centro FROM `{$tbl}` WHERE `{$pk}` = ? LIMIT 1");
        $stE->execute([$idRel]);
        $eRow = $stE->fetch(PDO::FETCH_ASSOC);
        if (!$eRow) {
            if ($strictExist) {
                return ['valid' => false, 'reason' => "entidad_origen_inexistente ({$tbl}#{$idRel})"];
            }
            return ['valid' => true, 'reason' => null];
        }
        $centroEntidad = (int)($eRow['id_centro'] ?? 0);
        if ($centroEntidad !== $idCentro) {
            return ['valid' => false, 'reason' => "entidad_pertenece_a_otro_centro ({$centroEntidad} != {$idCentro})"];
        }
    } catch (\Throwable $ignore) {}

    return ['valid' => true, 'reason' => null];
}

/**
 * Re-validación atómica justo antes de despachar a cada dispositivo (Escenario 11: concurrencia).
 * Confirma en tiempo real contra MySQL que la sesión sigue activa, no expiró y conserva exactamente
 * el mismo centro activo y rol autorizado en el instante previo al envío.
 */
function fcmReverifyDeviceSessionJustBeforeSend(
    PDO $pdo,
    int $idSesion,
    int $idUsuario,
    int $idCentroObjetivo,
    array $rolesNorm
): array {
    if ($idSesion <= 0 || $idUsuario <= 0 || $idCentroObjetivo <= 0) {
        return ['allowed' => false, 'reason' => 'contexto_sesion_invalido_pre_envio'];
    }

    $st = $pdo->prepare("
        SELECT s.id_sesion, s.id_usuario, s.id_centro_activo, s.estado AS sesion_estado,
               (s.estado = 'activa' AND s.fecha_expiracion > NOW()) AS es_vigente,
               u.estado AS usuario_estado, u.rol, u.id_centro AS usuario_centro
        FROM sesiones s
        INNER JOIN usuarios u ON u.id_usuario = s.id_usuario
        WHERE s.id_sesion = :sid
        LIMIT 1
    ");
    $st->execute([':sid' => $idSesion]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    if (!$row || (int)$row['id_usuario'] !== $idUsuario) {
        return ['allowed' => false, 'reason' => 'sesion_inexistente_o_usuario_distinto_pre_envio'];
    }
    if (($row['usuario_estado'] ?? '') !== 'activo') {
        return ['allowed' => false, 'reason' => 'usuario_inactivo_pre_envio'];
    }
    $rolU = strtolower(trim((string)($row['rol'] ?? '')));
    if ($rolU === 'nube' || !in_array($rolU, $rolesNorm, true)) {
        return ['allowed' => false, 'reason' => "rol_no_autorizado_pre_envio ({$rolU})"];
    }
    if (($row['sesion_estado'] ?? '') === 'cerrada') {
        return ['allowed' => false, 'reason' => 'sesion_cerrada_concurrentemente'];
    }
    if (($row['sesion_estado'] ?? '') !== 'activa' || empty($row['es_vigente'])) {
        return ['allowed' => false, 'reason' => 'sesion_expirada_concurrentemente'];
    }

    if ($rolU === 'administrador_sistema') {
        $centroSes = (int)($row['id_centro_activo'] ?? 0);
        if ($centroSes !== $idCentroObjetivo) {
            return ['allowed' => false, 'reason' => "cambio_concurrente_de_centro ({$centroSes} != {$idCentroObjetivo})"];
        }
    } else {
        $uCentro = $row['usuario_centro'] !== null ? (int)$row['usuario_centro'] : 0;
        $centroSes = ($row['id_centro_activo'] !== null && (int)$row['id_centro_activo'] > 0)
            ? (int)$row['id_centro_activo']
            : $uCentro;
        if ($uCentro !== $idCentroObjetivo || $centroSes !== $idCentroObjetivo) {
            return ['allowed' => false, 'reason' => "centro_no_autorizado_pre_envio ({$centroSes} != {$idCentroObjetivo})"];
        }
    }

    return ['allowed' => true, 'reason' => null];
}

/**
 * Motor centralizado de selección estricta de destinatarios y dispositivos por sesión y centro activo.
 *
 * Exige simultáneamente TODAS las 7 condiciones de seguridad (Etapa 2):
 *   1. La alerta pertenece realmente a un Centro X válido y activo (y la entidad origen coincide con X).
 *   2. El usuario destinatario está activo y tiene autorización para el Centro X.
 *   3. Existe una sesión válida del usuario asociada al token/dispositivo destinatario.
 *   4. El centro activo de ESA sesión específica es exactamente X.
 *   5. La sesión no está cerrada, revocada ni expirada.
 *   6. El rol del usuario está autorizado para recibir ese tipo de alerta.
 *   7. El token posee asociación verificable a esa sesión (`id_sesion > 0` válido; tokens huérfanos excluidos).
 */
function fcmResolveEligibleRecipientsAndDevices(PDO $pdo, array $criteria): array
{
    require_once __DIR__ . '/mongo_client.php';

    $idCentro = isset($criteria['id_centro']) ? (int)$criteria['id_centro'] : 0;
    $idUsuarioFiltro = isset($criteria['id_usuario']) && (int)$criteria['id_usuario'] > 0 ? (int)$criteria['id_usuario'] : null;
    $strictRoles = !empty($criteria['strict_roles']);
    $rolesPermitidos = $criteria['roles'] ?? ['administrador_sistema', 'administrador', 'mecanico'];
    $rolesNorm = fcmNormalizeAllowedRoles($rolesPermitidos, $strictRoles);

    $eventoOrigen = (string)($criteria['evento'] ?? $criteria['tipo'] ?? 'ALERTA_OPERATIVA');
    $moduloAlerta = isset($criteria['modulo']) ? (string)$criteria['modulo'] : (isset($criteria['modulo_destino']) ? (string)$criteria['modulo_destino'] : null);
    $idRelacionadoAlerta = isset($criteria['id_relacionado']) ? (int)$criteria['id_relacionado'] : null;

    $report = [
        'evento_origen'                   => $eventoOrigen,
        'id_centro_objetivo'              => $idCentro,
        'roles_autorizados'               => $rolesNorm,
        'regla_admin_sistema'             => 'Solo recibe push en dispositivos cuya sesión vinculada tenga id_centro_activo == id_centro_objetivo',
        'usuarios_elegibles_count'        => 0,
        'usuarios_elegibles'              => [],
        'dispositivos_seleccionados_count'=> 0,
        'dispositivos_seleccionados'      => [],
        'dispositivos_excluidos_count'    => 0,
        'dispositivos_excluidos'          => [],
        'tokens_limpios'                  => [],
        'tokens_enmascarados'             => [],
    ];

    if ($idCentro <= 0) {
        $report['motivo_bloqueo_global'] = 'id_centro inválido o ausente; se bloquea envío global indiscriminado.';
        return $report;
    }

    if (empty($rolesNorm)) {
        $report['motivo_bloqueo_global'] = 'Ningún rol operativo válido fue especificado para la alerta.';
        return $report;
    }

    // Condición 1: Verificar centro objetivo activo y pertenencia de la entidad origen
    $entityCheck = fcmVerifyEntityBelongsToCentro(
        $pdo,
        $idCentro,
        $moduloAlerta,
        $idRelacionadoAlerta,
        !empty($criteria['strict_entity_check'])
    );
    if (!$entityCheck['valid']) {
        $report['motivo_bloqueo_global'] = $entityCheck['reason'];
        return $report;
    }

    // 1. Cargar todas las sesiones para distinguir con precisión activa/vigente vs cerrada vs expirada
    $sesionesActivasPorUsuario = [];
    $todasSesionesPorId = [];
    $stSes = $pdo->query("
        SELECT id_sesion, id_usuario, id_centro_activo, estado, fecha_expiracion,
               (estado = 'activa' AND fecha_expiracion > NOW()) AS es_vigente
        FROM sesiones
    ");
    foreach ($stSes->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
        $uid = (int)$sRow['id_usuario'];
        $sid = (int)$sRow['id_sesion'];
        $todasSesionesPorId[$sid] = $sRow;
        if (!empty($sRow['es_vigente'])) {
            $sesionesActivasPorUsuario[$uid][] = $sRow;
        }
    }

    // 2. Evaluar usuarios elegibles del centro con al menos una sesión activa en dicho centro
    $stUsers = $pdo->query("
        SELECT id_usuario, nombre, usuario, rol, estado, id_centro
        FROM usuarios
    ");
    $usuariosMap = [];
    $usuariosElegiblesMap = [];

    foreach ($stUsers->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
        $uid = (int)$uRow['id_usuario'];
        $usuariosMap[$uid] = $uRow;

        if ($uRow['estado'] !== 'activo') {
            continue;
        }
        if ($idUsuarioFiltro !== null && $uid !== $idUsuarioFiltro) {
            continue;
        }
        $rolU = strtolower(trim((string)$uRow['rol']));
        if ($rolU === 'nube' || !in_array($rolU, $rolesNorm, true)) {
            continue;
        }
        if (empty($sesionesActivasPorUsuario[$uid])) {
            continue;
        }

        $perteneceCentro = false;
        if ($rolU === 'administrador_sistema') {
            foreach ($sesionesActivasPorUsuario[$uid] as $ses) {
                if ((int)($ses['id_centro_activo'] ?? 0) === $idCentro) {
                    $perteneceCentro = true;
                    break;
                }
            }
        } else {
            $uCentroVal = $uRow['id_centro'] !== null ? (int)$uRow['id_centro'] : 0;
            if ($uCentroVal === $idCentro) {
                foreach ($sesionesActivasPorUsuario[$uid] as $ses) {
                    $sesCentro = ($ses['id_centro_activo'] !== null && (int)$ses['id_centro_activo'] > 0)
                        ? (int)$ses['id_centro_activo']
                        : $uCentroVal;
                    if ($sesCentro === $idCentro) {
                        $perteneceCentro = true;
                        break;
                    }
                }
            }
        }

        if ($perteneceCentro) {
            $usuariosElegiblesMap[$uid] = [
                'id_usuario' => $uid,
                'nombre'     => $uRow['nombre'],
                'rol'        => $rolU,
                'id_centro'  => $idCentro,
            ];
        }
    }

    $report['usuarios_elegibles'] = array_values($usuariosElegiblesMap);
    $report['usuarios_elegibles_count'] = count($report['usuarios_elegibles']);

    // 3. Recolectar candidatos de fcm_tokens y device_tokens (lectura estricta, tolerante a columnas aún no migradas)
    $candidatos = [];
    if (fcmTokensTableExists($pdo)) {
        $stFcm = $pdo->query("SELECT * FROM fcm_tokens");
        foreach ($stFcm->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $candidatos[] = [
                'origen_tabla'  => 'fcm_tokens',
                'id_registro'   => (int)$r['id'],
                'id_usuario'    => (int)$r['id_usuario'],
                'id_centro_tok' => (isset($r['id_centro']) && $r['id_centro'] !== null) ? (int)$r['id_centro'] : null,
                'id_sesion_tok' => (isset($r['id_sesion']) && $r['id_sesion'] !== null) ? (int)$r['id_sesion'] : null,
                'token'         => trim((string)$r['token']),
                'plataforma'    => (string)($r['plataforma'] ?? 'web'),
                'dispositivo_id'=> (string)($r['dispositivo_id'] ?? $r['dispositivo'] ?? ''),
                'activo'        => (($r['estado'] ?? '') === 'activo'),
            ];
        }
    }

    try {
        $hasDevTable = (bool)$pdo->query("SHOW TABLES LIKE 'device_tokens'")->fetch();
        if ($hasDevTable) {
            $stDev = $pdo->query("SELECT * FROM device_tokens");
            foreach ($stDev->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $candidatos[] = [
                    'origen_tabla'  => 'device_tokens',
                    'id_registro'   => (int)$r['id'],
                    'id_usuario'    => (int)$r['usuario_id'],
                    'id_centro_tok' => (isset($r['id_centro']) && $r['id_centro'] !== null) ? (int)$r['id_centro'] : null,
                    'id_sesion_tok' => (isset($r['id_sesion']) && $r['id_sesion'] !== null) ? (int)$r['id_sesion'] : null,
                    'token'         => trim((string)$r['token']),
                    'plataforma'    => (string)($r['plataforma'] ?? 'android'),
                    'dispositivo_id'=> (string)($r['dispositivo_id'] ?? ''),
                    'activo'        => ((int)($r['activo'] ?? 0) === 1),
                ];
            }
        }
    } catch (\Throwable $ignore) {}

    $tokensSeleccionadosMap = [];

    foreach ($candidatos as $cand) {
        $tok = $cand['token'];
        if ($tok === '') {
            continue;
        }
        $masked = SigmurhMongo::maskToken($tok);
        $uid = $cand['id_usuario'];
        $uInfo = $usuariosMap[$uid] ?? null;
        $rolU = $uInfo ? strtolower(trim((string)$uInfo['rol'])) : 'desconocido';
        $uCentro = $uInfo && $uInfo['id_centro'] !== null ? (int)$uInfo['id_centro'] : null;
        $sidTok = $cand['id_sesion_tok'];
        $sesTok = ($sidTok !== null && $sidTok > 0) ? ($todasSesionesPorId[$sidTok] ?? null) : null;

        $motivoExclusion = null;
        $centroActivoSesion = null;

        // Evaluación ordenada de las 7 condiciones obligatorias
        if (!$cand['activo']) {
            $motivoExclusion = 'token_inactivo';
        } elseif (!$uInfo || $uInfo['estado'] !== 'activo') {
            $motivoExclusion = 'usuario_inactivo_o_inexistente';
        } elseif ($idUsuarioFiltro !== null && $uid !== $idUsuarioFiltro) {
            $motivoExclusion = 'usuario_distinto_al_destinatario_especifico';
        } elseif ($rolU === '' || $rolU === 'nube' || !in_array($rolU, $rolesNorm, true)) {
            $motivoExclusion = 'rol_no_autorizado (' . ($rolU !== '' ? $rolU : 'sin_rol') . ')';
        } elseif ($sidTok === null || $sidTok <= 0) {
            // Condición 7 (Escenario 8): Prohibido enviar a tokens sin vínculo verificable a una sesión concreta
            $motivoExclusion = 'token_sin_asociacion_verificable_a_sesion';
        } elseif ($sesTok === null) {
            $motivoExclusion = 'sesion_inexistente (' . $sidTok . ')';
        } elseif ((int)$sesTok['id_usuario'] !== $uid) {
            $motivoExclusion = 'sesion_no_corresponde_al_usuario';
        } elseif (($sesTok['estado'] ?? '') === 'cerrada') {
            // Condición 5 (Escenario 6): Sesión cerrada/revocada bloquea envío aunque el token siga activo
            $motivoExclusion = 'sesion_cerrada_o_revocada';
        } elseif (($sesTok['estado'] ?? '') !== 'activa' || empty($sesTok['es_vigente'])) {
            // Condición 5 (Escenario 7): Sesión expirada bloquea envío aunque el token siga activo
            $motivoExclusion = 'sesion_expirada';
        } else {
            // Condiciones 2 y 4: Pertenencia autorizada y coincidencia exacta del centro activo DE ESA SESIÓN
            if ($rolU === 'administrador_sistema') {
                $centroActivoSesion = (int)($sesTok['id_centro_activo'] ?? 0);
                if ($centroActivoSesion <= 0) {
                    $motivoExclusion = 'admin_sistema_sin_centro_activo_en_sesion';
                } elseif ($centroActivoSesion !== $idCentro) {
                    $motivoExclusion = "admin_sistema_en_otro_centro_activo ({$centroActivoSesion} != {$idCentro})";
                }
            } else {
                $centroActivoSesion = ($sesTok['id_centro_activo'] !== null && (int)$sesTok['id_centro_activo'] > 0)
                    ? (int)$sesTok['id_centro_activo']
                    : (int)($uCentro ?? 0);

                if ($uCentro === null || $uCentro <= 0 || $uCentro !== $idCentro) {
                    $motivoExclusion = 'usuario_pertenece_a_otro_centro (' . ($uCentro ?? 'null') . " != {$idCentro})";
                } elseif ($centroActivoSesion !== $idCentro) {
                    $motivoExclusion = "centro_activo_sesion_distinto ({$centroActivoSesion} != {$idCentro})";
                }
            }
        }

        if ($motivoExclusion !== null) {
            $report['dispositivos_excluidos'][] = [
                'token_masked'         => $masked,
                'origen_tabla'         => $cand['origen_tabla'],
                'id_usuario'           => $uid,
                'rol'                  => $rolU,
                'id_sesion'            => $sidTok,
                'estado_sesion'        => $sesTok['estado'] ?? null,
                'id_centro_user'       => $uCentro,
                'id_centro_sesion'     => $sesTok ? ($sesTok['id_centro_activo'] !== null ? (int)$sesTok['id_centro_activo'] : $uCentro) : null,
                'id_centro_token'      => $cand['id_centro_tok'],
                'plataforma'           => $cand['plataforma'],
                'motivo'               => $motivoExclusion,
            ];
            continue;
        }

        // Token válido y elegible: evitar duplicar el mismo string de token físico
        if (!isset($tokensSeleccionadosMap[$tok])) {
            $tokensSeleccionadosMap[$tok] = [
                'token_masked'     => $masked,
                'origen_tabla'     => $cand['origen_tabla'],
                'id_usuario'       => $uid,
                'nombre_usuario'   => $uInfo['nombre'] ?? '',
                'rol'              => $rolU,
                'id_sesion'        => (int)$sidTok,
                'id_centro'        => $idCentro,
                'id_centro_sesion' => $centroActivoSesion,
                'plataforma'       => $cand['plataforma'],
                'dispositivo_id'   => $cand['dispositivo_id'],
            ];
        }
    }

    $report['dispositivos_seleccionados'] = array_values($tokensSeleccionadosMap);
    $report['dispositivos_seleccionados_count'] = count($report['dispositivos_seleccionados']);
    $report['dispositivos_excluidos_count'] = count($report['dispositivos_excluidos']);
    $report['tokens_limpios'] = array_keys($tokensSeleccionadosMap);
    $report['tokens_enmascarados'] = array_column($report['dispositivos_seleccionados'], 'token_masked');
    $report['_dispositivos_por_token'] = $tokensSeleccionadosMap;

    return $report;
}

/**
 * Ejecuta una evaluación en modo DRY-RUN (prueba en seco sin enviar a Firebase real ni exponer tokens completos).
 */
function fcmEvaluateDryRun(PDO $pdo, array $criteria): array
{
    require_once __DIR__ . '/mongo_client.php';

    $resolution = fcmResolveEligibleRecipientsAndDevices($pdo, $criteria);
    $selectedCount = $resolution['dispositivos_seleccionados_count'];
    $resultadoEsperado = $selectedCount > 0
        ? "SE_ENVIARIA_A_{$selectedCount}_DISPOSITIVOS_DEL_CENTRO_{$resolution['id_centro_objetivo']}"
        : "SIN_DISPOSITIVOS_ELEGIBLES_EN_CENTRO_{$resolution['id_centro_objetivo']}";

    return [
        'modo'                             => 'dry_run',
        'evento_que_origina'               => $resolution['evento_origen'],
        'id_centro_objetivo'               => $resolution['id_centro_objetivo'],
        'roles_autorizados'                => $resolution['roles_autorizados'],
        'motivo_bloqueo_global'            => $resolution['motivo_bloqueo_global'] ?? null,
        'regla_aplicada_admin_sistema'     => $resolution['regla_admin_sistema'],
        'usuarios_elegibles_count'         => $resolution['usuarios_elegibles_count'],
        'usuarios_elegibles'               => $resolution['usuarios_elegibles'],
        'dispositivos_seleccionados_count' => $resolution['dispositivos_seleccionados_count'],
        'dispositivos_seleccionados'       => $resolution['dispositivos_seleccionados'],
        'dispositivos_excluidos_count'     => $resolution['dispositivos_excluidos_count'],
        'dispositivos_excluidos'           => $resolution['dispositivos_excluidos'],
        'resultado_esperado'               => $resultadoEsperado,
        'estado_diferenciado'              => 'simulado_dry_run',
    ];
}

function fcmGetActiveTokensForUser(PDO $pdo, int $idUsuario, ?int $idCentro = null): array
{
    if (!fcmTokensTableExists($pdo) || $idCentro === null || $idCentro <= 0 || $idUsuario <= 0) {
        return [];
    }
    $res = fcmResolveEligibleRecipientsAndDevices($pdo, [
        'id_centro'  => $idCentro,
        'id_usuario' => $idUsuario,
        'roles'      => ['administrador_sistema', 'administrador', 'mecanico'],
    ]);
    return $res['tokens_limpios'];
}

function fcmGetActiveTokensForRoles(PDO $pdo, array $roles, ?int $idCentro = null): array
{
    if (!fcmTokensTableExists($pdo) || empty($roles) || $idCentro === null || $idCentro <= 0) {
        return [];
    }
    $res = fcmResolveEligibleRecipientsAndDevices($pdo, [
        'id_centro' => $idCentro,
        'roles'     => $roles,
    ]);
    return $res['tokens_limpios'];
}

function fcmDeactivateToken(PDO $pdo, string $token): void
{
    if (trim($token) === '' || fcmIsDryRun()) {
        return;
    }
    if (fcmTokensTableExists($pdo)) {
        $stmt = $pdo->prepare("UPDATE fcm_tokens SET estado = 'inactivo', fecha_actualizacion = NOW() WHERE token = :token");
        $stmt->execute([':token' => $token]);
    }
    try {
        $stmtDev = $pdo->prepare("UPDATE device_tokens SET activo = 0, ultimo_acceso = NOW() WHERE token = :token");
        $stmtDev->execute([':token' => $token]);
    } catch (\Throwable $ignore) {}
}

/**
 * Envía push a una lista de tokens seleccionados; realiza re-validación concurrente justo antes de cada envío.
 */
function fcmSendToTokens(
    PDO $pdo,
    array $tokens,
    string $title,
    string $body,
    array $data = [],
    array $devicesByToken = [],
    array $rolesNorm = ['administrador_sistema', 'administrador', 'mecanico']
): array {
    require_once __DIR__ . '/mongo_client.php';
    $sent = 0;
    $failed = 0;
    $abortedConcurrent = 0;
    $purgedMasked = [];
    $unique = array_unique(array_filter(array_map('trim', $tokens)));

    $idCentroData = isset($data['id_centro']) ? (int)$data['id_centro'] : 0;
    if ($idCentroData <= 0) {
        return [
            'sent'                      => 0,
            'failed'                    => 0,
            'aborted_concurrent'        => count($unique),
            'total'                     => count($unique),
            'skipped'                   => true,
            'reason'                    => 'id_centro_requerido',
            'tokens_invalidos_purgados' => [],
        ];
    }

    if (empty($devicesByToken) && !empty($unique)) {
        $resolvedFallback = fcmResolveEligibleRecipientsAndDevices($pdo, [
            'id_centro' => $idCentroData,
            'roles'     => $rolesNorm,
        ]);
        $devicesByToken = $resolvedFallback['_dispositivos_por_token'] ?? [];
    }

    $verifiedTokens = [];
    foreach ($unique as $token) {
        if (!isset($devicesByToken[$token])) {
            $abortedConcurrent++;
            continue;
        }
        $metaDev = $devicesByToken[$token];
        $recheck = fcmReverifyDeviceSessionJustBeforeSend(
            $pdo,
            (int)($metaDev['id_sesion'] ?? 0),
            (int)($metaDev['id_usuario'] ?? 0),
            $idCentroData,
            $rolesNorm
        );
        if (!$recheck['allowed']) {
            $abortedConcurrent++;
            continue;
        }
        $verifiedTokens[] = $token;
    }

    if (fcmIsDryRun()) {
        return [
            'sent'                      => 0,
            'failed'                    => 0,
            'aborted_concurrent'        => $abortedConcurrent,
            'total'                     => count($verifiedTokens),
            'dry_run'                   => true,
            'tokens_invalidos_purgados' => [],
        ];
    }

    foreach ($verifiedTokens as $token) {
        $metaDev = $devicesByToken[$token] ?? [];
        $tokenData = $data;
        if (empty($tokenData['plataforma']) && !empty($metaDev['plataforma'])) {
            $tokenData['plataforma'] = (string)$metaDev['plataforma'];
        }
        $result = fcmSendToToken($token, $title, $body, $tokenData);
        if (!empty($result['ok'])) {
            $sent++;
            continue;
        }
        $failed++;
        if (!empty($result['invalid_token']) && !fcmIsDryRun()) {
            fcmDeactivateToken($pdo, $token);
            $purgedMasked[] = SigmurhMongo::maskToken($token);
        }
    }

    return [
        'sent'                      => $sent,
        'failed'                    => $failed,
        'aborted_concurrent'        => $abortedConcurrent,
        'total'                     => count($unique),
        'tokens_invalidos_purgados' => $purgedMasked,
    ];
}

function fcmSendToUser(PDO $pdo, int $idUsuario, string $title, string $body, array $data = [], ?int $idCentro = null): array
{
    $centro = $idCentro ?? (!empty($data['id_centro']) ? (int)$data['id_centro'] : null);
    if ($centro === null || $centro <= 0) {
        return ['sent' => 0, 'failed' => 0, 'total' => 0, 'skipped' => true, 'reason' => 'id_centro_requerido'];
    }
    $data['id_centro'] = (string)$centro;
    $res = fcmResolveEligibleRecipientsAndDevices($pdo, [
        'id_centro'  => $centro,
        'id_usuario' => $idUsuario,
        'roles'      => ['administrador_sistema', 'administrador', 'mecanico'],
    ]);
    return fcmSendToTokens(
        $pdo,
        $res['tokens_limpios'],
        $title,
        $body,
        $data,
        $res['_dispositivos_por_token'] ?? [],
        $res['roles_autorizados'] ?? ['administrador_sistema', 'administrador', 'mecanico']
    );
}

function fcmSendToRoles(PDO $pdo, array $roles, string $title, string $body, array $data = [], ?int $idCentro = null): array
{
    $centro = $idCentro ?? (!empty($data['id_centro']) ? (int)$data['id_centro'] : null);
    if ($centro === null || $centro <= 0 || empty($roles)) {
        return ['sent' => 0, 'failed' => 0, 'total' => 0, 'skipped' => true, 'reason' => 'id_centro_requerido'];
    }
    $data['id_centro'] = (string)$centro;
    $res = fcmResolveEligibleRecipientsAndDevices($pdo, [
        'id_centro' => $centro,
        'roles'     => $roles,
    ]);
    return fcmSendToTokens(
        $pdo,
        $res['tokens_limpios'],
        $title,
        $body,
        $data,
        $res['_dispositivos_por_token'] ?? [],
        $res['roles_autorizados'] ?? fcmNormalizeAllowedRoles($roles)
    );
}

/**
 * Punto de extensión: disparar push al crear/actualizar alertas del centro.
 * Garantiza aislamiento estricto por centro de trabajo y respeta globalmente SIGMURH_FCM_DRY_RUN.
 */
function fcmDispatchCentroEvent(PDO $pdo, string $eventType, array $context = []): array
{
    require_once __DIR__ . '/mongo_client.php';

    if (!empty($context['topic']) || !empty($context['condition'])) {
        fcmAssertTopicSendForbidden((string)($context['topic'] ?? $context['condition']));
    }

    $idCentro = !empty($context['id_centro']) ? (int)$context['id_centro'] : 0;
    $idNotifMysql = !empty($context['id_notificacion']) ? (int)$context['id_notificacion'] : null;
    $isDryRun = !empty($context['dry_run']) || fcmIsDryRun();
    $skipAuditWrite = !empty($context['skip_audit_write']);

    $title = strip_tags((string)($context['titulo'] ?? $context['title'] ?? 'SIGMURH'));
    $body = strip_tags((string)($context['mensaje'] ?? $context['body'] ?? $context['descripcion'] ?? 'Nueva alerta operativa'));
    $roles = $context['roles'] ?? ['administrador_sistema', 'administrador', 'mecanico'];
    $idUsuario = !empty($context['id_usuario']) ? (int)$context['id_usuario'] : null;
    $moduloDestino = (string)($context['modulo_destino'] ?? $context['modulo'] ?? '');
    $idRelacionado = $context['id_relacionado'] ?? null;

    if ($idCentro <= 0) {
        return ['sent' => 0, 'skipped' => true, 'reason' => 'id_centro_requerido'];
    }

    if ($isDryRun) {
        $dryReport = fcmEvaluateDryRun($pdo, [
            'evento'         => $eventType,
            'id_centro'      => $idCentro,
            'id_usuario'     => $idUsuario,
            'roles'          => $roles,
            'modulo_destino' => $moduloDestino,
            'id_relacionado' => $idRelacionado,
        ]);
        if (!$skipAuditWrite) {
            SigmurhMongo::registrarDespachoPushDocumental($pdo, $idCentro, $idNotifMysql, [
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
        return $dryReport;
    }

    if (!fcmIsConfigured() || !fcmTokensTableExists($pdo)) {
        return ['sent' => 0, 'skipped' => true, 'reason' => 'fcm_no_configurado'];
    }

    $data = [
        'event'          => $eventType,
        'tipo'           => (string)($context['tipo'] ?? $eventType),
        'modulo'         => $moduloDestino,
        'id_relacionado' => (string)($idRelacionado ?? ''),
        'url'            => (string)($context['url'] ?? ''),
        'id_centro'      => (string)$idCentro,
        'timestamp'      => date('c'),
    ];

    // En ejecución CLI o si se solicita síncrono, ejecutar directamente para registrar métricas exactas
    if (php_sapi_name() === 'cli' || !empty($context['sync'])) {
        $resolution = fcmResolveEligibleRecipientsAndDevices($pdo, [
            'evento'         => $eventType,
            'id_centro'      => $idCentro,
            'id_usuario'     => $idUsuario,
            'roles'          => $roles,
            'modulo_destino' => $moduloDestino,
            'id_relacionado' => $idRelacionado,
        ]);
        $tokens = $resolution['tokens_limpios'];
        $sendRes = !empty($tokens)
            ? fcmSendToTokens(
                $pdo,
                $tokens,
                $title,
                $body,
                $data,
                $resolution['_dispositivos_por_token'] ?? [],
                $resolution['roles_autorizados'] ?? fcmNormalizeAllowedRoles($roles)
            )
            : ['sent' => 0, 'failed' => 0, 'aborted_concurrent' => 0, 'total' => 0, 'tokens_invalidos_purgados' => []];

        $estadoEnvio = empty($tokens)
            ? 'sin_destinatarios'
            : ($sendRes['sent'] > 0 && $sendRes['failed'] === 0
                ? 'aceptada_fcm'
                : ($sendRes['sent'] > 0 ? 'error_parcial' : 'fallo_envio'));

        if (!$skipAuditWrite) {
            SigmurhMongo::registrarDespachoPushDocumental($pdo, $idCentro, $idNotifMysql, [
                'modo'                       => 'real',
                'estado_envio'               => $estadoEnvio,
                'usuarios_elegibles'         => $resolution['usuarios_elegibles_count'],
                'dispositivos_seleccionados' => $resolution['dispositivos_seleccionados_count'],
                'dispositivos_excluidos'     => $resolution['dispositivos_excluidos_count'],
                'exitosos'                   => $sendRes['sent'],
                'fallidos'                   => $sendRes['failed'],
                'tokens_enmascarados'        => $resolution['tokens_enmascarados'],
                'tokens_invalidos_purgados'  => $sendRes['tokens_invalidos_purgados'],
            ]);
        }

        return array_merge($sendRes, [
            'estado_envio'                => $estadoEnvio,
            'id_centro'                   => $idCentro,
            'usuarios_elegibles_count'    => $resolution['usuarios_elegibles_count'],
            'dispositivos_excluidos_count'=> $resolution['dispositivos_excluidos_count'],
        ]);
    }

    // Registrar hook de ejecución no bloqueante post-respuesta HTTP (resuelve destinatarios en el instante del envío)
    register_shutdown_function(function() use ($pdo, $eventType, $idUsuario, $roles, $moduloDestino, $idRelacionado, $title, $body, $data, $idCentro, $idNotifMysql, $skipAuditWrite) {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            $resolution = fcmResolveEligibleRecipientsAndDevices($pdo, [
                'evento'         => $eventType,
                'id_centro'      => $idCentro,
                'id_usuario'     => $idUsuario,
                'roles'          => $roles,
                'modulo_destino' => $moduloDestino,
                'id_relacionado' => $idRelacionado,
            ]);
            $tokens = $resolution['tokens_limpios'];
            $sendRes = !empty($tokens)
                ? fcmSendToTokens(
                    $pdo,
                    $tokens,
                    $title,
                    $body,
                    $data,
                    $resolution['_dispositivos_por_token'] ?? [],
                    $resolution['roles_autorizados'] ?? fcmNormalizeAllowedRoles($roles)
                )
                : ['sent' => 0, 'failed' => 0, 'aborted_concurrent' => 0, 'total' => 0, 'tokens_invalidos_purgados' => []];

            $estadoEnvio = empty($tokens)
                ? 'sin_destinatarios'
                : ($sendRes['sent'] > 0 && $sendRes['failed'] === 0
                    ? 'aceptada_fcm'
                    : ($sendRes['sent'] > 0 ? 'error_parcial' : 'fallo_envio'));

            if (!$skipAuditWrite) {
                SigmurhMongo::registrarDespachoPushDocumental($pdo, $idCentro, $idNotifMysql, [
                    'modo'                       => 'real',
                    'estado_envio'               => $estadoEnvio,
                    'usuarios_elegibles'         => $resolution['usuarios_elegibles_count'],
                    'dispositivos_seleccionados' => $resolution['dispositivos_seleccionados_count'],
                    'dispositivos_excluidos'     => $resolution['dispositivos_excluidos_count'],
                    'exitosos'                   => $sendRes['sent'],
                    'fallidos'                   => $sendRes['failed'],
                    'tokens_enmascarados'        => $resolution['tokens_enmascarados'],
                    'tokens_invalidos_purgados'  => $sendRes['tokens_invalidos_purgados'],
                ]);
            }
        } catch (\Throwable $e) {
            error_log("Error en shutdown FCM: " . $e->getMessage());
        }
    });

    return ['sent' => 0, 'queued' => true, 'id_centro' => $idCentro];
}

<?php
/**
 * RF-21 / RF-22 / RF-23: Alertas de mantenimiento preventivo (horas, km, tiempo).
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/notification_dispatcher.php';

const ALERTAS_TIPOS_PREVENTIVO = ['mantenimiento', 'horas', 'kilometros', 'tiempo'];

function etiquetaUnidad(array $u): string
{
    $nombre = trim((string)($u['nombre_unidad'] ?? 'Unidad'));
    $eco = trim((string)($u['numero_economico'] ?? ''));
    return $eco !== '' ? "{$nombre} {$eco}" : $nombre;
}

function obtenerServiciosRecientes(PDO $pdo, int $idUnidad, int $limit = 15): array
{
    $stmt = $pdo->prepare("SELECT id_servicio, fecha_servicio, tipo_mantenimiento, horas_trabajo, kilometraje
        FROM servicios_mecanicos
        WHERE id_unidad = :id
        ORDER BY fecha_servicio DESC, id_servicio DESC
        LIMIT :lim");
    $stmt->bindValue(':id', $idUnidad, PDO::PARAM_INT);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function obtenerLecturaYBaseline(PDO $pdo, int $idUnidad, string $campo): array
{
    $servicios = obtenerServiciosRecientes($pdo, $idUnidad);
    if (empty($servicios)) {
        return ['actual' => null, 'baseline' => null];
    }

    $actual = null;
    $baseline = null;
    $idUltimo = (int)$servicios[0]['id_servicio'];

    foreach ($servicios as $row) {
        if ($row[$campo] === null || $row[$campo] === '') {
            continue;
        }
        $valor = (float)$row[$campo];
        if ($actual === null) {
            $actual = $valor;
            continue;
        }
        if ($baseline === null) {
            $baseline = $valor;
            break;
        }
    }

    if ($actual !== null && $baseline === null) {
        foreach ($servicios as $row) {
            if ((int)$row['id_servicio'] === $idUltimo) {
                continue;
            }
            if ($row['tipo_mantenimiento'] === 'preventivo' && $row[$campo] !== null && $row[$campo] !== '') {
                $baseline = (float)$row[$campo];
                break;
            }
        }
    }

    return ['actual' => $actual, 'baseline' => $baseline];
}

function obtenerFechaUltimoServicio(PDO $pdo, int $idUnidad, bool $soloPreventivo = false): ?string
{
    $sql = "SELECT fecha_servicio FROM servicios_mecanicos WHERE id_unidad = :id";
    if ($soloPreventivo) {
        $sql .= " AND tipo_mantenimiento = 'preventivo'";
    }
    $sql .= " ORDER BY fecha_servicio DESC, id_servicio DESC LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $idUnidad]);
    $fecha = $stmt->fetchColumn();

    if ($fecha) {
        return (string)$fecha;
    }

    $stmtU = $pdo->prepare("SELECT fecha_registro FROM unidades WHERE id_unidad = :id LIMIT 1");
    $stmtU->execute([':id' => $idUnidad]);
    $fechaReg = $stmtU->fetchColumn();

    return $fechaReg ? (string)$fechaReg : null;
}

function forensicLogAlertInsert(string $tabla, string $tipo, $idRel, string $titulo): void
{
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
    $stack = [];
    foreach ($trace as $i => $t) {
        $file = isset($t['file']) ? basename($t['file']) : 'unknown';
        $line = $t['line'] ?? 0;
        $func = $t['function'] ?? 'unknown';
        $stack[] = "#{$i} {$file}:{$line} -> {$func}()";
    }

    $logLine = sprintf(
        "[%s] INSERT EN %s | Tipo: %s | ID Rel: %s | Titulo: %s | Stack: %s\n",
        date('Y-m-d H:i:s'),
        strtoupper($tabla),
        $tipo,
        var_export($idRel, true),
        $titulo,
        implode(' || ', $stack)
    );

    $logDir = sys_get_temp_dir();
    $logFile = $logDir . '/sigmurh_forensic_alert_inserts.log';
    @file_put_contents($logFile, $logLine, FILE_APPEND);
}

/**
 * Resuelve el id_centro de manera estricta y contextual para alertas y notificaciones.
 * Prioridad:
 * 1. $data['id_centro'] explícito (>0).
 * 2. $data['metadata']['id_centro'] (>0).
 * 3. Búsqueda directa en la base de datos por la entidad relacionada (unidades, refacciones, herramientas).
 * 4. Centro activo de la sesión del usuario en ejecución.
 * 5. Fallback a 1 únicamente como último recurso si no se puede determinar.
 */
function resolverCentroEntidadContexto(PDO $pdo, array $data): int
{
    if (!empty($data['id_centro']) && (int)$data['id_centro'] > 0) {
        return (int)$data['id_centro'];
    }

    $meta = $data['metadata'] ?? [];
    if (is_string($meta)) {
        $meta = json_decode($meta, true) ?: [];
    }
    if (is_array($meta) && !empty($meta['id_centro']) && (int)$meta['id_centro'] > 0) {
        return (int)$meta['id_centro'];
    }

    $idUnidad = !empty($data['id_unidad']) ? (int)$data['id_unidad'] : (!empty($meta['id_unidad']) ? (int)$meta['id_unidad'] : null);
    $idRefaccion = !empty($data['id_refaccion']) ? (int)$data['id_refaccion'] : (!empty($meta['id_refaccion']) ? (int)$meta['id_refaccion'] : null);
    $idHerramienta = !empty($data['id_herramienta']) ? (int)$data['id_herramienta'] : (!empty($meta['id_herramienta']) ? (int)$meta['id_herramienta'] : null);

    $modulo = $data['modulo_destino'] ?? null;
    $idRel = !empty($data['id_relacionado']) ? (int)$data['id_relacionado'] : null;

    if ($idUnidad === null && $modulo === 'unidades' && $idRel > 0) {
        $idUnidad = $idRel;
    }
    if ($idRefaccion === null && $modulo === 'refacciones' && $idRel > 0) {
        $idRefaccion = $idRel;
    }
    if ($idHerramienta === null && $modulo === 'herramientas' && $idRel > 0) {
        $idHerramienta = $idRel;
    }

    try {
        if ($idUnidad > 0) {
            $stmt = $pdo->prepare("SELECT id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
            $stmt->execute([$idUnidad]);
            $c = $stmt->fetchColumn();
            if ($c && (int)$c > 0) return (int)$c;
        }
        if ($idRefaccion > 0) {
            $stmt = $pdo->prepare("SELECT id_centro FROM refacciones WHERE id_refaccion = ? LIMIT 1");
            $stmt->execute([$idRefaccion]);
            $c = $stmt->fetchColumn();
            if ($c && (int)$c > 0) return (int)$c;
        }
        if ($idHerramienta > 0) {
            $stmt = $pdo->prepare("SELECT id_centro FROM herramientas WHERE id_herramienta = ? LIMIT 1");
            $stmt->execute([$idHerramienta]);
            $c = $stmt->fetchColumn();
            if ($c && (int)$c > 0) return (int)$c;
        }
    } catch (\Throwable $e) {
        error_log("Error en resolverCentroEntidadContexto al consultar entidad: " . $e->getMessage());
    }

    if (isset($_SESSION['id_centro_activo']) && (int)$_SESSION['id_centro_activo'] > 0) {
        return (int)$_SESSION['id_centro_activo'];
    }
    if (isset($_SESSION['user']['id_centro_activo']) && (int)$_SESSION['user']['id_centro_activo'] > 0) {
        return (int)$_SESSION['user']['id_centro_activo'];
    }
    if (isset($_SESSION['user']['id_centro']) && (int)$_SESSION['user']['id_centro'] > 0) {
        return (int)$_SESSION['user']['id_centro'];
    }

    return 1;
}

/**
 * Punto central ÚNICO de persistencia e idempotencia para alertas en el sistema.
 * Garantiza mediante transacción y SELECT ... FOR UPDATE que mientras exista
 * una alerta en estado ('pendiente', 'vista') para una entidad y tipo,
 * NUNCA se cree un segundo registro (INSERT). Si existe, ejecuta UPDATE.
 */
function crearOActualizarAlerta(PDO $pdo, array $data): bool
{
    $tipoAlerta    = (string)($data['tipo_alerta'] ?? 'general');
    $titulo        = (string)($data['titulo'] ?? 'Alerta');
    $mensaje       = (string)($data['mensaje'] ?? $data['descripcion'] ?? '');
    $descripcion   = (string)($data['descripcion'] ?? $mensaje);
    $modulo        = $data['modulo_destino'] ?? null;
    
    $idUnidad      = !empty($data['id_unidad']) ? (int)$data['id_unidad'] : null;
    $idRefaccion   = !empty($data['id_refaccion']) ? (int)$data['id_refaccion'] : null;
    $idHerramienta = !empty($data['id_herramienta']) ? (int)$data['id_herramienta'] : null;
    $idPrestamo    = !empty($data['id_prestamo']) ? (int)$data['id_prestamo'] : null;
    $idRelacionado = !empty($data['id_relacionado'])
        ? (int)$data['id_relacionado']
        : ($idPrestamo ?: ($idUnidad ?: ($idRefaccion ?: $idHerramienta)));

    $whereEntity = [];
    $paramsCheck = [
        ':tipo_alerta_1' => $tipoAlerta,
        ':tipo_alerta_2' => $tipoAlerta,
    ];

    if ($idRefaccion !== null) {
        $whereEntity[] = 'id_refaccion = :id_ref_check';
        $paramsCheck[':id_ref_check'] = $idRefaccion;
    }
    if ($idUnidad !== null) {
        $whereEntity[] = 'id_unidad = :id_uni_check';
        $paramsCheck[':id_uni_check'] = $idUnidad;
    }
    if ($idHerramienta !== null) {
        if ($idPrestamo !== null) {
            $whereEntity[] = "(id_herramienta = :id_her_check AND id_relacionado = :id_rel_loan AND titulo LIKE 'Préstamo vencido:%')";
            $paramsCheck[':id_her_check'] = $idHerramienta;
            $paramsCheck[':id_rel_loan'] = $idPrestamo;
        } else {
            $whereEntity[] = "(id_herramienta = :id_her_check AND titulo NOT LIKE 'Préstamo vencido:%')";
            $paramsCheck[':id_her_check'] = $idHerramienta;
        }
    }

    if (empty($whereEntity)) {
        if ($idRelacionado !== null) {
            $whereEntity[] = 'id_relacionado = :id_rel_check';
            $paramsCheck[':id_rel_check'] = $idRelacionado;
        } else {
            return false;
        }
    }

    $entityClause = '(' . implode(' OR ', $whereEntity) . ')';

    $lockName = "al_lck_{$idRelacionado}_{$tipoAlerta}";
    if (strlen($lockName) > 64) {
        $lockName = 'al_lck_' . md5($lockName);
    }
    $stmtLock = $pdo->prepare("SELECT GET_LOCK(?, 10)");
    $stmtLock->execute([$lockName]);

    $inTransactionHere = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $inTransactionHere = true;
    }

    try {
        $sqlCheck = "SELECT id_alerta, titulo, mensaje FROM alertas 
                     WHERE {$entityClause} 
                       AND (tipo_alerta = :tipo_alerta_1 OR (tipo_alerta IN ('stock_bajo', 'alerta_stock') AND :tipo_alerta_2 IN ('stock_bajo', 'alerta_stock')))
                       AND estado IN ('pendiente', 'vista') 
                     ORDER BY id_alerta DESC LIMIT 1 FOR UPDATE";

        $stmtCheck = $pdo->prepare($sqlCheck);
        $stmtCheck->execute($paramsCheck);
        $existente = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existente) {
            $alertaCambio = ($existente['mensaje'] !== $mensaje || $existente['titulo'] !== $titulo);
            $idAlertaExistente = (int)$existente['id_alerta'];
            $idCentroFinal = resolverCentroEntidadContexto($pdo, $data);
            $moduloFinal = $modulo ?: ($idUnidad ? 'unidades' : ($idRefaccion ? 'refacciones' : ($idHerramienta ? 'herramientas' : 'general')));

            if ($alertaCambio) {
                $sqlUpdate = "UPDATE alertas 
                              SET titulo = :upd_titulo, mensaje = :upd_mensaje, descripcion = :upd_descripcion, fecha_alerta = NOW() 
                              WHERE id_alerta = :upd_id_alerta";
                $stmtUpdate = $pdo->prepare($sqlUpdate);
                $stmtUpdate->execute([
                    ':upd_titulo' => $titulo,
                    ':upd_mensaje' => $mensaje,
                    ':upd_descripcion' => $descripcion,
                    ':upd_id_alerta' => $idAlertaExistente,
                ]);
            }

            if ($inTransactionHere) {
                $pdo->commit();
            }

            if ($alertaCambio) {
                require_once __DIR__ . '/mongo_client.php';
                $evType = !empty($data['tipo_evento_mongo'])
                    ? (string)$data['tipo_evento_mongo']
                    : strtoupper($tipoAlerta === 'stock_bajo' ? 'STOCK_MINIMO_ALCANZADO' : 'ALERTA_' . $tipoAlerta);
                SigmurhMongo::registrarEventoOperativo($pdo, [
                    'id_centro'       => $idCentroFinal,
                    'categoria'       => $moduloFinal,
                    'tipo_evento'     => $evType,
                    'idempotency_key' => "ev_alerta_f3_{$idCentroFinal}_{$idAlertaExistente}",
                    'referencia_relacional' => [
                        'tipo_entidad' => $moduloFinal,
                        'id_entidad'   => (int)$idRelacionado,
                    ],
                    'detalles' => [
                        'id_alerta_mysql' => $idAlertaExistente,
                        'tipo_alerta'     => $tipoAlerta,
                        'titulo'          => $titulo,
                        'mensaje'         => $mensaje,
                        'actualizada'     => true,
                    ],
                ]);
            }
            return $alertaCambio;
        }

        $idCentroFinal = resolverCentroEntidadContexto($pdo, $data);
        $moduloFinal = $modulo ?: ($idUnidad ? 'unidades' : ($idRefaccion ? 'refacciones' : ($idHerramienta ? 'herramientas' : 'general')));

        $sqlInsert = "INSERT INTO alertas (
            tipo_alerta, titulo, descripcion, mensaje, id_unidad, id_refaccion, id_herramienta, modulo_destino, id_relacionado, estado, fecha_alerta, id_centro
        ) VALUES (
            :ins_tipo, :ins_titulo, :ins_descripcion, :ins_mensaje, :ins_id_unidad, :ins_id_refaccion, :ins_id_herramienta, :ins_modulo, :ins_id_rel, 'pendiente', NOW(), :ins_id_centro
        )";

        $stmtInsert = $pdo->prepare($sqlInsert);
        forensicLogAlertInsert('alertas', $tipoAlerta, $idRelacionado, $titulo);
        $stmtInsert->execute([
            ':ins_tipo' => $tipoAlerta,
            ':ins_titulo' => $titulo,
            ':ins_descripcion' => $descripcion,
            ':ins_mensaje' => $mensaje,
            ':ins_id_unidad' => $idUnidad,
            ':ins_id_refaccion' => $idRefaccion,
            ':ins_id_herramienta' => $idHerramienta,
            ':ins_modulo' => $moduloFinal,
            ':ins_id_rel' => $idRelacionado,
            ':ins_id_centro' => $idCentroFinal,
        ]);
        $newIdAlerta = (int)$pdo->lastInsertId();

        if ($inTransactionHere) {
            $pdo->commit();
        }

        require_once __DIR__ . '/mongo_client.php';
        $evType = !empty($data['tipo_evento_mongo'])
            ? (string)$data['tipo_evento_mongo']
            : strtoupper($tipoAlerta === 'stock_bajo' ? 'STOCK_MINIMO_ALCANZADO' : 'ALERTA_' . $tipoAlerta);
        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => $idCentroFinal,
            'categoria'       => $moduloFinal,
            'tipo_evento'     => $evType,
            'idempotency_key' => "ev_alerta_f3_{$idCentroFinal}_{$newIdAlerta}",
            'referencia_relacional' => [
                'tipo_entidad' => $moduloFinal,
                'id_entidad'   => (int)$idRelacionado,
            ],
            'detalles' => [
                'id_alerta_mysql' => $newIdAlerta,
                'tipo_alerta'     => $tipoAlerta,
                'titulo'          => $titulo,
                'mensaje'         => $mensaje,
            ],
        ]);
        return true;
    } catch (\Throwable $ex) {
        if ($inTransactionHere && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (strpos($ex->getMessage(), '1062') !== false || strpos($ex->getMessage(), 'Integrity constraint') !== false) {
            return false;
        }
        throw $ex;
    } finally {
        $stmtRel = $pdo->prepare("SELECT RELEASE_LOCK(?)");
        $stmtRel->execute([$lockName]);
    }
}

/**
 * Alias de compatibilidad para crearOActualizarAlerta.
 */
function upsertAlertaIdempotente(PDO $pdo, array $data): bool
{
    return crearOActualizarAlerta($pdo, $data);
}

/**
 * Punto central ÚNICO de persistencia e idempotencia para la tabla `notificaciones`.
 */
function crearOActualizarNotificacion(PDO $pdo, array $data): bool
{
    $tipo          = (string)($data['tipo'] ?? 'general');
    $titulo        = (string)($data['titulo'] ?? 'Notificación');
    $mensaje       = (string)($data['mensaje'] ?? '');
    $modulo        = (string)($data['modulo_destino'] ?? 'general');
    $idRelacionado = !empty($data['id_relacionado']) ? (int)$data['id_relacionado'] : null;
    $metadata      = isset($data['metadata']) ? (is_array($data['metadata']) ? json_encode($data['metadata'], JSON_UNESCAPED_UNICODE) : (string)$data['metadata']) : null;
    $rolDestino    = $data['rol_destino'] ?? 'administrador';

    $metaInputArr  = is_array($data['metadata'] ?? null)
        ? $data['metadata']
        : (is_string($data['metadata'] ?? null) ? (json_decode((string)$data['metadata'], true) ?: []) : []);
    $idPrestamoNotif = ($tipo === 'prestamo_vencido' && !empty($metaInputArr['id_prestamo']))
        ? (int)$metaInputArr['id_prestamo']
        : null;

    $lockSuffix = $idPrestamoNotif !== null ? "{$idRelacionado}_p{$idPrestamoNotif}" : (string)$idRelacionado;
    $lockName = "notif_lck_{$modulo}_{$lockSuffix}_{$tipo}";
    if (strlen($lockName) > 64) {
        $lockName = 'notif_lck_' . md5($lockName);
    }
    $stmtLock = $pdo->prepare("SELECT GET_LOCK(?, 10)");
    $stmtLock->execute([$lockName]);

    $inTransactionHere = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $inTransactionHere = true;
    }

    try {
        if ($idRelacionado !== null) {
            $paramsCheckN = [
                ':chk_modulo' => $modulo,
                ':chk_id_rel' => $idRelacionado,
                ':chk_tipo'   => $tipo,
            ];
            $loanClauseN = '';
            if ($idPrestamoNotif !== null) {
                $loanClauseN = " AND metadata IS NOT NULL AND JSON_VALID(metadata) = 1 AND CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.id_prestamo')) AS UNSIGNED) = :chk_id_prestamo";
                $paramsCheckN[':chk_id_prestamo'] = $idPrestamoNotif;
            }

            $sqlCheck = "SELECT id_notificacion, titulo, mensaje FROM notificaciones 
                         WHERE modulo_destino = :chk_modulo 
                           AND id_relacionado = :chk_id_rel 
                           AND tipo = :chk_tipo
                           AND estado_resolucion = 'pendiente'{$loanClauseN}
                         ORDER BY id_notificacion DESC LIMIT 1 FOR UPDATE";
            $stmtCheck = $pdo->prepare($sqlCheck);
            $stmtCheck->execute($paramsCheckN);
            $existente = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if ($existente) {
                $mensajeCambio = ($existente['mensaje'] !== $mensaje || $existente['titulo'] !== $titulo);
                $idNotifExistente = (int)$existente['id_notificacion'];
                $idCentroFinal = resolverCentroEntidadContexto($pdo, $data);

                if ($mensajeCambio) {
                    $sqlUpdate = "UPDATE notificaciones 
                                  SET titulo = :upd_tit, mensaje = :upd_msg, metadata = COALESCE(:upd_meta, metadata) 
                                  WHERE id_notificacion = :upd_id_notif";
                    $stmtUpdate = $pdo->prepare($sqlUpdate);
                    $stmtUpdate->execute([
                        ':upd_tit' => $titulo,
                        ':upd_msg' => $mensaje,
                        ':upd_meta' => $metadata,
                        ':upd_id_notif' => $idNotifExistente,
                    ]);

                    try {
                        // Encolar push diferido (sin I/O externa): rol_destino e id_centro obligatorios
                        if (function_exists('queuePushNotification')) {
                            queuePushNotification($pdo, array_merge($data, [
                                'id_notificacion' => $idNotifExistente,
                                'notification_id' => $idNotifExistente,
                                'id_centro'       => $idCentroFinal,
                                'rol_destino'     => $rolDestino,
                            ]));
                        }
                    } catch (\Throwable $pushErr) {
                        error_log("Error al encolar Push Notification en actualización: " . $pushErr->getMessage());
                    }
                }

                if ($inTransactionHere) {
                    $pdo->commit();
                }

                if ($mensajeCambio) {
                    require_once __DIR__ . '/mongo_client.php';
                    $metaArr = is_array($data['metadata'] ?? null) ? $data['metadata'] : (is_string($metadata) ? (json_decode($metadata, true) ?: []) : []);
                    SigmurhMongo::sincronizarNotificacionDocumental($pdo, [
                        'id_centro'             => $idCentroFinal,
                        'id_notificacion_mysql' => $idNotifExistente,
                        'tipo'                  => $tipo,
                        'titulo'                => $titulo,
                        'mensaje'               => $mensaje,
                        'rol_destino'           => $rolDestino,
                        'modulo_destino'        => $modulo,
                        'id_relacionado'        => $idRelacionado,
                        'metadata'              => $metaArr,
                    ]);
                }
                return $mensajeCambio;
            }
        }

        $idCentroFinal = resolverCentroEntidadContexto($pdo, $data);
        $sqlInsert = "INSERT INTO notificaciones (
            id_usuario, rol_destino, tipo, titulo, mensaje, leido, 
            estado_resolucion, modulo_destino, id_relacionado, fecha_creacion, metadata, id_centro
        ) VALUES (
            NULL, :ins_rol, :ins_tipo, :ins_tit, :ins_msg, 0,
            'pendiente', :ins_mod, :ins_id_rel, NOW(), :ins_meta, :ins_id_centro
        )";
        $stmtInsert = $pdo->prepare($sqlInsert);
        forensicLogAlertInsert('notificaciones', $tipo, $idRelacionado, $titulo);
        $stmtInsert->execute([
            ':ins_rol' => $rolDestino,
            ':ins_tipo' => $tipo,
            ':ins_tit' => $titulo,
            ':ins_msg' => $mensaje,
            ':ins_mod' => $modulo,
            ':ins_id_rel' => $idRelacionado,
            ':ins_meta' => $metadata,
            ':ins_id_centro' => $idCentroFinal,
        ]);
        $newIdNotif = (int)$pdo->lastInsertId();

        if ($inTransactionHere) {
            $pdo->commit();
        }

        require_once __DIR__ . '/mongo_client.php';
        $metaArr = is_array($data['metadata'] ?? null) ? $data['metadata'] : (is_string($metadata) ? (json_decode($metadata, true) ?: []) : []);
        SigmurhMongo::sincronizarNotificacionDocumental($pdo, [
            'id_centro'             => $idCentroFinal,
            'id_notificacion_mysql' => $newIdNotif,
            'tipo'                  => $tipo,
            'titulo'                => $titulo,
            'mensaje'               => $mensaje,
            'rol_destino'           => $rolDestino,
            'modulo_destino'        => $modulo,
            'id_relacionado'        => $idRelacionado,
            'metadata'              => $metaArr,
        ]);
        return true;
    } catch (\Throwable $ex) {
        if ($inTransactionHere && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (strpos($ex->getMessage(), '1062') !== false || strpos($ex->getMessage(), 'Integrity constraint') !== false) {
            return false;
        }
        throw $ex;
    } finally {
        $stmtRel = $pdo->prepare("SELECT RELEASE_LOCK(?)");
        $stmtRel->execute([$lockName]);
    }
}

/**
 * Alias de compatibilidad para crearOActualizarNotificacion.
 */
function upsertNotificacionIdempotente(PDO $pdo, array $data): bool
{
    return crearOActualizarNotificacion($pdo, $data);
}

function existeAlertaPendiente(PDO $pdo, int $idUnidad, string $tipoAlerta): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM alertas
        WHERE id_unidad = :id_unidad
          AND tipo_alerta = :tipo
          AND estado IN ('pendiente', 'vista')
        LIMIT 1");
    $stmt->execute([':id_unidad' => $idUnidad, ':tipo' => $tipoAlerta]);
    return (bool)$stmt->fetchColumn();
}

function insertarAlertaPreventiva(PDO $pdo, int $idUnidad, string $tipoAlerta, string $titulo, string $mensaje, string $tipoEventoMongo = 'MANTENIMIENTO_VENCIDO'): bool
{
    $idCentroUnidad = null;
    try {
        $stmtU = $pdo->prepare("SELECT nombre_unidad, numero_economico, placas, marca, modelo, tipo_unidad, horas_actuales, estado, id_centro FROM unidades WHERE id_unidad = ? LIMIT 1");
        $stmtU->execute([$idUnidad]);
        $uData = $stmtU->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!empty($uData['id_centro'])) {
            $idCentroUnidad = (int)$uData['id_centro'];
        }
    } catch (\Throwable $e) {
        $uData = [];
    }

    $alertaCreada = upsertAlertaIdempotente($pdo, [
        'tipo_alerta' => $tipoAlerta,
        'titulo' => $titulo,
        'mensaje' => $mensaje,
        'descripcion' => $mensaje,
        'id_unidad' => $idUnidad,
        'modulo_destino' => 'unidades',
        'id_relacionado' => $idUnidad,
        'id_centro' => $idCentroUnidad,
        'tipo_evento_mongo' => $tipoEventoMongo,
    ]);

    try {
        $metaData = [
            'id_unidad' => $idUnidad,
            'nombre_unidad' => $uData['nombre_unidad'] ?? '—',
            'numero_economico' => $uData['numero_economico'] ?? '—',
            'placas' => $uData['placas'] ?? '—',
            'marca' => $uData['marca'] ?? '—',
            'modelo' => $uData['modelo'] ?? '—',
            'tipo_unidad' => $uData['tipo_unidad'] ?? '—',
            'estado_actual' => $uData['estado'] ?? '—',
            'horometro_actual' => isset($uData['horas_actuales']) ? (float)$uData['horas_actuales'] : null,
            'id_centro' => $idCentroUnidad,
            'tipo_evento_mongo' => $tipoEventoMongo,
        ];

        upsertNotificacionIdempotente($pdo, [
            'tipo' => $tipoAlerta,
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'modulo_destino' => 'unidades',
            'id_relacionado' => $idUnidad,
            'metadata' => $metaData,
            'id_centro' => $idCentroUnidad,
            'tipo_evento_mongo' => $tipoEventoMongo,
        ]);

        // Despachar Push FCM en tiempo real SOLO si la alerta fue creada nueva (patrón estricto Refacciones)
        if ($alertaCreada) {
            try {
                require_once __DIR__ . '/fcm_push.php';
                fcmDispatchCentroEvent($pdo, $tipoAlerta, [
                    'titulo' => $titulo,
                    'mensaje' => $mensaje,
                    'tipo' => $tipoAlerta,
                    'modulo_destino' => 'unidades',
                    'id_relacionado' => (string)$idUnidad,
                    'id_centro' => $idCentroUnidad,
                    'roles' => ['administrador_sistema', 'administrador', 'mecanico'],
                ]);
            } catch (\Throwable $fcmErr) {
                error_log("Error enviando FCM para alerta de unidad {$idUnidad}: " . $fcmErr->getMessage());
            }
        }
    } catch (\Throwable $notifErr) {
        error_log("Error al sincronizar notificación de unidad {$idUnidad}: " . $notifErr->getMessage());
    }

    return $alertaCreada;
}

function normalizarHorasPositivas($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    $n = (float)$value;
    return $n >= 0 ? $n : null;
}

function sincronizarHorasActualesUnidad(PDO $pdo, int $idUnidad, $horas): void
{
    $h = normalizarHorasPositivas($horas);
    if ($h === null) {
        return;
    }
    $stmt = $pdo->prepare('UPDATE unidades SET horas_actuales = :h WHERE id_unidad = :id');
    $stmt->execute([':h' => $h, ':id' => $idUnidad]);
}

function obtenerHorasActualesUnidad(PDO $pdo, array $unidad): ?float
{
    $desdeUnidad = normalizarHorasPositivas($unidad['horas_actuales'] ?? null);
    if ($desdeUnidad !== null) {
        return $desdeUnidad;
    }

    $lecturas = obtenerLecturaYBaseline($pdo, (int)$unidad['id_unidad'], 'horas_trabajo');
    return $lecturas['actual'];
}

function obtenerUltimoServicioPreventivo(PDO $pdo, int $idUnidad): ?array
{
    $stmt = $pdo->prepare("SELECT id_servicio, fecha_servicio, horas_trabajo, kilometraje 
        FROM servicios_mecanicos 
        WHERE id_unidad = :id 
          AND tipo_mantenimiento = 'preventivo' 
        ORDER BY fecha_servicio DESC, id_servicio DESC 
        LIMIT 1");
    $stmt->execute([':id' => $idUnidad]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function obtenerHorasUltimoServicio(PDO $pdo, int $idUnidad): ?float
{
    $prev = obtenerUltimoServicioPreventivo($pdo, $idUnidad);
    return ($prev && $prev['horas_trabajo'] !== null && $prev['horas_trabajo'] !== '')
        ? (float)$prev['horas_trabajo']
        : null;
}

function mensajeAlertaHoras(array $unidad): string
{
    $nombre = trim((string)($unidad['nombre_unidad'] ?? 'Unidad'));
    $eco = trim((string)($unidad['numero_economico'] ?? ''));
    $tipoUnidad = strtolower(trim((string)($unidad['tipo_unidad'] ?? '')));

    if (in_array($tipoUnidad, ['revolvedora', 'maquinaria'], true)) {
        $etiqueta = $eco !== '' ? "{$nombre} {$eco}" : $nombre;
        return "⚠ {$etiqueta} alcanzó el límite de horas de servicio.";
    }

    if ($eco !== '') {
        return "⚠ Unidad {$eco} requiere mantenimiento por horas de uso.";
    }

    return "⚠ {$nombre} requiere mantenimiento por horas de uso.";
}

/**
 * Funciones puras de evaluación (sin efectos secundarios ni modificaciones de BD).
 * Devuelven exclusivamente true si la unidad cumple la condición de alerta, o false si no.
 * REGLA DE NEGOCIO: Únicamente los mantenimientos PREVENTIVOS establecen el punto de partida (baseline).
 * Si no existe un mantenimiento preventivo previo, no se genera alerta.
 */

function requiereAlertaHoras(PDO $pdo, array $unidad): bool
{
    $intervalo = isset($unidad['intervalo_horas']) ? (int)$unidad['intervalo_horas'] : 0;
    if ($intervalo <= 0) {
        return false;
    }

    $idUnidad = (int)$unidad['id_unidad'];
    $ultimoPreventivo = obtenerUltimoServicioPreventivo($pdo, $idUnidad);

    if (!$ultimoPreventivo || $ultimoPreventivo['horas_trabajo'] === null || $ultimoPreventivo['horas_trabajo'] === '') {
        return false;
    }

    $horasActuales = obtenerHorasActualesUnidad($pdo, $unidad);
    if ($horasActuales === null) {
        $horasActuales = (float)($unidad['horas_actuales'] ?? 0.0);
    }

    $baselineHoras = (float)$ultimoPreventivo['horas_trabajo'];
    $diff = $horasActuales - $baselineHoras;

    return $diff >= $intervalo;
}

function requiereAlertaKilometros(PDO $pdo, array $unidad): bool
{
    $intervalo = isset($unidad['intervalo_km']) ? (int)$unidad['intervalo_km'] : 0;
    if ($intervalo <= 0) {
        return false;
    }

    $idUnidad = (int)$unidad['id_unidad'];
    $ultimoPreventivo = obtenerUltimoServicioPreventivo($pdo, $idUnidad);

    if (!$ultimoPreventivo || $ultimoPreventivo['kilometraje'] === null || $ultimoPreventivo['kilometraje'] === '') {
        return false;
    }

    $lecturas = obtenerLecturaYBaseline($pdo, $idUnidad, 'kilometraje');
    $kmActual = $lecturas['actual'];
    if ($kmActual === null) {
        $kmActual = (float)($unidad['kilometraje_actual'] ?? $unidad['kilometros_actuales'] ?? 0.0);
    }

    $baselineKm = (float)$ultimoPreventivo['kilometraje'];
    $diff = $kmActual - $baselineKm;

    return $diff >= $intervalo;
}

function requiereAlertaTiempo(PDO $pdo, array $unidad): bool
{
    $intervalo = isset($unidad['intervalo_dias']) ? (int)$unidad['intervalo_dias'] : 0;
    if ($intervalo <= 0) {
        return false;
    }

    $idUnidad = (int)$unidad['id_unidad'];
    $ultimoPreventivo = obtenerUltimoServicioPreventivo($pdo, $idUnidad);

    if (!$ultimoPreventivo || empty($ultimoPreventivo['fecha_servicio'])) {
        return false;
    }

    $fechaUltimo = (string)$ultimoPreventivo['fecha_servicio'];
    $dias = calcularDiasDesdeUltimoServicio($fechaUltimo);
    if ($dias === null) {
        return false;
    }

    return $dias >= $intervalo;
}

function evaluarAlertaHoras(PDO $pdo, array $unidad): int
{
    if (!requiereAlertaHoras($pdo, $unidad)) {
        return 0;
    }

    $idUnidad = (int)$unidad['id_unidad'];
    $etiqueta = etiquetaUnidad($unidad);
    $ultimoPreventivo = obtenerUltimoServicioPreventivo($pdo, $idUnidad);
    $hActual = obtenerHorasActualesUnidad($pdo, $unidad) ?? (float)($unidad['horas_actuales'] ?? 0.0);
    $hUltimo = (float)($ultimoPreventivo['horas_trabajo'] ?? 0.0);
    $diff = round($hActual - $hUltimo, 1);
    $intervalo = (int)($unidad['intervalo_horas'] ?? 0);

    $titulo = "Alerta por horas: {$etiqueta}";
    $mensaje = "⚠ {$etiqueta} requiere mantenimiento preventivo por horas de uso (+{$diff} hrs acumuladas desde último preventivo, intervalo {$intervalo} hrs).";

    return insertarAlertaPreventiva($pdo, $idUnidad, 'horas', $titulo, $mensaje) ? 1 : 0;
}

function evaluarAlertaKilometros(PDO $pdo, array $unidad): int
{
    if (!requiereAlertaKilometros($pdo, $unidad)) {
        return 0;
    }

    $idUnidad = (int)$unidad['id_unidad'];
    $ultimoPreventivo = obtenerUltimoServicioPreventivo($pdo, $idUnidad);
    $lecturas = obtenerLecturaYBaseline($pdo, $idUnidad, 'kilometraje');
    $kmActual = $lecturas['actual'] ?? (float)($unidad['kilometraje_actual'] ?? $unidad['kilometros_actuales'] ?? 0.0);
    $ultimoKm = (float)($ultimoPreventivo['kilometraje'] ?? 0.0);
    $diff = round($kmActual - $ultimoKm, 1);
    $intervalo = (int)($unidad['intervalo_km'] ?? 0);

    $etiqueta = etiquetaUnidad($unidad);
    $titulo = "Kilometraje vencido: {$etiqueta}";
    $mensaje = "⚠ {$etiqueta} requiere mantenimiento preventivo por kilometraje (+{$diff} km acumulados desde último preventivo, intervalo {$intervalo} km).";

    return insertarAlertaPreventiva($pdo, $idUnidad, 'kilometros', $titulo, $mensaje) ? 1 : 0;
}

function calcularDiasDesdeUltimoServicio(?string $fechaUltimo): ?int
{
    if (!$fechaUltimo) {
        return null;
    }
    try {
        $hoy = new DateTime('today');
        $ultimo = new DateTime($fechaUltimo);
        if ($ultimo > $hoy) {
            return 0;
        }
        return (int)$hoy->diff($ultimo)->days;
    } catch (\Throwable $e) {
        return null;
    }
}

function mensajeAlertaTiempo(array $unidad): string
{
    $nombre = trim((string)($unidad['nombre_unidad'] ?? 'Unidad'));
    $eco = trim((string)($unidad['numero_economico'] ?? ''));
    $tipoUnidad = strtolower(trim((string)($unidad['tipo_unidad'] ?? '')));

    if (in_array($tipoUnidad, ['camion', 'camioneta'], true)) {
        $etiqueta = $eco !== '' ? "{$nombre} {$eco}" : $nombre;
        return "⚠ {$etiqueta} requiere revisión periódica.";
    }

    if ($eco !== '') {
        return "⚠ Unidad {$eco} tiene mantenimiento vencido por tiempo.";
    }

    return "⚠ {$nombre} tiene mantenimiento vencido por tiempo.";
}

/**
 * RF-23: Alerta cuando fecha_actual - fecha_ultimo_servicio >= intervalo_dias.
 */
function evaluarAlertaTiempo(PDO $pdo, array $unidad): int
{
    if (!requiereAlertaTiempo($pdo, $unidad)) {
        return 0;
    }

    $idUnidad = (int)$unidad['id_unidad'];
    $ultimoPreventivo = obtenerUltimoServicioPreventivo($pdo, $idUnidad);
    $etiqueta = etiquetaUnidad($unidad);
    $fechaUltimo = (string)($ultimoPreventivo['fecha_servicio'] ?? date('Y-m-d'));
    $dias = calcularDiasDesdeUltimoServicio($fechaUltimo) ?? 0;
    $intervalo = (int)($unidad['intervalo_dias'] ?? 0);

    $titulo = "Alerta por tiempo: {$etiqueta}";
    $mensaje = "⚠ {$etiqueta} requiere mantenimiento vencido por tiempo (+{$dias} días transcurridos desde último preventivo, intervalo {$intervalo} días).";

    return insertarAlertaPreventiva($pdo, $idUnidad, 'tiempo', $titulo, $mensaje) ? 1 : 0;
}

function validarIntervalosPorTipoControl(string $tipoControl, ?int $intervaloHoras, ?int $intervaloKm, ?int $intervaloDias): void
{
    // A petición del usuario, hacemos los intervalos opcionales
    // y evitamos arrojar errores 422 para que se pueda cambiar el estado libremente.
    return;
}

function evaluarUnidadPreventivo(PDO $pdo, array $unidad): int
{
    $tipo = strtolower(trim((string)($unidad['tipo_control'] ?? 'tiempo')));

    if (empty($unidad['intervalo_horas']) && in_array($tipo, ['horas', 'mixto'], true)) {
        $unidad['intervalo_horas'] = 250;
    }
    if (empty($unidad['intervalo_km']) && in_array($tipo, ['kilometraje', 'mixto'], true)) {
        $unidad['intervalo_km'] = 5000;
    }
    if (empty($unidad['intervalo_dias']) && in_array($tipo, ['tiempo', 'mixto'], true)) {
        $unidad['intervalo_dias'] = 30;
    }

    $intervaloHoras = (int)($unidad['intervalo_horas'] ?? 0);
    $intervaloKm = (int)($unidad['intervalo_km'] ?? 0);
    $intervaloDias = (int)($unidad['intervalo_dias'] ?? 0);

    $generadas = 0;

    if ($intervaloHoras > 0 || in_array($tipo, ['horas', 'mixto'], true)) {
        $generadas += evaluarAlertaHoras($pdo, $unidad);
    }
    if ($intervaloKm > 0 || in_array($tipo, ['kilometraje', 'mixto'], true)) {
        $generadas += evaluarAlertaKilometros($pdo, $unidad);
    }
    if ($intervaloDias > 0 || in_array($tipo, ['tiempo', 'mixto'], true)) {
        $generadas += evaluarAlertaTiempo($pdo, $unidad);
    }

    return $generadas;
}

/**
 * Evalúa estado operativo y alertas preventivas (horas, kilómetros, tiempo) de una unidad o conjunto.
 */
function generarAlertasMantenimientoPreventivo(PDO $pdo, ?int $idUnidad = null): array
{
    $res = sincronizarAlertasUnidades($pdo, $idUnidad);
    if ($idUnidad !== null && $idUnidad > 0) {
        $stmtU = $pdo->prepare("SELECT * FROM unidades WHERE id_unidad = ? AND estado = 'activa' LIMIT 1");
        $stmtU->execute([$idUnidad]);
        $uRow = $stmtU->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $res['alertas_generadas'] = (int)($res['alertas_generadas'] ?? 0) + evaluarUnidadPreventivo($pdo, $uRow);
        }
    }
    return $res;
}

/**
 * Marca como atendidas las alertas preventivas pendientes o vistas de una unidad (tras registrar servicio).
 */
function resolverAlertasTrasServicio(PDO $pdo, int $idUnidad): void
{
    $placeholders = implode(',', array_fill(0, count(ALERTAS_TIPOS_PREVENTIVO), '?'));
    $sql = "UPDATE alertas SET estado = 'atendida', fecha_atendida = NOW()
            WHERE id_unidad = ?
              AND tipo_alerta IN ({$placeholders})
              AND estado IN ('pendiente', 'vista')";
    $stmt = $pdo->prepare($sql);
    $params = array_merge([$idUnidad], ALERTAS_TIPOS_PREVENTIVO);
    $stmt->execute($params);

    // Auto-resolver notificaciones preventivas y de mantenimiento de la unidad (preservando inactividad si existiera)
    $stmtNotif = $pdo->prepare("UPDATE notificaciones SET estado_resolucion = 'resuelta'
        WHERE modulo_destino = 'unidades'
          AND id_relacionado = ?
          AND tipo IN ('mantenimiento', 'unidades_mantenimiento', 'horas', 'kilometros', 'tiempo')
          AND estado_resolucion = 'pendiente'");
    $stmtNotif->execute([$idUnidad]);

    // Obtener centro operativo y emitir resolución documental en MongoDB Atlas
    try {
        $stmtU = $pdo->prepare("SELECT id_centro, nombre_unidad, numero_economico FROM unidades WHERE id_unidad = ? LIMIT 1");
        $stmtU->execute([$idUnidad]);
        $uRow = $stmtU->fetch(PDO::FETCH_ASSOC);
        $idCentro = (int)($uRow['id_centro'] ?? 1);
        $etiqueta = !empty($uRow['numero_economico']) ? "{$uRow['nombre_unidad']} ({$uRow['numero_economico']})" : ($uRow['nombre_unidad'] ?? "Unidad #{$idUnidad}");

        require_once __DIR__ . '/mongo_client.php';
        SigmurhMongo::marcarNotificacionResueltaDocumental($pdo, $idCentro, null, null, 'unidades', $idUnidad, 'Mantenimiento preventivo completado');

        SigmurhMongo::registrarEventoOperativo($pdo, [
            'id_centro'       => $idCentro,
            'categoria'       => 'mantenimiento',
            'tipo_evento'     => 'MANTENIMIENTO_RESUELTO',
            'idempotency_key' => "ev_maint_resuelto_{$idCentro}_{$idUnidad}_" . date('YmdH'),
            'referencia_relacional' => [
                'tipo_entidad' => 'unidades',
                'id_entidad'   => $idUnidad,
            ],
            'detalles' => [
                'id_unidad'       => $idUnidad,
                'etiqueta_unidad' => $etiqueta,
                'motivo'          => 'Servicio preventivo registrado y alertas preventivas atendidas',
            ],
        ]);
    } catch (\Throwable $mEx) {
        error_log("Aviso Mongo en resolverAlertasTrasServicio: " . $mEx->getMessage());
    }
}

function normalizarIntervalo($value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    $n = (int)$value;
    return $n > 0 ? $n : null;
}

/**
 * RF-24: Generar alertas físicas de stock bajo automáticamente
 */
/**
 * RF-24: Generar alertas físicas de stock bajo automáticamente de forma 100% idempotente
 */
function generarAlertasStockBajo(PDO $pdo, ?int $idRefaccion = null, ?int $idCentro = null): int
{
    $sql = "SELECT r.id_refaccion, r.nombre, r.stock_actual, r.stock_minimo, r.unidad_medida, r.id_centro, c.nombre AS nombre_centro 
            FROM refacciones r 
            LEFT JOIN centros c ON c.id_centro = r.id_centro
            WHERE r.estado = 'activa' AND r.stock_actual <= r.stock_minimo";
    if ($idRefaccion !== null && $idRefaccion > 0) {
        $sql .= " AND r.id_refaccion = " . (int)$idRefaccion;
    }
    if ($idCentro !== null && $idCentro > 0) {
        $sql .= " AND r.id_centro = " . (int)$idCentro;
    }
    $stmt = $pdo->query($sql);
    $refacciones = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $generadas = 0;
    foreach ($refacciones as $refaccion) {
        $idR = (int)$refaccion['id_refaccion'];
        $unidad = normalizeUnit($refaccion['unidad_medida'] ?? 'pz');
        $stockActual = (float)$refaccion['stock_actual'];
        $stockMinimo = (float)$refaccion['stock_minimo'];
        $faltante = $stockMinimo - $stockActual;
        $nombreCentro = $refaccion['nombre_centro'] ?? 'Centro ' . ($refaccion['id_centro'] ?? 1);

        $sActualStr = (floor($stockActual) == $stockActual) ? (int)$stockActual : $stockActual;
        $sMinimoStr = (floor($stockMinimo) == $stockMinimo) ? (int)$stockMinimo : $stockMinimo;
        $sFaltanteStr = (floor($faltante) == $faltante) ? (int)$faltante : $faltante;

        $uActual = $unidad;
        $uMinimo = $unidad;
        $uFaltante = $unidad;
        
        if ($unidad === 'pz' || $unidad === 'pieza') {
            $uActual = $sActualStr == 1 ? 'pieza' : 'piezas';
            $uMinimo = $sMinimoStr == 1 ? 'pieza' : 'piezas';
            $uFaltante = $sFaltanteStr == 1 ? 'pieza' : 'piezas';
        }

        $titulo = 'Stock bajo';
        $estadoTexto = 'Stock bajo';
        $tipoEventoMongo = 'STOCK_BAJO';
        
        if ($stockActual <= 0) {
            $titulo = 'Stock agotado';
            $estadoTexto = 'Agotado';
            $tipoEventoMongo = 'STOCK_AGOTADO';
        } elseif ($stockActual == $stockMinimo) {
            $titulo = 'Stock mínimo alcanzado';
            $estadoTexto = 'Mínimo alcanzado';
            $tipoEventoMongo = 'STOCK_MINIMO_ALCANZADO';
        }
        
        $msg = "Refacción:\n" . $refaccion['nombre'] . "\n\n" .
               "Stock actual:\n" . $sActualStr . " " . $uActual . "\n\n" .
               "Stock mínimo:\n" . $sMinimoStr . " " . $uMinimo . "\n\n" .
               "Faltante:\n" . $sFaltanteStr . " " . $uFaltante . "\n\n" .
               "Centro:\n" . $nombreCentro . "\n\n" .
               "Estado:\n" . $estadoTexto;
        
        $desc = $msg;

        $idCentroRef = (int)($refaccion['id_centro'] ?? 1);

        $creada = upsertAlertaIdempotente($pdo, [
            'tipo_alerta' => 'stock_bajo',
            'titulo' => $titulo,
            'descripcion' => $desc,
            'mensaje' => $msg,
            'id_refaccion' => $idR,
            'modulo_destino' => 'refacciones',
            'id_relacionado' => $idR,
            'id_centro' => $idCentroRef,
            'tipo_evento_mongo' => $tipoEventoMongo,
        ]);

        $notifMetadata = [
            'id_centro' => $idCentroRef,
            'id_refaccion' => $idR,
            'nombre' => $refaccion['nombre'],
            'stock_actual' => $stockActual,
            'stock_minimo' => $stockMinimo,
            'faltante' => $faltante,
            'unidad' => $unidad,
            'nombre_centro' => $nombreCentro,
            'tipo_evento_mongo' => $tipoEventoMongo,
        ];

        // Detectar si ya existe una notificación stock_bajo pendiente para esta refacción.
        // El push se encola SOLO cuando la notificación se crea por primera vez; si solo se
        // actualiza su mensaje, crearOActualizarNotificacion encola el push diferido.
        $stmtNotifCheck = $pdo->prepare(
            "SELECT COUNT(*) FROM notificaciones
             WHERE modulo_destino = 'refacciones' AND id_relacionado = ? AND tipo = 'stock_bajo' AND estado_resolucion = 'pendiente'"
        );
        $stmtNotifCheck->execute([$idR]);
        $notifYaExiste = (int)$stmtNotifCheck->fetchColumn() > 0;

        upsertNotificacionIdempotente($pdo, [
            'tipo' => 'stock_bajo',
            'titulo' => $titulo,
            'mensaje' => $msg,
            'modulo_destino' => 'refacciones',
            'id_relacionado' => $idR,
            'id_centro' => $idCentroRef,
            'metadata' => $notifMetadata,
            'tipo_evento_mongo' => $tipoEventoMongo,
        ]);

        if ($creada) {
            try {
                require_once __DIR__ . '/mongo_client.php';
                SigmurhMongo::registrarEventoOperativo($pdo, [
                    'id_centro'       => $idCentroRef,
                    'categoria'       => 'refacciones',
                    'tipo_evento'     => $tipoEventoMongo,
                    'idempotency_key' => "ev_{$tipoEventoMongo}_{$idCentroRef}_{$idR}",
                    'referencia_relacional' => [
                        'tipo_entidad' => 'refacciones',
                        'id_entidad'   => $idR,
                    ],
                    'detalles' => [
                        'id_refaccion'   => $idR,
                        'nombre'         => $refaccion['nombre'],
                        'stock_actual'   => $stockActual,
                        'stock_minimo'   => $stockMinimo,
                        'faltante'       => $faltante,
                        'unidad_medida'  => $unidad,
                        'nombre_centro'  => $nombreCentro,
                    ],
                ]);
            } catch (\Throwable $mongoEx) {
                error_log("Aviso Mongo en generarAlertasStockBajo: " . $mongoEx->getMessage());
            }
        }

        if (!$notifYaExiste) {
            // Notificación recién creada: encolar push diferido en notification_queue
            // (sin I/O externa síncrona; NUNCA una llamada FCM dentro de la transacción).
            // El despacho lo ejecuta el mecanismo existente (cron / sync flush).
            try {
                require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/notification_dispatcher.php';
                queuePushNotification($pdo, [
                    'tipo' => 'stock_bajo',
                    'titulo' => $titulo,
                    'mensaje' => $msg,
                    'modulo_destino' => 'refacciones',
                    'modulo' => 'refacciones',
                    'id_relacionado' => $idR,
                    'rol_destino' => 'administrador',
                    'metadata' => $notifMetadata,
                ]);
            } catch (\Throwable $pushErr) {
                error_log("Error encolando push de stock bajo: " . $pushErr->getMessage());
            }
        }

        if ($creada) {
            $generadas++;
        }
    }
    return $generadas;
}

/**
 * Auto-resolver alertas de stock bajo SOLO cuando el stock supera el mínimo (stock_actual > stock_minimo).
 * IMPORTANTE: stock_actual = stock_minimo sigue siendo condición de alerta — NO resolver.
 * Si se usara >=, el ciclo resolve→generate→resolve sería infinito cuando ambos son iguales.
 */
function resolverAlertasStockBajo(PDO $pdo, ?int $idRefaccion = null): void
{
    // Detectar refacciones que actualmente tienen alerta/notificación activa y que superaron el stock mínimo
    $sqlCheck = "SELECT r.id_refaccion, r.nombre, r.stock_actual, r.stock_minimo, r.id_centro
                 FROM refacciones r
                 WHERE r.stock_actual > r.stock_minimo";
    if ($idRefaccion !== null && $idRefaccion > 0) {
        $sqlCheck .= " AND r.id_refaccion = " . (int)$idRefaccion;
    }
    $sqlCheck .= " AND (
        EXISTS (SELECT 1 FROM alertas a WHERE a.id_refaccion = r.id_refaccion AND a.tipo_alerta IN ('stock_bajo', 'alerta_stock') AND a.estado IN ('pendiente', 'vista'))
        OR EXISTS (SELECT 1 FROM notificaciones n WHERE n.modulo_destino = 'refacciones' AND n.id_relacionado = r.id_refaccion AND n.estado_resolucion = 'pendiente')
    )";
    try {
        $stmtCheck = $pdo->query($sqlCheck);
        $resueltasRefs = $stmtCheck ? $stmtCheck->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (\Throwable $e) {
        $resueltasRefs = [];
    }

    // Auto-resolver en la tabla de alertas (solo si stock SUPERA el mínimo)
    $sqlAlertas = "UPDATE alertas a
                INNER JOIN refacciones r ON r.id_refaccion = a.id_refaccion
                SET a.estado = 'atendida', a.fecha_atendida = NOW()
                WHERE a.tipo_alerta IN ('stock_bajo', 'alerta_stock')
                  AND a.estado IN ('pendiente', 'vista')
                  AND r.stock_actual > r.stock_minimo";
    if ($idRefaccion !== null && $idRefaccion > 0) {
        $sqlAlertas .= " AND r.id_refaccion = " . (int)$idRefaccion;
    }
    $pdo->exec($sqlAlertas);

    // Auto-resolver en la tabla de notificaciones (solo si stock SUPERA el mínimo)
    $sqlNotif = "UPDATE notificaciones n
                INNER JOIN refacciones r ON (
                    r.id_refaccion = n.id_relacionado 
                    OR (n.metadata IS NOT NULL AND JSON_VALID(n.metadata) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.id_refaccion')) = CAST(r.id_refaccion AS CHAR))
                )
                SET n.estado_resolucion = 'resuelta'
                WHERE n.tipo IN ('stock_bajo', 'alerta_stock')
                  AND n.estado_resolucion = 'pendiente'
                  AND r.stock_actual > r.stock_minimo";
    if ($idRefaccion !== null && $idRefaccion > 0) {
        $sqlNotif .= " AND r.id_refaccion = " . (int)$idRefaccion;
    }
    $pdo->exec($sqlNotif);

    // Resolver en MongoDB Atlas y registrar evento documental de recuperación
    if (!empty($resueltasRefs)) {
        try {
            require_once __DIR__ . '/mongo_client.php';
            foreach ($resueltasRefs as $rr) {
                $idCentroRef = (int)($rr['id_centro'] ?? 1);
                $idRef = (int)$rr['id_refaccion'];

                SigmurhMongo::marcarNotificacionResueltaDocumental(
                    $pdo,
                    $idCentroRef,
                    null,
                    null,
                    'refacciones',
                    $idRef,
                    'Stock restablecido por reposición de inventario'
                );

                SigmurhMongo::registrarEventoOperativo($pdo, [
                    'id_centro'       => $idCentroRef,
                    'categoria'       => 'refacciones',
                    'tipo_evento'     => 'RECUPERACION_STOCK',
                    'idempotency_key' => "ev_recup_stock_{$idCentroRef}_{$idRef}_" . date('YmdH'),
                    'referencia_relacional' => [
                        'tipo_entidad' => 'refacciones',
                        'id_entidad'   => $idRef,
                    ],
                    'detalles' => [
                        'id_refaccion' => $idRef,
                        'nombre'       => $rr['nombre'],
                        'stock_actual' => (float)$rr['stock_actual'],
                        'stock_minimo' => (float)$rr['stock_minimo'],
                        'motivo'       => 'Stock actual superó el mínimo tras reabastecimiento',
                    ],
                ]);
            }
        } catch (\Throwable $mEx) {
            error_log("Aviso Mongo en resolverAlertasStockBajo: " . $mEx->getMessage());
        }
    }
}

/**
 * Sincronizar alertas de herramientas de forma 100% idempotente:
 * auto-resolver cuando el estado deja de ser problemático,
 * y crear/actualizar alertas cuando se detectan herramientas dañadas, extraviadas o en mantenimiento.
 */
function sincronizarAlertasHerramientas(PDO $pdo, ?int $idCentro = null): void
{
    $filtroCentroH = $idCentro !== null && $idCentro > 0 ? " AND h.id_centro = " . (int)$idCentro : "";

    // 0. Detectar herramientas problemáticas que se van a auto-resolver para reflejar en MongoDB Atlas
    $sqlCheckResolved = "SELECT DISTINCT h.id_herramienta, h.id_centro, h.nombre
                         FROM herramientas h
                         INNER JOIN notificaciones n ON (
                             h.id_herramienta = n.id_relacionado 
                             OR (n.metadata IS NOT NULL AND JSON_VALID(n.metadata) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.id_herramienta')) = CAST(h.id_herramienta AS CHAR))
                         )
                         WHERE n.estado_resolucion = 'pendiente'
                           AND n.tipo IN ('herramienta_danada', 'herramienta_extraviada', 'herramienta_mantenimiento')
                           AND h.estado NOT IN ('danada', 'extraviada', 'mantenimiento') $filtroCentroH";
    try {
        $stmtResH = $pdo->query($sqlCheckResolved);
        $resueltasH = $stmtResH ? $stmtResH->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (\Throwable $e) {
        $resueltasH = [];
    }

    // 1. Auto-resolver en la tabla de alertas (exclusivo para condiciones físicas de la herramienta; NUNCA préstamos vencidos)
    $pdo->exec("UPDATE alertas a
                INNER JOIN herramientas h ON h.id_herramienta = a.id_herramienta
                SET a.estado = 'atendida', a.fecha_atendida = NOW()
                WHERE (a.tipo_alerta IN ('herramienta_pendiente', 'mantenimiento'))
                  AND a.titulo NOT LIKE 'Préstamo vencido:%'
                  AND a.estado IN ('pendiente', 'vista')
                  AND h.estado NOT IN ('danada', 'extraviada', 'mantenimiento') $filtroCentroH");

    // Auto-resolver en la tabla de notificaciones (exclusivo para condiciones físicas de la herramienta; NUNCA préstamos)
    $pdo->exec("UPDATE notificaciones n
                INNER JOIN herramientas h ON (
                    h.id_herramienta = n.id_relacionado 
                    OR (n.metadata IS NOT NULL AND JSON_VALID(n.metadata) = 1 AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.id_herramienta')) = CAST(h.id_herramienta AS CHAR))
                )
                SET n.estado_resolucion = 'resuelta'
                WHERE n.tipo IN ('herramienta_danada', 'herramienta_extraviada', 'herramienta_mantenimiento')
                  AND n.estado_resolucion = 'pendiente'
                  AND h.estado NOT IN ('danada', 'extraviada', 'mantenimiento') $filtroCentroH");

    // Reflejar resolución de herramientas en MongoDB Atlas
    if (!empty($resueltasH)) {
        try {
            require_once __DIR__ . '/mongo_client.php';
            foreach ($resueltasH as $rh) {
                SigmurhMongo::marcarNotificacionResueltaDocumental(
                    $pdo,
                    (int)($rh['id_centro'] ?? 1),
                    null,
                    null,
                    'herramientas',
                    (int)$rh['id_herramienta'],
                    'Herramienta restaurada a condición operativa'
                );
            }
        } catch (\Throwable $mEx) {
            error_log("Aviso Mongo en resolución de herramientas: " . $mEx->getMessage());
        }
    }

    // 2. Generar/actualizar alertas para herramientas que requieren atención (dañadas, extraviadas, en mantenimiento)
    $hasPrestamosTable = (bool)$pdo->query("SHOW TABLES LIKE 'prestamos_herramientas'")->fetch();
    $hasCatTable = (bool)$pdo->query("SHOW TABLES LIKE 'categorias_herramientas'")->fetch();

    $sqlProblematic = "SELECT h.*";
    $sqlProblematic .= $hasCatTable ? ", c.nombre AS categoria_nombre" : ", 'General' AS categoria_nombre";
    if ($hasPrestamosTable) {
        $sqlProblematic .= ", ph.fecha_prestamo, ph.fecha_devolucion, ph.observaciones_prestamo, ph.observaciones_devolucion,
               e.id_empleado AS numero_empleado, e.nombre AS empleado_nombre, e.puesto AS empleado_area,
               ue.nombre AS usuario_entrega_nombre,
               ur.nombre AS usuario_recibe_nombre";
    }
    $sqlProblematic .= " FROM herramientas h";
    if ($hasCatTable) {
        $sqlProblematic .= " LEFT JOIN categorias_herramientas c ON c.id_categoria_herramienta = h.id_categoria_herramienta";
    }
    if ($hasPrestamosTable) {
        $sqlProblematic .= " LEFT JOIN (
            SELECT p1.*
            FROM prestamos_herramientas p1
            INNER JOIN (
                SELECT id_herramienta, MAX(id_prestamo) AS max_id
                FROM prestamos_herramientas
                GROUP BY id_herramienta
            ) p2 ON p1.id_prestamo = p2.max_id
        ) ph ON ph.id_herramienta = h.id_herramienta
        LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
        LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
        LEFT JOIN usuarios ur ON ur.id_usuario = ph.id_usuario_recibe";
    }
    $sqlProblematic .= " WHERE h.estado IN ('danada', 'extraviada', 'mantenimiento') $filtroCentroH";

    $stmtProblematic = $pdo->query($sqlProblematic);
    $herramientas = $stmtProblematic->fetchAll(PDO::FETCH_ASSOC);

    foreach ($herramientas as $h) {
        $idH = (int)$h['id_herramienta'];
        $estado = $h['estado'];

        $tipoAlerta = 'herramienta_pendiente';
        $tipoNotif = 'herramienta_danada';
        $tipoEventoMongo = 'HERRAMIENTA_DANADA';
        $titulo = 'Herramienta dañada: ' . $h['nombre'];
        $descripcion = 'La herramienta ' . $h['nombre'] . ' está reportada como DAÑADA.';

        if ($estado === 'extraviada') {
            $tipoAlerta = 'herramienta_pendiente';
            $tipoNotif = 'herramienta_extraviada';
            $tipoEventoMongo = 'HERRAMIENTA_EXTRAVIADA';
            $titulo = 'Herramienta extraviada: ' . $h['nombre'];
            $descripcion = 'La herramienta ' . $h['nombre'] . ' está reportada como EXTRAVIADA.';
        } elseif ($estado === 'mantenimiento') {
            $tipoAlerta = 'mantenimiento';
            $tipoNotif = 'herramienta_mantenimiento';
            $tipoEventoMongo = 'HERRAMIENTA_MANTENIMIENTO';
            $titulo = 'Herramienta en mantenimiento: ' . $h['nombre'];
            $descripcion = 'La herramienta ' . $h['nombre'] . ' se encuentra EN MANTENIMIENTO.';
        }

        // Crear/Actualizar alerta idempotente en 'alertas'
        $alertaCreada = upsertAlertaIdempotente($pdo, [
            'tipo_alerta' => $tipoAlerta,
            'titulo' => $titulo,
            'descripcion' => $descripcion,
            'mensaje' => $descripcion,
            'id_herramienta' => $idH,
            'modulo_destino' => 'herramientas',
            'id_relacionado' => $idH,
            'id_centro' => (int)($h['id_centro'] ?? 1),
            'tipo_evento_mongo' => $tipoEventoMongo,
        ]);

        // Crear/Actualizar notificación idempotente en 'notificaciones'
        $metaData = [
            'id_herramienta' => $idH,
            'codigo' => 'HERR-' . $idH,
            'nombre' => $h['nombre'],
            'categoria' => $h['categoria_nombre'] ?? 'General',
            'marca' => $h['marca'] ?? '—',
            'medida' => $h['medida'] ?? '—',
            'ubicacion' => $h['ubicacion'] ?? '—',
            'estado' => $h['estado'],
            'responsable' => $h['empleado_nombre'] ?? 'Sin asignar',
            'responsable_nombre' => $h['empleado_nombre'] ?? 'Sin asignar',
            'responsable_numero' => !empty($h['numero_empleado']) ? ('EMP-' . str_pad($h['numero_empleado'], 3, '0', STR_PAD_LEFT)) : '—',
            'responsable_area' => $h['empleado_area'] ?? 'Producción',
            'usuario_presto' => $h['usuario_entrega_nombre'] ?? '—',
            'usuario_recibio' => $h['usuario_recibe_nombre'] ?? '—',
            'fecha_prestamo' => $h['fecha_prestamo'] ?? '—',
            'fecha_devolucion' => $h['fecha_devolucion'] ?? '—',
            'fecha_evento' => $h['fecha_prestamo'] ?? $h['fecha_actualizacion'] ?? $h['fecha_registro'] ?? date('Y-m-d H:i:s'),
            'observaciones' => $h['observaciones_devolucion'] ?? $h['observaciones_prestamo'] ?? $h['descripcion'] ?? '—',
            'tipo_evento_mongo' => $tipoEventoMongo,
        ];

        upsertNotificacionIdempotente($pdo, [
            'tipo' => $tipoNotif,
            'titulo' => $titulo,
            'mensaje' => $descripcion,
            'modulo_destino' => 'herramientas',
            'id_relacionado' => $idH,
            'metadata' => $metaData,
            'id_centro' => (int)($h['id_centro'] ?? 1),
            'tipo_evento_mongo' => $tipoEventoMongo,
        ]);

        if ($alertaCreada) {
            try {
                require_once __DIR__ . '/fcm_push.php';
                fcmDispatchCentroEvent($pdo, $tipoNotif, [
                    'titulo' => $titulo,
                    'mensaje' => $descripcion,
                    'tipo' => $tipoNotif,
                    'modulo_destino' => 'herramientas',
                    'id_relacionado' => (string)$idH,
                    'id_centro' => (int)($h['id_centro'] ?? 1),
                    'roles' => ['administrador_sistema', 'administrador', 'mecanico'],
                ]);
            } catch (\Throwable $fcmErr) {
                error_log("Error enviando FCM para herramienta {$idH}: " . $fcmErr->getMessage());
            }
        }
    }

    // 3. Evaluar y sincronizar Préstamos Vencidos (> 24 horas sin devolución)
    if ($hasPrestamosTable) {
        // Auto-resolver préstamos vencidos que ya fueron devueltos (evaluando id_prestamo específico si está disponible, o tratamiento conservador para históricas)
        $sqlResolvedLoans = "SELECT DISTINCT n.id_notificacion, n.id_centro, n.id_relacionado
                             FROM notificaciones n
                             INNER JOIN herramientas h ON h.id_herramienta = n.id_relacionado
                             LEFT JOIN prestamos_herramientas ph ON (
                                 n.metadata IS NOT NULL 
                                 AND JSON_VALID(n.metadata) = 1 
                                 AND ph.id_prestamo = CAST(JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.id_prestamo')) AS UNSIGNED)
                             )
                             WHERE n.tipo = 'prestamo_vencido'
                               AND n.modulo_destino = 'herramientas'
                               AND n.estado_resolucion = 'pendiente'
                               AND (
                                   -- 1. Notificación con id_prestamo específico: se resuelve cuando dicho préstamo concluye
                                   (ph.id_prestamo IS NOT NULL AND (ph.estado != 'prestada' OR ph.fecha_devolucion IS NOT NULL))
                                   -- 2. Notificación histórica sin id_prestamo: tratamiento conservador (solo si la herramienta ya no está prestada y no tiene ningún préstamo activo)
                                   OR (
                                       ph.id_prestamo IS NULL
                                       AND h.estado != 'prestada'
                                       AND NOT EXISTS (
                                           SELECT 1 FROM prestamos_herramientas ph_any
                                           WHERE ph_any.id_herramienta = h.id_herramienta
                                             AND ph_any.estado = 'prestada'
                                       )
                                   )
                               ) $filtroCentroH";
        $resolvedLoans = [];
        try {
            $stRL = $pdo->query($sqlResolvedLoans);
            $resolvedLoans = $stRL ? $stRL->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            $resolvedLoans = [];
        }

        $pdo->exec("UPDATE alertas a
                    INNER JOIN herramientas h ON h.id_herramienta = a.id_herramienta
                    LEFT JOIN prestamos_herramientas ph ON (
                        ph.id_prestamo = a.id_relacionado
                        AND ph.id_herramienta = a.id_herramienta
                    )
                    SET a.estado = 'atendida', a.fecha_atendida = NOW()
                    WHERE (a.titulo LIKE 'Préstamo vencido:%' OR a.tipo_alerta = '')
                      AND a.modulo_destino = 'herramientas'
                      AND a.estado IN ('pendiente', 'vista')
                      AND (
                          (ph.id_prestamo IS NOT NULL AND (ph.estado != 'prestada' OR ph.fecha_devolucion IS NOT NULL))
                          OR (
                              ph.id_prestamo IS NULL
                              AND NOT EXISTS (
                                  SELECT 1 FROM prestamos_herramientas ph_act
                                  WHERE ph_act.id_herramienta = a.id_herramienta
                                    AND ph_act.estado = 'prestada'
                                    AND ph_act.fecha_prestamo < (NOW() - INTERVAL 24 HOUR)
                              )
                              AND (
                                  h.estado != 'prestada'
                                  OR NOT EXISTS (
                                      SELECT 1 FROM prestamos_herramientas ph_any
                                      WHERE ph_any.id_herramienta = a.id_herramienta
                                        AND ph_any.estado = 'prestada'
                                  )
                              )
                          )
                      ) $filtroCentroH");

        $pdo->exec("UPDATE notificaciones n
                    INNER JOIN herramientas h ON h.id_herramienta = n.id_relacionado
                    LEFT JOIN prestamos_herramientas ph ON (
                        n.metadata IS NOT NULL 
                        AND JSON_VALID(n.metadata) = 1 
                        AND ph.id_prestamo = CAST(JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.id_prestamo')) AS UNSIGNED)
                    )
                    SET n.estado_resolucion = 'resuelta'
                    WHERE n.tipo = 'prestamo_vencido'
                      AND n.modulo_destino = 'herramientas'
                      AND n.estado_resolucion = 'pendiente'
                      AND (
                          -- 1. Notificación con id_prestamo específico: se resuelve cuando dicho préstamo concluye
                          (ph.id_prestamo IS NOT NULL AND (ph.estado != 'prestada' OR ph.fecha_devolucion IS NOT NULL))
                          -- 2. Notificación histórica sin id_prestamo: tratamiento conservador (solo si la herramienta ya no está prestada y no tiene ningún préstamo activo)
                          OR (
                              ph.id_prestamo IS NULL
                              AND h.estado != 'prestada'
                              AND NOT EXISTS (
                                  SELECT 1 FROM prestamos_herramientas ph_any
                                  WHERE ph_any.id_herramienta = h.id_herramienta
                                    AND ph_any.estado = 'prestada'
                              )
                          )
                      ) $filtroCentroH");

        // Reflejar resolución de préstamos devueltos en MongoDB Atlas
        if (!empty($resolvedLoans)) {
            try {
                require_once __DIR__ . '/mongo_client.php';
                foreach ($resolvedLoans as $rl) {
                    SigmurhMongo::marcarNotificacionResueltaDocumental(
                        $pdo,
                        (int)($rl['id_centro'] ?? 1),
                        (int)$rl['id_notificacion'],
                        null,
                        'herramientas',
                        (int)$rl['id_relacionado'],
                        'Préstamo devuelto - Herramienta ya no está en estado prestada'
                    );
                }
            } catch (\Throwable $mEx) {
                error_log("Aviso Mongo en resolución de préstamos vencidos: " . $mEx->getMessage());
            }
        }

        // Buscar préstamos activos que superan las 24 horas
        $sqlOverdue = "SELECT ph.id_prestamo, ph.id_herramienta, ph.id_empleado, ph.id_centro, ph.fecha_prestamo,
                              h.nombre AS nombre_herramienta, e.nombre AS empleado_nombre
                       FROM prestamos_herramientas ph
                       INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
                       LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
                       WHERE ph.estado = 'prestada'
                         AND ph.fecha_prestamo < (NOW() - INTERVAL 24 HOUR) $filtroCentroH";
        try {
            $stmtOverdue = $pdo->query($sqlOverdue);
            $prestamosVencidos = $stmtOverdue ? $stmtOverdue->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            $prestamosVencidos = [];
        }

        foreach ($prestamosVencidos as $pv) {
            $idH = (int)$pv['id_herramienta'];
            $idCentroLoan = (int)($pv['id_centro'] ?? 1);
            $idPrestamo = (int)$pv['id_prestamo'];
            $empNom = $pv['empleado_nombre'] ?? 'Empleado no asignado';
            $hNom = $pv['nombre_herramienta'] ?? 'Herramienta';

            $tituloVenc = "Préstamo vencido: {$hNom}";
            $msgVenc = "⚠ La herramienta {$hNom} se encuentra en préstamo activo con {$empNom} desde {$pv['fecha_prestamo']} (+24 hrs transcurridas).";

            $alertaVencCreada = upsertAlertaIdempotente($pdo, [
                'tipo_alerta' => 'herramienta_pendiente',
                'titulo' => $tituloVenc,
                'descripcion' => $msgVenc,
                'mensaje' => $msgVenc,
                'id_herramienta' => $idH,
                'id_prestamo' => $idPrestamo,
                'modulo_destino' => 'herramientas',
                'id_relacionado' => $idPrestamo,
                'id_centro' => $idCentroLoan,
                'tipo_evento_mongo' => 'PRESTAMO_VENCIDO',
            ]);

            $metaVenc = [
                'id_prestamo' => $idPrestamo,
                'id_herramienta' => $idH,
                'nombre_herramienta' => $hNom,
                'responsable' => $empNom,
                'fecha_prestamo' => $pv['fecha_prestamo'],
                'id_centro' => $idCentroLoan,
                'tipo_evento_mongo' => 'PRESTAMO_VENCIDO',
            ];

            upsertNotificacionIdempotente($pdo, [
                'tipo' => 'prestamo_vencido',
                'titulo' => $tituloVenc,
                'mensaje' => $msgVenc,
                'modulo_destino' => 'herramientas',
                'id_relacionado' => $idH,
                'metadata' => $metaVenc,
                'id_centro' => $idCentroLoan,
                'tipo_evento_mongo' => 'PRESTAMO_VENCIDO',
            ]);

            if ($alertaVencCreada) {
                try {
                    require_once __DIR__ . '/fcm_push.php';
                    fcmDispatchCentroEvent($pdo, 'prestamo_vencido', [
                        'titulo' => $tituloVenc,
                        'mensaje' => $msgVenc,
                        'tipo' => 'prestamo_vencido',
                        'modulo_destino' => 'herramientas',
                        'id_relacionado' => (string)$idH,
                        'id_prestamo' => (string)$idPrestamo,
                        'id_centro' => $idCentroLoan,
                        'roles' => ['administrador_sistema', 'administrador', 'mecanico'],
                    ]);
                } catch (\Throwable $fcmLoanErr) {
                    error_log("Error enviando FCM en préstamo vencido {$idPrestamo}: " . $fcmLoanErr->getMessage());
                }

                try {
                    require_once __DIR__ . '/mongo_client.php';
                    SigmurhMongo::registrarEventoOperativo($pdo, [
                        'id_centro' => $idCentroLoan,
                        'categoria' => 'herramientas',
                        'tipo_evento' => 'PRESTAMO_VENCIDO',
                        'idempotency_key' => "ev_prestamo_vencido_{$idCentroLoan}_{$idPrestamo}",
                        'referencia_relacional' => [
                            'tipo_entidad' => 'herramientas',
                            'id_entidad' => $idH,
                        ],
                        'detalles' => [
                            'id_prestamo' => $idPrestamo,
                            'id_herramienta' => $idH,
                            'nombre_herramienta' => $hNom,
                            'responsable' => $empNom,
                            'fecha_prestamo' => $pv['fecha_prestamo'],
                        ]
                    ]);
                } catch (\Throwable $mEx) {
                    error_log("Aviso Mongo en préstamo vencido: " . $mEx->getMessage());
                }
            }
        }
    }
}

/**
 * Motor idempotente de alertas por estado operativo de Unidades:
 * - 'en_mantenimiento' -> Alerta 'mantenimiento' + notificación 'unidades_mantenimiento' + 1 Push FCM al crearse.
 * - 'inactiva' / 'fuera_servicio' / 'fuera_de_servicio' -> Alerta 'unidad_inactiva' + notificación 'unidad_inactiva' + 1 Push FCM al crearse.
 * - 'activa' -> Auto-resuelve las alertas/notificaciones de estado ('mantenimiento', 'unidad_inactiva') sin borrar alertas preventivas ('horas', 'kilometros', 'tiempo').
 */
function sincronizarAlertasUnidades(PDO $pdo, ?int $idUnidad = null, ?int $idCentro = null): array
{
    $unitFilter = '';
    if ($idUnidad !== null && $idUnidad > 0) {
        $unitFilter .= ' AND u.id_unidad = ' . (int)$idUnidad;
    }
    if ($idCentro !== null && $idCentro > 0) {
        $unitFilter .= ' AND u.id_centro = ' . (int)$idCentro;
    }

    // 1a. Auto-resolver alertas de 'mantenimiento' cuando la unidad ya NO está 'en_mantenimiento'
    $sqlResMaint = "SELECT a.id_alerta, a.id_unidad, u.id_centro
                    FROM alertas a
                    INNER JOIN unidades u ON u.id_unidad = a.id_unidad
                    WHERE u.estado != 'en_mantenimiento'
                      AND a.tipo_alerta = 'mantenimiento'
                      AND a.estado IN ('pendiente', 'vista')
                      AND a.modulo_destino = 'unidades'{$unitFilter}";
    $resMaintRows = $pdo->query($sqlResMaint)->fetchAll(PDO::FETCH_ASSOC);

    $stmtResA = $pdo->prepare("UPDATE alertas SET estado = 'atendida', fecha_atendida = NOW() WHERE id_alerta = ?");
    $stmtResNMaint = $pdo->prepare("UPDATE notificaciones SET estado_resolucion = 'resuelta'
        WHERE modulo_destino = 'unidades' AND id_relacionado = ? AND tipo = 'unidades_mantenimiento' AND estado_resolucion = 'pendiente'");

    foreach ($resMaintRows as $ar) {
        $stmtResA->execute([$ar['id_alerta']]);
        $stmtResNMaint->execute([$ar['id_unidad']]);
    }
    if ($idUnidad !== null && $idUnidad > 0) {
        $pdo->prepare("UPDATE notificaciones n
            INNER JOIN unidades u ON u.id_unidad = n.id_relacionado
            SET n.estado_resolucion = 'resuelta'
            WHERE n.modulo_destino = 'unidades' AND n.id_relacionado = ? AND n.tipo = 'unidades_mantenimiento'
              AND n.estado_resolucion = 'pendiente' AND u.estado != 'en_mantenimiento'")->execute([$idUnidad]);
    }

    // 1b. Auto-resolver alertas de 'unidad_inactiva' cuando la unidad se reactiva o cambia a otro estado
    $sqlResInact = "SELECT a.id_alerta, a.id_unidad, u.id_centro
                    FROM alertas a
                    INNER JOIN unidades u ON u.id_unidad = a.id_unidad
                    WHERE u.estado NOT IN ('inactiva', 'fuera_servicio', 'fuera_de_servicio')
                      AND a.tipo_alerta = 'unidad_inactiva'
                      AND a.estado IN ('pendiente', 'vista')
                      AND a.modulo_destino = 'unidades'{$unitFilter}";
    $resInactRows = $pdo->query($sqlResInact)->fetchAll(PDO::FETCH_ASSOC);

    $stmtResNInact = $pdo->prepare("UPDATE notificaciones SET estado_resolucion = 'resuelta'
        WHERE modulo_destino = 'unidades' AND id_relacionado = ? AND tipo = 'unidad_inactiva' AND estado_resolucion = 'pendiente'");

    foreach ($resInactRows as $ir) {
        $stmtResA->execute([$ir['id_alerta']]);
        $stmtResNInact->execute([$ir['id_unidad']]);
        try {
            require_once __DIR__ . '/mongo_client.php';
            SigmurhMongo::marcarNotificacionResueltaDocumental(
                $pdo,
                (int)($ir['id_centro'] ?? 1),
                null,
                (int)$ir['id_alerta'],
                'unidades',
                (int)$ir['id_unidad'],
                'Unidad reactivada a estado operativo'
            );
        } catch (\Throwable $mErr) {
            error_log("Aviso Mongo en reactivación de unidad: " . $mErr->getMessage());
        }
    }
    if ($idUnidad !== null && $idUnidad > 0) {
        $pdo->prepare("UPDATE notificaciones n
            INNER JOIN unidades u ON u.id_unidad = n.id_relacionado
            SET n.estado_resolucion = 'resuelta'
            WHERE n.modulo_destino = 'unidades' AND n.id_relacionado = ? AND n.tipo = 'unidad_inactiva'
              AND n.estado_resolucion = 'pendiente' AND u.estado NOT IN ('inactiva', 'fuera_servicio', 'fuera_de_servicio')")->execute([$idUnidad]);
    }

    // 2. Generar/mantener alertas idempotentes para unidades en 'en_mantenimiento' o 'inactiva'/'fuera_servicio'
    $sqlSpecial = "SELECT id_unidad, nombre_unidad, numero_economico, placas, marca, modelo, tipo_unidad, estado, id_centro
                   FROM unidades u
                   WHERE u.estado IN ('en_mantenimiento', 'inactiva', 'fuera_servicio', 'fuera_de_servicio'){$unitFilter}";

    $stmtSpecial = $pdo->query($sqlSpecial);
    $unidadesEspeciales = $stmtSpecial->fetchAll(PDO::FETCH_ASSOC);

    $totalGeneradas = 0;
    foreach ($unidadesEspeciales as $u) {
        $idU = (int)$u['id_unidad'];
        $idCU = (int)($u['id_centro'] ?? 1);
        $estU = strtolower(trim((string)($u['estado'] ?? '')));
        $etiqueta = etiquetaUnidad($u);

        if ($estU === 'en_mantenimiento') {
            $tipoAlertaU = 'mantenimiento';
            $tipoNotifU  = 'unidades_mantenimiento';
            $tipoMongoU  = 'UNIDAD_EN_MANTENIMIENTO';
            $titulo      = "Unidad en Mantenimiento: {$etiqueta}";
            $mensaje     = "⚠ La unidad {$etiqueta} ha ingresado a estado EN MANTENIMIENTO.";
        } else {
            $tipoAlertaU = 'unidad_inactiva';
            $tipoNotifU  = 'unidad_inactiva';
            $tipoMongoU  = 'UNIDAD_INACTIVA';
            $esFuera     = ($estU === 'fuera_servicio' || $estU === 'fuera_de_servicio');
            $titulo      = ($esFuera ? "Unidad fuera de servicio: " : "Unidad inactiva: ") . $etiqueta;
            $mensaje     = "⚠ La unidad {$etiqueta} se encuentra " . ($esFuera ? "FUERA DE SERVICIO." : "en estado INACTIVA.");
        }

        $alertaCreada = upsertAlertaIdempotente($pdo, [
            'tipo_alerta'       => $tipoAlertaU,
            'titulo'            => $titulo,
            'descripcion'       => $mensaje,
            'mensaje'           => $mensaje,
            'id_unidad'         => $idU,
            'modulo_destino'    => 'unidades',
            'id_relacionado'    => $idU,
            'id_centro'         => $idCU,
            'tipo_evento_mongo' => $tipoMongoU,
        ]);

        $metaData = [
            'id_unidad'         => $idU,
            'nombre_unidad'     => $u['nombre_unidad'] ?? '—',
            'numero_economico'  => $u['numero_economico'] ?? '—',
            'placas'            => $u['placas'] ?? '—',
            'marca'             => $u['marca'] ?? '—',
            'modelo'            => $u['modelo'] ?? '—',
            'tipo_unidad'       => $u['tipo_unidad'] ?? '—',
            'estado_actual'     => $estU,
            'id_centro'         => $idCU,
            'tipo_evento_mongo' => $tipoMongoU,
        ];

        upsertNotificacionIdempotente($pdo, [
            'tipo'              => $tipoNotifU,
            'titulo'            => $titulo,
            'mensaje'           => $mensaje,
            'modulo_destino'    => 'unidades',
            'id_relacionado'    => $idU,
            'metadata'          => $metaData,
            'id_centro'         => $idCU,
            'tipo_evento_mongo' => $tipoMongoU,
        ]);

        if ($alertaCreada) {
            $totalGeneradas++;
            try {
                require_once __DIR__ . '/fcm_push.php';
                fcmDispatchCentroEvent($pdo, $tipoNotifU, [
                    'titulo'         => $titulo,
                    'mensaje'        => $mensaje,
                    'tipo'           => $tipoNotifU,
                    'modulo_destino' => 'unidades',
                    'id_relacionado' => (string)$idU,
                    'id_centro'      => $idCU,
                    'roles'          => ['administrador_sistema', 'administrador', 'mecanico'],
                ]);
            } catch (\Throwable $fcmErr) {
                error_log("Error enviando FCM para unidad {$idU} ({$tipoNotifU}): " . $fcmErr->getMessage());
            }
        }
    }

    return [
        'unidades_revisadas' => count($unidadesEspeciales),
        'alertas_generadas'  => $totalGeneradas,
    ];
}

/**
 * Sincroniza de forma integral e idempotente las alertas de refacciones, herramientas y unidades
 * para el centro especificado (o todos los centros si es null).
 */
function sincronizarAlertasSistema(PDO $pdo, ?int $idCentro = null): void
{
    resolverAlertasStockBajo($pdo);
    generarAlertasStockBajo($pdo, null, $idCentro);
    sincronizarAlertasHerramientas($pdo, $idCentro);
    sincronizarAlertasUnidades($pdo, null, $idCentro);
}


<?php
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../core/notifications.php';

// Asegurar la existencia de la tabla incidencias en el sistema
try {
    $pdo = Database::getConnection();
    $pdo->exec("CREATE TABLE IF NOT EXISTS incidencias (
        id_incidencia INT AUTO_INCREMENT PRIMARY KEY,
        id_unidad INT NULL,
        id_empleado INT NULL,
        id_usuario INT NULL,
        tipo VARCHAR(50) NOT NULL,
        descripcion TEXT NOT NULL,
        prioridad ENUM('baja', 'media', 'alta', 'critica') NOT NULL DEFAULT 'media',
        estado ENUM('abierta', 'en_proceso', 'resuelta', 'cerrada') NOT NULL DEFAULT 'abierta',
        fecha_creacion TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (id_unidad) REFERENCES unidades(id_unidad) ON DELETE SET NULL,
        FOREIGN KEY (id_empleado) REFERENCES empleados(id_empleado) ON DELETE SET NULL,
        FOREIGN KEY (id_usuario) REFERENCES usuarios(id_usuario) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) {
    error_log("Error creating table incidencias: " . $e->getMessage());
}

/**
 * Resuelve un término de búsqueda a una herramienta específica.
 * Aplica aislamiento por centro cuando se provee $centroId.
 */
function resolveHerramienta($term, $pdo, $centroId = null) {
    $term = trim((string)$term);
    if ($term === '') return ['ok' => false, 'error' => 'Nombre de herramienta vacío.'];
    $scope = ($centroId !== null) ? " AND id_centro = ?" : "";

    if (is_numeric($term)) {
        $stmt = $pdo->prepare("SELECT id_herramienta, nombre, estado FROM herramientas WHERE id_herramienta = ?" . $scope);
        $args = [(int)$term];
        if ($centroId !== null) $args[] = $centroId;
        $stmt->execute($args);
        $row = $stmt->fetch();
        if ($row) {
            return ['ok' => true, 'id' => (int)$row['id_herramienta'], 'nombre' => $row['nombre'], 'estado' => $row['estado']];
        }
    }

    $stmt = $pdo->prepare("SELECT id_herramienta, nombre, estado FROM herramientas WHERE nombre LIKE ?" . $scope . " LIMIT 2");
    $args = ['%' . $term . '%'];
    if ($centroId !== null) $args[] = $centroId;
    $stmt->execute($args);
    $rows = $stmt->fetchAll();

    if (count($rows) === 0) {
        return ['ok' => false, 'error' => "No se encontró la herramienta '$term' en el almacén."];
    }
    if (count($rows) > 1) {
        $names = array_map(fn($r) => "{$r['nombre']} (ID: {$r['id_herramienta']})", $rows);
        return ['ok' => false, 'error' => "Búsqueda ambigua para herramienta '$term'. Coincidencias: " . implode(', ', $names)];
    }

    return ['ok' => true, 'id' => (int)$rows[0]['id_herramienta'], 'nombre' => $rows[0]['nombre'], 'estado' => $rows[0]['estado']];
}

/**
 * Resuelve un término de búsqueda a un empleado activo específico.
 * Aplica aislamiento por centro cuando se provee $centroId.
 */
function resolveEmpleado($term, $pdo, $centroId = null) {
    $term = trim((string)$term);
    if ($term === '') return ['ok' => false, 'error' => 'Nombre de empleado vacío.'];
    $scope = ($centroId !== null) ? " AND id_centro = ?" : "";

    if (is_numeric($term)) {
        $stmt = $pdo->prepare("SELECT id_empleado, nombre FROM empleados WHERE id_empleado = ? AND estado = 'activo'" . $scope);
        $args = [(int)$term];
        if ($centroId !== null) $args[] = $centroId;
        $stmt->execute($args);
        $row = $stmt->fetch();
        if ($row) {
            return ['ok' => true, 'id' => (int)$row['id_empleado'], 'nombre' => $row['nombre']];
        }
    }

    $stmt = $pdo->prepare("SELECT id_empleado, nombre FROM empleados WHERE nombre LIKE ? AND estado = 'activo'" . $scope . " LIMIT 2");
    $args = ['%' . $term . '%'];
    if ($centroId !== null) $args[] = $centroId;
    $stmt->execute($args);
    $rows = $stmt->fetchAll();

    if (count($rows) === 0) {
        return ['ok' => false, 'error' => "No se encontró el empleado activo '$term'."];
    }
    if (count($rows) > 1) {
        $names = array_map(fn($r) => "{$r['nombre']} (ID: {$r['id_empleado']})", $rows);
        return ['ok' => false, 'error' => "Búsqueda ambigua para empleado '$term'. Coincidencias: " . implode(', ', $names)];
    }

    return ['ok' => true, 'id' => (int)$rows[0]['id_empleado'], 'nombre' => $rows[0]['nombre']];
}

/**
 * Resuelve un término de búsqueda a una unidad específica.
 * Aplica aislamiento por centro cuando se provee $centroId.
 */
function resolveUnidad($term, $pdo, $centroId = null) {
    $term = trim((string)$term);
    if ($term === '') return ['ok' => false, 'error' => 'Identificador de unidad vacío.'];
    $scope = ($centroId !== null) ? " AND id_centro = ?" : "";

    if (is_numeric($term)) {
        $stmt = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, placas, tipo_control FROM unidades WHERE id_unidad = ?" . $scope);
        $args = [(int)$term];
        if ($centroId !== null) $args[] = $centroId;
        $stmt->execute($args);
        $row = $stmt->fetch();
        if ($row) {
            return [
                'ok' => true, 
                'id' => (int)$row['id_unidad'], 
                'nombre_unidad' => $row['nombre_unidad'], 
                'numero_economico' => $row['numero_economico'],
                'placas' => $row['placas'],
                'tipo_control' => $row['tipo_control']
            ];
        }
    }

    $stmt = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, placas, tipo_control FROM unidades 
                           WHERE (nombre_unidad LIKE ? OR numero_economico = ? OR placas = ?)" . $scope . " LIMIT 2");
    $args = ['%' . $term . '%', $term, $term];
    if ($centroId !== null) $args[] = $centroId;
    $stmt->execute($args);
    $rows = $stmt->fetchAll();

    if (count($rows) === 0) {
        return ['ok' => false, 'error' => "No se encontró la unidad '$term' en la flota."];
    }
    if (count($rows) > 1) {
        $names = array_map(fn($r) => "{$r['nombre_unidad']} (Eco: {$r['numero_economico']}, ID: {$r['id_unidad']})", $rows);
        return ['ok' => false, 'error' => "Búsqueda ambigua para unidad '$term'. Coincidencias: " . implode(', ', $names)];
    }

    return [
        'ok' => true, 
        'id' => (int)$rows[0]['id_unidad'], 
        'nombre_unidad' => $rows[0]['nombre_unidad'], 
        'numero_economico' => $rows[0]['numero_economico'],
        'placas' => $rows[0]['placas'],
        'tipo_control' => $rows[0]['tipo_control']
    ];
}

/**
 * Resuelve un término de búsqueda a una refacción específica.
 * Aplica aislamiento por centro cuando se provee $centroId.
 */
function resolveRefaccion($term, $pdo, $centroId = null) {
    $term = trim((string)$term);
    if ($term === '') return ['ok' => false, 'error' => 'Nombre de refacción vacío.'];
    $scope = ($centroId !== null) ? " AND id_centro = ?" : "";
    $scopeArgs = ($centroId !== null) ? [$centroId] : [];

    if (is_numeric($term)) {
        $stmt = $pdo->prepare("SELECT id_refaccion, nombre, stock_actual FROM refacciones WHERE id_refaccion = ? AND estado = 'activa'" . $scope);
        $stmt->execute(array_merge([(int)$term], $scopeArgs));
        $row = $stmt->fetch();
        if ($row) {
            return ['ok' => true, 'id' => (int)$row['id_refaccion'], 'nombre' => $row['nombre'], 'stock_actual' => (float)$row['stock_actual']];
        }
    }

    $stmt = $pdo->prepare("SELECT id_refaccion, text_search FROM (
        SELECT id_refaccion, nombre, estado, id_centro,
               CONCAT(COALESCE(nombre,''), ' ', COALESCE(numero_parte,''), ' ', COALESCE(numero_interno,'')) as text_search
        FROM refacciones
    ) as sub WHERE (sub.text_search LIKE ? OR sub.id_refaccion = ?) AND sub.estado = 'activa'" . $scope . " LIMIT 2");
    $stmt->execute(array_merge(['%' . $term . '%', $term], $scopeArgs));
    $rows = $stmt->fetchAll();

    if (count($rows) === 0) {
        return ['ok' => false, 'error' => "No se encontró la refacción activa '$term'."];
    }
    
    // Fetch detailed info for unique match
    if (count($rows) > 1) {
        // Fallback exact match or get names
        $stmtNames = $pdo->prepare("SELECT id_refaccion, nombre FROM refacciones WHERE (nombre LIKE ? OR numero_parte = ? OR numero_interno = ?) AND estado = 'activa'" . $scope . " LIMIT 2");
        $stmtNames->execute(array_merge(['%' . $term . '%', $term, $term], $scopeArgs));
        $rowsNames = $stmtNames->fetchAll();
        if (count($rowsNames) > 1) {
            $names = array_map(fn($r) => "{$r['nombre']} (ID: {$r['id_refaccion']})", $rowsNames);
            return ['ok' => false, 'error' => "Búsqueda ambigua para refacción '$term'. Coincidencias: " . implode(', ', $names)];
        }
        $rows = $rowsNames;
    }

    $stmtDetail = $pdo->prepare("SELECT id_refaccion, nombre, stock_actual FROM refacciones WHERE id_refaccion = ?");
    $stmtDetail->execute([$rows[0]['id_refaccion']]);
    $detail = $stmtDetail->fetch();

    return ['ok' => true, 'id' => (int)$detail['id_refaccion'], 'nombre' => $detail['nombre'], 'stock_actual' => (float)$detail['stock_actual']];
}

/**
 * Registra logs de auditoría para cada operación del sistema.
 */
function logOperation($user, $operation, $data, $result) {
    $logDir = __DIR__ . '/../../logs';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }
    $logFile = $logDir . '/operations.log';
    $logEntry = sprintf(
        "[%s] User ID: %d (%s) | Rol: %s | Operation: %s | Data: %s | Result: %s\n",
        date('Y-m-d H:i:s'),
        $user['id_usuario'] ?? 0,
        $user['nombre'] ?? 'Desconocido',
        $user['rol'] ?? 'Desconocido',
        $operation,
        json_encode($data, JSON_UNESCAPED_UNICODE),
        json_encode($result, JSON_UNESCAPED_UNICODE)
    );
    file_put_contents($logFile, $logEntry, FILE_APPEND);
}

/**
 * Enruta la ejecución de operaciones transaccionales del ERP.
 * @param int|null $centroId Centro operativo activo. null => legado/CLI (sin aislamiento).
 */
function executeOperation($operation, $data, $user, $centroId = null) {
    $pdo = Database::getConnection();
    $result = [];

    switch ($operation) {
        case "crear_prestamo":
            $result = crearPrestamo($data, $user, $pdo, $centroId);
            break;

        case "registrar_mantenimiento":
            $result = registrarMantenimiento($data, $user, $pdo, $centroId);
            break;

        case "asignar_herramienta":
            $result = asignarHerramienta($data, $user, $pdo, $centroId);
            break;

        case "registrar_incidencia":
            $result = registrarIncidencia($data, $user, $pdo, $centroId);
            break;

        case "actualizar_estado_unidad":
            $result = actualizarEstadoUnidad($data, $user, $pdo, $centroId);
            break;

        case "movimiento_inventario":
            $result = movimientoInventario($data, $user, $pdo, $centroId);
            break;

        default:
            $result = [
                "ok" => false,
                "error" => "Operación no soportada por el motor operativo"
            ];
            break;
    }

    logOperation($user, $operation, $data, $result);
    return $result;
}

/**
 * 1. Crear Préstamo
 */
function crearPrestamo($data, $user, $pdo, $centroId = null) {
    $herramientaTerm = $data['herramienta'] ?? $data['id_herramienta'] ?? '';
    $empleadoTerm = $data['empleado'] ?? $data['id_empleado'] ?? '';
    $observaciones = $data['observaciones'] ?? 'Préstamo registrado vía Asistente de IA';

    // Resolver herramienta
    $resTool = resolveHerramienta($herramientaTerm, $pdo, $centroId);
    if (!$resTool['ok']) return $resTool;

    // Resolver empleado
    $resEmp = resolveEmpleado($empleadoTerm, $pdo, $centroId);
    if (!$resEmp['ok']) return $resEmp;

    // Validar disponibilidad
    if ($resTool['estado'] !== 'disponible') {
        return [
            'ok' => false,
            'error' => "La herramienta '{$resTool['nombre']}' no está disponible para préstamo. Estado actual: {$resTool['estado']}."
        ];
    }

    // Resolver centro final de forma segura
    // El centroId SIEMPRE debe provenir del contexto de sesión autenticada (no del cliente).
    // Si no hay centroId de sesión, se rechaza la operación para prevenir asignaciones sin centro.
    if ($centroId === null || (int)$centroId <= 0) {
        return ['ok' => false, 'error' => 'No se pudo determinar el centro operativo activo de la sesión. Inicia sesión correctamente antes de registrar préstamos.'];
    }
    $centroFinal = (int)$centroId;

    try {
        $pdo->beginTransaction();

        $fechaPrestamo = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO prestamos_herramientas
            (id_herramienta, id_empleado, id_usuario_entrega, estado, observaciones_prestamo, fecha_prestamo, id_centro)
            VALUES (?, ?, ?, 'prestada', ?, ?, ?)");
        $stmt->execute([
            $resTool['id'],
            $resEmp['id'],
            $user['id_usuario'],
            $observaciones,
            $fechaPrestamo,
            $centroFinal
        ]);

        $idPrestamo = (int)$pdo->lastInsertId();

        $update = $pdo->prepare("UPDATE herramientas SET estado = 'prestada' WHERE id_herramienta = ?");
        $update->execute([$resTool['id']]);

        $pdo->commit();

        return [
            'ok' => true,
            'id_prestamo' => $idPrestamo,
            'herramienta' => $resTool['nombre'],
            'id_herramienta' => $resTool['id'],
            'empleado' => $resEmp['nombre'],
            'id_empleado' => $resEmp['id']
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in crearPrestamo: " . $e->getMessage());
        return ['ok' => false, 'error' => 'Error al registrar el préstamo en la base de datos.'];
    }
}

/**
 * 2. Registrar Mantenimiento
 */
function registrarMantenimiento($data, $user, $pdo, $centroId = null) {
    $unidadTerm = $data['unidad'] ?? $data['id_unidad'] ?? '';
    $concepto = $data['concepto'] ?? '';
    $tipo = $data['tipo_mantenimiento'] ?? 'preventivo';
    $horasTrabajo = isset($data['horas_trabajo']) ? (float)$data['horas_trabajo'] : null;
    $kilometraje = isset($data['kilometraje']) ? (int)$data['kilometraje'] : null;
    $observaciones = $data['observaciones'] ?? 'Mantenimiento registrado vía Asistente de IA';
    $costoMano = (float)($data['costo_mano_obra'] ?? 0);
    $costoRef = (float)($data['costo_refacciones'] ?? 0);
    $costoTotal = (float)($data['costo_total'] ?? ($costoMano + $costoRef));

    if (empty($concepto)) {
        return ['ok' => false, 'error' => 'El concepto o descripción del mantenimiento es obligatorio.'];
    }

    if (!in_array($tipo, ['preventivo', 'correctivo', 'predictivo'])) {
        $tipo = 'preventivo';
    }

    // Resolver unidad
    $resUnidad = resolveUnidad($unidadTerm, $pdo, $centroId);
    if (!$resUnidad['ok']) return $resUnidad;

    $idUnidad = $resUnidad['id'];
    $tipoControl = $resUnidad['tipo_control'];

    // Filtrar lecturas según tipo de control
    if ($tipoControl === 'horas') {
        $kilometraje = null;
    } elseif ($tipoControl === 'kilometraje') {
        $horasTrabajo = null;
    } elseif ($tipoControl === 'tiempo') {
        $horasTrabajo = null;
        $kilometraje = null;
    }

    // Resolver centro final de forma segura
    // El centroId SIEMPRE debe provenir del contexto de sesión autenticada (no del cliente).
    // Si no hay centroId de sesión, se rechaza la operación para prevenir registros sin centro.
    if ($centroId === null || (int)$centroId <= 0) {
        return ['ok' => false, 'error' => 'No se pudo determinar el centro operativo activo de la sesión. Inicia sesión correctamente antes de registrar mantenimientos.'];
    }
    $centroFinal = (int)$centroId;

    try {
        $pdo->beginTransaction();

        $fechaServicio = date('Y-m-d');
        $stmt = $pdo->prepare("INSERT INTO servicios_mecanicos
            (id_unidad, id_usuario, fecha_servicio, concepto, tipo_mantenimiento, horas_trabajo, kilometraje, observaciones, costo_mano_obra, costo_refacciones, costo_total, id_centro)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $idUnidad,
            $user['id_usuario'],
            $fechaServicio,
            $concepto,
            $tipo,
            $horasTrabajo,
            $kilometraje,
            $observaciones,
            $costoMano,
            $costoRef,
            $costoTotal,
            $centroFinal
        ]);

        $idServicio = (int)$pdo->lastInsertId();

        // Si se registraron horas de trabajo, actualizar las horas actuales de la unidad
        if ($horasTrabajo !== null && $horasTrabajo > 0) {
            $alertasFile = __DIR__ . '/../../core/alertas_mantenimiento.php';
            if (file_exists($alertasFile)) {
                require_once $alertasFile;
                if (function_exists('sincronizarHorasActualesUnidad')) {
                    sincronizarHorasActualesUnidad($pdo, $idUnidad, $horasTrabajo);
                }
            } else {
                $stmtUpdateHoras = $pdo->prepare("UPDATE unidades SET horas_actuales = COALESCE(horas_actuales, 0) + ? WHERE id_unidad = ?");
                $stmtUpdateHoras->execute([$horasTrabajo, $idUnidad]);
            }
        }

        // Si la unidad estaba en taller, regresarla a activa al completarse el mantenimiento
        $stmtStatus = $pdo->prepare("SELECT estado FROM unidades WHERE id_unidad = ?");
        $stmtStatus->execute([$idUnidad]);
        $currentStatus = $stmtStatus->fetchColumn();
        if ($currentStatus === 'en_mantenimiento') {
            $stmtUpdateStatus = $pdo->prepare("UPDATE unidades SET estado = 'activa' WHERE id_unidad = ?");
            $stmtUpdateStatus->execute([$idUnidad]);
        }

        $pdo->commit();

        return [
            'ok' => true,
            'id_servicio' => $idServicio,
            'unidad' => $resUnidad['nombre_unidad'],
            'id_unidad' => $idUnidad,
            'concepto' => $concepto,
            'tipo_mantenimiento' => $tipo
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in registrarMantenimiento: " . $e->getMessage());
        return ['ok' => false, 'error' => 'Error al registrar el servicio mecánico en la base de datos.'];
    }
}

/**
 * 3. Asignar Herramienta
 */
function asignarHerramienta($data, $user, $pdo, $centroId = null) {
    $herramientaTerm = $data['herramienta'] ?? $data['id_herramienta'] ?? '';
    $empleadoTerm = $data['empleado'] ?? $data['id_empleado'] ?? '';
    $observaciones = $data['observaciones'] ?? 'Asignación registrada vía Asistente de IA';

    // Resolver herramienta
    $resTool = resolveHerramienta($herramientaTerm, $pdo, $centroId);
    if (!$resTool['ok']) return $resTool;

    // Resolver empleado
    $resEmp = resolveEmpleado($empleadoTerm, $pdo, $centroId);
    if (!$resEmp['ok']) return $resEmp;

    // Validar disponibilidad
    if ($resTool['estado'] === 'asignada_empleado') {
        return ['ok' => false, 'error' => "La herramienta '{$resTool['nombre']}' ya se encuentra asignada permanentemente a un empleado."];
    }
    if ($resTool['estado'] === 'prestada') {
        return ['ok' => false, 'error' => "La herramienta '{$resTool['nombre']}' se encuentra prestada actualmente. Debe devolverse antes de asignarse."];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO herramientas_asignadas_empleados 
            (id_herramienta, id_empleado, observaciones, id_usuario_asigna, fecha_asignacion) 
            VALUES (?, ?, ?, ?, NOW())");
        $stmt->execute([
            $resTool['id'],
            $resEmp['id'],
            $observaciones,
            $user['id_usuario']
        ]);

        $idAsignacion = (int)$pdo->lastInsertId();

        $update = $pdo->prepare("UPDATE herramientas SET estado = 'asignada_empleado' WHERE id_herramienta = ?");
        $update->execute([$resTool['id']]);

        $pdo->commit();

        return [
            'ok' => true,
            'id_asignacion' => $idAsignacion,
            'herramienta' => $resTool['nombre'],
            'id_herramienta' => $resTool['id'],
            'empleado' => $resEmp['nombre'],
            'id_empleado' => $resEmp['id']
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in asignarHerramienta: " . $e->getMessage());
        return ['ok' => false, 'error' => 'Error al asignar la herramienta en la base de datos.'];
    }
}

/**
 * 4. Registrar Incidencia
 */
function registrarIncidencia($data, $user, $pdo, $centroId = null) {
    $descripcion = $data['descripcion'] ?? '';
    $unidadTerm = $data['unidad'] ?? $data['id_unidad'] ?? null;
    $empleadoTerm = $data['empleado'] ?? $data['id_empleado'] ?? null;
    $prioridad = $data['prioridad'] ?? 'media';
    $tipo = $data['tipo'] ?? 'otro';

    if (empty($descripcion)) {
        return ['ok' => false, 'error' => 'La descripción de la incidencia es obligatoria.'];
    }

    // Mapeo inteligente de prioridad
    $descLower = mb_strtolower($descripcion);
    if (strpos($descLower, 'crítica') !== false || strpos($descLower, 'critica') !== false || strpos($descLower, 'urgente') !== false || strpos($descLower, 'grave') !== false) {
        $prioridad = 'critica';
    } elseif (strpos($descLower, 'alta') !== false) {
        $prioridad = 'alta';
    } elseif (strpos($descLower, 'baja') !== false) {
        $prioridad = 'baja';
    }

    if (!in_array($prioridad, ['baja', 'media', 'alta', 'critica'])) {
        $prioridad = 'media';
    }

    // Resolver unidad si se especificó
    $idUnidad = null;
    $unidadNombre = '';
    if ($unidadTerm !== null && trim((string)$unidadTerm) !== '') {
        $resUnidad = resolveUnidad($unidadTerm, $pdo, $centroId);
        if ($resUnidad['ok']) {
            $idUnidad = $resUnidad['id'];
            $unidadNombre = $resUnidad['nombre_unidad'];
        }
    }

    // Resolver empleado si se especificó
    $idEmpleado = null;
    $empleadoNombre = '';
    if ($empleadoTerm !== null && trim((string)$empleadoTerm) !== '') {
        $resEmp = resolveEmpleado($empleadoTerm, $pdo, $centroId);
        if ($resEmp['ok']) {
            $idEmpleado = $resEmp['id'];
            $empleadoNombre = $resEmp['nombre'];
        }
    }

    // Deducción del tipo de incidencia si no está especificado
    if ($tipo === 'otro') {
        if ($idUnidad !== null) {
            $tipo = 'falla_unidad';
        } elseif ($idEmpleado !== null) {
            $tipo = 'problema_prestamo';
        }
    }

    if (!in_array($tipo, ['falla_unidad', 'herramienta_danada', 'herramienta_extraviada', 'error_sistema', 'problema_prestamo', 'accidente', 'otro'])) {
        $tipo = 'otro';
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO incidencias (id_unidad, id_empleado, id_usuario, tipo, descripcion, prioridad, estado) 
                               VALUES (?, ?, ?, ?, ?, ?, 'abierta')");
        $stmt->execute([
            $idUnidad,
            $idEmpleado,
            $user['id_usuario'],
            $tipo,
            $descripcion,
            $prioridad
        ]);

        $idIncidencia = (int)$pdo->lastInsertId();

        // Notificar en la tabla notificaciones al administrador
        $tipoLabel = ucfirst(str_replace('_', ' ', $tipo));
        $asociacion = '';
        if ($unidadNombre) $asociacion .= " Unidad: $unidadNombre.";
        if ($empleadoNombre) $asociacion .= " Empleado: $empleadoNombre.";

        NotificationHelper::create(
            'incidencia_campo',
            "Incidencia IA: " . $tipoLabel,
            "Reportado por: {$user['nombre']}. Prioridad: " . strtoupper($prioridad) . ".$asociacion Descripción: $descripcion",
            'administrador',
            null,
            ['id_incidencia' => $idIncidencia, 'tipo' => $tipo, 'prioridad' => $prioridad]
        );

        $pdo->commit();

        return [
            'ok' => true,
            'id_incidencia' => $idIncidencia,
            'descripcion' => $descripcion,
            'prioridad' => $prioridad,
            'tipo' => $tipo,
            'unidad' => $unidadNombre ?: null,
            'empleado' => $empleadoNombre ?: null
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in registrarIncidencia: " . $e->getMessage());
        return ['ok' => false, 'error' => 'Error al registrar la incidencia en la base de datos.'];
    }
}

/**
 * 5. Actualizar Estado de Unidad
 */
function actualizarEstadoUnidad($data, $user, $pdo, $centroId = null) {
    $unidadTerm = $data['unidad'] ?? $data['id_unidad'] ?? '';
    $estado = $data['estado'] ?? $data['estatus'] ?? '';

    if (empty($estado)) {
        return ['ok' => false, 'error' => 'El estado es obligatorio (activa, inactiva, en_mantenimiento, fuera_servicio).'];
    }

    // Normalizar estados coloquiales
    $estado = strtolower(trim((string)$estado));
    if ($estado === 'reparación' || $estado === 'reparacion' || $estado === 'taller') {
        $estado = 'en_mantenimiento';
    } elseif ($estado === 'activo' || $estado === 'funcionando' || $estado === 'lista') {
        $estado = 'activa';
    } elseif ($estado === 'inactivo' || $estado === 'parado') {
        $estado = 'inactiva';
    } elseif ($estado === 'dañado' || $estado === 'malogrado' || $estado === 'roto' || $estado === 'baja') {
        $estado = 'fuera_servicio';
    }

    if (!in_array($estado, ['activa', 'inactiva', 'en_mantenimiento', 'fuera_servicio'])) {
        return ['ok' => false, 'error' => "Estado '$estado' no es válido. Valores válidos: activa, inactiva, en_mantenimiento, fuera_servicio."];
    }

    // Resolver unidad
    $resUnidad = resolveUnidad($unidadTerm, $pdo, $centroId);
    if (!$resUnidad['ok']) return $resUnidad;

    $idUnidad = $resUnidad['id'];

    try {
        $pdo->beginTransaction();

        // Defensa en profundidad: se incluye id_centro como barrera adicional
        $centroFinal = ($centroId !== null && (int)$centroId > 0) ? (int)$centroId : null;
        if ($centroFinal === null || $centroFinal <= 0) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'error' => 'No se pudo determinar el centro operativo activo de la sesión.'];
        }
        $stmt = $pdo->prepare("UPDATE unidades SET estado = ? WHERE id_unidad = ? AND id_centro = ?");
        $stmt->execute([$estado, $idUnidad, $centroFinal]);

        // Registrar historial en notificaciones
        $mensaje = "El Asistente de IA actualizó el estado de la unidad '{$resUnidad['nombre_unidad']}' (ID: {$idUnidad}) a '" . strtoupper($estado) . "' por solicitud de {$user['nombre']}.";
        NotificationHelper::create(
            'historial_unidad',
            "Cambio de estado de unidad",
            $mensaje,
            'administrador',
            null,
            ['id_unidad' => $idUnidad, 'nuevo_estado' => $estado, 'id_usuario_cambia' => $user['id_usuario']]
        );

        $pdo->commit();

        return [
            'ok' => true,
            'id_unidad' => $idUnidad,
            'unidad' => $resUnidad['nombre_unidad'],
            'estado' => $estado
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in actualizarEstadoUnidad: " . $e->getMessage());
        return ['ok' => false, 'error' => 'Error al actualizar el estado de la unidad en la base de datos.'];
    }
}

/**
 * 6. Movimiento de Inventario (Refacciones)
 */
function movimientoInventario($data, $user, $pdo, $centroId = null) {
    $refaccionTerm = $data['refaccion'] ?? $data['id_refaccion'] ?? '';
    $tipo = $data['tipo_movimiento'] ?? '';
    $cantidad = (float)($data['cantidad'] ?? 0);
    $motivo = $data['motivo'] ?? 'Movimiento registrado vía Asistente de IA';
    $observaciones = $data['observaciones'] ?? '';
    $unidadTerm = $data['unidad'] ?? $data['id_unidad'] ?? null;

    if ($cantidad <= 0) {
        return ['ok' => false, 'error' => 'La cantidad del movimiento debe ser un número mayor a cero.'];
    }

    // Normalizar tipo
    $tipo = strtolower(trim((string)$tipo));
    if ($tipo === 'ingreso' || $tipo === 'compra' || $tipo === 'carga') {
        $tipo = 'entrada';
    } elseif ($tipo === 'egreso' || $tipo === 'gasto' || $tipo === 'consumo' || $tipo === 'uso') {
        $tipo = 'salida';
    }

    if (!in_array($tipo, ['entrada', 'salida', 'ajuste'])) {
        return ['ok' => false, 'error' => "El tipo de movimiento '$tipo' no es válido. Debe ser entrada, salida o ajuste."];
    }

    // Resolver refaccion
    $resRef = resolveRefaccion($refaccionTerm, $pdo, $centroId);
    if (!$resRef['ok']) return $resRef;

    $idRefaccion = $resRef['id'];
    $stockActual = $resRef['stock_actual'];

    // Resolver unidad si está provista
    $idUnidad = null;
    if ($unidadTerm !== null && trim((string)$unidadTerm) !== '') {
        $resUnidad = resolveUnidad($unidadTerm, $pdo, $centroId);
        if ($resUnidad['ok']) {
            $idUnidad = $resUnidad['id'];
        }
    }

    try {
        $pdo->beginTransaction();

        // Lock and fetch current stock
        $stmtLock = $pdo->prepare("SELECT stock_actual FROM refacciones WHERE id_refaccion = ? FOR UPDATE");
        $stmtLock->execute([$idRefaccion]);
        $stockActual = (float)$stmtLock->fetchColumn();

        // Validate stock if exit
        if ($tipo === 'salida' && $cantidad > $stockActual) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'error' => "Stock insuficiente para '{$resRef['nombre']}'. Disponible: $stockActual, solicitado: $cantidad."
            ];
        }

        $dbTipoMov = $tipo;
        $dbCantidad = $cantidad;
        $stockAntes = $stockActual;
        $stockDespues = $stockActual;
        $tipoTrazabilidad = 'ENTRADA';
        $origen = 'Inventario';

        if ($tipo === 'entrada') {
            $stockDespues = $stockAntes + $cantidad;
            $tipoTrazabilidad = 'ENTRADA';
        } elseif ($tipo === 'salida') {
            $stockDespues = $stockAntes - $cantidad;
            $tipoTrazabilidad = 'SALIDA';
        } elseif ($tipo === 'ajuste') {
            $diff = $cantidad - $stockAntes;
            $origen = 'Ajuste';
            if ($diff > 0) {
                $dbTipoMov = 'entrada';
                $dbCantidad = $diff;
                $stockDespues = $cantidad;
                $tipoTrazabilidad = 'AJUSTE_POSITIVO';
            } elseif ($diff < 0) {
                $dbTipoMov = 'salida';
                $dbCantidad = abs($diff);
                $stockDespues = $cantidad;
                $tipoTrazabilidad = 'AJUSTE_NEGATIVO';
            } else {
                $dbTipoMov = 'ajuste';
                $dbCantidad = 0;
                $stockDespues = $cantidad;
                $tipoTrazabilidad = 'CORRECCION_ADMINISTRATIVA';
            }
        }

        // Resolver centro final de forma segura
        // El centroId SIEMPRE debe provenir del contexto de sesión autenticada (no del cliente).
        // Si no hay centroId de sesión, se rechaza la operación para prevenir movimientos sin centro.
        if ($centroId === null || (int)$centroId <= 0) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'error' => 'No se pudo determinar el centro operativo activo de la sesión. Inicia sesión correctamente antes de registrar movimientos de inventario.'];
        }
        $centroFinal = (int)$centroId;

        // Insertar movimiento
        $stmt = $pdo->prepare("INSERT INTO movimientos_refacciones
            (id_refaccion, id_usuario, id_unidad, tipo_movimiento, cantidad, motivo, observaciones, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'refacciones', ?)");
            
        $stmt->execute([
            $idRefaccion,
            $user['id_usuario'],
            $idUnidad,
            $dbTipoMov,
            $dbCantidad,
            $motivo,
            $observaciones,
            $stockAntes,
            $stockDespues,
            $tipoTrazabilidad,
            $origen,
            $centroFinal
        ]);

        $idMovimiento = (int)$pdo->lastInsertId();

        $pdo->commit();

        return [
            'ok' => true,
            'id_movimiento' => $idMovimiento,
            'refaccion' => $resRef['nombre'],
            'id_refaccion' => $idRefaccion,
            'tipo_movimiento' => $tipo,
            'cantidad' => $cantidad,
            'nuevo_stock' => $stockDespues
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in movimientoInventario: " . $e->getMessage());
        return ['ok' => false, 'error' => 'Error al registrar el movimiento de inventario en la base de datos.'];
    }
}

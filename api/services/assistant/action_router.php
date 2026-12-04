<?php
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../../config/database.php';

/**
 * Enruta la ejecución de la acción real basándose en el intent clasificado.
 * @param int|null $centroId Centro operativo activo. null => consulta global (solo CLI/dev).
 */
function executeAction($intent, $params, $centroId = null) {
    switch ($intent) {
        case "stock_bajo":
            return getStockBajo($params, $centroId);

        case "prestamos_pendientes":
            return getPrestamosPendientes($params, $centroId);

        case "mantenimiento_activo":
            return getMantenimientosActivos($params, $centroId);

        case "unidades_estado":
            return getUnidadesEstado($params, $centroId);

        case "reportes_generales":
            return getReportesGenerales($params, $centroId);

        default:
            return [
                "error" => "Intent no soportado por el ruteador de acciones."
            ];
    }
}

/**
 * Consulta refacciones o herramientas en estado crítico de stock o disponibilidad.
 */
function getStockBajo($params, $centroId = null) {
    try {
        $pdo = Database::getConnection();
        $tipo = isset($params['tipo']) ? strtolower((string)$params['tipo']) : 'refacciones';
        $scope = ($centroId !== null) ? " AND id_centro = ?" : "";
        $values = ($centroId !== null) ? [$centroId] : [];
        
        $results = [];
        
        if ($tipo === 'refacciones' || $tipo === 'todos') {
            $stmt = $pdo->prepare("SELECT id_refaccion, nombre, stock_actual, stock_minimo, marca, ubicacion 
                FROM refacciones 
                WHERE stock_actual <= stock_minimo AND estado = 'activa'" . $scope . "
                ORDER BY stock_actual ASC");
            $stmt->execute($values);
            $results['refacciones_criticas'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        
        if ($tipo === 'herramientas' || $tipo === 'todos') {
            // Herramientas dañadas o perdidas que requieren atención
            $stmt = $pdo->prepare("SELECT id_herramienta, nombre, estado, marca, ubicacion 
                FROM herramientas 
                WHERE estado IN ('danada', 'extraviada')" . $scope . "
                ORDER BY nombre ASC");
            $stmt->execute($values);
            $results['herramientas_no_disponibles'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        
        return $results;
    } catch (PDOException $e) {
        error_log("Error in getStockBajo: " . $e->getMessage());
        return ["error" => "Error al consultar inventario crítico."];
    }
}

/**
 * Consulta préstamos vigentes de herramientas.
 */
function getPrestamosPendientes($params, $centroId = null) {
    try {
        $pdo = Database::getConnection();
        $empleado = isset($params['empleado']) ? trim((string)$params['empleado']) : null;
        $herramienta = isset($params['herramienta']) ? trim((string)$params['herramienta']) : null;
        
        $sql = "SELECT ph.id_prestamo, ph.fecha_prestamo, ph.observaciones_prestamo, 
                       h.nombre AS herramienta, h.medida, e.nombre AS empleado, ue.nombre AS usuario_entrega
                FROM prestamos_herramientas ph
                INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
                LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
                LEFT JOIN usuarios ue ON ue.id_usuario = ph.id_usuario_entrega
                WHERE ph.estado = 'prestada'";
                
        $conditions = [];
        $values = [];
        
        if ($centroId !== null) {
            $conditions[] = "ph.id_centro = ?";
            $values[] = $centroId;
        }
        
        if ($empleado !== null && $empleado !== '') {
            $conditions[] = "e.nombre LIKE ?";
            $values[] = "%" . $empleado . "%";
        }
        if ($herramienta !== null && $herramienta !== '') {
            $conditions[] = "h.nombre LIKE ?";
            $values[] = "%" . $herramienta . "%";
        }
        
        if (!empty($conditions)) {
            $sql .= " AND " . implode(" AND ", $conditions);
        }
        
        $sql .= " ORDER BY ph.fecha_prestamo DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error in getPrestamosPendientes: " . $e->getMessage());
        return ["error" => "Error al obtener préstamos pendientes."];
    }
}

/**
 * Obtiene las unidades que se encuentran actualmente en taller/mantenimiento.
 */
function getMantenimientosActivos($params, $centroId = null) {
    try {
        $pdo = Database::getConnection();
        $unidad = isset($params['unidad']) ? trim((string)$params['unidad']) : null;
        
        $sql = "SELECT id_unidad, nombre_unidad, numero_economico, placas, modelo, marca, estado, tipo_control 
                FROM unidades 
                WHERE estado = 'en_mantenimiento'";
                
        $values = [];
        if ($centroId !== null) {
            $sql .= " AND id_centro = ?";
            $values[] = $centroId;
        }
        if ($unidad !== null && $unidad !== '') {
            $sql .= " AND (nombre_unidad LIKE ? OR numero_economico LIKE ? OR placas LIKE ?)";
            $values[] = "%" . $unidad . "%";
            $values[] = "%" . $unidad . "%";
            $values[] = "%" . $unidad . "%";
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error in getMantenimientosActivos: " . $e->getMessage());
        return ["error" => "Error al obtener unidades en taller."];
    }
}

/**
 * Consulta el estado de las unidades de la flota.
 */
function getUnidadesEstado($params, $centroId = null) {
    try {
        $pdo = Database::getConnection();
        $estado = isset($params['estado']) ? trim((string)$params['estado']) : null;
        $unidad = isset($params['unidad']) ? trim((string)$params['unidad']) : null;
        
        $sql = "SELECT id_unidad, nombre_unidad, numero_economico, placas, modelo, marca, estado, tipo_control 
                FROM unidades WHERE 1=1";
                
        $values = [];
        if ($centroId !== null) {
            $sql .= " AND id_centro = ?";
            $values[] = $centroId;
        }
        if ($estado !== null && $estado !== '') {
            // Mapeo amigable de estados comunes
            if ($estado === 'reparacion' || $estado === 'taller') {
                $estado = 'en_mantenimiento';
            }
            $sql .= " AND estado = ?";
            $values[] = $estado;
        }
        if ($unidad !== null && $unidad !== '') {
            $sql .= " AND (nombre_unidad LIKE ? OR numero_economico LIKE ? OR placas LIKE ?)";
            $values[] = "%" . $unidad . "%";
            $values[] = "%" . $unidad . "%";
            $values[] = "%" . $unidad . "%";
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error in getUnidadesEstado: " . $e->getMessage());
        return ["error" => "Error al obtener estado de unidades."];
    }
}

/**
 * Genera estadísticas y conteos generales del sistema.
 */
function getReportesGenerales($params, $centroId = null) {
    try {
        $pdo = Database::getConnection();

        $centroParams = ($centroId !== null) ? ['centro' => $centroId] : [];
        $scopeCond = ($centroId !== null) ? "id_centro = :centro" : null;

        // Conteos del centro activo (o global si no hay contexto)
        $config = [
            'herramientas_prestadas'   => ['prestamos_herramientas', "estado = 'prestada'"],
            'stock_bajo'               => ['refacciones', "stock_actual <= stock_minimo"],
            'total_unidades'          => ['unidades', null],
            'total_empleados'         => ['empleados', "estado = 'activo'"],
            'total_mantenimientos'    => ['servicios_mecanicos', null],
            'total_refacciones'       => ['refacciones', null],
            'total_herramientas'      => ['herramientas', null],
        ];

        $counts = [];
        foreach ($config as $key => [$table, $cond]) {
            $sql = "SELECT COUNT(*) FROM `$table`";
            if ($cond !== null && $scopeCond !== null) {
                $sql .= " WHERE $cond AND $scopeCond";
            } elseif ($cond !== null) {
                $sql .= " WHERE $cond";
            } elseif ($scopeCond !== null) {
                $sql .= " WHERE $scopeCond";
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($centroParams);
            $counts[$key] = (int)$stmt->fetchColumn();
        }

        // Distribución de estado de unidades
        $sqlUnidades = "SELECT estado, COUNT(*) as total FROM unidades";
        if ($scopeCond !== null) {
            $sqlUnidades .= " WHERE $scopeCond";
        }
        $sqlUnidades .= " GROUP BY estado";
        $stmtUnidades = $pdo->prepare($sqlUnidades);
        $stmtUnidades->execute($centroParams);
        $unidadesEstados = [];
        foreach ($stmtUnidades->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $unidadesEstados[$row['estado']] = (int)$row['total'];
        }
        
        return [
            "conteos" => [
                "unidades" => $counts['total_unidades'],
                "empleados" => $counts['total_empleados'],
                "herramientas" => $counts['total_herramientas'],
                "refacciones" => $counts['total_refacciones'],
                "herramientas_prestadas" => $counts['herramientas_prestadas'],
                "stock_bajo" => $counts['stock_bajo'],
                "total_mantenimientos" => $counts['total_mantenimientos']
            ],
            "unidades_por_estado" => $unidadesEstados
        ];
    } catch (PDOException $e) {
        error_log("Error in getReportesGenerales: " . $e->getMessage());
        return ["error" => "Error al recopilar reporte estadístico."];
    }
}

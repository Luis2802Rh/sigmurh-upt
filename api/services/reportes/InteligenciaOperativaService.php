<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../trazabilidad/TrazabilidadService.php';

class InteligenciaOperativaService {

    /**
     * Obtener todas las métricas, KPIs, costos, gráficas, rankings y actividad reciente de Inteligencia Operativa.
     *
     * Aislado por Centro Operativo: si $idCentro es un entero mayor a 0, todas las métricas
     * se calculan únicamente para ese centro. Si es null, se calculan de forma global
     * (solo para administrador_sistema / contexto sin restricción).
     *
     * @param string|null $fechaInicio Fecha de inicio (YYYY-MM-DD)
     * @param string|null $fechaFin Fecha de fin (YYYY-MM-DD)
     * @param int|null $idCentro Centro Operativo autorizado (opcional)
     * @return array Estructura completa de Inteligencia Operativa
     */
    public static function getOperationalMetrics($fechaInicio = null, $fechaFin = null, $idCentro = null) {
        $pdo = Database::getConnection();

        // Cláusulas de aislamiento por centro (valor entero, sin inyección).
        $cw   = $idCentro ? " AND id_centro = " . (int)$idCentro : "";
        $cws  = $idCentro ? " AND s.id_centro = " . (int)$idCentro : "";
        $cwu  = $idCentro ? " AND u.id_centro = " . (int)$idCentro : "";
        $cwr  = $idCentro ? " AND r.id_centro = " . (int)$idCentro : "";
        $cwh  = $idCentro ? " AND h.id_centro = " . (int)$idCentro : "";
        $cwe  = $idCentro ? " AND e.id_centro = " . (int)$idCentro : "";
        $cwp  = $idCentro ? " AND p.id_centro = " . (int)$idCentro : "";
        $movRefW = $idCentro ? " AND m.id_refaccion IN (SELECT id_refaccion FROM refacciones WHERE id_centro = " . (int)$idCentro . ")" : "";

        // Rango de fechas por defecto: primer día del año actual hasta hoy (si no se proporciona)
        if (!$fechaInicio) {
            $fechaInicio = date('Y-01-01');
        }
        if (!$fechaFin) {
            $fechaFin = date('Y-m-d');
        }

        $fInicioFull = $fechaInicio . ' 00:00:00';
        $fFinFull = $fechaFin . ' 23:59:59';

        // ──────────────────────────────────────────────────────────
        // 1. KPIs GENERALES Y OPERATIVOS
        // ──────────────────────────────────────────────────────────
        $kpis = [
            'total_unidades' => (int)$pdo->query("SELECT COUNT(*) FROM unidades WHERE estado != 'baja'" . $cw)->fetchColumn(),
            'total_herramientas' => (int)$pdo->query("SELECT COUNT(*) FROM herramientas WHERE estado != 'baja'" . $cw)->fetchColumn(),
            'total_refacciones' => (int)$pdo->query("SELECT COUNT(*) FROM refacciones WHERE estado != 'inactiva'" . $cw)->fetchColumn(),
            'total_empleados' => (int)$pdo->query("SELECT COUNT(*) FROM empleados WHERE estado != 'inactivo'" . $cw)->fetchColumn(),
            'total_mantenimientos' => 0,
            'herramientas_prestadas' => (int)$pdo->query("SELECT COUNT(*) FROM herramientas WHERE estado = 'prestada'" . $cw)->fetchColumn(),
            'herramientas_disponibles' => (int)$pdo->query("SELECT COUNT(*) FROM herramientas WHERE estado = 'disponible'" . $cw)->fetchColumn(),
            'herramientas_danadas' => (int)$pdo->query("SELECT COUNT(*) FROM herramientas WHERE estado = 'danada'" . $cw)->fetchColumn(),
            'refacciones_bajo_stock' => (int)$pdo->query("SELECT COUNT(*) FROM refacciones WHERE stock_actual <= stock_minimo" . $cw)->fetchColumn(),
            'mantenimientos_mes' => (int)$pdo->query("SELECT COUNT(*) FROM servicios_mecanicos WHERE fecha_servicio >= DATE_FORMAT(CURRENT_DATE(), '%Y-%m-01')" . $cw)->fetchColumn()
        ];

        // Mantenimientos en el periodo especificado
        $stmtMantCount = $pdo->prepare("SELECT COUNT(*) FROM servicios_mecanicos WHERE fecha_servicio BETWEEN :inicio AND :fin" . $cw);
        $stmtMantCount->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $kpis['total_mantenimientos'] = (int)$stmtMantCount->fetchColumn();

        // ──────────────────────────────────────────────────────────
        // 2. COSTOS E INVERSIÓN
        // ──────────────────────────────────────────────────────────
        $stmtCostos = $pdo->prepare("
            SELECT 
                COALESCE(SUM(costo_mano_obra), 0) AS mano_obra,
                COALESCE(SUM(costo_refacciones), 0) AS refacciones,
                COALESCE(SUM(costo_total), 0) AS total
            FROM servicios_mecanicos
            WHERE fecha_servicio BETWEEN :inicio AND :fin" . $cw . "
        ");
        $stmtCostos->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $costosData = $stmtCostos->fetch(PDO::FETCH_ASSOC);

        $costoManoObra = (float)($costosData['mano_obra'] ?? 0);
        $costoRefacciones = (float)($costosData['refacciones'] ?? 0);
        $costoTotalMantenimientos = (float)($costosData['total'] ?? 0);
        $costoPromedioPorUnidad = $kpis['total_unidades'] > 0 ? (float)round($costoTotalMantenimientos / $kpis['total_unidades'], 2) : 0.0;

        // Costos Mensuales del periodo
        $stmtCostosMensuales = $pdo->prepare("
            SELECT 
                DATE_FORMAT(fecha_servicio, '%Y-%m') AS mes,
                COALESCE(SUM(costo_mano_obra), 0) AS mano_obra,
                COALESCE(SUM(costo_refacciones), 0) AS refacciones,
                COALESCE(SUM(costo_total), 0) AS total
            FROM servicios_mecanicos
            WHERE fecha_servicio BETWEEN :inicio AND :fin" . $cw . "
            GROUP BY DATE_FORMAT(fecha_servicio, '%Y-%m')
            ORDER BY mes ASC
        ");
        $stmtCostosMensuales->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $costosMensuales = array_map(function($r) {
            return [
                'mes' => $r['mes'],
                'mano_obra' => (float)$r['mano_obra'],
                'refacciones' => (float)$r['refacciones'],
                'total' => (float)$r['total']
            ];
        }, $stmtCostosMensuales->fetchAll(PDO::FETCH_ASSOC));

        // Costos Anuales
        $stmtCostosAnuales = $pdo->query("
            SELECT 
                DATE_FORMAT(fecha_servicio, '%Y') AS anio,
                COALESCE(SUM(costo_mano_obra), 0) AS mano_obra,
                COALESCE(SUM(costo_refacciones), 0) AS refacciones,
                COALESCE(SUM(costo_total), 0) AS total
            FROM servicios_mecanicos
            WHERE 1=1" . $cw . "
            GROUP BY DATE_FORMAT(fecha_servicio, '%Y')
            ORDER BY anio DESC
        ");
        $costosAnuales = array_map(function($r) {
            return [
                'anio' => $r['anio'],
                'mano_obra' => (float)$r['mano_obra'],
                'refacciones' => (float)$r['refacciones'],
                'total' => (float)$r['total']
            ];
        }, $stmtCostosAnuales->fetchAll(PDO::FETCH_ASSOC));

        $costos = [
            'costo_mano_obra' => $costoManoObra,
            'costo_refacciones' => $costoRefacciones,
            'costo_total_mantenimientos' => $costoTotalMantenimientos,
            'costo_promedio_por_unidad' => $costoPromedioPorUnidad,
            'costos_mensuales' => $costosMensuales,
            'costos_anuales' => $costosAnuales
        ];

        // ──────────────────────────────────────────────────────────
        // 3. SERIE DE GRÁFICAS
        // ──────────────────────────────────────────────────────────
        // Preventivo vs Correctivo vs Predictivo
        $stmtTipos = $pdo->prepare("
            SELECT 
                COALESCE(tipo_mantenimiento, 'Sin clasificar') AS tipo_mantenimiento,
                COUNT(*) AS total,
                COALESCE(SUM(costo_total), 0) AS costo_total
            FROM servicios_mecanicos
            WHERE fecha_servicio BETWEEN :inicio AND :fin" . $cw . "
            GROUP BY tipo_mantenimiento
        ");
        $stmtTipos->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $preventivoVsCorrectivo = array_map(function($r) {
            return [
                'tipo_mantenimiento' => $r['tipo_mantenimiento'],
                'total' => (int)$r['total'],
                'costo_total' => (float)$r['costo_total']
            ];
        }, $stmtTipos->fetchAll(PDO::FETCH_ASSOC));

        // Entradas vs Salidas de Refacciones
        $stmtRefMov = $pdo->prepare("
            SELECT 
                DATE_FORMAT(fecha_movimiento, '%Y-%m') AS mes,
                SUM(CASE WHEN tipo_movimiento IN ('entrada', 'alta') THEN cantidad ELSE 0 END) AS entradas,
                SUM(CASE WHEN tipo_movimiento IN ('salida', 'uso_mantenimiento') THEN cantidad ELSE 0 END) AS salidas
            FROM movimientos_refacciones m
            WHERE fecha_movimiento BETWEEN :inicio AND :fin" . $movRefW . "
            GROUP BY DATE_FORMAT(fecha_movimiento, '%Y-%m')
            ORDER BY mes ASC
        ");
        $stmtRefMov->execute([':inicio' => $fInicioFull, ':fin' => $fFinFull]);
        $entradasVsSalidasRefacciones = array_map(function($r) {
            return [
                'mes' => $r['mes'],
                'entradas' => (int)$r['entradas'],
                'salidas' => (int)$r['salidas']
            ];
        }, $stmtRefMov->fetchAll(PDO::FETCH_ASSOC));

        // Distribución de Estados de Herramientas
        $stmtHerrEst = $pdo->query("
            SELECT estado AS estado_herramienta, COUNT(*) AS total
            FROM herramientas
            WHERE 1=1" . $cw . "
            GROUP BY estado
        ");
        $distribucionEstadosHerramientas = array_map(function($r) {
            return [
                'estado_herramienta' => $r['estado_herramienta'],
                'total' => (int)$r['total']
            ];
        }, $stmtHerrEst->fetchAll(PDO::FETCH_ASSOC));

        $graficas = [
            'costos_por_mes' => $costosMensuales,
            'mantenimiento_por_tipo' => $preventivoVsCorrectivo,
            'entradas_vs_salidas_refacciones' => $entradasVsSalidasRefacciones,
            'distribucion_estados_herramientas' => $distribucionEstadosHerramientas
        ];

        // ──────────────────────────────────────────────────────────
        // 4. RANKINGS (TOP 10)
        // ──────────────────────────────────────────────────────────
        // Top 10 unidades con mayor costo
        $stmtTopUnidades = $pdo->prepare("
            SELECT 
                u.id_unidad,
                u.nombre_unidad,
                u.numero_economico,
                u.placas,
                COUNT(s.id_servicio) AS total_servicios,
                COALESCE(SUM(s.costo_total), 0) AS costo_total
            FROM servicios_mecanicos s
            JOIN unidades u ON u.id_unidad = s.id_unidad
            WHERE s.fecha_servicio BETWEEN :inicio AND :fin" . $cws . "
            GROUP BY u.id_unidad, u.nombre_unidad, u.numero_economico, u.placas
            ORDER BY costo_total DESC
            LIMIT 10
        ");
        $stmtTopUnidades->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $topUnidadesCosto = array_map(function($r) {
            return [
                'id_unidad' => (int)$r['id_unidad'],
                'nombre_unidad' => $r['nombre_unidad'],
                'numero_economico' => $r['numero_economico'],
                'placas' => $r['placas'],
                'total_servicios' => (int)$r['total_servicios'],
                'costo_total' => (float)$r['costo_total']
            ];
        }, $stmtTopUnidades->fetchAll(PDO::FETCH_ASSOC));

        // Top 10 refacciones más utilizadas
        $stmtTopRefacciones = $pdo->prepare("
            SELECT 
                r.id_refaccion,
                r.nombre,
                r.numero_parte,
                COALESCE(c.nombre, 'Sin categoría') AS categoria,
                SUM(m.cantidad) AS total_consumido,
                COUNT(m.id_movimiento) AS total_movimientos
            FROM movimientos_refacciones m
            JOIN refacciones r ON r.id_refaccion = m.id_refaccion
            LEFT JOIN categorias_refacciones c ON c.id_categoria_refaccion = r.id_categoria_refaccion
            WHERE m.tipo_movimiento IN ('salida', 'uso_mantenimiento')
              AND m.fecha_movimiento BETWEEN :inicio AND :fin" . $movRefW . "
            GROUP BY r.id_refaccion, r.nombre, r.numero_parte, c.nombre
            ORDER BY total_consumido DESC
            LIMIT 10
        ");
        $stmtTopRefacciones->execute([':inicio' => $fInicioFull, ':fin' => $fFinFull]);
        $topRefaccionesUtilizadas = array_map(function($r) {
            return [
                'id_refaccion' => (int)$r['id_refaccion'],
                'nombre' => $r['nombre'],
                'numero_parte' => $r['numero_parte'],
                'categoria' => $r['categoria'],
                'total_consumido' => (int)$r['total_consumido'],
                'total_movimientos' => (int)$r['total_movimientos']
            ];
        }, $stmtTopRefacciones->fetchAll(PDO::FETCH_ASSOC));

        // Top 10 herramientas más utilizadas
        $stmtTopHerramientas = $pdo->prepare("
            SELECT 
                h.id_herramienta,
                h.nombre,
                h.medida AS codigo,
                h.marca,
                COUNT(p.id_prestamo) AS total_prestamos
            FROM prestamos_herramientas p
            JOIN herramientas h ON h.id_herramienta = p.id_herramienta
            WHERE p.fecha_prestamo BETWEEN :inicio AND :fin" . $cwp . "
            GROUP BY h.id_herramienta, h.nombre, h.medida, h.marca
            ORDER BY total_prestamos DESC
            LIMIT 10
        ");
        $stmtTopHerramientas->execute([':inicio' => $fInicioFull, ':fin' => $fFinFull]);
        $topHerramientasUtilizadas = array_map(function($r) {
            return [
                'id_herramienta' => (int)$r['id_herramienta'],
                'nombre' => $r['nombre'],
                'codigo' => $r['codigo'] ?? '',
                'marca' => $r['marca'] ?? '',
                'total_prestamos' => (int)$r['total_prestamos']
            ];
        }, $stmtTopHerramientas->fetchAll(PDO::FETCH_ASSOC));

        // Top empleados con más préstamos
        $stmtTopEmpleados = $pdo->prepare("
            SELECT 
                e.id_empleado,
                e.nombre AS nombre_empleado,
                e.puesto,
                COUNT(p.id_prestamo) AS total_prestamos
            FROM prestamos_herramientas p
            JOIN empleados e ON e.id_empleado = p.id_empleado
            WHERE p.fecha_prestamo BETWEEN :inicio AND :fin" . $cwe . "
            GROUP BY e.id_empleado, e.nombre, e.puesto
            ORDER BY total_prestamos DESC
            LIMIT 10
        ");
        $stmtTopEmpleados->execute([':inicio' => $fInicioFull, ':fin' => $fFinFull]);
        $topEmpleadosPrestamos = array_map(function($r) {
            return [
                'id_empleado' => (int)$r['id_empleado'],
                'nombre_empleado' => $r['nombre_empleado'],
                'puesto' => $r['puesto'],
                'total_prestamos' => (int)$r['total_prestamos']
            ];
        }, $stmtTopEmpleados->fetchAll(PDO::FETCH_ASSOC));

        // Top mecánicos con más mantenimientos
        $stmtTopMecanicos = $pdo->prepare("
            SELECT 
                u.id_usuario,
                u.nombre AS nombre_usuario,
                u.rol,
                COUNT(s.id_servicio) AS total_servicios,
                COALESCE(SUM(s.costo_total), 0) AS costo_total
            FROM servicios_mecanicos s
            JOIN usuarios u ON u.id_usuario = s.id_usuario
            WHERE s.fecha_servicio BETWEEN :inicio AND :fin" . $cws . "
            GROUP BY u.id_usuario, u.nombre, u.rol
            ORDER BY total_servicios DESC
            LIMIT 10
        ");
        $stmtTopMecanicos->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $topMecanicosMantenimientos = array_map(function($r) {
            return [
                'id_usuario' => (int)$r['id_usuario'],
                'nombre_usuario' => $r['nombre_usuario'],
                'rol' => $r['rol'],
                'total_servicios' => (int)$r['total_servicios'],
                'costo_total' => (float)$r['costo_total']
            ];
        }, $stmtTopMecanicos->fetchAll(PDO::FETCH_ASSOC));

        $rankings = [
            'top_unidades_mayor_costo' => $topUnidadesCosto,
            'top_refacciones_mas_utilizadas' => $topRefaccionesUtilizadas,
            'top_herramientas_mas_utilizadas' => $topHerramientasUtilizadas,
            'top_empleados_mas_prestamos' => $topEmpleadosPrestamos,
            'top_mecanicos_mas_mantenimientos' => $topMecanicosMantenimientos
        ];

        // ──────────────────────────────────────────────────────────
        // 5. ACTIVIDAD RECIENTE
        // ──────────────────────────────────────────────────────────
        // Últimos mantenimientos
        $stmtUltMants = $pdo->query("
            SELECT 
                s.id_servicio,
                s.id_unidad,
                u.nombre_unidad,
                u.numero_economico,
                s.tipo_mantenimiento,
                s.concepto,
                s.fecha_servicio,
                s.costo_total
            FROM servicios_mecanicos s
            JOIN unidades u ON u.id_unidad = s.id_unidad
            WHERE 1=1" . $cws . "
            ORDER BY s.fecha_servicio DESC, s.id_servicio DESC
            LIMIT 10
        ");
        $ultimosMantenimientos = array_map(function($r) {
            return [
                'id_servicio' => (int)$r['id_servicio'],
                'id_unidad' => (int)$r['id_unidad'],
                'nombre_unidad' => $r['nombre_unidad'],
                'numero_economico' => $r['numero_economico'],
                'tipo_mantenimiento' => $r['tipo_mantenimiento'],
                'concepto' => $r['concepto'],
                'fecha_servicio' => $r['fecha_servicio'],
                'costo_total' => (float)$r['costo_total']
            ];
        }, $stmtUltMants->fetchAll(PDO::FETCH_ASSOC));

        // Últimos préstamos
        $stmtUltPrestamos = $pdo->query("
            SELECT 
                p.id_prestamo,
                p.id_herramienta,
                h.nombre AS herramienta_nombre,
                h.medida AS herramienta_codigo,
                e.nombre AS empleado_nombre,
                p.fecha_prestamo,
                p.estado
            FROM prestamos_herramientas p
            JOIN herramientas h ON h.id_herramienta = p.id_herramienta
            LEFT JOIN empleados e ON e.id_empleado = p.id_empleado
            WHERE 1=1" . $cwp . "
            ORDER BY p.fecha_prestamo DESC, p.id_prestamo DESC
            LIMIT 10
        ");
        $ultimosPrestamos = array_map(function($r) {
            return [
                'id_prestamo' => (int)$r['id_prestamo'],
                'id_herramienta' => (int)$r['id_herramienta'],
                'herramienta_nombre' => $r['herramienta_nombre'],
                'herramienta_codigo' => $r['herramienta_codigo'] ?? '',
                'empleado_nombre' => $r['empleado_nombre'] ?? 'Sin asignar',
                'fecha_prestamo' => $r['fecha_prestamo'],
                'estado' => $r['estado']
            ];
        }, $stmtUltPrestamos->fetchAll(PDO::FETCH_ASSOC));

        // Últimas devoluciones
        $stmtUltDevoluciones = $pdo->query("
            SELECT 
                p.id_prestamo,
                p.id_herramienta,
                h.nombre AS herramienta_nombre,
                h.medida AS herramienta_codigo,
                e.nombre AS empleado_nombre,
                p.fecha_devolucion,
                p.estado
            FROM prestamos_herramientas p
            JOIN herramientas h ON h.id_herramienta = p.id_herramienta
            LEFT JOIN empleados e ON e.id_empleado = p.id_empleado
            WHERE p.fecha_devolucion IS NOT NULL" . $cwp . "
            ORDER BY p.fecha_devolucion DESC, p.id_prestamo DESC
            LIMIT 10
        ");
        $ultimasDevoluciones = array_map(function($r) {
            return [
                'id_prestamo' => (int)$r['id_prestamo'],
                'id_herramienta' => (int)$r['id_herramienta'],
                'herramienta_nombre' => $r['herramienta_nombre'],
                'herramienta_codigo' => $r['herramienta_codigo'] ?? '',
                'empleado_nombre' => $r['empleado_nombre'] ?? 'Sin asignar',
                'fecha_devolucion' => $r['fecha_devolucion'],
                'estado' => $r['estado']
            ];
        }, $stmtUltDevoluciones->fetchAll(PDO::FETCH_ASSOC));

        // Últimos 10 eventos de auditoría unificada (Trazabilidad)
        $trazabilidadRes = TrazabilidadService::getMovements('refacciones', ['limit' => 10, 'id_centro' => $idCentro]);
        $ultimosMovimientosTrazabilidad = $trazabilidadRes['items'] ?? [];

        $actividad = [
            'ultimos_movimientos_trazabilidad' => $ultimosMovimientosTrazabilidad,
            'ultimos_mantenimientos' => $ultimosMantenimientos,
            'ultimos_prestamos' => $ultimosPrestamos,
            'ultimas_devoluciones' => $ultimasDevoluciones
        ];

        // ──────────────────────────────────────────────────────────
        // ESTRUCTURA FINAL UNIFICADA
        // ──────────────────────────────────────────────────────────
        return [
            'periodo' => [
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => $fechaFin
            ],
            'kpis' => $kpis,
            'costos' => $costos,
            'graficas' => $graficas,
            'rankings' => $rankings,
            'actividad' => $actividad
        ];
    }
}

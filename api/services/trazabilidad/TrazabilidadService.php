<?php
require_once __DIR__ . '/../../config/database.php';

class TrazabilidadService {

    /**
     * Get standardized traceability movements for a given category.
     * 
     * @param string $category 'refacciones', 'unidades', 'mantenimientos', 'herramientas', 'empleados'
     * @param array $filters
     * @return array Standardized REST response structure
     */
    public static function getMovements($category, $filters = []) {
        $pdo = Database::getConnection();

        // 1. Common query params
        $isExport = !empty($filters['export']) || (isset($filters['limit']) && ($filters['limit'] === '0' || $filters['limit'] === 0 || $filters['limit'] === 'all'));
        $limit = $isExport ? 100000 : (isset($filters['limit']) ? (int)$filters['limit'] : 50);
        $offset = $isExport ? 0 : (isset($filters['offset']) ? (int)$filters['offset'] : 0);
        $orderBy = $filters['order_by'] ?? 'fecha_desc';
        $fechaInicio = isset($filters['fecha_inicio']) && $filters['fecha_inicio'] !== '' ? $filters['fecha_inicio'] : null;
        $fechaFin = isset($filters['fecha_fin']) && $filters['fecha_fin'] !== '' ? $filters['fecha_fin'] : null;
        $idUsuario = isset($filters['id_usuario']) && $filters['id_usuario'] !== '' ? (int)$filters['id_usuario'] : null;
        $tipoTrazabilidad = isset($filters['tipo_trazabilidad']) && $filters['tipo_trazabilidad'] !== '' ? $filters['tipo_trazabilidad'] : null;
        $tipoMovimiento = isset($filters['tipo_movimiento']) && $filters['tipo_movimiento'] !== '' ? trim($filters['tipo_movimiento']) : null;
        $search = isset($filters['q']) && $filters['q'] !== '' ? trim($filters['q']) : null;

        $conditions = [];
        $queryParams = [];

        // Apply common date range, user & movement type filters
        if ($fechaInicio !== null) {
            $conditions[] = "DATE(m.fecha_movimiento) >= :fecha_inicio";
            $queryParams[':fecha_inicio'] = $fechaInicio;
        }
        if ($fechaFin !== null) {
            $conditions[] = "DATE(m.fecha_movimiento) <= :fecha_fin";
            $queryParams[':fecha_fin'] = $fechaFin;
        }
        if ($idUsuario !== null) {
            $conditions[] = "m.id_usuario = :id_usuario";
            $queryParams[':id_usuario'] = $idUsuario;
        }
        if ($tipoMovimiento !== null) {
            $conditions[] = "m.tipo_movimiento = :tipo_movimiento";
            $queryParams[':tipo_movimiento'] = $tipoMovimiento;
        }
        if ($tipoTrazabilidad !== null) {
            $conditions[] = "m.tipo_trazabilidad = :tipo_trazabilidad";
            $queryParams[':tipo_trazabilidad'] = $tipoTrazabilidad;
        }

        // 2. Build Category specific query
        $sql = "";
        $countSql = "";
        $orderClause = "ORDER BY m.fecha_movimiento DESC, m.id_movimiento DESC";

        if ($category === 'refacciones') {
            $idRefaccion = isset($filters['id_refaccion']) && $filters['id_refaccion'] !== '' ? (int)$filters['id_refaccion'] : null;
            $idUnidad = isset($filters['id_unidad']) && $filters['id_unidad'] !== '' ? (int)$filters['id_unidad'] : null;
            $idServicio = isset($filters['id_servicio']) && $filters['id_servicio'] !== '' ? (int)$filters['id_servicio'] : null;
            $nombreRefaccion = isset($filters['nombre_refaccion']) && $filters['nombre_refaccion'] !== '' ? trim($filters['nombre_refaccion']) : null;
            $numeroParte = isset($filters['numero_parte']) && $filters['numero_parte'] !== '' ? trim($filters['numero_parte']) : null;

            if ($idRefaccion !== null) {
                $conditions[] = "m.id_refaccion = :id_refaccion";
                $queryParams[':id_refaccion'] = $idRefaccion;
            }
            if ($idUnidad !== null) {
                $conditions[] = "m.id_unidad = :id_unidad";
                $queryParams[':id_unidad'] = $idUnidad;
            }
            if ($idServicio !== null) {
                $conditions[] = "m.id_servicio = :id_servicio";
                $queryParams[':id_servicio'] = $idServicio;
            }
            if ($nombreRefaccion !== null) {
                $conditions[] = "(r.nombre LIKE :nombre_ref OR m.nombre_refaccion LIKE :nombre_ref)";
                $queryParams[':nombre_ref'] = "%$nombreRefaccion%";
            }
            if ($numeroParte !== null) {
                $conditions[] = "(r.numero_parte LIKE :num_parte OR m.numero_parte LIKE :num_parte)";
                $queryParams[':num_parte'] = "%$numeroParte%";
            }
            if (isset($filters['id_centro']) && (int)$filters['id_centro'] > 0) {
                $conditions[] = "m.id_centro = :id_centro";
                $queryParams[':id_centro'] = (int)$filters['id_centro'];
            }

            if ($search !== null) {
                $conditions[] = "(r.nombre LIKE :search1 
                    OR m.nombre_refaccion LIKE :search2
                    OR r.numero_parte LIKE :search3 
                    OR m.numero_parte LIKE :search4
                    OR m.motivo LIKE :search5 
                    OR m.observaciones LIKE :search6 
                    OR m.id_movimiento = :search_id
                    OR m.id_servicio = :search_id2
                    OR m.id_refaccion = :search_id3
                    OR m.id_unidad = :search_id4)";
                $queryParams[':search1'] = "%$search%";
                $queryParams[':search2'] = "%$search%";
                $queryParams[':search3'] = "%$search%";
                $queryParams[':search4'] = "%$search%";
                $queryParams[':search5'] = "%$search%";
                $queryParams[':search6'] = "%$search%";
                
                $searchIdVal = is_numeric($search) ? (int)$search : 0;
                $queryParams[':search_id'] = $searchIdVal;
                $queryParams[':search_id2'] = $searchIdVal;
                $queryParams[':search_id3'] = $searchIdVal;
                $queryParams[':search_id4'] = $searchIdVal;
            }

            switch ($orderBy) {
                case 'fecha_asc':
                    $orderClause = "ORDER BY m.fecha_movimiento ASC, m.id_movimiento ASC";
                    break;
                case 'qty_desc':
                    $orderClause = "ORDER BY m.cantidad DESC, m.id_movimiento DESC";
                    break;
                case 'qty_asc':
                    $orderClause = "ORDER BY m.cantidad ASC, m.id_movimiento ASC";
                    break;
            }

            $whereClause = count($conditions) > 0 ? "WHERE " . implode(" AND ", $conditions) : "";
            
            $countSql = "SELECT COUNT(*) FROM movimientos_refacciones m 
                         LEFT JOIN refacciones r ON r.id_refaccion = m.id_refaccion
                         $whereClause";

            $sql = "SELECT 
                        m.id_movimiento,
                        m.id_refaccion,
                        m.id_usuario,
                        m.fecha_movimiento,
                        m.tipo_movimiento,
                        m.cantidad,
                        m.stock_antes,
                        m.stock_despues,
                        m.tipo_trazabilidad,
                        m.origen,
                        m.motivo,
                        m.observaciones,
                        COALESCE(m.nombre_refaccion, r.nombre) AS nombre_refaccion,
                        COALESCE(m.numero_parte, r.numero_parte) AS numero_parte,
                        COALESCE(m.marca, r.marca) AS marca,
                        COALESCE(m.compatibilidad, r.numero_interno) AS compatibilidad,
                        COALESCE(m.ubicacion, r.ubicacion) AS ubicacion,
                        COALESCE(m.stock_minimo, r.stock_minimo) AS stock_minimo,
                        COALESCE(m.nombre_usuario, u.nombre) AS nombre_usuario,
                        COALESCE(m.rol_usuario, u.rol) AS rol_usuario,
                        COALESCE(m.nombre_unidad, uni.nombre_unidad) AS nombre_unidad,
                        COALESCE(m.numero_economico, uni.numero_economico) AS numero_economico,
                        COALESCE(m.placas, uni.placas) AS placas,
                        s.concepto AS concepto_servicio
                    FROM movimientos_refacciones m
                    LEFT JOIN refacciones r ON r.id_refaccion = m.id_refaccion
                    LEFT JOIN usuarios u ON u.id_usuario = m.id_usuario
                    LEFT JOIN unidades uni ON uni.id_unidad = m.id_unidad
                    LEFT JOIN servicios_mecanicos s ON s.id_servicio = m.id_servicio
                    $whereClause
                    $orderClause
                    LIMIT :limit OFFSET :offset";

        } elseif ($category === 'unidades') {
            $idUnidad = isset($filters['id_unidad']) && $filters['id_unidad'] !== '' ? (int)$filters['id_unidad'] : null;
            $idServicio = isset($filters['id_servicio']) && $filters['id_servicio'] !== '' ? (int)$filters['id_servicio'] : null;
            $nombreUnidad = isset($filters['nombre_unidad']) && $filters['nombre_unidad'] !== '' ? trim($filters['nombre_unidad']) : null;
            $numeroEconomico = isset($filters['numero_economico']) && $filters['numero_economico'] !== '' ? trim($filters['numero_economico']) : null;
            $placas = isset($filters['placas']) && $filters['placas'] !== '' ? trim($filters['placas']) : null;
            $idCentro = isset($filters['id_centro']) && $filters['id_centro'] !== '' ? (int)$filters['id_centro'] : null;

            if ($idUnidad !== null) {
                $conditions[] = "m.id_unidad = :id_unidad";
                $queryParams[':id_unidad'] = $idUnidad;
            }
            if ($idServicio !== null) {
                $conditions[] = "m.id_servicio = :id_servicio";
                $queryParams[':id_servicio'] = $idServicio;
            }
            if ($nombreUnidad !== null) {
                $conditions[] = "(u_cat.nombre_unidad LIKE :nombre_un OR m.nombre_unidad LIKE :nombre_un)";
                $queryParams[':nombre_un'] = "%$nombreUnidad%";
            }
            if ($numeroEconomico !== null) {
                $conditions[] = "(u_cat.numero_economico LIKE :num_eco OR m.numero_economico LIKE :num_eco)";
                $queryParams[':num_eco'] = "%$numeroEconomico%";
            }
            if ($placas !== null) {
                $conditions[] = "(u_cat.placas LIKE :num_placas OR m.placas LIKE :num_placas)";
                $queryParams[':num_placas'] = "%$placas%";
            }

            // Aislamiento por Centro Operativo: los movimientos de unidades se
            // filtran por el centro derivado de la sesión autenticada.
            if ($idCentro !== null && $idCentro > 0) {
                $conditions[] = "m.id_centro = :id_centro";
                $queryParams[':id_centro'] = $idCentro;
            }

            if ($search !== null) {
                $conditions[] = "(u_cat.nombre_unidad LIKE :search1 
                    OR m.nombre_unidad LIKE :search2
                    OR u_cat.numero_economico LIKE :search3 
                    OR m.numero_economico LIKE :search4
                    OR u_cat.placas LIKE :search5 
                    OR m.placas LIKE :search6
                    OR m.motivo LIKE :search7 
                    OR m.observaciones LIKE :search8 
                    OR m.id_movimiento = :search_id
                    OR m.id_unidad = :search_id2
                    OR m.id_servicio = :search_id3)";
                $queryParams[':search1'] = "%$search%";
                $queryParams[':search2'] = "%$search%";
                $queryParams[':search3'] = "%$search%";
                $queryParams[':search4'] = "%$search%";
                $queryParams[':search5'] = "%$search%";
                $queryParams[':search6'] = "%$search%";
                $queryParams[':search7'] = "%$search%";
                $queryParams[':search8'] = "%$search%";
                
                $searchIdVal = is_numeric($search) ? (int)$search : 0;
                $queryParams[':search_id'] = $searchIdVal;
                $queryParams[':search_id2'] = $searchIdVal;
                $queryParams[':search_id3'] = $searchIdVal;
            }

            if ($orderBy === 'fecha_asc') {
                $orderClause = "ORDER BY m.fecha_movimiento ASC, m.id_movimiento ASC";
            }

            $whereClause = count($conditions) > 0 ? "WHERE " . implode(" AND ", $conditions) : "";

            $countSql = "SELECT COUNT(*) FROM movimientos_unidades m 
                         LEFT JOIN unidades u_cat ON u_cat.id_unidad = m.id_unidad
                         $whereClause";

            $sql = "SELECT 
                        m.id_movimiento,
                        m.id_unidad,
                        m.id_usuario,
                        m.id_servicio,
                        m.fecha_movimiento,
                        m.tipo_movimiento,
                        m.tipo_trazabilidad,
                        m.motivo,
                        m.observaciones,
                        COALESCE(m.nombre_unidad, u_cat.nombre_unidad) AS nombre_unidad,
                        COALESCE(m.numero_economico, u_cat.numero_economico) AS numero_economico,
                        COALESCE(m.placas, u_cat.placas) AS placas,
                        COALESCE(m.modelo, u_cat.modelo) AS modelo,
                        COALESCE(m.marca, u_cat.marca) AS marca,
                        COALESCE(m.tipo_control, u_cat.tipo_control) AS tipo_control,
                        COALESCE(m.estado_unidad, u_cat.estado) AS estado_unidad,
                        COALESCE(m.horas_actuales, u_cat.horas_actuales) AS horas_actuales,
                        COALESCE(m.nombre_usuario, u.nombre) AS nombre_usuario,
                        COALESCE(m.rol_usuario, u.rol) AS rol_usuario
                    FROM movimientos_unidades m
                    LEFT JOIN unidades u_cat ON u_cat.id_unidad = m.id_unidad
                    LEFT JOIN usuarios u ON u.id_usuario = m.id_usuario
                    $whereClause
                    $orderClause
                    LIMIT :limit OFFSET :offset";

        } elseif ($category === 'mantenimientos') {
            $idMantenimiento = isset($filters['id_mantenimiento']) && $filters['id_mantenimiento'] !== '' ? (int)$filters['id_mantenimiento'] : null;
            $idUnidad = isset($filters['id_unidad']) && $filters['id_unidad'] !== '' ? (int)$filters['id_unidad'] : null;
            $nombreUnidad = isset($filters['nombre_unidad']) && $filters['nombre_unidad'] !== '' ? trim($filters['nombre_unidad']) : null;

            if ($idMantenimiento !== null) {
                $conditions[] = "m.id_mantenimiento = :id_mantenimiento";
                $queryParams[':id_mantenimiento'] = $idMantenimiento;
            }
            if ($idUnidad !== null) {
                $conditions[] = "m.id_unidad = :id_unidad";
                $queryParams[':id_unidad'] = $idUnidad;
            }
            if ($nombreUnidad !== null) {
                $conditions[] = "(u_cat.nombre_unidad LIKE :nombre_un OR m.nombre_unidad LIKE :nombre_un)";
                $queryParams[':nombre_un'] = "%$nombreUnidad%";
            }

            // Aislamiento por Centro Operativo: los movimientos de mantenimiento se
            // filtran por el centro derivado de la sesión autenticada.
            if (isset($filters['id_centro']) && (int)$filters['id_centro'] > 0) {
                $conditions[] = "m.id_centro = :id_centro";
                $queryParams[':id_centro'] = (int)$filters['id_centro'];
            }

            if ($search !== null) {
                $conditions[] = "(u_cat.nombre_unidad LIKE :search1 
                    OR m.nombre_unidad LIKE :search2
                    OR u_cat.numero_economico LIKE :search3 
                    OR m.numero_economico LIKE :search4
                    OR u_cat.placas LIKE :search5 
                    OR m.placas LIKE :search6
                    OR m.motivo LIKE :search7 
                    OR m.observaciones LIKE :search8 
                    OR m.concepto LIKE :search9
                    OR m.responsable LIKE :search10
                    OR m.id_mantenimiento = :search_id1
                    OR m.id_movimiento = :search_id2
                    OR m.id_unidad = :search_id3)";
                $queryParams[':search1'] = "%$search%";
                $queryParams[':search2'] = "%$search%";
                $queryParams[':search3'] = "%$search%";
                $queryParams[':search4'] = "%$search%";
                $queryParams[':search5'] = "%$search%";
                $queryParams[':search6'] = "%$search%";
                $queryParams[':search7'] = "%$search%";
                $queryParams[':search8'] = "%$search%";
                $queryParams[':search9'] = "%$search%";
                $queryParams[':search10'] = "%$search%";
                
                $searchIdVal = is_numeric($search) ? (int)$search : 0;
                $queryParams[':search_id1'] = $searchIdVal;
                $queryParams[':search_id2'] = $searchIdVal;
                $queryParams[':search_id3'] = $searchIdVal;
            }

            if ($orderBy === 'fecha_asc') {
                $orderClause = "ORDER BY m.fecha_movimiento ASC, m.id_movimiento ASC";
            }

            $whereClause = count($conditions) > 0 ? "WHERE " . implode(" AND ", $conditions) : "";

            $countSql = "SELECT COUNT(*) FROM movimientos_mantenimientos m 
                         LEFT JOIN unidades u_cat ON u_cat.id_unidad = m.id_unidad
                         $whereClause";

            $sql = "SELECT 
                        m.id_movimiento,
                        m.id_mantenimiento,
                        m.id_unidad,
                        m.id_usuario,
                        m.fecha_movimiento,
                        m.tipo_movimiento,
                        m.tipo_trazabilidad,
                        m.motivo,
                        m.observaciones,
                        COALESCE(m.nombre_unidad, u_cat.nombre_unidad) AS nombre_unidad,
                        COALESCE(m.numero_economico, u_cat.numero_economico) AS numero_economico,
                        COALESCE(m.placas, u_cat.placas) AS placas,
                        m.tipo_mantenimiento,
                        m.responsable,
                        m.costo_total,
                        m.concepto,
                        COALESCE(m.nombre_usuario, u.nombre) AS nombre_usuario,
                        COALESCE(m.rol_usuario, u.rol) AS rol_usuario
                    FROM movimientos_mantenimientos m
                    LEFT JOIN unidades u_cat ON u_cat.id_unidad = m.id_unidad
                    LEFT JOIN usuarios u ON u.id_usuario = m.id_usuario
                    $whereClause
                    $orderClause
                    LIMIT :limit OFFSET :offset";

        } elseif ($category === 'empleados') {
            $idEmpleado = isset($filters['id_empleado']) && $filters['id_empleado'] !== '' ? (int)$filters['id_empleado'] : null;
            $filterNombre = isset($filters['nombre_empleado']) && $filters['nombre_empleado'] !== '' ? trim($filters['nombre_empleado']) : null;
            $filterPuesto = isset($filters['puesto']) && $filters['puesto'] !== '' ? trim($filters['puesto']) : null;

            if ($idEmpleado !== null) {
                $conditions[] = "m.id_empleado = :id_empleado";
                $queryParams[':id_empleado'] = $idEmpleado;
            }
            if ($filterNombre !== null) {
                $conditions[] = "(e.nombre LIKE :filter_nombre OR m.nombre_empleado LIKE :filter_nombre)";
                $queryParams[':filter_nombre'] = "%$filterNombre%";
            }
            if (isset($filters['id_centro']) && (int)$filters['id_centro'] > 0) {
                $conditions[] = "m.id_centro = :id_centro";
                $queryParams[':id_centro'] = (int)$filters['id_centro'];
            }

            if ($search !== null) {
                $conditions[] = "(m.nombre_empleado LIKE :search1 
                    OR e.nombre LIKE :search2
                    OR m.puesto LIKE :search3 
                    OR e.puesto LIKE :search4
                    OR m.telefono LIKE :search5
                    OR m.motivo LIKE :search6 
                    OR m.observaciones LIKE :search7
                    OR m.nombre_herramienta LIKE :search8
                    OR m.id_empleado = :search_id1
                    OR m.id_movimiento = :search_id2)";
                $queryParams[':search1'] = "%$search%";
                $queryParams[':search2'] = "%$search%";
                $queryParams[':search3'] = "%$search%";
                $queryParams[':search4'] = "%$search%";
                $queryParams[':search5'] = "%$search%";
                $queryParams[':search6'] = "%$search%";
                $queryParams[':search7'] = "%$search%";
                $queryParams[':search8'] = "%$search%";
                
                $searchIdVal = is_numeric($search) ? (int)$search : 0;
                $queryParams[':search_id1'] = $searchIdVal;
                $queryParams[':search_id2'] = $searchIdVal;
            }

            if ($orderBy === 'fecha_asc') {
                $orderClause = "ORDER BY m.fecha_movimiento ASC, m.id_movimiento ASC";
            }

            $whereClause = count($conditions) > 0 ? "WHERE " . implode(" AND ", $conditions) : "";

            $countSql = "SELECT COUNT(*) FROM movimientos_empleados m LEFT JOIN empleados e ON e.id_empleado = m.id_empleado $whereClause";

            $sql = "SELECT 
                        m.id_movimiento,
                        m.id_empleado,
                        m.id_usuario,
                        m.id_herramienta,
                        m.id_unidad,
                        m.fecha_movimiento,
                        m.tipo_movimiento,
                        m.tipo_trazabilidad,
                        m.motivo,
                        m.observaciones,
                        COALESCE(m.nombre_empleado, e.nombre) AS nombre_empleado,
                        COALESCE(m.puesto, e.puesto) AS puesto,
                        COALESCE(m.telefono, e.telefono) AS telefono,
                        COALESCE(m.estado_empleado, e.estado) AS estado_empleado,
                        COALESCE(m.nombre_unidad, uni.nombre_unidad) AS nombre_unidad,
                        m.nombre_herramienta,
                        m.codigo_herramienta,
                        m.marca_herramienta,
                        COALESCE(m.nombre_usuario, u.nombre) AS nombre_usuario,
                        COALESCE(m.rol_usuario, u.rol) AS rol_usuario
                    FROM movimientos_empleados m
                    LEFT JOIN empleados e ON e.id_empleado = m.id_empleado
                    LEFT JOIN usuarios u ON u.id_usuario = m.id_usuario
                    LEFT JOIN unidades uni ON uni.id_unidad = m.id_unidad
                    $whereClause
                    $orderClause
                    LIMIT :limit OFFSET :offset";
        } elseif ($category === 'herramientas') {
            $idHerramienta = isset($filters['id_herramienta']) && $filters['id_herramienta'] !== '' ? (int)$filters['id_herramienta'] : null;
            $idEmpleado = isset($filters['id_empleado']) && $filters['id_empleado'] !== '' ? (int)$filters['id_empleado'] : null;
            $filterNombre = isset($filters['nombre_herramienta']) && $filters['nombre_herramienta'] !== '' ? trim($filters['nombre_herramienta']) : null;
            $filterCodigo = isset($filters['codigo_herramienta']) && $filters['codigo_herramienta'] !== '' ? trim($filters['codigo_herramienta']) : null;
            $filterMarca = isset($filters['marca']) && $filters['marca'] !== '' ? trim($filters['marca']) : null;
            $filterEstado = isset($filters['estado_herramienta']) && $filters['estado_herramienta'] !== '' ? trim($filters['estado_herramienta']) : null;

            if ($idHerramienta !== null) {
                $conditions[] = "m.id_herramienta = :id_herramienta";
                $queryParams[':id_herramienta'] = $idHerramienta;
            }
            if ($idEmpleado !== null) {
                $conditions[] = "m.id_empleado = :id_empleado";
                $queryParams[':id_empleado'] = $idEmpleado;
            }
            if ($category === 'empleados' && $idEmpleado === null) {
                $conditions[] = "m.id_empleado IS NOT NULL";
            }
            if ($filterNombre !== null) {
                $conditions[] = "m.nombre_herramienta LIKE :filter_nombre";
                $queryParams[':filter_nombre'] = "%$filterNombre%";
            }
            if ($filterCodigo !== null) {
                $conditions[] = "m.codigo_herramienta LIKE :filter_codigo";
                $queryParams[':filter_codigo'] = "%$filterCodigo%";
            }
            if ($filterMarca !== null) {
                $conditions[] = "m.marca LIKE :filter_marca";
                $queryParams[':filter_marca'] = "%$filterMarca%";
            }
            if ($filterEstado !== null) {
                $conditions[] = "m.estado_herramienta = :filter_estado";
                $queryParams[':filter_estado'] = $filterEstado;
            }
            if (isset($filters['id_centro']) && (int)$filters['id_centro'] > 0) {
                $conditions[] = "m.id_centro = :id_centro";
                $queryParams[':id_centro'] = (int)$filters['id_centro'];
            }

            if ($search !== null) {
                $conditions[] = "(m.nombre_herramienta LIKE :search1 
                    OR m.codigo_herramienta LIKE :search2
                    OR m.marca LIKE :search3 
                    OR m.medida LIKE :search4
                    OR m.estado_herramienta LIKE :search5 
                    OR m.ubicacion LIKE :search6
                    OR m.empleado_assigned LIKE :search7
                    OR m.motivo LIKE :search8 
                    OR m.observaciones LIKE :search9
                    OR m.id_herramienta = :search_id1
                    OR m.id_movimiento = :search_id2
                    OR m.id_empleado = :search_id3
                    OR m.id_unidad = :search_id4)";
                $queryParams[':search1'] = "%$search%";
                $queryParams[':search2'] = "%$search%";
                $queryParams[':search3'] = "%$search%";
                $queryParams[':search4'] = "%$search%";
                $queryParams[':search5'] = "%$search%";
                $queryParams[':search6'] = "%$search%";
                $queryParams[':search7'] = "%$search%";
                $queryParams[':search8'] = "%$search%";
                $queryParams[':search9'] = "%$search%";
                
                $searchIdVal = is_numeric($search) ? (int)$search : 0;
                $queryParams[':search_id1'] = $searchIdVal;
                $queryParams[':search_id2'] = $searchIdVal;
                $queryParams[':search_id3'] = $searchIdVal;
                $queryParams[':search_id4'] = $searchIdVal;
            }

            if ($orderBy === 'fecha_asc') {
                $orderClause = "ORDER BY m.fecha_movimiento ASC, m.id_movimiento ASC";
            }

            $whereClause = count($conditions) > 0 ? "WHERE " . implode(" AND ", $conditions) : "";

            $countSql = "SELECT COUNT(*) FROM movimientos_herramientas m $whereClause";

            $sql = "SELECT 
                        m.id_movimiento,
                        m.id_herramienta,
                        m.id_usuario,
                        m.id_empleado,
                        m.id_unidad,
                        m.fecha_movimiento,
                        m.tipo_movimiento,
                        m.tipo_trazabilidad,
                        m.motivo,
                        m.observaciones,
                        m.nombre_herramienta,
                        m.codigo_herramienta,
                        m.marca,
                        m.medida,
                        m.estado_herramienta,
                        m.ubicacion,
                        m.empleado_assigned,
                        m.costo,
                        COALESCE(m.nombre_usuario, u.nombre) AS nombre_usuario,
                        COALESCE(m.rol_usuario, u.rol) AS rol_usuario,
                        uni.nombre_unidad AS nombre_unidad_dinamica
                    FROM movimientos_herramientas m
                    LEFT JOIN usuarios u ON u.id_usuario = m.id_usuario
                    LEFT JOIN unidades uni ON uni.id_unidad = m.id_unidad
                    $whereClause
                    $orderClause
                    LIMIT :limit OFFSET :offset";
        } else {
            throw new InvalidArgumentException("Invalid category: $category");
        }

        // 3. Execute Count
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($queryParams);
        $total = (int)$countStmt->fetchColumn();

        // 4. Execute List
        $stmt = $pdo->prepare($sql);
        foreach ($queryParams as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 5. Post-Process & Standardize Format
        $items = [];
        $formattedRowsLegacy = [];

        foreach ($rows as $row) {
            $timestamp = strtotime($row['fecha_movimiento']);
            $row['fecha'] = date('Y-m-d', $timestamp);
            $row['hora'] = date('H:i:s', $timestamp);

            if ($category === 'refacciones') {
                $tt = $row['tipo_trazabilidad'];
                if (in_array($tt, ['ALTA_INICIAL', 'ALTA_REFACCION'])) {
                    $row['tipo_trazabilidad'] = 'ALTA_REFACCION';
                } elseif (in_array($tt, ['EDICION_REFACCION'])) {
                    $row['tipo_trazabilidad'] = 'EDICION_REFACCION';
                } elseif (in_array($tt, ['ELIMINACION_REFACCION'])) {
                    $row['tipo_trazabilidad'] = 'ELIMINACION_REFACCION';
                } elseif (in_array($tt, ['ENTRADA', 'AJUSTE_POSITIVO', 'CORRECCION_ADMINISTRATIVA', 'ENTRADA_STOCK'])) {
                    $row['tipo_trazabilidad'] = 'ENTRADA_STOCK';
                } elseif (in_array($tt, ['SALIDA', 'AJUSTE_NEGATIVO', 'SALIDA_STOCK'])) {
                    $row['tipo_trazabilidad'] = 'SALIDA_STOCK';
                } elseif (in_array($tt, ['MANTENIMIENTO', 'USO_EN_MANTENIMIENTO'])) {
                    $row['tipo_trazabilidad'] = 'USO_EN_MANTENIMIENTO';
                } elseif (in_array($tt, ['DEVOLUCION', 'EDICION_MANTENIMIENTO', 'ELIMINACION_MANTENIMIENTO', 'DEVOLUCION_MANTENIMIENTO'])) {
                    $row['tipo_trazabilidad'] = 'DEVOLUCION_MANTENIMIENTO';
                }
            }

            $entityId = null;
            $entityName = '';
            $details = [];

            if ($category === 'refacciones') {
                $entityId = $row['id_refaccion'];
                $entityName = $row['nombre_refaccion'];
                $details = [
                    'cantidad' => (float)$row['cantidad'],
                    'stock_antes' => (float)$row['stock_antes'],
                    'stock_despues' => (float)$row['stock_despues'],
                    'numero_parte' => $row['numero_parte'],
                    'marca' => $row['marca'],
                    'compatibilidad' => $row['compatibilidad'],
                    'ubicacion' => $row['ubicacion'],
                    'stock_minimo' => $row['stock_minimo'],
                    'unidad_asociada' => [
                        'nombre_unidad' => $row['nombre_unidad'],
                        'numero_economico' => $row['numero_economico'],
                        'placas' => $row['placas']
                    ],
                    'concepto_servicio' => $row['concepto_servicio']
                ];
            } elseif ($category === 'unidades') {
                $entityId = $row['id_unidad'];
                $entityName = $row['nombre_unidad'];

                $refAsociada = null;
                if (in_array($row['tipo_trazabilidad'], ['COMPATIBILIDAD_REFACCION_AGREGADA', 'COMPATIBILIDAD_REFACCION_ELIMINADA'])) {
                    $refNombre = null;
                    $refNumParte = null;
                    $refCat = null;
                    $refId = null;

                    if (preg_match('/Refacción:\s*(.+)/i', $row['observaciones'] ?? '', $m)) {
                        $refNombre = trim(strtok($m[1], "\n"));
                    }
                    if (preg_match('/Número de parte:\s*(.+)/i', $row['observaciones'] ?? '', $m)) {
                        $refNumParte = trim(strtok($m[1], "\n"));
                    }
                    if (preg_match('/Categoría:\s*(.+)/i', $row['observaciones'] ?? '', $m)) {
                        $refCat = trim(strtok($m[1], "\n"));
                    }
                    if (preg_match('/ID Refacción:\s*(\d+)/i', $row['observaciones'] ?? '', $m)) {
                        $refId = (int)$m[1];
                    }

                    $refAsociada = [
                        'id_refaccion' => $refId,
                        'nombre' => $refNombre,
                        'numero_parte' => $refNumParte,
                        'categoria' => $refCat
                    ];
                }

                $details = [
                    'numero_economico' => $row['numero_economico'],
                    'placas' => $row['placas'],
                    'modelo' => $row['modelo'],
                    'marca' => $row['marca'],
                    'tipo_control' => $row['tipo_control'],
                    'estado_unidad' => $row['estado_unidad'],
                    'horas_actuales' => $row['horas_actuales'] !== null ? (float)$row['horas_actuales'] : null,
                    'refaccion_asociada' => $refAsociada
                ];
            } elseif ($category === 'mantenimientos') {
                $entityId = $row['id_mantenimiento'];
                $entityName = $row['concepto'];
                $details = [
                    'concepto' => $row['concepto'],
                    'tipo_mantenimiento' => $row['tipo_mantenimiento'],
                    'responsable' => $row['responsable'],
                    'costo_total' => $row['costo_total'] !== null ? (float)$row['costo_total'] : null,
                    'unidad_asociada' => [
                        'id_unidad' => $row['id_unidad'],
                        'nombre_unidad' => $row['nombre_unidad'],
                        'numero_economico' => $row['numero_economico'],
                        'placas' => $row['placas']
                    ]
                ];
            } elseif ($category === 'empleados') {
                $entityId = $row['id_empleado'];
                $entityName = $row['nombre_empleado'];
                $details = [
                    'nombre_empleado' => $row['nombre_empleado'],
                    'puesto' => $row['puesto'],
                    'telefono' => $row['telefono'],
                    'estado_empleado' => $row['estado_empleado'],
                    'nombre_unidad' => $row['nombre_unidad'],
                    'herramienta_asociada' => [
                        'id_herramienta' => $row['id_herramienta'],
                        'nombre' => $row['nombre_herramienta'],
                        'codigo' => $row['codigo_herramienta'],
                        'marca' => $row['marca_herramienta']
                    ]
                ];
            } elseif ($category === 'herramientas') {
                $entityId = $row['id_herramienta'];
                $entityName = $row['nombre_herramienta'];
                $details = [
                    'codigo_herramienta' => $row['codigo_herramienta'],
                    'marca' => $row['marca'],
                    'medida' => $row['medida'],
                    'estado_herramienta' => $row['estado_herramienta'],
                    'ubicacion' => $row['ubicacion'],
                    'empleado_assigned' => $row['empleado_assigned'],
                    'costo' => $row['costo'] !== null ? (float)$row['costo'] : null,
                    'id_empleado' => $row['id_empleado'],
                    'unidad_asociada' => [
                        'id_unidad' => $row['id_unidad'],
                        'nombre_unidad' => $row['nombre_unidad_dinamica']
                    ]
                ];
            }

            $badgeInfo = self::getBadgeInfo($row['tipo_trazabilidad'], $row['tipo_movimiento']);
            $usuarioNombre = $row['nombre_usuario'] ?? 'Sistema';
            $usuarioRol = $row['rol_usuario'] ?? 'sistema';

            $items[] = [
                'id_movimiento' => (int)$row['id_movimiento'],
                'id_entidad' => $entityId !== null ? (int)$entityId : null,
                'nombre_entidad' => $entityName,
                'tipo_movimiento' => $row['tipo_movimiento'],
                'tipo_trazabilidad' => $row['tipo_trazabilidad'],
                'fecha' => $row['fecha'],
                'hora' => $row['hora'],
                'fecha_movimiento' => $row['fecha_movimiento'],
                'motivo' => $row['motivo'],
                'observaciones' => $row['observaciones'],
                'badge' => $badgeInfo['badge'],
                'color' => $badgeInfo['color'],
                'icono' => $badgeInfo['icono'],
                'descripcion' => !empty($row['motivo']) ? $row['motivo'] : ($badgeInfo['badge'] . ($entityName ? " en $entityName" : '')),
                'usuario' => [
                    'id_usuario' => $row['id_usuario'] !== null ? (int)$row['id_usuario'] : null,
                    'nombre' => $usuarioNombre,
                    'rol' => $usuarioRol
                ],
                'detalles' => $details
            ];

            $formattedRowsLegacy[] = $row;
        }

        $page = ($limit > 0) ? floor($offset / $limit) + 1 : 1;
        $pages = ($limit > 0) ? max(1, (int)ceil($total / $limit)) : 1;

        return [
            'metadata' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'page' => (int)$page,
                'pages' => (int)$pages,
                'category' => $category
            ],
            'items' => $items,
            
            // Legacy wrapper keys for backend compatibility
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'movimientos' => $formattedRowsLegacy
        ];
    }

    /**
     * Helper to map audit types to Flutter/UI badges, hex colors, and icon identifiers.
     */
    public static function getBadgeInfo($tipoTrazabilidad, $tipoMovimiento) {
        $type = strtoupper($tipoTrazabilidad ?: $tipoMovimiento);
        
        $badges = [
            // Refacciones
            'ALTA_REFACCION' => ['badge' => 'Alta de Refacción', 'color' => '#10B981', 'icono' => 'box-arrow-in-down'],
            'EDICION_REFACCION' => ['badge' => 'Edición de Refacción', 'color' => '#8B5CF6', 'icono' => 'pencil-square'],
            'ELIMINACION_REFACCION' => ['badge' => 'Eliminación de Refacción', 'color' => '#EF4444', 'icono' => 'trash'],
            'ENTRADA_STOCK' => ['badge' => 'Entrada de Stock', 'color' => '#10B981', 'icono' => 'arrow-down-left'],
            'SALIDA_STOCK' => ['badge' => 'Salida de Stock', 'color' => '#EF4444', 'icono' => 'arrow-up-right'],
            'USO_EN_MANTENIMIENTO' => ['badge' => 'Uso en Mantenimiento', 'color' => '#F59E0B', 'icono' => 'wrench'],
            'DEVOLUCION_MANTENIMIENTO' => ['badge' => 'Devolución de Stock', 'color' => '#06B6D4', 'icono' => 'arrow-counterclockwise'],
            
            // Unidades
            'ALTA_UNIDAD' => ['badge' => 'Alta de Unidad', 'color' => '#10B981', 'icono' => 'truck'],
            'EDICION_UNIDAD' => ['badge' => 'Edición de Unidad', 'color' => '#8B5CF6', 'icono' => 'pencil-square'],
            'ELIMINACION_UNIDAD' => ['badge' => 'Eliminación de Unidad', 'color' => '#EF4444', 'icono' => 'trash'],
            'CAMBIO_ESTADO_UNIDAD' => ['badge' => 'Cambio de Estado', 'color' => '#3B82F6', 'icono' => 'toggle-on'],
            'CAMBIO_INTERVALO_MANTENIMIENTO' => ['badge' => 'Cambio de Horómetro', 'color' => '#6366F1', 'icono' => 'speedometer'],
            'CAMBIO_TIPO_INTERVALO' => ['badge' => 'Cambio de Kilometraje', 'color' => '#6366F1', 'icono' => 'speedometer2'],
            'ASIGNACION_EMPLEADO' => ['badge' => 'Asignación de Operador', 'color' => '#3B82F6', 'icono' => 'person-check-fill'],
            'DESASIGNACION_EMPLEADO' => ['badge' => 'Desvinculación Operador', 'color' => '#F59E0B', 'icono' => 'person-dash-fill'],
            'COMPATIBILIDAD_REFACCION_AGREGADA' => ['badge' => 'Compatibilidad Asignada', 'color' => '#10B981', 'icono' => 'link-45deg'],
            'COMPATIBILIDAD_REFACCION_ELIMINADA' => ['badge' => 'Compatibilidad Eliminada', 'color' => '#EF4444', 'icono' => 'scissors'],
            'COMPATIBILIDAD_UNIDAD_AGREGADA' => ['badge' => 'Unidad Vinculada', 'color' => '#10B981', 'icono' => 'link-45deg'],
            'COMPATIBILIDAD_UNIDAD_ELIMINADA' => ['badge' => 'Unidad Desvinculada', 'color' => '#EF4444', 'icono' => 'scissors'],
            'SERVICIO_MECANICO_REGISTRADO' => ['badge' => 'Servicio Registrado', 'color' => '#10B981', 'icono' => 'tools'],
            'INCIDENCIA_REPORTADA' => ['badge' => 'Incidencia Reportada', 'color' => '#EF4444', 'icono' => 'exclamation-triangle-fill'],
            
            // Mantenimientos
            'ALTA_MANTENIMIENTO' => ['badge' => 'Registro Mantenimiento', 'color' => '#10B981', 'icono' => 'journal-plus'],
            'EDICION_MANTENIMIENTO' => ['badge' => 'Edición Mantenimiento', 'color' => '#8B5CF6', 'icono' => 'pencil-square'],
            'ELIMINACION_MANTENIMIENTO' => ['badge' => 'Eliminación Mantenimiento', 'color' => '#EF4444', 'icono' => 'journal-x'],
            'REFACCIONES_AGREGADAS' => ['badge' => 'Refacciones Agregadas', 'color' => '#10B981', 'icono' => 'plus-circle-fill'],
            'REFACCIONES_MODIFICADAS' => ['badge' => 'Refacciones Modificadas', 'color' => '#8B5CF6', 'icono' => 'pencil-fill'],
            'REFACCIONES_ELIMINADAS' => ['badge' => 'Refacciones Eliminadas', 'color' => '#EF4444', 'icono' => 'dash-circle-fill'],
            
            // Herramientas
            'ALTA_HERRAMIENTA' => ['badge' => 'Alta de Herramienta', 'color' => '#10B981', 'icono' => 'hammer'],
            'EDICION_HERRAMIENTA' => ['badge' => 'Edición de Herramienta', 'color' => '#8B5CF6', 'icono' => 'pencil-square'],
            'ELIMINACION_HERRAMIENTA' => ['badge' => 'Baja de Herramienta', 'color' => '#EF4444', 'icono' => 'trash'],
            'PRESTAMO_HERRAMIENTA' => ['badge' => 'Préstamo de Herramienta', 'color' => '#F59E0B', 'icono' => 'box-arrow-up-right'],
            'DEVOLUCION_HERRAMIENTA' => ['badge' => 'Devolución de Herramienta', 'color' => '#06B6D4', 'icono' => 'arrow-counterclockwise'],
            'ASIGNACION_HERRAMIENTA' => ['badge' => 'Asignación Fija', 'color' => '#3B82F6', 'icono' => 'person-check-fill'],
            'DESASIGNACION_HERRAMIENTA' => ['badge' => 'Desasignación / Liberación', 'color' => '#6B7280', 'icono' => 'person-dash-fill'],
            'HERRAMIENTA_DANADA' => ['badge' => 'Herramienta Dañada', 'color' => '#EF4444', 'icono' => 'exclamation-octagon-fill'],
            'HERRAMIENTA_EXTRAVIADA' => ['badge' => 'Herramienta Extraviada', 'color' => '#F97316', 'icono' => 'search'],
            'HERRAMIENTA_REPARADA' => ['badge' => 'Recuperación / Reparada', 'color' => '#10B981', 'icono' => 'check-circle-fill'],
            'REPARACION_HERRAMIENTA' => ['badge' => 'Reparación de Herramienta', 'color' => '#10B981', 'icono' => 'wrench'],
            'RECUPERACION_HERRAMIENTA' => ['badge' => 'Recuperación de Herramienta', 'color' => '#10B981', 'icono' => 'check-circle-fill'],
            'REPOSICION_HERRAMIENTA' => ['badge' => 'Reposición de Herramienta', 'color' => '#10B981', 'icono' => 'cart-plus'],
            'CAMBIO_ESTADO_HERRAMIENTA' => ['badge' => 'Cambio de Estado', 'color' => '#3B82F6', 'icono' => 'arrow-repeat'],
            
            // Empleados
            'ALTA_EMPLEADO' => ['badge' => 'Alta de Empleado', 'color' => '#10B981', 'icono' => 'person-plus-fill'],
            'EDICION_EMPLEADO' => ['badge' => 'Edición de Expediente', 'color' => '#8B5CF6', 'icono' => 'pencil-square'],
            'BAJA_EMPLEADO' => ['badge' => 'Baja de Empleado', 'color' => '#EF4444', 'icono' => 'person-x-fill']
        ];
        
        return $badges[$type] ?? [
            'badge' => str_replace('_', ' ', ucwords(strtolower($type))),
            'color' => '#6B7280',
            'icono' => 'tag-fill'
        ];
    }

    /**
     * Get pre-computed stats and charts for the operational dashboard.
     * 
     * @param string $fechaInicio
     * @param string $fechaFin
     * @param bool $esMecanico
     * @return array Pre-calculated JSON structure
     */
    public static function getStats($fechaInicio, $fechaFin, $esMecanico = false, $idCentro = null) {
        $pdo = Database::getConnection();

        // Cláusulas de aislamiento por Centro Operativo (valor entero, sin inyección).
        $cw   = $idCentro ? " AND id_centro = " . (int)$idCentro : "";
        $cws  = $idCentro ? " AND s.id_centro = " . (int)$idCentro : "";
        $cwa  = $idCentro ? " AND a.id_centro = " . (int)$idCentro : "";
        $cwp  = $idCentro ? " AND ph.id_centro = " . (int)$idCentro : "";
        $cwrR = $idCentro ? " AND r.id_centro = " . (int)$idCentro : "";
        $movRefNaked = $idCentro ? " AND id_refaccion IN (SELECT id_refaccion FROM refacciones WHERE id_centro = " . (int)$idCentro . ")" : "";

        $stats = [
            'kpis' => [
                'mantenimientos' => 0,
                'costo_total' => 0,
                'herramientas_prestadas' => 0,
                'herramientas_danadas' => 0,
                'stock_bajo' => 0,
                'unidades_activas' => 0,
                'unidades_inactivas' => 0
            ],
            'graficas' => [
                'mantenimientos_tipo' => [],
                'costos_mantenimiento' => [
                    'mano_obra' => 0,
                    'refacciones' => 0,
                    'total' => 0
                ],
                'herramientas_estado' => [],
                'movimiento_refacciones' => []
            ]
        ];

        // 1. Mantenimientos Totales y Costos (en el rango de fechas)
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_mantenimientos,
                SUM(costo_mano_obra) as costo_mano_obra,
                SUM(costo_refacciones) as costo_refacciones
            FROM servicios_mecanicos 
            WHERE fecha_servicio BETWEEN :inicio AND :fin$cw
        ");
        $stmt->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
        $mantenimientosData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $stats['kpis']['mantenimientos'] = (int) ($mantenimientosData['total_mantenimientos'] ?? 0);
        $costoManoObra = (float) ($mantenimientosData['costo_mano_obra'] ?? 0);
        $costoRefacciones = (float) ($mantenimientosData['costo_refacciones'] ?? 0);
        $costoTotal = $costoManoObra + $costoRefacciones;
        $stats['kpis']['costo_total'] = $costoTotal;

        $stats['graficas']['costos_mantenimiento']['mano_obra'] = $costoManoObra;
        $stats['graficas']['costos_mantenimiento']['refacciones'] = $costoRefacciones;
        $stats['graficas']['costos_mantenimiento']['total'] = $costoTotal;

        // 2. Herramientas Dañadas/Extraviadas y gráfica de estados (desde tabla herramientas)
        if (!$esMecanico) {
            $stmt = $pdo->query("
                SELECT estado, COUNT(*) as total 
                FROM herramientas 
                WHERE 1=1$cw
                GROUP BY estado
            ");
            $herramientasEstados = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($herramientasEstados as $row) {
                $estado = strtolower($row['estado']);
                $total = (int)$row['total'];
                
                $stats['graficas']['herramientas_estado'][] = [
                    'estado' => $estado,
                    'estado_herramienta' => $estado,
                    'total' => $total
                ];

                if ($estado === 'danada' || $estado === 'extraviada') {
                    $stats['kpis']['herramientas_danadas'] += $total;
                }
            }
        }

        // 3. Unidades Activas vs Inactivas (Global actual)
        $stmt = $pdo->query("SELECT estado, COUNT(*) as total FROM unidades WHERE 1=1$cw GROUP BY estado");
        $unidadesEstados = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($unidadesEstados as $row) {
            $estado = strtolower($row['estado']);
            $total = (int)$row['total'];
            if ($estado === 'activa') {
                $stats['kpis']['unidades_activas'] += $total;
            } else {
                $stats['kpis']['unidades_inactivas'] += $total;
            }
        }

        // 4. Gráficas adicionales (Tipos de mantenimiento y flujo de refacciones)
        if (!$esMecanico) {
            $stmt = $pdo->prepare("
                SELECT tipo_mantenimiento, COUNT(*) as total 
                FROM servicios_mecanicos 
                WHERE fecha_servicio BETWEEN :inicio AND :fin$cw
                GROUP BY tipo_mantenimiento
            ");
            $stmt->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
            $stats['graficas']['mantenimientos_tipo'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("
                SELECT DATE(fecha_movimiento) as fecha, tipo_movimiento, COUNT(*) as eventos, SUM(cantidad) as cantidad_total
                FROM movimientos_refacciones 
                WHERE DATE(fecha_movimiento) BETWEEN :inicio AND :fin$movRefNaked
                GROUP BY DATE(fecha_movimiento), tipo_movimiento
                ORDER BY fecha ASC
            ");
            $stmt->execute([':inicio' => $fechaInicio, ':fin' => $fechaFin]);
            $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            $movimientosChart = [];
            foreach ($movimientos as $row) {
                $fecha = $row['fecha'];
                if (!isset($movimientosChart[$fecha])) {
                    $movimientosChart[$fecha] = ['entradas' => 0, 'salidas' => 0];
                }
                $tipo = strtolower($row['tipo_movimiento']);
                if ($tipo === 'entrada' || $tipo === 'salida') {
                    $key = $tipo . 's';
                    $movimientosChart[$fecha][$key] += (int)$row['cantidad_total'];
                }
            }
            ksort($movimientosChart);
            foreach ($movimientosChart as $fecha => $datos) {
                $stats['graficas']['movimiento_refacciones'][] = [
                    'fecha' => $fecha,
                    'entradas' => $datos['entradas'],
                    'salidas' => $datos['salidas']
                ];
            }
        }

        // 5. Global Counts
        $stmt = $pdo->query("
            SELECT 
                (SELECT COUNT(*) FROM prestamos_herramientas WHERE estado = 'prestada'$cw) as herramientas_prestadas,
                (SELECT COUNT(*) FROM refacciones WHERE stock_actual <= stock_minimo$cw) as stock_bajo,
                (SELECT COUNT(*) FROM unidades WHERE 1=1$cw) as total_unidades,
                (SELECT COUNT(*) FROM empleados WHERE estado = 'activo'$cw) as total_empleados
        ");
        $globalCounts = $stmt->fetch(PDO::FETCH_ASSOC);

        $stats['kpis']['herramientas_prestadas'] = (int) $globalCounts['herramientas_prestadas'];
        $stats['kpis']['stock_bajo'] = (int) $globalCounts['stock_bajo'];
        $stats['kpis']['unidades'] = (int) $globalCounts['total_unidades'];
        $stats['kpis']['empleados'] = (int) $globalCounts['total_empleados'];
        $stats['total_unidades'] = (int) $globalCounts['total_unidades'];
        $stats['total_empleados'] = (int) $globalCounts['total_empleados'];

        // 6. Pre-Calculated Detailed Lists for Mobile/REST Client
        $stats['refacciones_bajo_stock'] = $pdo->query("
            SELECT id_refaccion, nombre, stock_actual AS stock, stock_minimo, 'PZA' AS unidad
            FROM refacciones
            WHERE stock_actual <= stock_minimo AND estado = 'activa'$cw
            ORDER BY stock_actual ASC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stats['herramientas_prestadas'] = $pdo->query("
            SELECT ph.id_prestamo, h.nombre AS herramienta, h.nombre AS nombre_herramienta,
                   '-' AS codigo, ph.fecha_prestamo, ph.estado
            FROM prestamos_herramientas ph
            INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
            WHERE ph.estado = 'prestada'$cwp
            ORDER BY ph.fecha_prestamo DESC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stats['herramientas_vencidas'] = $pdo->query("
            SELECT ph.id_prestamo, h.nombre AS herramienta, h.nombre AS nombre_herramienta,
                   e.nombre AS empleado, ph.fecha_prestamo,
                   DATE_ADD(ph.fecha_prestamo, INTERVAL 7 DAY) AS fecha_limite,
                   DATEDIFF(NOW(), ph.fecha_prestamo) AS dias_vencido
            FROM prestamos_herramientas ph
            INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
            LEFT JOIN empleados e ON e.id_empleado = ph.id_empleado
            WHERE ph.estado = 'prestada' AND DATEDIFF(NOW(), ph.fecha_prestamo) > 7$cwp
            ORDER BY ph.fecha_prestamo ASC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stats['mantenimientos_proximos'] = $pdo->query("
            SELECT a.id_alerta AS id, a.id_unidad, u.nombre_unidad, u.nombre_unidad AS unidad,
                   u.tipo_control, a.fecha_alerta AS fecha_limite, a.fecha_alerta AS fecha_proximo,
                   1 AS urgencia
            FROM alertas a
            INNER JOIN unidades u ON u.id_unidad = a.id_unidad
            WHERE a.tipo_alerta IN ('mantenimiento', 'horas', 'kilometros', 'tiempo') AND a.estado = 'pendiente'$cwa
            ORDER BY a.fecha_alerta ASC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stats['mantenimientos_recientes'] = $pdo->query("
            SELECT s.id_servicio AS id_mantenimiento, u.nombre_unidad AS unidad, u.nombre_unidad,
                   s.tipo_mantenimiento AS tipo, s.fecha_servicio AS fecha,
                   'completado' AS estado, usr.nombre AS tecnico
            FROM servicios_mecanicos s
            INNER JOIN unidades u ON u.id_unidad = s.id_unidad
            LEFT JOIN usuarios usr ON usr.id_usuario = s.id_usuario
            WHERE 1=1$cws
            ORDER BY s.fecha_servicio DESC, s.id_servicio DESC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stats['actividad_reciente'] = $pdo->query("
            (SELECT s.id_servicio AS id, 'mantenimiento' AS tipo, s.concepto AS descripcion,
                    'unidades' AS modulo, s.id_unidad AS entidad_id,
                    u.nombre AS usuario, s.fecha_registro AS fecha
             FROM servicios_mecanicos s
             LEFT JOIN usuarios u ON u.id_usuario = s.id_usuario
             WHERE 1=1$cws
             ORDER BY s.fecha_registro DESC LIMIT 5)
            UNION ALL
            (SELECT mr.id_movimiento AS id, 'refaccion' AS tipo,
                    CONCAT(UPPER(SUBSTRING(mr.tipo_movimiento,1,1)), SUBSTRING(mr.tipo_movimiento,2), ' de ', mr.cantidad, ' pzas de ', r.nombre) AS descripcion,
                    'refacciones' AS modulo, mr.id_refaccion AS entidad_id,
                    u.nombre AS usuario, mr.fecha_movimiento AS fecha
             FROM movimientos_refacciones mr
             INNER JOIN refacciones r ON r.id_refaccion = mr.id_refaccion
             LEFT JOIN usuarios u ON u.id_usuario = mr.id_usuario
             WHERE 1=1$cwrR
             ORDER BY mr.fecha_movimiento DESC LIMIT 5)
            UNION ALL
            (SELECT ph.id_prestamo AS id, 'prestamo' AS tipo,
                    CONCAT('Préstamo de ', h.nombre, ' a ', e.nombre) AS descripcion,
                    'herramientas' AS modulo, ph.id_herramienta AS entidad_id,
                    u.nombre AS usuario, ph.fecha_prestamo AS fecha
             FROM prestamos_herramientas ph
             INNER JOIN herramientas h ON h.id_herramienta = ph.id_herramienta
             INNER JOIN empleados e ON e.id_empleado = ph.id_empleado
             LEFT JOIN usuarios u ON u.id_usuario = ph.id_usuario_entrega
             WHERE 1=1$cwp
             ORDER BY ph.fecha_prestamo DESC LIMIT 5)
            ORDER BY fecha DESC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        return $stats;
    }
}

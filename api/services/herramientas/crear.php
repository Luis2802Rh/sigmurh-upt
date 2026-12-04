<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$user = requireAuth(['administrador', 'mecanico']);
$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;
$data = (!empty($_POST) && is_array($_POST)) ? $_POST : getJsonInput();
$id_centro = requireCentroContext($user, $data);
requireFields($data, ['nombre']);
$nombreHerramienta = trim((string)$data['nombre']);
$idCategoriaHerramienta = optionalPositiveInt($data['id_categoria_herramienta'] ?? null, 'id_categoria_herramienta');
$rawCostoHerramienta = $data['precio'] ?? $data['costo'] ?? null;
$costoHerramienta = optionalNonNegativeNumber($rawCostoHerramienta, 'costo', 0.0);
$fechaRegistroValidada = optionalValidDateTime($data['fecha_registro'] ?? null, 'fecha_registro');

$fotoPath = null;

try {
    $pdo = Database::getConnection();
    
    // Iniciar transacción para asegurar atomicidad
    $pdo->beginTransaction();

    // 1. Resolver y validar unidades
    $unidadesIds = normalizarListaIds($data['ids_unidades'] ?? null);
    if (empty($unidadesIds) && !empty($data['id_unidad']) && (int)$data['id_unidad'] > 0) {
        $unidadesIds = [(int)$data['id_unidad']];
    }

    $unidadesRows = [];
    if (!empty($unidadesIds)) {
        $placeholders = implode(',', array_fill(0, count($unidadesIds), '?'));
        $stmtUnits = $pdo->prepare("SELECT id_unidad, nombre_unidad, numero_economico, id_centro FROM unidades WHERE id_unidad IN ($placeholders)");
        $stmtUnits->execute($unidadesIds);
        $unidadesRows = $stmtUnits->fetchAll(PDO::FETCH_ASSOC);

        if (count($unidadesRows) !== count($unidadesIds)) {
            $pdo->rollBack();
            errorResponse('Una o más de las unidades seleccionadas no existen.', 404);
        }
        foreach ($unidadesRows as $uRow) {
            if ((int)$uRow['id_centro'] !== $id_centro) {
                $pdo->rollBack();
                errorResponse('No puedes asignar la herramienta a unidades pertenecientes a otro centro operativo.', 403);
            }
        }
    }

    // 2. Resolver y validar mecánicos (soporte multi-mecánico)
    $mecanicosIds = normalizarListaIds($data['ids_mecanicos'] ?? null);
    if (empty($mecanicosIds) && !empty($data['id_mecanico']) && (int)$data['id_mecanico'] > 0) {
        $mecanicosIds = [(int)$data['id_mecanico']];
    }

    $mecanicosRows = [];
    if (!empty($mecanicosIds)) {
        $placeholders = implode(',', array_fill(0, count($mecanicosIds), '?'));
        $stmtMecs = $pdo->prepare("SELECT id_usuario, id_centro, nombre FROM usuarios WHERE id_usuario IN ($placeholders) AND rol = 'mecanico' AND estado = 'activo'");
        $stmtMecs->execute($mecanicosIds);
        $mecanicosRows = $stmtMecs->fetchAll(PDO::FETCH_ASSOC);

        if (count($mecanicosRows) !== count($mecanicosIds)) {
            $pdo->rollBack();
            errorResponse('Uno o más de los mecánicos seleccionados no existen, están inactivos o no son válidos.', 404);
        }
        foreach ($mecanicosRows as $mRow) {
            if ((int)$mRow['id_centro'] !== $id_centro) {
                $pdo->rollBack();
                errorResponse('No tienes permiso para asignar una herramienta a un mecánico perteneciente a otro centro operativo.', 403);
            }
        }
    }

    // 3. Resolver y validar empleados (soporte multi-empleado)
    $empleadosIds = normalizarListaIds($data['ids_empleados'] ?? null);
    if (empty($empleadosIds) && !empty($data['id_empleado']) && (int)$data['id_empleado'] > 0) {
        $empleadosIds = [(int)$data['id_empleado']];
    }

    $empleadosRows = [];
    if (!empty($empleadosIds)) {
        $placeholders = implode(',', array_fill(0, count($empleadosIds), '?'));
        $stmtEmps = $pdo->prepare("SELECT id_empleado, id_centro, nombre FROM empleados WHERE id_empleado IN ($placeholders) AND estado = 'activo'");
        $stmtEmps->execute($empleadosIds);
        $empleadosRows = $stmtEmps->fetchAll(PDO::FETCH_ASSOC);

        if (count($empleadosRows) !== count($empleadosIds)) {
            $pdo->rollBack();
            errorResponse('Uno o más de los empleados seleccionados no existen o están inactivos.', 404);
        }
        foreach ($empleadosRows as $eRow) {
            if ((int)$eRow['id_centro'] !== $id_centro) {
                $pdo->rollBack();
                errorResponse('No puedes asignar la herramienta a empleados pertenecientes a otro centro operativo.', 403);
            }
        }
    }

    $ubicacionVal = normalizeEmptyToNull($data['ubicacion'] ?? null);
    $duplicateOp = reservarOperacionReciente('herramientas_crear', [
        'id_usuario' => (int)$user['id_usuario'],
        'id_centro' => $id_centro,
        'nombre' => trim((string)$data['nombre']),
        'categoria' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
        'medida' => normalizeEmptyToNull($data['medida'] ?? null),
        'marca' => normalizeEmptyToNull($data['marca'] ?? null),
        'descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
        'ubicacion' => $ubicacionVal,
        'costo' => normalizarCostoHerramienta($data),
        'fecha_registro' => !empty($data['fecha_registro']) ? $data['fecha_registro'] : null,
        'unidades' => $unidadesIds,
        'mecanicos' => $mecanicosIds,
        'empleados' => $empleadosIds,
    ]);
    if ($duplicateOp !== null) {
        $pdo->rollBack();
        errorResponse('Solicitud duplicada detectada. La herramienta no se registró dos veces; espera unos segundos antes de reenviar la misma alta.', 409);
    }

    if ($isMultipart && isset($_FILES['foto'])) {
        try {
            $fotoPath = subirImagenHerramienta($_FILES['foto']);
        } catch (Exception $e) {
            $pdo->rollBack();
            errorResponse($e->getMessage(), 400);
        }
    }

    // Crear la herramienta base
    $stmt = $pdo->prepare("INSERT INTO herramientas
        (id_categoria_herramienta, id_mecanico, nombre, medida, marca, descripcion, ubicacion, estado, costo, fecha_registro, foto, id_centro)
        VALUES (:id_categoria_herramienta, :id_mecanico, :nombre, :medida, :marca, :descripcion, :ubicacion, :estado, :costo, :fecha_registro, :foto, :id_centro)");
    
    $fechaRegistro = $fechaRegistroValidada ?: date('Y-m-d H:i:s');
    $stmt->execute([
        ':id_categoria_herramienta' => $idCategoriaHerramienta,
        ':id_mecanico' => null, // Se asigna más abajo si aplica
        ':nombre' => $nombreHerramienta,
        ':medida' => normalizeEmptyToNull($data['medida'] ?? null),
        ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
        ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
        ':ubicacion' => $ubicacionVal,
        ':estado' => 'disponible', // Se asigna más abajo si aplica
        ':costo' => $costoHerramienta,
        ':fecha_registro' => $fechaRegistro,
        ':foto' => $fotoPath,
        ':id_centro' => $id_centro
    ]);
    
    $idHerramienta = (int)$pdo->lastInsertId();

    $stmtAudit = $pdo->prepare("INSERT INTO movimientos_herramientas 
        (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, costo, id_centro)
        VALUES (:id_herramienta, :id_usuario, 'alta', 'ALTA_HERRAMIENTA', :motivo, :observaciones, :costo, :id_centro)");
    $stmtAudit->execute([
        ':id_herramienta' => $idHerramienta,
        ':id_usuario' => $user['id_usuario'],
        ':motivo' => "Alta de herramienta: " . $data['nombre'],
        ':observaciones' => "Nombre: " . $data['nombre'] . "\nMarca: " . ($data['marca'] ?? 'S/M') . "\nMedida: " . ($data['medida'] ?? 'S/M') . "\nUbicación inicial: " . ($data['ubicacion'] ?? 'Oficina') . "\nObservaciones iniciales: " . ($data['descripcion'] ?? 'Ninguna'),
        ':costo' => normalizarCostoHerramienta($data),
        ':id_centro' => $id_centro
    ]);

    // Procesar asignaciones
    if (!empty($unidadesIds)) {
        $stmtInsAsigU = $pdo->prepare("INSERT INTO herramientas_asignadas_unidades (id_herramienta, id_unidad, id_usuario_asigna, observaciones, fecha_asignacion) VALUES (?, ?, ?, ?, NOW())");
        $stmtInsToolU = $pdo->prepare("INSERT INTO herramientas (id_categoria_herramienta, id_mecanico, nombre, medida, marca, descripcion, ubicacion, estado, costo, fecha_registro, foto, id_centro) VALUES (:id_cat, NULL, :nombre, :medida, :marca, :descripcion, :ubicacion, 'disponible', :costo, NOW(), :foto, :id_centro)");
        $stmtAuditUnidad = $pdo->prepare("INSERT INTO movimientos_herramientas 
            (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_h, :id_u, 'asignacion', 'ASIGNACION_UNIDAD', :motivo, :obs, :id_c)");

        foreach ($unidadesIds as $idx => $uId) {
            $uRow = null;
            foreach ($unidadesRows as $row) {
                if ((int)$row['id_unidad'] === $uId) {
                    $uRow = $row;
                    break;
                }
            }
            $unitLabel = "Unidad " . ($uRow ? ($uRow['numero_economico'] ? "Eco #{$uRow['numero_economico']}" : $uRow['nombre_unidad']) : "ID #$uId");

            $finalUbic = $ubicacionVal;
            if ($idx === 0) {
                $targetId = $idHerramienta;
                $pdo->prepare("UPDATE herramientas SET id_mecanico = NULL, ubicacion = ? WHERE id_herramienta = ?")->execute([$finalUbic, $targetId]);
            } else {
                $stmtInsToolU->execute([
                    ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
                    ':nombre' => $data['nombre'],
                    ':medida' => normalizeEmptyToNull($data['medida'] ?? null),
                    ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
                    ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
                    ':ubicacion' => $finalUbic,
                    ':costo' => normalizarCostoHerramienta($data),
                    ':foto' => $fotoPath,
                    ':id_centro' => $id_centro
                ]);
                $targetId = (int)$pdo->lastInsertId();
                $stmtAudit->execute([
                    ':id_herramienta' => $targetId,
                    ':id_usuario' => $user['id_usuario'],
                    ':motivo' => "Alta de herramienta: " . $data['nombre'],
                    ':observaciones' => "Nombre: " . $data['nombre'] . "\nMarca: " . ($data['marca'] ?? 'S/M') . "\nMedida: " . ($data['medida'] ?? 'S/M') . "\nUbicación inicial: " . ($data['ubicacion'] ?? 'Oficina') . "\nObservaciones iniciales: " . ($data['descripcion'] ?? 'Ninguna'),
                    ':costo' => normalizarCostoHerramienta($data),
                    ':id_centro' => $id_centro
                ]);
            }

            $obsText = "Asignación directa en registro a $unitLabel";
            $stmtInsAsigU->execute([$targetId, $uId, $user['id_usuario'], $obsText]);
            $stmtAuditUnidad->execute([
                ':id_h' => $targetId,
                ':id_u' => $user['id_usuario'],
                ':motivo' => "Asignación de herramienta a $unitLabel",
                ':obs' => $obsText,
                ':id_c' => $id_centro
            ]);
        }
    } elseif (!empty($mecanicosIds)) {
        $stmtInsToolM = $pdo->prepare("INSERT INTO herramientas (id_categoria_herramienta, id_mecanico, nombre, medida, marca, descripcion, ubicacion, estado, costo, fecha_registro, foto, id_centro) VALUES (:id_cat, :id_mec, :nombre, :medida, :marca, :descripcion, :ubicacion, 'disponible', :costo, NOW(), :foto, :id_centro)");
        $stmtAuditMec = $pdo->prepare("INSERT INTO movimientos_herramientas 
            (id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_h, :id_u, 'asignacion', 'ASIGNACION_MECANICO', :motivo, :obs, :id_c)");

        foreach ($mecanicosIds as $idx => $mId) {
            $mRow = null;
            foreach ($mecanicosRows as $row) {
                if ((int)$row['id_usuario'] === $mId) {
                    $mRow = $row;
                    break;
                }
            }
            $mecLabel = "Mecánico: " . ($mRow ? $mRow['nombre'] : "ID #$mId");
            $finalUbic = $ubicacionVal;

            if ($idx === 0) {
                $targetId = $idHerramienta;
                $pdo->prepare("UPDATE herramientas SET id_mecanico = ?, ubicacion = ? WHERE id_herramienta = ?")->execute([$mId, $finalUbic, $targetId]);
            } else {
                $stmtInsToolM->execute([
                    ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
                    ':id_mec' => $mId,
                    ':nombre' => $data['nombre'],
                    ':medida' => normalizeEmptyToNull($data['medida'] ?? null),
                    ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
                    ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
                    ':ubicacion' => $finalUbic,
                    ':costo' => normalizarCostoHerramienta($data),
                    ':foto' => $fotoPath,
                    ':id_centro' => $id_centro
                ]);
                $targetId = (int)$pdo->lastInsertId();
                $stmtAudit->execute([
                    ':id_herramienta' => $targetId,
                    ':id_usuario' => $user['id_usuario'],
                    ':motivo' => "Alta de herramienta: " . $data['nombre'],
                    ':observaciones' => "Nombre: " . $data['nombre'] . "\nMarca: " . ($data['marca'] ?? 'S/M') . "\nMedida: " . ($data['medida'] ?? 'S/M') . "\nUbicación inicial: " . ($data['ubicacion'] ?? 'Oficina') . "\nObservaciones iniciales: " . ($data['descripcion'] ?? 'Ninguna'),
                    ':costo' => normalizarCostoHerramienta($data),
                    ':id_centro' => $id_centro
                ]);
            }

            $obsText = "Asignación directa en registro a $mecLabel";
            $stmtAuditMec->execute([
                ':id_h' => $targetId,
                ':id_u' => $user['id_usuario'],
                ':motivo' => "Asignación de herramienta a $mecLabel",
                ':obs' => $obsText,
                ':id_c' => $id_centro
            ]);
        }
    } elseif (!empty($empleadosIds)) {
        $stmtInsAsigE = $pdo->prepare("INSERT INTO herramientas_asignadas_empleados (id_herramienta, id_empleado, observaciones, id_usuario_asigna, fecha_asignacion) VALUES (?, ?, ?, ?, NOW())");
        $stmtInsToolE = $pdo->prepare("INSERT INTO herramientas (id_categoria_herramienta, id_mecanico, nombre, medida, marca, descripcion, ubicacion, estado, costo, fecha_registro, foto, id_centro) VALUES (:id_cat, NULL, :nombre, :medida, :marca, :descripcion, :ubicacion, 'asignada_empleado', :costo, NOW(), :foto, :id_centro)");
        $stmtAuditEmp = $pdo->prepare("INSERT INTO movimientos_herramientas 
            (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
            VALUES (:id_h, :id_u, :id_e, 'asignacion', 'ASIGNACION_EMPLEADO', :motivo, :obs, :id_c)");

        $obsAsignacion = !empty($data['observaciones_asignacion']) ? trim($data['observaciones_asignacion']) : "Asignación directa en registro";

        foreach ($empleadosIds as $idx => $eId) {
            $eRow = null;
            foreach ($empleadosRows as $row) {
                if ((int)$row['id_empleado'] === $eId) {
                    $eRow = $row;
                    break;
                }
            }
            $empLabel = "Empleado: " . ($eRow ? $eRow['nombre'] : "ID #$eId");
            $finalUbic = $ubicacionVal;

            if ($idx === 0) {
                $targetId = $idHerramienta;
                $pdo->prepare("UPDATE herramientas SET estado = 'asignada_empleado', ubicacion = ? WHERE id_herramienta = ?")->execute([$finalUbic, $targetId]);
            } else {
                $stmtInsToolE->execute([
                    ':id_cat' => normalizeEmptyToNull($data['id_categoria_herramienta'] ?? null),
                    ':nombre' => $data['nombre'],
                    ':medida' => normalizeEmptyToNull($data['medida'] ?? null),
                    ':marca' => normalizeEmptyToNull($data['marca'] ?? null),
                    ':descripcion' => normalizeEmptyToNull($data['descripcion'] ?? null),
                    ':ubicacion' => $finalUbic,
                    ':costo' => normalizarCostoHerramienta($data),
                    ':foto' => $fotoPath,
                    ':id_centro' => $id_centro
                ]);
                $targetId = (int)$pdo->lastInsertId();
                $stmtAudit->execute([
                    ':id_herramienta' => $targetId,
                    ':id_usuario' => $user['id_usuario'],
                    ':motivo' => "Alta de herramienta: " . $data['nombre'],
                    ':observaciones' => "Nombre: " . $data['nombre'] . "\nMarca: " . ($data['marca'] ?? 'S/M') . "\nMedida: " . ($data['medida'] ?? 'S/M') . "\nUbicación inicial: " . ($data['ubicacion'] ?? 'Oficina') . "\nObservaciones iniciales: " . ($data['descripcion'] ?? 'Ninguna'),
                    ':costo' => normalizarCostoHerramienta($data),
                    ':id_centro' => $id_centro
                ]);
            }

            $stmtInsAsigE->execute([$targetId, $eId, $obsAsignacion, $user['id_usuario']]);
            $stmtAuditEmp->execute([
                ':id_h' => $targetId,
                ':id_u' => $user['id_usuario'],
                ':id_e' => $eId,
                ':motivo' => "Asignación fija de herramienta a $empLabel",
                ':obs' => $obsAsignacion,
                ':id_c' => $id_centro
            ]);
        }
    }

    $pdo->commit();
    $totalCreadas = max(count($unidadesIds), count($mecanicosIds), count($empleadosIds), 1);
    
    $nombresAsignados = [];
    if (!empty($mecanicosRows)) {
        $nombresAsignados = array_column($mecanicosRows, 'nombre');
    } elseif (!empty($empleadosRows)) {
        $nombresAsignados = array_column($empleadosRows, 'nombre');
    } elseif (!empty($unidadesRows)) {
        $nombresAsignados = array_map(static function($u) {
            return $u['nombre_unidad'] . ($u['numero_economico'] ? " (Eco #{$u['numero_economico']})" : '');
        }, $unidadesRows);
    }

    if ($totalCreadas > 1 && !empty($nombresAsignados)) {
        $msgResponse = "{$totalCreadas} herramientas independientes creadas correctamente: " . implode(', ', $nombresAsignados);
    } else {
        $msgResponse = 'Herramienta registrada correctamente.';
    }

    successResponse($msgResponse, [
        'id_herramienta' => $idHerramienta,
        'total_creadas'  => $totalCreadas,
        'nombres_asignados' => $nombresAsignados
    ], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($fotoPath && file_exists(__DIR__ . '/../../../' . $fotoPath)) {
        unlink(__DIR__ . '/../../../' . $fotoPath);
    }
    error_log($e->getMessage());
    errorResponse('Error al registrar herramienta.', 500, 'Error interno del servidor');
}

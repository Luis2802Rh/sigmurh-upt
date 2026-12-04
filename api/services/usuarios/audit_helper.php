<?php
require_once __DIR__ . '/../../config/database.php';

if (!function_exists('logMecanicoAudit')) {
    /**
     * Registra eventos de trazabilidad/auditoría para mecánicos en la tabla movimientos_empleados.
     *
     * @param PDO $pdo
     * @param array $actor Usuario autenticado que realizó la acción
     * @param int $idMecanico ID del usuario mecánico afectado
     * @param string $nombreMecanico Nombre del mecánico
     * @param string $tipoMov Tipo de movimiento ('alta', 'edicion', 'activacion', 'desactivacion', 'cambio_password', 'baja')
     * @param string $tipoTrazabilidad Código de trazabilidad (ej. 'ALTA_MECANICO', 'EDICION_MECANICO')
     * @param string $motivo Motivo o resumen
     * @param string|null $obs Observaciones adicionales
     * @param string $estado Estado del mecánico ('activo' | 'inactivo')
     * @param int|null $idCentro Centro operativo
     */
    function logMecanicoAudit(PDO $pdo, array $actor, int $idMecanico, string $nombreMecanico, string $tipoMov, string $tipoTrazabilidad, string $motivo, ?string $obs = null, string $estado = 'activo', ?int $idCentro = null): void {
        try {
            $stmt = $pdo->prepare("INSERT INTO movimientos_empleados 
                (id_empleado, id_usuario, nombre_usuario, rol_usuario, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, estado_empleado, id_centro, fecha_movimiento)
                VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :tipo_mov, :tipo_traz, :motivo, :obs, :nombre_empleado, 'Mecánico', :estado, :id_centro, NOW())");
            
            $centroUsar = $idCentro !== null ? (int)$idCentro : 0;
            if ($centroUsar <= 0) {
                $centroUsar = isset($actor['id_centro_activo']) ? (int)$actor['id_centro_activo'] : 0;
            }
            if ($centroUsar <= 0) {
                $centroUsar = isset($actor['id_centro']) ? (int)$actor['id_centro'] : 0;
            }
            if ($centroUsar <= 0) {
                $centroUsar = 1; // Fallback final seguro
            }

            $stmt->execute([
                ':id_empleado'      => $idMecanico,
                ':id_usuario'       => (int)($actor['id_usuario'] ?? 0),
                ':nombre_usuario'   => $actor['nombre'] ?? 'Usuario',
                ':rol_usuario'      => $actor['rol'] ?? 'administrador',
                ':tipo_mov'         => $tipoMov,
                ':tipo_traz'        => $tipoTrazabilidad,
                ':motivo'           => $motivo,
                ':obs'              => $obs,
                ':nombre_empleado'  => $nombreMecanico,
                ':estado'           => $estado,
                ':id_centro'        => $centroUsar
            ]);
        } catch (Exception $e) {
            error_log("Error al registrar trazabilidad de mecánico: " . $e->getMessage());
        }
    }
}

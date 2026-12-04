<?php
require_once __DIR__ . '/polyfills.php';
require_once __DIR__ . '/alertas_mantenimiento.php';

class NotificationHelper {
    /**
     * Crea o actualiza una notificación usando el motor central idempotente.
     * Delega a crearOActualizarNotificacion() para garantizar unicidad y trazabilidad.
     *
     * @param string      $tipo           Tipo de notificación (ej. 'herramienta_danada')
     * @param string      $titulo         Título corto
     * @param string      $mensaje        Mensaje detallado
     * @param string|null $rol_destino    Rol destino (ej. 'administrador')
     * @param int|null    $id_usuario     ID de usuario específico (opcional)
     * @param array|null  $metadata       Datos extra como JSON
     * @param string|null $modulo_destino Módulo al que pertenece ('herramientas', 'refacciones', etc.)
     * @param int|null    $id_relacionado ID de la entidad relacionada (herramienta, refacción, etc.)
     */
    public static function create(
        string $tipo,
        string $titulo,
        string $mensaje,
        ?string $rol_destino = null,
        ?int $id_usuario = null,
        ?array $metadata = null,
        ?string $modulo_destino = null,
        ?int $id_relacionado = null,
        ?int $id_centro = null
    ): bool {
        try {
            $pdo = Database::getConnection();

            // Inferir modulo_destino desde el tipo si no fue proporcionado
            if ($modulo_destino === null) {
                if (str_contains($tipo, 'herramienta')) {
                    $modulo_destino = 'herramientas';
                } elseif (str_contains($tipo, 'stock') || str_contains($tipo, 'refaccion')) {
                    $modulo_destino = 'refacciones';
                } elseif (str_contains($tipo, 'unidad') || str_contains($tipo, 'mantenimiento') || str_contains($tipo, 'servicio')) {
                    $modulo_destino = 'unidades';
                } elseif (str_contains($tipo, 'prestamo')) {
                    $modulo_destino = 'prestamos';
                } else {
                    $modulo_destino = 'general';
                }
            }

            // Inferir id_relacionado desde metadata si no fue pasado explícitamente
            if ($id_relacionado === null && is_array($metadata)) {
                $candidato = $metadata['id_herramienta']
                    ?? $metadata['id_refaccion']
                    ?? $metadata['id_unidad']
                    ?? $metadata['id_prestamo']
                    ?? $metadata['id_mantenimiento']
                    ?? null;
                if ($candidato !== null) {
                    $id_relacionado = (int)$candidato;
                }
            }

            // Inferir id_centro desde metadata o sesión si no se pasa explícitamente
            if ($id_centro === null && is_array($metadata) && isset($metadata['id_centro'])) {
                $id_centro = (int)$metadata['id_centro'];
            }
            if ($id_centro === null && isset($_SESSION['id_centro_activo'])) {
                $id_centro = (int)$_SESSION['id_centro_activo'];
            }
            if ($id_centro === null && isset($_SESSION['user']['id_centro_activo'])) {
                $id_centro = (int)$_SESSION['user']['id_centro_activo'];
            }
            if ($id_centro === null && isset($_SESSION['user']['id_centro'])) {
                $id_centro = (int)$_SESSION['user']['id_centro'];
            }

            // Usar el motor central idempotente para persistir (delegando la resolución final a resolverCentroEntidadContexto)
            crearOActualizarNotificacion($pdo, [
                'tipo'           => $tipo,
                'titulo'         => $titulo,
                'mensaje'        => $mensaje,
                'rol_destino'    => $rol_destino ?? 'administrador',
                'id_usuario'     => $id_usuario,
                'modulo_destino' => $modulo_destino,
                'id_relacionado' => $id_relacionado,
                'metadata'       => $metadata,
                'id_centro'       => $id_centro,
            ]);

            return true;
        } catch (\Throwable $e) {
            error_log("Error en NotificationHelper::create: " . $e->getMessage());
            return false;
        }
    }
}

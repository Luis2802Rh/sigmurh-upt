-- ============================================================================
-- SIGMURH — ESTRUCTURA COMPLETA DE BASE DE DATOS (MySQL 8.0+ / MariaDB 10.4+)
-- Archivo: database/sigmurh_estructura.sql
-- ============================================================================
-- INSTRUCCIONES DE INSTALACIÓN AL CLONAR EL PROYECTO:
--   1. Crea una base de datos vacía en MySQL / MariaDB (ej. sigmurh):
--        CREATE DATABASE sigmurh CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
--   2. Importa este archivo desde phpMyAdmin o por consola:
--        mysql -u root -p sigmurh < database/sigmurh_estructura.sql
--   3. Configura el nombre de tu base de datos y usuario MySQL en:
--        pi/config/secrets.php (copiando pi/config/secrets.example.php)
--        o directamente en pi/config/database.php.
--
-- CONTENIDO:
--   - 36 tablas relacionales con índices, llaves foráneas y columnas generadas.
--   - 6 triggers automáticos de trazabilidad y control de inventario (sin DEFINER).
--   - Registro mínimo requerido de arranque (1 Centro Principal, categorías base
--     y usuario administrador inicial de instalación para primer acceso).
--   - CERO datos reales, CERO credenciales empresariales.
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
CREATE TABLE IF NOT EXISTS `alertas` (
  `id_alerta` int(11) NOT NULL AUTO_INCREMENT,
  `tipo_alerta` enum('mantenimiento','stock_bajo','herramienta_pendiente','unidad_inactiva','horas','kilometros','tiempo') NOT NULL,
  `titulo` varchar(150) NOT NULL,
  `descripcion` text DEFAULT NULL,
  `mensaje` text DEFAULT NULL,
  `id_unidad` int(11) DEFAULT NULL,
  `id_refaccion` int(11) DEFAULT NULL,
  `id_herramienta` int(11) DEFAULT NULL,
  `modulo_destino` varchar(64) DEFAULT NULL,
  `id_relacionado` int(11) DEFAULT NULL,
  `estado` enum('pendiente','atendida','cancelada','vista') NOT NULL DEFAULT 'pendiente',
  `fecha_alerta` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_atendida` timestamp NULL DEFAULT NULL,
  `active_key_alerta` varchar(191) GENERATED ALWAYS AS (if(`estado` in ('pendiente','vista'),concat(coalesce(`id_refaccion`,0),'_',coalesce(`id_unidad`,0),'_',coalesce(`id_herramienta`,0),'_',coalesce(`id_relacionado`,0),'_',`tipo_alerta`),NULL)) STORED,
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_alerta`),
  UNIQUE KEY `idx_unique_active_alerta` (`active_key_alerta`),
  KEY `fk_alerta_unidad` (`id_unidad`),
  KEY `fk_alerta_refaccion` (`id_refaccion`),
  KEY `fk_alerta_herramienta` (`id_herramienta`),
  KEY `idx_qw_alertas_estado` (`estado`),
  KEY `idx_alertas_estado_tipo` (`estado`,`tipo_alerta`),
  KEY `idx_alertas_unidad_estado` (`id_unidad`,`estado`),
  KEY `idx_alertas_refaccion_estado` (`id_refaccion`,`estado`),
  KEY `idx_alertas_herramienta_estado` (`id_herramienta`,`estado`),
  KEY `idx_alertas_fecha` (`fecha_alerta`),
  KEY `idx_alertas_perf_lookup` (`estado`,`fecha_alerta`),
  KEY `idx_alertas_modulo_rel` (`modulo_destino`,`id_relacionado`,`estado`),
  KEY `idx_alertas_id_centro` (`id_centro`),
  KEY `idx_alertas_centro_estado` (`id_centro`,`estado`),
  CONSTRAINT `fk_alertas_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `alertas_usuario_estado`
CREATE TABLE IF NOT EXISTS `alertas_usuario_estado` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_usuario` int(11) NOT NULL,
  `clave_alerta` varchar(80) NOT NULL,
  `id_alerta` int(11) DEFAULT NULL,
  `tipo_origen` enum('notificacion','alerta','stock_virtual') NOT NULL DEFAULT 'alerta',
  `estado_visual` enum('no_leida','leida','archivada','ignorada') NOT NULL DEFAULT 'no_leida',
  `fecha_actualizacion` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_usuario_clave` (`id_usuario`,`clave_alerta`),
  KEY `idx_usuario` (`id_usuario`),
  KEY `idx_alerta` (`id_alerta`),
  KEY `idx_aue_user_clave` (`id_usuario`,`clave_alerta`),
  KEY `idx_aue_estado_visual` (`estado_visual`),
  KEY `idx_aue_user_lookup` (`id_usuario`,`clave_alerta`,`estado_visual`),
  CONSTRAINT `fk_aue_alerta` FOREIGN KEY (`id_alerta`) REFERENCES `alertas` (`id_alerta`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `app_versiones`
CREATE TABLE IF NOT EXISTS `app_versiones` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `version` varchar(50) NOT NULL,
  `archivo_path` varchar(255) NOT NULL,
  `notas` text DEFAULT NULL,
  `activa` tinyint(1) DEFAULT 0,
  `fecha_creacion` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `auditoria_eliminaciones`
CREATE TABLE IF NOT EXISTS `auditoria_eliminaciones` (
  `id_auditoria` int(11) NOT NULL AUTO_INCREMENT,
  `fecha_hora` timestamp NOT NULL DEFAULT current_timestamp(),
  `id_usuario` int(11) DEFAULT NULL,
  `usuario` varchar(100) NOT NULL,
  `rol` varchar(50) NOT NULL,
  `ip_direccion` varchar(45) DEFAULT NULL,
  `id_mantenimiento` int(11) NOT NULL,
  `unidad` varchar(100) NOT NULL,
  `tipo_mantenimiento` varchar(50) NOT NULL,
  `responsable_original` varchar(150) NOT NULL,
  `refacciones_devueltas` int(11) NOT NULL DEFAULT 0,
  `fotos_eliminadas` int(11) NOT NULL DEFAULT 0,
  `motivo` varchar(255) NOT NULL DEFAULT 'Eliminación administrativa',
  PRIMARY KEY (`id_auditoria`),
  KEY `idx_id_usuario` (`id_usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `categorias_herramientas`
CREATE TABLE IF NOT EXISTS `categorias_herramientas` (
  `id_categoria_herramienta` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  `descripcion` text DEFAULT NULL,
  `perfil` enum('mecanico','administrativo') NOT NULL DEFAULT 'mecanico',
  PRIMARY KEY (`id_categoria_herramienta`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `categorias_refacciones`
CREATE TABLE IF NOT EXISTS `categorias_refacciones` (
  `id_categoria_refaccion` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  `descripcion` text DEFAULT NULL,
  PRIMARY KEY (`id_categoria_refaccion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `centros`
CREATE TABLE IF NOT EXISTS `centros` (
  `id_centro` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nombre` varchar(150) NOT NULL,
  `direccion` varchar(255) DEFAULT NULL,
  `telefono` varchar(30) DEFAULT NULL,
  `imagen` varchar(255) DEFAULT NULL,
  `estado` enum('activo','inactivo') NOT NULL DEFAULT 'activo',
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id_centro`),
  KEY `idx_centros_estado` (`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `device_tokens`
CREATE TABLE IF NOT EXISTS `device_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `id_sesion` int(11) DEFAULT NULL,
  `plataforma` enum('android','ios','web') NOT NULL DEFAULT 'android',
  `dispositivo_id` varchar(120) DEFAULT NULL,
  `token` varchar(500) NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT 1,
  `ultimo_acceso` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `fecha_registro` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  KEY `idx_usuario_id` (`usuario_id`),
  KEY `idx_activo` (`activo`),
  KEY `idx_dev_centro_activo` (`id_centro`,`activo`),
  KEY `idx_dev_sesion_activo` (`id_sesion`,`activo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `empleado_unidades`
CREATE TABLE IF NOT EXISTS `empleado_unidades` (
  `id_empleado` int(11) NOT NULL,
  `id_unidad` int(11) NOT NULL,
  `fecha_vinculacion` date DEFAULT NULL,
  `rol_asignacion` varchar(50) NOT NULL DEFAULT 'operador' COMMENT 'operador_principal, operador_secundario, responsable, mecanico, auxiliar',
  `estado` varchar(20) NOT NULL DEFAULT 'activo' COMMENT 'activo, historico',
  `fecha_desvinculacion` date DEFAULT NULL,
  `id_centro` int(11) DEFAULT NULL,
  PRIMARY KEY (`id_empleado`,`id_unidad`),
  KEY `fk_eu_unidad` (`id_unidad`),
  KEY `idx_eu_unidad_estado` (`id_unidad`,`estado`),
  KEY `idx_eu_centro` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `empleados`
CREATE TABLE IF NOT EXISTS `empleados` (
  `id_empleado` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  `puesto` varchar(80) DEFAULT NULL,
  `telefono` varchar(20) DEFAULT NULL,
  `estado` enum('activo','inactivo') NOT NULL DEFAULT 'activo',
  `foto` varchar(500) DEFAULT NULL,
  `id_unidad` int(11) DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_vinculacion_unidad` date DEFAULT NULL,
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_empleado`),
  KEY `fk_empleado_unidad` (`id_unidad`),
  KEY `idx_empleados_id_centro` (`id_centro`),
  KEY `idx_empleados_centro_estado` (`id_centro`,`estado`),
  KEY `idx_empleados_centro_fecha_reg` (`id_centro`,`fecha_registro`),
  CONSTRAINT `fk_empleados_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `evidencias_servicios`
CREATE TABLE IF NOT EXISTS `evidencias_servicios` (
  `id_evidencia` int(11) NOT NULL AUTO_INCREMENT,
  `id_servicio` int(11) NOT NULL,
  `archivo` varchar(255) NOT NULL,
  `descripcion` text DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id_evidencia`),
  KEY `fk_evidencia_servicio` (`id_servicio`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `fcm_tokens`
CREATE TABLE IF NOT EXISTS `fcm_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_usuario` int(11) NOT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `id_sesion` int(11) DEFAULT NULL,
  `token` varchar(512) NOT NULL,
  `dispositivo` varchar(120) DEFAULT NULL,
  `dispositivo_id` varchar(120) DEFAULT NULL,
  `plataforma` varchar(32) NOT NULL DEFAULT 'web',
  `user_agent` varchar(255) DEFAULT NULL,
  `estado` enum('activo','inactivo') NOT NULL DEFAULT 'activo',
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_actualizacion` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_fcm_token` (`token`),
  KEY `idx_fcm_usuario` (`id_usuario`),
  KEY `idx_fcm_estado` (`estado`),
  KEY `idx_fcm_centro_estado` (`id_centro`,`estado`),
  KEY `idx_fcm_sesion_estado` (`id_sesion`,`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `herramientas`
CREATE TABLE IF NOT EXISTS `herramientas` (
  `id_herramienta` int(11) NOT NULL AUTO_INCREMENT,
  `id_categoria_herramienta` int(11) DEFAULT NULL,
  `id_mecanico` int(11) DEFAULT NULL,
  `nombre` varchar(120) NOT NULL,
  `costo` decimal(12,2) NOT NULL DEFAULT 0.00,
  `medida` varchar(50) DEFAULT NULL,
  `marca` varchar(80) DEFAULT NULL,
  `descripcion` text DEFAULT NULL,
  `ubicacion` varchar(100) DEFAULT NULL,
  `estado` enum('disponible','prestada','mantenimiento','baja','asignada_empleado','danada','extraviada') NOT NULL DEFAULT 'disponible',
  `foto` varchar(255) DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_actualizacion` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_herramienta`),
  KEY `fk_herramienta_categoria` (`id_categoria_herramienta`),
  KEY `idx_herramientas_nombre` (`nombre`),
  KEY `idx_herramientas_medida` (`medida`),
  KEY `fk_herr_mecanico` (`id_mecanico`),
  KEY `idx_herramientas_id_centro` (`id_centro`),
  KEY `idx_herramientas_centro_estado` (`id_centro`,`estado`),
  KEY `idx_herramientas_centro_fecha_reg` (`id_centro`,`fecha_registro`),
  CONSTRAINT `fk_herramientas_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `herramientas_asignadas_empleados`
CREATE TABLE IF NOT EXISTS `herramientas_asignadas_empleados` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_herramienta` int(11) NOT NULL,
  `id_empleado` int(11) NOT NULL,
  `fecha_asignacion` datetime DEFAULT current_timestamp(),
  `observaciones` text DEFAULT NULL,
  `id_usuario_asigna` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `id_herramienta` (`id_herramienta`),
  KEY `id_empleado` (`id_empleado`),
  KEY `id_usuario_asigna` (`id_usuario_asigna`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `herramientas_asignadas_unidades`
CREATE TABLE IF NOT EXISTS `herramientas_asignadas_unidades` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_herramienta` int(11) NOT NULL,
  `id_unidad` int(11) NOT NULL,
  `id_usuario_asigna` int(11) NOT NULL,
  `fecha_asignacion` datetime NOT NULL DEFAULT current_timestamp(),
  `observaciones` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_herramienta_unidad` (`id_herramienta`),
  KEY `idx_unidad` (`id_unidad`),
  KEY `idx_herramienta` (`id_herramienta`),
  CONSTRAINT `fk_hau_herramienta` FOREIGN KEY (`id_herramienta`) REFERENCES `herramientas` (`id_herramienta`) ON DELETE CASCADE,
  CONSTRAINT `fk_hau_unidad` FOREIGN KEY (`id_unidad`) REFERENCES `unidades` (`id_unidad`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `incidencias`
CREATE TABLE IF NOT EXISTS `incidencias` (
  `id_incidencia` int(11) NOT NULL AUTO_INCREMENT,
  `id_unidad` int(11) DEFAULT NULL,
  `id_empleado` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `tipo` varchar(50) NOT NULL,
  `descripcion` text NOT NULL,
  `prioridad` enum('baja','media','alta','critica') NOT NULL DEFAULT 'media',
  `estado` enum('abierta','en_proceso','resuelta','cerrada') NOT NULL DEFAULT 'abierta',
  `fecha_creacion` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id_incidencia`),
  KEY `id_unidad` (`id_unidad`),
  KEY `id_empleado` (`id_empleado`),
  KEY `id_usuario` (`id_usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `migrations_log`
CREATE TABLE IF NOT EXISTS `migrations_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `filename` varchar(255) NOT NULL,
  `executed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `mongo_outbox`
CREATE TABLE IF NOT EXISTS `mongo_outbox` (
  `id_outbox` int(11) NOT NULL AUTO_INCREMENT,
  `id_centro` int(11) NOT NULL DEFAULT 1,
  `coleccion` varchar(60) NOT NULL,
  `operacion` varchar(30) NOT NULL DEFAULT 'upsert',
  `clave_idempotencia` varchar(190) NOT NULL,
  `filtro_json` longtext NOT NULL,
  `documento_json` longtext NOT NULL,
  `estado` enum('pendiente','procesado','error') NOT NULL DEFAULT 'pendiente',
  `intentos` int(11) NOT NULL DEFAULT 0,
  `ultimo_error` varchar(500) DEFAULT NULL,
  `fecha_creacion` datetime NOT NULL DEFAULT current_timestamp(),
  `fecha_procesado` datetime DEFAULT NULL,
  PRIMARY KEY (`id_outbox`),
  UNIQUE KEY `uk_mongo_outbox_idemp` (`coleccion`,`clave_idempotencia`),
  KEY `idx_mongo_outbox_estado_centro` (`estado`,`id_centro`,`fecha_creacion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `movimientos_empleados`
CREATE TABLE IF NOT EXISTS `movimientos_empleados` (
  `id_movimiento` int(11) NOT NULL AUTO_INCREMENT,
  `id_empleado` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `nombre_usuario` varchar(100) DEFAULT NULL,
  `rol_usuario` varchar(50) DEFAULT NULL,
  `id_herramienta` int(11) DEFAULT NULL,
  `id_unidad` int(11) DEFAULT NULL,
  `tipo_movimiento` varchar(50) NOT NULL DEFAULT 'alta',
  `tipo_trazabilidad` varchar(50) NOT NULL DEFAULT 'ALTA_EMPLEADO',
  `motivo` varchar(255) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `fecha_movimiento` timestamp NOT NULL DEFAULT current_timestamp(),
  `nombre_empleado` varchar(120) DEFAULT NULL,
  `puesto` varchar(80) DEFAULT NULL,
  `telefono` varchar(30) DEFAULT NULL,
  `estado_empleado` varchar(50) DEFAULT 'activo',
  `nombre_unidad` varchar(100) DEFAULT NULL,
  `nombre_herramienta` varchar(120) DEFAULT NULL,
  `codigo_herramienta` varchar(30) DEFAULT NULL,
  `marca_herramienta` varchar(80) DEFAULT NULL,
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_movimiento`),
  KEY `idx_mov_emp_id` (`id_empleado`),
  KEY `idx_mov_emp_fecha` (`fecha_movimiento`),
  KEY `idx_mov_emp_tt` (`tipo_trazabilidad`),
  KEY `idx_mov_emp_usr` (`id_usuario`),
  KEY `idx_mov_emp_herr` (`id_herramienta`),
  KEY `idx_movimientos_empleados_id_centro` (`id_centro`),
  CONSTRAINT `fk_movimientos_empleados_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `movimientos_herramientas`
CREATE TABLE IF NOT EXISTS `movimientos_herramientas` (
  `id_movimiento` int(11) NOT NULL AUTO_INCREMENT,
  `id_herramienta` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `nombre_usuario` varchar(100) DEFAULT NULL,
  `rol_usuario` varchar(50) DEFAULT NULL,
  `id_empleado` int(11) DEFAULT NULL,
  `id_unidad` int(11) DEFAULT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `tipo_movimiento` varchar(50) NOT NULL,
  `tipo_trazabilidad` varchar(50) NOT NULL,
  `motivo` varchar(255) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `fecha_movimiento` timestamp NOT NULL DEFAULT current_timestamp(),
  `nombre_herramienta` varchar(120) DEFAULT NULL,
  `codigo_herramienta` varchar(30) DEFAULT NULL,
  `marca` varchar(80) DEFAULT NULL,
  `medida` varchar(50) DEFAULT NULL,
  `estado_herramienta` varchar(50) DEFAULT NULL,
  `ubicacion` varchar(100) DEFAULT NULL,
  `empleado_assigned` varchar(150) DEFAULT NULL,
  `costo` decimal(12,2) DEFAULT NULL,
  PRIMARY KEY (`id_movimiento`),
  KEY `id_herramienta` (`id_herramienta`),
  KEY `id_usuario` (`id_usuario`),
  KEY `id_empleado` (`id_empleado`),
  KEY `idx_mov_her_fecha` (`fecha_movimiento`),
  KEY `idx_mov_her_trazabilidad` (`tipo_trazabilidad`),
  KEY `idx_mov_her_tipo` (`tipo_movimiento`),
  KEY `idx_mov_her_unidad` (`id_unidad`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `movimientos_mantenimientos`
CREATE TABLE IF NOT EXISTS `movimientos_mantenimientos` (
  `id_movimiento` int(11) NOT NULL AUTO_INCREMENT,
  `id_mantenimiento` int(11) DEFAULT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `id_unidad` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `nombre_usuario` varchar(100) DEFAULT NULL,
  `rol_usuario` varchar(50) DEFAULT NULL,
  `tipo_movimiento` varchar(50) NOT NULL,
  `tipo_trazabilidad` varchar(50) NOT NULL,
  `motivo` varchar(255) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `fecha_movimiento` timestamp NOT NULL DEFAULT current_timestamp(),
  `nombre_unidad` varchar(100) DEFAULT NULL,
  `numero_economico` varchar(50) DEFAULT NULL,
  `placas` varchar(30) DEFAULT NULL,
  `tipo_mantenimiento` varchar(50) DEFAULT NULL,
  `responsable` varchar(150) DEFAULT NULL,
  `costo_total` decimal(12,2) DEFAULT NULL,
  `concepto` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id_movimiento`),
  KEY `id_unidad` (`id_unidad`),
  KEY `id_usuario` (`id_usuario`),
  KEY `idx_mov_man_fecha` (`fecha_movimiento`),
  KEY `idx_mov_man_trazabilidad` (`tipo_trazabilidad`),
  KEY `idx_mov_man_mantenimiento` (`id_mantenimiento`),
  KEY `idx_mm_centro` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `movimientos_refacciones`
CREATE TABLE IF NOT EXISTS `movimientos_refacciones` (
  `id_movimiento` int(11) NOT NULL AUTO_INCREMENT,
  `id_refaccion` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `nombre_usuario` varchar(100) DEFAULT NULL,
  `rol_usuario` varchar(50) DEFAULT NULL,
  `id_unidad` int(11) DEFAULT NULL,
  `nombre_unidad` varchar(100) DEFAULT NULL,
  `numero_economico` varchar(50) DEFAULT NULL,
  `placas` varchar(30) DEFAULT NULL,
  `tipo_movimiento` enum('entrada','salida','ajuste') NOT NULL,
  `cantidad` decimal(10,2) NOT NULL,
  `unidad_original` varchar(20) DEFAULT NULL,
  `cantidad_original` decimal(12,2) DEFAULT NULL,
  `motivo` varchar(150) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `fecha_movimiento` timestamp NOT NULL DEFAULT current_timestamp(),
  `stock_antes` decimal(12,2) NOT NULL DEFAULT 0.00,
  `stock_despues` decimal(12,2) NOT NULL DEFAULT 0.00,
  `tipo_trazabilidad` varchar(50) NOT NULL DEFAULT 'ENTRADA_STOCK',
  `origen` varchar(50) NOT NULL DEFAULT 'Sistema',
  `id_servicio` int(11) DEFAULT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `modulo` varchar(50) NOT NULL DEFAULT 'servicios',
  `nombre_refaccion` varchar(120) DEFAULT NULL,
  `numero_parte` varchar(100) DEFAULT NULL,
  `marca` varchar(100) DEFAULT NULL,
  `compatibilidad` varchar(255) DEFAULT NULL,
  `ubicacion` varchar(100) DEFAULT NULL,
  `stock_minimo` decimal(12,2) DEFAULT NULL,
  PRIMARY KEY (`id_movimiento`),
  KEY `fk_mov_refaccion` (`id_refaccion`),
  KEY `fk_mov_usuario` (`id_usuario`),
  KEY `fk_mov_unidad` (`id_unidad`),
  KEY `idx_mov_tipo_trazabilidad` (`tipo_trazabilidad`),
  KEY `idx_mov_origen` (`origen`),
  KEY `idx_mov_servicio` (`id_servicio`),
  KEY `idx_mov_fecha` (`fecha_movimiento`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `movimientos_unidades`
CREATE TABLE IF NOT EXISTS `movimientos_unidades` (
  `id_movimiento` int(11) NOT NULL AUTO_INCREMENT,
  `id_unidad` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `nombre_usuario` varchar(100) DEFAULT NULL,
  `rol_usuario` varchar(50) DEFAULT NULL,
  `id_servicio` int(11) DEFAULT NULL,
  `tipo_movimiento` varchar(50) NOT NULL,
  `tipo_trazabilidad` varchar(50) NOT NULL,
  `motivo` varchar(255) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `fecha_movimiento` timestamp NOT NULL DEFAULT current_timestamp(),
  `nombre_unidad` varchar(100) NOT NULL DEFAULT '',
  `numero_economico` varchar(50) DEFAULT NULL,
  `placas` varchar(30) DEFAULT NULL,
  `modelo` varchar(80) DEFAULT NULL,
  `marca` varchar(80) DEFAULT NULL,
  `tipo_control` varchar(50) DEFAULT NULL,
  `estado_unidad` varchar(50) DEFAULT NULL,
  `horas_actuales` decimal(12,2) DEFAULT NULL,
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_movimiento`),
  KEY `fk_mov_un_unidad` (`id_unidad`),
  KEY `fk_mov_un_usuario` (`id_usuario`),
  KEY `fk_mov_un_servicio` (`id_servicio`),
  KEY `idx_mov_un_fecha` (`fecha_movimiento`),
  KEY `idx_mov_un_trazabilidad` (`tipo_trazabilidad`),
  KEY `idx_movimientos_unidades_id_centro` (`id_centro`),
  CONSTRAINT `fk_movimientos_unidades_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `notificaciones`
CREATE TABLE IF NOT EXISTS `notificaciones` (
  `id_notificacion` int(11) NOT NULL AUTO_INCREMENT,
  `id_usuario` int(11) DEFAULT NULL,
  `rol_destino` varchar(50) DEFAULT NULL,
  `tipo` varchar(50) NOT NULL,
  `titulo` varchar(150) NOT NULL,
  `mensaje` text NOT NULL,
  `leido` tinyint(1) DEFAULT 0,
  `estado_resolucion` enum('pendiente','resuelta') NOT NULL DEFAULT 'pendiente',
  `modulo_destino` varchar(64) DEFAULT NULL,
  `id_relacionado` int(11) DEFAULT NULL,
  `fecha_creacion` datetime DEFAULT current_timestamp(),
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `active_key_notif` varchar(191) GENERATED ALWAYS AS (if(`estado_resolucion` = 'pendiente',concat(coalesce(`modulo_destino`,'general'),'_',coalesce(`id_relacionado`,0),'_',`tipo`),NULL)) STORED,
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_notificacion`),
  UNIQUE KEY `idx_unique_active_notif` (`active_key_notif`),
  KEY `id_usuario` (`id_usuario`),
  KEY `rol_destino` (`rol_destino`),
  KEY `leido` (`leido`),
  KEY `idx_notifs_resolucion_modulo` (`estado_resolucion`,`modulo_destino`,`id_relacionado`),
  KEY `idx_notifs_usuario_rol` (`id_usuario`,`rol_destino`),
  KEY `idx_notifs_fecha` (`fecha_creacion`),
  KEY `idx_notif_perf_lookup` (`id_usuario`,`rol_destino`,`estado_resolucion`,`fecha_creacion`),
  KEY `idx_notif_modulo_rel` (`modulo_destino`,`id_relacionado`,`estado_resolucion`),
  KEY `idx_notificaciones_id_centro` (`id_centro`),
  KEY `idx_notificaciones_centro_fecha_crea` (`id_centro`,`fecha_creacion`),
  CONSTRAINT `fk_notificaciones_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `notification_queue`
CREATE TABLE IF NOT EXISTS `notification_queue` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `notification_id` int(11) DEFAULT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `rol_destino` varchar(50) DEFAULT NULL,
  `titulo` varchar(255) NOT NULL,
  `mensaje` text NOT NULL,
  `payload_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload_json`)),
  `estado` enum('pendiente','enviado','error','cancelado') NOT NULL DEFAULT 'pendiente',
  `intentos` int(11) NOT NULL DEFAULT 0,
  `error_msg` text DEFAULT NULL,
  `fecha_creacion` datetime DEFAULT current_timestamp(),
  `fecha_envio` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_estado` (`estado`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_notification_id` (`notification_id`),
  KEY `idx_nq_estado_intentos` (`estado`,`intentos`),
  KEY `idx_nq_centro_estado` (`id_centro`,`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `prestamos_herramientas`
CREATE TABLE IF NOT EXISTS `prestamos_herramientas` (
  `id_prestamo` int(11) NOT NULL AUTO_INCREMENT,
  `id_herramienta` int(11) NOT NULL,
  `id_empleado` int(11) DEFAULT NULL,
  `id_usuario_entrega` int(11) DEFAULT NULL,
  `id_usuario_recibe` int(11) DEFAULT NULL,
  `fecha_prestamo` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_devolucion` timestamp NULL DEFAULT NULL,
  `estado` enum('prestada','devuelta','danada','extraviada','recuperada','repuesta','reparada','disponible') NOT NULL DEFAULT 'prestada',
  `observaciones_prestamo` text DEFAULT NULL,
  `observaciones_devolucion` text DEFAULT NULL,
  `id_centro` int(10) unsigned NOT NULL,
  `id_grupo_prestamo` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id_prestamo`),
  KEY `fk_prestamo_herramienta` (`id_herramienta`),
  KEY `fk_prestamo_empleado` (`id_empleado`),
  KEY `fk_prestamo_usuario_entrega` (`id_usuario_entrega`),
  KEY `fk_prestamo_usuario_recibe` (`id_usuario_recibe`),
  KEY `idx_qw_prestamos_estado` (`estado`),
  KEY `fk_prestamos_herramientas_centro` (`id_centro`),
  KEY `idx_id_grupo_prestamo` (`id_grupo_prestamo`),
  CONSTRAINT `fk_prestamos_herramientas_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `proveedores`
CREATE TABLE IF NOT EXISTS `proveedores` (
  `id_proveedor` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(120) NOT NULL,
  `telefono` varchar(20) DEFAULT NULL,
  `direccion` varchar(150) DEFAULT NULL,
  `descripcion` text DEFAULT NULL,
  `estado` enum('activo','inactivo') NOT NULL DEFAULT 'activo',
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id_proveedor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `push_logs`
CREATE TABLE IF NOT EXISTS `push_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `id_centro` int(11) DEFAULT NULL,
  `id_notificacion` int(11) DEFAULT NULL,
  `token` varchar(500) DEFAULT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload`)),
  `respuesta` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`respuesta`)),
  `estado` enum('exito','error') NOT NULL DEFAULT 'exito',
  `modo_despacho` varchar(30) DEFAULT 'real',
  `error` text DEFAULT NULL,
  `fecha` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_fecha` (`fecha`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla: `refacciones`
CREATE TABLE IF NOT EXISTS `refacciones` (
  `id_refaccion` int(11) NOT NULL AUTO_INCREMENT,
  `id_categoria_refaccion` int(11) DEFAULT NULL,
  `id_proveedor` int(11) DEFAULT NULL,
  `nombre` varchar(120) NOT NULL,
  `numero_parte` varchar(100) DEFAULT NULL,
  `marca` varchar(100) DEFAULT NULL,
  `numero_interno` varchar(100) DEFAULT NULL,
  `descripcion` text DEFAULT NULL,
  `ubicacion` varchar(100) DEFAULT NULL,
  `unidad_medida` varchar(20) NOT NULL DEFAULT 'pz',
  `stock_actual` decimal(10,2) NOT NULL DEFAULT 0.00,
  `stock_minimo` decimal(10,2) NOT NULL DEFAULT 0.00,
  `costo_unitario` decimal(12,2) NOT NULL DEFAULT 0.00,
  `estado` enum('activa','inactiva') NOT NULL DEFAULT 'activa',
  `foto` varchar(255) DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_actualizacion` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_refaccion`),
  KEY `fk_refaccion_categoria` (`id_categoria_refaccion`),
  KEY `fk_refaccion_proveedor` (`id_proveedor`),
  KEY `idx_refacciones_nombre` (`nombre`),
  KEY `idx_refacciones_numero_parte` (`numero_parte`),
  KEY `idx_refacciones_marca` (`marca`),
  KEY `idx_qw_refacciones_stock` (`stock_actual`),
  KEY `idx_refacciones_id_centro` (`id_centro`),
  KEY `idx_refacciones_centro_estado` (`id_centro`,`estado`),
  KEY `idx_refacciones_centro_fecha_reg` (`id_centro`,`fecha_registro`),
  CONSTRAINT `fk_refacciones_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `servicio_empleados`
CREATE TABLE IF NOT EXISTS `servicio_empleados` (
  `id_servicio_empleado` int(11) NOT NULL AUTO_INCREMENT,
  `id_servicio` int(11) NOT NULL,
  `id_empleado` int(11) NOT NULL,
  `observaciones` varchar(255) DEFAULT NULL,
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_servicio_empleado`),
  UNIQUE KEY `uk_servicio_empleado` (`id_servicio`,`id_empleado`),
  KEY `idx_se_servicio` (`id_servicio`),
  KEY `idx_se_empleado` (`id_empleado`),
  KEY `idx_se_centro` (`id_centro`),
  CONSTRAINT `fk_servicio_empleados_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `servicio_refacciones`
CREATE TABLE IF NOT EXISTS `servicio_refacciones` (
  `id_servicio_refaccion` int(11) NOT NULL AUTO_INCREMENT,
  `id_servicio` int(11) NOT NULL,
  `id_refaccion` int(11) NOT NULL,
  `cantidad_usada` decimal(10,2) NOT NULL,
  `unidad_original` varchar(20) DEFAULT NULL,
  `cantidad_original` decimal(12,2) DEFAULT NULL,
  `precio_unitario` decimal(12,2) NOT NULL DEFAULT 0.00,
  `subtotal` decimal(12,2) NOT NULL DEFAULT 0.00,
  `observaciones` text DEFAULT NULL,
  PRIMARY KEY (`id_servicio_refaccion`),
  KEY `fk_sr_servicio` (`id_servicio`),
  KEY `fk_sr_refaccion` (`id_refaccion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `servicios_mecanicos`
CREATE TABLE IF NOT EXISTS `servicios_mecanicos` (
  `id_servicio` int(11) NOT NULL AUTO_INCREMENT,
  `id_unidad` int(11) DEFAULT NULL,
  `id_usuario` int(11) DEFAULT NULL,
  `fecha_servicio` date NOT NULL,
  `concepto` varchar(150) NOT NULL,
  `tipo_mantenimiento` enum('preventivo','correctivo','predictivo') NOT NULL DEFAULT 'preventivo',
  `horas_trabajo` decimal(10,2) DEFAULT NULL,
  `kilometraje` int(11) DEFAULT NULL,
  `lectura_control` varchar(255) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `costo` decimal(10,2) DEFAULT NULL,
  `costo_mano_obra` decimal(12,2) DEFAULT NULL,
  `costo_refacciones` decimal(12,2) DEFAULT NULL,
  `costo_total` decimal(12,2) DEFAULT NULL,
  `proximo_servicio_horas` decimal(10,2) DEFAULT NULL,
  `proximo_servicio_km` int(11) DEFAULT NULL,
  `proximo_servicio_fecha` date DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_actualizacion` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_servicio`),
  KEY `fk_servicio_unidad` (`id_unidad`),
  KEY `fk_servicio_usuario` (`id_usuario`),
  KEY `idx_qw_servicios_fecha` (`fecha_servicio`),
  KEY `idx_servicios_mecanicos_id_centro` (`id_centro`),
  KEY `idx_servicios_mecanicos_centro_fecha_reg` (`id_centro`,`fecha_registro`),
  CONSTRAINT `fk_servicios_mecanicos_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `sesiones`
CREATE TABLE IF NOT EXISTS `sesiones` (
  `id_sesion` int(11) NOT NULL AUTO_INCREMENT,
  `id_usuario` int(11) NOT NULL,
  `token` varchar(128) NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `navegador` text DEFAULT NULL,
  `fecha_creacion` datetime NOT NULL DEFAULT current_timestamp(),
  `fecha_expiracion` datetime NOT NULL,
  `id_centro_activo` int(11) DEFAULT NULL,
  `estado` enum('activa','cerrada','expirada') NOT NULL DEFAULT 'activa',
  PRIMARY KEY (`id_sesion`),
  UNIQUE KEY `token` (`token`),
  KEY `fk_sesion_usuario` (`id_usuario`),
  KEY `idx_qw_sesiones_fecha` (`fecha_expiracion`),
  KEY `idx_qw_sesiones_token` (`token`),
  KEY `idx_sesiones_centro_activo` (`id_centro_activo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `unidad_refaccion`
CREATE TABLE IF NOT EXISTS `unidad_refaccion` (
  `id_unidad_refaccion` int(11) NOT NULL AUTO_INCREMENT,
  `id_unidad` int(11) NOT NULL,
  `id_refaccion` int(11) NOT NULL,
  `observaciones` text DEFAULT NULL,
  PRIMARY KEY (`id_unidad_refaccion`),
  UNIQUE KEY `uk_unidad_refaccion` (`id_unidad`,`id_refaccion`),
  KEY `fk_ur_refaccion` (`id_refaccion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `unidades`
CREATE TABLE IF NOT EXISTS `unidades` (
  `id_unidad` int(11) NOT NULL AUTO_INCREMENT,
  `nombre_unidad` varchar(100) NOT NULL,
  `numero_economico` varchar(50) DEFAULT NULL,
  `placas` varchar(30) DEFAULT NULL,
  `modelo` varchar(80) DEFAULT NULL,
  `marca` varchar(80) DEFAULT NULL,
  `tipo_unidad` enum('revolvedora','camion','camioneta','maquinaria','otro') NOT NULL DEFAULT 'otro',
  `tipo_control` enum('horas','kilometraje','tiempo','mixto') NOT NULL DEFAULT 'tiempo',
  `intervalo_horas` int(11) DEFAULT NULL,
  `intervalo_km` int(11) DEFAULT NULL,
  `intervalo_dias` int(11) DEFAULT NULL,
  `horas_actuales` decimal(12,2) DEFAULT NULL,
  `motor` varchar(100) DEFAULT NULL,
  `numero_motor` varchar(100) DEFAULT NULL,
  `descripcion` text DEFAULT NULL,
  `estado` enum('activa','inactiva','en_mantenimiento','fuera_servicio') NOT NULL DEFAULT 'activa',
  `foto` varchar(255) DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `fecha_actualizacion` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `id_centro` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_unidad`),
  KEY `idx_unidades_nombre` (`nombre_unidad`),
  KEY `idx_unidades_placas` (`placas`),
  KEY `idx_unidades_numero_economico` (`numero_economico`),
  KEY `idx_qw_unidades_estado` (`estado`),
  KEY `idx_unidades_id_centro` (`id_centro`),
  KEY `idx_unidades_centro_estado` (`id_centro`,`estado`),
  KEY `idx_unidades_centro_fecha_reg` (`id_centro`,`fecha_registro`),
  CONSTRAINT `fk_unidades_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tabla: `usuarios`
CREATE TABLE IF NOT EXISTS `usuarios` (
  `id_usuario` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  `usuario` varchar(50) NOT NULL,
  `correo` varchar(100) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `rol` enum('nube','administrador_sistema','administrador','mecanico') NOT NULL DEFAULT 'mecanico',
  `estado` enum('activo','inactivo') NOT NULL DEFAULT 'activo',
  `suspendido_por_centro` tinyint(1) DEFAULT 0,
  `foto_perfil` varchar(255) DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT current_timestamp(),
  `id_centro` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id_usuario`),
  UNIQUE KEY `usuario` (`usuario`),
  KEY `idx_usuarios_id_centro` (`id_centro`),
  KEY `idx_usuarios_centro_estado` (`id_centro`,`estado`),
  KEY `idx_usuarios_centro_fecha_reg` (`id_centro`,`fecha_registro`),
  CONSTRAINT `fk_usuarios_centro` FOREIGN KEY (`id_centro`) REFERENCES `centros` (`id_centro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- TRIGGERS OPERATIVOS (SIN CLÁUSULA DEFINER PARA COMPATIBILIDAD UNIVERSAL)
-- ============================================================================

DELIMITER $$

DROP TRIGGER IF EXISTS `trg_movimientos_herramientas_before_insert`$$
CREATE TRIGGER `trg_movimientos_herramientas_before_insert` BEFORE INSERT ON `movimientos_herramientas` FOR EACH ROW
BEGIN
        DECLARE h_nom VARCHAR(120);
        DECLARE h_cod VARCHAR(30);
        DECLARE h_marca VARCHAR(80);
        DECLARE h_medida VARCHAR(50);
        DECLARE h_est VARCHAR(50);
        DECLARE h_ub VARCHAR(100);
        DECLARE h_costo DECIMAL(12,2);
        DECLARE h_emp VARCHAR(150);
        DECLARE usr_nom VARCHAR(100);
        DECLARE usr_rol VARCHAR(50);
        
        IF NEW.id_herramienta IS NOT NULL THEN
            SELECT 
                h.nombre,
                CONCAT('HR-', LPAD(h.id_herramienta, 3, '0')),
                h.marca,
                h.medida,
                h.estado,
                h.ubicacion,
                h.costo,
                (SELECT e.nombre FROM empleados e WHERE e.id_empleado = (
                    SELECT hae.id_empleado FROM herramientas_asignadas_empleados hae WHERE hae.id_herramienta = h.id_herramienta LIMIT 1
                ))
            INTO 
                h_nom, h_cod, h_marca, h_medida, h_est, h_ub, h_costo, h_emp
            FROM herramientas h
            WHERE h.id_herramienta = NEW.id_herramienta;

            SET NEW.nombre_herramienta = COALESCE(NEW.nombre_herramienta, h_nom);
            SET NEW.codigo_herramienta = COALESCE(NEW.codigo_herramienta, h_cod);
            SET NEW.marca = COALESCE(NEW.marca, h_marca);
            SET NEW.medida = COALESCE(NEW.medida, h_medida);
            SET NEW.estado_herramienta = COALESCE(NEW.estado_herramienta, h_est);
            SET NEW.ubicacion = COALESCE(NEW.ubicacion, h_ub);
            SET NEW.costo = COALESCE(NEW.costo, h_costo);
            SET NEW.empleado_assigned = COALESCE(NEW.empleado_assigned, h_emp);
        END IF;
        
        IF NEW.id_usuario IS NOT NULL THEN
            SELECT nombre, rol INTO usr_nom, usr_rol FROM usuarios WHERE id_usuario = NEW.id_usuario;
            SET NEW.nombre_usuario = COALESCE(NEW.nombre_usuario, usr_nom);
            SET NEW.rol_usuario = COALESCE(NEW.rol_usuario, usr_rol);
        END IF;
    END$$

DROP TRIGGER IF EXISTS `trg_movimientos_mantenimientos_before_insert`$$
CREATE TRIGGER `trg_movimientos_mantenimientos_before_insert` BEFORE INSERT ON `movimientos_mantenimientos` FOR EACH ROW
BEGIN
        DECLARE s_concepto VARCHAR(255);
        DECLARE s_tipo VARCHAR(50);
        DECLARE s_costo DECIMAL(12,2);
        DECLARE s_u_id INT;
        DECLARE u_nom VARCHAR(100);
        DECLARE u_eco VARCHAR(50);
        DECLARE u_placas VARCHAR(30);
        DECLARE r_nom VARCHAR(150);
        DECLARE usr_nom VARCHAR(100);
        DECLARE usr_rol VARCHAR(50);
        
        IF NEW.id_mantenimiento IS NOT NULL THEN
            SELECT s.concepto, s.tipo_mantenimiento, s.costo_total, s.id_unidad, u.nombre_unidad, u.numero_economico, u.placas, usr.nombre
            INTO s_concepto, s_tipo, s_costo, s_u_id, u_nom, u_eco, u_placas, r_nom
            FROM servicios_mecanicos s
            LEFT JOIN unidades u ON s.id_unidad = u.id_unidad
            LEFT JOIN usuarios usr ON s.id_usuario = usr.id_usuario
            WHERE s.id_servicio = NEW.id_mantenimiento
            LIMIT 1;
            
            IF s_u_id IS NOT NULL THEN
                IF NEW.id_unidad IS NULL THEN
                    SET NEW.id_unidad = s_u_id;
                END IF;
                SET NEW.concepto = COALESCE(NEW.concepto, s_concepto);
                SET NEW.tipo_mantenimiento = COALESCE(NEW.tipo_mantenimiento, s_tipo);
                SET NEW.responsable = COALESCE(NEW.responsable, r_nom);
                SET NEW.costo_total = COALESCE(NEW.costo_total, s_costo);
                SET NEW.nombre_unidad = COALESCE(NEW.nombre_unidad, u_nom);
                SET NEW.numero_economico = COALESCE(NEW.numero_economico, u_eco);
                SET NEW.placas = COALESCE(NEW.placas, u_placas);
            END IF;
        END IF;
        
        IF NEW.id_usuario IS NOT NULL THEN
            SELECT nombre, rol INTO usr_nom, usr_rol FROM usuarios WHERE id_usuario = NEW.id_usuario;
            SET NEW.nombre_usuario = COALESCE(NEW.nombre_usuario, usr_nom);
            SET NEW.rol_usuario = COALESCE(NEW.rol_usuario, usr_rol);
        END IF;
    END$$

DROP TRIGGER IF EXISTS `trg_movimientos_refacciones_before_insert`$$
CREATE TRIGGER `trg_movimientos_refacciones_before_insert` BEFORE INSERT ON `movimientos_refacciones` FOR EACH ROW
BEGIN
        DECLARE ref_nombre VARCHAR(120);
        DECLARE ref_parte VARCHAR(100);
        DECLARE ref_marca VARCHAR(100);
        DECLARE ref_ubicacion VARCHAR(100);
        DECLARE ref_minimo INT;
        DECLARE ref_compat VARCHAR(255);
        
        DECLARE u_nom VARCHAR(100);
        DECLARE u_eco VARCHAR(50);
        DECLARE u_placas VARCHAR(30);
        
        DECLARE usr_nom VARCHAR(100);
        DECLARE usr_rol VARCHAR(50);
        
        IF NEW.id_refaccion IS NOT NULL THEN
            SELECT nombre, numero_parte, marca, ubicacion, stock_minimo 
            INTO ref_nombre, ref_parte, ref_marca, ref_ubicacion, ref_minimo
            FROM refacciones
            WHERE id_refaccion = NEW.id_refaccion;
            
            SELECT GROUP_CONCAT(u.nombre_unidad SEPARATOR ', ')
            INTO ref_compat
            FROM unidad_refaccion ur
            JOIN unidades u ON ur.id_unidad = u.id_unidad
            WHERE ur.id_refaccion = NEW.id_refaccion;
            
            IF NEW.nombre_refaccion IS NULL THEN
                SET NEW.nombre_refaccion = ref_nombre;
            END IF;
            IF NEW.numero_parte IS NULL THEN
                SET NEW.numero_parte = ref_parte;
            END IF;
            IF NEW.marca IS NULL THEN
                SET NEW.marca = ref_marca;
            END IF;
            IF NEW.ubicacion IS NULL THEN
                SET NEW.ubicacion = ref_ubicacion;
            END IF;
            IF NEW.stock_minimo IS NULL THEN
                SET NEW.stock_minimo = ref_minimo;
            END IF;
            IF NEW.compatibilidad IS NULL THEN
                SET NEW.compatibilidad = ref_compat;
            END IF;
        END IF;
        
        IF NEW.id_unidad IS NOT NULL THEN
            SELECT nombre_unidad, numero_economico, placas
            INTO u_nom, u_eco, u_placas
            FROM unidades
            WHERE id_unidad = NEW.id_unidad;
            
            SET NEW.nombre_unidad = COALESCE(NEW.nombre_unidad, u_nom);
            SET NEW.numero_economico = COALESCE(NEW.numero_economico, u_eco);
            SET NEW.placas = COALESCE(NEW.placas, u_placas);
        END IF;
        
        IF NEW.id_usuario IS NOT NULL THEN
            SELECT nombre, rol INTO usr_nom, usr_rol FROM usuarios WHERE id_usuario = NEW.id_usuario;
            SET NEW.nombre_usuario = COALESCE(NEW.nombre_usuario, usr_nom);
            SET NEW.rol_usuario = COALESCE(NEW.rol_usuario, usr_rol);
        END IF;
    END$$

DROP TRIGGER IF EXISTS `trg_actualizar_stock_refaccion`$$
CREATE TRIGGER `trg_actualizar_stock_refaccion` AFTER INSERT ON `movimientos_refacciones` FOR EACH ROW
BEGIN
    IF NEW.tipo_movimiento = 'entrada' THEN
        UPDATE refacciones
        SET stock_actual = stock_actual + NEW.cantidad
        WHERE id_refaccion = NEW.id_refaccion;
    ELSEIF NEW.tipo_movimiento = 'salida' THEN
        UPDATE refacciones
        SET stock_actual = stock_actual - NEW.cantidad
        WHERE id_refaccion = NEW.id_refaccion;
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_movimientos_unidades_before_insert`$$
CREATE TRIGGER `trg_movimientos_unidades_before_insert` BEFORE INSERT ON `movimientos_unidades` FOR EACH ROW
BEGIN
        DECLARE u_nom VARCHAR(100);
        DECLARE u_eco VARCHAR(50);
        DECLARE u_placas VARCHAR(30);
        DECLARE u_mod VARCHAR(80);
        DECLARE u_marca VARCHAR(80);
        DECLARE u_ctrl VARCHAR(50);
        DECLARE u_est VARCHAR(50);
        DECLARE u_horas DECIMAL(12,2);
        DECLARE usr_nom VARCHAR(100);
        DECLARE usr_rol VARCHAR(50);
        
        IF NEW.id_unidad IS NOT NULL THEN
            SELECT nombre_unidad, numero_economico, placas, modelo, marca, tipo_control, estado, horas_actuales
            INTO u_nom, u_eco, u_placas, u_mod, u_marca, u_ctrl, u_est, u_horas
            FROM unidades
            WHERE id_unidad = NEW.id_unidad;
            
            SET NEW.nombre_unidad = COALESCE(u_nom, '');
            SET NEW.numero_economico = u_eco;
            SET NEW.placas = u_placas;
            SET NEW.modelo = u_mod;
            SET NEW.marca = u_marca;
            SET NEW.tipo_control = u_ctrl;
            SET NEW.estado_unidad = u_est;
            SET NEW.horas_actuales = u_horas;
        END IF;
        
        IF NEW.id_usuario IS NOT NULL THEN
            SELECT nombre, rol INTO usr_nom, usr_rol FROM usuarios WHERE id_usuario = NEW.id_usuario;
            SET NEW.nombre_usuario = COALESCE(NEW.nombre_usuario, usr_nom);
            SET NEW.rol_usuario = COALESCE(NEW.rol_usuario, usr_rol);
        END IF;
    END$$

DROP TRIGGER IF EXISTS `trg_herramienta_prestada`$$
CREATE TRIGGER `trg_herramienta_prestada` AFTER INSERT ON `prestamos_herramientas` FOR EACH ROW
BEGIN
                IF NEW.estado = 'prestada' THEN
                    UPDATE herramientas
                    SET estado = 'prestada'
                    WHERE id_herramienta = NEW.id_herramienta;
                END IF;
            END$$

DELIMITER ;

-- ============================================================================
-- DATOS MÍNIMOS DE ARRANQUE (PARA QUE EL SISTEMA FUNCIONE AL CLONAR)
-- ============================================================================
SET NAMES utf8mb4;

-- 1. Centro operativo inicial (requerido por las llaves foráneas id_centro)
INSERT INTO centros (id_centro, 
ombre, direccion, 	elefono, estado)
VALUES (1, 'Centro Operativo Principal', 'Sin dirección configurada', '0000000000', 'activo')
ON DUPLICATE KEY UPDATE 
ombre = VALUES(
ombre);

-- 2. Categorías iniciales básicas para formularios de herramientas y refacciones
INSERT IGNORE INTO categorias_herramientas (id_categoria_herramienta, 
ombre, descripcion) VALUES
    (1, 'Herramienta Manual', 'Llaves, dados, desarmadores y herramienta general'),
    (2, 'Equipo de Diagnóstico', 'Escáneres, multímetros e instrumentos de medición'),
    (3, 'Herramienta Eléctrica / Neumática', 'Taladros, esmeriladoras y pistolas de impacto');

INSERT IGNORE INTO categorias_refacciones (id_categoria_refaccion, 
ombre, descripcion) VALUES
    (1, 'Filtros y Lubricantes', 'Aceites, filtros de aire, aceite y combustible'),
    (2, 'Frenos y Suspensión', 'Balatas, tambores, amortiguadores y bujes'),
    (3, 'Sistema Eléctrico', 'Baterías, alternadores, sensores e iluminación');

-- 3. Usuario inicial de instalación (CAMBIAR CONTRASEÑA TRAS EL PRIMER INICIO DE SESIÓN)
--    Usuario:     admin
--    Correo:      admin@sigmurh.local
--    Contraseña:  Admin1234!
--    (También puedes crear otro administrador por consola con: php api/cli/crear_admin.php)
INSERT INTO usuarios (
ombre, usuario, correo, password_hash, ol, estado, id_centro)
VALUES (
    'Administrador Inicial',
    'admin',
    'admin@sigmurh.local',
    '$2y$10$h.ENVjjMw0251BE/nimAf.1iW.eo4sj11NrzmRdA58FkgqNb7dfnG',
    'administrador_sistema',
    'activo',
    1
)
ON DUPLICATE KEY UPDATE estado = 'activo';

SET FOREIGN_KEY_CHECKS = 1;
-- ============================================================================
-- FIN DEL SCRIPT DE ESTRUCTURA SIGMURH
-- ============================================================================
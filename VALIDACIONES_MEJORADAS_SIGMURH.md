# VALIDACIONES MEJORADAS — SIGMURH

**Rama de trabajo:** `feature/optimizacion-rendimiento` (sin merge a `main`)  
**Fecha:** 2026-12-04

---

## 1. Resumen de mejoras implementadas

Se reforzó la validación de datos de entrada y el manejo seguro de errores en el backend PHP (`api/`) sin alterar la estructura de MySQL, los contratos JSON consumidos por Flutter/Web, ni las integraciones de FCM o MongoDB.

### Mejoras transversales (`api/core/` y `api/config/`)
- **`api/core/request.php`**:
  - `requireFields()`: evita advertencias *Array to string conversion* cuando un campo llega como arreglo y detalla en `message` los campos obligatorios faltantes (manteniendo HTTP 422 y `data.errors`).
  - Nuevos helpers reutilizables:
    - `requirePositiveInt($value, string $fieldLabel)`
    - `optionalPositiveInt($value, string $fieldLabel)`
    - `requireNonNegativeNumber($value, string $fieldLabel, bool $allowZero = true)`
    - `optionalNonNegativeNumber($value, string $fieldLabel, float $default = 0.0, bool $allowZero = true)`
    - `optionalValidDate($value, string $fieldLabel, string $format = 'Y-m-d')`
    - `optionalValidDateTime($value, string $fieldLabel)`
- **`api/config/database.php`**:
  - Sanitización de respuestas HTTP 500 cuando falla la configuración o conexión a MySQL: los detalles técnicos (`host`, `port`, `dbname`, perfil y mensaje PDO) se registran únicamente en `error_log`, devolviendo al cliente un mensaje claro y seguro.

### Sanitización de errores en endpoints
- **`api/services/auth/login.php`**: eliminada la exposición de `$e->getMessage()` en `RuntimeException` y `PDOException`.
- **`api/services/app_movil/get_activa.php`**: eliminada la exposición de `'Error SQL ...: ' . $e->getMessage()`.
- **`api/services/categorias/listar_herramientas.php`**: eliminada la exposición de `'Error SQL ...: ' . $e->getMessage()`.
- **`api/services/centros/publicos.php`**: eliminada la exposición de `'Error SQL ...: ' . $e->getMessage()`.
- **`api/services/app_movil/prestamo_rapido.php`**: validación de `id_herramienta` e `id_empleado` como enteros positivos y separación de `PDOException` (respuesta genérica 500 + `error_log`) respecto a excepciones de dominio.
- **`api/services/servicios_mecanicos/editar.php`**: separación de `PDOException` respecto a `Exception` para evitar filtrar errores SQL al cliente.

### Validación de formularios y tipos por módulo
- **Refacciones** (`crear.php`, `editar.php`, `movimiento.php`):
  - Validación de `id_refaccion` e `id_categoria_refaccion` como enteros positivos.
  - Validación numérica no negativa para `stock_actual`, `stock_minimo`, `costo_unitario` y `cantidad` (rechazando negativos, texto no numérico o `0` en entradas/salidas).
  - Validación de `estado` contra `['activa', 'inactiva']` y saneamiento (`trim`) de `nombre`.
- **Herramientas** (`crear.php`, `editar.php`):
  - Validación de `id_herramienta` e `id_categoria_herramienta` como enteros positivos.
  - Validación numérica no negativa para `costo`/`precio`.
  - Validación de `fecha_registro` con `optionalValidDateTime()` y `trim` de `nombre`.
- **Préstamos** (`prestar.php`):
  - Validación de `id_herramienta` e `id_empleado` como enteros positivos.
  - Validación de `fecha_prestamo` en formato `Y-m-d` mediante `optionalValidDate()`.
- **Servicios mecánicos** (`crear.php`, `editar.php`):
  - Validación de `id_unidad` como entero positivo.
  - Validación de `fecha_servicio` y `proximo_servicio_fecha` en formato `Y-m-d`.
  - Validación numérica no negativa para `costo_mano_obra`, `costo_refacciones`, `costo_total`, `horas_trabajo`, `proximo_servicio_horas`, `kilometraje` y `proximo_servicio_km`.
- **Empleados** (`crear.php`, `editar.php`):
  - Validación de `id_empleado` e `id_unidad` como enteros positivos.
  - Validación de `estado` contra `['activo', 'inactivo']` y `trim` de `nombre`.
- **Usuarios** (`crear.php`, `actualizar.php`):
  - Validación de `estado` contra `['activo', 'inactivo']`.
  - Validación de `rol` contra `['nube', 'administrador_sistema', 'administrador', 'mecanico']` en creación por rol `nube`.
  - Validación de longitud mínima de contraseña (`>= 6`) cuando se envía una nueva contraseña en `actualizar.php`.

---

## 2. Relación de archivos modificados

1. `api/core/request.php`
2. `api/config/database.php`
3. `api/services/auth/login.php`
4. `api/services/app_movil/get_activa.php`
5. `api/services/app_movil/prestamo_rapido.php`
6. `api/services/categorias/listar_herramientas.php`
7. `api/services/centros/publicos.php`
8. `api/services/refacciones/crear.php`
9. `api/services/refacciones/editar.php`
10. `api/services/refacciones/movimiento.php`
11. `api/services/herramientas/crear.php`
12. `api/services/herramientas/editar.php`
13. `api/services/prestamos/prestar.php`
14. `api/services/servicios_mecanicos/crear.php`
15. `api/services/servicios_mecanicos/editar.php`
16. `api/services/empleados/crear.php`
17. `api/services/empleados/editar.php`
18. `api/services/usuarios/crear.php`
19. `api/services/usuarios/actualizar.php`
20. `VALIDACIONES_MEJORADAS_SIGMURH.md` (nuevo)

---

## 3. Pruebas de validación ejecutadas

### Verificación sintáctica (`php -l`)
- Se ejecutó `php -l` sobre los **19 archivos PHP modificados** (`PHP 8.2.12`): **19/19 sin errores de sintaxis**.

### Pruebas automatizadas por CLI (`test_validaciones.php`)
- Resultado: **17/17 pruebas aprobadas (0 fallos)**.

---

## 4. Casos de error comprobados

| Caso probado | Comportamiento verificado |
|---|---|
| Campos obligatorios vacíos (`'   '`) o arreglo vacío (`[]`) | `requireFields()` responde HTTP 422 detallando los campos faltantes y sin emitir *warnings* de PHP. |
| IDs inválidos (`0`, `-5`, `3.14`, `'abc'`, `true`) | `requirePositiveInt()` rechaza con HTTP 422 y mensaje claro de entero positivo requerido. |
| IDs opcionales vacíos o `null` | `optionalPositiveInt()` devuelve `null` de forma segura. |
| Cantidades o costos negativos (`-10.5`) | `requireNonNegativeNumber()` rechaza con HTTP 422 (`no puede ser negativo`). |
| Texto no numérico en cantidades (`'abc'`) | `requireNonNegativeNumber()` rechaza con HTTP 422 (`valor numérico válido`). |
| Cantidad `0` cuando se exige valor positivo (`allowZero=false`) | `requireNonNegativeNumber()` rechaza con HTTP 422 (`debe ser mayor a cero`). |
| Fecha inválida de calendario (`2026-02-30`) o texto (`no-es-fecha`) | `optionalValidDate()` / `optionalValidDateTime()` rechazan con HTTP 422 antes de llegar a MySQL. |
| Valor fuera de catálogo (`estado = 'borrado'`) | `allowedValue()` rechaza con HTTP 422 indicando los valores permitidos. |
| Fallo de configuración/conexión en `Database::getConnection()` | Respuesta JSON 500 sanitizada sin exponer `host`, `port`, `dbname`, `secrets.php` ni trazas SQL. |

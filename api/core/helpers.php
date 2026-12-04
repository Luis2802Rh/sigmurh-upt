<?php
/**
 * Verifica que un centro operativo exista en la tabla centros.
 * Utilizada para garantizar que los usuarios locales (administrador/mecanico)
 * únicamente se vinculen a centros existentes.
 *
 * @param PDO $pdo
 * @param int $id_centro
 * @return bool
 */
function centroExiste(PDO $pdo, int $id_centro): bool
{
    if ($id_centro <= 0) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM centros WHERE id_centro = :id LIMIT 1");
    $stmt->execute([':id' => $id_centro]);
    return (bool)$stmt->fetchColumn();
}

function normalizeEmptyToNull($value)
{
    if ($value === null) {
        return null;
    }

    if (is_string($value) && trim($value) === '') {
        return null;
    }

    return $value;
}

function buildLikeQuery(string $q): string
{
    return '%' . trim($q) . '%';
}

function allowedValue(string $value, array $allowed, string $fieldName): void
{
    if (!in_array($value, $allowed, true)) {
        errorResponse("Valor no válido para {$fieldName}.", 422, [
            'permitidos' => $allowed,
            'recibido' => $value,
        ]);
    }
}

/**
 * Catálogo canónico de unidades de medida del módulo Refacciones.
 * stock_actual y stock_minimo siempre se expresan en la unidad_medida de la refacción.
 */
const UNIDADES_MEDIDA_VALIDAS = ['pz', 'ml', 'L', 'g', 'kg'];

/**
 * Normaliza y valida una unidad de medida contra el catálogo canónico
 * (pz, ml, L, g, kg). Devuelve el código canónico o responde 422 si es inválida.
 */
function validarUnidadMedida(?string $unit): string
{
    $canonica = normalizeUnit((string)($unit ?? 'pz'));
    if (!in_array($canonica, UNIDADES_MEDIDA_VALIDAS, true)) {
        errorResponse("Unidad de medida no soportada: '{$unit}'.", 422, [
            'permitidos' => UNIDADES_MEDIDA_VALIDAS,
            'recibido' => $unit,
        ]);
    }
    return $canonica;
}

/**
 * Carga los secretos locales (api/config/secrets.php, NO versionado) una sola vez.
 */
function loadLocalSecrets(): array
{
    static $secrets = null;
    if ($secrets === null) {
        $secrets = [];
        $secretsFile = __DIR__ . '/../config/secrets.php';
        if (is_file($secretsFile)) {
            $loaded = require $secretsFile;
            if (is_array($loaded)) {
                $secrets = $loaded;
            }
        }
    }
    return $secrets;
}

/**
 * Lee un secreto con precedencia: variable de entorno >> api/config/secrets.php.
 * Devuelve '' si no está configurado (sin valores por defecto hardcodeados).
 */
function getStoredSecret(string $key): string
{
    $envValue = getenv($key);
    if ($envValue !== false && $envValue !== '') {
        return $envValue;
    }
    $secrets = loadLocalSecrets();
    if (!empty($secrets[$key]) && is_string($secrets[$key])) {
        return $secrets[$key];
    }
    return '';
}

/**
 * Secreto HMAC actual para tokens de refresco.
 *
 * Precedencia (obligatoria, sin fallback hardcodeado):
 *   1) Variable de entorno SIGMURH_REFRESH_SECRET.
 *   2) api/config/secrets.php -> ['SIGMURH_REFRESH_SECRET'].
 *
 * Si no está configurado el login/refresh fallan de forma controlada en lugar
 * de firmar tokens con un secreto conocido públicamente. Rotación en dos fases:
 *   1. Defina SIGMURH_REFRESH_SECRET (nuevo).
 *   2. Deje SIGMURH_REFRESH_SECRET_LEGACY con el valor anterior para no
 *      invalidar sesiones viejas.
 *   3. Cuando todas las sesiones se hayan renovado, elimine _LEGACY.
 *
 * @throws RuntimeException Si no hay secreto configurado.
 */
function getRefreshSecret(): string
{
    $secret = getStoredSecret('SIGMURH_REFRESH_SECRET');
    if ($secret !== '') {
        return $secret;
    }

    // Si no se configuró manualmente en `api/config/secrets.php` o `.env`,
    // se genera una clave aleatoria única local por instalación (guardada en `api/logs/.refresh_secret.key`,
    // directorio bloqueado por `.htaccess` e ignorado en `.gitignore`), evitando exponer secretos fijos en GitHub.
    $localKeyFile = dirname(__DIR__) . '/logs/.refresh_secret.key';
    if (@is_file($localKeyFile)) {
        $stored = trim((string)@file_get_contents($localKeyFile));
        if (strlen($stored) >= 32) {
            return $stored;
        }
    }

    $generated = bin2hex(random_bytes(32));
    $logDir = dirname($localKeyFile);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }
    if (@file_put_contents($localKeyFile, $generated, LOCK_EX) !== false) {
        return $generated;
    }

    throw new RuntimeException(
        'Defina SIGMURH_REFRESH_SECRET en api/config/secrets.php o conceda permisos de escritura a api/logs/.'
    );
}

/**
 * Secreto anterior (transición) para validar refresh tokens emitidos antes de la rotación.
 */
function getLegacyRefreshSecret(): ?string
{
    $legacy = getStoredSecret('SIGMURH_REFRESH_SECRET_LEGACY');
    return $legacy !== '' ? $legacy : null;
}

function generateToken(): string
{
    return bin2hex(random_bytes(32));
}

function generateRefreshToken(string $token, string $id_usuario): string
{
    $secret = getRefreshSecret();
    $data = "$id_usuario:$token";
    $signature = hash_hmac('sha256', $data, $secret);
    return base64_encode("$data:$signature");
}

function validateRefreshToken(string $refreshToken): ?array
{
    $decoded = base64_decode($refreshToken, true);
    if (!$decoded || substr_count($decoded, ':') !== 2) {
        return null;
    }
    list($id_usuario, $token, $signature) = explode(':', $decoded);

    // Validar contra el secreto actual y, en su caso, el legacy (rotación en 2 fases).
    $candidates = [];
    try {
        $candidates[] = getRefreshSecret();
    } catch (RuntimeException $e) {
        // Sin secreto configurado: no firmar ni validar nada.
        return null;
    }
    $legacy = getLegacyRefreshSecret();
    if ($legacy !== null) {
        $candidates[] = $legacy;
    }

    foreach ($candidates as $secret) {
        $expectedSignature = hash_hmac('sha256', "$id_usuario:$token", $secret);
        if (hash_equals($expectedSignature, $signature)) {
            return ['id_usuario' => $id_usuario, 'token' => $token];
        }
    }
    return null;
}

function validateUploadedImage(array $file, int $maxSize = 5242880): string
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Error al subir la imagen. Código de error PHP: ' . $file['error']);
    }

    if ($file['size'] > $maxSize) {
        throw new Exception('El archivo excede el límite de tamaño permitido de 5MB.');
    }

    $origName = $file['name'];
    if (preg_match('/\.[a-zA-Z0-9]+\.[a-zA-Z0-9]+$/', $origName)) {
        throw new Exception('No se permiten archivos con doble extensión.');
    }

    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowedExts, true)) {
        throw new Exception('Extensión de archivo no permitida. Solo se permiten imágenes JPG, JPEG, PNG o WEBP.');
    }

    $tmpPath = $file['tmp_name'];
    if (!file_exists($tmpPath)) {
        throw new Exception('Archivo temporal no encontrado.');
    }

    $imageInfo = @getimagesize($tmpPath);
    if ($imageInfo === false) {
        throw new Exception('El archivo no es una imagen válida o está dañado.');
    }

    $realMime = $imageInfo['mime'];
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($realMime, $allowedMimes, true)) {
        throw new Exception('El contenido del archivo no corresponde a una imagen válida.');
    }

    return $ext;
}

// ──────────────────────────────────────────────────────────────
// Utilidades compartidas (FASE 6): herramientas, préstamos, centros
// ──────────────────────────────────────────────────────────────

/**
 * Normaliza el costo de una herramienta desde el payload de entrada.
 * Precedencia: 'precio' > 'costo'. Nunca negativo.
 */
function normalizarCostoHerramienta(array $data): float
{
    return max(0, floatval($data['precio'] ?? $data['costo'] ?? 0));
}

/**
 * Normaliza un campo que puede llegar como arreglo, JSON o CSV a IDs enteros positivos únicos.
 */
function normalizarListaIds($rawIds): array
{
    if ($rawIds === null || $rawIds === '') {
        return [];
    }

    if (is_string($rawIds)) {
        $decoded = json_decode($rawIds, true);
        $rawIds = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $rawIds)));
    }

    if (!is_array($rawIds)) {
        $rawIds = [$rawIds];
    }

    $ids = [];
    foreach ($rawIds as $id) {
        $val = (int)$id;
        if ($val > 0 && !in_array($val, $ids, true)) {
            $ids[] = $val;
        }
    }
    return $ids;
}

/**
 * Reserva durante pocos segundos una huella de operación para absorber dobles POST accidentales.
 */
function reservarOperacionReciente(string $namespace, array $payload, int $ttlSeconds = 10): ?string
{
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sigmurh_recent_ops';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $namespace = preg_replace('/[^a-zA-Z0-9_-]/', '_', $namespace);
    $fingerprint = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $file = $dir . DIRECTORY_SEPARATOR . $namespace . '_' . $fingerprint . '.lock';

    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $createdAt = $raw !== false ? (int)$raw : @filemtime($file);
        if ($createdAt > 0 && (time() - $createdAt) < $ttlSeconds) {
            return $file;
        }
    }

    @file_put_contents($file, (string)time(), LOCK_EX);
    return null;
}

/**
 * Sube la foto de una herramienta (multipart/CLI) y devuelve la ruta relativa almacenable.
 * En caso de error llama a errorResponse(..., 500). Lanza Exception si el archivo no es válido.
 */
function subirImagenHerramienta(array $file): string
{
    $ext = validateUploadedImage($file);

    $uploadDir = __DIR__ . '/../../uploads/herramientas/';
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0777, true)) {
            errorResponse('Error al crear directorio de subida.', 500);
        }
    }

    $fileName = 'foto_herramienta_' . uniqid() . '.' . $ext;
    $targetPath = $uploadDir . $fileName;
    $moved = (php_sapi_name() === 'cli') ? file_put_contents($targetPath, 'mock_image_content') : move_uploaded_file($file['tmp_name'], $targetPath);
    if (!$moved) {
        errorResponse('No se pudo guardar la imagen de la herramienta.', 500);
    }
    return 'uploads/herramientas/' . $fileName;
}

/**
 * Valida que una ruta relativa de archivo multimedia pertenezca estrictamente a uploads/
 * y no contenga secuencias de path traversal o esquemas peligrosos.
 */
function validarRutaUploadRelativa(?string $rutaRelativa): ?string
{
    if ($rutaRelativa === null) {
        return null;
    }
    $clean = str_replace('\\', '/', trim($rutaRelativa));
    if ($clean === '' || strpos($clean, "\0") !== false || strpos($clean, '..') !== false) {
        return null;
    }
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $clean)) {
        return null;
    }
    $clean = ltrim($clean, '/');
    if (strncmp($clean, 'uploads/', 8) !== 0) {
        return null;
    }
    if (!preg_match('#^uploads/[a-zA-Z0-9_./-]+$#', $clean)) {
        return null;
    }
    return $clean;
}

/**
 * Elimina de forma segura un archivo ubicado estrictamente bajo uploads/.
 * Previene Path Traversal verificando la ruta canónica con realpath().
 * Devuelve true si existía y se eliminó.
 */
function eliminarArchivoRaiz(?string $rutaRelativa): bool
{
    $clean = validarRutaUploadRelativa($rutaRelativa);
    if ($clean === null) {
        return false;
    }
    $uploadsBase = realpath(__DIR__ . '/../../uploads');
    if ($uploadsBase === false) {
        return false;
    }
    $archivo = realpath(__DIR__ . '/../../' . $clean);
    if ($archivo === false || !is_file($archivo)) {
        return false;
    }
    $baseNorm = rtrim(str_replace('\\', '/', $uploadsBase), '/') . '/';
    $fileNorm = str_replace('\\', '/', $archivo);
    if (strncmp($fileNorm, $baseNorm, strlen($baseNorm)) !== 0) {
        return false;
    }
    $baseName = basename($archivo);
    if ($baseName === '.htaccess' || $baseName === '.gitkeep' || $baseName === 'index.html') {
        return false;
    }
    return @unlink($archivo);
}

/**
 * Elimina un archivo físico ÚNICAMENTE si ningún otro registro en BD lo sigue utilizando (ej. duplicados).
 */
function eliminarArchivoRaizSiSinUso(PDO $pdo, ?string $rutaRelativa): bool
{
    if (!$rutaRelativa) {
        return false;
    }

    try {
        // Verificar si alguna herramienta sigue usando esta foto
        $st1 = $pdo->prepare("SELECT COUNT(*) FROM herramientas WHERE foto = ?");
        $st1->execute([$rutaRelativa]);
        if ((int)$st1->fetchColumn() > 0) {
            return false; // La foto sigue en uso por otra herramienta
        }

        // Verificar refacciones
        $st2 = $pdo->prepare("SELECT COUNT(*) FROM refacciones WHERE foto = ?");
        $st2->execute([$rutaRelativa]);
        if ((int)$st2->fetchColumn() > 0) {
            return false; // La foto sigue en uso por una refacción
        }

        // Verificar unidades
        $st3 = $pdo->prepare("SELECT COUNT(*) FROM unidades WHERE foto = ?");
        $st3->execute([$rutaRelativa]);
        if ((int)$st3->fetchColumn() > 0) {
            return false; // La foto sigue en uso por una unidad
        }
    } catch (\Throwable $e) {
        // En caso de error de BD, ser conservador y no borrar el archivo físico
        return false;
    }

    return eliminarArchivoRaiz($rutaRelativa);
}

/**
 * Registra un movimiento de TRAZABILIDAD en movimientos_herramientas.
 * Params: id_herramienta, id_usuario, tipo_movimiento, tipo_trazabilidad,
 *         motivo, observaciones, id_centro, (opcional) id_empleado.
 */
function registrarMovimientoHerramienta(PDO $pdo, array $params): void
{
    $stmt = $pdo->prepare("
        INSERT INTO movimientos_herramientas
        (id_herramienta, id_usuario, id_empleado, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, id_centro)
        VALUES (:id_herramienta, :id_usuario, :id_empleado, :tipo_movimiento, :tipo_trazabilidad, :motivo, :observaciones, :id_centro)
    ");
    $stmt->execute([
        ':id_herramienta'    => $params['id_herramienta'],
        ':id_usuario'        => $params['id_usuario'],
        ':id_empleado'       => normalizeEmptyToNull($params['id_empleado'] ?? null),
        ':tipo_movimiento'   => $params['tipo_movimiento'],
        ':tipo_trazabilidad' => $params['tipo_trazabilidad'],
        ':motivo'            => $params['motivo'],
        ':observaciones'     => $params['observaciones'],
        ':id_centro'         => $params['id_centro']
    ]);
}

/**
 * Registra un movimiento en movimientos_empleados (bitácora de empleados).
 * Parámetros: id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta,
 *             tipo_movimiento, tipo_trazabilidad, motivo, observaciones,
 *             nombre_empleado, puesto, telefono, estado_empleado,
 *             nombre_herramienta, marca_herramienta, id_centro.
 */
function registrarMovimientoEmpleado(PDO $pdo, array $params): void
{
    $stmt = $pdo->prepare("
        INSERT INTO movimientos_empleados
        (id_empleado, id_usuario, nombre_usuario, rol_usuario, id_herramienta, tipo_movimiento, tipo_trazabilidad, motivo, observaciones, nombre_empleado, puesto, telefono, estado_empleado, nombre_herramienta, marca_herramienta, id_centro)
        VALUES (:id_empleado, :id_usuario, :nombre_usuario, :rol_usuario, :id_herramienta, :tipo_movimiento, :tipo_trazabilidad, :motivo, :observaciones, :nombre_empleado, :puesto, :telefono, :estado_empleado, :nombre_herramienta, :marca_herramienta, :id_centro)
    ");
    $stmt->execute([
        ':id_empleado'        => $params['id_empleado'],
        ':id_usuario'         => $params['id_usuario'],
        ':nombre_usuario'     => $params['nombre_usuario'],
        ':rol_usuario'        => $params['rol_usuario'],
        ':id_herramienta'     => $params['id_herramienta'],
        ':tipo_movimiento'    => $params['tipo_movimiento'],
        ':tipo_trazabilidad'  => $params['tipo_trazabilidad'],
        ':motivo'             => $params['motivo'],
        ':observaciones'      => $params['observaciones'],
        ':nombre_empleado'    => $params['nombre_empleado'],
        ':puesto'             => $params['puesto'],
        ':telefono'           => $params['telefono'],
        ':estado_empleado'    => $params['estado_empleado'],
        ':nombre_herramienta' => $params['nombre_herramienta'],
        ':marca_herramienta'  => $params['marca_herramienta'],
        ':id_centro'          => $params['id_centro']
    ]);
}

/** Snapshot de usuario autenticado para bitácoras (nombre, rol). */
function consultarSnapshotUsuario(PDO $pdo, int $idUsuario): array
{
    $stmt = $pdo->prepare("SELECT nombre, rol FROM usuarios WHERE id_usuario = ?");
    $stmt->execute([$idUsuario]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    return $fila ?: [];
}

/** Snapshot de empleado para bitácoras (nombre, puesto, telefono, estado). */
function consultarSnapshotEmpleado(PDO $pdo, int $idEmpleado): array
{
    $stmt = $pdo->prepare("SELECT nombre, puesto, telefono, estado FROM empleados WHERE id_empleado = ?");
    $stmt->execute([$idEmpleado]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    return $fila ?: [];
}

/** Snapshot de herramienta para bitácoras (nombre, marca). */
function consultarSnapshotHerramienta(PDO $pdo, int $idHerramienta): array
{
    $stmt = $pdo->prepare("SELECT nombre, marca FROM herramientas WHERE id_herramienta = ?");
    $stmt->execute([$idHerramienta]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    return $fila ?: [];
}

/** Nombre visible de un empleado (usa snapshot para evitar una query extra). */
function consultarNombreEmpleado(PDO $pdo, $idEmpleado): string
{
    $id = (int)$idEmpleado;
    if ($id <= 0) {
        return 'Desconocido';
    }
    $snap = consultarSnapshotEmpleado($pdo, $id);
    return !empty($snap['nombre']) ? $snap['nombre'] : 'Desconocido';
}

/** Nombre visible de una herramienta (usa snapshot para evitar una query extra). */
function consultarNombreHerramienta(PDO $pdo, $idHerramienta): string
{
    $snap = consultarSnapshotHerramienta($pdo, (int)$idHerramienta);
    return !empty($snap['nombre']) ? $snap['nombre'] : 'Herramienta';
}

/**
 * Requiere el rango de fechas 'fecha_inicio' y 'fecha_fin' para reportes.
 * Mismo mensaje/estado que los endpoints de reportes (422).
 * Devuelve [$fecha_inicio, $fecha_fin].
 */
function requireRangoFechas(): array
{
    $fechaInicio = getQueryParam('fecha_inicio');
    $fechaFin = getQueryParam('fecha_fin');

    if (!$fechaInicio || !$fechaFin) {
        errorResponse('Se requieren las fechas de inicio y fin.', 422);
    }

    return [$fechaInicio, $fechaFin];
}

/**
 * Normaliza el payload común de un centro (nombre, direccion, telefono, estado).
 * El rol/validaciones y mensajes de error se conservan en los endpoints.
 */
function normalizarDatosCentro(array $inputData): array
{
    $estado = $inputData['estado'] ?? 'activo';
    if (!in_array($estado, ['activo', 'inactivo'], true)) {
        $estado = 'activo';
    }
    return [
        'nombre'    => trim($inputData['nombre']    ?? ''),
        'direccion' => trim($inputData['direccion'] ?? ''),
        'telefono'  => trim($inputData['telefono']  ?? ''),
        'estado'    => $estado
    ];
}

/**
 * Sube la imagen de un centro y devuelve la ruta relativa almacenable.
 * $ $prefijo es la base del nombre (p.ej. 'centro_' o "centro_{$id}_").
 * $errorMsg permite conservar el texto exacto de cada endpoint.
 * $validationDirecto400: true convierte los errores de validación en
 * errorResponse(msg, 400) (comportamiento de crear.php). false los relanza
 * para que el catch externo del endpoint (editar.php) los maneje como 500.
 */
function subirImagenCentro(array $uploadedFile, string $prefijo, string $errorMsg = 'Error al guardar la imagen del centro en el servidor.', bool $validationDirecto400 = true): ?string
{
    try {
        $ext = validateUploadedImage($uploadedFile, 5 * 1024 * 1024);

        $uploadDir = __DIR__ . '/../../uploads/centros/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $fileName = $prefijo . uniqid() . '.' . $ext;
        $destPath = $uploadDir . $fileName;

        $moved = (php_sapi_name() === 'cli') ? file_put_contents($destPath, 'mock_image_content') : move_uploaded_file($uploadedFile['tmp_name'], $destPath);
        if (!$moved) {
            errorResponse($errorMsg, 500);
        }
        return 'uploads/centros/' . $fileName;
    } catch (Exception $e) {
        if ($validationDirecto400) {
            errorResponse($e->getMessage(), 400);
        }
        throw $e;
    }
}

/**
 * Determina si ya existe un centro con el mismo nombre.
 * $excluirId permite omitir el centro actual al editar.
 */
function centroExisteNombre(PDO $pdo, string $nombre, ?int $excluirId = null): bool
{
    $sql = "SELECT id_centro FROM centros WHERE nombre = :nombre";
    $params = [':nombre' => $nombre];
    if ($excluirId !== null && $excluirId > 0) {
        $sql .= " AND id_centro != :id";
        $params[':id'] = $excluirId;
    }
    $sql .= " LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (bool)$stmt->fetch();
}

/** Inserta un centro y devuelve su id. */
function insertarCentroOperativo(PDO $pdo, string $nombre, string $direccion, string $telefono, string $estado, ?string $imagen): int
{
    $stmt = $pdo->prepare("
        INSERT INTO centros (nombre, direccion, telefono, estado, imagen)
        VALUES (:nombre, :direccion, :telefono, :estado, :imagen)
    ");
    $stmt->execute([
        ':nombre'    => $nombre,
        ':direccion' => $direccion ?: null,
        ':telefono'  => $telefono  ?: null,
        ':estado'    => $estado,
        ':imagen'    => $imagen ?: null,
    ]);
    return (int)$pdo->lastInsertId();
}

/** Actualiza un centro completo (edición). */
function actualizarCentroOperativo(PDO $pdo, int $idCentro, string $nombre, string $direccion, string $telefono, string $estado, ?string $imagen): void
{
    $stmt = $pdo->prepare("
        UPDATE centros
        SET nombre = :nombre, direccion = :direccion, telefono = :telefono, estado = :estado, imagen = :imagen
        WHERE id_centro = :id
    ");
    $stmt->execute([
        ':nombre'    => $nombre,
        ':direccion' => $direccion ?: null,
        ':telefono'  => $telefono  ?: null,
        ':estado'    => $estado,
        ':imagen'    => $imagen,
        ':id'        => $idCentro,
    ]);
}

/**
 * Normalizes a unit string to one of the canonical units: 'pz', 'ml', 'L', 'g', 'kg'.
 */
function normalizeUnit(string $unit): string
{
    $unit = trim(strtolower($unit));
    switch ($unit) {
        case 'pieza':
        case 'pieza(s)':
        case 'piezas':
        case 'pza':
        case 'pzas':
        case 'pz':
            return 'pz';
        case 'mililitro':
        case 'mililitro(s)':
        case 'mililitro(s) (ml)':
        case 'mililitros':
        case 'ml':
        case 'ml.':
            return 'ml';
        case 'litro':
        case 'litro(s)':
        case 'litro(s) (l)':
        case 'litros':
        case 'l':
        case 'lts':
        case 'l.':
            return 'L';
        case 'gramo':
        case 'gramo(s)':
        case 'gramo(s) (g)':
        case 'gramos':
        case 'g':
        case 'gr':
        case 'g.':
            return 'g';
        case 'kilogramo':
        case 'kilogramo(s)':
        case 'kilogramo(s) (kg)':
        case 'kilogramos':
        case 'kg':
        case 'kgs':
        case 'kg.':
            return 'kg';
        default:
            return $unit;
    }
}

/**
 * Checks if two units are compatible.
 */
function unitsAreCompatible(string $unit1, string $unit2): bool
{
    $u1 = normalizeUnit($unit1);
    $u2 = normalizeUnit($unit2);
    if ($u1 === $u2) {
        return true;
    }
    $vol = ['ml', 'L'];
    $peso = ['g', 'kg'];
    if (in_array($u1, $vol, true) && in_array($u2, $vol, true)) {
        return true;
    }
    if (in_array($u1, $peso, true) && in_array($u2, $peso, true)) {
        return true;
    }
    return false;
}

/**
 * Returns the conversion factor from source unit to target unit.
 */
function getUnitConversionFactor(string $fromUnit, string $toUnit): float
{
    $from = normalizeUnit($fromUnit);
    $to = normalizeUnit($toUnit);
    if ($from === $to) {
        return 1.0;
    }
    if ($from === 'L' && $to === 'ml') {
        return 1000.0;
    }
    if ($from === 'ml' && $to === 'L') {
        return 0.001;
    }
    if ($from === 'kg' && $to === 'g') {
        return 1000.0;
    }
    if ($from === 'g' && $to === 'kg') {
        return 0.001;
    }
    throw new Exception("Unidades incompatibles: {$fromUnit} y {$toUnit}");
}

/**
 * Converts a quantity from one unit to another.
 */
function convertUnitQuantity(float $quantity, string $fromUnit, string $toUnit): float
{
    $factor = getUnitConversionFactor($fromUnit, $toUnit);
    return $quantity * $factor;
}

/**
 * Valida que una cantidad ingresada en una unidad sea representable en el
 * inventario (2 decimales en la unidad indicada y en la unidad base) y devuelve
 * la cantidad en unidad base (redondeada a 4 decimales). Rechaza con 422:
 *  - cantidades <= 0;
 *  - cantidades con más de 2 decimales (no representables en DECIMAL(…,2));
 *  - conversiones que se redondearían a 0.00 en la unidad base (consumo invisible
 *    p. ej. 1 ml sobre base L) o que el clamp anterior inflaba silenciosamente
 *    (p. ej. 0.005 kg → 0.01 kg, doble descuento).
 */
function convertirCantidadBaseValidada(float $cantidadOriginal, string $movUnit, string $baseUnit, string $nombreRef = ''): float
{
    if ($cantidadOriginal <= 0) {
        errorResponse('La cantidad debe ser mayor a cero.', 422);
    }
    if ($cantidadOriginal != round($cantidadOriginal, 2)) {
        errorResponse("La cantidad {$cantidadOriginal} {$movUnit} tiene más de 2 decimales y no es representable en el inventario (precisión de 2 decimales). Usa la unidad base ({$baseUnit}) o reduce la precisión." . ($nombreRef !== '' ? " Refacción: {$nombreRef}" : ''), 422, 'Cantidad con demasiada precisión');
    }
    $factor = getUnitConversionFactor($movUnit, $baseUnit);
    $cantBase = round($cantidadOriginal * $factor, 4);
    if (round($cantBase, 2) <= 0) {
        errorResponse("La cantidad {$cantidadOriginal} {$movUnit} se convertiría a {$cantBase} {$baseUnit} y se redondearía a 0 en la unidad base del inventario. Usa la unidad base ({$baseUnit}) para cantidades muy pequeñas." . ($nombreRef !== '' ? " Refacción: {$nombreRef}" : ''), 422, 'Cantidad demasiado pequeña en unidad base');
    }
    return $cantBase;
}

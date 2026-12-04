<?php
/**
 * SIGMURH — Limitador de intentos (Rate Limiting) para endpoints de autenticación.
 *
 * Almacenamiento: archivos temporales (sys_get_temp_dir()) con bloqueo LOCK_EX.
 * Independiente del servidor web (Apache/Nginx), sin tablas nuevas y sin Redis.
 *
 * Uso (debe incluirse después de core/response.php):
 *   require_once __DIR__ . '/../../core/rate_limiter.php';
 *   rateLimitCheck('login', 15, 900);              // por IP
 *   rateLimitCheck('login_usuario', 6, 900, $correo); // por IP+cuenta
 */

function rate_limiter_bucketFile(string $key): string
{
    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sigmurh_rate';
    if (!is_dir($prefix)) {
        @mkdir($prefix, 0755, true);
    }
    return $prefix . DIRECTORY_SEPARATOR . 'bucket_' . hash('sha256', $key) . '.json';
}

function rate_limiter_persist(string $file, int $windowStart, int $count): void
{
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }
    @flock($fp, LOCK_EX);
    @ftruncate($fp, 0);
    @fwrite($fp, json_encode(['start' => $windowStart, 'count' => $count]));
    @fflush($fp);
    @flock($fp, LOCK_UN);
    @fclose($fp);
}

function rate_limiter_cleanup(string $prefix): void
{
    // Limpieza ocasional de archivos viejos (5% de las llamadas).
    if (!is_dir($prefix)) {
        return;
    }
    $files = @glob($prefix . DIRECTORY_SEPARATOR . 'bucket_*.json');
    if (!$files) {
        return;
    }
    $cutoff = time() - 86400;
    foreach ($files as $f) {
        if (@filemtime($f) < $cutoff) {
            @unlink($f);
        }
    }
}

/**
 * Rechaza la petición con 429 si se supera el límite.
 *
 * @param string      $action        Identificador del flujo (ej. 'auth.login').
 * @param int         $maxAttempts   Máximo de intentos permitidos en la ventana.
 * @param int         $windowSeconds Duración de la ventana en segundos.
 * @param string|null $extraKey      Clave adicional opcional (ej. correo/usuario) para
 *                                   acotar por identidad además de la IP.
 */
function rateLimitCheck(string $action, int $maxAttempts, int $windowSeconds, ?string $extraKey = null): void
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $key = 'rl:' . $action . ':' . $remote;
    if ($extraKey !== null && $extraKey !== '') {
        $key .= ':' . strtolower(trim($extraKey));
    }

    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sigmurh_rate';
    if (!is_dir($prefix)) {
        @mkdir($prefix, 0755, true);
    }
    rate_limiter_cleanup($prefix);

    $file = $prefix . DIRECTORY_SEPARATOR . 'bucket_' . hash('sha256', $key) . '.json';
    $now = time();
    $windowStart = $now;
    $count = 0;

    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $decoded = $raw ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['start']) && ($now - (int)$decoded['start']) < $windowSeconds) {
            $windowStart = (int)$decoded['start'];
            $count = (int)($decoded['count'] ?? 0);
        }
    }

    $count++;

    if ($count > $maxAttempts) {
        rate_limiter_persist($file, $windowStart, $count);
        $remaining = max(1, (int)ceil(($windowSeconds - ($now - $windowStart)) / 60));
        if (function_exists('errorResponse')) {
            errorResponse(
                'Demasiados intentos. Espera aproximadamente ' . $remaining . ' minuto(s) e inténtalo de nuevo.',
                429
            );
        }
        http_response_code(429);
        exit;
    }

    rate_limiter_persist($file, $windowStart, $count);
}
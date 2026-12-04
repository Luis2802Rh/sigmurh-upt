<?php
if (PHP_SAPI !== 'cli') {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
}
require_once __DIR__ . '/polyfills.php';
require_once __DIR__ . '/../config/paths.php';

ob_start();

$origin = trim($_SERVER['HTTP_ORIGIN'] ?? '');
$host = sigmurhSanitizeHost($_SERVER['HTTP_HOST'] ?? 'localhost', 'localhost');

/**
 * Separa host y puerto de una autoridad HTTP (soporta IPv6 entre corchetes).
 * @return array{0:string,1:?int} [host, puerto|null]
 */
function corsSplitHost(string $authority): array
{
    $authority = strtolower(trim($authority));
    if ($authority === '') {
        return ['', null];
    }
    if ($authority[0] === '[') {
        $close = strpos($authority, ']');
        if ($close === false) {
            return ['', null];
        }
        $h = substr($authority, 1, $close - 1);
        $rest = substr($authority, $close + 1);
        $p = (str_starts_with($rest, ':') && ctype_digit(substr($rest, 1))) ? (int)substr($rest, 1) : null;
        return [$h, $p];
    }
    if (substr_count($authority, ':') === 1) {
        [$h, $p] = explode(':', $authority, 2);
        $p = ($p !== '' && ctype_digit($p)) ? (int)$p : null;
        return [$h, $p];
    }
    return [$authority, null]; // IPv6 sin puerto
}

function corsIsDevHost(string $host): bool
{
    $host = strtolower($host);
    return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1'
        || str_ends_with($host, '.localhost')
        || str_starts_with($host, '192.168.')
        || str_starts_with($host, '10.')
        || (bool)preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host);
}

function corsExtraOrigins(): array
{
    static $extra = null;
    if ($extra !== null) {
        return $extra;
    }
    $value = getenv('CORS_EXTRA_ORIGINS');
    if (!$value) {
        $secretsFile = __DIR__ . '/../config/secrets.php';
        if (is_file($secretsFile)) {
            $s = require $secretsFile;
            if (is_array($s) && !empty($s['CORS_EXTRA_ORIGINS']) && is_string($s['CORS_EXTRA_ORIGINS'])) {
                $value = $s['CORS_EXTRA_ORIGINS'];
            }
        }
    }
    $extra = [];
    if ($value) {
        foreach (explode(',', $value) as $part) {
            $part = strtolower(trim($part));
            if ($part !== '') {
                $extra[] = $part;
            }
        }
    }
    return $extra;
}

/**
 * Determina si un Origin concreto está permitido (whitelist).
 */
function corsOriginAllowed(string $origin, string $requestHost, string $requestScheme): bool
{
    $parsed = parse_url($origin);
    if ($parsed === false || empty($parsed['scheme']) || empty($parsed['host'])) {
        return false;
    }
    $oScheme = strtolower($parsed['scheme']);
    if (!in_array($oScheme, ['http', 'https'], true)) {
        return false;
    }
    $oHost = strtolower($parsed['host']);
    $oPort = isset($parsed['port']) ? (int)$parsed['port'] : null;

    // Mismo origen que la petición (esquema + host + puerto efectivo).
    list($reqHost, $reqPort) = corsSplitHost($requestHost);

    // Hosts de desarrollo: permitidos únicamente cuando el propio servidor corre en entorno local/LAN.
    if (corsIsDevHost($oHost) && corsIsDevHost($reqHost)) {
        return true;
    }

    $effReqPort = ($reqPort === null || $reqPort === '') ? (($requestScheme === 'https') ? 443 : 80) : (int)$reqPort;
    $effOrigPort = ($oPort === null) ? (($oScheme === 'https') ? 443 : 80) : $oPort;

    if ($oHost === $reqHost && $oScheme === $requestScheme && $effOrigPort === $effReqPort) {
        return true;
    }

    // Orígenes adicionales configurados (env/secrets).
    $extra = corsExtraOrigins();
    if ($extra) {
        $normalizedOrigin = strtolower($origin);
        foreach ($extra as $allowed) {
            if ($allowed === $normalizedOrigin) {
                return true;
            }
        }
    }

    return false;
}

$isLocalReq = sigmurhIsLocalHost($host);
$scheme = sigmurhIsHttpsRequest(!$isLocalReq) ? 'https' : 'http';

$originAllowed = false;

if ($origin !== '') {
    $originAllowed = corsOriginAllowed($origin, $host, $scheme);
    if ($originAllowed) {
        header("Access-Control-Allow-Origin: {$origin}");
    }
    header('Vary: Origin');
} else {
    // Sin header Origin: navegador en modo mismo-origen, curl, cron o app nativa.
    header("Access-Control-Allow-Origin: {$scheme}://{$host}");
}

header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(($origin !== '' && !$originAllowed) ? 403 : 204);
    exit;
}
<?php
/**
 * SIGMURH — Resolución Centralizada y Portable de Rutas, Host y Esquema HTTP/HTTPS
 *
 * Única fuente de verdad en el backend para:
 *   - Detectar dinámicamente la carpeta base de instalación (`''` en raíz `/` o `'/subcarpeta'`)
 *     sin depender de ningún nombre fijo de directorio.
 *   - Validar cabeceras `Host` y `X-Forwarded-*` previniendo inyección de cabeceras o redirecciones abiertas.
 *   - Preservar HTTP en desarrollo local (`localhost`, `127.0.0.1`, LAN) sin forzar HTTPS localmente.
 *   - Localizar directorios privados fuera del `DocumentRoot` (`sigmurh_secrets`, `sigmurh_private`)
 *     de forma portable en Windows/XAMPP, Apache/XAMPP (`htdocs`), cPanel y servidores Linux (`public_html`).
 */

if (!function_exists('sigmurhProjectRoot')) {
    function sigmurhProjectRoot(): string
    {
        $real = @realpath(dirname(__DIR__, 2));
        $root = $real !== false ? $real : dirname(__DIR__, 2);
        return rtrim(str_replace('\\', '/', $root), '/');
    }

    function sigmurhSplitAuthority(string $authority): array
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
            $p = (strncmp($rest, ':', 1) === 0 && ctype_digit(substr($rest, 1))) ? (int)substr($rest, 1) : null;
            return [$h, $p];
        }
        if (substr_count($authority, ':') === 1) {
            list($h, $p) = explode(':', $authority, 2);
            $p = ($p !== '' && ctype_digit($p)) ? (int)$p : null;
            return [$h, $p];
        }
        return [$authority, null];
    }

    function sigmurhSanitizeHost(?string $rawHost, string $fallback = 'localhost'): string
    {
        $candidate = strtolower(trim((string)($rawHost ?? '')));
        if ($candidate === '' || preg_match('/[\r\n\s\/\\\\@]/', $candidate)) {
            return $fallback;
        }
        if (preg_match('/^\[[0-9a-f:]+\](?::[0-9]{1,5})?$/', $candidate)) {
            return $candidate;
        }
        if (preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/', $candidate)) {
            return $candidate;
        }
        return $fallback;
    }

    function sigmurhIsLocalHost(string $hostOrAuthority): bool
    {
        list($host) = sigmurhSplitAuthority($hostOrAuthority);
        if ($host === '') {
            return false;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '10.0.2.2'], true)) {
            return true;
        }
        if (substr($host, -10) === '.localhost') {
            return true;
        }
        if (strncmp($host, '192.168.', 8) === 0 || strncmp($host, '10.', 3) === 0) {
            return true;
        }
        return (bool)preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host);
    }

    function sigmurhIsHttpsRequest(bool $trustProxyHeaders = true): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        if ($trustProxyHeaders) {
            $xfProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
            if ($xfProto !== '') {
                $firstProto = trim(explode(',', $xfProto)[0]);
                if ($firstProto === 'https') {
                    return true;
                }
            }
            $xfSsl = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')));
            if ($xfSsl === 'on') {
                return true;
            }
        }
        return false;
    }

    function sigmurhDetectBasePath(?string $explicitBasePath = null): string
    {
        if ($explicitBasePath !== null && trim($explicitBasePath) !== '') {
            $norm = '/' . trim(str_replace('\\', '/', $explicitBasePath), '/');
            return $norm === '/' ? '' : $norm;
        }

        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($scriptName !== '') {
            if (preg_match('#^(.*?)/(?:api|frontend)(?:/|$)#', $scriptName, $matches)) {
                $prefix = rtrim($matches[1], '/');
                return $prefix === '' ? '' : $prefix;
            }
            if (basename($scriptName) === 'index.php') {
                $dir = str_replace('\\', '/', dirname($scriptName));
                if ($dir === '/' || $dir === '.' || $dir === '') {
                    return '';
                }
                return rtrim($dir, '/');
            }
        }

        $docRootRaw = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($docRootRaw !== '') {
            $docReal = @realpath($docRootRaw);
            $docRoot = rtrim(str_replace('\\', '/', $docReal !== false ? $docReal : $docRootRaw), '/');
            $projRoot = sigmurhProjectRoot();
            if ($docRoot !== '' && stripos($projRoot, $docRoot) === 0) {
                $sub = substr($projRoot, strlen($docRoot));
                $sub = '/' . trim(str_replace('\\', '/', (string)$sub), '/');
                return $sub === '/' ? '' : $sub;
            }
        }

        return '';
    }

    function sigmurhResolvePrivateCandidates(string $privateDirName, string $relativeFile): array
    {
        $projRoot = sigmurhProjectRoot();
        $cleanDir = trim(str_replace('\\', '/', $privateDirName), '/');
        $cleanRel = ltrim(str_replace('\\', '/', $relativeFile), '/');
        $candidates = [];

        $cursor = $projRoot;
        for ($depth = 1; $depth <= 4; $depth++) {
            $parent = rtrim(str_replace('\\', '/', dirname($cursor)), '/');
            if ($parent === '' || $parent === $cursor) {
                break;
            }
            $candidate = $parent . '/' . $cleanDir . '/' . $cleanRel;
            if (!in_array($candidate, $candidates, true)) {
                $candidates[] = $candidate;
            }
            $cursor = $parent;
        }

        return $candidates;
    }

    function sigmurhResolvePrivateFile(string $privateDirName, string $relativeFile): string
    {
        $candidates = sigmurhResolvePrivateCandidates($privateDirName, $relativeFile);
        foreach ($candidates as $path) {
            if (@is_readable($path) || (@file_exists($path) && @file_get_contents($path) !== false)) {
                return $path;
            }
        }
        return $candidates[0] ?? (sigmurhProjectRoot() . '/../' . $privateDirName . '/' . $relativeFile);
    }
}

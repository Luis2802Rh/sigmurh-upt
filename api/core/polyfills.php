<?php
$envConfig = require __DIR__ . '/../config/env.php';
$timezone = $envConfig['timezone'] ?? 'America/Mexico_City';
date_default_timezone_set($timezone);

/**
 * Polyfills para versiones de PHP anteriores a la 8.0 (compatibilidad con PHP 7.4 en producción)
 */

if (!function_exists('str_starts_with')) {
    function str_starts_with(?string $haystack, ?string $needle): bool {
        if ($haystack === null || $needle === null) {
            return false;
        }
        if ($needle === '') {
            return true;
        }
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with(?string $haystack, ?string $needle): bool {
        if ($haystack === null || $needle === null) {
            return false;
        }
        if ($needle === '') {
            return true;
        }
        return substr($haystack, -strlen($needle)) === $needle;
    }
}

if (!function_exists('str_contains')) {
    function str_contains(?string $haystack, ?string $needle): bool {
        if ($haystack === null || $needle === null) {
            return false;
        }
        if ($needle === '') {
            return true;
        }
        return strpos($haystack, $needle) !== false;
    }
}

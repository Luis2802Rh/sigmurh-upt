<?php
/**
 * SIGMURH — Guard de ejecución (solo CLI).
 *
 * Previene que scripts de mantenimiento/migración/diagnóstico accedidos
 * por HTTP sean ejecutados por un atacante. Únicamente deja correr por
 * terminal (php archivo.php) y cron jobs.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Acceso denegado. Este script solo puede ejecutarse por CLI.';
    exit(1);
}
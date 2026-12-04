<?php
/**
 * SIGMURH — Enrutador Principal Portable
 *
 * Redirige de forma segura al frontend independientemente de si el sistema
 * está instalado en la raíz del dominio (`/`) o en cualquier subcarpeta (`/mi_carpeta/`),
 * conservando el protocolo activo (HTTP en localhost o HTTPS en servidor público)
 * y evitando inyección mediante `HTTP_HOST` o cabeceras proxy no confiables.
 */

require_once __DIR__ . '/api/config/paths.php';

$basePath = sigmurhDetectBasePath();
$targetPath = ($basePath !== '' ? $basePath : '') . '/frontend/index.html';

header('Location: ' . $targetPath, true, 302);
exit;

<?php
/**
 * ============================================================================
 * PLANTILLA OPCIONAL DE CONFIGURACIÓN MONGODB ATLAS — SIGMURH
 * Archivo de referencia: api/config/mongodb.example.php
 * ============================================================================
 * NOTA: MongoDB es completamente OPCIONAL en SIGMURH. Si no deseas usarlo,
 * mantén `'MONGO_ENABLED' => false` en `api/config/secrets.php`.
 *
 * Si deseas habilitar la bitácora documental híbrida:
 *   1. Copia este archivo FUERA del directorio público web, por ejemplo en:
 *      `../sigmurh_private/config_mongo.php`
 *   2. Rellena tus credenciales de MongoDB Atlas abajo y pon `'MONGO_ENABLED' => true`
 *      en `api/config/secrets.php`.
 * ============================================================================
 */

return [
    'cluster'    => '', // <-- Nombre de tu clúster en MongoDB Atlas (ej. 'Cluster0')
    'database'   => '', // <-- Nombre de tu base documental (ej. 'sigmurh_docs')
    'username'   => '', // <-- Usuario de base de datos en MongoDB Atlas
    'password'   => '', // <-- Contraseña del usuario en MongoDB Atlas
    'uri'        => '', // <-- URI SRV sin credenciales, ej: 'mongodb+srv://tu-cluster.xxxxx.mongodb.net/'
    'options'    => [
        'authSource'               => 'admin',
        'connectTimeoutMS'         => 4500,
        'socketTimeoutMS'          => 10000,
        'serverSelectionTimeoutMS' => 4500,
        'appName'                  => 'SIGMURH-App',
    ],
    'entorno_escritura' => 'sigmurh_produccion',
    'metadata_academica' => [
        'entorno'      => 'sigmurh_produccion',
        'version_fase' => 3,
        'institucion'  => 'SIGMURH',
    ],
];

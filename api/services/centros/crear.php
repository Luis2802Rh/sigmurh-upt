<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
requireAuth(['administrador_sistema']);

// Parse input from $_POST (multipart/form-data) o JSON
$inputData = !empty($_POST) ? $_POST : getJsonInput();

$datos = normalizarDatosCentro($inputData);
$nombre    = $datos['nombre'];
$direccion = $datos['direccion'];
$telefono  = $datos['telefono'];
$estado    = $datos['estado'];

if (empty($nombre)) {
    errorResponse('El nombre del centro es obligatorio.', 400);
}

// Procesar subida de imagen si se envió
$imagenPath = null;
$uploadedFile = $_FILES['imagen'] ?? ($_FILES['foto'] ?? null);

if ($uploadedFile && isset($uploadedFile['error']) && $uploadedFile['error'] === UPLOAD_ERR_OK) {
    $imagenPath = subirImagenCentro($uploadedFile, 'centro_', 'Error al guardar la imagen del centro en el servidor.');
} elseif (!empty($inputData['imagen'])) {
    $imagenPath = validarRutaUploadRelativa((string)$inputData['imagen']);
    if ($imagenPath === null) {
        errorResponse('Ruta de imagen no válida.', 422);
    }
}

try {
    $pdo = Database::getConnection();

    // Verificar duplicado de nombre
    if (centroExisteNombre($pdo, $nombre)) {
        eliminarArchivoRaiz($imagenPath);
        errorResponse('Ya existe un centro con ese nombre.', 409);
    }

    $nuevoId = insertarCentroOperativo($pdo, $nombre, $direccion, $telefono, $estado, $imagenPath);

    successResponse('Centro registrado correctamente.', [
        'id_centro' => $nuevoId,
        'nombre'    => $nombre,
    ], 201);

} catch (PDOException $e) {
    eliminarArchivoRaiz($imagenPath);
    error_log('Error creando centro: ' . $e->getMessage());
    errorResponse('Error al registrar el centro.', 500);
}
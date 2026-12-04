<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
$currentUser = requireAuth(['administrador_sistema', 'nube', 'administrador']);

$inputData = !empty($_POST) ? $_POST : getJsonInput();

$id             = (int)($inputData['id_centro'] ?? 0);
$nombre         = trim($inputData['nombre']    ?? '');
$direccion      = trim($inputData['direccion'] ?? '');
$telefono       = trim($inputData['telefono']  ?? '');
$estado         = $inputData['estado'] ?? 'activo';
$eliminarImagen = !empty($inputData['eliminar_imagen']) && ($inputData['eliminar_imagen'] === 'true' || $inputData['eliminar_imagen'] === '1' || $inputData['eliminar_imagen'] === true);

if ($id <= 0) {
    errorResponse('ID de centro no válido.', 422);
}
if (strtolower(trim((string)($currentUser['rol'] ?? ''))) === 'administrador') {
    $adminCentro = (int)($currentUser['id_centro'] ?? 0);
    if ($adminCentro <= 0 || $id !== $adminCentro) {
        errorResponse('No tienes permisos para modificar este centro operativo.', 403);
    }
}
if (empty($nombre)) {
    errorResponse('El nombre del centro es obligatorio.', 400);
}
if (!in_array($estado, ['activo', 'inactivo'], true)) {
    $estado = 'activo';
}

try {
    $pdo = Database::getConnection();

    // 1. Verificar que el centro existe y obtener imagen anterior
    $check = $pdo->prepare("SELECT id_centro, imagen FROM centros WHERE id_centro = :id LIMIT 1");
    $check->execute([':id' => $id]);
    $centroRow = $check->fetch(PDO::FETCH_ASSOC);

    if (!$centroRow) {
        errorResponse('Centro operativo no encontrado.', 404);
    }

    $oldImagen = $centroRow['imagen'];
    $newImagenPath = $oldImagen;

    // 2. Verificar duplicado de nombre (excluyendo el centro actual)
    if (centroExisteNombre($pdo, $nombre, $id)) {
        errorResponse('Ya existe otro centro registrado con ese nombre.', 409);
    }

    // 3. Procesar Carga de Nueva Imagen o Eliminación
    $uploadedFile = $_FILES['imagen'] ?? ($_FILES['foto'] ?? null);

    if ($uploadedFile && isset($uploadedFile['error']) && $uploadedFile['error'] === UPLOAD_ERR_OK) {
        $newImagenPath = subirImagenCentro($uploadedFile, 'centro_' . $id . '_', 'Error al guardar la nueva imagen del centro en el servidor.', false);

        // Borrar imagen anterior si existía
        eliminarArchivoRaiz($oldImagen);
    } elseif ($eliminarImagen) {
        $newImagenPath = null;
        eliminarArchivoRaiz($oldImagen);
    }

    // 4. Actualizar centro en BD
    actualizarCentroOperativo($pdo, $id, $nombre, $direccion, $telefono, $estado, $newImagenPath);

    successResponse('Centro operativo actualizado correctamente.', [
        'id_centro' => $id,
        'nombre'    => $nombre,
        'imagen'    => $newImagenPath
    ]);

} catch (Exception $e) {
    error_log('Error actualizando centro: ' . $e->getMessage());
    errorResponse('Error al actualizar el centro operativo.', 500);
}

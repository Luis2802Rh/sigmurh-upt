<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'nube', 'administrador']);

$id_centro = (int)getQueryParam('id_centro', 0);
$rol = trim(getQueryParam('rol', ''));
$estado = trim(getQueryParam('estado', ''));
$q = trim(getQueryParam('q', ''));

if ($id_centro <= 0) {
    errorResponse('El ID del centro es obligatorio y debe ser un número entero válido.', 400);
}

// Si el usuario es rol administrador (de centro), solo puede ver su propio centro
if ($user['rol'] === 'administrador' && (int)$user['id_centro'] !== $id_centro) {
    errorResponse('Acceso denegado: No tiene permisos para consultar usuarios de este centro.', 403);
}

try {
    $pdo = Database::getConnection();

    $where = ["id_centro = :id_centro", "rol IN ('administrador', 'mecanico')"];
    $params = [':id_centro' => $id_centro];

    if ($rol !== '' && in_array($rol, ['administrador', 'mecanico'], true)) {
        $where[] = "rol = :rol";
        $params[':rol'] = $rol;
    }

    if ($estado !== '' && $estado !== 'todos') {
        $where[] = "estado = :estado";
        $params[':estado'] = $estado;
    }

    if ($q !== '') {
        $where[] = "(nombre LIKE :q OR usuario LIKE :q OR correo LIKE :q)";
        $params[':q'] = '%' . $q . '%';
    }

    $whereClause = "WHERE " . implode(" AND ", $where);

    $sql = "SELECT id_usuario, nombre, usuario, correo, rol, estado, foto_perfil, fecha_registro, id_centro
            FROM usuarios
            $whereClause
            ORDER BY rol ASC, nombre ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Usuarios del centro obtenidos correctamente.', $items);
} catch (PDOException $e) {
    error_log('Error en api/services/centros/usuarios/listar.php: ' . $e->getMessage());
    errorResponse('Error al obtener los usuarios del centro.', 500);
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);

// Filtrar por rol: ?rol=administrador | ?rol=mecanico | vacío = todos
$rolFiltro = isset($_GET['rol']) ? trim($_GET['rol']) : '';

try {
    $pdo = Database::getConnection();

    $where  = ["estado = 'activo'"];
    $params = [];

    $id_centro = getCentroContext($user);
    $params[':id_centro'] = $id_centro;
    $params[':id_self']   = $user['id_usuario'];

    if ($user['rol'] === 'administrador') {
        // El administrador ve a los mecánicos de su centro y a sí mismo
        $where[] = "( (id_centro = :id_centro AND rol = 'mecanico') OR id_usuario = :id_self )";
    } else if ($user['rol'] === 'administrador_sistema') {
        // El admin sistema ve a todos los de su centro y a sí mismo (incluso si no pertenece al centro)
        if ($rolFiltro !== '') {
            $where[] = "( (id_centro = :id_centro AND rol = :rol) OR id_usuario = :id_self )";
            $params[':rol'] = $rolFiltro;
        } else {
            $where[] = "( (id_centro = :id_centro AND rol IN ('administrador', 'mecanico')) OR id_usuario = :id_self )";
        }
    } else {
        // El mecánico ve a los admins y mecánicos de su centro (él ya está incluido)
        $where[] = "id_centro = :id_centro";
        if ($rolFiltro !== '') {
            $where[] = "rol = :rol";
            $params[':rol'] = $rolFiltro;
        } else {
            $where[] = "rol IN ('administrador', 'mecanico')";
        }
    }

    $whereClause = "WHERE " . implode(" AND ", $where);

    $stmt = $pdo->prepare("SELECT id_usuario, nombre, rol
        FROM usuarios
        $whereClause
        ORDER BY nombre ASC");
    $stmt->execute($params);

    successResponse('Usuarios obtenidos.', $stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al obtener usuarios.', 500, 'Error interno del servidor');
}

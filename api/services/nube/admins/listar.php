<?php
require_once __DIR__ . '/../../../core/cors.php';
require_once __DIR__ . '/../../../core/response.php';
require_once __DIR__ . '/../../../core/request.php';
require_once __DIR__ . '/../../../core/auth.php';
require_once __DIR__ . '/../../../config/database.php';

requireMethod('GET');
requireAuth(['nube']);

try {
    $pdo = Database::getConnection();
    
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    $estado = isset($_GET['estado']) ? trim($_GET['estado']) : '';

    $where = ["rol = 'administrador_sistema'"];
    $params = [];

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(nombre LIKE :q_nombre OR correo LIKE :q_correo OR usuario LIKE :q_usuario)";
        $params[':q_nombre'] = $like;
        $params[':q_correo'] = $like;
        $params[':q_usuario'] = $like;
    }

    if ($estado !== '' && $estado !== 'todos') {
        $where[] = "estado = :estado";
        $params[':estado'] = $estado;
    }

    $whereClause = "WHERE " . implode(" AND ", $where);

    $sql = "SELECT id_usuario, nombre, usuario, correo, estado, foto_perfil, fecha_registro 
            FROM usuarios 
            $whereClause 
            ORDER BY nombre ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Administradores de sistema obtenidos correctamente.', $items);
} catch (PDOException $e) {
    error_log('Error en api/services/nube/admins/listar.php: ' . $e->getMessage());
    errorResponse('Error al obtener los administradores de sistema.', 500);
}

<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

$user = requireAuth(['administrador', 'mecanico', 'consulta', 'administrador_sistema']);
$idCentroAuth = getCentroContext($user);

requireMethod('GET');

$q = isset($_GET['q']) ? trim($_GET['q']) : '';

if ($q === '') {
    errorResponse('Ingresa un término de búsqueda.', 400);
}

$pdo = Database::getConnection();

// Validación de Centro Operativo
$rol = strtolower(trim((string)($user['rol'] ?? '')));
$idCentroReq = isset($_GET['id_centro']) ? (int)$_GET['id_centro'] : 0;

if ($idCentroReq > 0) {
    if ($rol === 'administrador_sistema') {
        $stmtCheckReq = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
        $stmtCheckReq->execute([$idCentroReq]);
        $centroRowReq = $stmtCheckReq->fetch(PDO::FETCH_ASSOC);

        if (!$centroRowReq || $centroRowReq['estado'] !== 'activo') {
            errorResponse('El centro operativo seleccionado no existe o no está activo.', 404);
        }

        $idCentro = $idCentroReq;

        // Sincronizar el centro activo en la sesión del usuario si se envió un token
        try {
            $token = getBearerToken();
            if ($token) {
                $stmtUpdSesion = $pdo->prepare("UPDATE sesiones SET id_centro_activo = :id_centro WHERE token = :token AND estado = 'activa'");
                $stmtUpdSesion->execute([':id_centro' => $idCentro, ':token' => $token]);
            }
        } catch (Throwable $eIgnore) {}
    } else {
        if ($idCentroReq !== (int)$idCentroAuth) {
            errorResponse('No tienes permiso para consultar información de otro centro operativo.', 403);
        }
        $idCentro = $idCentroAuth;
    }
} else {
    $idCentro = $idCentroAuth;
}

if ($idCentro === null || $idCentro <= 0) {
    errorResponse('No hay centros operativos disponibles o seleccionados.', 404);
}

$stmtCheck = $pdo->prepare("SELECT id_centro, estado FROM centros WHERE id_centro = ? LIMIT 1");
$stmtCheck->execute([$idCentro]);
$centroRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

if (!$centroRow || $centroRow['estado'] !== 'activo') {
    errorResponse('El centro operativo seleccionado no existe o no está activo.', 404);
}

try {
    $busqueda = '%' . $q . '%';

    $stmt = $pdo->prepare("
        SELECT 
            id_unidad,
            nombre_unidad,
            numero_economico,
            placas,
            modelo,
            marca,
            tipo_unidad,
            tipo_control,
            intervalo_horas,
            intervalo_km,
            intervalo_dias,
            estado,
            fecha_registro,
            id_centro
        FROM unidades
        WHERE id_centro = :id_centro
          AND (nombre_unidad LIKE :q1
           OR numero_economico LIKE :q2
           OR placas LIKE :q3
           OR modelo LIKE :q4
           OR marca LIKE :q5)
        ORDER BY nombre_unidad ASC
        LIMIT 50
    ");

    $stmt->execute([
        ':id_centro' => $idCentro,
        ':q1' => $busqueda,
        ':q2' => $busqueda,
        ':q3' => $busqueda,
        ':q4' => $busqueda,
        ':q5' => $busqueda
    ]);

    $unidades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    successResponse('Consulta pública realizada correctamente.', $unidades);

} catch (PDOException $e) {
    error_log($e->getMessage());
    errorResponse('Error al realizar la consulta pública.', 500, 'Error interno del servidor');
}
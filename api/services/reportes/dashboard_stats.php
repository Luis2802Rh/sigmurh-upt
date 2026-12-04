<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('GET');
$user = requireAuth(['administrador_sistema', 'administrador', 'mecanico']);
$centroFilter = getCentroContext($user);

try {
    $pdo = Database::getConnection();
    
    // Obtener estadísticas en múltiples consultas pequeñas y rápidas, o usando una consulta múltiple si PDO lo permite.
    // Lo más eficiente en PHP para PDO es hacer consultas simples para cada count, son extremadamente rápidas con índices.
    
    // Aislamiento por Centro Operativo: los roles de centro solo ven sus propios conteos.
    $centroWhere = "1=1";
    if ($centroFilter !== null) {
        $centroWhere = "id_centro = " . (int)$centroFilter;
    }
    
    $stats = [
        'usuarios' => 0,
        'unidades' => 0,
        'refacciones' => 0,
        'herramientas' => 0,
        'servicios' => 0,
        'prestamos' => 0,
        'centros' => 0
    ];
    
    $stmt = $pdo->query("
        SELECT 
            (SELECT COUNT(*) FROM usuarios WHERE $centroWhere) as usuarios,
            (SELECT COUNT(*) FROM unidades WHERE $centroWhere) as unidades,
            (SELECT COUNT(*) FROM refacciones WHERE $centroWhere) as refacciones,
            (SELECT COUNT(*) FROM herramientas WHERE $centroWhere) as herramientas,
            (SELECT COUNT(*) FROM servicios_mecanicos WHERE $centroWhere) as servicios,
            (SELECT COUNT(*) FROM prestamos_herramientas WHERE $centroWhere) as prestamos,
            (SELECT COUNT(*) FROM centros WHERE $centroWhere) as centros
    ");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $stats['usuarios'] = (int) $row['usuarios'];
    $stats['unidades'] = (int) $row['unidades'];
    $stats['refacciones'] = (int) $row['refacciones'];
    $stats['herramientas'] = (int) $row['herramientas'];
    $stats['servicios'] = (int) $row['servicios'];
    $stats['prestamos'] = (int) $row['prestamos'];
    $stats['centros'] = (int) $row['centros'];
    
    successResponse('Estadísticas del dashboard', $stats);
    
} catch (PDOException $e) {
    errorResponse('Error al obtener estadísticas', 500);
}

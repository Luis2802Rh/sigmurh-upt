<?php
/**
 * ============================================================================
 * SIGMURH — Utilidad CLI para crear un usuario Administrador inicial
 * Uso por terminal:
 *   php api/cli/crear_admin.php --usuario=admin --correo=admin@ejemplo.com --password="TuPasswordSeguro123!" --rol=administrador_sistema
 * ============================================================================
 */

require_once __DIR__ . '/../core/cli_guard.php';
require_once __DIR__ . '/../config/database.php';

$opts = getopt('', ['nombre::', 'usuario:', 'correo::', 'password:', 'rol::', 'centro::']);

$usuario  = trim((string)($opts['usuario'] ?? ''));
$password = (string)($opts['password'] ?? '');
$nombre   = trim((string)($opts['nombre'] ?? 'Administrador SIGMURH'));
$correo   = trim((string)($opts['correo'] ?? ($usuario . '@sigmurh.local')));
$rol      = trim((string)($opts['rol'] ?? 'administrador_sistema'));
$centro   = isset($opts['centro']) && $opts['centro'] !== '' ? (int)$opts['centro'] : 1;

if ($usuario === '' || strlen($password) < 8) {
    fwrite(STDERR, "Uso: php api/cli/crear_admin.php --usuario=admin --password=\"Minimo8Caracteres!\" [--nombre=\"Admin\"] [--correo=\"admin@ejemplo.com\"] [--rol=administrador_sistema|nube|administrador]\n");
    exit(1);
}

$allowedRoles = ['nube', 'administrador_sistema', 'administrador', 'mecanico'];
if (!in_array($rol, $allowedRoles, true)) {
    fwrite(STDERR, "Rol inválido. Valores permitidos: " . implode(', ', $allowedRoles) . "\n");
    exit(1);
}

$pdo = Database::getConnection();
$hash = password_hash($password, PASSWORD_BCRYPT);
$idCentroParam = ($rol === 'nube') ? null : $centro;

$stmt = $pdo->prepare("
    INSERT INTO usuarios (nombre, usuario, correo, password_hash, rol, estado, id_centro)
    VALUES (:nombre, :usuario, :correo, :hash, :rol, 'activo', :id_centro)
    ON DUPLICATE KEY UPDATE
        nombre = VALUES(nombre),
        correo = VALUES(correo),
        password_hash = VALUES(password_hash),
        rol = VALUES(rol),
        estado = 'activo',
        id_centro = VALUES(id_centro)
");
$stmt->execute([
    ':nombre'    => $nombre,
    ':usuario'   => $usuario,
    ':correo'    => $correo,
    ':hash'      => $hash,
    ':rol'       => $rol,
    ':id_centro' => $idCentroParam,
]);

echo "[OK] Usuario '{$usuario}' ({$rol}) creado/actualizado correctamente.\n";

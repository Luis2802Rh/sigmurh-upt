<?php
require_once __DIR__ . '/../../core/cors.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/request.php';
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../../config/database.php';

requireMethod('POST');
// Only administrador_sistema has permission to trigger a full system inventory audit
$user = requireAuth(['administrador_sistema']);

/**
 * Reconstruye el saldo de una refacción a partir de su bitácora (ledger).
 *
 * La fórmula coincide EXACTAMENTE con la semántica del trigger
 * trg_actualizar_stock_refaccion y con los endpoints que mueven inventario:
 *   - 'entrada'                 => +cantidad
 *   - 'salida'                  => -cantidad
 *   - 'uso_mantenimiento'      => -cantidad   (legacy = consumo en mantenimiento)
 *   - 'devolucion_mantenimiento'=> +cantidad   (legacy = retorno a almacén)
 *   - 'ajuste'                  => 0           (neutral: cantidad 0 en el sistema actual)
 *   - cualquier otro tipo       => 0           (el trigger no modifica stock)
 *
 * @param PDO   $pdo
 * @param int   $idRef
 * @return array{entradas:int, salidas:int, saldo:int} Desglose y saldo resultante
 */
function auditarSaldoLedger(PDO $pdo, int $idRef): array
{
    static $stmt = null;
    if ($stmt === null) {
        $stmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN tipo_movimiento IN ('entrada', 'devolucion_mantenimiento') THEN cantidad END), 0) AS entradas,
                COALESCE(SUM(CASE WHEN tipo_movimiento IN ('salida', 'uso_mantenimiento') THEN cantidad END), 0) AS salidas
            FROM movimientos_refacciones
            WHERE id_refaccion = :id
        ");
    }

    // Valores negativos en la bitácora se respetan tal cual (el trigger opera con el signo).
    $stmt->execute([':id' => $idRef]);
    $row = $stmt->fetch();

    $entradas = (float)$row['entradas'];
    $salidas = (float)$row['salidas'];

    return [
        'entradas' => $entradas,
        'salidas' => $salidas,
        'saldo' => $entradas - $salidas,
    ];
}

$pdo = Database::getConnection();

try {
    // Get refacciones for the authorized center context
    $centroId = requireCentroContext($user);
    $stmtRef = $pdo->prepare("SELECT id_refaccion, nombre, stock_actual FROM refacciones WHERE id_centro = ?");
    $stmtRef->execute([$centroId]);
    $refacciones = $stmtRef->fetchAll(PDO::FETCH_ASSOC);

    $corrections = [];

    foreach ($refacciones as $ref) {
        $idRef = (int)$ref['id_refaccion'];

        // Saldo esperado a partir del ledger (entrada + devolución_mantenimiento - salida - uso_mantenimiento).
        $ledger = auditarSaldoLedger($pdo, $idRef);
        $calculatedStock = $ledger['saldo'];

        if (abs($calculatedStock - (float)$ref['stock_actual']) > 0.0001) {
            // Mismatch detected! Let's lock the refaccion and recalculate within a transaction
            $pdo->beginTransaction();
            try {
                $stmtLock = $pdo->prepare("SELECT stock_actual, nombre, id_centro, unidad_medida FROM refacciones WHERE id_refaccion = ? FOR UPDATE");
                $stmtLock->execute([$idRef]);
                $lockedRef = $stmtLock->fetch();

                if ($lockedRef) {
                    $currentStock = (float)$lockedRef['stock_actual'];
                    $idCentroRef = (int)$lockedRef['id_centro'];
                    $unitOrig = normalizeUnit($lockedRef['unidad_medida'] ?? 'pz');

                    // Recalculate sums under lock
                    $ledgerLocked = auditarSaldoLedger($pdo, $idRef);
                    $calcStockUnderLock = $ledgerLocked['saldo'];

                    if (abs($calcStockUnderLock - $currentStock) > 0.0001) {
                        $diff = $currentStock - $calcStockUnderLock;
                        $dbTipoMov = $diff > 0 ? 'entrada' : 'salida';
                        $absDiff = abs($diff);

                        $motivo = "Corrección automática por auditoría de inventario (" . ($diff > 0 ? "desfase positivo" : "desfase negativo") . ")";

                        // Insert movement
                        $stmtInsert = $pdo->prepare("
                            INSERT INTO movimientos_refacciones 
                            (id_refaccion, id_usuario, tipo_movimiento, cantidad, unidad_original, cantidad_original, motivo, stock_antes, stock_despues, tipo_trazabilidad, origen, modulo, id_centro)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'CORRECCION_ADMINISTRATIVA', 'Sistema', 'refacciones', ?)
                        ");
                        $stmtInsert->execute([
                            $idRef,
                            $user['id_usuario'],
                            $dbTipoMov,
                            $absDiff,
                            $unitOrig,
                            $absDiff,
                            $motivo,
                            $calcStockUnderLock,
                            $currentStock,
                            $idCentroRef
                        ]);

                        // El trigger de insert se ejecutará y alterará el stock (sumando o restando la diferencia).
                        // Lo sobreescribimos de vuelta a $currentStock para que el stock físico no cambie doblemente: 
                        // el asiento de corrección queda en la bitácora para mantener consistencia futura.
                        $stmtOverride = $pdo->prepare("UPDATE refacciones SET stock_actual = ? WHERE id_refaccion = ?");
                        $stmtOverride->execute([$currentStock, $idRef]);

                        $corrections[] = [
                            'id_refaccion' => $idRef,
                            'nombre' => $lockedRef['nombre'],
                            'stock_en_tabla' => $currentStock,
                            'stock_en_ledger_anterior' => $calcStockUnderLock,
                            'entradas_contabilizadas' => $ledgerLocked['entradas'],
                            'salidas_contabilizadas' => $ledgerLocked['salidas'],
                            'diferencia' => $diff,
                            'tipo_movimiento_aplicado' => $dbTipoMov
                        ];
                    }
                }
                $pdo->commit();
            } catch (Exception $eInner) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("Error correcting refaccion #$idRef: " . $eInner->getMessage());
            }
        }
    }

    successResponse('Auditoría de inventario realizada correctamente.', [
        'formula' => 'stock_esperado = SUM(entrada) + SUM(devolucion_mantenimiento) - SUM(salida) - SUM(uso_mantenimiento); ajuste => neutral',
        'total_revisadas' => count($refacciones),
        'total_corregidas' => count($corrections),
        'correcciones' => $corrections
    ], 200);

} catch (PDOException $e) {
    error_log("Error in auditar_inventario: " . $e->getMessage());
    errorResponse('Error al ejecutar la auditoría de inventario.', 500, 'Error interno del servidor');
}
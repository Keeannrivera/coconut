<?php
session_start();
require_once '../database/db_connect.php';

header('Content-Type: application/json');

if (!isset($_SESSION['technician_id'])) {
    echo json_encode(['error' => 'Not authenticated']);
    exit();
}

$tech_id = $_SESSION['technician_id'];

$seedling_id = isset($_POST['seedling_id']) ? (int)$_POST['seedling_id'] : 0;
$action = isset($_POST['action']) ? $_POST['action'] : 'set'; // increment,decrement,set
$amount = isset($_POST['amount']) ? (int)$_POST['amount'] : 0;

// NOTE: the "Your Current Inventory" panel this endpoint serves has no
// seedling/seednut type selector yet, so adjustments here default to the
// 'seedling' pool. If seednut stock needs to be registered this way too,
// the panel needs a type toggle and this should accept item_type from it.
$item_type = isset($_POST['item_type']) && $_POST['item_type'] === 'seednut' ? 'seednut' : 'seedling';
$poolCol = ($item_type === 'seednut') ? 'seednut_qty' : 'seedling_qty';

if ($seedling_id <= 0) {
    echo json_encode(['error' => 'Invalid seedling id']);
    exit();
}

if ($amount < 0) $amount = 0;
if ($amount === 0 && $action !== 'set') $amount = 1;

try {
    $pdo->beginTransaction();

    // helper to compute current total for this pool
    $stmtTotal = $pdo->prepare("SELECT COALESCE(SUM($poolCol),0) as total FROM seedling_distribution WHERE technician_id = ? AND seedling_id = ? AND $poolCol > 0");
    $stmtTotal->execute([$tech_id, $seedling_id]);
    $current = (int)$stmtTotal->fetchColumn();

    if ($action === 'increment') {
        throw new Exception('Technician stock can only be increased through an Admin distribution.');
    } elseif ($action === 'decrement') {
        $toRemove = $amount;
        while ($toRemove > 0) {
            $stmtRow = $pdo->prepare("SELECT distribution_id, quantity, $poolCol as pool_qty
                                       FROM seedling_distribution
                                       WHERE technician_id = ? AND seedling_id = ? AND $poolCol > 0
                                       ORDER BY ABS(TIMESTAMPDIFF(SECOND, date_received, NOW())) ASC LIMIT 1 FOR UPDATE");
            $stmtRow->execute([$tech_id, $seedling_id]);
            $row = $stmtRow->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                // nothing more to remove
                break;
            }
            $avail = (int)$row['pool_qty'];
            $take = min($avail, $toRemove);
            $newPool = $avail - $take;
            $newQuantity = max(0, (int)$row['quantity'] - $take);
            $upd = $pdo->prepare("UPDATE seedling_distribution SET $poolCol = ?, quantity = ? WHERE distribution_id = ?");
            $upd->execute([$newPool, $newQuantity, $row['distribution_id']]);
            $current -= $take;
            $toRemove -= $take;
        }
    } else { // set
        $newQty = max(0, $amount);
        if ($newQty > $current) {
            throw new Exception('Technician stock cannot exceed the quantity received from Admin.');
        } elseif ($newQty < $current) {
            $toRemove = $current - $newQty;
            while ($toRemove > 0) {
                $stmtRow = $pdo->prepare("SELECT distribution_id, quantity, $poolCol as pool_qty
                                           FROM seedling_distribution
                                           WHERE technician_id = ? AND seedling_id = ? AND $poolCol > 0
                                           ORDER BY ABS(TIMESTAMPDIFF(SECOND, date_received, NOW())) ASC LIMIT 1 FOR UPDATE");
                $stmtRow->execute([$tech_id, $seedling_id]);
                $row = $stmtRow->fetch(PDO::FETCH_ASSOC);
                if (!$row) break;
                $avail = (int)$row['pool_qty'];
                $take = min($avail, $toRemove);
                $newPool = $avail - $take;
                $newQuantity = max(0, (int)$row['quantity'] - $take);
                $upd = $pdo->prepare("UPDATE seedling_distribution SET $poolCol = ?, quantity = ? WHERE distribution_id = ?");
                $upd->execute([$newPool, $newQuantity, $row['distribution_id']]);
                $current -= $take;
                $toRemove -= $take;
            }
        }
    }

    $pdo->commit();

    echo json_encode(['success' => true, 'new_total' => $current]);
    exit();

} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['error' => 'DB error: ' . $e->getMessage()]);
    exit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['error' => $e->getMessage()]);
    exit();
}

?>
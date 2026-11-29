<?php
session_start();
require_once '../database/db_connect.php';
// Makes sure the Admin's inventory batch column exists on the distribution and
// allocation tables before this endpoint reads or writes it.
require_once '../database/inventory_batches.php';
ensureInventoryBatchSchema($pdo);

header('Content-Type: application/json');

if (!isset($_SESSION['technician_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Not authenticated']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit();
}

$technician_id = (int) $_SESSION['technician_id'];
$allocation_id = isset($_POST['allocation_id']) ? (int) $_POST['allocation_id'] : 0;

$delta = isset($_POST['delta']) ? (int) $_POST['delta'] : null;
$set_quantity = isset($_POST['set_quantity']) ? (int) $_POST['set_quantity'] : null;
$delete = isset($_POST['delete']) && ($_POST['delete'] === '1' || $_POST['delete'] === 1 || $_POST['delete'] === true);

if ($allocation_id <= 0 || ($delta === null && $set_quantity === null && !$delete)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid parameters']);
    exit();
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT allocation_id, farmer_id, seedling_id, quantity_given, technician_id, item_type, inventory_batch_item_id
                            FROM farmer_allocations WHERE allocation_id = ? FOR UPDATE");
    $stmt->execute([$allocation_id]);
    $alloc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$alloc) {
        throw new Exception('Allocation not found');
    }

    if ((int)$alloc['technician_id'] !== $technician_id) {
        throw new Exception('Unauthorized');
    }

    $seedling_id = (int)$alloc['seedling_id'];
    $item_type = in_array($alloc['item_type'], ['seedling', 'seednut'], true) ? $alloc['item_type'] : 'seedling';
    $poolCol = ($item_type === 'seednut') ? 'seednut_qty' : 'seedling_qty';
    $otherCol = ($item_type === 'seednut') ? 'seedling_qty' : 'seednut_qty';
    // The Admin's inventory batch these seedlings came from. Carried onto the
    // pool row whenever stock goes back, so the delivery stays traceable when an
    // allocation is reduced or deleted after the fact.
    $inventoryBatchItemId = !empty($alloc['inventory_batch_item_id'])
        ? (int)$alloc['inventory_batch_item_id']
        : null;

    $old_qty = (int)$alloc['quantity_given'];

    if ($delete) {

        if ($old_qty > 0) {
            $ins = $pdo->prepare("INSERT INTO seedling_distribution
                                   (technician_id, seedling_id, quantity, seedling_qty, seednut_qty, date_received, inventory_batch_item_id)
                                   VALUES (?, ?, ?, ?, ?, NOW(), ?)");
            $seedlingQty = ($item_type === 'seedling') ? $old_qty : 0;
            $seednutQty  = ($item_type === 'seednut')  ? $old_qty : 0;
            $ins->execute([$technician_id, $seedling_id, $old_qty, $seedlingQty, $seednutQty, $inventoryBatchItemId]);
        }

        $del = $pdo->prepare("DELETE FROM farmer_allocations WHERE allocation_id = ?");
        $del->execute([$allocation_id]);

        $stockStmt = $pdo->prepare("SELECT COALESCE(SUM($poolCol),0) as tech_stock FROM seedling_distribution WHERE technician_id = ? AND seedling_id = ?");
        $stockStmt->execute([$technician_id, $seedling_id]);
        $tech_stock = (int)$stockStmt->fetchColumn();

        $pdo->commit();
        echo json_encode(['success' => true, 'allocation_id' => $allocation_id, 'deleted' => true, 'returned_quantity' => $old_qty, 'tech_stock' => $tech_stock]);
        exit();
    }

    $new_qty = $old_qty;
    if ($set_quantity !== null) {
        $new_qty = max(0, $set_quantity);
    } else {
        $new_qty = max(0, $old_qty + $delta);
    }

    $diff = $new_qty - $old_qty;

    if ($diff > 0) {
        $need = $diff;
        $rowStmt = $pdo->prepare("SELECT distribution_id, quantity, seedling_qty, seednut_qty, inventory_batch_item_id
                                   FROM seedling_distribution
                                   WHERE technician_id = ? AND seedling_id = ? AND $poolCol > 0
                                   ORDER BY date_received ASC FOR UPDATE");
        $rowStmt->execute([$technician_id, $seedling_id]);
        $rowsDist = $rowStmt->fetchAll(PDO::FETCH_ASSOC);

        $totalAvailable = 0;
        foreach ($rowsDist as $rd) $totalAvailable += (int)$rd[$poolCol];
        if ($totalAvailable < $need) {
            throw new Exception('Insufficient ' . $item_type . ' stock to increase allocation');
        }

        $sourceLines = [];
        foreach ($rowsDist as $rd) {
            if ($need <= 0) break;
            $take = min($need, (int)$rd[$poolCol]);
            $newPoolVal = (int)$rd[$poolCol] - $take;
            $otherVal = (int)$rd[$otherCol];
            $newQuantity = max(0, (int)$rd['quantity'] - $take);

            if (!empty($rd['inventory_batch_item_id'])) {
                $lineId = (int)$rd['inventory_batch_item_id'];
                $sourceLines[$lineId] = ($sourceLines[$lineId] ?? 0) + $take;
            }

            if ($newPoolVal <= 0 && $otherVal <= 0) {
                $d = $pdo->prepare("UPDATE seedling_distribution SET seedling_qty = 0, seednut_qty = 0, quantity = 0 WHERE distribution_id = ?");
                $d->execute([$rd['distribution_id']]);
            } else {
                $u = $pdo->prepare("UPDATE seedling_distribution SET $poolCol = ?, quantity = ? WHERE distribution_id = ?");
                $u->execute([$newPoolVal, $newQuantity, $rd['distribution_id']]);
            }
            $need -= $take;
        }

        if ($sourceLines) {
            arsort($sourceLines);
            $inventoryBatchItemId = (int)array_key_first($sourceLines);
        }
    } elseif ($diff < 0) {

        $returnQty = -$diff;
        $ins = $pdo->prepare("INSERT INTO seedling_distribution
                               (technician_id, seedling_id, quantity, seedling_qty, seednut_qty, date_received, inventory_batch_item_id)
                               VALUES (?, ?, ?, ?, ?, NOW(), ?)");
        $seedlingQty = ($item_type === 'seedling') ? $returnQty : 0;
        $seednutQty  = ($item_type === 'seednut')  ? $returnQty : 0;
        $ins->execute([$technician_id, $seedling_id, $returnQty, $seedlingQty, $seednutQty, $inventoryBatchItemId]);
    }

    $updAlloc = $pdo->prepare("UPDATE farmer_allocations SET quantity_given = ?, inventory_batch_item_id = ? WHERE allocation_id = ?");
    $updAlloc->execute([$new_qty, $inventoryBatchItemId, $allocation_id]);


    $stockStmt = $pdo->prepare("SELECT COALESCE(SUM($poolCol),0) as tech_stock FROM seedling_distribution WHERE technician_id = ? AND seedling_id = ?");
    $stockStmt->execute([$technician_id, $seedling_id]);
    $tech_stock = (int)$stockStmt->fetchColumn();

    $pdo->commit();

    echo json_encode(['success' => true, 'allocation_id' => $allocation_id, 'new_quantity' => $new_qty, 'tech_stock' => $tech_stock]);
    exit();

} catch (Exception $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
    exit();
}

?> 
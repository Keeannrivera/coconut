<?php
session_start();
require_once '../database/db_connect.php';
// Makes sure the Admin's inventory batch column exists on the distribution and
// allocation tables before this endpoint writes it.
require_once '../database/inventory_batches.php';
ensureInventoryBatchSchema($pdo);

function createNextBatch(PDO $pdo, int $farmer_id, int $technician_id): int {
    // Every distribution starts a brand new batch (Batch 1, 2, 3, ...). Close
    // any lingering open batch first so the farmer's numbering always advances
    // from their previous distribution records even if an old open batch is
    // still around; the number is MAX(batch_number) + 1.
    $closeAny = $pdo->prepare("UPDATE farmer_batches SET status = 'Completed', date_closed = NOW() WHERE farmer_id = ? AND technician_id = ? AND status = 'Open'");
    $closeAny->execute([$farmer_id, $technician_id]);

    $maxAttempts = 5;
    $lastError = null;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        // MAX(batch_number) rather than COUNT(*) so numbering stays correct
        // even if a batch row is ever deleted.
        $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(batch_number), 0) FROM farmer_batches WHERE farmer_id = ?");
        $maxStmt->execute([$farmer_id]);
        $batchNumber = ((int)$maxStmt->fetchColumn()) + 1;
        $label = "Batch " . $batchNumber;

        try {
            $ins = $pdo->prepare("INSERT INTO farmer_batches (farmer_id, technician_id, batch_number, batch_label, status, date_opened) VALUES (?, ?, ?, ?, 'Open', NOW())");
            $ins->execute([$farmer_id, $technician_id, $batchNumber, $label]);
            return (int)$pdo->lastInsertId();
        } catch (PDOException $e) {
            $isDuplicate = ($e->getCode() === '23000') && (stripos($e->getMessage(), 'uniq_farmer_batch_number') !== false);
            if (!$isDuplicate) {
                throw $e; // some other DB error — don't mask it, let it bubble up
            }
            $lastError = $e;
            // Someone else just took that batch number — loop and recompute
            // the next one rather than failing the whole submission.
        }
    }

    // Only reachable if every attempt hit a genuine collision, which points
    // to something more structurally wrong (e.g. locking not actually
    // working) than an ordinary one-off race.
    throw $lastError;
}

/**
 * Locks and reads one variety pool for this technician, oldest delivery first.
 * Returns a mutable cursor: rows carry the units still available in them, so
 * drainPool() can hand units out to several farmers from the same pool.
 */
function loadPool(PDO $pdo, int $technician_id, string $key): array {
    $parts = explode('|', $key, 2);
    $seedling_id = (int)($parts[0] ?? 0);
    $item_type = strtolower(trim($parts[1] ?? 'seedling'));
    if (!in_array($item_type, ['seedling', 'seednut'], true)) {
        $item_type = 'seedling';
    }
    $poolCol = ($item_type === 'seednut') ? 'seednut_qty' : 'seedling_qty';
    $otherCol = ($item_type === 'seednut') ? 'seedling_qty' : 'seednut_qty';

    $nameStmt = $pdo->prepare("SELECT seedling_name FROM coconut_seedlings WHERE seedling_id = ?");
    $nameStmt->execute([$seedling_id]);
    $nameRow = $nameStmt->fetch(PDO::FETCH_ASSOC);
    $label = trim((string)($nameRow['seedling_name'] ?? '')) ?: ('Variety #' . $seedling_id);

    $stmt = $pdo->prepare("SELECT distribution_id, distribution_batch_id, inventory_batch_item_id, quantity, seedling_qty, seednut_qty
                            FROM seedling_distribution
                            WHERE technician_id = ? AND seedling_id = ? AND $poolCol > 0
                            ORDER BY date_received ASC FOR UPDATE");
    $stmt->execute([$technician_id, $seedling_id]);

    $rows = [];
    $available = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $dr) {
        $left = (int)$dr[$poolCol];
        $rows[] = [
            'distribution_id' => (int)$dr['distribution_id'],
            'dist_batch'      => ($dr['distribution_batch_id'] === null) ? null : (int)$dr['distribution_batch_id'],
            'inv_line'        => empty($dr['inventory_batch_item_id']) ? null : (int)$dr['inventory_batch_item_id'],
            'quantity'        => (int)$dr['quantity'],
            'other'           => (int)$dr[$otherCol],
            'left'            => $left,
        ];
        $available += $left;
    }

    return [
        'seedling_id' => $seedling_id,
        'item_type'   => $item_type,
        'label'       => $label,
        'poolCol'     => $poolCol,
        'rows'        => $rows,
        'idx'         => 0,
        'available'   => $available,
    ];
}

/**
 * Draws $need units out of a pool, oldest delivery first, updating each
 * seedling_distribution row as it goes and reporting which batches supplied
 * the units so the allocation stays traceable.
 */
function drainPool(PDO $pdo, array &$pool, int $need): array {
    $contrib = ['dist' => [], 'inv' => []];

    while ($need > 0) {
        if (!isset($pool['rows'][$pool['idx']])) {
            throw new Exception("Not enough " . $pool['item_type'] . " stock for " . $pool['label'] . ". Allocation cancelled.");
        }
        $i = $pool['idx'];
        $row = $pool['rows'][$i];
        $left = (int)$row['left'];

        if ($left <= 0) {
            $pool['idx']++;
            continue;
        }

        $take = min($need, $left);
        $newPoolVal = $left - $take;
        $newQuantity = max(0, (int)$row['quantity'] - $take);

        if ($row['dist_batch'] !== null) {
            $db = (int)$row['dist_batch'];
            $contrib['dist'][$db] = ($contrib['dist'][$db] ?? 0) + $take;
        }
        if ($row['inv_line'] !== null) {
            $li = (int)$row['inv_line'];
            $contrib['inv'][$li] = ($contrib['inv'][$li] ?? 0) + $take;
        }

        if ($newPoolVal <= 0 && (int)$row['other'] <= 0) {
            $d = $pdo->prepare("UPDATE seedling_distribution SET seedling_qty = 0, seednut_qty = 0, quantity = 0 WHERE distribution_id = ?");
            $d->execute([$row['distribution_id']]);
        } else {
            // Keep the legacy combined `quantity` column in sync with the pool
            // it was drawn from, since other parts of the app (inventory panel,
            // update_stock.php, get_allocations.php) still read `quantity`.
            $u = $pdo->prepare("UPDATE seedling_distribution SET {$pool['poolCol']} = ?, quantity = ? WHERE distribution_id = ?");
            $u->execute([$newPoolVal, $newQuantity, $row['distribution_id']]);
        }

        $pool['rows'][$i]['left'] = $newPoolVal;
        $pool['available'] -= $take;
        $need -= $take;

        if ($newPoolVal <= 0) {
            $pool['idx']++;
        }
    }

    return $contrib;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_SESSION['technician_id']) && is_numeric($_SESSION['technician_id'])) {
        $current_tech_id = (int) $_SESSION['technician_id'];
    } else {
        header("Location: ../technician_login.php");
        exit();
    }

    // Every farmer carries their OWN list of varieties, because different
    // farmers are given different seedlings. The form posts:
    //   alloc[<farmer_id>][<row>][key] = "26|seedling"
    //   alloc[<farmer_id>][<row>][qty] = 5
    // so a quantity only ever applies to the farmer it was entered for.
    $farmer_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['farmer_ids'] ?? [])), static function (int $farmerId): bool {
        return $farmerId > 0;
    })));

    // Normalise to farmerId => [key => qty], collapsing a repeated variety so
    // one farmer can never be handed the same variety twice in one submission.
    $plans = [];
    foreach ((array)($_POST['alloc'] ?? []) as $raw_farmer_id => $raw_rows) {
        $farmer_id = (int)$raw_farmer_id;
        if ($farmer_id <= 0) continue;

        $lines = [];
        foreach ((array)$raw_rows as $raw_row) {
            $row = (array)$raw_row;
            $parts = explode('|', trim((string)($row['key'] ?? '')), 2);
            $seedling_id = (int)($parts[0] ?? 0);
            $qty = (int)($row['qty'] ?? 0);
            if ($seedling_id <= 0 || $qty <= 0) continue;

            $item_type = strtolower(trim($parts[1] ?? 'seedling'));
            if (!in_array($item_type, ['seedling', 'seednut'], true)) {
                $item_type = 'seedling';
            }
            $lines[$seedling_id . '|' . $item_type] = ($lines[$seedling_id . '|' . $item_type] ?? 0) + $qty;
        }

        if ($lines) {
            $plans[$farmer_id] = $lines;
        }
    }
    ksort($plans);

    if (empty($farmer_ids)) {
        die("Invalid form submission. Please select at least one beneficiary.");
    }
    if (empty($plans)) {
        header("Location: allocate_resources.php?error=" . urlencode("Enter a quantity for at least one variety before confirming."));
        exit();
    }

    try {

        $pdo->beginTransaction();

        // Confirm this farmer actually belongs to this technician, AND take
        // a row lock on the farmer for the rest of this transaction. This
        // serializes concurrent submissions for the SAME farmer (double
        // clicks, retried requests, multiple tabs) so two transactions can
        // never both see "no Open batch", both compute the same next batch
        // number, and both try to insert it.
        //
        // NOTE: this only has effect if `farmers` (and `farmer_batches`) use
        // the InnoDB storage engine — on MyISAM, transactions and FOR
        // UPDATE are silently no-ops. Worth confirming with:
        //   SHOW TABLE STATUS WHERE Name IN ('farmers','farmer_batches');
        $farmerPlaceholders = implode(',', array_fill(0, count($farmer_ids), '?'));
        $farmerCheck = $pdo->prepare("SELECT farmer_id, first_name, last_name FROM farmers WHERE farmer_id IN ($farmerPlaceholders) AND technician_id = ? FOR UPDATE");
        $farmerCheck->execute(array_merge($farmer_ids, [$current_tech_id]));
        $farmerRows = $farmerCheck->fetchAll(PDO::FETCH_ASSOC);

        $farmerNames = [];
        foreach ($farmerRows as $fr) {
            $farmerNames[(int)$fr['farmer_id']] = trim($fr['first_name'] . ' ' . $fr['last_name']);
        }
        $authorizedFarmerIds = array_keys($farmerNames);
        sort($authorizedFarmerIds);
        $requestedFarmerIds = $farmer_ids;
        sort($requestedFarmerIds);
        if ($authorizedFarmerIds !== $requestedFarmerIds) {
            throw new Exception("You are not authorized to distribute to one or more selected beneficiaries.");
        }

        // A ticked farmer with nothing filled in is nearly always an oversight,
        // and createNextBatch() would still open (and close) a batch for them.
        $farmersWithoutPlan = array_diff($farmer_ids, array_keys($plans));
        if ($farmersWithoutPlan) {
            $labels = [];
            foreach ($farmersWithoutPlan as $missing_id) {
                $labels[] = $farmerNames[$missing_id] ?? ('Beneficiary #' . $missing_id);
            }
            throw new Exception("Enter a quantity for at least one variety for " . implode(', ', $labels) . ", or untick them.");
        }

        // Lock every pool this submission touches up front, then check the TOTAL
        // needed per variety across ALL farmers. Each farmer can be given a
        // different quantity of the same variety, so the ceiling is the sum of
        // their requests, not any single farmer's number.
        $pools = [];
        $neededByKey = [];
        foreach ($plans as $farmer_id => $lines) {
            foreach ($lines as $key => $qty) {
                if (!isset($pools[$key])) {
                    $pools[$key] = loadPool($pdo, $current_tech_id, $key);
                }
                $neededByKey[$key] = ($neededByKey[$key] ?? 0) + $qty;
            }
        }

        $shortages = [];
        foreach ($neededByKey as $key => $needed) {
            $available = $pools[$key]['available'];
            if ($available < $needed) {
                $shortages[] = $pools[$key]['label'] . ": " . number_format($needed)
                    . " needed across the selected beneficiaries but only " . number_format($available) . " available";
            }
        }
        if ($shortages) {
            throw new Exception("Not enough stock. Allocation cancelled. " . implode("; ", $shortages) . ".");
        }

        foreach ($plans as $farmer_id => $lines) {
            // Start (or create) the farmer's next batch automatically from
            // their previous distribution records.
            $batch_id = createNextBatch($pdo, $farmer_id, $current_tech_id);

            foreach ($lines as $key => $qty_to_give) {
                $pool = $pools[$key];
                $contrib = drainPool($pdo, $pool, $qty_to_give);
                $pools[$key] = $pool; // keep the cursor advanced for the next farmer

                // The batch that supplied the largest share of this allocation wins;
                // existing (pre-migration) rows keep a NULL and fall back to the
                // display-time attribution in the admin batch report.
                $distBatchId = null;
                if ($contrib['dist']) {
                    arsort($contrib['dist']);
                    $distBatchId = (int)array_key_first($contrib['dist']);
                }

                $inventoryBatchItemId = null;
                if ($contrib['inv']) {
                    arsort($contrib['inv']);
                    $inventoryBatchItemId = (int)array_key_first($contrib['inv']);
                }

                $sqlAllocate = "INSERT INTO farmer_allocations
                                (farmer_id, technician_id, seedling_id, item_type, batch_id, distribution_batch_id, quantity_given, date_distributed, inventory_batch_item_id)
                                VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)";

                $stmtAllocate = $pdo->prepare($sqlAllocate);
                $stmtAllocate->execute([
                    $farmer_id,
                    $current_tech_id,
                    (int)$pool['seedling_id'],
                    $pool['item_type'],
                    $batch_id,
                    $distBatchId,
                    $qty_to_give,
                    $inventoryBatchItemId,
                ]);
            }

            // The technician no longer manually closes a batch — once a
            // distribution to this batch is successfully submitted, it's
            // considered done. createNextBatch() always starts a fresh batch that
            // advances by one from the farmer's previous distribution records
            // (Batch 1, Batch 2, Batch 3, ...).
            $closeStmt = $pdo->prepare("UPDATE farmer_batches SET status = 'Completed', date_closed = NOW() WHERE batch_id = ?");
            $closeStmt->execute([$batch_id]);
        }

        $pdo->commit();

        header("Location: allocate_resources.php?success=1");
        exit();

    } catch (PDOException $e) {

        $pdo->rollBack();

        if ($e->getCode() === '23000' && stripos($e->getMessage(), 'uniq_farmer_batch_number') !== false) {
            // Should no longer occur now that batch_number is set
            // explicitly, but kept as a final safety net.
            $error = urlencode("That batch number was just taken by another request. Please try submitting again.");
        } else {
            $error = urlencode("A database error occurred. Please try again.");
        }
        header("Location: allocate_resources.php?error=$error");
        exit();

    } catch (Exception $e) {

        $pdo->rollBack();

        $error = urlencode($e->getMessage());
        header("Location: allocate_resources.php?error=$error");
        exit();
    }

} else {

    header("Location: allocate_resources.php");
    exit();
}
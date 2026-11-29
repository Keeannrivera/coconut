<?php
session_start();

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

$full_name = $_SESSION['full_name'] ?? "Admin";

require_once 'database/db_connect.php';

if (!isset($pdo)) {
    die("Database connection failed.");
}

$message = $_GET['msg'] ?? "";
$status  = $_GET['status'] ?? "";
require_once 'database/batch_status.php';
$batchLifecycle      = buildBatchLifecycleReport($pdo);
$batchReportData     = $batchLifecycle['report'];
$techFirstBatchLabel = $batchLifecycle['labels'];

require_once 'database/inventory_batches.php';
$inventoryBatchesReady = ensureInventoryBatchSchema($pdo);
$inventoryBatchOptions  = $inventoryBatchesReady ? inventoryBatchDistributionOptions($pdo) : [];
$inventoryBatchTrace    = $inventoryBatchesReady ? buildInventoryBatchTrace($pdo) : [
    'batches' => [],
    'legacy'  => [],
    'totals'  => ['received' => 0, 'distributed' => 0, 'remaining' => 0,
                  'planted' => 0, 'alive' => 0, 'dead' => 0, 'survival_rate' => null],
];

function redirectDistribution(string $status, string $message): void
{
    header("Location: distribution.php?status=" . $status . "&msg=" . urlencode($message));
    exit;
}

function createTechnicianDistributionBatch(PDO $pdo, int $technicianId): array
{
    $lastError = null;

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(batch_number), 0) FROM distribution_batches WHERE technician_id = ?");
        $maxStmt->execute([$technicianId]);
        $batchNumber = ((int)$maxStmt->fetchColumn()) + 1;
        $batchLabel  = "Batch " . $batchNumber;

        try {
            $ins = $pdo->prepare("INSERT INTO distribution_batches (technician_id, batch_number, batch_label, status, date_opened) VALUES (?, ?, ?, 'Open', NOW())");
            $ins->execute([$technicianId, $batchNumber, $batchLabel]);
            return ['id' => (int)$pdo->lastInsertId(), 'label' => $batchLabel];
        } catch (PDOException $e) {
            $isDuplicate = ($e->getCode() === '23000') && stripos($e->getMessage(), 'uniq_tech_batch_number') !== false;
            if (!$isDuplicate) {
                throw $e;
            }
            $lastError = $e;
        }
    }

    throw $lastError ?? new Exception("Could not create a new batch. Please try again.");
}

if (isset($_POST['distribute']) && ($_POST['multi_mode'] ?? '0') === '1') {
    $technician_id = (int)($_POST['technician_id'] ?? 0);
    $batch_id      = isset($_POST['batch_id']) && $_POST['batch_id'] !== '' ? (int)$_POST['batch_id'] : 0;
    $start_new     = isset($_POST['start_new_batch']) && (int)$_POST['start_new_batch'] === 1;
    $rawRows       = isset($_POST['multi']) && is_array($_POST['multi']) ? $_POST['multi'] : [];

    if ($technician_id <= 0 || (!$start_new && $batch_id <= 0)) {
        redirectDistribution('error', "Please select a technician and a distribution batch");
    }

    $entries     = [];
    $seenItemIds = [];
    foreach ($rawRows as $r) {
        if (!is_array($r)) { continue; }

        $itemId = (int)($r['item_id'] ?? 0);
        $qty    = (int)($r['qty'] ?? 0);

        if ($itemId <= 0 && $qty <= 0) { continue; } // untouched row

        if ($itemId <= 0 || $qty <= 0) {
            redirectDistribution('error', "Every row needs an inventory batch and a quantity of at least 1");
        }
        if (isset($seenItemIds[$itemId])) {
            redirectDistribution('error', "The same inventory batch was added twice. Combine the quantities into one row");
        }

        $seenItemIds[$itemId] = true;
        $entries[] = ['item_id' => $itemId, 'qty' => $qty];
    }

    if (count($entries) === 0) {
        redirectDistribution('error', "Add at least one inventory batch and a quantity to distribute");
    }

    // Always lock rows in the same order so two admins can never deadlock each other.
    usort($entries, function ($a, $b) { return $a['item_id'] <=> $b['item_id']; });
    $totalQty = (int)array_sum(array_column($entries, 'qty'));

    try {
        $pdo->beginTransaction();

        $techStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
        $techStmt->execute([$technician_id]);
        $techName = $techStmt->fetchColumn();
        if ($techName === false) {
            $pdo->rollBack();
            redirectDistribution('error', "Selected technician was not found");
        }

        // 1) Lock every inventory batch line and make sure each one still has enough.
        $itemStmt = $pdo->prepare("
            SELECT ibi.inventory_batch_item_id, ibi.seedling_id,
                   ib.batch_label, cs.seedling_name
            FROM inventory_batch_items ibi
            JOIN inventory_batches ib ON ib.inventory_batch_id = ibi.inventory_batch_id
            LEFT JOIN coconut_seedlings cs ON cs.seedling_id = ibi.seedling_id
            WHERE ibi.inventory_batch_item_id = ?
            FOR UPDATE
        ");

        $lines          = [];
        $neededByStock  = []; // seedling_id => total requested across all lines
        foreach ($entries as $entry) {
            $itemStmt->execute([$entry['item_id']]);
            $item = $itemStmt->fetch(PDO::FETCH_ASSOC);

            if (!$item) {
                $pdo->rollBack();
                redirectDistribution('error', "A selected inventory batch was not found");
            }

            $lineLabel = $item['batch_label'] . ' — ' . ($item['seedling_name'] ?: 'Unnamed variety');
            $remaining = inventoryBatchLineRemaining($pdo, $entry['item_id']);

            if ($entry['qty'] > $remaining) {
                $pdo->rollBack();
                redirectDistribution('error', "Not enough seedlings left in " . $lineLabel . "! (Remaining: " . $remaining . ", requested: " . $entry['qty'] . ")");
            }

            $seedlingId = (int)$item['seedling_id'];
            $neededByStock[$seedlingId] = ($neededByStock[$seedlingId] ?? 0) + $entry['qty'];
            $lines[] = ['item_id' => $entry['item_id'], 'seedling_id' => $seedlingId, 'qty' => $entry['qty'], 'label' => $lineLabel];
        }

        // 2) Lock and check the stock of each variety (two lines can share a variety).
        ksort($neededByStock);
        $stockStmt = $pdo->prepare("SELECT available_stock FROM coconut_seedlings WHERE seedling_id = ? FOR UPDATE");
        foreach ($neededByStock as $seedlingId => $needed) {
            $stockStmt->execute([$seedlingId]);
            $stockRow = $stockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$stockRow) {
                $pdo->rollBack();
                redirectDistribution('error', "A selected seedling type was not found");
            }
            if ($needed > (int)$stockRow['available_stock']) {
                $pdo->rollBack();
                redirectDistribution('error', "Not enough seedlings! (Available: " . $stockRow['available_stock'] . ", requested: " . $needed . ")");
            }
        }

        // 3) One distribution batch for the whole run.
        if ($start_new) {
            $newBatch        = createTechnicianDistributionBatch($pdo, $technician_id);
            $resolvedBatchId = $newBatch['id'];
            $resolvedLabel   = $newBatch['label'];
        } else {
            $openStmt = $pdo->prepare("SELECT batch_label FROM distribution_batches WHERE batch_id = ? AND technician_id = ? AND status = 'Open' FOR UPDATE");
            $openStmt->execute([$batch_id, $technician_id]);
            $existingLabel = $openStmt->fetchColumn();
            if ($existingLabel === false) {
                $pdo->rollBack();
                redirectDistribution('error', "Selected batch was not found or is already completed");
            }
            $resolvedBatchId = $batch_id;
            $resolvedLabel   = $existingLabel;
        }

        // 4) One record per inventory batch line, then deduct stock per variety.
        $insStmt = $pdo->prepare("
            INSERT INTO seedling_distribution (distribution_batch_id, technician_id, seedling_id, quantity, original_qty, seedling_qty, date_received, status, transaction_type, farmer_id, inventory_batch_item_id)
            VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'Received', 'IN', NULL, ?)
        ");
        $summary = [];
        foreach ($lines as $line) {
            $insStmt->execute([
                $resolvedBatchId, $technician_id, $line['seedling_id'],
                $line['qty'], $line['qty'], $line['qty'], $line['item_id']
            ]);
            $summary[] = $line['label'] . ': ' . number_format($line['qty']);
        }

        $stockUpd = $pdo->prepare("UPDATE coconut_seedlings SET available_stock = available_stock - ? WHERE seedling_id = ?");
        foreach ($neededByStock as $seedlingId => $needed) {
            $stockUpd->execute([$needed, $seedlingId]);
        }

        $pdo->commit();

        redirectDistribution('success',
            "Distributed " . number_format($totalQty) . " seedling(s) to " . $techName . " under " . $resolvedLabel
            . " (" . count($lines) . " inventory batch line" . (count($lines) === 1 ? '' : 's') . "): "
            . implode('; ', $summary) . "."
        );
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        redirectDistribution('error', "Error: " . $e->getMessage());
    }
}

if (isset($_POST['distribute'])) {
    $technician_id = (int)($_POST['technician_id'] ?? 0);
    $seedling_id   = (int)($_POST['seedling_id'] ?? 0);
    $seedling_qty  = isset($_POST['seedling_qty']) && $_POST['seedling_qty'] !== '' ? (int)$_POST['seedling_qty'] : 0;
    $batch_id      = isset($_POST['batch_id']) && $_POST['batch_id'] !== '' ? (int)$_POST['batch_id'] : 0;
    $start_new     = isset($_POST['start_new_batch']) && (int)$_POST['start_new_batch'] === 1;
    // Inventory batch line the seedlings are handed out from. Always set once
    // any batch has been received, so the delivery is never left untraceable.
    $batch_item_id = isset($_POST['inventory_batch_item_id']) && $_POST['inventory_batch_item_id'] !== ''
        ? (int)$_POST['inventory_batch_item_id']
        : 0;

    if ($seedling_qty <= 0) {
        header("Location: distribution.php?status=error&msg=" . urlencode("Enter the number of seedlings to distribute"));
        exit;
    }

    if ($technician_id <= 0 || (!$start_new && $batch_id <= 0)
        || ($batch_item_id <= 0 && $seedling_id <= 0)) {
        header("Location: distribution.php?status=error&msg=" . urlencode("Please select a technician, the inventory batch, and a seedling variety"));
        exit;
    }

    try {
        $pdo->beginTransaction();

        // Resolve the inventory batch line first: it decides the variety, so the
        // modal can never pair one batch with a different variety.
        $batchItemLabel   = '';
        $batchItemRemain  = null;
        if ($batch_item_id > 0) {
            $itemStmt = $pdo->prepare("
                SELECT ibi.inventory_batch_item_id, ibi.seedling_id, ibi.total_quantity_received,
                       ib.batch_label, ib.batch_number, ib.date_received,
                       cs.seedling_name, cs.variety
                FROM inventory_batch_items ibi
                JOIN inventory_batches ib ON ib.inventory_batch_id = ibi.inventory_batch_id
                LEFT JOIN coconut_seedlings cs ON cs.seedling_id = ibi.seedling_id
                WHERE ibi.inventory_batch_item_id = ?
                FOR UPDATE
            ");
            $itemStmt->execute([$batch_item_id]);
            $batchItem = $itemStmt->fetch(PDO::FETCH_ASSOC);

            if (!$batchItem) {
                $pdo->rollBack();
                header("Location: distribution.php?status=error&msg=" . urlencode("Selected inventory batch was not found"));
                exit;
            }

            $seedling_id  = (int)$batchItem['seedling_id'];
            $batchItemLabel = $batchItem['batch_label'] . ' — ' . ($batchItem['seedling_name'] ?: 'Unnamed variety');
            $batchItemRemain = inventoryBatchLineRemaining($pdo, $batch_item_id);

            if ($seedling_qty > $batchItemRemain) {
                $pdo->rollBack();
                header("Location: distribution.php?status=error&msg=" . urlencode(
                    "Not enough seedlings left in this batch! (Remaining: " . $batchItemRemain . ")"
                ));
                exit;
            }
        }

        if ($start_new) {
            $maxAttempts = 5;
            $newBatchId  = null;
            $lastError   = null;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(batch_number), 0) FROM distribution_batches WHERE technician_id = ?");
                $maxStmt->execute([$technician_id]);
                $batchNumber = ((int)$maxStmt->fetchColumn()) + 1;
                $batchLabel  = "Batch " . $batchNumber;

                try {
                    $ins = $pdo->prepare("INSERT INTO distribution_batches (technician_id, batch_number, batch_label, status, date_opened) VALUES (?, ?, ?, 'Open', NOW())");
                    $ins->execute([$technician_id, $batchNumber, $batchLabel]);
                    $newBatchId = (int)$pdo->lastInsertId();
                    break;
                } catch (PDOException $e) {
                    $isDuplicate = ($e->getCode() === '23000') && stripos($e->getMessage(), 'uniq_tech_batch_number') !== false;
                    if (!$isDuplicate) {
                        throw $e;
                    }
                    $lastError = $e;
                }
            }

            if ($newBatchId === null) {
                throw $lastError ?? new Exception("Could not create a new batch. Please try again.");
            }

            $resolvedBatchId = $newBatchId;
        } else {
            $batchStmt = $pdo->prepare("SELECT batch_id FROM distribution_batches WHERE batch_id = ? AND technician_id = ? AND status = 'Open' FOR UPDATE");
            $batchStmt->execute([$batch_id, $technician_id]);

            if (!$batchStmt->fetch()) {
                $pdo->rollBack();
                header("Location: distribution.php?status=error&msg=" . urlencode("Selected batch was not found or is already completed"));
                exit;
            }

            $resolvedBatchId = $batch_id;
        }

        $stmt = $pdo->prepare("SELECT available_stock FROM coconut_seedlings WHERE seedling_id = ? FOR UPDATE");
        $stmt->execute([$seedling_id]);
        $stock = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$stock) {
            $pdo->rollBack();
            header("Location: distribution.php?status=error&msg=" . urlencode("Selected seedling type was not found"));
            exit;
        }

        if ($seedling_qty > (int)$stock['available_stock']) {
            $pdo->rollBack();
            header("Location: distribution.php?status=error&msg=" . urlencode("Not enough seedlings! (Available: " . $stock['available_stock'] . ")"));
            exit;
        }

        $stmt = $pdo->prepare("UPDATE coconut_seedlings SET available_stock = available_stock - ? WHERE seedling_id = ?");
        $stmt->execute([$seedling_qty, $seedling_id]);

        $stmt = $pdo->prepare("
            INSERT INTO seedling_distribution (distribution_batch_id, technician_id, seedling_id, quantity, original_qty, seedling_qty, date_received, status, transaction_type, farmer_id, inventory_batch_item_id)
            VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'Received', 'IN', NULL, ?)
        ");
        $stmt->execute([$resolvedBatchId, $technician_id, $seedling_id, $seedling_qty, $seedling_qty, $seedling_qty, $batch_item_id > 0 ? $batch_item_id : null]);

        $labelStmt = $pdo->prepare("SELECT batch_label FROM distribution_batches WHERE batch_id = ?");
        $labelStmt->execute([$resolvedBatchId]);
        $batchLabel = $labelStmt->fetchColumn() ?: 'Batch';

        $pdo->commit();

        $successMsg = "Distributed " . $seedling_qty . " seedling(s) to the technician under " . $batchLabel . "!";
        if ($batchItemLabel !== '') {
            $successMsg .= " Traced to inventory " . $batchItemLabel . ".";
        }

        header("Location: distribution.php?status=success&msg=" . urlencode($successMsg));
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        header("Location: distribution.php?status=error&msg=" . urlencode("Error: " . $e->getMessage()));
        exit;
    }
}

if (isset($_POST['complete_batch'])) {
    $batchId = (int)($_POST['batch_id'] ?? 0);

    if ($batchId > 0) {
        $compStmt = $pdo->prepare("UPDATE distribution_batches SET status = 'Completed', date_closed = NOW() WHERE batch_id = ? AND status = 'Open'");
        $compStmt->execute([$batchId]);
        header("Location: distribution.php?status=success&msg=" . urlencode("Batch marked as completed"));
        exit;
    }
}

$total_seedlings = $pdo->query("SELECT COALESCE(SUM(available_stock),0) FROM coconut_seedlings")->fetchColumn() ?? 0;

$seedlings = $pdo->query("
    SELECT seedling_id, seedling_name, variety, available_stock 
    FROM coconut_seedlings WHERE available_stock > 0 ORDER BY seedling_name
")->fetchAll(PDO::FETCH_ASSOC);

$technicians = $pdo->query("SELECT technician_id, full_name FROM technicians ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);

// Get assigned municipalities (with province) per technician for the distribute modal
$techMunicipalities = $pdo->query("
    SELECT technician_id, province, municipality 
    FROM technician_municipalities 
    WHERE municipality IS NOT NULL AND municipality != '' 
    ORDER BY province, municipality
")->fetchAll(PDO::FETCH_ASSOC);

$techMuniMap   = [];
$techAreas     = [];
foreach ($techMunicipalities as $tm) {
    $techMuniMap[$tm['technician_id']][] = $tm['municipality'];
    $areaKey = $tm['province'] . '|' . $tm['municipality'];
    $techAreas[$tm['technician_id']][$areaKey] = true;
}

// Open distribution batches per technician, used by the distribute modal batch picker
$openBatches = $pdo->query("
    SELECT batch_id, technician_id, batch_label FROM distribution_batches 
    WHERE status = 'Open' ORDER BY technician_id, batch_number
")->fetchAll(PDO::FETCH_ASSOC);

$openBatchesByTech = [];
foreach ($openBatches as $ob) {
    $openBatchesByTech[$ob['technician_id']][] = $ob;
}

// Next available batch number per technician (for the "Start New Batch" option label)
$nextBatchByTech = [];
$batchMaxStmt = $pdo->query("SELECT technician_id, MAX(batch_number) AS mx FROM distribution_batches GROUP BY technician_id");
foreach ($batchMaxStmt->fetchAll(PDO::FETCH_ASSOC) as $bn) {
    $nextBatchByTech[(int)$bn['technician_id']] = (int)$bn['mx'] + 1;
}

// ---- Year / Month distribution filter ----
$monthNames = [
    1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
    5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
    9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
];

$filterYear = null;
if (isset($_GET['filter_year']) && $_GET['filter_year'] !== '' && ctype_digit($_GET['filter_year'])) {
    $y = (int)$_GET['filter_year'];
    if ($y >= 2000 && $y <= 2100) $filterYear = $y;
}

$filterMonth = null;
if (isset($_GET['filter_month']) && $_GET['filter_month'] !== '' && ctype_digit($_GET['filter_month'])) {
    $m = (int)$_GET['filter_month'];
    if ($m >= 1 && $m <= 12) $filterMonth = $m;
}

$filterDay = null;
if (isset($_GET['filter_day']) && $_GET['filter_day'] !== '' && ctype_digit($_GET['filter_day'])) {
    $d = (int)$_GET['filter_day'];
    if ($d >= 1 && $d <= 31) $filterDay = $d;
}

// Build the reusable date-filter fragment (applied to seedling_distribution.date_received)
$periodJoinFilter = "";
$periodParams = [];
if ($filterYear !== null) {
    $periodJoinFilter .= " AND YEAR(sd.date_received) = ?";
    $periodParams[] = $filterYear;
}
if ($filterMonth !== null) {
    $periodJoinFilter .= " AND MONTH(sd.date_received) = ?";
    $periodParams[] = $filterMonth;
}
if ($filterDay !== null) {
    $periodJoinFilter .= " AND DAY(sd.date_received) = ?";
    $periodParams[] = $filterDay;
}

// Distinct years that have distribution records, for the Year dropdown
$availableYears = $pdo->query("
    SELECT DISTINCT YEAR(date_received) as yr FROM seedling_distribution 
    WHERE farmer_id IS NULL AND date_received IS NOT NULL ORDER BY yr DESC
")->fetchAll(PDO::FETCH_COLUMN);
$currentYear = (int)date('Y');
if (!in_array($currentYear, $availableYears)) {
    array_unshift($availableYears, $currentYear);
    rsort($availableYears);
}

// Any selection made in the year/month/day dropdowns (used to show the "clear filter" link)
$hasAnyPeriodSelection = ($filterYear !== null || $filterMonth !== null || $filterDay !== null);

// The distributed totals are only revealed once the user has picked a year, a month, AND a day
$hasPeriodFilter = ($filterYear !== null && $filterMonth !== null && $filterDay !== null);

// Totals (seedlings distributed to technicians) are only queried once the full date is selected
$periodTotals = ['seedlings' => 0];
$periodByTechnician = [];
if ($hasPeriodFilter) {
    $periodTotalsStmt = $pdo->prepare("
        SELECT COALESCE(SUM(sd.original_qty),0) as seedlings
        FROM seedling_distribution sd
        WHERE sd.farmer_id IS NULL" . $periodJoinFilter . "
    ");
    $periodTotalsStmt->execute($periodParams);
    $periodTotals = $periodTotalsStmt->fetch(PDO::FETCH_ASSOC);

    // Per-technician, per-seedling-variety breakdown of what was distributed on the selected date
    $periodDetailStmt = $pdo->prepare("
        SELECT t.technician_id, t.full_name,
               cs.seedling_name, cs.variety,
               COALESCE(SUM(sd.original_qty),0) as seedlings
        FROM seedling_distribution sd
        JOIN technicians t ON sd.technician_id = t.technician_id
        LEFT JOIN coconut_seedlings cs ON sd.seedling_id = cs.seedling_id
        WHERE sd.farmer_id IS NULL" . $periodJoinFilter . "
        GROUP BY t.technician_id, t.full_name, cs.seedling_id, cs.seedling_name, cs.variety
        ORDER BY t.full_name, cs.seedling_name
    ");
    $periodDetailStmt->execute($periodParams);
    $periodDetailRows = $periodDetailStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($periodDetailRows as $row) {
        $techId = $row['technician_id'];
        if (!isset($periodByTechnician[$techId])) {
            $periodByTechnician[$techId] = [
                'name' => $row['full_name'],
                'seedlings' => 0,
                'varieties' => []
            ];
        }
        $periodByTechnician[$techId]['seedlings'] += (int)$row['seedlings'];
        $periodByTechnician[$techId]['varieties'][] = [
            'seedling_name' => $row['seedling_name'],
            'variety' => $row['variety'],
            'seedlings' => (int)$row['seedlings'],
        ];
    }
}

$periodLabel = $hasPeriodFilter ? ($monthNames[$filterMonth] . ' ' . $filterDay . ', ' . $filterYear) : '';

// ---- Per technician batch summary (admin -> technician distributions, seedlings only) ----
// For each batch: distributed = what the admin recorded (original_qty),
// remaining = what is still with the technician (seedling_qty),
// planted = derived from the actual records (distributed - remaining).
$batchRows = $pdo->query("
    SELECT t.technician_id, t.full_name,
           db.batch_id, db.batch_label, db.batch_number, db.status AS batch_status,
           sd.seedling_id, cs.seedling_name, cs.variety,
           COALESCE(SUM(sd.original_qty),0) AS distributed,
           COALESCE(SUM(sd.seedling_qty),0) AS remaining
    FROM technicians t
    LEFT JOIN seedling_distribution sd ON sd.technician_id = t.technician_id AND sd.farmer_id IS NULL
    LEFT JOIN coconut_seedlings cs ON sd.seedling_id = cs.seedling_id
    LEFT JOIN distribution_batches db ON sd.distribution_batch_id = db.batch_id
    GROUP BY t.technician_id, t.full_name, db.batch_id, db.batch_label, db.batch_number, db.status,
             sd.seedling_id, cs.seedling_name, cs.variety
    ORDER BY t.full_name, db.batch_number, cs.seedling_name
")->fetchAll(PDO::FETCH_ASSOC);

$technicianBatchData = [];
$techFirstRealBatch = [];
foreach ($batchRows as $row) {
    $techId = (int)$row['technician_id'];
    if (!isset($technicianBatchData[$techId])) {
        $technicianBatchData[$techId] = [
            'name' => $row['full_name'],
            'batches' => [],
            'totals' => ['distributed' => 0, 'remaining' => 0, 'planted' => 0],
        ];
    }

    $batchKey = $row['batch_id'] === null ? 'legacy' : 'batch_' . (int)$row['batch_id'];

    if (!isset($technicianBatchData[$techId]['batches'][$batchKey])) {
        $technicianBatchData[$techId]['batches'][$batchKey] = [
            'batch_id'    => $row['batch_id'] === null ? null : (int)$row['batch_id'],
            'label'       => $row['batch_label'] === null ? ($techFirstBatchLabel[$techId] ?? 'Batch 1') : $row['batch_label'],
            'status'      => $row['batch_status'] === null ? 'Open' : $row['batch_status'],
            'distributed' => 0,
            'remaining'   => 0,
            'planted'     => 0,
            'varieties'   => [],
        ];
    }

    if ($row['batch_id'] !== null && !isset($techFirstRealBatch[$techId])) {
        $techFirstRealBatch[$techId] = $batchKey;
    }

    $batch = &$technicianBatchData[$techId]['batches'][$batchKey];
    $batch['distributed'] += (int)$row['distributed'];
    $batch['remaining']   += (int)$row['remaining'];

    if ($row['seedling_name'] !== null) {
        $batch['varieties'][] = [
            'seedling_name' => $row['seedling_name'],
            'variety'       => $row['variety'],
            'distributed'   => (int)$row['distributed'],
            'remaining'     => (int)$row['remaining'],
        ];
    }

    $technicianBatchData[$techId]['totals']['distributed'] += (int)$row['distributed'];
    $technicianBatchData[$techId]['totals']['remaining']   += (int)$row['remaining'];
    unset($batch);
}

foreach ($technicianBatchData as &$td) {
    foreach ($td['batches'] as &$b) {
        $b['planted'] = max(0, $b['distributed'] - $b['remaining']);
    }
    unset($b);
    $td['totals']['planted'] = max(0, $td['totals']['distributed'] - $td['totals']['remaining']);
    unset($td);
}

foreach ($technicianBatchData as $techId => &$td) {
    if (isset($td['batches']['legacy']) && isset($techFirstRealBatch[$techId])) {
        $target = &$td['batches'][$techFirstRealBatch[$techId]];
        foreach (['distributed', 'remaining'] as $f) {
            $target[$f] += $td['batches']['legacy'][$f];
        }
        if (!empty($td['batches']['legacy']['varieties'])) {
            $target['varieties'] = array_merge($target['varieties'], $td['batches']['legacy']['varieties']);
        }
        $target['planted'] = max(0, $target['distributed'] - $target['remaining']);
        unset($target);
        unset($td['batches']['legacy']);
    }
}
unset($td);
?>

<!DOCTYPE html>
<html>
<head>
<title>Distribution System</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">

<style>
/* =====================================================================
   BASE LAYER: typography, layout helpers and components, all embedded.
   Page-specific styles further down override anything defined here.
   ===================================================================== */
html { -webkit-text-size-adjust: 100%; }
body { font-size: 1rem; line-height: 1.5; color: #212529; }
h2, h4, h5 { margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
h2 { font-size: calc(1.325rem + .9vw); }
h4 { font-size: calc(1.275rem + .3vw); }
h5 { font-size: 1.25rem; }
@media (min-width: 1200px) { h2 { font-size: 2rem; } h4 { font-size: 1.5rem; } }
p { margin-bottom: 1rem; }
strong, b { font-weight: bolder; }
small { font-size: .875em; }
a { color: #0d6efd; text-decoration: underline; }
label { display: inline-block; }
button, input, select, textarea { font-family: inherit; font-size: inherit; line-height: inherit; }
button { cursor: pointer; }
table { border-collapse: collapse; }
th { text-align: inherit; }

/* ---- Utilities ---- */
.d-flex { display: flex !important; }
.d-block { display: block !important; }
.d-none { display: none !important; }
.flex-wrap { flex-wrap: wrap !important; }
.flex-fill { flex: 1 1 auto !important; }
.align-items-center { align-items: center !important; }
.align-items-end { align-items: flex-end !important; }
.justify-content-between { justify-content: space-between !important; }
.justify-content-center { justify-content: center !important; }
.align-middle { vertical-align: middle !important; }
.w-100 { width: 100% !important; }
.text-center { text-align: center !important; }
.text-uppercase { text-transform: uppercase !important; }
.text-white { color: #fff !important; }
.text-dark { color: #212529 !important; }
.text-muted { color: #6c757d !important; }
.text-secondary { color: #6c757d !important; }
.text-success { color: #198754 !important; }
.text-danger { color: #dc3545 !important; }
.text-primary { color: #0d6efd !important; }
.text-warning { color: #ffc107 !important; }
.fs-6 { font-size: 1rem !important; }
.small { font-size: .875em; }
.fw-normal { font-weight: 400 !important; }
.fw-semibold { font-weight: 600 !important; }
.fw-bold { font-weight: 700 !important; }
.bg-white { background-color: #fff !important; }
.bg-light { background-color: #f8f9fa !important; }
.bg-secondary { background-color: #6c757d !important; }
.bg-success { background-color: #198754 !important; }
.bg-warning { background-color: #ffc107 !important; }
.bg-danger { background-color: #dc3545 !important; }
.bg-success.bg-opacity-10 { background-color: rgba(25, 135, 84, .1) !important; }
.border { border: 1px solid #dee2e6 !important; }
.border-0 { border: 0 !important; }
.border-top { border-top: 1px solid #dee2e6 !important; }
.border-start-0 { border-left-width: 0 !important; }
.border-end-0 { border-right-width: 0 !important; }
.shadow-sm { box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .075) !important; }
.shadow-lg { box-shadow: 0 1rem 3rem rgba(0, 0, 0, .175) !important; }
.opacity-50 { opacity: .5 !important; }
.p-0 { padding: 0 !important; }
.p-1 { padding: .25rem !important; }
.p-2 { padding: .5rem !important; }
.p-3 { padding: 1rem !important; }
.p-4 { padding: 1.5rem !important; }
.mb-0 { margin-bottom: 0 !important; }
.mb-1 { margin-bottom: .25rem !important; }
.mb-2 { margin-bottom: .5rem !important; }
.mb-3 { margin-bottom: 1rem !important; }
.mb-4 { margin-bottom: 1.5rem !important; }
.mt-2 { margin-top: .5rem !important; }
.mt-3 { margin-top: 1rem !important; }
.me-1 { margin-right: .25rem !important; }
.ms-1 { margin-left: .25rem !important; }
.me-2 { margin-right: .5rem !important; }
.ms-2 { margin-left: .5rem !important; }
.pt-1 { padding-top: .25rem !important; }
.pb-1 { padding-bottom: .25rem !important; }
.pt-2 { padding-top: .5rem !important; }
.pb-2 { padding-bottom: .5rem !important; }
.pt-3 { padding-top: 1rem !important; }
.pb-3 { padding-bottom: 1rem !important; }
.px-3 { padding-left: 1rem !important; padding-right: 1rem !important; }
.py-1 { padding-top: .25rem !important; padding-bottom: .25rem !important; }
.py-2 { padding-top: .5rem !important; padding-bottom: .5rem !important; }
.py-4 { padding-top: 1.5rem !important; padding-bottom: 1.5rem !important; }
.g-2 { --gx: .5rem; --gy: .5rem; }
.g-4 { --gx: 1.5rem; --gy: 1.5rem; }
.gap-2 { gap: .5rem !important; }
.gap-3 { gap: 1rem !important; }

/* ---- 12-column style grid (flex) ---- */
.row { --gx: 1.5rem; --gy: 0; display: flex; flex-wrap: wrap; margin-top: calc(-1 * var(--gy)); margin-right: calc(-.5 * var(--gx)); margin-left: calc(-.5 * var(--gx)); }
.row > * { flex-shrink: 0; width: 100%; max-width: 100%; padding-right: calc(var(--gx) * .5); padding-left: calc(var(--gx) * .5); margin-top: var(--gy); }
.col-12 { flex: 0 0 auto; width: 100%; }
.col-6 { flex: 0 0 auto; width: 50%; }
@media (min-width: 576px) { .col-sm-6 { flex: 0 0 auto; width: 50%; } }
@media (min-width: 768px) {
    .col-md-1 { flex: 0 0 auto; width: 8.33333333%; }
    .col-md-2 { flex: 0 0 auto; width: 16.66666667%; }
    .col-md-3 { flex: 0 0 auto; width: 25%; }
    .col-md-6 { flex: 0 0 auto; width: 50%; }
}
@media (min-width: 1200px) { .col-xl-auto { flex: 0 0 auto; width: auto; } }

/* ---- Forms ---- */
.form-label { margin-bottom: .5rem; }
.form-text { margin-top: .25rem; font-size: .875em; color: #6c757d; }
.form-control, .form-select {
    display: block; width: 100%; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5;
    color: #212529; background-color: #fff; background-clip: padding-box; border: 1px solid #dee2e6;
    border-radius: .375rem; -webkit-appearance: none; -moz-appearance: none; appearance: none;
    transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
}
.form-control:focus, .form-select:focus { border-color: #198754; box-shadow: 0 0 0 .25rem rgba(25, 135, 84, .25); outline: 0; }
.form-control::placeholder { color: #6c757d; opacity: 1; }
.form-control:disabled, .form-select:disabled { background-color: #e9ecef; }
.form-control-sm { min-height: calc(1.5em + .5rem + 2px); padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.form-select {
    padding-right: 2.25rem; background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e"); background-repeat: no-repeat;
    background-position: right .75rem center; background-size: 16px 12px;
}
.form-select-sm { padding-top: .25rem; padding-bottom: .25rem; padding-left: .5rem; font-size: .875rem; border-radius: .25rem; }

.form-floating { position: relative; }
.form-floating > .form-select { height: calc(3.5rem + 2px); min-height: calc(3.5rem + 2px); line-height: 1.25; padding: 1.625rem 2.25rem .625rem .75rem; }
.form-floating > label {
    position: absolute; top: 0; left: 0; z-index: 2; height: 100%; padding: 1rem .75rem; overflow: hidden;
    text-align: start; text-overflow: ellipsis; white-space: nowrap; pointer-events: none;
    border: 1px solid transparent; transform-origin: 0 0; transition: opacity .1s ease-in-out, transform .1s ease-in-out;
}
.form-floating > .form-select ~ label { opacity: .65; transform: scale(.85) translateY(-.5rem) translateX(.15rem); }

.input-group { position: relative; display: flex; flex-wrap: wrap; align-items: stretch; width: 100%; }
.input-group > .form-control { position: relative; flex: 1 1 auto; width: 1%; min-width: 0; }
.input-group-text {
    display: flex; align-items: center; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5;
    color: #212529; text-align: center; white-space: nowrap; background-color: #e9ecef; border: 1px solid #dee2e6; border-radius: .375rem;
}
.input-group-sm > .form-control, .input-group-sm > .input-group-text, .input-group-sm > .btn { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.input-group > :not(:first-child) { margin-left: -1px; border-top-left-radius: 0; border-bottom-left-radius: 0; }
.input-group > :not(:last-child) { border-top-right-radius: 0; border-bottom-right-radius: 0; }

/* ---- Buttons ---- */
.btn {
    display: inline-block; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529;
    text-align: center; text-decoration: none; vertical-align: middle; cursor: pointer; -webkit-user-select: none; user-select: none;
    background-color: transparent; border: 1px solid transparent; border-radius: .375rem;
    transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out, box-shadow .15s ease-in-out;
}
.btn:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(25, 135, 84, .25); }
.btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.btn-secondary { color: #fff; background-color: #6c757d; border-color: #6c757d; }
.btn-secondary:hover { color: #fff; background-color: #5c636a; border-color: #565e64; }
.btn-success { color: #fff; background-color: #198754; border-color: #198754; }
.btn-success:hover { color: #fff; background-color: #157347; border-color: #146c43; }
.btn-outline-success { color: #198754; border-color: #198754; }
.btn-outline-success:hover { color: #fff; background-color: #198754; border-color: #198754; }
.btn-outline-danger { color: #dc3545; border-color: #dc3545; }
.btn-outline-danger:hover { color: #fff; background-color: #dc3545; border-color: #dc3545; }
.btn-outline-secondary { color: #6c757d; border-color: #6c757d; }
.btn-outline-secondary:hover { color: #fff; background-color: #6c757d; border-color: #6c757d; }
.btn-close {
    box-sizing: content-box; width: 1em; height: 1em; padding: .25em; color: #000; border: 0; border-radius: .375rem;
    background: transparent url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23000'%3e%3cpath d='M.293.293a1 1 0 0 1 1.414 0L8 6.586 14.293.293a1 1 0 1 1 1.414 1.414L9.414 8l6.293 6.293a1 1 0 0 1-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 0 1-1.414-1.414L6.586 8 .293 1.707a1 1 0 0 1 0-1.414z'/%3e%3c/svg%3e") center / 1em auto no-repeat; opacity: .5; cursor: pointer;
}
.btn-close:hover { opacity: .75; }
.btn-close-white { filter: invert(1) grayscale(100%) brightness(200%); }

/* ---- Badges and alerts ---- */
.badge {
    display: inline-block; padding: .35em .65em; font-size: .75em; font-weight: 700; line-height: 1; color: #fff;
    text-align: center; white-space: nowrap; vertical-align: baseline; border-radius: .375rem;
}
.alert { position: relative; padding: 1rem; margin-bottom: 1rem; border: 1px solid transparent; border-radius: .375rem; }
.alert-success { color: #0f5132; background-color: #d1e7dd; border-color: #badbcc; }
.alert-danger { color: #842029; background-color: #f8d7da; border-color: #f5c2c7; }
.alert-warning { color: #664d03; background-color: #fff3cd; border-color: #ffecb5; }
.alert-dismissible { padding-right: 3rem; }
.alert-dismissible .btn-close { position: absolute; top: 0; right: 0; z-index: 2; padding: 1.25rem 1rem; }
.fade { transition: opacity .15s linear; }
.fade:not(.show) { opacity: 0; }

/* ---- Cards and tables ---- */
.card { position: relative; display: flex; flex-direction: column; min-width: 0; word-wrap: break-word; background-color: #fff; background-clip: border-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .375rem; }
.card-header { padding: .5rem 1rem; margin-bottom: 0; background-color: rgba(0, 0, 0, .03); border-bottom: 1px solid rgba(0, 0, 0, .175); }
.card-body { flex: 1 1 auto; padding: 1rem; }
.table { width: 100%; margin-bottom: 1rem; vertical-align: top; border-color: #dee2e6; }
.table > tbody { vertical-align: inherit; }
.table > thead { vertical-align: bottom; }
.table th, .table td { padding: .5rem; border-bottom: 1px solid #dee2e6; }
.table-sm th, .table-sm td { padding: .25rem; }
.table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }

/* ---- Modals (driven by the small script at the bottom of the page) ---- */
body.modal-open { overflow: hidden; }
.modal-backdrop { position: fixed; top: 0; left: 0; z-index: 1050; width: 100vw; height: 100vh; background-color: #000; opacity: 0; transition: opacity .15s linear; }
.modal-backdrop.show { opacity: .5; }
.modal { position: fixed; top: 0; left: 0; z-index: 1055; display: none; width: 100%; height: 100%; overflow-x: hidden; overflow-y: auto; outline: 0; opacity: 0; transition: opacity .15s linear; }
.modal.show { opacity: 1; }
.modal-dialog { position: relative; width: auto; margin: .5rem; pointer-events: none; }
.modal.fade .modal-dialog { transition: transform .3s ease-out; transform: translate(0, -50px); }
.modal.show .modal-dialog { transform: none; }
.modal-dialog-scrollable { height: calc(100% - 1rem); }
.modal-dialog-scrollable .modal-content { max-height: 100%; overflow: hidden; }
.modal-dialog-scrollable .modal-body { overflow-y: auto; }
.modal-dialog-centered { display: flex; align-items: center; min-height: calc(100% - 1rem); }
.modal-content { position: relative; display: flex; flex-direction: column; width: 100%; pointer-events: auto; background-color: #fff; background-clip: padding-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .5rem; outline: 0; }
.modal-header { display: flex; flex-shrink: 0; align-items: center; justify-content: space-between; padding: 1rem; border-bottom: 1px solid #dee2e6; border-top-left-radius: calc(.5rem - 1px); border-top-right-radius: calc(.5rem - 1px); }
.modal-header .btn-close { padding: .5rem; margin: -.5rem -.5rem -.5rem auto; }
.modal-title { margin-bottom: 0; line-height: 1.5; }
.modal-body { position: relative; flex: 1 1 auto; padding: 1rem; }
.modal-footer { display: flex; flex-wrap: wrap; flex-shrink: 0; align-items: center; justify-content: flex-end; padding: .75rem; border-top: 1px solid #dee2e6; border-bottom-right-radius: calc(.5rem - 1px); border-bottom-left-radius: calc(.5rem - 1px); }
.modal-footer > * { margin: .25rem; }
@media (min-width: 576px) {
    .modal-dialog { max-width: 500px; margin: 1.75rem auto; }
    .modal-dialog-scrollable { height: calc(100% - 3.5rem); }
    .modal-dialog-centered { min-height: calc(100% - 3.5rem); }
}
@media (min-width: 992px) { .modal-lg { max-width: 800px; } }
@media (min-width: 1200px) { .modal-xl { max-width: 1140px; } }

/* ===================== PAGE STYLES ===================== */
* { margin:0; padding:0; box-sizing:border-box; font-family:"Segoe UI",sans-serif; }
body { display:flex; background:#f1f5f3; min-height:100vh; }

.sidebar {
    width: 250px;
    height: 100vh;
    background: linear-gradient(180deg, #1b4332, #2d6a4f);
    color: white;
    padding: 20px;
    position: fixed;
    overflow-y: auto;
}

.profile {
    text-align: center;
    font-size: 25px;
    margin-bottom: 25px;
    padding-bottom: 20px;
    border-bottom: 1px solid rgba(255,255,255,0.1);
}

.profile strong {
    display: block;
    font-size: 24px;
    margin-top: 4px;
    letter-spacing: 0.5px;
}

.nav a {
    display: block;
    width: 100%;
    box-sizing: border-box;
    text-align: left;
    padding: 12px;
    margin-bottom: 8px;
    color: white;
    text-decoration: none;
    border-radius: 8px;
    transition: 0.3s;
}
.sidebar h4 { text-align:center; margin-bottom:30px; font-size:20px; }
.sidebar a {
    display:block; padding:12px; margin-bottom:8px; color:white; 
    text-decoration:none; border-radius:8px; transition:0.3s;
}
.sidebar a:hover, .sidebar a.active { background:rgba(255,255,255,0.15); padding-left:18px; }

.main { margin-left:250px; padding:30px; width:calc(100% - 250px); position:relative; }
.header h2 { color:#1b4332; margin-bottom:10px; }

.seedling-container { display:flex; gap:20px; margin:30px 0; flex-wrap:wrap; }
.seedling-card {
    flex:1; min-width:230px; background:white; border-radius:18px; 
    padding:30px; box-shadow:0 8px 25px rgba(0,0,0,0.1); text-align:center;
    transition:0.3s; border-top:4px solid #198754;
}
.seedling-card:hover { transform:translateY(-5px); box-shadow:0 15px 35px rgba(0,0,0,0.15); }
.seedling-card h5 { color:#666; font-size:16px; margin-bottom:15px; }
.seedling-number { font-size:48px; font-weight:800; color:#1b4332; }
.stat-card-clickable { cursor:pointer; }

.distribute-section {
    background:white; border-radius:18px; padding:40px; margin:30px 0; 
    box-shadow:0 8px 25px rgba(0,0,0,0.08); text-align:center;
    border-top:4px solid #28a745;
}
.distribute-btn {
    background:linear-gradient(45deg, #28a745, #20c997) !important;
    border:none; padding:18px 40px; font-size:20px; font-weight:700;
    border-radius:15px; box-shadow:0 10px 30px rgba(40,167,69,0.4);
    transition:all 0.3s ease; color:white !important; border:2px solid transparent;
    display:inline-block; min-width:280px;
}
.distribute-btn:hover {
    transform:translateY(-3px) scale(1.02); box-shadow:0 20px 45px rgba(40,167,69,0.5) !important;
    background:linear-gradient(45deg, #218838, #1ea085) !important;
    color:white !important; border-color:rgba(255,255,255,0.3);
}

.btn-view-reports {
    background: transparent;
    color: #1b4332;
    border: 2px solid #1b4332;
    font-weight: 700;
    padding: 18px 35px;
    border-radius: 15px;
    transition: all 0.3s ease;
    min-width: 280px;
    display: inline-block;
    text-decoration: none;
    font-size: 18px;
}
.btn-view-reports:hover {
    background: #1b4332;
    color: white;
    transform: translateY(-3px);
    box-shadow: 0 10px 25px rgba(27, 67, 50, 0.3);
    border-color: #1b4332;
}

.distribute-section h4 {
    color:#1b4332; margin-bottom:20px; font-size:24px;
}
.distribute-section p {
    color:#666; margin-bottom:30px; font-size:16px;
}

.modal-header { background:linear-gradient(45deg, #198754, #157347); color:white; border-radius:15px 15px 0 0 !important; }
.modal-title { font-weight:700; font-size:20px; }
.form-floating label { color:#666; font-weight:500; }
.btn-distribute-modal {
    background:linear-gradient(45deg, #28a745, #20c997); border:none; 
    padding:12px 30px; font-weight:700; border-radius:10px; color:white !important;
}
.btn-distribute-modal:hover { 
    background:linear-gradient(45deg, #218838, #1ea085) !important; 
    box-shadow:0 4px 15px rgba(40,167,69,0.4);
}

.stock-badge {
    display:inline-block; background:linear-gradient(45deg, #198754, #28a745); 
    color:white; padding:6px 12px; border-radius:20px; font-size:13px; 
    font-weight:600; margin-left:8px; box-shadow:0 2px 8px rgba(25,135,84,0.3);
}
.stock-badge.low { background:linear-gradient(45deg, #ffc107, #fd7e14); }

.trace-stat {
    --tone: #adb5bd;
    --tone-bg: #f8f9fa;
    position: relative;
    height: 100%;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 14px 16px;
    border-radius: 10px;
    background: #ffffff;
    border: 1px solid #e9ecef;
    box-shadow: none;
    overflow: hidden;
    transition: border-color .15s ease, background-color .15s ease;
}
.trace-stat:hover { border-color: var(--tone); }
.trace-stat-icon {
    flex: 0 0 auto;
    width: 36px; height: 36px;
    border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    font-size: 15px;
    color: var(--tone);
    background: var(--tone-bg);
    box-shadow: none;
}
.trace-stat-body { min-width: 0; flex: 1 1 auto; }
.trace-stat-label {
    font-size: 11px;
    text-transform: none;
    letter-spacing: 0.2px;
    color: #6c757d;
    font-weight: 500;
    line-height: 1.25;
}
.trace-stat-value {
    font-size: 22px;
    font-weight: 600;
    color: #1b4332;
    line-height: 1.15;
    font-variant-numeric: tabular-nums;
}
.trace-stat-sub {
    font-size: 11px;
    color: #868e96;
    margin-top: 2px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.trace-stat-bar {
    height: 3px;
    border-radius: 2px;
    background: #eef0f2;
    margin-top: 8px;
    overflow: hidden;
}
.trace-stat-bar > span {
    display: block; height: 100%;
    border-radius: 2px;
    background: var(--tone);
    transition: width .4s ease;
}
.trace-stat-primary  { --tone: #0d6efd; --tone-bg: #eef4ff; }
.trace-stat-info     { --tone: #17a2b8; --tone-bg: #e9f8fa; }
.trace-stat-secondary{ --tone: #6c757d; --tone-bg: #f1f3f5; }
.trace-stat-success  { --tone: #198754; --tone-bg: #eaf7ee; }
.trace-stat-warning  { --tone: #e0a800; --tone-bg: #fff8e1; }
.trace-stat-danger   { --tone: #dc3545; --tone-bg: #fdecef; }
.trace-stat-purple   { --tone: #6f42c1; --tone-bg: #f3eefb; }

.qty-field-label {
    font-weight:600; color:#1b4332; margin-bottom:6px; display:block;
}

.dist-mode-toggle { display:inline-flex; margin-top:10px; border:1px solid #198754; border-radius:10px; overflow:hidden; }
.dist-mode-btn { background:#fff; color:#198754; border:0; padding:7px 14px; font-size:13px; font-weight:600; cursor:pointer; transition:background .2s, color .2s; }
.dist-mode-btn + .dist-mode-btn { border-left:1px solid #198754; }
.dist-mode-btn:hover { background:#e8f5e9; }
.dist-mode-btn.active { background:#198754; color:#fff; }
.multi-dist-box { margin-top:12px; border:1px solid #cfe8d9; border-left:4px solid #198754; background:#f6fbf8; border-radius:12px; padding:14px 16px; text-align:left; }
.multi-dist-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px; }
.multi-dist-title { font-weight:700; color:#1b4332; font-size:14px; }
.multi-dist-summary { display:flex; flex-wrap:wrap; gap:6px; }
.multi-chip { display:inline-block; background:#fff; border:1px solid #dee2e6; border-radius:20px; padding:3px 10px; font-size:12px; color:#495057; }
.multi-chip.over { border-color:#dc3545; background:#fdecef; color:#842029; }
.multi-row { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-start; background:#fff; border:1px solid #e3ebe6; border-radius:10px; padding:10px; margin-bottom:8px; }
.multi-cell { flex:1 1 150px; min-width:0; }
.multi-cell-item { flex:3 1 260px; }
.multi-cell-qty { flex:0 1 130px; }
.multi-cell-remove { flex:0 0 auto; align-self:flex-end; }
.multi-mini-label { display:block; font-size:11px; font-weight:700; color:#1b4332; text-transform:uppercase; letter-spacing:.3px; margin-bottom:3px; }
.multi-muni { font-size:11px; color:#6c757d; margin-top:3px; }
.multi-dist-actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:4px; }
.multi-dist-msg { margin-top:10px; padding:8px 12px; border-radius:8px; font-size:13px; background:#fff3cd; color:#664d03; }

.period-filter-bar {
    background:white; border-radius:14px; padding:16px 22px; margin-top:20px;
    box-shadow:0 4px 15px rgba(0,0,0,0.06); border-left:4px solid #198754;
    display:flex; align-items:center; flex-wrap:wrap; gap:16px;
}
.period-filter-bar-label {
    font-weight:700; color:#1b4332; font-size:14px; white-space:nowrap;
}
.period-filter-select {
    font-size:13px; padding:6px 28px 6px 10px; width:auto; min-width:100px;
    border-radius:8px; border:1px solid #dee2e6; background-color:#f8f9fa;
}
.period-filter-clear {
    color:#dc3545; font-size:13px; font-weight:600; text-decoration:none;
    display:inline-flex; align-items:center;
}
.period-filter-clear:hover { color:#a71d2a; }
.period-filter-hint {
    color:#6c757d; font-size:13px; font-style:italic;
}

.panel { background:white; border-radius:18px; padding:25px; margin-top:30px; box-shadow:0 8px 25px rgba(0,0,0,0.08); }
.panel h4 { color:#1b4332; margin-bottom:20px; }

.card { box-shadow:0 4px 15px rgba(0,0,0,0.08); border:none; border-radius:12px; overflow:hidden; margin-bottom:15px; }
.card-header { 
    background:#198754 !important; color:white; border:none; font-weight:600; 
    cursor:pointer; transition:0.3s;
}
.card-header:hover { background:#157347 !important; transform:translateX(5px); }
.table th { background:#2d6a4f; color:white; border:none; font-weight:500; }
.table td { vertical-align:middle; }
.badge-seedlings {
    background:linear-gradient(45deg, #198754, #157347); color:white; 
    padding:8px 16px; border-radius:25px; font-weight:600; font-size:14px;
}

.tech-count-badge {
    background: rgba(255,255,255,0.25);
    color: #ffffff;
    padding: 6px 14px;
    border-radius: 25px;
    font-weight: 700;
    font-size: 14px;
    border: 1px solid rgba(255,255,255,0.35);
}
.tech-count-badge.badge-alive { background: rgba(255,255,255,0.42); border-color: #ffffff; }
.tech-count-badge.badge-dead  { background: rgba(220,53,69,0.55); border-color: rgba(255,255,255,0.6); }
.tech-count-badge.badge-rate  { background: #ffffff; color: #1b4332; border-color: #ffffff; }
.batch-row td { white-space: nowrap; }
.batch-row .batch-sub { font-size: 11px; color: #6c757d; white-space: normal; }

.alert { border-radius:12px; border:none; font-weight:500; box-shadow:0 4px 15px rgba(0,0,0,0.1); }


.report-table-container{
    width:100%;
    overflow-x:auto;
    border-radius:12px;
    border:1px solid #dcdcdc;
    background:#fff;
}

.report-table{
    width:100%;
    min-width:1900px;
    border-collapse:collapse;
    table-layout:auto;
    font-size:13px;
}

.report-table th{
    background:#198754 !important;
    color:#fff !important;
    padding:12px 10px;
    text-align:center;
    vertical-align:middle;
    border:1px solid #e5e5e5;
    font-weight:700;
    white-space:normal;
    line-height:1.4;
}

.report-table td{
    padding:10px 8px;
    border:1px solid #e5e5e5;
    text-align:center;
    vertical-align:middle;
    background:#fff;
    white-space:normal;
    word-break:break-word;
    line-height:1.5;
    color:#000;
}

.report-table tbody tr:nth-child(even){
    background:#f8f9fa;
}

.report-table tbody tr:hover{
    background:#edf7ee;
}

/* TEXT ALIGNMENTS */
.report-table td:nth-child(1),
.report-table td:nth-child(2),
.report-table td:nth-child(3),
.report-table td:nth-child(4),
.report-table td:nth-child(9),
.report-table td:nth-child(10),
.report-table td:nth-child(19){
    text-align:left;
}

/* COLUMN WIDTHS */
.report-table th:nth-child(n),
.report-table td:nth-child(n){
    width: auto !important;;
}

.report-table th:nth-child(2),
.report-table td:nth-child(2){
    min-width:170px;
}

.report-table th:nth-child(3),
.report-table td:nth-child(3){
    min-width:200px;
}

.report-table th:nth-child(4),
.report-table td:nth-child(4){
    min-width:170px;
}

.report-table th:nth-child(5),
.report-table td:nth-child(5),
.report-table th:nth-child(6),
.report-table td:nth-child(6),
.report-table th:nth-child(7),
.report-table td:nth-child(7),
.report-table th:nth-child(11),
.report-table td:nth-child(11),
.report-table th:nth-child(13),
.report-table td:nth-child(13),
.report-table th:nth-child(14),
.report-table td:nth-child(14),
.report-table th:nth-child(15),
.report-table td:nth-child(15),
.report-table th:nth-child(16),
.report-table td:nth-child(16),
.report-table th:nth-child(17),
.report-table td:nth-child(17),
.report-table th:nth-child(18),
.report-table td:nth-child(18){
    min-width:120px;
}

.report-table th:nth-child(8),
.report-table td:nth-child(8),
.report-table th:nth-child(12),
.report-table td:nth-child(12){
    min-width:140px;
}

.report-table th:nth-child(9),
.report-table td:nth-child(9),
.report-table th:nth-child(10),
.report-table td:nth-child(10){
    min-width:180px;
}

.report-table th:nth-child(19),
.report-table td:nth-child(19){
    min-width:250px;
}

/* MOBILE FIX */
@media(max-width:768px){

    .report-table{
        font-size:11px;
    }

    .report-table th{
        padding:10px 6px;
    }

    .report-table td{
        padding:8px 6px;
    }
}

.report-table th {
    background: linear-gradient(45deg, #198754, #157347) !important;
    color: white !important;
    padding: 10px 8px;
    text-align: left;
    white-space: nowrap;
    border: 1px solid #1b5e3b;
    font-weight: 600;
}

.report-table td {
    padding: 8px;
    border: 1px solid #dee2e6;
    vertical-align: middle;
}

.report-table tr:nth-child(even) {
    background-color: #f8f9fa;
}

.report-table tr:hover {
    background-color: #e8f5e9;
}

/* Technician List Styles */
.tech-list-item {
    padding: 15px 20px;
    border-bottom: 1px solid #dee2e6;
    cursor: pointer;
    transition: all 0.3s ease;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.tech-list-item:last-child {
    border-bottom: none;
}

.tech-list-item:hover {
    background-color: #e8f5e9;
    padding-left: 25px;
}

.tech-list-item .tech-name {
    font-weight: 600;
    color: #1b4332;
    font-size: 16px;
}

.tech-list-item .report-count {
    background: #198754;
    color: white;
    padding: 4px 12px;
    border-radius: 15px;
    font-size: 13px;
    font-weight: 600;
}

.tech-list-empty {
    text-align: center;
    padding: 40px;
    color: #6c757d;
}

.tech-list-empty i {
    font-size: 48px;
    margin-bottom: 15px;
    opacity: 0.5;
}

/* Technician Search Dropdown */
.tech-search-dropdown {
    position: absolute; z-index: 1050; background: white; border: 1px solid #dee2e6;
    border-radius: 10px; max-height: 280px; overflow-y: auto; width: 100%;
    box-shadow: 0 8px 24px rgba(0,0,0,0.15); margin-top: 4px;
}
.tech-search-item {
    padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f0f0f0; transition: background 0.15s;
}
.tech-search-item:last-child { border-bottom: none; }
.tech-search-item:hover { background: #e8f5e9; }
.tech-search-item.active { background: #d4edda; }
.tech-search-name { font-weight: 600; color: #1b4332; font-size: 14px; }
.tech-search-muni { font-size: 12px; color: #6c757d; margin-top: 2px; }
.tech-search-empty { padding: 16px; text-align: center; color: #999; font-size: 13px; }

.tech-variety-link {
    text-decoration: none;
    color: inherit;
    cursor: pointer;
}
.tech-variety-link:hover {
    color: #198754;
    text-decoration: underline;
}

.step-divider {
    height: 2px;
    background: linear-gradient(90deg, #198754, #20c997);
    margin: 0;
    border: none;
}

@media(max-width:768px){
    .sidebar { width:100%; height:auto; position:relative; }
    .main { margin-left:0; width:100%; padding:20px; }
    .seedling-container { flex-direction:column; gap:15px; }
    .period-filter-bar { flex-direction:column; align-items:stretch; }
    .distribute-section { margin:20px 0; padding:25px 20px; }
    .distribute-btn, .btn-view-reports { width:100%; }
}

.report-section-title {
    background: #f8f9fa;
    padding: 8px 12px;
    font-weight: 700;
    color: #1b4332;
    border-bottom: 2px solid #198754;
    margin-bottom: 0;
}

.report-signatures {
    display: flex;
    justify-content: space-between;
    gap: 30px;
    margin-top: 40px;
    padding: 0 10px;
}
.signature-block {
    flex: 1;
    text-align: left;
}
.signature-label {
    font-weight: 700;
    color: #1b4332;
    font-size: 14px;
    margin: 0 0 6px 0;
}
.signature-value {
    font-size: 14px;
    color: #000;
    margin: 0;
    min-height: 20px;
}

</style>
</head>

<body>
<div class="sidebar">
    <div class="profile">
        <div style="font-size: 25px; opacity: 0.9;">Welcome,</div>
        <strong style="display: block; font-size: 27px;">ADMIN</strong>
    </div>
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php">Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php"style="background: rgba(255,255,255,0.2);">Distribution</a>
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
</div>

<div class="main">
    <div class="header">
        <h2><i class="fas fa-truck me-2 text-success"></i>Technician Distribution</h2>
        <p>Manage seedling distribution to technicians, grouped per batch</p>
    </div>

    <?php if (!empty($message)): ?>
    <div class="alert <?= $status === 'success' ? 'alert-success' : 'alert-danger' ?> alert-dismissible fade show mb-4"
         id="statusAlert" role="alert" data-auto-dismiss="<?= $status === 'success' ? 'true' : 'false' ?>">
        <i class="fas <?= $status === 'success' ? 'fa-check-circle' : 'fa-exclamation-triangle' ?> me-2"></i>
        <?= htmlspecialchars($message) ?>
        <button type="button" class="btn-close" data-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php endif; ?>

    <div class="period-filter-bar">
        <div class="period-filter-bar-label">
            <i class="fas fa-calendar-alt me-2"></i>Filter Distributed Totals
        </div>
        <form method="GET" id="periodFilterForm" class="d-flex align-items-center flex-wrap gap-2">
            <select class="form-select form-select-sm period-filter-select" name="filter_year" onchange="document.getElementById('periodFilterForm').submit()">
                <option value="">Year</option>
                <?php foreach ($availableYears as $yr): ?>
                <option value="<?= (int)$yr ?>" <?= $filterYear === (int)$yr ? 'selected' : '' ?>><?= (int)$yr ?></option>
                <?php endforeach; ?>
            </select>
            <select class="form-select form-select-sm period-filter-select" name="filter_month" onchange="document.getElementById('periodFilterForm').submit()">
                <option value="">Month</option>
                <?php foreach ($monthNames as $num => $name): ?>
                <option value="<?= $num ?>" <?= $filterMonth === $num ? 'selected' : '' ?>><?= $name ?></option>
                <?php endforeach; ?>
            </select>
            <select class="form-select form-select-sm period-filter-select" name="filter_day" onchange="document.getElementById('periodFilterForm').submit()">
                <option value="">Day</option>
                <?php for ($d = 1; $d <= 31; $d++): ?>
                <option value="<?= $d ?>" <?= $filterDay === $d ? 'selected' : '' ?>><?= $d ?></option>
                <?php endfor; ?>
            </select>
            <?php if ($hasAnyPeriodSelection): ?>
            <a href="distribution.php" class="period-filter-clear" title="Clear filter"><i class="fas fa-times-circle me-1"></i>Clear</a>
            <?php endif; ?>
            <?php if (!$hasPeriodFilter): ?>
            <?php endif; ?>
        </form>
    </div>

    <div class="seedling-container">
        <div class="seedling-card stat-card-clickable" onclick="openInventoryBatchTrace()" title="Click to see the seedling breakdown per inventory batch">
            <i class="fas fa-seedling fa-2x text-success mb-3"></i>
            <h5>Total PCA Seedlings</h5>
            <div class="seedling-number"><?= number_format($total_seedlings) ?></div>
            <?php if ((int)$inventoryBatchTrace['totals']['received'] > 0): ?>
            <div class="text-muted" style="font-size:12px; margin-top:6px;">
                <i class="fas fa-boxes-stacked me-1"></i><?= count($inventoryBatchTrace['batches']) ?> inventory batch line(s) &middot;
                <?= number_format((int)$inventoryBatchTrace['totals']['received']) ?> received
            </div>
            <?php endif; ?>
        </div>
        <?php if ($hasPeriodFilter): ?>
        <div class="seedling-card">
            <i class="fas fa-seedling fa-2x text-success mb-2"></i>
            <h5>Seedlings Distributed<br><small class="text-muted fw-normal"><?= htmlspecialchars($periodLabel) ?></small></h5>
            <div class="seedling-number text-primary"><?= number_format($periodTotals['seedlings']) ?></div>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($hasPeriodFilter): ?>
    <div class="panel period-tech-panel">
        <h4>
            <i class="fas fa-user-clock me-2"></i>Technician Breakdown
            <span class="text-muted fw-normal fs-6">— <?= htmlspecialchars($periodLabel) ?></span>
        </h4>
        <?php if (count($periodByTechnician) > 0): ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>Technician</th>
                        <th class="text-center">Seedlings</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($periodByTechnician as $techId => $row): ?>
                    <tr>
                        <td>
                            <a href="javascript:void(0)" class="tech-variety-link" onclick="openTechVarietyBreakdown(<?= (int)$techId ?>)">
                                <i class="fas fa-user-circle me-2 text-success"></i><strong><?= htmlspecialchars($row['name']) ?></strong>
                            </a>
                        </td>
                        <td class="text-center"><?php if ($row['seedlings'] > 0): ?><span class="badge-seedlings"><?= number_format($row['seedlings']) ?></span><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="p-4 text-center text-muted">
            <i class="fas fa-box-open fa-2x mb-2 opacity-50"></i><br>
            No distributions found for <?= htmlspecialchars($periodLabel) ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="distribute-section">
    <h4><i class="fas fa-plus-circle me-2 text-success"></i>Distribute New Seedlings</h4>
    <p class="mb-4">Click below to assign seedlings to technicians, grouped per distribution batch</p>
    
    <div class="d-flex gap-3 justify-content-center flex-wrap">
        <button class="distribute-btn" data-modal-target="#distributeModal" title="Distribute Seedlings">
            <i class="fas fa-truck-loading me-2"></i>DISTRIBUTE SEEDLINGS
        </button>
        
        <button class="btn-view-reports" data-modal-target="#reportsModal" title="Distribution Details">
            <i class="fas fa-file-alt me-2"></i>Distribution Details
        </button>
    </div>
    </div>

    <!-- <div class="panel mb-0" style="padding:10px 20px; margin-top:20px;">
        <div class="text-center text-muted">
            <i class="fas fa-boxes-stacked me-2 opacity-50"></i>Per-technician seedling distribution is available under <strong>VIEW TECHNICIAN REPORTS</strong>.
        </div>
    </div> -->

        <?php
        $techHistoryData = [];
        foreach ($technicians as $tech) {
            $historyStmt = $pdo->prepare("
                SELECT fa.allocation_id,
                       CONCAT(f.first_name, ' ', COALESCE(CONCAT(f.middle_name, ' '), ''), f.last_name) AS farmer_name,
                       f.municipality AS farmer_municipality,
                       f.barangay AS farmer_barangay,
                       fa.item_type,
                       fa.quantity_given,
                       fa.date_distributed,
                       cs.seedling_name,
                       cs.variety,
                       COALESCE(
                           db.batch_label,
                           (SELECT db2.batch_label FROM distribution_batches db2
                            WHERE db2.technician_id = fa.technician_id
                            ORDER BY db2.batch_number ASC, db2.batch_id ASC LIMIT 1),
                           'Batch 1'
                       ) AS dist_batch_label
                FROM farmer_allocations fa
                JOIN farmers f ON fa.farmer_id = f.farmer_id
                LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
                LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
                WHERE fa.technician_id = ? AND fa.item_type = 'seedling'
                ORDER BY fa.date_distributed DESC
            ");
            $historyStmt->execute([$tech['technician_id']]);

            $formattedRows = [];
            foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $formattedRows[] = [
                    'date'             => $row['date_distributed'] ? date('M d, Y', strtotime($row['date_distributed'])) : '-',
                    'date_raw'         => $row['date_distributed'] ?? '',
                    'farmer_name'      => $row['farmer_name'] ?? 'Unknown',
                    'municipality'     => $row['farmer_municipality'] ?? '',
                    'barangay'         => $row['farmer_barangay'] ?? '',
                    'item_type'        => $row['item_type'] ?? '',
                    'seedling_name'    => $row['seedling_name'] ?? 'Unknown',
                    'variety'          => $row['variety'] ?? '',
                    'quantity_given'   => (int)$row['quantity_given'],
                    'batch_label'      => ($row['dist_batch_label'] ?? '') !== '' ? $row['dist_batch_label'] : 'Batch 1',
                ];
            }

            $tdTotals = $technicianBatchData[$tech['technician_id']]['totals'] ?? ['distributed' => 0, 'planted' => 0, 'remaining' => 0];

            $techHistoryData[$tech['technician_id']] = [
                'name'            => $tech['full_name'],
                'total_seedlings' => $tdTotals['remaining'],
                'history'         => $formattedRows
            ];
        }

        ?>

<!-- DISTRIBUTE MODAL -->
<div class="modal fade" id="distributeModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success">
                <h5 class="modal-title">
                    <i class="fas fa-seedling me-2 text-warning"></i>Distribute Seedlings to Technician
                </h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <form method="POST" id="distributeForm">
                <div class="modal-body p-4">
                    <div class="row g-4">
                        <div class="col-md-6" style="position:relative;">
                            <label class="qty-field-label" for="technician_id"><i class="fas fa-user me-1 text-success"></i>Technician</label>
                            <input type="text" class="form-control" id="techSearchInput" placeholder="Search technician by name, municipality or province..." autocomplete="off">
                            <input type="hidden" name="technician_id" id="technician_id" required>
                            <div id="techSearchDisplay" class="form-text text-success fw-bold" style="display:none; margin-top:4px;">
                                <i class="fas fa-check-circle me-1"></i><span id="techSelectedName"></span>
                            </div>
                            <div id="selectedTechMunis" class="mt-2"></div>
                            <div id="techDropdownList" class="tech-search-dropdown" style="display:none;">
                                <?php foreach ($technicians as $tech): ?>
                                <div class="tech-search-item" data-id="<?= $tech['technician_id'] ?>" data-name="<?= htmlspecialchars($tech['full_name']) ?>" data-areas="<?= htmlspecialchars(json_encode(array_keys($techAreas[$tech['technician_id']] ?? []))) ?>">
                                    <div class="tech-search-name"><i class="fas fa-user-circle me-2 text-success"></i><?= htmlspecialchars($tech['full_name']) ?></div>
                                    <div class="tech-search-muni">
                                        <?php if (!empty($techMuniMap[$tech['technician_id']])): ?>
                                            <i class="fas fa-map-marker-alt me-1"></i><?= htmlspecialchars(implode(', ', $techMuniMap[$tech['technician_id']])) ?>
                                        <?php else: ?>
                                            <span class="text-muted"><i class="fas fa-map-marker-alt me-1"></i>No municipalities assigned</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                                <div class="tech-search-empty" style="display:none;">
                                    <i class="fas fa-search me-1"></i>No technician found
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6" id="distributeLegacyVarietyCol">
                            <div class="form-floating">
                                <select class="form-select" id="seedling_id" name="seedling_id">
                                    <option value="">Select Seedling Type</option>
                                    <?php foreach($seedlings as $s): ?>
                                    <option value="<?= $s['seedling_id'] ?>" 
                                            data-max-seedlings="<?= $s['available_stock'] ?>"
                                            data-stock-seedlings="<?= number_format($s['available_stock']) ?>">
                                        <?= htmlspecialchars($s['seedling_name']) ?>
                                        <?php if($s['variety']): ?> • <?= htmlspecialchars($s['variety']) ?><?php endif; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <label for="seedling_id"><i class="fas fa-seedling me-1"></i>Seedling Type</label>
                            </div>
                        </div>
                        <div class="col-12" id="distributeInventoryBatchCol" style="display:none;">
                            <label class="qty-field-label single-mode-only" for="inventory_batch_item_id">
                                <i class="fas fa-boxes-stacked me-1 text-success"></i>Inventory Batch
                            </label>
                            <select class="form-select single-mode-only" id="inventory_batch_item_id" name="inventory_batch_item_id" disabled>
                                <option value="">Select the inventory batch these seedlings come from</option>
                                <?php
                                $currentBatchLabel = null;
                                foreach ($inventoryBatchOptions as $opt) {
                                    if ($currentBatchLabel !== $opt['batch_label']) {
                                        if ($currentBatchLabel !== null) { echo '</optgroup>'; }
                                        $currentBatchLabel = $opt['batch_label'];
                                        $optDate = $opt['date_received'] !== ''
                                            ? date('M d, Y', strtotime($opt['date_received']))
                                            : 'no date';
                                        echo '<optgroup label="'
                                           . htmlspecialchars($opt['batch_label'] . ' — received ' . $optDate)
                                           . '">';
                                    }
                                    ?>
                                    <option value="<?= (int)$opt['inventory_batch_item_id'] ?>"
                                            data-batch-label="<?= htmlspecialchars($opt['batch_label']) ?>"
                                            data-seedling-id="<?= (int)$opt['seedling_id'] ?>"
                                            data-seedling-name="<?= htmlspecialchars($opt['seedling_name']) ?>"
                                            data-variety="<?= htmlspecialchars($opt['variety']) ?>"
                                            data-received="<?= (int)$opt['received'] ?>"
                                            data-remaining="<?= (int)$opt['remaining'] ?>">
                                        <?= htmlspecialchars($opt['seedling_name']) ?>
                                        <?php if ($opt['variety'] !== ''): ?> • <?= htmlspecialchars($opt['variety']) ?><?php endif; ?>
                                        — <?= number_format((int)$opt['remaining']) ?> left
                                    </option>
                                    <?php
                                }
                                if ($currentBatchLabel !== null) { echo '</optgroup>'; }
                                ?>
                            </select>
                            <div class="form-text single-mode-only" id="inventoryBatchHint">
                                <span class="text-muted">
                                    <i class="fas fa-info-circle me-1"></i>Select a batch to distribute from. The seedling variety is
                                    taken from the batch, so the delivery is always traceable.
                                </span>
                            </div>
                            <!-- Single / Multiple distribution switch -->
                            <div class="dist-mode-toggle" id="distModeToggle" role="group" aria-label="Distribution mode">
                                <button type="button" class="dist-mode-btn active" data-mode="single"><i class="fas fa-seedling me-1"></i>Single distribution</button>
                                <button type="button" class="dist-mode-btn" data-mode="multi"><i class="fas fa-layer-group me-1"></i>Multiple distribution</button>
                            </div>
                            <input type="hidden" name="multi_mode" id="multi_mode" value="0">

                            <!-- MULTIPLE DISTRIBUTION BOX: several inventory batch lines to the selected technician at once -->
                            <div class="multi-dist-box" id="multiDistBox" style="display:none;">
                                <div class="multi-dist-head">
                                    <div class="multi-dist-title"><i class="fas fa-layer-group me-2 text-success"></i>Multiple seedling distribution for the technician</div>
                                    <div class="multi-dist-summary">
                                        <span class="multi-chip">Lines: <strong id="multiLines">0</strong></span>
                                        <span class="multi-chip">Total seedlings: <strong id="multiTotal">0</strong></span>
                                    </div>
                                </div>
                                <div class="form-text mb-2"><i class="fas fa-info-circle me-1"></i>Pick the technician and distribution batch above, then add each inventory batch (variety) and quantity. Everything is saved together under one batch.</div>
                                <div id="multiRows"><!-- rows are added by JavaScript --></div>
                                <div class="multi-dist-actions">
                                    <button type="button" class="btn btn-outline-success btn-sm" id="multiAddRow"><i class="fas fa-plus me-1"></i>Add inventory batch</button>
                                </div>
                                <div class="multi-dist-msg" id="multiMsg" style="display:none;"></div>
                            </div>
                        </div>
                        <div class="col-md-6 single-mode-only">
                            <div class="mt-2" id="stockBadges" style="display:none;">
                                <span class="stock-badge" id="seedlingStockBadge"><i class="fas fa-warehouse me-1"></i><span id="seedlingStockValue">0</span> seedlings</span>
                            </div>
                        </div>
                        <div class="col-md-6 single-mode-only">
                            <label class="qty-field-label" for="seedling_qty"><i class="fas fa-seedling me-1 text-success"></i>Seedling Quantity</label>
                            <input type="number" class="form-control" id="seedling_qty" name="seedling_qty" 
                                   min="1" max="0" value="" placeholder="e.g. 100">
                            <div class="form-text">
                                <span id="seedlingAvailableText" class="text-success fw-bold">
                                    <i class="fas fa-info-circle me-1"></i>Select seedling type first
                                </span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="qty-field-label" for="batch_id"><i class="fas fa-boxes-stacked me-1 text-success"></i>Distribution Batch</label>
                            <select class="form-select" id="batch_id" name="batch_id" required>
                                <option value="0">Select technician first</option>
                            </select>
                            <input type="hidden" name="start_new_batch" id="start_new_batch" value="1">
                            <div class="form-text">
                                <span id="batchAvailableText" class="text-muted">
                                    <i class="fas fa-info-circle me-1"></i>Select a technician to choose a batch
                                </span>
                            </div>
                        </div>
                        <div class="col-12" id="qtyWarning" style="display:none;">
                            <div class="alert alert-warning mb-0 py-2">
                                <i class="fas fa-exclamation-triangle me-1"></i>Enter a quantity and select a batch.
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 bg-light">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">
                        <i class="fas fa-times me-1"></i>Cancel
                    </button>
                    <button type="submit" name="distribute" class="btn btn-success btn-distribute-modal">
                        <i class="fas fa-paper-plane me-2"></i><span id="distributeSubmitLabel">Distribute</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- TECHNICIAN BATCH DISTRIBUTION REPORTS MODAL -->
<div class="modal fade" id="reportsModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success">
                <h5 class="modal-title text-white">
                    <i class="fas fa-boxes-stacked me-2"></i>Technician Distribution by Batch
                </h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div style="background:#f8f9fa; padding:12px 16px; border-bottom:1px solid #e9ecef;">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white border-end-0"><i class="fas fa-search text-success"></i></span>
                        <input type="text" class="form-control border-start-0" id="batchReportSearch" placeholder="Search technician or beneficiary name..." autocomplete="off">
                        <button type="button" class="btn btn-outline-secondary" id="batchReportSearchClear" title="Clear search" style="display:none;"><i class="fas fa-times"></i></button>
                    </div>
                    <div class="text-muted mt-2" id="batchReportResultCount"></div>
                </div>
                <div style="max-height:62vh; overflow-y:auto; padding:0 16px;" id="batchReportList">
                    <?php if (count($batchReportData) > 0): foreach ($batchReportData as $tid => $tdData):
                        $bdTot = $tdData['totals'];
                        $farmerNames = [];
                        foreach (($techHistoryData[$tid]['history'] ?? []) as $h) {
                            if (!empty($h['farmer_name'])) $farmerNames[$h['farmer_name']] = true;
                        }
                        $searchText = strtolower($tdData['name'] . ' ' . implode(' ', array_keys($farmerNames)));
                    ?>
                    <div class="card batch-report-card mt-3 shadow-sm" data-tech-id="<?= $tid ?>" data-search="<?= htmlspecialchars($searchText) ?>">
                        <div class="card-header d-flex justify-content-between align-items-center p-3" style="border-left:4px solid #198754; cursor:pointer;" onclick="openTechReportDetail(<?= $tid ?>)" title="Click to view beneficiary allocation records">
                            <div>
                                <i class="fas fa-user-circle me-2 text-success"></i>
                                <strong><?= htmlspecialchars($tdData['name']) ?></strong>
                                <?php if (count($farmerNames) > 0): ?>
                                <span class="text-muted ms-2"><i class="fas fa-users me-1"></i><?= count($farmerNames) ?> beneficiar<?= count($farmerNames) === 1 ? 'y' : 'ies' ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="tech-count-badge"><?= number_format($bdTot['received']) ?> received</span>
                                <span class="tech-count-badge"><?= number_format($bdTot['distFarmers']) ?> distributed to beneficiaries</span>
                                <span class="tech-count-badge"><?= number_format($bdTot['pendingFarmers']) ?> not yet distributed</span>
                                <span class="tech-count-badge"><?= number_format($bdTot['plantedFarmers']) ?> planted by beneficiaries</span>
                                <span class="tech-count-badge"><?= number_format($bdTot['remaining']) ?> remaining</span>
                                <span class="tech-count-badge badge-alive"><?= number_format($bdTot['alive']) ?> alive</span>
                                <span class="tech-count-badge badge-dead"><?= number_format($bdTot['dead']) ?> dead</span>
                                <span class="tech-count-badge badge-rate"><?= $bdTot['survival_rate'] === null ? 'no data' : number_format((float)$bdTot['survival_rate'], 1) . '% survival' ?></span>
                            </div>
                        </div>
                        <?php if (count($tdData['batches']) > 0): ?>
                        <div class="card-body p-0">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-secondary">
                                    <tr>
                                        <th>Batch</th>
                                        <th>Status</th>
                                        <th class="text-center" title="Seedlings the Admin distributed to the technician for this batch">Total in Batch</th>
                                        <th class="text-center" title="Given to beneficiaries">Distributed to Beneficiaries</th>
                                        <th class="text-center" title="Total in batch minus what beneficiaries already received">Not Yet Distributed</th>
                                        <th class="text-center" title="Planted by beneficiaries">Planted</th>
                                        <th class="text-center" title="Still alive, from the latest monitoring visit">Alive</th>
                                        <th class="text-center" title="Lost, from the latest monitoring visit">Dead</th>
                                        <th class="text-center" title="Alive divided by alive + dead, from the latest monitoring visit">Survival Rate</th>
                                        <th class="text-center" title="Seedlings still in the technician's on-hand pool">Remaining w/ Tech</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($tdData['batches'] as $bk => $b): ?>
                                    <?php $bRate = $b['survival_rate']; ?>
                                    <tr class="batch-row" onclick="openTechReportBatchVariety(<?= $tid ?>, '<?= $bk ?>')" title="Click to view per-variety breakdown">
                                        <td>
                                            <i class="fas fa-box-open me-2 text-success"></i><strong><?= htmlspecialchars($b['label']) ?></strong>
                                            <?php if ($b['status'] === 'Legacy'): ?><i class="fas fa-info-circle ms-1 text-muted" title="Records created before per-batch tracking"></i><?php endif; ?>
                                            <?php if (!empty($b['last_visit'])): ?>
                                            <div class="text-muted" style="font-size:11px;">
                                                <i class="fas fa-clock me-1"></i>Updated <?= htmlspecialchars(date('M d, Y', strtotime((string)$b['last_visit']))) ?>
                                                (<?= (int)$b['visits'] ?> visit<?= (int)$b['visits'] === 1 ? '' : 's' ?>)
                                            </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($b['status'] === 'Completed'): ?><span class="badge bg-secondary">Completed</span>
                                            <?php elseif ($b['status'] === 'Open'): ?><span class="badge bg-success">Open</span>
                                            <?php else: ?><span class="badge bg-light text-dark border"><?= htmlspecialchars($b['batch_id'] !== null ? $b['status'] : $b['label']) ?></span><?php endif; ?>
                                        </td>
                                        <td class="text-center"><strong><?= number_format($b['received']) ?></strong></td>
                                        <td class="text-center"><?= number_format($b['distFarmers']) ?></td>
                                        <td class="text-center"><?= number_format($b['pendingFarmers']) ?></td>
                                        <td class="text-center"><?= number_format($b['plantedFarmers']) ?></td>
                                        <td class="text-center text-success fw-semibold"><?= number_format($b['alive']) ?></td>
                                        <td class="text-center text-danger fw-semibold"><?= number_format($b['dead']) ?></td>
                                        <td class="text-center">
                                            <?php if ($bRate === null): ?>
                                                <span class="text-muted">&mdash;</span>
                                            <?php else: ?>
                                                <?php $rateCls = $bRate >= 80 ? 'bg-success' : ($bRate >= 60 ? 'bg-warning text-dark' : 'bg-danger'); ?>
                                                <span class="badge <?= $rateCls ?>"><?= number_format((float)$bRate, 1) ?>%</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center"><?= number_format($b['remaining']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php else: ?>
                        <div class="p-3 text-muted small">No distribution records yet</div>
                        <?php endif; ?>
                        <?php
                        $muniFarmers = [];
                        foreach (($techHistoryData[$tid]['history'] ?? []) as $h) {
                            $muni = $h['municipality'] !== '' ? $h['municipality'] : 'Unknown';
                            $fkey = $muni . "\x1F" . $h['barangay'] . "\x1F" . $h['farmer_name'];
                            if (!isset($muniFarmers[$muni][$fkey])) {
                                $muniFarmers[$muni][$fkey] = ['farmer' => $h['farmer_name'], 'barangay' => $h['barangay'], 'qty' => 0];
                            }
                            $muniFarmers[$muni][$fkey]['qty'] += $h['quantity_given'];
                        }
                        $cardMunis = $techMuniMap[$tid] ?? [];
                        foreach (array_keys($muniFarmers) as $m) {
                            if (!in_array($m, $cardMunis, true)) $cardMunis[] = $m;
                        }
                        sort($cardMunis, SORT_STRING);
                        if (count($muniFarmers) > 0):
                            $uniqFarmers = 0; foreach ($muniFarmers as $g) $uniqFarmers += count($g);
                        ?>
                        <!-- <div class="border-top px-3 pt-2 pb-1 bg-light d-flex align-items-center gap-2 flex-wrap">
                            <label class="small text-muted mb-0"><i class="fas fa-map-marker-alt me-1 text-success"></i><strong>Municipality</strong></label>
                            <select class="form-select form-select-sm card-muni-filter" style="max-width:280px;" onchange="filterCardMunicipalities(this)">
                                <option value="">All municipalities</option>
                                <?php foreach ($cardMunis as $m): ?>
                                <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div> -->
                        <div class="border-top px-3 pt-1 pb-3 bg-light">
                            <details>
                                <summary class="small text-success fw-bold" style="cursor:pointer; user-select:none;">
                                    <i class="fas fa-map-marker-alt me-1"></i><?= $uniqFarmers ?> beneficiar<?= $uniqFarmers === 1 ? 'y' : 'ies' ?> across <?= count($muniFarmers) ?> municipalit<?= count($muniFarmers) === 1 ? 'y' : 'ies' ?> — click to see who received seedlings
                                </summary>
                                <?php ksort($muniFarmers); foreach ($muniFarmers as $muni => $farmers):
                                    uasort($farmers, fn($a, $b) => $b['qty'] - $a['qty']); ?>
                                <div class="mt-2 muni-group" data-muni="<?= htmlspecialchars($muni) ?>">
                                    <div class="small text-uppercase fw-bold text-secondary">
                                        <i class="fas fa-city me-1 text-success"></i><?= htmlspecialchars($muni) ?>
                                        <span class="text-muted fw-normal">(<?= count($farmers) ?> beneficiar<?= count($farmers) === 1 ? 'y' : 'ies' ?>)</span>
                                    </div>
                                    <table class="table table-sm align-middle mb-2">
                                        <tbody>
                                            <?php foreach ($farmers as $f): ?>
                                            <tr>
                                                <td class="border-0 py-1"><i class="fas fa-user me-2 text-muted"></i><?= htmlspecialchars($f['farmer']) ?></td>
                                                <td class="border-0 py-1 text-muted small"><?= htmlspecialchars($f['barangay']) ?><?= $f['barangay'] !== '' ? ', ' : '' ?><?= htmlspecialchars($muni) ?></td>
                                                <td class="border-0 py-1 text-center"><span class="badge-seedlings"><?= number_format($f['qty']) ?></span></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php endforeach; ?>
                                <div class="card-muni-none text-muted small d-none"><i class="fas fa-search-minus me-1"></i>No beneficiaries recorded under this municipality.</div>
                            </details>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; else: ?>
                    <div class="tech-list-empty">
                        <i class="fas fa-box-open"></i>
                        <h5>No distribution records yet</h5>
                        <p class="text-muted">Seedlings will appear here once distributed to technicians.</p>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="tech-list-empty d-none" id="batchReportEmpty">
                    <i class="fas fa-search-minus"></i>
                    <h5>No matching technician or beneficiary found</h5>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    <i class="fas fa-times me-1"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<!-- TECHNICIAN VARIETY BREAKDOWN MODAL -->
<div class="modal fade" id="techVarietyModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success">
                <h5 class="modal-title text-white">
                    <i class="fas fa-seedling me-2"></i><span id="techVarietyModalName">Technician</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0" style="max-height: 65vh; overflow-y: auto;">
                <p class="text-muted small px-3 pt-3 mb-2" id="techVarietyModalPeriod"></p>
                <div class="table-responsive px-3 pb-3">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th>Seedling Type</th>
                                <th>Variety</th>
                                <th class="text-center">Seedlings</th>
                            </tr>
                        </thead>
                        <tbody id="techVarietyModalBody">
                            <!-- Populated by JavaScript -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    <i class="fas fa-times me-1"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<!-- BATCH VARIETY MODAL (per-variety breakdown of an admin -> technician batch) -->
<div class="modal fade" id="techBatchVarietyModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success">
                <h5 class="modal-title text-white">
                    <i class="fas fa-box-open me-2"></i><span id="techBatchVarietyName">Batch</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0" style="max-height: 65vh; overflow-y: auto;">
                <p class="text-muted small px-3 pt-3 mb-2" id="techBatchVarietyPeriod"></p>
                <div class="table-responsive px-3 pb-3">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th>Seedling Type</th>
                                <th>Variety</th>
                                <th class="text-center">Distributed</th>
                                <th class="text-center">Distributed to Beneficiaries</th>
                                <th class="text-center">Remaining</th>
                            </tr>
                        </thead>
                        <tbody id="techBatchVarietyBody">
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    <i class="fas fa-times me-1"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="techDetailModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success">
                <h5 class="modal-title text-white">
                    <i class="fas fa-user-circle me-2"></i><span id="techDetailModalName">Technician</span> — Beneficiary Distributions
                </h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="d-flex gap-2 px-3 pt-3">
                    <span class="badge-seedlings" id="techDetailTotalSeedlings">0 seedlings remaining</span>
                </div>

                <!-- Filters inside modal -->
                <div style="background:#f8f9fa; border-radius:10px; padding:12px 16px; margin:12px 16px 0; border-left:4px solid #198754;">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label fw-bold" style="font-size:11px; color:#1b4332;">Beneficiary Name</label>
                            <input type="text" class="form-control form-control-sm" id="tdFilterFarmer" placeholder="Search beneficiary..." oninput="filterTechDetailRows()">
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label fw-bold" style="font-size:11px; color:#1b4332;">Municipality</label>
                            <select class="form-select form-select-sm" id="tdFilterMunicipality" onchange="filterTechDetailRows()">
                                <option value="">All municipalities</option>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label fw-bold" style="font-size:11px; color:#1b4332;">Item Type</label>
                            <select class="form-select form-select-sm" id="tdFilterItemType" onchange="filterTechDetailRows()">
                                <option value="">All Types</option>
                                <option value="seedling">Seedlings</option>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label fw-bold" style="font-size:11px; color:#1b4332;">Date From</label>
                            <input type="date" class="form-control form-control-sm" id="tdFilterDateFrom" onchange="filterTechDetailRows()">
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label fw-bold" style="font-size:11px; color:#1b4332;">Date To</label>
                            <input type="date" class="form-control form-control-sm" id="tdFilterDateTo" onchange="filterTechDetailRows()">
                        </div>
                        <div class="col-md-1 col-sm-6">
                            <button type="button" class="btn btn-outline-danger btn-sm w-100" onclick="clearTechDetailFilters()" title="Clear filters">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="px-3 pt-2 pb-1 text-muted" style="font-size:12px;" id="tdResultCount"></div>

                <div class="table-responsive px-3 pb-3">
                    <table class="table table-sm align-middle mb-0" id="techDetailTable">
                        <thead class="table-dark">
                            <tr>
                                <th>No.</th>
                                <th>Beneficiary Name</th>
                                <th>Municipality</th>
                                <th>Barangay</th>
                                <th>Item Distributed</th>
                                <th>Seedling Type</th>
                                <th class="text-center">Quantity</th>
                                <th>Batch</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody id="techDetailModalBody">
                            <!-- Populated by JavaScript -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    <i class="fas fa-times me-1"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<!-- INVENTORY BATCH TRACE MODAL (opened by the "Total PCA Seedlings" card) -->
<div class="modal fade" id="inventoryBatchModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success">
                <h5 class="modal-title text-white">
                    <i class="fas fa-boxes-stacked me-2"></i>Total PCA Seedlings &mdash; Inventory Batch Breakdown
                </h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="px-3 pt-3 pb-2">
                    <div class="row g-2" id="inventoryBatchSummaryRow"><!-- summary cards --></div>
                    <p class="text-muted small mt-2 mb-0">
                        <i class="fas fa-info-circle me-1"></i>
                        Survival comes only from the monitoring records technicians actually submitted for
                        these distributed seedlings. Click a batch to see each technician, then a
                        technician to see the province, municipality and barangay where the seedlings
                        were planted.
                    </p>
                </div>

                <!-- Level 1: inventory batch + variety -->
                <div id="inventoryBatchLevel1" class="px-3 pb-3">
                    <div class="report-section-title">
                        <i class="fas fa-box me-2"></i>Seedlings Received per Inventory Batch
                    </div>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <th>Batch</th>
                                    <th>Seedling Variety</th>
                                    <th class="text-center" title="Total quantity received for this batch and variety">Total Received</th>
                                    <th class="text-center" title="Handed from this batch to technicians">Distributed to Technicians</th>
                                    <th class="text-center" title="Total received minus distributed">Remaining</th>
                                    <th class="text-center" title="Given by technicians to beneficiaries">Distributed to Beneficiaries</th>
                                    <th class="text-center" title="Still with the technician">With Technicians</th>
                                    <th class="text-center" title="Alive, from the latest monitoring record">Alive</th>
                                    <th class="text-center" title="Lost, from the latest monitoring record">Dead</th>
                                    <th class="text-center" title="Alive divided by alive + dead, from monitoring records">Survival Rate</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="inventoryBatchLevel1Body"><!-- populated by JavaScript --></tbody>
                        </table>
                    </div>
                    <div id="inventoryBatchLegacyWrap" style="display:none;">
                        <div class="report-section-title mt-3">
                            <i class="fas fa-clock me-2"></i>Recorded before batch tracking
                        </div>
                        <p class="text-muted small mt-2 mb-1">
                            These distributions predate inventory batches, so they cannot be tied to a
                            delivery. They are listed here so no record is lost.
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Seedling Variety</th>
                                        <th class="text-center">Distributed to Technicians</th>
                                    </tr>
                                </thead>
                                <tbody id="inventoryBatchLegacyBody"><!-- populated by JavaScript --></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Level 2: technicians the batch went to -->
                <div id="inventoryBatchLevel2" class="px-3 pb-3" style="display:none;">
                    <button type="button" class="btn btn-sm btn-outline-success mb-2" onclick="closeInventoryBatchLevel(2)">
                        <i class="fas fa-arrow-left me-1"></i>Back to all batches
                    </button>
                    <div class="report-section-title" id="inventoryBatchLevel2Title">Technicians</div>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <th>Technician</th>
                                    <th class="text-center" title="Quantity of this batch the technician received">Quantity Received</th>
                                    <th class="text-center" title="Date the admin handed this batch to the technician">Date Distributed to Technician</th>
                                    <th class="text-center" title="Given on to beneficiaries">Distributed to Beneficiaries</th>
                                    <th class="text-center" title="Received minus given on">Still With Technician</th>
                                    <th class="text-center">Alive</th>
                                    <th class="text-center">Dead</th>
                                    <th class="text-center">Survival Rate</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="inventoryBatchLevel2Body"><!-- populated by JavaScript --></tbody>
                        </table>
                    </div>
                </div>

                <!-- Level 3: province / municipality / barangay -->
                <div id="inventoryBatchLevel3" class="px-3 pb-3" style="display:none;">
                    <button type="button" class="btn btn-sm btn-outline-success mb-2" onclick="closeInventoryBatchLevel(3)">
                        <i class="fas fa-arrow-left me-1"></i>Back to technicians
                    </button>
                    <div class="report-section-title" id="inventoryBatchLevel3Title">Planting Locations</div>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <th>Province</th>
                                    <th>Municipality</th>
                                    <th>Barangay</th>
                                    <th class="text-center" title="Seedlings this technician distributed here">Quantity Distributed</th>
                                    <th class="text-center" title="Date the technician gave the seedlings to the beneficiaries here">Date Distributed to Beneficiaries</th>
                                    <th class="text-center">Alive</th>
                                    <th class="text-center">Dead</th>
                                    <th class="text-center">Survival Rate</th>
                                    <th class="text-center" title="Number of monitoring records behind the alive and dead figures">Visits</th>
                                </tr>
                            </thead>
                            <tbody id="inventoryBatchLevel3Body"><!-- populated by JavaScript --></tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    <i class="fas fa-times me-1"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// ---- Lightweight modal / alert helpers (no external UI library needed) ----
const openModals = [];
let modalBackdrop = null;

function resolveModal(target) {
    return typeof target === 'string' ? document.getElementById(target) : target;
}

function showModal(target) {
    const el = resolveModal(target);
    if (!el || openModals.indexOf(el) !== -1) return;

    if (openModals.length === 0) {
        // Keep the page from jumping sideways when the scrollbar disappears.
        const scrollbar = window.innerWidth - document.documentElement.clientWidth;
        if (scrollbar > 0) document.body.style.paddingRight = scrollbar + 'px';
        document.body.classList.add('modal-open');

        modalBackdrop = document.createElement('div');
        modalBackdrop.className = 'modal-backdrop';
        document.body.appendChild(modalBackdrop);
        void modalBackdrop.offsetWidth;
        modalBackdrop.classList.add('show');
    }

    openModals.push(el);
    el.style.display = 'block';
    el.removeAttribute('aria-hidden');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('role', 'dialog');
    el.scrollTop = 0;
    void el.offsetWidth;
    el.classList.add('show');
}

function hideModal(target) {
    const el = resolveModal(target);
    const index = el ? openModals.indexOf(el) : -1;
    if (index === -1) return;

    openModals.splice(index, 1);
    el.classList.remove('show');
    el.style.display = 'none';
    el.setAttribute('aria-hidden', 'true');
    el.removeAttribute('aria-modal');

    if (openModals.length === 0) {
        if (modalBackdrop) { modalBackdrop.remove(); modalBackdrop = null; }
        document.body.classList.remove('modal-open');
        document.body.style.paddingRight = '';
    }
    el.dispatchEvent(new CustomEvent('modal:hidden'));
}

function dismissAlert(el) {
    if (!el) return;
    el.classList.remove('show');
    setTimeout(function() { el.remove(); }, 150);
}

// Open / close buttons are wired with data-modal-target and data-dismiss attributes.
// The modals are intentionally "static": clicking outside or pressing Esc does not close them.
document.addEventListener('click', function(e) {
    const opener = e.target.closest('[data-modal-target]');
    if (opener) {
        e.preventDefault();
        showModal(opener.getAttribute('data-modal-target').replace('#', ''));
        return;
    }
    const closer = e.target.closest('[data-dismiss]');
    if (closer) {
        if (closer.getAttribute('data-dismiss') === 'modal') hideModal(closer.closest('.modal'));
        else if (closer.getAttribute('data-dismiss') === 'alert') dismissAlert(closer.closest('.alert'));
    }
});

// Store per-technician variety breakdown for the currently selected year/month/day filter
const periodTechVarietyData = <?= json_encode($periodByTechnician) ?>;
const periodLabelText = <?= json_encode($periodLabel) ?>;

// Full all-time distribution history per technician, used by the row-click detail modal
const techHistoryData = <?= json_encode($techHistoryData) ?>;

// Per-batch distribution summary per technician (distributed / planted / remaining)
const technicianBatchData = <?= json_encode($technicianBatchData) ?>;

// Next batch number per technician, used by the batch picker label
const nextBatchByTech = <?= json_encode($nextBatchByTech) ?>;

// Open batches per technician for the distribute modal batch picker
const openBatchesByTech = <?= json_encode($openBatchesByTech) ?>;

// Full per-batch trace: received -> distributed -> technician -> location ->
// alive / dead / survival, straight from the actual inventory, distribution and
// monitoring records. Used by the Total PCA Seedlings breakdown.
const inventoryBatchTrace = <?= json_encode($inventoryBatchTrace) ?>;

// Seedlings this admin can still hand out, grouped by the batch they came from
const inventoryBatchOptions = <?= json_encode($inventoryBatchOptions) ?>;

// Municipalities assigned to each technician, used by the municipality dropdowns
const techMunisAll = <?= json_encode($techMuniMap) ?>;

function esc(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function fmtQty(value) {
    return Number(value || 0).toLocaleString();
}

// A survival figure is only ever shown when a technician actually submitted a
// monitoring record. Unmonitored seedlings read "no data", never 0% or 100%.
function survivalBadge(rate) {
    if (rate === null || rate === undefined) {
        return '<span class="text-muted">&mdash;</span>';
    }
    const cls = rate >= 80 ? 'bg-success' : (rate >= 60 ? 'bg-warning text-dark' : 'bg-danger');
    return '<span class="badge ' + cls + '">' + Number(rate).toLocaleString(undefined, {maximumFractionDigits: 1}) + '%</span>';
}

function fmtTraceDate(d) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d || '');
    if (!m) return '';
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return months[parseInt(m[2], 10) - 1] + ' ' + parseInt(m[3], 10) + ', ' + m[1];
}

function fmtTraceDateRange(first, last) {
    if (!first && !last) return '<span class="text-muted">—</span>';
    const a = fmtTraceDate(first || last);
    const b = fmtTraceDate(last || first);
    return a === b ? esc(a) : esc(a) + ' – ' + esc(b);
}

function traceSummaryCard(icon, label, value, tone, sub, barPercent) {
    return '<div class="col-6 col-md-3">'
        + '<div class="trace-stat trace-stat-' + tone + '">'
        + '<div class="trace-stat-icon"><i class="' + icon + '"></i></div>'
        + '<div class="trace-stat-body">'
        + '<div class="trace-stat-label">' + esc(label) + '</div>'
        + '<div class="trace-stat-value">' + esc(value) + '</div>'
        + (sub ? '<div class="trace-stat-sub">' + esc(sub) + '</div>' : '')
        + (barPercent !== null && barPercent !== undefined
            ? '<div class="trace-stat-bar"><span style="width:' + Math.max(0, Math.min(100, barPercent)) + '%"></span></div>'
            : '')
        + '</div></div></div>';
}

// "x% of <base>" caption; blank when there is nothing to compare against.
function tracePctOf(part, base, baseName) {
    const b = Number(base || 0);
    if (b <= 0) return '';
    const pct = (Number(part || 0) / b) * 100;
    return pct.toLocaleString(undefined, {maximumFractionDigits: 1}) + '% of ' + baseName;
}

// Which batch is currently opened (null on the batch list).
let inventoryBatchCurrent = null;

// Cards for one technician inside one batch: only what that technician handled.
function renderInventoryTechnicianSummary(tech) {
    const alive = Number(tech.alive || 0);
    const dead  = Number(tech.dead || 0);
    const monitored = alive + dead;
    let rate = tech.survival_rate;
    if (rate === undefined) rate = monitored > 0 ? (alive / monitored) * 100 : null;
    const hasRate = !(rate === null || rate === undefined);
    const rateTone = !hasRate ? 'secondary' : (rate >= 80 ? 'success' : (rate >= 60 ? 'warning' : 'danger'));
    const rateSub = !hasRate
        ? 'No monitoring records yet'
        : (rate >= 80 ? 'Excellent' : (rate >= 60 ? 'Fair' : 'Needs attention')) + ' · ' + fmtQty(monitored) + ' monitored';
    document.getElementById('inventoryBatchSummaryRow').innerHTML = [
        traceSummaryCard('fas fa-truck', 'Quantity Distributed', fmtQty(tech.quantity), 'info', 'Given to ' + (tech.name || 'technician')),
        traceSummaryCard('fas fa-seedling', 'Alive', fmtQty(alive), 'success', tracePctOf(alive, monitored, 'monitored')),
        traceSummaryCard('fas fa-skull-crossbones', 'Dead', fmtQty(dead), 'danger', tracePctOf(dead, monitored, 'monitored')),
        traceSummaryCard('fas fa-heart-pulse', 'Survival Rate', hasRate
            ? Number(rate).toLocaleString(undefined, {maximumFractionDigits: 1}) + '%' : 'No data', rateTone, rateSub, hasRate ? rate : 0)
    ].join('');
}

function renderInventoryBatchSummary(batch) {
    const overall = inventoryBatchTrace.totals || {};
    const lines = inventoryBatchTrace.batches || [];
    const sumLines = function(field) {
        return lines.reduce(function(n, b) { return n + Number(b[field] || 0); }, 0);
    };
    let t;
    if (batch) {
        t = batch;
    } else {
        t = Object.assign({}, overall);
        if (t.planted === undefined) t.planted = sumLines('planted');
        if (t.with_technicians === undefined) t.with_technicians = sumLines('with_technicians');
    }
    let rate = t.survival_rate;
    if (rate === undefined) {
        const monitored = Number(t.alive || 0) + Number(t.dead || 0);
        rate = monitored > 0 ? (Number(t.alive || 0) / monitored) * 100 : null;
    }
    const rateText = (rate === null || rate === undefined)
        ? 'No data'
        : Number(rate).toLocaleString(undefined, {maximumFractionDigits: 1}) + '%';
    const monitored = Number(t.alive || 0) + Number(t.dead || 0);
    const rateTone = (rate === null || rate === undefined) ? 'secondary'
        : (rate >= 80 ? 'success' : (rate >= 60 ? 'warning' : 'danger'));
    const rateSub = (rate === null || rate === undefined)
        ? 'No monitoring records yet'
        : (rate >= 80 ? 'Excellent' : (rate >= 60 ? 'Fair' : 'Needs attention'))
            + ' · ' + fmtQty(monitored) + ' monitored';
    const cards = [
        traceSummaryCard('fas fa-boxes-stacked', 'Total Received', fmtQty(t.received), 'primary', 'Seedlings delivered'),
        traceSummaryCard('fas fa-truck', 'Distributed to Technicians', fmtQty(t.distributed), 'info', tracePctOf(t.distributed, t.received, 'received')),
        traceSummaryCard('fas fa-warehouse', 'Remaining', fmtQty(t.remaining), 'secondary', tracePctOf(t.remaining, t.received, 'received') || 'In stock'),
        traceSummaryCard('fas fa-hand-holding-heart', 'Distributed to Beneficiaries', fmtQty(t.planted), 'purple', tracePctOf(t.planted, t.distributed, 'distributed')),
        traceSummaryCard('fas fa-seedling', 'Alive', fmtQty(t.alive), 'success', tracePctOf(t.alive, monitored, 'monitored')),
        traceSummaryCard('fas fa-skull-crossbones', 'Dead', fmtQty(t.dead), 'danger', tracePctOf(t.dead, monitored, 'monitored')),
        traceSummaryCard('fas fa-heart-pulse', 'Survival Rate', rateText, rateTone, rateSub, (rate === null || rate === undefined) ? 0 : rate)
    ].join('');
    document.getElementById('inventoryBatchSummaryRow').innerHTML = cards;

    const legacyWrap = document.getElementById('inventoryBatchLegacyWrap');
    const legacy = inventoryBatchTrace.legacy || [];
    legacyWrap.style.display = legacy.length > 0 ? '' : 'none';
}

function openInventoryBatchTrace() {
    renderInventoryBatchSummary();

    const tbody = document.getElementById('inventoryBatchLevel1Body');
    tbody.innerHTML = '';
    closeInventoryBatchLevel(2, true);
    closeInventoryBatchLevel(3, true);

    const batches = inventoryBatchTrace.batches || [];
    if (batches.length === 0) {
        tbody.innerHTML = '<tr><td colspan="11" class="text-center text-muted py-4">'
            + '<i class="fas fa-box-open fa-2x mb-2 opacity-50 d-block"></i>'
            + 'No inventory batches recorded yet. Add inventory on the Seedling Information page to start one.'
            + '</td></tr>';
    } else {
        batches.forEach(function(b, index) {
            const date = b.date_received ? b.date_received : '—';
            const tr = document.createElement('tr');
            tr.className = 'batch-row';
            tr.style.cursor = 'pointer';
            tr.title = 'Click to see the technicians this batch was given to';
            tr.innerHTML = `
                <td>
                    <i class="fas fa-box me-2 text-success"></i><strong>${esc(b.batch_label)}</strong>
                    <div class="batch-sub">Received ${esc(date)}</div>
                </td>
                <td>
                    <strong>${esc(b.seedling_name || 'Unknown')}</strong>
                    ${b.variety ? '<div class="batch-sub">' + esc(b.variety) + '</div>' : ''}
                </td>
                <td class="text-center"><strong>${fmtQty(b.received)}</strong></td>
                <td class="text-center">${fmtQty(b.distributed)}</td>
                <td class="text-center">${b.remaining > 0 ? '<span class="badge bg-secondary">' + fmtQty(b.remaining) + '</span>' : '<span class="text-muted">0</span>'}</td>
                <td class="text-center">${fmtQty(b.planted)}</td>
                <td class="text-center">${fmtQty(b.with_technicians)}</td>
                <td class="text-center text-success fw-semibold">${fmtQty(b.alive)}</td>
                <td class="text-center text-danger fw-semibold">${fmtQty(b.dead)}</td>
                <td class="text-center">${survivalBadge(b.survival_rate)}</td>
                <td class="text-center"><i class="fas fa-chevron-right text-success"></i></td>
            `;
            tr.addEventListener('click', function() { openInventoryBatchTechnicians(index); });
            tbody.appendChild(tr);
        });
    }

    const legacyBody = document.getElementById('inventoryBatchLegacyBody');
    legacyBody.innerHTML = '';
    (inventoryBatchTrace.legacy || []).forEach(function(l) {
        const tr = document.createElement('tr');
        tr.innerHTML = '<td><strong>' + esc(l.seedling_name) + '</strong>'
            + (l.variety ? ' <span class="text-muted small">• ' + esc(l.variety) + '</span>' : '')
            + '</td><td class="text-center">' + fmtQty(l.distributed) + '</td>';
        legacyBody.appendChild(tr);
    });

    showModal('inventoryBatchModal');
}

function openInventoryBatchTechnicians(batchIndex) {
    const batch = (inventoryBatchTrace.batches || [])[batchIndex];
    if (!batch) return;

    inventoryBatchCurrent = batch;
    renderInventoryBatchSummary(batch);

    document.getElementById('inventoryBatchLevel2Title').innerHTML =
        '<i class="fas fa-truck me-2"></i>Distributed to Technicians — ' + esc(batch.batch_label)
        + ' &middot; ' + esc(batch.seedling_name || 'Unknown')
        + ' <span class="fw-normal text-muted">(' + fmtQty(batch.distributed) + ' of ' + fmtQty(batch.received) + ')</span>';

    const tbody = document.getElementById('inventoryBatchLevel2Body');
    tbody.innerHTML = '';

    if (!batch.technicians || batch.technicians.length === 0) {
        tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">'
            + '<i class="fas fa-box-open fa-2x mb-2 opacity-50 d-block"></i>'
            + 'None of this batch has been distributed to a technician yet.'
            + '</td></tr>';
    } else {
        batch.technicians.forEach(function(t, techIndex) {
            const tr = document.createElement('tr');
            tr.className = 'batch-row';
            tr.style.cursor = 'pointer';
            tr.title = 'Click to see where this technician planted them';
            tr.innerHTML = `
                <td><i class="fas fa-user-circle me-2 text-success"></i><strong>${esc(t.name)}</strong></td>
                <td class="text-center"><strong>${fmtQty(t.quantity)}</strong></td>
                <td class="text-center">${fmtTraceDateRange(t.date_first, t.date_last)}</td>
                <td class="text-center">${fmtQty(t.planted)}</td>
                <td class="text-center">${fmtQty(t.with_tech)}</td>
                <td class="text-center text-success fw-semibold">${fmtQty(t.alive)}</td>
                <td class="text-center text-danger fw-semibold">${fmtQty(t.dead)}</td>
                <td class="text-center">${survivalBadge(t.survival_rate)}</td>
                <td class="text-center"><i class="fas fa-chevron-right text-success"></i></td>
            `;
            tr.addEventListener('click', function() {
                openInventoryBatchLocations(batchIndex, techIndex);
            });
            tbody.appendChild(tr);
        });
    }

    document.getElementById('inventoryBatchLevel1').style.display = 'none';
    document.getElementById('inventoryBatchLevel2').style.display = '';
    document.getElementById('inventoryBatchLevel3').style.display = 'none';
}

function openInventoryBatchLocations(batchIndex, techIndex) {
    const batch = (inventoryBatchTrace.batches || [])[batchIndex];
    const tech = batch && (batch.technicians || [])[techIndex];
    if (!tech) return;

    renderInventoryTechnicianSummary(tech);

    document.getElementById('inventoryBatchLevel3Title').innerHTML =
        '<i class="fas fa-map-marker-alt me-2"></i>Where Planted — ' + esc(tech.name)
        + ' &middot; ' + esc(batch.batch_label)
        + ' &middot; ' + esc(batch.seedling_name || 'Unknown');

    const tbody = document.getElementById('inventoryBatchLevel3Body');
    tbody.innerHTML = '';

    if (!tech.locations || tech.locations.length === 0) {
        tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">'
            + '<i class="fas fa-map-marker-slash fa-2x mb-2 opacity-50 d-block"></i>'
            + 'This technician has not distributed this batch to any farmer yet, so no planting location is recorded.'
            + '</td></tr>';
    } else {
        tech.locations.forEach(function(loc) {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>${esc(loc.province)}</td>
                <td>${esc(loc.municipality)}</td>
                <td>${esc(loc.barangay)}</td>
                <td class="text-center"><strong>${fmtQty(loc.planted)}</strong></td>
                <td class="text-center">${fmtTraceDateRange(loc.date_first, loc.date_last)}</td>
                <td class="text-center text-success fw-semibold">${fmtQty(loc.alive)}</td>
                <td class="text-center text-danger fw-semibold">${fmtQty(loc.dead)}</td>
                <td class="text-center">${survivalBadge(loc.survival_rate)}</td>
                <td class="text-center">${loc.monitored > 0 ? esc(loc.visits) + ' visit' + (loc.visits === 1 ? '' : 's') : '<span class="text-muted">not monitored</span>'}</td>
            `;
            tbody.appendChild(tr);
        });
    }

    document.getElementById('inventoryBatchLevel1').style.display = 'none';
    document.getElementById('inventoryBatchLevel2').style.display = 'none';
    document.getElementById('inventoryBatchLevel3').style.display = '';
}

function closeInventoryBatchLevel(level, silent) {
    if (level === 3) {
        document.getElementById('inventoryBatchLevel3').style.display = 'none';
        if (!silent) {
            document.getElementById('inventoryBatchLevel2').style.display = '';
            if (inventoryBatchCurrent) renderInventoryBatchSummary(inventoryBatchCurrent);
        }
        return;
    }
    document.getElementById('inventoryBatchLevel2').style.display = 'none';
    document.getElementById('inventoryBatchLevel3').style.display = 'none';
    if (!silent) document.getElementById('inventoryBatchLevel1').style.display = '';
    inventoryBatchCurrent = null;
    renderInventoryBatchSummary();
}

let currentTechDetailData = [];

function openTechDetailModal(techId) {
    const techData = techHistoryData[techId];
    if (!techData) return;

    currentTechDetailData = techData.history || [];

    document.getElementById('techDetailModalName').textContent = techData.name;
    document.getElementById('techDetailTotalSeedlings').textContent = techData.total_seedlings.toLocaleString() + ' seedlings remaining';

    // Reset filter inputs
    document.getElementById('tdFilterFarmer').value = '';
    const muniSel = document.getElementById('tdFilterMunicipality');
    const assigned = techMunisAll[techId] || [];
    const present = currentTechDetailData
        .map(r => (r.municipality || '').trim())
        .filter(m => m !== '' && m !== 'Unknown');
    const muniList = Array.from(new Set(assigned.concat(present))).sort();
    muniSel.innerHTML = '<option value="">All municipalities</option>' + muniList
        .map(m => '<option value="' + m.replace(/"/g, '&quot;') + '">' + m.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</option>')
        .join('');
    muniSel.value = '';
    document.getElementById('tdFilterItemType').value = '';
    document.getElementById('tdFilterDateFrom').value = '';
    document.getElementById('tdFilterDateTo').value = '';

    renderTechDetailRows(currentTechDetailData);

    showModal('techDetailModal');
}

function renderTechDetailRows(rows) {
    const tbody = document.getElementById('techDetailModalBody');
    tbody.innerHTML = '';

    if (rows.length === 0) {
        tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4"><i class="fas fa-box-open fa-2x mb-2 opacity-50 d-block"></i>No records found</td></tr>';
        document.getElementById('tdResultCount').textContent = '0 record(s) found';
    } else {
        rows.forEach(function(row, i) {
            const tr = document.createElement('tr');
            const itemBadge = '<span class="badge-seedlings" style="font-size:11px; padding:3px 8px;"><i class="fas fa-seedling me-1"></i>Seedling</span>';
            const varietyLine = row.variety ? '<br><small class="text-muted">' + row.variety + '</small>' : '';
            tr.innerHTML = `
                <td>${i + 1}</td>
                <td><strong>${row.farmer_name}</strong></td>
                <td>${row.municipality || '-'}</td>
                <td>${row.barangay || '-'}</td>
                <td>${itemBadge}</td>
                <td><strong>${row.seedling_name || 'Unknown'}</strong>${varietyLine}</td>
                <td class="text-center"><strong>${row.quantity_given.toLocaleString()}</strong></td>
                <td>${row.batch_label || '-'}</td>
                <td>${row.date}</td>
            `;
            tbody.appendChild(tr);
        });
        document.getElementById('tdResultCount').textContent = rows.length + ' record(s) found';
    }
}

function filterTechDetailRows() {
    const farmerFilter = (document.getElementById('tdFilterFarmer').value || '').toLowerCase().trim();
    const municipalityFilter = (document.getElementById('tdFilterMunicipality').value || '').toLowerCase().trim();
    const itemTypeFilter = document.getElementById('tdFilterItemType').value;
    const dateFrom = document.getElementById('tdFilterDateFrom').value;
    const dateTo = document.getElementById('tdFilterDateTo').value;

    const filtered = currentTechDetailData.filter(function(row) {
        if (farmerFilter && !row.farmer_name.toLowerCase().includes(farmerFilter)) return false;
        if (municipalityFilter && !(row.municipality || '').toLowerCase().includes(municipalityFilter)) return false;
        if (itemTypeFilter && row.item_type !== itemTypeFilter) return false;
        if (dateFrom && row.date_raw && row.date_raw.substring(0, 10) < dateFrom) return false;
        if (dateTo && row.date_raw && row.date_raw.substring(0, 10) > dateTo) return false;
        return true;
    });

    renderTechDetailRows(filtered);
}

function clearTechDetailFilters() {
    document.getElementById('tdFilterFarmer').value = '';
    document.getElementById('tdFilterMunicipality').value = '';
    document.getElementById('tdFilterItemType').value = '';
    document.getElementById('tdFilterDateFrom').value = '';
    document.getElementById('tdFilterDateTo').value = '';
    renderTechDetailRows(currentTechDetailData);
}

function openTechVarietyBreakdown(techId) {
    const techData = periodTechVarietyData[techId];
    if (!techData) return;

    document.getElementById('techVarietyModalName').textContent = techData.name;
    document.getElementById('techVarietyModalPeriod').textContent = 'Distributed on ' + periodLabelText;

    const tbody = document.getElementById('techVarietyModalBody');
    tbody.innerHTML = '';

    if (!techData.varieties || techData.varieties.length === 0) {
        tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4"><i class="fas fa-box-open fa-2x mb-2 opacity-50 d-block"></i>No varieties recorded</td></tr>';
    } else {
        techData.varieties.forEach(function(v) {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td><strong>${v.seedling_name || 'Unknown'}</strong></td>
                <td>${v.variety || '-'}</td>
                <td class="text-center">${v.seedlings > 0 ? `<span class="badge-seedlings">${v.seedlings.toLocaleString()}</span>` : '<span class="text-muted">—</span>'}</td>
            `;
            tbody.appendChild(row);
        });
    }

    showModal('techVarietyModal');
}

function openTechBatchVariety(techId, batchKey) {
    const techData = technicianBatchData[techId];
    if (!techData) return;

    const batch = techData.batches[batchKey];
    if (!batch) return;

    document.getElementById('techBatchVarietyName').textContent = techData.name + ' — ' + batch.label;
    let summary = 'Distributed: ' + batch.distributed.toLocaleString()
        + ' | Planted / Distributed to Farmers: ' + batch.planted.toLocaleString()
        + ' | Remaining with Technician: ' + batch.remaining.toLocaleString();
    if (batch.status === 'Completed') summary += ' | Status: Completed';
    else if (batch.status === 'Legacy') summary += ' | Legacy records (before per-batch tracking)';
    else summary += ' | Status: Open';
    document.getElementById('techBatchVarietyPeriod').textContent = summary;

    const tbody = document.getElementById('techBatchVarietyBody');
    tbody.innerHTML = '';

    if (!batch.varieties || batch.varieties.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4"><i class="fas fa-box-open fa-2x mb-2 opacity-50 d-block"></i>No seedling varieties recorded in this batch</td></tr>';
    } else {
        batch.varieties.forEach(function(v) {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td><strong>${v.seedling_name || 'Unknown'}</strong></td>
                <td>${v.variety || '-'}</td>
                <td class="text-center"><strong>${v.distributed.toLocaleString()}</strong></td>
                <td class="text-center">${(v.distributed - v.remaining).toLocaleString()}</td>
                <td class="text-center">${v.remaining.toLocaleString()}</td>
            `;
            tbody.appendChild(row);
        });
    }

    showModal('techBatchVarietyModal');
}

// Technician batch report modal helpers (hide the report modal before opening a detail/variety modal to avoid stacking)
function openTechReportDetail(techId) {
    hideModal('reportsModal');
    openTechDetailModal(techId);
}

function openTechReportBatchVariety(techId, batchKey) {
    hideModal('reportsModal');
    openTechBatchVariety(techId, batchKey);
}

// Handle seedling selection for distribution
document.addEventListener('DOMContentLoaded', function() {
    // Auto-dismiss the success alert after a few seconds
    const statusAlert = document.getElementById('statusAlert');
    if (statusAlert && statusAlert.dataset.autoDismiss === 'true') {
        setTimeout(function() {
            dismissAlert(statusAlert);
        }, 4000);
    }

    // Technician search dropdown
    const techMuniMap = <?= json_encode($techMuniMap) ?>;
    const techSearchInput = document.getElementById('techSearchInput');
    const techDropdown = document.getElementById('techDropdownList');
    const techHiddenId = document.getElementById('technician_id');
    const techDisplay = document.getElementById('techSearchDisplay');
    const techSelectedName = document.getElementById('techSelectedName');
    const selectedTechMunis = document.getElementById('selectedTechMunis');
    const techItems = techDropdown ? techDropdown.querySelectorAll('.tech-search-item') : [];
    const techEmpty = techDropdown ? techDropdown.querySelector('.tech-search-empty') : null;

    function clearTechSelection() {
        if (!techHiddenId) return;
        techHiddenId.value = '';
        techSearchInput.value = '';
        techSearchInput.style.display = 'block';
        techDisplay.style.display = 'none';
        if (selectedTechMunis) selectedTechMunis.innerHTML = '';
        if (batchSelect) {
            batchSelect.innerHTML = '<option value="0">Select technician first</option>';
            document.getElementById('start_new_batch').value = '1';
            batchAvailableText.innerHTML = '<i class="fas fa-info-circle me-1"></i>Select a technician to choose a batch';
        }
        techSearchInput.focus();
    }

    // Filter technicians by typed text (name, municipality OR province)
    function filterTechList() {
        const query = techSearchInput.value.toLowerCase().trim();
        let visibleCount = 0;
        techItems.forEach(function(item) {
            const name = (item.getAttribute('data-name') || '').toLowerCase();
            const areas = JSON.parse(item.getAttribute('data-areas') || '[]'); // ["Province|Municipality", ...]

            let matchesQuery = query === '' || name.includes(query);
            if (!matchesQuery) {
                matchesQuery = areas.some(function(a) {
                    const parts = a.split('|');
                    const prov  = (parts[0] || '').toLowerCase();
                    const muni  = (parts[1] || '').toLowerCase();
                    return prov.includes(query) || muni.includes(query);
                });
            }

            const show = matchesQuery;

            item.style.display = show ? 'block' : 'none';
            if (show) visibleCount++;
        });
        if (techEmpty) techEmpty.style.display = visibleCount === 0 ? 'block' : 'none';
    }

    if (techSearchInput && techDropdown) {
        // Show dropdown on focus
        techSearchInput.addEventListener('focus', function() {
            techDropdown.style.display = 'block';
            filterTechList();
        });

        // Filter on typing
        techSearchInput.addEventListener('input', filterTechList);

        // Click to select a technician
        techItems.forEach(function(item) {
            item.addEventListener('click', function() {
                const id = this.getAttribute('data-id');
                const name = this.getAttribute('data-name');
                techHiddenId.value = id;
                techSearchInput.value = name;
                techSelectedName.textContent = name;
                techDisplay.style.display = 'block';
                techSearchInput.style.display = 'none';
                techDropdown.style.display = 'none';

                // Show assigned municipalities
                const munis = techMuniMap[id] || [];
                if (munis.length > 0) {
                    selectedTechMunis.innerHTML = munis.map(m => {
                        return '<span class="badge bg-success bg-opacity-10 text-success me-1 mb-1" style="font-weight:500;"><i class="fas fa-map-marker-alt me-1"></i>' + m + '</span>';
                    }).join('');
                } else {
                    selectedTechMunis.innerHTML = '<span class="text-muted small"><i class="fas fa-info-circle me-1"></i>No municipalities assigned</span>';
                }

                populateBatchPicker(id);
            });
        });

        // Close dropdown when clicking outside
        document.addEventListener('click', function(e) {
            if (!techSearchInput.contains(e.target) && !techDropdown.contains(e.target)) {
                techDropdown.style.display = 'none';
            }
        });

        // Allow clearing the selection by clicking the selected name display
        if (techDisplay) {
            techDisplay.style.cursor = 'pointer';
            techDisplay.title = 'Click to change technician';
            techDisplay.addEventListener('click', function() {
                clearTechSelection();
            });
        }
    }

    const seedlingSelect = document.getElementById('seedling_id');
    const seedlingQtyInput = document.getElementById('seedling_qty');
    const seedlingAvailableText = document.getElementById('seedlingAvailableText');
    const stockBadges = document.getElementById('stockBadges');
    const seedlingStockBadge = document.getElementById('seedlingStockBadge');
    const seedlingStockValue = document.getElementById('seedlingStockValue');
    const qtyWarning = document.getElementById('qtyWarning');
    const distributeForm = document.getElementById('distributeForm');
    const batchSelect = document.getElementById('batch_id');
    const batchAvailableText = document.getElementById('batchAvailableText');

    const inventoryBatchSelect = document.getElementById('inventory_batch_item_id');
    const inventoryBatchCol = document.getElementById('distributeInventoryBatchCol');
    const legacyVarietyCol = document.getElementById('distributeLegacyVarietyCol');
    const inventoryBatchHint = document.getElementById('inventoryBatchHint');
    // Batch-backed mode switches on as soon as one inventory batch still has
    // stock, so a delivery can never be distributed without being traceable.
    // With no batches received yet the previous per-variety picker is kept.
    const batchBackedMode = Array.isArray(inventoryBatchOptions) && inventoryBatchOptions.length > 0;

    function resetQtyText(el, msg) {
        el.innerHTML = `<i class="fas fa-info-circle me-1"></i>${msg}`;
    }

    function showQuantityState(maxQty, stockDisplay) {
        seedlingQtyInput.max = maxQty;
        stockBadges.style.display = 'block';
        seedlingStockValue.textContent = stockDisplay;
        seedlingStockBadge.classList.toggle('low', maxQty < 10);

        if (maxQty > 0) {
            seedlingAvailableText.innerHTML = `<i class="fas fa-warehouse me-1"></i><strong>${stockDisplay}</strong> available | Max: <strong>${stockDisplay}</strong>`;
        } else {
            resetQtyText(seedlingAvailableText, 'No seedlings left in this batch');
        }
    }

    function clearQuantityState(msg) {
        seedlingQtyInput.max = 0;
        seedlingQtyInput.value = '';
        stockBadges.style.display = 'none';
        resetQtyText(seedlingAvailableText, msg);
    }

    function applyInventoryBatchSelection() {
        if (!inventoryBatchSelect) return;

        const option = inventoryBatchSelect.selectedOptions[0];
        if (!option || !inventoryBatchSelect.value) {
            clearQuantityState('Select the inventory batch these seedlings come from');
            if (inventoryBatchHint) {
                inventoryBatchHint.innerHTML = '<span class="text-muted"><i class="fas fa-info-circle me-1"></i>Select a batch to distribute from. The seedling variety is taken from the batch, so the delivery is always traceable.</span>';
            }
            return;
        }

        // Keep the legacy select in step so the server always receives a matching
        // seedling_id whichever control the admin actually used.
        const seedlingId = option.getAttribute('data-seedling-id');
        if (seedlingSelect && seedlingId) {
            seedlingSelect.value = seedlingId;
        }

        const remaining = parseInt(option.getAttribute('data-remaining') || '0', 10) || 0;
        const received  = parseInt(option.getAttribute('data-received') || '0', 10) || 0;
        seedlingQtyInput.value = '';
        showQuantityState(remaining, remaining.toLocaleString());

        if (inventoryBatchHint) {
            const variety = option.getAttribute('data-variety');
            inventoryBatchHint.innerHTML = '<i class="fas fa-box me-1"></i><strong>'
                + esc(option.getAttribute('data-batch-label') || '') + '</strong>'
                + ' &middot; <strong>' + esc(option.getAttribute('data-seedling-name') || 'Unknown') + '</strong>'
                + (variety ? ' &middot; ' + esc(variety) : '')
                + ' &middot; ' + received.toLocaleString() + ' received, '
                + remaining.toLocaleString() + ' remaining';
        }
    }

    function syncBatchBackedMode() {
        if (inventoryBatchSelect) {
            inventoryBatchSelect.disabled = !batchBackedMode;
            inventoryBatchSelect.required = batchBackedMode;
            if (inventoryBatchCol) {
                inventoryBatchCol.style.display = batchBackedMode ? '' : 'none';
            }
        }
        if (seedlingSelect) {
            // disabled rather than hidden so the browser never tries to focus a
            // required control that is not on screen
            seedlingSelect.disabled = batchBackedMode;
            seedlingSelect.required = !batchBackedMode;
            if (legacyVarietyCol) {
                legacyVarietyCol.style.display = batchBackedMode ? 'none' : '';
            }
        }
        if (batchBackedMode) {
            applyInventoryBatchSelection();
        }
    }

    function updateBatchSelectionText() {
        if (!batchSelect) return;
        if (batchSelect.value === '0') {
            document.getElementById('start_new_batch').value = '1';
            batchAvailableText.innerHTML = '<i class="fas fa-plus-circle me-1"></i>A new batch will be created for this technician.';
        } else {
            document.getElementById('start_new_batch').value = '0';
            batchAvailableText.innerHTML = '<i class="fas fa-check-circle me-1"></i>Records will be logged under the selected open batch.';
        }
    }

    function populateBatchPicker(techId) {
        if (!batchSelect) return;
        batchSelect.innerHTML = '';

        let nextN = nextBatchByTech[techId] || 0;
        if (!nextN) {
            const openB = openBatchesByTech[techId] || [];
            let mx = 0;
            openB.forEach(function(b) {
                const n = parseInt(String(b.batch_label).replace(/[^0-9]/g, ''), 10);
                if (Number.isFinite(n) && n > mx) mx = n;
            });
            nextN = mx + 1;
        }

        const newOpt = document.createElement('option');
        newOpt.value = '0';
        newOpt.textContent = '+ Start New Batch (Batch ' + nextN + ')';
        batchSelect.appendChild(newOpt);

        const openB = openBatchesByTech[techId] || [];
        if (openB.length > 0) {
            const optGroup = document.createElement('optgroup');
            optGroup.label = 'Existing open batches';
            openB.forEach(function(b) {
                const opt = document.createElement('option');
                opt.value = b.batch_id;
                opt.textContent = b.batch_label + ' (Open)';
                optGroup.appendChild(opt);
            });
            batchSelect.appendChild(optGroup);
        }
        updateBatchSelectionText();
    }

    if (batchSelect) {
        batchSelect.addEventListener('change', updateBatchSelectionText);
    }

    if (inventoryBatchSelect) {
        inventoryBatchSelect.addEventListener('change', applyInventoryBatchSelection);
    }
    syncBatchBackedMode();

    if (seedlingSelect) {
        seedlingSelect.addEventListener('change', function() {
            const selectedOption = this.selectedOptions[0];
            const maxSeedlings = parseInt(selectedOption?.getAttribute('data-max-seedlings')) || 0;
            const stockSeedlingsDisplay = selectedOption?.getAttribute('data-stock-seedlings') || '0';

            seedlingQtyInput.value = '';

            if (!this.value) {
                stockBadges.style.display = 'none';
                resetQtyText(seedlingAvailableText, 'Select seedling type first');
                return;
            }

            showQuantityState(maxSeedlings, stockSeedlingsDisplay);
            if (maxSeedlings <= 0) {
                resetQtyText(seedlingAvailableText, 'No seedling stock for this type');
            }
        });
    }

    if (seedlingQtyInput) {
        seedlingQtyInput.addEventListener('input', function() {
            const maximum = parseInt(this.max, 10) || 0;
            const entered = parseInt(this.value, 10);
            if (Number.isFinite(entered) && entered > maximum) {
                this.value = maximum;
            }
        });
    }

    if (distributeForm) {
        distributeForm.addEventListener('submit', function(e) {
            // Multiple-technician mode has its own validation (Multiple Distribution box)
            const multiModeField = document.getElementById('multi_mode');
            if (multiModeField && multiModeField.value === '1') return;

            const seedlingQty = parseInt(seedlingQtyInput.value) || 0;

            if (batchBackedMode && (!inventoryBatchSelect || !inventoryBatchSelect.value)) {
                e.preventDefault();
                qtyWarning.style.display = 'block';
                qtyWarning.innerHTML = '<div class="alert alert-warning mb-0 py-2">'
                    + '<i class="fas fa-exclamation-triangle me-1"></i>Select the inventory batch these seedlings come from.'
                    + '</div>';
                if (inventoryBatchSelect) inventoryBatchSelect.focus();
                return;
            }

            if (seedlingQty <= 0) {
                e.preventDefault();
                qtyWarning.style.display = 'block';
                qtyWarning.innerHTML = '<div class="alert alert-warning mb-0 py-2">'
                    + '<i class="fas fa-exclamation-triangle me-1"></i>Enter a quantity and select a batch.'
                    + '</div>';
                return;
            }
            qtyWarning.style.display = 'none';

            const maxSeedlings = parseInt(seedlingQtyInput.max) || 0;
            if (seedlingQty > maxSeedlings) {
                e.preventDefault();
                alert('Quantity entered exceeds available stock.');
            }
        });
    }
    document.getElementById('reportsModal').addEventListener('modal:hidden', function() {
        const searchInput = document.getElementById('batchReportSearch');
        const clearBtn = document.getElementById('batchReportSearchClear');
        if (searchInput) searchInput.value = '';
        if (clearBtn) clearBtn.style.display = 'none';
        filterBatchReportCards('');
    });

    const batchReportSearch = document.getElementById('batchReportSearch');
    const batchReportSearchClear = document.getElementById('batchReportSearchClear');
    if (batchReportSearchClear) {
        batchReportSearchClear.addEventListener('click', function() {
            batchReportSearch.value = '';
            batchReportSearchClear.style.display = 'none';
            filterBatchReportCards('');
            batchReportSearch.focus();
        });
    }
    if (batchReportSearch) {
        batchReportSearch.addEventListener('input', function() {
            filterBatchReportCards(this.value);
        });
        filterBatchReportCards('');
    }
});

function filterBatchReportCards(q) {
    q = (q || '').trim().toLowerCase();
    const clearBtn = document.getElementById('batchReportSearchClear');
    if (clearBtn) clearBtn.style.display = q ? 'inline-block' : 'none';

    const cards = document.querySelectorAll('.batch-report-card');
    let visible = 0;
    cards.forEach(function(card) {
        const matched = !q || ((card.getAttribute('data-search') || '').indexOf(q) !== -1);
        card.classList.toggle('d-none', !matched);
        if (matched) visible++;
    });

    const empty = document.getElementById('batchReportEmpty');
    if (empty) empty.classList.toggle('d-none', visible !== 0 || cards.length === 0);

    const countEl = document.getElementById('batchReportResultCount');
    if (countEl) {
        countEl.textContent = cards.length === 0
            ? ''
            : (q ? visible + ' match(es) for "' + q + '"' : visible + ' technician(s)');
    }
}

function filterCardMunicipalities(sel) {
    const card = sel.closest('.batch-report-card');
    if (!card) return;
    const muni = sel.value;
    const groups = card.querySelectorAll('.muni-group');
    let visible = 0;
    groups.forEach(function(g) {
        const show = muni === '' || (g.getAttribute('data-muni') || '') === muni;
        g.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const note = card.querySelector('.card-muni-none');
    if (note) note.classList.toggle('d-none', !(muni !== '' && visible === 0));
}
</script>

<script>
// =====================================================================
// MULTIPLE DISTRIBUTION BOX
// Several inventory batch lines (batch + variety + quantity) -> the one technician
// and distribution batch chosen in the form above.
// Relies on globals from the main script: esc, inventoryBatchOptions.
// =====================================================================
document.addEventListener('DOMContentLoaded', function() {
    const form        = document.getElementById('distributeForm');
    const invSelect   = document.getElementById('inventory_batch_item_id');
    const box         = document.getElementById('multiDistBox');
    const modeInput   = document.getElementById('multi_mode');
    const rowsWrap    = document.getElementById('multiRows');
    const msgBox      = document.getElementById('multiMsg');
    const submitLabel = document.getElementById('distributeSubmitLabel');
    if (!form || !invSelect || !box || !modeInput || !rowsWrap) return;

    const modeButtons  = document.querySelectorAll('#distModeToggle .dist-mode-btn');
    const singleOnly   = form.querySelectorAll('.single-mode-only');
    // Disabled fields are neither validated nor submitted, so single and multiple never mix
    const singleInputs = [invSelect, document.getElementById('seedling_qty')].filter(Boolean);
    const lines = Array.isArray(inventoryBatchOptions) ? inventoryBatchOptions : [];
    let rowSeq = 0;

    function showMsg(text) { msgBox.textContent = text; msgBox.style.display = 'block'; }
    function hideMsg() { msgBox.style.display = 'none'; msgBox.textContent = ''; }

    function allRows() { return Array.prototype.slice.call(rowsWrap.querySelectorAll('.multi-row')); }
    function rowQty(row) { return parseInt(row.querySelector('.multi-qty').value, 10) || 0; }

    function rowRemaining(row) {
        const opt = row.querySelector('.multi-item').selectedOptions[0];
        if (!opt || !opt.value) return null;
        return parseInt(opt.getAttribute('data-remaining') || '0', 10) || 0;
    }

    // Option list grouped per received batch, same shape as the single Inventory Batch dropdown
    function itemOptionsHtml() {
        let html = '<option value="">Select inventory batch</option>';
        let current = null;
        lines.forEach(function(o) {
            if (current !== o.batch_label) {
                if (current !== null) html += '</optgroup>';
                current = o.batch_label;
                html += '<optgroup label="' + esc(o.batch_label + (o.date_received ? ' — received ' + o.date_received : '')) + '">';
            }
            html += '<option value="' + esc(o.inventory_batch_item_id) + '" data-remaining="' + esc(o.remaining) + '">'
                  + esc(o.seedling_name) + (o.variety ? ' • ' + esc(o.variety) : '')
                  + ' — ' + Number(o.remaining).toLocaleString() + ' left</option>';
        });
        if (current !== null) html += '</optgroup>';
        return html;
    }

    // A line can only be picked in one row
    function refreshItemOptions() {
        const selects = Array.prototype.slice.call(rowsWrap.querySelectorAll('.multi-item'));
        const chosen = selects.map(function(s) { return s.value; }).filter(Boolean);
        selects.forEach(function(sel) {
            Array.prototype.slice.call(sel.options).forEach(function(o) {
                if (!o.value) return;
                o.disabled = chosen.indexOf(o.value) !== -1 && o.value !== sel.value;
            });
        });
    }

    function clampRow(row) {
        const input = row.querySelector('.multi-qty');
        const remaining = rowRemaining(row);
        const hint = row.querySelector('.multi-left');
        if (remaining === null) {
            input.removeAttribute('max');
            hint.textContent = '';
            return;
        }
        input.max = remaining;
        hint.innerHTML = '<i class="fas fa-warehouse me-1"></i>' + remaining.toLocaleString() + ' available in this batch';
        const entered = parseInt(input.value, 10);
        if (Number.isFinite(entered) && entered > remaining) input.value = remaining > 0 ? remaining : '';
        if (Number.isFinite(entered) && entered < 0) input.value = '';
    }

    function refreshSummary() {
        let total = 0, filled = 0;
        allRows().forEach(function(r) {
            const q = rowQty(r);
            total += q;
            if (q > 0 && r.querySelector('.multi-item').value) filled++;
        });
        document.getElementById('multiLines').textContent = filled.toLocaleString();
        document.getElementById('multiTotal').textContent = total.toLocaleString();

        if (submitLabel) {
            submitLabel.textContent = (modeInput.value === '1' && total > 0)
                ? 'Distribute ' + total.toLocaleString() + ' seedling' + (total === 1 ? '' : 's')
                : 'Distribute';
        }
        const rows = allRows();
        rows.forEach(function(r) { r.querySelector('.multi-remove').disabled = rows.length <= 1; });
    }

    function addRow() {
        if (allRows().length >= lines.length) {
            showMsg('Every available inventory batch has already been added.');
            return null;
        }
        hideMsg();

        const idx = rowSeq++;
        const row = document.createElement('div');
        row.className = 'multi-row';
        row.innerHTML =
            '<div class="multi-cell multi-cell-item">'
          +   '<label class="multi-mini-label">Inventory Batch &middot; Seedling</label>'
          +   '<select class="form-select form-select-sm multi-item" name="multi[' + idx + '][item_id]">' + itemOptionsHtml() + '</select>'
          +   '<div class="multi-muni multi-left"></div>'
          + '</div>'
          + '<div class="multi-cell multi-cell-qty">'
          +   '<label class="multi-mini-label">Quantity</label>'
          +   '<input type="number" class="form-control form-control-sm multi-qty" name="multi[' + idx + '][qty]" min="1" placeholder="e.g. 100">'
          + '</div>'
          + '<div class="multi-cell-remove">'
          +   '<button type="button" class="btn btn-outline-danger btn-sm multi-remove" title="Remove this row"><i class="fas fa-trash"></i></button>'
          + '</div>';
        rowsWrap.appendChild(row);

        const itemSel = row.querySelector('.multi-item');
        const qtyInput = row.querySelector('.multi-qty');

        itemSel.addEventListener('change', function() {
            hideMsg();
            qtyInput.value = '';
            refreshItemOptions();
            clampRow(row);
            refreshSummary();
        });
        qtyInput.addEventListener('input', function() {
            hideMsg();
            clampRow(row);
            refreshSummary();
        });
        row.querySelector('.multi-remove').addEventListener('click', function() {
            if (allRows().length <= 1) return;
            row.remove();
            hideMsg();
            refreshItemOptions();
            refreshSummary();
        });

        refreshItemOptions();
        refreshSummary();
        return row;
    }

    function setMode(mode) {
        const multi = mode === 'multi';
        modeInput.value = multi ? '1' : '0';

        modeButtons.forEach(function(btn) {
            btn.classList.toggle('active', btn.getAttribute('data-mode') === mode);
        });
        singleOnly.forEach(function(el) { el.style.display = multi ? 'none' : ''; });
        singleInputs.forEach(function(el) { el.disabled = multi; });
        box.style.display = multi ? '' : 'none';
        hideMsg();

        if (multi) {
            if (allRows().length === 0) { addRow(); addRow(); }
            refreshSummary();
        } else if (submitLabel) {
            submitLabel.textContent = 'Distribute';
        }
    }

    modeButtons.forEach(function(btn) {
        btn.addEventListener('click', function() { setMode(btn.getAttribute('data-mode')); });
    });
    document.getElementById('multiAddRow').addEventListener('click', addRow);

    form.addEventListener('submit', function(e) {
        if (modeInput.value !== '1') return;

        function stop(message) { e.preventDefault(); showMsg(message); }

        const techField = document.getElementById('technician_id');
        if (!techField || !techField.value) { stop('Select a technician first.'); return; }

        let total = 0, valid = 0, partial = false, over = '';
        allRows().forEach(function(r) {
            const itemSel = r.querySelector('.multi-item');
            const qty = rowQty(r);
            if (!itemSel.value && qty <= 0) return; // untouched row, ignored by the server too
            if (!itemSel.value || qty <= 0) { partial = true; return; }
            const remaining = rowRemaining(r);
            if (remaining !== null && qty > remaining) over = itemSel.selectedOptions[0].textContent.trim();
            total += qty;
            valid++;
        });

        if (partial)     { stop('Every row needs an inventory batch and a quantity of at least 1. Remove any row you do not need.'); return; }
        if (valid === 0) { stop('Add at least one inventory batch and a quantity to distribute.'); return; }
        if (over)        { stop('The quantity is higher than what is left in: ' + over); return; }
        hideMsg();
    });
});
</script>
</body>
</html>
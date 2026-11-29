<?php

if (!function_exists('ensureInventoryBatchSchema')) {

    function ensureInventoryBatchSchema(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $ready = false;

        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS inventory_batches (
                    inventory_batch_id INT NOT NULL AUTO_INCREMENT,
                    batch_number    INT NOT NULL,
                    batch_label     VARCHAR(50) NOT NULL,
                    date_received   DATE NOT NULL,
                    remarks         VARCHAR(255) NULL,
                    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (inventory_batch_id),
                    UNIQUE KEY uniq_inventory_batch_label (batch_label)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS inventory_batch_items (
                    inventory_batch_item_id   INT NOT NULL AUTO_INCREMENT,
                    inventory_batch_id        INT NOT NULL,
                    seedling_id               INT NOT NULL,
                    item_type                 ENUM('seedling','seednut') NOT NULL DEFAULT 'seedling',
                    total_quantity_received   INT NOT NULL DEFAULT 0,
                    created_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (inventory_batch_item_id),
                    UNIQUE KEY uniq_inventory_batch_variety (inventory_batch_id, seedling_id, item_type),
                    KEY idx_inventory_batch_variety (seedling_id, item_type),
                    CONSTRAINT fk_inventory_batch_items_batch
                        FOREIGN KEY (inventory_batch_id) REFERENCES inventory_batches (inventory_batch_id) ON DELETE CASCADE,
                    CONSTRAINT fk_inventory_batch_items_seedling
                        FOREIGN KEY (seedling_id) REFERENCES coconut_seedlings (seedling_id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            ");

            $linkColumns = [
                'seedling_distribution' => 'fk_seedling_distribution_inventory_batch',
                'farmer_allocations'    => 'fk_farmer_allocations_inventory_batch',
            ];
            foreach ($linkColumns as $table => $constraint) {
                $probe = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'inventory_batch_item_id'")->fetch();
                if ($probe) {
                    continue;
                }
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN inventory_batch_item_id INT NULL");
                try {
                    $pdo->exec("ALTER TABLE `$table` ADD INDEX `$constraint` (inventory_batch_item_id)");
                } catch (PDOException $e) {
                }
            }

            $ready = true;
        } catch (PDOException $e) {
            $ready = false;
        }

        return $ready;
    }

}

if (!function_exists('nextInventoryBatchNumber')) {

    function nextInventoryBatchNumber(PDO $pdo): int
    {
        try {
            $max = (int)$pdo->query("SELECT COALESCE(MAX(batch_number), 0) FROM inventory_batches")->fetchColumn();
        } catch (PDOException $e) {
            $max = 0;
        }
        return $max + 1;
    }

}

if (!function_exists('inventoryBatchList')) {

    function inventoryBatchList(PDO $pdo): array
    {
        $batches = [];
        $order   = [];

        try {
            $stmt = $pdo->query("
                SELECT ib.inventory_batch_id, ib.batch_number, ib.batch_label,
                       ib.date_received, ib.remarks,
                       ibi.inventory_batch_item_id, ibi.seedling_id, ibi.item_type,
                       ibi.total_quantity_received,
                       cs.seedling_name, cs.variety
                FROM inventory_batches ib
                LEFT JOIN inventory_batch_items ibi ON ibi.inventory_batch_id = ib.inventory_batch_id
                LEFT JOIN coconut_seedlings cs     ON cs.seedling_id = ibi.seedling_id
                ORDER BY ib.batch_number DESC, ib.inventory_batch_id DESC,
                         COALESCE(ibi.inventory_batch_item_id, 0), cs.seedling_name
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];
        }

        foreach ($rows as $row) {
            $batchId = (int)$row['inventory_batch_id'];
            if (!isset($batches[$batchId])) {
                $stamp = !empty($row['date_received']) ? (string)$row['date_received'] : '';
                $batches[$batchId] = [
                    'inventory_batch_id' => $batchId,
                    'batch_number'       => (int)$row['batch_number'],
                    'batch_label'        => (string)$row['batch_label'],
                    'date_received'      => $stamp === '' ? '' : substr($stamp, 0, 10),
                    'remarks'            => (string)($row['remarks'] ?? ''),
                    'varieties'          => [],
                    'received'           => 0,
                ];
                $order[] = $batchId;
            }

            if ($row['inventory_batch_item_id'] === null) {
                continue;
            }

            $batches[$batchId]['varieties'][] = [
                'inventory_batch_item_id' => (int)$row['inventory_batch_item_id'],
                'seedling_id'             => (int)$row['seedling_id'],
                'seedling_name'           => (string)($row['seedling_name'] ?? ''),
                'variety'                 => (string)($row['variety'] ?? ''),
                'item_type'               => (string)($row['item_type'] ?? 'seedling'),
                'received'                => (int)$row['total_quantity_received'],
            ];
            $batches[$batchId]['received'] += (int)$row['total_quantity_received'];
        }

        return $batches;
    }

}

if (!function_exists('recordInventoryReceipt')) {

    function recordInventoryReceipt(PDO $pdo, array $opts): array
    {
        $batchId   = (int)($opts['inventory_batch_id'] ?? 0);
        $seedlingId = (int)($opts['seedling_id'] ?? 0);
        $quantity  = (int)($opts['quantity'] ?? 0);
$itemType  = 'seedling';
        $dateRecv  = trim((string)($opts['date_received'] ?? ''));
        $remarks   = trim((string)($opts['remarks'] ?? ''));
        $newLabel  = trim((string)($opts['batch_label'] ?? ''));

        if ($seedlingId <= 0 || $quantity <= 0) {
            throw new InvalidArgumentException("A seedling variety and a quantity greater than zero are required.");
        }
        if ($dateRecv === '') {
            $dateRecv = date('Y-m-d');
        }

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $varietyStmt = $pdo->prepare("SELECT seedling_name, available_stock FROM coconut_seedlings WHERE seedling_id = ? FOR UPDATE");
            $varietyStmt->execute([$seedlingId]);
            $variety = $varietyStmt->fetch(PDO::FETCH_ASSOC);
            if (!$variety) {
                throw new RuntimeException("The selected inventory item was not found.");
            }

            $batchLabel = '';
            if ($batchId > 0) {
                $batchStmt = $pdo->prepare("SELECT batch_label FROM inventory_batches WHERE inventory_batch_id = ? FOR UPDATE");
                $batchStmt->execute([$batchId]);
                $batchLabel = (string)($batchStmt->fetchColumn() ?: '');
                if ($batchLabel === '') {
                    throw new RuntimeException("The selected batch was not found.");
                }
            } else {
                $lastError = null;
                for ($attempt = 1; $attempt <= 5; $attempt++) {
                    $number = nextInventoryBatchNumber($pdo);
                    $label  = $newLabel !== '' ? $newLabel : ('Batch ' . $number);
                    try {
                        $ins = $pdo->prepare("INSERT INTO inventory_batches (batch_number, batch_label, date_received, remarks) VALUES (?, ?, ?, ?)");
                        $ins->execute([$number, $label, $dateRecv, $remarks !== '' ? $remarks : null]);
                        $batchId    = (int)$pdo->lastInsertId();
                        $batchLabel = $label;
                        break;
                    } catch (PDOException $e) {
                        if ($e->getCode() !== '23000') {
                            throw $e;
                        }
                        $lastError = $e;
                    }
                }
                if ($batchId <= 0) {
                    throw $lastError ?? new RuntimeException("Could not open a new inventory batch.");
                }
            }

            $lineStmt = $pdo->prepare("
                SELECT inventory_batch_item_id, total_quantity_received
                FROM inventory_batch_items
                WHERE inventory_batch_id = ? AND seedling_id = ? AND item_type = ?
                FOR UPDATE
            ");
            $lineStmt->execute([$batchId, $seedlingId, $itemType]);
            $line = $lineStmt->fetch(PDO::FETCH_ASSOC);

            if ($line) {
                $lineId = (int)$line['inventory_batch_item_id'];
                $newTotal = (int)$line['total_quantity_received'] + $quantity;
                $upd = $pdo->prepare("UPDATE inventory_batch_items SET total_quantity_received = ? WHERE inventory_batch_item_id = ?");
                $upd->execute([$newTotal, $lineId]);
            } else {
                $insLine = $pdo->prepare("INSERT INTO inventory_batch_items (inventory_batch_id, seedling_id, item_type, total_quantity_received) VALUES (?, ?, ?, ?)");
                $insLine->execute([$batchId, $seedlingId, $itemType, $quantity]);
                $lineId = (int)$pdo->lastInsertId();
            }

            $updStock = $pdo->prepare("UPDATE coconut_seedlings SET available_stock = available_stock + ? WHERE seedling_id = ?");
            $updStock->execute([$quantity, $seedlingId]);

            if ($ownsTransaction) {
                $pdo->commit();
            }

            return [
                'inventory_batch_id'      => $batchId,
                'inventory_batch_item_id' => $lineId,
                'batch_label'             => $batchLabel,
            ];
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

}

if (!function_exists('inventoryBatchDistributionOptions')) {

    function inventoryBatchDistributionOptions(PDO $pdo): array
    {
        try {
            $stmt = $pdo->query("
                SELECT ibi.inventory_batch_item_id,
                       ib.batch_label, ib.batch_number, ib.date_received,
                       ibi.seedling_id, ibi.item_type, ibi.total_quantity_received,
                       cs.seedling_name, cs.variety,
                       COALESCE(dist.given, 0) AS distributed
                FROM inventory_batch_items ibi
                JOIN inventory_batches ib ON ib.inventory_batch_id = ibi.inventory_batch_id
                LEFT JOIN coconut_seedlings cs ON cs.seedling_id = ibi.seedling_id
                LEFT JOIN (
                    SELECT inventory_batch_item_id, SUM(original_qty) AS given
                    FROM seedling_distribution
                    WHERE farmer_id IS NULL AND inventory_batch_item_id IS NOT NULL
                    GROUP BY inventory_batch_item_id
                ) dist ON dist.inventory_batch_item_id = ibi.inventory_batch_item_id
                WHERE ibi.total_quantity_received - COALESCE(dist.given, 0) > 0
                ORDER BY ib.batch_number DESC, ib.inventory_batch_id DESC, cs.seedling_name
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];
        }

        $options = [];
        foreach ($rows as $row) {
            $received   = (int)$row['total_quantity_received'];
            $distributed = (int)$row['distributed'];
            $receivedAt = (string)($row['date_received'] ?? '');
            $options[] = [
                'inventory_batch_item_id' => (int)$row['inventory_batch_item_id'],
                'batch_label'             => (string)$row['batch_label'],
                'batch_number'            => (int)$row['batch_number'],
                'date_received'           => $receivedAt === '' ? '' : substr($receivedAt, 0, 10),
                'seedling_id'             => (int)$row['seedling_id'],
                'seedling_name'           => (string)($row['seedling_name'] ?? ''),
                'variety'                 => (string)($row['variety'] ?? ''),
                'item_type'               => (string)($row['item_type'] ?? 'seedling'),
                'received'                => $received,
                'distributed'             => $distributed,
                'remaining'               => max(0, $received - $distributed),
            ];
        }

        return $options;
    }

}

if (!function_exists('inventoryBatchLineRemaining')) {

    function inventoryBatchLineRemaining(PDO $pdo, int $inventoryBatchItemId): int
    {
        $stmt = $pdo->prepare("
            SELECT ibi.total_quantity_received
                 - COALESCE((SELECT SUM(sd.original_qty)
                               FROM seedling_distribution sd
                              WHERE sd.inventory_batch_item_id = ibi.inventory_batch_item_id
                                AND sd.farmer_id IS NULL), 0) AS remaining
            FROM inventory_batch_items ibi
            WHERE ibi.inventory_batch_item_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$inventoryBatchItemId]);
        $remaining = $stmt->fetchColumn();

        return $remaining === false ? 0 : max(0, (int)$remaining);
    }

}

if (!function_exists('buildInventoryBatchTrace')) {

    function buildInventoryBatchTrace(PDO $pdo): array
    {
        $batches = [];
        $totals  = ['received' => 0, 'distributed' => 0, 'remaining' => 0,
                    'planted' => 0, 'alive' => 0, 'dead' => 0, 'survival_rate' => null];

        try {
            $lineStmt = $pdo->query("
                SELECT ibi.inventory_batch_item_id, ibi.inventory_batch_id, ibi.seedling_id,
                       ibi.item_type, ibi.total_quantity_received,
                       ib.batch_label, ib.batch_number, ib.date_received,
                       cs.seedling_name, cs.variety
                FROM inventory_batch_items ibi
                JOIN inventory_batches ib ON ib.inventory_batch_id = ibi.inventory_batch_id
                LEFT JOIN coconut_seedlings cs ON cs.seedling_id = ibi.seedling_id
                ORDER BY ib.batch_number DESC, ib.inventory_batch_id DESC,
                         COALESCE(cs.seedling_name, ''), ibi.inventory_batch_item_id
            ");
            $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $lines = [];
        }

        foreach ($lines as $line) {
            $itemId   = (int)$line['inventory_batch_item_id'];
            $received = (int)$line['total_quantity_received'];
            $receivedAt = (string)($line['date_received'] ?? '');

            $batches[$itemId] = [
                'inventory_batch_item_id' => $itemId,
                'inventory_batch_id'      => (int)$line['inventory_batch_id'],
                'batch_label'             => (string)$line['batch_label'],
                'batch_number'            => (int)$line['batch_number'],
                'date_received'           => $receivedAt === '' ? '' : substr($receivedAt, 0, 10),
                'seedling_id'             => (int)$line['seedling_id'],
                'seedling_name'           => (string)($line['seedling_name'] ?? ''),
                'variety'                 => (string)($line['variety'] ?? ''),
                'item_type'               => (string)($line['item_type'] ?? 'seedling'),
                'received'                => $received,
                'distributed'             => 0,
                'remaining'               => $received,
                'planted'                 => 0,
                'alive'                   => 0,
                'dead'                    => 0,
                'survival_rate'           => null,
                'with_technicians'        => 0,
                'technicians'             => [],
            ];
        }

        try {
            $distStmt = $pdo->query("
                SELECT sd.inventory_batch_item_id, sd.technician_id, t.full_name,
                       COALESCE(SUM(sd.original_qty), 0) AS quantity,
                       MIN(sd.date_received) AS first_date,
                       MAX(sd.date_received) AS last_date
                FROM seedling_distribution sd
                JOIN technicians t ON t.technician_id = sd.technician_id
                WHERE sd.farmer_id IS NULL
                  AND sd.inventory_batch_item_id IS NOT NULL
                GROUP BY sd.inventory_batch_item_id, sd.technician_id, t.full_name
                ORDER BY t.full_name
            ");
            $distRows = $distStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $distRows = [];
        }

        foreach ($distRows as $row) {
            $itemId = (int)$row['inventory_batch_item_id'];
            if (!isset($batches[$itemId])) {
                continue;
            }
            $techId = (int)$row['technician_id'];
            $amount = (int)$row['quantity'];
            if ($amount === 0) {
                continue;
            }

            $batches[$itemId]['distributed'] += $amount;
            $batches[$itemId]['with_technicians'] += $amount;

            if (!isset($batches[$itemId]['technicians'][$techId])) {
                $batches[$itemId]['technicians'][$techId] = [
                    'technician_id' => $techId,
                    'name'          => (string)$row['full_name'],
                    'quantity'      => 0,
                    'planted'       => 0,
                    'alive'         => 0,
                    'dead'          => 0,
                    'survival_rate' => null,
                    'visits'        => 0,
                    'with_tech'     => 0,
                    'date_first'    => '',
                    'date_last'     => '',
                    'locations'     => [],
                ];
            }
            $batches[$itemId]['technicians'][$techId]['quantity'] += $amount;
            $firstDate = substr((string)($row['first_date'] ?? ''), 0, 10);
            $lastDate  = substr((string)($row['last_date']  ?? ''), 0, 10);
            $tRef = &$batches[$itemId]['technicians'][$techId];
            if ($firstDate !== '' && ($tRef['date_first'] === '' || $firstDate < $tRef['date_first'])) {
                $tRef['date_first'] = $firstDate;
            }
            if ($lastDate !== '' && ($tRef['date_last'] === '' || $lastDate > $tRef['date_last'])) {
                $tRef['date_last'] = $lastDate;
            }
            unset($tRef);
        }

        try {
            $plantedStmt = $pdo->query("
                SELECT fa.inventory_batch_item_id, fa.allocation_id, fa.technician_id,
                       fa.quantity_given, fa.date_distributed,
                       NULLIF(TRIM(f.province),     '') AS province,
                       NULLIF(TRIM(f.municipality), '') AS municipality,
                       NULLIF(TRIM(f.barangay),     '') AS barangay,
                       mr.record_id,
                       COALESCE(mr.surviving_seedlings, 0) AS alive,
                       COALESCE(mr.dead_seedlings, 0)      AS dead,
                       (SELECT COUNT(*) FROM monitoring_records m3
                         WHERE m3.allocation_id = fa.allocation_id) AS visits
                FROM farmer_allocations fa
                LEFT JOIN farmers f ON f.farmer_id = fa.farmer_id
                LEFT JOIN monitoring_records mr ON mr.record_id = (
                    SELECT m2.record_id
                    FROM monitoring_records m2
                    WHERE m2.allocation_id = fa.allocation_id
                    ORDER BY (m2.visit_date IS NULL), m2.visit_date DESC, m2.record_id DESC
                    LIMIT 1
                )
                WHERE fa.item_type = 'seedling'
                  AND fa.inventory_batch_item_id IS NOT NULL
                ORDER BY fa.technician_id, province, municipality, barangay, fa.allocation_id
            ");
            $plantedRows = $plantedStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $plantedRows = [];
        }

        foreach ($plantedRows as $row) {
            $itemId = (int)$row['inventory_batch_item_id'];
            if (!isset($batches[$itemId]['technicians'][(int)$row['technician_id']])) {
                continue;
            }

            $techId   = (int)$row['technician_id'];
            $quantity = (int)$row['quantity_given'];
            $monitored = ($row['record_id'] !== null);
            $alive    = $monitored ? (int)$row['alive'] : 0;
            $dead     = $monitored ? (int)$row['dead']  : 0;
            $visits   = (int)$row['visits'];

            $province     = (string)($row['province']     ?? '');
            $municipality = (string)($row['municipality'] ?? '');
            $barangay     = (string)($row['barangay']     ?? '');

            $locKey = ($province !== '' ? $province : 'Not Specified')
                    . "\0" . ($municipality !== '' ? $municipality : 'Not Specified')
                    . "\0" . ($barangay !== '' ? $barangay : 'Not Specified');

            $tech = &$batches[$itemId]['technicians'][$techId];
            if (!isset($tech['locations'][$locKey])) {
                $tech['locations'][$locKey] = [
                    'province'      => $province !== '' ? $province : 'Not Specified',
                    'municipality'  => $municipality !== '' ? $municipality : 'Not Specified',
                    'barangay'      => $barangay !== '' ? $barangay : 'Not Specified',
                    'planted'       => 0,
                    'alive'         => 0,
                    'dead'          => 0,
                    'monitored'     => 0,
                    'survival_rate' => null,
                    'visits'        => 0,
                    'date_first'    => '',
                    'date_last'     => '',
                ];
            }

            $loc  = &$tech['locations'][$locKey];
            $givenOn = substr((string)($row['date_distributed'] ?? ''), 0, 10);
            if ($givenOn !== '') {
                if ($loc['date_first'] === '' || $givenOn < $loc['date_first']) {
                    $loc['date_first'] = $givenOn;
                }
                if ($loc['date_last'] === '' || $givenOn > $loc['date_last']) {
                    $loc['date_last'] = $givenOn;
                }
            }
            $loc['planted'] += $quantity;
            $loc['alive']   += $alive;
            $loc['dead']    += $dead;
            $loc['visits']  += $visits;
            if ($monitored) {
                $loc['monitored']++;
            }

            $tech['planted'] += $quantity;
            $tech['alive']   += $alive;
            $tech['dead']    += $dead;
            $tech['visits']  += $visits;

            unset($loc, $tech);
        }

        foreach ($batches as $itemId => &$batch) {
            $batch['distributed'] = min($batch['distributed'], $batch['received']);
            $batch['with_technicians'] = $batch['distributed'];
            $batch['remaining']   = max(0, $batch['received'] - $batch['distributed']);

            foreach ($batch['technicians'] as $techId => &$tech) {
                $tech['planted'] = min($tech['planted'], $tech['quantity']);
                $tech['with_tech'] = max(0, $tech['quantity'] - $tech['planted']);
                $standing = $tech['alive'] + $tech['dead'];
                $tech['survival_rate'] = $standing > 0
                    ? round(($tech['alive'] / $standing) * 100, 1)
                    : null;

                foreach ($tech['locations'] as $locKey => $loc) {
                    $locStanding = $loc['alive'] + $loc['dead'];
                    $tech['locations'][$locKey]['survival_rate'] = $locStanding > 0
                        ? round(($loc['alive'] / $locStanding) * 100, 1)
                        : null;
                }

                $batch['planted'] += $tech['planted'];
                $batch['alive']   += $tech['alive'];
                $batch['dead']    += $tech['dead'];
            }
            unset($tech);

            $batchStanding = $batch['alive'] + $batch['dead'];
            $batch['survival_rate'] = $batchStanding > 0
                ? round(($batch['alive'] / $batchStanding) * 100, 1)
                : null;

            $totals['received']    += $batch['received'];
            $totals['distributed'] += $batch['distributed'];
            $totals['remaining']   += $batch['remaining'];
            $totals['planted']     += $batch['planted'];
            $totals['alive']       += $batch['alive'];
            $totals['dead']        += $batch['dead'];
        }
        unset($batch);

        $totalStanding = $totals['alive'] + $totals['dead'];
        $totals['survival_rate'] = $totalStanding > 0
            ? round(($totals['alive'] / $totalStanding) * 100, 1)
            : null;

        $legacy = [];
        try {
            $legacyStmt = $pdo->query("
                SELECT sd.seedling_id, cs.seedling_name, cs.variety,
                       COALESCE(SUM(sd.original_qty), 0) AS distributed
                FROM seedling_distribution sd
                LEFT JOIN coconut_seedlings cs ON cs.seedling_id = sd.seedling_id
                WHERE sd.farmer_id IS NULL AND sd.inventory_batch_item_id IS NULL
                GROUP BY sd.seedling_id, cs.seedling_name, cs.variety
                ORDER BY cs.seedling_name
            ");
            foreach ($legacyStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $quantity = (int)$row['distributed'];
                if ($quantity === 0) {
                    continue;
                }
                $legacy[] = [
                    'seedling_id'   => (int)$row['seedling_id'],
                    'seedling_name' => (string)($row['seedling_name'] ?? 'Unknown'),
                    'variety'       => (string)($row['variety'] ?? ''),
                    'distributed'   => $quantity,
                ];
            }
        } catch (PDOException $e) {
            $legacy = [];
        }

        $batchList = [];
        foreach ($batches as $batch) {
            $technicians = array_values($batch['technicians']);
            usort($technicians, static function (array $a, array $b): int {
                return strcasecmp($a['name'], $b['name']);
            });
            foreach ($technicians as &$tech) {
                $locations = array_values($tech['locations']);
                usort($locations, static function (array $a, array $b): int {
                    if ($a['planted'] !== $b['planted']) {
                        return $b['planted'] <=> $a['planted'];
                    }
                    $place = strcmp($a['province'], $b['province']);
                    if ($place !== 0) {
                        return $place;
                    }
                    $place = strcmp($a['municipality'], $b['municipality']);
                    return $place !== 0 ? $place : strcmp($a['barangay'], $b['barangay']);
                });
                $tech['locations'] = $locations;
            }
            unset($tech);
            $batch['technicians'] = $technicians;
            $batchList[] = $batch;
        }

        usort($batchList, static function (array $a, array $b): int {
            if ($a['batch_number'] !== $b['batch_number']) {
                return $b['batch_number'] <=> $a['batch_number'];
            }
            if ($a['inventory_batch_id'] !== $b['inventory_batch_id']) {
                return $b['inventory_batch_id'] <=> $a['inventory_batch_id'];
            }
            return strcasecmp($a['seedling_name'], $b['seedling_name']);
        });

        return [
            'batches' => $batchList,
            'legacy'  => $legacy,
            'totals'  => $totals,
        ];
    }

}
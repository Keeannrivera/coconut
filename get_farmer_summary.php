<?php
session_start();
ob_start();
header('Content-Type: application/json; charset=utf-8');
require_once '../database/db_connect.php';

const DIST_LINK_COL = 'distribution_id'; // column in farmer_allocations AND seedling_distribution

function out(array $data, int $code = 200): void {
    ob_end_clean();
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

if (!isset($_SESSION['technician_id'])) out(['error' => 'Not authenticated'], 401);
$techId   = (int)$_SESSION['technician_id'];
$farmerId = (int)($_GET['farmer_id'] ?? $_POST['farmer_id'] ?? 0);
$debug    = isset($_GET['debug']);
if ($farmerId <= 0) {
    out(['error' => 'Invalid beneficiary',
         'hint'  => 'Add ?farmer_id=<ID> to the URL, e.g. get_farmer_summary.php?farmer_id=12'], 400);
}

function hasColumn(PDO $pdo, string $table, string $col): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $s->execute([$table, $col]);
    return (int)$s->fetchColumn() > 0;
}

try {
    $s = $pdo->prepare("SELECT f0.farmer_id, f0.first_name, f0.last_name, f0.barangay, f0.municipality, f0.province, f0.latitude, f0.longitude
                        FROM farmers f0 WHERE f0.farmer_id = ?
                          AND (f0.technician_id = ?
                               OR EXISTS (SELECT 1 FROM farmer_allocations fa0
                                          WHERE fa0.farmer_id = f0.farmer_id AND fa0.technician_id = ?))");
    $s->execute([$farmerId, $techId, $techId]);
    $f = $s->fetch(PDO::FETCH_ASSOC);
    if (!$f) out(['error' => 'Beneficiary not found'], 404);

    $farmer = [
        'name'         => trim($f['first_name'] . ' ' . $f['last_name']),
        'municipality' => $f['municipality'],
        'barangay'     => $f['barangay'],
        'province'     => $f['province'],
        'latitude'     => $f['latitude'],
        'longitude'    => $f['longitude'],
    ];

    $linkable = hasColumn($pdo, 'farmer_allocations', DIST_LINK_COL)
             && hasColumn($pdo, 'seedling_distribution', DIST_LINK_COL);
    $L = DIST_LINK_COL;

    $linkSel = $linkable ? "fa.$L AS link_id," : "NULL AS link_id,";
    $s = $pdo->prepare("
        SELECT fa.allocation_id, fa.batch_id, $linkSel fa.item_type, fa.quantity_given, fa.date_distributed,
               cs.seedling_name, cs.variety, fb.batch_label
        FROM farmer_allocations fa
        JOIN coconut_seedlings cs ON cs.seedling_id = fa.seedling_id
        LEFT JOIN farmer_batches fb ON fb.batch_id = fa.batch_id
        WHERE fa.farmer_id = ? AND fa.technician_id = ?
        ORDER BY fa.batch_id ASC, fa.date_distributed ASC, fa.allocation_id ASC
    ");
    $s->execute([$farmerId, $techId]);
    $allocs = $s->fetchAll(PDO::FETCH_ASSOC);

    $cols = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'monitoring_records'");
    $cols->execute();
    $have = array_map('strtolower', $cols->fetchAll(PDO::FETCH_COLUMN));
    $pick = function (array $cands) use ($have) {
        foreach ($cands as $c) if (in_array($c, $have, true)) return $c;
        return null;
    };

    $cDate  = $pick(['monitoring_date','date_monitored','monitored_at','monitor_date','visit_date','date_visited','date_of_monitoring','inspection_date','date','created_at']);
    $cBatch = $pick(['batch_id']);
    $cSurv  = $pick(['surviving','survived','alive','surviving_count','surviving_seedlings']);
    $cDied  = $pick(['died','dead','dead_count','died_count','dead_seedlings']);
    $cGood  = $pick(['good','good_condition','good_count']);
    $cRisk  = $pick(['at_risk','atrisk','at_risk_count']);
    $cCrit  = $pick(['critical','critical_count']);
    $cLeaf  = $pick(['leaf_color','leaf_colour']);
    $cPest  = $pick(['pest','pests','pests_detected']);

    if (!$cDate) {
        out(['error' => 'No date column found in monitoring_records',
             'detail' => 'Columns: ' . implode(', ', $have)], 500);
    }

    $sel = fn($c, $alias) => $c ? "m.`$c` AS $alias" : "NULL AS $alias";
    $batchSel  = $sel($cBatch, 'batch_id');
    $batchCond = $cBatch ? "x.`$cBatch` <=> m.`$cBatch`" : "1=1";
    $batchCond2 = $cBatch ? "y.`$cBatch` <=> m.`$cBatch`" : "1=1";

    $s = $pdo->prepare("
        SELECT $batchSel, m.`$cDate` AS monitoring_date,
               {$sel($cSurv,'surviving')}, {$sel($cDied,'died')}, {$sel($cGood,'good')},
               {$sel($cRisk,'at_risk')}, {$sel($cCrit,'critical')},
               {$sel($cLeaf,'leaf_color')}, {$sel($cPest,'pest')},
               (SELECT COUNT(*) FROM monitoring_records x
                 WHERE x.farmer_id = m.farmer_id AND x.technician_id = m.technician_id
                   AND $batchCond) AS visits
        FROM monitoring_records m
        WHERE m.farmer_id = ? AND m.technician_id = ?
          AND m.`$cDate` = (SELECT MAX(y.`$cDate`) FROM monitoring_records y
                             WHERE y.farmer_id = m.farmer_id AND y.technician_id = m.technician_id
                               AND $batchCond2)
    ");
    $s->execute([$farmerId, $techId]);
    $monByBatch = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $monByBatch[$cBatch ? (string)$m['batch_id'] : ''] = $m;
    }

    $wide = [];
    $hasTypeCol = hasColumn($pdo, 'farmer_allocations', 'item_type');
    $typeCond   = $hasTypeCol ? "AND item_type = 'seedling'" : "";
    if ($linkable) {
        $ids = array_values(array_unique(array_filter(array_column($allocs, 'link_id'))));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));

            $s = $pdo->prepare("SELECT $L AS id, COALESCE(SUM(seedling_qty),0) AS remaining
                                FROM seedling_distribution
                                WHERE technician_id = ? AND $L IN ($ph) GROUP BY $L");
            $s->execute(array_merge([$techId], $ids));
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $wide[$r['id']] = ['remaining' => (int)$r['remaining'], 'given' => 0];
            }

            $s = $pdo->prepare("SELECT $L AS id, COALESCE(SUM(quantity_given),0) AS given
                                FROM farmer_allocations
                                WHERE technician_id = ? $typeCond AND $L IN ($ph) GROUP BY $L");
            $s->execute(array_merge([$techId], $ids));
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!isset($wide[$r['id']])) $wide[$r['id']] = ['remaining' => 0, 'given' => 0];
                $wide[$r['id']]['given'] = (int)$r['given'];
            }
            foreach ($wide as &$w) {
                $w['not_yet'] = max(0, $w['remaining']);
                $w['total']   = $w['remaining'] + $w['given'];
            }
            unset($w);
        }
    }
    $grouped = [];
    $labelNo = 0;
    foreach ($allocs as $a) {
        $k = (string)($a['batch_id'] ?? 'none');
        if (!isset($grouped[$k])) {
            $grouped[$k] = ['batch_id' => $a['batch_id'], 'batch_label' => $a['batch_label'] ?: 'Batch ' . (++$labelNo),
                            'received' => 0, 'link_ids' => [], 'rows' => []];
        }
        $qty = (int)$a['quantity_given'];
        $grouped[$k]['received'] += $qty;
        if ($a['link_id']) $grouped[$k]['link_ids'][$a['link_id']] = true;
        $grouped[$k]['rows'][] = [
            'variety'          => $a['variety'],
            'seedling_name'    => $a['seedling_name'],
            'item_type'        => $a['item_type'] === 'seednut' ? 'Seednut' : 'Seedling',
            'received'         => $qty,
            'planted'          => null,
            'remaining'        => null,
            'date_distributed' => $a['date_distributed'] ? date('M d, Y', strtotime($a['date_distributed'])) : null,
        ];
    }

    $rate = fn($alive, $dead) => ($alive + $dead) > 0 ? round($alive / ($alive + $dead) * 100, 1) : null;

    $batches = [];
    $tot = ['received' => 0, 'planted' => 0, 'alive' => 0, 'dead' => 0, 'has_planted' => false];
    $sumWide = ['total' => 0, 'given' => 0, 'not_yet' => 0];
    $seenLinks = [];

    foreach ($grouped as $k => $g) {
        $m = $monByBatch[(string)$g['batch_id']]
            ?? ((!$cBatch || count($grouped) === 1) ? ($monByBatch[''] ?? null) : null);
        $alive = $m ? (int)$m['surviving'] : null;
        $dead  = $m ? (int)$m['died'] : null;

        $bw = ['total' => 0, 'given' => 0, 'not_yet' => 0];
        $hasLink = false;
        foreach (array_keys($g['link_ids']) as $lid) {
            if (!isset($wide[$lid])) continue;
            $hasLink = true;
            $bw['total']   += $wide[$lid]['total'];
            $bw['given']   += $wide[$lid]['given'];
            $bw['not_yet'] += $wide[$lid]['not_yet'];
            if (!isset($seenLinks[$lid])) {
                $seenLinks[$lid] = true;
                $sumWide['total']   += $wide[$lid]['total'];
                $sumWide['given']   += $wide[$lid]['given'];
                $sumWide['not_yet'] += $wide[$lid]['not_yet'];
            }
        }

        $b = [
            'batch_label'            => $g['batch_label'],
            'received'               => $g['received'],
            'planted'                => $m ? $alive + $dead : null,
            'alive'                  => $alive,
            'dead'                   => $dead,
            'survival_rate'          => $m ? $rate($alive, $dead) : null,
            'has_batch_link'         => $hasLink,
            'total_in_batch'         => $hasLink ? $bw['total'] : null,
            'distributed_to_farmers' => $hasLink ? $bw['given'] : null,
            'not_yet_distributed'    => $hasLink ? $bw['not_yet'] : null,
            'last_visit'             => $m ? date('M d, Y', strtotime($m['monitoring_date'])) : null,
            'visits'                 => $m ? (int)$m['visits'] : null,
            'rows'                   => $g['rows'],
        ];
        $batches[] = $b;

        $tot['received'] += $g['received'];
        if ($m) { $tot['planted'] += $alive + $dead; $tot['alive'] += $alive; $tot['dead'] += $dead; $tot['has_planted'] = true; }
    }

    $totals = [
        'has_batch_link'         => !empty($seenLinks),
        'farm_batch_count'       => count($batches),
        'total_in_batch'         => $seenLinks ? $sumWide['total'] : null,
        'distributed_to_farmers' => $seenLinks ? $sumWide['given'] : null,
        'not_yet_distributed'    => $seenLinks ? $sumWide['not_yet'] : null,
        'received'               => $tot['received'],
        'planted'                => $tot['has_planted'] ? $tot['planted'] : null,
        'alive'                  => $tot['has_planted'] ? $tot['alive'] : null,
        'dead'                   => $tot['has_planted'] ? $tot['dead'] : null,
        'survival_rate'          => $tot['has_planted'] ? $rate($tot['alive'], $tot['dead']) : null,
    ];

    // ---- Latest monitoring overall ----
    $monitoring = null;
    if ($monByBatch) {
        usort($monByBatch, fn($a, $b) => strcmp($b['monitoring_date'], $a['monitoring_date']));
        $m = $monByBatch[0];
        $monitoring = [
            'survival_rate' => $rate((int)$m['surviving'], (int)$m['died']) !== null
                                ? $rate((int)$m['surviving'], (int)$m['died']) . '%' : null,
            'surviving'     => (int)$m['surviving'],
            'died'          => (int)$m['died'],
            'good'          => (int)$m['good'],
            'at_risk'       => (int)$m['at_risk'],
            'critical'      => (int)$m['critical'],
            'leaf_color'    => $m['leaf_color'] ?: null,
            'pests'         => $m['pest'] ?: null,
            'latest_date'   => date('M d, Y', strtotime($m['monitoring_date'])),
        ];
    }

    $sdc = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'seedling_distribution'");
    $sdc->execute();
    $sdHave = array_map('strtolower', $sdc->fetchAll(PDO::FETCH_COLUMN));
    $sdPick = function (array $cands) use ($sdHave) {
        foreach ($cands as $c) if (in_array($c, $sdHave, true)) return $c;
        return null;
    };
    $sdId    = $sdPick(['distribution_id', 'id']);
    $sdLabel = $sdPick(['batch_label', 'batch_name', 'batch_no', 'batch_number', 'batch']);
    $sdDate  = $sdPick(['date_received', 'date_distributed', 'distribution_date', 'received_at', 'created_at', 'date']);

    $selLabel = $sdLabel ? "sd.`$sdLabel` AS batch_label" : "NULL AS batch_label";
    $selDate  = $sdDate  ? "sd.`$sdDate` AS batch_date"   : "NULL AS batch_date";
    $selLink  = $linkable ? "sd.`$L` AS link_id" : "NULL AS link_id";
    $order    = $sdDate ? "sd.`$sdDate` ASC" : ($sdId ? "sd.`$sdId` ASC" : "sd.seedling_id ASC");

    $s = $pdo->prepare("
        SELECT sd.seedling_id, COALESCE(sd.seedling_qty,0) AS seedling_qty,
               $selLabel, $selDate, $selLink, cs.seedling_name, cs.variety
        FROM seedling_distribution sd
        JOIN coconut_seedlings cs ON cs.seedling_id = sd.seedling_id
        WHERE sd.technician_id = ?
        ORDER BY $order
    ");
    $s->execute([$techId]);
    $stockRows = $s->fetchAll(PDO::FETCH_ASSOC);

    $hasType  = hasColumn($pdo, 'farmer_allocations', 'item_type');
    $selLinkA = $linkable ? "fa.`$L` AS link_id" : "NULL AS link_id";
    $s = $pdo->prepare("
        SELECT fa.seedling_id, $selLinkA, f.farmer_id, f.first_name, f.last_name, f.barangay,
               SUM(fa.quantity_given) AS qty
        FROM farmer_allocations fa
        JOIN farmers f ON f.farmer_id = fa.farmer_id
        WHERE fa.technician_id = ? " . ($hasType ? "AND fa.item_type = 'seedling' " : "") . "
        GROUP BY fa.seedling_id, link_id, f.farmer_id, f.first_name, f.last_name, f.barangay
        HAVING qty > 0
        ORDER BY f.last_name ASC, f.first_name ASC
    ");
    $s->execute([$techId]);
    $alloc = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = ($linkable && $r['link_id'] !== null) ? (string)$r['link_id'] : '';
        $alloc[$r['seedling_id']][$k][] = [
            'farmer_id' => (int)$r['farmer_id'],
            'name'      => trim($r['first_name'] . ' ' . $r['last_name']),
            'barangay'  => $r['barangay'],
            'qty'       => (int)$r['qty'],
        ];
    }

    $groups = [];
    $usedFallback = [];
    foreach ($stockRows as $r) {
        $left = (int)$r['seedling_qty'];
        $sid  = $r['seedling_id'];

        if ($linkable) {
            $farmersList = $alloc[$sid][(string)$r['link_id']] ?? [];
        } else {
            $farmersList = isset($usedFallback[$sid]) ? [] : ($alloc[$sid][''] ?? []);
            $usedFallback[$sid] = true;
        }
        $given = array_sum(array_column($farmersList, 'qty'));
        if ($left <= 0 && $given <= 0) continue;

        if ($sdLabel && $r['batch_label'] !== null && $r['batch_label'] !== '') {
            $key = 'L:' . $r['batch_label'];
        } elseif ($sdDate && $r['batch_date']) {
            $key = 'D:' . date('Y-m-d', strtotime($r['batch_date']));
        } else {
            $key = 'ALL';
        }
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'given_label'   => ($sdLabel && $r['batch_label']) ? (string)$r['batch_label'] : null,
                'date_received' => $r['batch_date'] ? date('M d, Y', strtotime($r['batch_date'])) : null,
                'left' => 0, 'given' => 0, 'items' => [], 'farmers' => [],
            ];
        }
        $groups[$key]['left']  += $left;
        $groups[$key]['given'] += $given;
        foreach ($farmersList as $fl) {
            $fid = $fl['farmer_id'];
            if (!isset($groups[$key]['farmers'][$fid])) $groups[$key]['farmers'][$fid] = $fl;
            else $groups[$key]['farmers'][$fid]['qty'] += $fl['qty'];
        }
        $groups[$key]['items'][] = [
            'variety'       => $r['variety'],
            'seedling_name' => $r['seedling_name'],
            'received'      => $left + $given,
            'distributed'   => $given,
            'left'          => $left,
            'farmers'       => $farmersList,
        ];
    }

    $stock = ['received' => 0, 'distributed' => 0, 'total' => 0, 'by_batch' => []];
    $n = 0;
    foreach ($groups as $g) {
        $n++;
        $stock['total']       += $g['left'];
        $stock['distributed'] += $g['given'];
        $stock['by_batch'][] = [
            'batch_label'   => $g['given_label'] ?: 'Batch ' . $n,
            'date_received' => $g['date_received'],
            'received'      => $g['left'] + $g['given'],
            'distributed'   => $g['given'],
            'left'          => $g['left'],
            'farmers'       => array_values($g['farmers']),
            'items'         => $g['items'],
        ];
    }
    $stock['received'] = $stock['total'] + $stock['distributed'];

    out(['farmer' => $farmer, 'batches' => $batches, 'totals' => $totals, 'monitoring' => $monitoring, 'technician_stock' => $stock]);

} catch (PDOException $e) {
    error_log('get_farmer_summary: ' . $e->getMessage());
    out($debug ? ['error' => 'Database error', 'detail' => $e->getMessage()]
               : ['error' => 'Database error'], 500);
}
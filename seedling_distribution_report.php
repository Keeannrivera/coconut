<?php
ob_start();
session_start();
require_once './database/db_connect.php';

$isPartial = isset($_GET['partial']) && $_GET['partial'] === '1';

if (!isset($_SESSION['admin_id'])) {
    if ($isPartial) {
        ob_end_clean();
        http_response_code(401);
        exit;
    }
    header("Location: login.php");
    exit;
}

$categoryLabels = [
    'Hybrid' => 'PCA Coconut Hybrids',
    'Dwarf'  => 'Open Pollinated Coconut Varieties (Dwarf)',
    'Tall'   => 'Open Pollinated Coconut Varieties (Tall)',
];
$variety = $_GET['variety'] ?? 'Hybrid';
if (!isset($categoryLabels[$variety])) {
    $variety = 'Hybrid';
}
$columnOverrides = [
    'alloc_farmer_fk' => null,  
    'farmer_pk'       => null,  
    'alloc_seedling_id'   => null,
    'alloc_seedling_name' => null,
    'quantity'        => null,
    'date'            => null,
    'province'        => null,
    'municipality'    => null,
    'barangay'        => null,
];

function pcaTableColumns(PDO $pdo, $table)
{
    $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$table]);
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $col) {
        $map[strtolower($col)] = $col;
    }
    return $map;
}

function pcaPick(array $cols, array $candidates, $override = null)
{
    if ($override !== null && $override !== '') {
        return isset($cols[strtolower($override)]) ? $cols[strtolower($override)] : null;
    }
    foreach ($candidates as $c) {
        if (isset($cols[$c])) {
            return $cols[$c];
        }
    }
    return null;
}

function pcaQ($identifier)
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

// Look for a column on farmer_allocations first (a per-distribution value), then farmers.
function pcaLocate(array $allocCols, array $farmerCols, array $candidates, $override = null)
{
    $a = pcaPick($allocCols, $candidates, $override);
    if ($a !== null) {
        return 'a.' . pcaQ($a);
    }
    $f = pcaPick($farmerCols, $candidates, $override);
    if ($f !== null) {
        return 'f.' . pcaQ($f);
    }
    return null;
}

function h($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/* ------------------------------------------------------------------------
 * Load the distribution rows for the selected variety
 * ---------------------------------------------------------------------- */
$problems = [];
$rows = [];

try {
    $allocCols  = pcaTableColumns($pdo, 'farmer_allocations');
    $farmerCols = pcaTableColumns($pdo, 'farmers');
    $seedCols   = pcaTableColumns($pdo, 'coconut_seedlings');

    if (!$allocCols)  { $problems[] = "Table `farmer_allocations` was not found."; }
    if (!$farmerCols) { $problems[] = "Table `farmers` was not found."; }

    if (!$problems) {
        $aFarmerFk = pcaPick($allocCols, ['farmer_id', 'beneficiary_id'], $columnOverrides['alloc_farmer_fk']);
        $fPk       = pcaPick($farmerCols, ['farmer_id', 'beneficiary_id', 'id'], $columnOverrides['farmer_pk']);
        $aSeedId   = pcaPick($allocCols, ['seedling_id'], $columnOverrides['alloc_seedling_id']);
        $aSeedName = pcaPick($allocCols, ['seedling_name', 'variety_name'], $columnOverrides['alloc_seedling_name']);
        $aQty      = pcaPick($allocCols, ['quantity_given', 'quantity', 'quantity_allocated', 'quantity_distributed', 'qty', 'seedlings_received', 'number_of_seedlings', 'no_of_seedlings'], $columnOverrides['quantity']);
        $aDate     = pcaPick($allocCols, ['date_distributed', 'date_allocated', 'date_received', 'allocation_date', 'created_at'], $columnOverrides['date']);
        $aPk       = pcaPick($allocCols, ['allocation_id', 'id']);
        // farmer_allocations also holds seednut rows; this report is seedlings only
        // (seednuts are excluded across the admin side).
        $aItemType = pcaPick($allocCols, ['item_type']);

        // Alive / Dead come from the technician's monitoring records, matched to the
        // allocation. Same rule as seedling_information.php: the latest monitoring
        // record of each allocation counts; unmonitored seedlings are in neither.
        $monCols  = pcaTableColumns($pdo, 'monitoring_records');
        $mPk      = pcaPick($monCols, ['record_id', 'id']);
        $mAllocFk = pcaPick($monCols, ['allocation_id']);
        $mAlive   = pcaPick($monCols, ['surviving_seedlings', 'alive_seedlings']);
        $mDead    = pcaPick($monCols, ['dead_seedlings']);

        $province     = pcaLocate($allocCols, $farmerCols, ['province', 'province_name'], $columnOverrides['province']);
        $municipality = pcaLocate($allocCols, $farmerCols, ['municipality', 'municipality_name', 'city_municipality', 'city'], $columnOverrides['municipality']);
        $barangay     = pcaLocate($allocCols, $farmerCols, ['barangay', 'barangay_name', 'brgy'], $columnOverrides['barangay']);

        // Beneficiary name, one column each: last / first / middle (+ suffix).
        $nameCol = function ($col) use ($farmerCols) {
            return isset($farmerCols[$col])
                ? "COALESCE(NULLIF(TRIM(f." . pcaQ($farmerCols[$col]) . "), ''), '')"
                : "''";
        };
        $lastExpr   = $nameCol('last_name');
        $firstExpr  = $nameCol('first_name');
        $middleExpr = $nameCol('middle_name');
        $suffixExpr = $nameCol('suffix');
        $nameFound  = isset($farmerCols['last_name']) || isset($farmerCols['first_name']);
        if (!$nameFound) {
            // No split name fields: fall back to a single full-name column (shown under Last Name).
            foreach (['full_name', 'farmer_name', 'name'] as $c) {
                if (isset($farmerCols[$c])) {
                    $lastExpr  = "COALESCE(NULLIF(TRIM(f." . pcaQ($farmerCols[$c]) . "), ''), '')";
                    $nameFound = true;
                    break;
                }
            }
        }

        if (!$aFarmerFk || !$fPk)   { $problems[] = "Could not link farmer_allocations to farmers (looked for farmer_id / beneficiary_id)."; }
        if (!$aSeedId && !$aSeedName) { $problems[] = "farmer_allocations has no seedling_id or seedling_name column to link to coconut_seedlings."; }
        if (!$aQty)                 { $problems[] = "Could not find the quantity column on farmer_allocations."; }
        if (!$nameFound)            { $problems[] = "Could not find name columns (last_name / first_name / middle_name) on farmers."; }
        if (!$province)             { $problems[] = "Could not find a province column."; }
        if (!$municipality)         { $problems[] = "Could not find a municipality column."; }
        if (!$barangay)             { $problems[] = "Could not find a barangay column."; }
        if (!$aPk)                  { $problems[] = "Could not find the allocation id column on farmer_allocations."; }
        if (!$mPk || !$mAllocFk || !$mAlive || !$mDead) {
            $problems[] = "Could not find allocation_id / surviving_seedlings / dead_seedlings on monitoring_records.";
        }
    }

    if (!$problems) {
        $join = $aSeedId
            ? 'a.' . pcaQ($aSeedId) . ' = cs.`seedling_id`'
            : 'a.' . pcaQ($aSeedName) . ' = cs.`seedling_name`';

        $clean = function ($expr) {
            return "COALESCE(NULLIF(TRIM($expr), ''), 'Unspecified')";
        };

        // Latest monitoring record per allocation: most recent visit, then upload, then id.
        $latestOrder = '';
        foreach (['visit_date', 'uploaded_at'] as $c) {
            if (isset($monCols[$c])) { $latestOrder .= 'm2.' . pcaQ($monCols[$c]) . ' DESC, '; }
        }

        $sql = "SELECT "
            . ($aPk ? 'a.' . pcaQ($aPk) : 'NULL') . " AS alloc_id, "
            . 'a.' . pcaQ($aFarmerFk) . " AS farmer_id, "
            . $lastExpr . " AS last_name, "
            . $firstExpr . " AS first_name, "
            . $middleExpr . " AS middle_name, "
            . $suffixExpr . " AS suffix, "
            . "cs.`seedling_name` AS seedling_name, "
            . $clean($province) . " AS province, "
            . $clean($municipality) . " AS municipality, "
            . $clean($barangay) . " AS barangay, "
            . 'a.' . pcaQ($aQty) . " AS qty, "
            . ($aDate ? 'a.' . pcaQ($aDate) : 'NULL') . " AS date_distributed, "
            . "(m." . pcaQ($mPk) . " IS NOT NULL) AS monitored, "
            . "COALESCE(m." . pcaQ($mAlive) . ", 0) AS alive, "
            . "COALESCE(m." . pcaQ($mDead) . ", 0) AS dead "
            . "FROM `farmer_allocations` a "
            . "JOIN `coconut_seedlings` cs ON $join "
            . "LEFT JOIN `farmers` f ON f." . pcaQ($fPk) . " = a." . pcaQ($aFarmerFk) . " "
            . "LEFT JOIN `monitoring_records` m ON m." . pcaQ($mPk) . " = ("
            .     "SELECT m2." . pcaQ($mPk) . " FROM `monitoring_records` m2 "
            .     "WHERE m2." . pcaQ($mAllocFk) . " = a." . pcaQ($aPk) . " "
            .     "ORDER BY " . $latestOrder . "m2." . pcaQ($mPk) . " DESC LIMIT 1) "
            . "WHERE cs.`type` = ? "
            . ($aItemType ? "AND a." . pcaQ($aItemType) . " = 'seedling' " : "")
            . "ORDER BY province, municipality, barangay, last_name, first_name, middle_name, seedling_name";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$variety]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $problems[] = "Database error: " . $e->getMessage();
}

/* ------------------------------------------------------------------------
 * Totals: overall, per province, per location (barangay)
 * ---------------------------------------------------------------------- */
$grand = ['qty' => 0, 'alive' => 0, 'dead' => 0, 'rem' => 0];
$allBeneficiaries = [];
$tree = []; // province => [ totals..., 'farmers', 'municipalities' => [ mun => [ brgy => [totals..., 'farmers'] ] ] ]

$newNode = function () {
    return ['qty' => 0, 'alive' => 0, 'dead' => 0, 'rem' => 0, 'farmers' => []];
};

foreach ($rows as $i => $r) {
    $qty       = (int)$r['qty'];
    $monitored = !empty($r['monitored']);
    $alive     = $monitored ? max(0, (int)$r['alive']) : 0;
    $dead      = $monitored ? max(0, (int)$r['dead'])  : 0;
    $rem       = max(0, $qty - $alive - $dead); // not yet accounted for by a monitoring record
    $rows[$i]['rem'] = $rem;

    $fk = ($r['farmer_id'] !== null && $r['farmer_id'] !== '') ? 'id:' . $r['farmer_id'] : 'name:' . $r['last_name'] . '|' . $r['first_name'] . '|' . $r['middle_name'];
    $allBeneficiaries[$fk] = true;

    $p = $r['province']; $m = $r['municipality']; $b = $r['barangay'];
    if (!isset($tree[$p])) { $tree[$p] = $newNode(); $tree[$p]['municipalities'] = []; }
    if (!isset($tree[$p]['municipalities'][$m][$b])) { $tree[$p]['municipalities'][$m][$b] = $newNode(); }

    foreach (['qty' => $qty, 'alive' => $alive, 'dead' => $dead, 'rem' => $rem] as $k => $v) {
        $grand[$k]                                    += $v;
        $tree[$p][$k]                                 += $v;
        $tree[$p]['municipalities'][$m][$b][$k]       += $v;
    }
    $tree[$p]['farmers'][$fk] = true;
    $tree[$p]['municipalities'][$m][$b]['farmers'][$fk] = true;
}
ksort($tree, SORT_NATURAL | SORT_FLAG_CASE);

$locationCount = 0;
foreach ($tree as $pData) {
    foreach ($pData['municipalities'] as $brgys) { $locationCount += count($brgys); }
}

/* ------------------------------------------------------------------------
 * Report markup (also returned alone by the auto-refresh endpoint)
 * ---------------------------------------------------------------------- */
function renderReport($variety, $label, $rows, $tree, $grand, $allBeneficiaries, $locationCount)
{
    ?>
    <div class="batch-stat-grid">
        <div class="batch-stat"><div class="lbl">Total Seedlings Distributed</div><div class="val"><?= number_format($grand['qty']) ?></div></div>
        <div class="batch-stat"><div class="lbl">Beneficiaries Served</div><div class="val"><?= number_format(count($allBeneficiaries)) ?></div></div>
        <div class="batch-stat"><div class="lbl">Barangays Covered</div><div class="val"><?= number_format($locationCount) ?></div></div>
        <div class="batch-stat"><div class="lbl">Provinces Covered</div><div class="val"><?= number_format(count($tree)) ?></div></div>
        <div class="batch-stat stat-live"><div class="lbl">Alive</div><div class="val"><?= number_format($grand['alive']) ?></div></div>
        <div class="batch-stat stat-dead"><div class="lbl">Dead</div><div class="val"><?= number_format($grand['dead']) ?></div></div>
        <div class="batch-stat"><div class="lbl">Remaining (Not Yet Monitored)</div><div class="val"><?= number_format($grand['rem']) ?></div></div>
    </div>

    <?php if (!$rows): ?>
        <div class="alert alert-info">No <?= h($label) ?> seedlings have been distributed to beneficiaries yet.</div>
    <?php else: ?>

    <div class="panel">
        <h5><i class="fas fa-map-marker-alt"></i>Distribution per Location</h5>
        <div class="table-responsive">
            <table class="batch-ledger-table">
                <thead>
                    <tr>
                        <th>Province</th><th>Municipality</th><th>Barangay</th>
                        <th class="text-center">Beneficiaries</th><th class="text-end">Total Distributed</th>
                        <th class="text-end">Alive</th><th class="text-end">Dead</th><th class="text-end">Remaining</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($tree as $prov => $pData): ?>
                    <?php $munis = $pData['municipalities']; ksort($munis, SORT_NATURAL | SORT_FLAG_CASE); ?>
                    <?php foreach ($munis as $mun => $brgys): ?>
                        <?php ksort($brgys, SORT_NATURAL | SORT_FLAG_CASE); ?>
                        <?php foreach ($brgys as $brgy => $bData): ?>
                            <tr>
                                <td><?= h($prov) ?></td>
                                <td><?= h($mun) ?></td>
                                <td><?= h($brgy) ?></td>
                                <td class="text-center"><?= number_format(count($bData['farmers'])) ?></td>
                                <td class="text-end"><?= number_format($bData['qty']) ?></td>
                                <td class="text-end cell-alive"><?= number_format($bData['alive']) ?></td>
                                <td class="text-end cell-dead"><?= number_format($bData['dead']) ?></td>
                                <td class="text-end"><?= number_format($bData['rem']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <tr class="subtotal-row">
                        <td colspan="3">Subtotal &mdash; <?= h($prov) ?></td>
                        <td class="text-center"><?= number_format(count($pData['farmers'])) ?></td>
                        <td class="text-end"><?= number_format($pData['qty']) ?></td>
                        <td class="text-end"><?= number_format($pData['alive']) ?></td>
                        <td class="text-end"><?= number_format($pData['dead']) ?></td>
                        <td class="text-end"><?= number_format($pData['rem']) ?></td>
                    </tr>
                <?php endforeach; ?>
                    <tr class="batch-total-row">
                        <td colspan="3">Total &mdash; <?= h($label) ?></td>
                        <td class="text-center"><?= number_format(count($allBeneficiaries)) ?></td>
                        <td class="text-end"><?= number_format($grand['qty']) ?></td>
                        <td class="text-end"><?= number_format($grand['alive']) ?></td>
                        <td class="text-end"><?= number_format($grand['dead']) ?></td>
                        <td class="text-end"><?= number_format($grand['rem']) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel panel-beneficiaries">
        <h5><i class="fas fa-users"></i>Beneficiaries</h5>
        <div class="table-responsive">
            <table class="batch-ledger-table">
                <thead>
                    <tr>
                        <th>No.</th><th>Last Name</th><th>First Name</th><th>Middle Name</th><th>Seedling Variety</th>
                        <th>Province</th><th>Municipality</th><th>Barangay</th>
                        <th>Date</th><th class="text-end">Total Distributed</th>
                        <th class="text-end">Alive</th><th class="text-end">Dead</th><th class="text-end">Remaining</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $i => $r): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td><strong><?= h(trim($r['last_name'] . ' ' . $r['suffix'])) ?></strong></td>
                        <td><?= h($r['first_name']) ?></td>
                        <td><?= $r['middle_name'] !== '' ? h($r['middle_name']) : '&mdash;' ?></td>
                        <td><?= h($r['seedling_name']) ?></td>
                        <td><?= h($r['province']) ?></td>
                        <td><?= h($r['municipality']) ?></td>
                        <td><?= h($r['barangay']) ?></td>
                        <td><?= $r['date_distributed'] ? h(date('M d, Y', strtotime($r['date_distributed']))) : '&mdash;' ?></td>
                        <td class="text-end"><?= number_format((int)$r['qty']) ?></td>
                        <?php if (!empty($r['monitored'])): ?>
                            <td class="text-end cell-alive"><?= number_format((int)$r['alive']) ?></td>
                            <td class="text-end cell-dead"><?= number_format((int)$r['dead']) ?></td>
                        <?php else: ?>
                            <td class="text-end text-muted">&mdash;</td>
                            <td class="text-end text-muted">&mdash;</td>
                        <?php endif; ?>
                        <td class="text-end"><?= number_format((int)$r['rem']) ?></td>
                    </tr>
                <?php endforeach; ?>
                    <tr class="batch-total-row">
                        <td colspan="9">Total distributed to all beneficiaries</td>
                        <td class="text-end"><?= number_format($grand['qty']) ?></td>
                        <td class="text-end"><?= number_format($grand['alive']) ?></td>
                        <td class="text-end"><?= number_format($grand['dead']) ?></td>
                        <td class="text-end"><?= number_format($grand['rem']) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <?php endif; ?>
    <p class="refresh-note no-print">
        <i class="fas fa-sync-alt"></i>Last updated <?= date('h:i:s A') ?> &middot; refreshes automatically every 30 seconds from the distribution records.
    </p>
    <?php
}

if ($isPartial) {
    ob_end_clean();
    if ($problems) {
        http_response_code(500);
        exit;
    }
    renderReport($variety, $categoryLabels[$variety], $rows, $tree, $grand, $allBeneficiaries, $locationCount);
    exit;
}
?>
<!DOCTYPE html>
<html>
<head>
<title>Seedling Distribution Report</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; font-family: "Segoe UI", Arial, sans-serif; }
body { display: flex; background: #f1f5f3; font-size: 16px; line-height: 1.5; color: #212529; }
a { text-decoration: none; }
code { font-family: SFMono-Regular, Consolas, "Liberation Mono", monospace; font-size: .875em; color: #d63384; }
.text-center { text-align: center; }
.text-end { text-align: right; }
.text-muted { color: #6c757d; }

.sidebar { width: 250px; height: 100vh; background: linear-gradient(180deg, #1b4332, #2d6a4f); color: white; padding: 20px; position: fixed; overflow-y: auto; }
.profile { text-align: center; font-size: 25px; margin-bottom: 25px; padding-bottom: 20px; border-bottom: 1px solid rgba(255,255,255,0.1); }
.profile strong { display: block; font-size: 24px; margin-top: 4px; letter-spacing: 0.5px; }
.nav a { display: block; width: 100%; text-align: left; padding: 12px; margin-bottom: 8px; color: white; text-decoration: none; border-radius: 8px; transition: 0.3s; }
.nav a:hover { background: rgba(255,255,255,0.15); padding-left: 20px; }
.nav a.active { background: rgba(255,255,255,0.2); }

.main { margin-left: 250px; padding: 30px; width: 100%; }
.header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.header h1 { font-size: 22px; font-weight: 500; color: #1b4332; margin-bottom: 8px; }
.header p { color: #666; font-size: 13px; }

/* Buttons */
.btn { display: inline-block; padding: 6px 12px; font-size: 16px; line-height: 1.5; text-align: center; text-decoration: none; cursor: pointer; background: transparent; border: 1px solid transparent; border-radius: 6px; transition: color .15s, background-color .15s, border-color .15s; }
.btn-sm { padding: 4px 8px; font-size: 14px; border-radius: 4px; }
.btn-success { color: #fff; background: #198754; border-color: #198754; }
.btn-success:hover { background: #157347; border-color: #146c43; }
.btn-outline-success { color: #198754; border-color: #198754; }
.btn-outline-success:hover { color: #fff; background: #198754; }
.btn i { margin-right: 4px; }
.filter-bar { margin-bottom: 24px; }
.filter-btn { margin-right: 8px; border-radius: 20px; }

.report-title { font-size: 1.5rem; font-weight: 500; color: #1b4332; margin-bottom: 16px; }

/* Alerts */
.alert { padding: 16px; margin-bottom: 16px; border: 1px solid transparent; border-radius: 6px; }
.alert-danger { color: #842029; background: #f8d7da; border-color: #f5c2c7; }
.alert-info { color: #055160; background: #cff4fc; border-color: #b6effb; }
.alert ul { margin: 8px 0 0 32px; }
.alert .alert-hint { margin-top: 8px; font-size: .875em; }

.panel { background: #ffffff; border-radius: 15px; padding: 20px 22px; margin-bottom: 25px; box-shadow: 0 4px 15px rgba(0,0,0,0.08); border-left: 4px solid #2e7d32; }
.panel h5 { color: #1b4332; font-weight: 700; font-size: 1.25rem; margin-bottom: 16px; }
.panel h5 i { margin-right: 8px; }
.table-responsive { overflow-x: auto; }

.batch-ledger-table { width: 100%; border-collapse: collapse; }
.batch-ledger-table th, .batch-ledger-table td { padding: 8px; text-align: left; vertical-align: middle; border-bottom: 1px solid #dee2e6; }
.batch-ledger-table .text-center { text-align: center; }
.batch-ledger-table .text-end { text-align: right; }
.batch-ledger-table tbody tr:not(.subtotal-row):not(.batch-total-row):hover td { background: rgba(0,0,0,0.05); }
.batch-ledger-table thead th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #1b4332; background: #eef4f0; border-bottom: 2px solid #2e7d32; white-space: nowrap; }
.batch-ledger-table tbody td { font-size: 14px; }
.batch-ledger-table .subtotal-row td { background: #f6faf7; font-weight: 600; color: #1b4332; }
.batch-ledger-table .batch-total-row td { background: #eef4f0; font-weight: 700; border-top: 2px solid #2e7d32; }

.batch-stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; }
.batch-stat { background: #fff; border-left: 4px solid #2e7d32; border-radius: 12px; padding: 14px 16px; box-shadow: 0 4px 12px rgba(0,0,0,0.06); }
.batch-stat .lbl { font-size: 12px; font-weight: 600; color: #1b4332; text-transform: uppercase; letter-spacing: .3px; }
.batch-stat .val { font-size: 1.6rem; font-weight: 700; color: #212529; line-height: 1.2; }
.batch-stat.stat-dead { border-left-color: #c0392b; } .batch-stat.stat-dead .val { color: #c0392b; }
.batch-stat.stat-live { border-left-color: #1e8449; } .batch-stat.stat-live .val { color: #1e8449; }
.cell-alive { color: #1e8449; font-weight: 600; }
.cell-dead  { color: #c0392b; font-weight: 600; }
.report-note { font-size: 12px; color: #666; margin: 10px 0 0; }
.refresh-note { font-size: .875em; color: #6c757d; }
.refresh-note i { margin-right: 4px; }
.batch-stat-grid { margin-bottom: 24px; }

@media(max-width: 768px) {
    .sidebar { width: 100%; height: auto; position: relative; }
    .main { margin-left: 0; }
    body { display: block; }
}
.print-header, .print-signatures { display: none; }

@media print {
    @page { size: A4 landscape; margin: 12mm; }
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    body { display: block; background: #fff; }
    .sidebar, .filter-bar, .no-print, .alert { display: none !important; }
    .main { margin-left: 0; padding: 0; width: 100%; }

    .print-header { display: block; text-align: center; margin-bottom: 12px; padding-bottom: 8px; border-bottom: 2px solid #1b4332; }
    .print-header .agency { font-size: 11pt; text-transform: uppercase; letter-spacing: .5px; color: #333; }
    .print-header .title  { font-size: 16pt; font-weight: 700; color: #1b4332; margin: 2px 0; }
    .print-header .meta   { font-size: 9pt; color: #555; }
    .report-title { font-size: 13pt; margin: 0 0 8px; }

    .batch-stat-grid { grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 12px !important; }
    .batch-stat { box-shadow: none; border: 1px solid #999; border-left: 4px solid #2e7d32; padding: 6px 10px; }
    .batch-stat .lbl { font-size: 8pt; }
    .batch-stat .val { font-size: 14pt; }
    .report-note { font-size: 8pt; margin-top: 6px; }

    .panel { box-shadow: none; border: none; border-radius: 0; padding: 0; margin-bottom: 14px; }
    .panel h5 { font-size: 11pt; margin-bottom: 6px !important; }
    .panel-beneficiaries { page-break-before: always; break-before: page; }

    .table-responsive { overflow: visible !important; }
    .batch-ledger-table { width: 100%; border-collapse: collapse; }
    .batch-ledger-table th, .batch-ledger-table td { border: 1px solid #999 !important; padding: 3px 5px !important; font-size: 8.5pt !important; }
    .batch-ledger-table thead { display: table-header-group; }
    .batch-ledger-table tfoot { display: table-footer-group; }
    .batch-ledger-table tr { page-break-inside: avoid; break-inside: avoid; }
    .batch-ledger-table thead th { background: #e3ece6 !important; }

    .print-signatures { display: flex; justify-content: space-between; gap: 40px; margin-top: 36px; page-break-inside: avoid; break-inside: avoid; font-size: 10pt; }
    .print-signatures div { flex: 1; }
    .print-signatures .line { border-bottom: 1px solid #000; height: 28px; margin-bottom: 4px; }
}
</style>
</head>
<body>
<div class="sidebar">
    <div class="profile">
        <div style="font-size: 25px; opacity: 0.9;">Welcome,</div>
        <strong style="display: block; font-size: 27px;">ADMIN</strong>
    </div>
    <div class="nav">
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php">Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="seedling_distribution_report.php" class="active">Variety Distribution Report</a>
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="main">
    <div class="header no-print">
        <div>
            <h1>Seedling Distribution Report</h1>
            <p>Select a variety to see who received it, where it went, and how many seedlings were distributed.</p>
        </div>
        <button class="btn btn-outline-success btn-sm no-print" onclick="window.print()"><i class="fas fa-print"></i>Print</button>
    </div>

    <div class="print-header">
        <div class="agency">Philippine Coconut Authority &mdash; Region VI</div>
        <div class="title">Seedling Distribution Report</div>
        <div class="meta"><?= h($categoryLabels[$variety]) ?> &middot; Generated <?= date('F d, Y h:i A') ?></div>
    </div>

    <div class="filter-bar">
        <?php foreach ($categoryLabels as $key => $label): ?>
            <a href="?variety=<?= urlencode($key) ?>"
               class="btn filter-btn <?= $key === $variety ? 'btn-success' : 'btn-outline-success' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>

    <h4 class="report-title"><?= h($categoryLabels[$variety]) ?></h4>

    <?php if ($problems): ?>
        <div class="alert alert-danger">
            <strong>The report could not be built.</strong>
            <ul>
                <?php foreach ($problems as $p): ?><li><?= h($p) ?></li><?php endforeach; ?>
            </ul>
            <div class="alert-hint">Set the correct column names in <code>$columnOverrides</code> at the top of this file.</div>
        </div>
    <?php else: ?>
        <div id="reportArea" data-variety="<?= h($variety) ?>">
            <?php renderReport($variety, $categoryLabels[$variety], $rows, $tree, $grand, $allBeneficiaries, $locationCount); ?>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    const area = document.getElementById('reportArea');
    if (!area) return;
    const url = window.location.pathname + '?variety=' + encodeURIComponent(area.dataset.variety) + '&partial=1';

    setInterval(async function () {
        if (document.hidden) return;
        try {
            const res = await fetch(url, { cache: 'no-store', credentials: 'same-origin' });
            if (res.status === 401) { window.location.href = 'login.php'; return; }
            if (!res.ok) return;
            area.innerHTML = await res.text();
        } catch (e) { /* keep the current report and try again next cycle */ }
    }, 30000);
})();
</script>
</body>
</html>
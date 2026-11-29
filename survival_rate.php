<?php
// ===== Self-contained offline assets (Bootstrap, Bootstrap Icons, Inter) =====
// Open  <this page>?__asset=warm  ONCE while online: it downloads the files into
// the "assets_cache" folder and tells you if anything failed. After that this
// page loads everything from the server, so it works with NO internet.
if (isset($_GET['__asset'])) {
    $assetCdn = 'https://cdn.jsdelivr.net/npm/';
    $assetMap = [
        'bs.css'      => [$assetCdn . 'bootstrap@5.3.3/dist/css/bootstrap.min.css', 'text/css; charset=utf-8'],
        'bs.js'       => [$assetCdn . 'bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js', 'application/javascript; charset=utf-8'],
        'bi.css'      => [$assetCdn . 'bootstrap-icons@1.11.3/font/bootstrap-icons.css', 'text/css; charset=utf-8'],
        'bi.woff2'    => [$assetCdn . 'bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff2', 'font/woff2'],
        'bi.woff'     => [$assetCdn . 'bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff', 'font/woff'],
        'inter.woff2' => [$assetCdn . '@fontsource-variable/inter/files/inter-latin-wght-normal.woff2', 'font/woff2'],
    ];

    $assetDir = __DIR__ . '/assets_cache';
    if (!is_dir($assetDir)) { @mkdir($assetDir, 0777, true); }
    if (!is_dir($assetDir) || !is_writable($assetDir)) {
        $assetDir = sys_get_temp_dir() . '/pca_assets_cache';
        if (!is_dir($assetDir)) { @mkdir($assetDir, 0777, true); }
    }

    $assetError = '';
    $assetFetch = function ($key) use ($assetMap, $assetDir, &$assetError) {
        $file = $assetDir . '/' . $key;
        if (is_file($file) && filesize($file) >= 1000) {
            return file_get_contents($file);
        }
        $url  = $assetMap[$key][0];
        $data = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0',
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($body === false) {
                $assetError = 'cURL error: ' . curl_error($ch);
            } elseif ($code !== 200) {
                $assetError = 'HTTP ' . $code;
            } else {
                $data = $body;
            }
            curl_close($ch);
        } elseif (ini_get('allow_url_fopen')) {
            $ctx  = stream_context_create([
                'http' => ['timeout' => 30, 'header' => "User-Agent: Mozilla/5.0\r\n"],
                'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $body = @file_get_contents($url, false, $ctx);
            if ($body === false) { $assetError = 'file_get_contents failed (no internet or blocked)'; }
            else { $data = $body; }
        } else {
            $assetError = 'PHP cURL extension is off AND allow_url_fopen is off - enable one in php.ini';
        }
        if ($data === false) { return false; }
        if (strlen($data) < 1000) { $assetError = 'download too small'; return false; }
        if ($key === 'bi.css') {
            // Point the icon font to this same endpoint instead of ./fonts/
            $data = preg_replace('#url\((["\']?)\./fonts/bootstrap-icons\.(woff2?)[^)"\']*\1\)#', 'url("?__asset=bi.$2")', $data);
        }
        if (@file_put_contents($file, $data) === false) {
            $assetError = 'cannot write to ' . $assetDir;
            return false;
        }
        return $data;
    };

    $assetKey = (string)$_GET['__asset'];

    if ($assetKey === 'warm') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Cache folder: " . $assetDir . "\n\n";
        $assetBad = 0;
        foreach ($assetMap as $k => $info) {
            $assetError = '';
            $d = $assetFetch($k);
            if ($d !== false) {
                echo '[OK]     ' . $k . '  (' . number_format(strlen($d)) . " bytes)\n";
            } else {
                echo ($k === 'inter.woff2' ? '[SKIPPED] ' : '[FAILED]  ') . $k . '  -> ' . $assetError . "\n";
                if ($k !== 'inter.woff2') { $assetBad++; }
            }
        }
        echo "\n" . ($assetBad === 0
            ? "READY. You can turn off the internet now - this page will keep its styles and icons.\n"
            : "NOT READY. Fix the error above (usually: you are offline, or cURL/allow_url_fopen is off), then reload this link.\n");
        exit;
    }

    if (!isset($assetMap[$assetKey])) {
        http_response_code(404);
        exit;
    }
    $assetData = $assetFetch($assetKey);
    if ($assetData === false) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $assetMap[$assetKey][1]);
    header('Cache-Control: public, max-age=31536000');
    echo $assetData;
    exit;
}

session_start();
require_once '../database/db_connect.php';
require_once 'nav_badges.php';

// Ensure the helper columns this report depends on exist (mirrors other modules).
try {
    $batchColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'batch_id'");
    if (!$batchColumn || !$batchColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN batch_id INT NULL");
    }
    $qtyColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'monitored_quantity'");
    if (!$qtyColumn || !$qtyColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN monitored_quantity INT NULL");
    }
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

if (!isset($_SESSION['technician_id'])) {
    header("Location: ../login.php");
    exit();
}

$current_tech_id = (int)$_SESSION['technician_id'];
$pendingScheduleCount = getPendingScheduleCount($pdo, $current_tech_id);

$techStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
$techStmt->execute([$current_tech_id]);
$full_name = $techStmt->fetchColumn() ?: 'Technician';

// Earliest batch label per technician (fallback for legacy records).
$techFirstBatchLabel = [];
foreach ($pdo->query("SELECT b.technician_id, b.batch_label
                      FROM distribution_batches b
                      JOIN (SELECT technician_id, MIN(batch_number) AS min_num
                            FROM distribution_batches GROUP BY technician_id) m
                        ON m.technician_id = b.technician_id AND m.min_num = b.batch_number") as $fb) {
    if (!isset($techFirstBatchLabel[(int)$fb['technician_id']])) {
        $techFirstBatchLabel[(int)$fb['technician_id']] = (string)$fb['batch_label'];
    }
}

// Municipalities assigned to THIS technician are the only ones shown.
$assignedMunis = [];
$assignedStmt = $pdo->prepare("SELECT DISTINCT municipality FROM technician_municipalities WHERE technician_id = ? AND municipality IS NOT NULL AND municipality != '' ORDER BY municipality ASC");
$assignedStmt->execute([$current_tech_id]);
$assignedMunis = $assignedStmt->fetchAll(PDO::FETCH_COLUMN);

// The technician report continues to group by the batches the TECHNICIAN
// distributed to farmers (technician -> farmer distribution).
function survivalBatchLabel(?string $farmerBatch, ?string $allocationBatch, ?string $distBatch, array $techFirst, int $techId): string {
    foreach ([$farmerBatch, $allocationBatch, $distBatch] as $candidate) {
        if (!empty($candidate)) return (string)$candidate;
    }
    return $techFirst[$techId] ?? 'Batch 1';
}

function batchSortKey(string $label): int {
    if (preg_match('/(\d+)/', $label, $matches)) {
        return (int)$matches[1];
    }
    return PHP_INT_MAX;
}

$scopeSql = "";
$scopeParams = [];
if (!empty($assignedMunis)) {
    $placeholders = implode(',', array_fill(0, count($assignedMunis), '?'));
    $scopeSql = " AND TRIM(f.municipality) IN ($placeholders)";
    $scopeParams = array_values($assignedMunis);
}

try {
    $monStmt = $pdo->prepare("
        SELECT
            m.farmer_id, m.technician_id,
            m.surviving_seedlings, m.dead_seedlings,
            COALESCE(m.monitored_quantity, m.surviving_seedlings + m.dead_seedlings) AS total_monitored,
            m.visit_date,
            TRIM(f.municipality) AS municipality,
            f.province,
            f.first_name, f.last_name, f.barangay,
            fb.batch_label    AS fb_batch_label,
            fb_fa.batch_label AS fb_fa_batch_label,
            db.batch_label    AS db_batch_label
        FROM monitoring_records m
        JOIN farmers f ON m.farmer_id = f.farmer_id
        LEFT JOIN farmer_allocations fa ON m.allocation_id = fa.allocation_id
        LEFT JOIN farmer_batches fb ON m.batch_id = fb.batch_id
        LEFT JOIN farmer_batches fb_fa ON fa.batch_id = fb_fa.batch_id
        LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
        WHERE m.technician_id = ?" . $scopeSql . "
        ORDER BY f.municipality, m.visit_date, m.record_id
    ");
    $monParams = array_merge([$current_tech_id], $scopeParams);
    $monStmt->execute($monParams);
    $monitoringRows = $monStmt->fetchAll(PDO::FETCH_ASSOC);

    $distStmt = $pdo->prepare("
        SELECT
            fa.farmer_id, fa.technician_id, fa.quantity_given,
            TRIM(f.municipality) AS municipality,
            f.province,
            f.first_name, f.last_name, f.barangay,
            fb.batch_label AS fb_batch_label,
            db.batch_label AS db_batch_label
        FROM farmer_allocations fa
        JOIN farmers f ON fa.farmer_id = f.farmer_id
        LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
        LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
        WHERE fa.item_type = 'seedling' AND fa.technician_id = ?" . $scopeSql . "
        ORDER BY f.municipality
    ");
    $distParams = array_merge([$current_tech_id], $scopeParams);
    $distStmt->execute($distParams);
    $distributionRows = $distStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

// ---- Filter option sets ----
$yearOptions = [];
$batchOptions = [];
foreach ($monitoringRows as $row) {
    if (!empty($row['visit_date']) && $row['visit_date'] !== '0000-00-00') {
        $yearOptions[(int)substr($row['visit_date'], 0, 4)] = true;
    }
    $batchOptions[survivalBatchLabel(
        $row['fb_batch_label'] ?? null,
        $row['fb_fa_batch_label'] ?? null,
        $row['db_batch_label'] ?? null,
        $techFirstBatchLabel,
        (int)$row['technician_id']
    )] = true;
}
foreach ($distributionRows as $row) {
    $batchOptions[survivalBatchLabel(
        $row['fb_batch_label'] ?? null,
        null,
        $row['db_batch_label'] ?? null,
        $techFirstBatchLabel,
        (int)$row['technician_id']
    )] = true;
}
$batchOptions = array_keys($batchOptions);
usort($batchOptions, static fn($a, $b) => batchSortKey((string)$a) <=> batchSortKey((string)$b));
$yearOptions = array_keys($yearOptions);
rsort($yearOptions);

// ---- Active filters ----
$filterMunicipality = isset($_GET['municipality']) ? trim((string)$_GET['municipality']) : '';
$filterBatch        = isset($_GET['batch']) ? trim((string)$_GET['batch']) : '';
$filterYear         = (isset($_GET['year']) && ctype_digit((string)$_GET['year'])) ? (int)$_GET['year'] : 0;
$hasAnyFilter       = ($filterMunicipality !== '' || $filterBatch !== '' || $filterYear > 0);

// ---- Aggregate ----
$groups = [];
$groupOrder = [];
$farmerData = []; // per (municipality, farmer): name, batches, monitoring, distribution

foreach ($monitoringRows as $row) {
    $municipality = trim((string)($row['municipality'] ?? '')) ?: 'Not Specified';
    $visitYear = (!empty($row['visit_date']) && $row['visit_date'] !== '0000-00-00')
        ? (int)substr($row['visit_date'], 0, 4) : 0;
    if ($filterMunicipality !== '' && $municipality !== $filterMunicipality) continue;
    if ($filterYear > 0 && $visitYear !== $filterYear) continue;

    $batchLabel = survivalBatchLabel(
        $row['fb_batch_label'] ?? null,
        $row['fb_fa_batch_label'] ?? null,
        $row['db_batch_label'] ?? null,
        $techFirstBatchLabel,
        (int)$row['technician_id']
    );
    if ($filterBatch !== '' && $batchLabel !== $filterBatch) continue;

    $key = $municipality . "\0" . $batchLabel;
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'municipality' => $municipality,
            'province'     => (string)($row['province'] ?? ''),
            'batch'        => $batchLabel,
            'farmers'      => [],
            'visits'       => 0,
            'monitored'    => 0,
            'survived'     => 0,
            'died'         => 0,
            'distributed'  => 0,
            'latest_visit' => null,
        ];
        $groupOrder[] = $key;
    }
    $g = &$groups[$key];
    $g['farmers'][(int)$row['farmer_id']] = true;
    $g['visits']++;
    if ($row['total_monitored'] !== null) {
        $g['monitored'] += (int)$row['total_monitored'];
        $g['survived']  += (int)($row['surviving_seedlings'] ?? 0);
        $g['died']      += (int)($row['dead_seedlings'] ?? 0);
    }
    if (!empty($row['visit_date']) && $row['visit_date'] !== '0000-00-00'
        && ($g['latest_visit'] === null || $row['visit_date'] > $g['latest_visit'])) {
        $g['latest_visit'] = $row['visit_date'];
    }
    unset($g);

    // Farmer-level detail for the municipality modal.
    $fk = $municipality . "\0" . (int)$row['farmer_id'];
    if (!isset($farmerData[$fk])) {
        $farmerData[$fk] = [
            'municipality' => $municipality,
            'farmer_id'    => (int)$row['farmer_id'],
            'name'         => trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')),
            'barangay'     => (string)($row['barangay'] ?? ''),
            'batches'      => [],
            'batchStats'   => [],
        ];
    }
    $fd = &$farmerData[$fk];
    $fd['batches'][$batchLabel] = $batchLabel;
    if (!isset($fd['batchStats'][$batchLabel])) {
        $fd['batchStats'][$batchLabel] = ['monitored' => 0, 'survived' => 0];
    }
    if ($row['total_monitored'] !== null) {
        $fd['batchStats'][$batchLabel]['monitored'] += (int)$row['total_monitored'];
        $fd['batchStats'][$batchLabel]['survived']  += (int)($row['surviving_seedlings'] ?? 0);
    }
    unset($fd);
}

foreach ($distributionRows as $row) {
    $municipality = trim((string)($row['municipality'] ?? '')) ?: 'Not Specified';
    if ($filterMunicipality !== '' && $municipality !== $filterMunicipality) continue;

    $batchLabel = survivalBatchLabel(
        $row['fb_batch_label'] ?? null,
        null,
        $row['db_batch_label'] ?? null,
        $techFirstBatchLabel,
        (int)$row['technician_id']
    );
    if ($filterBatch !== '' && $batchLabel !== $filterBatch) continue;

    $key = $municipality . "\0" . $batchLabel;
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'municipality' => $municipality,
            'province'     => (string)($row['province'] ?? ''),
            'batch'        => $batchLabel,
            'farmers'      => [],
            'visits'       => 0,
            'monitored'    => 0,
            'survived'     => 0,
            'died'         => 0,
            'distributed'  => 0,
            'latest_visit' => null,
        ];
        $groupOrder[] = $key;
    }
    $groups[$key]['distributed'] += (int)$row['quantity_given'];
    $groups[$key]['farmers'][(int)$row['farmer_id']] = true;
    if ($groups[$key]['province'] === '') {
        $groups[$key]['province'] = (string)($row['province'] ?? '');
    }

    // Farmer-level detail for the municipality modal.
    $fk = $municipality . "\0" . (int)$row['farmer_id'];
    if (!isset($farmerData[$fk])) {
        $farmerData[$fk] = [
            'municipality' => $municipality,
            'farmer_id'    => (int)$row['farmer_id'],
            'name'         => trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')),
            'barangay'     => (string)($row['barangay'] ?? ''),
            'batches'      => [],
            'batchStats'   => [],
        ];
    }
    $fd = &$farmerData[$fk];
    $fd['batches'][$batchLabel] = $batchLabel;
    if (!isset($fd['batchStats'][$batchLabel])) {
        $fd['batchStats'][$batchLabel] = ['monitored' => 0, 'survived' => 0];
    }
    unset($fd);
}

usort($groupOrder, static function ($a, $b) use ($groups) {
    $ga = $groups[$a];
    $gb = $groups[$b];
    $cmp = strcasecmp($ga['municipality'], $gb['municipality']);
    if ($cmp !== 0) return $cmp;
    $cmp = batchSortKey($ga['batch']) <=> batchSortKey($gb['batch']);
    if ($cmp !== 0) return $cmp;
    return strcmp($ga['batch'], $gb['batch']);
});

// ---- Roll the (municipality, batch) groups up to one row per municipality ----
$muniData = [];
foreach ($groupOrder as $key) {
    $g = $groups[$key];
    $m = $g['municipality'];
    if (!isset($muniData[$m])) {
        $muniData[$m] = [
            'province'     => $g['province'],
            'farmers'      => [],
            'visits'       => 0,
            'monitored'    => 0,
            'survived'     => 0,
            'died'         => 0,
            'distributed'  => 0,
            'latest_visit' => null,
            'batches'      => [],
        ];
    }
    $md = &$muniData[$m];
    foreach ($g['farmers'] as $fid => $_keep) $md['farmers'][$fid] = true;
    $md['visits']      += $g['visits'];
    $md['monitored']   += $g['monitored'];
    $md['survived']    += $g['survived'];
    $md['died']        += $g['died'];
    $md['distributed'] += $g['distributed'];
    if (!empty($g['latest_visit']) && $g['latest_visit'] !== '0000-00-00'
        && ($md['latest_visit'] === null || $g['latest_visit'] > $md['latest_visit'])) {
        $md['latest_visit'] = $g['latest_visit'];
    }
    $md['batches'][] = [
        'label'        => $g['batch'],
        'farmers'      => count($g['farmers']),
        'distributed'  => $g['distributed'],
        'visits'       => $g['visits'],
        'monitored'    => $g['monitored'],
        'survived'     => $g['survived'],
        'died'         => $g['died'],
        'rate'         => $g['monitored'] > 0 ? (float)round($g['survived'] / $g['monitored'] * 100, 2) : null,
        'latest_visit' => $g['latest_visit'],
    ];
    unset($md);
}

$municipalityOrder = array_keys($muniData);
usort($municipalityOrder, static fn($a, $b) => strcasecmp((string)$a, (string)$b));

// ---- Farmer lists per municipality for the detail modal ----
$farmersByMuni = [];
foreach ($farmerData as $fd) {
    $m = $fd['municipality'];
    if (!isset($muniData[$m])) continue;
    $labels = array_keys($fd['batches']);
    usort($labels, static fn($a, $b) => batchSortKey((string)$a) <=> batchSortKey((string)$b));
    $batchRates = [];
    foreach ($labels as $b) {
        $st = $fd['batchStats'][$b] ?? ['monitored' => 0, 'survived' => 0];
        $batchRates[] = [
            'label'     => $b,
            'rate'      => $st['monitored'] > 0 ? (float)round($st['survived'] / $st['monitored'] * 100, 2) : null,
            'monitored' => $st['monitored'],
            'survived'  => $st['survived'],
        ];
    }
    $farmersByMuni[$m][] = [
        'fid'      => $fd['farmer_id'],
        'name'     => $fd['name'] !== '' ? $fd['name'] : ('Beneficiary #' . $fd['farmer_id']),
        'barangay' => $fd['barangay'],
        'batches'  => $batchRates,
    ];
}
foreach ($farmersByMuni as $m => &$list) {
    usort($list, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
}
unset($list);

// ---- Summary ----
$summary = [
    'municipalities' => count($municipalityOrder),
    'batches'        => count($groupOrder),
    'monitored'      => 0,
    'survived'       => 0,
];
foreach ($municipalityOrder as $m) {
    $md = $muniData[$m];
    $summary['monitored'] += $md['monitored'];
    $summary['survived']  += $md['survived'];
}
$overallRate = $summary['monitored'] > 0 ? ($summary['survived'] / $summary['monitored'] * 100) : null;

// ---- Data for the per-municipality detail modal ----
$modalData = [];
foreach ($municipalityOrder as $m) {
    $md = $muniData[$m];
    $rate = $md['monitored'] > 0 ? (float)round($md['survived'] / $md['monitored'] * 100, 2) : null;
    $modalData[$m] = [
        'province' => $md['province'],
        'overall_rate' => $rate,
        'summary'  => [
            'distributed' => $md['distributed'],
            'farmers'     => count($md['farmers']),
            'visits'      => $md['visits'],
            'monitored'   => $md['monitored'],
            'survived'    => $md['survived'],
            'died'        => $md['died'],
            'rate'        => $rate,
            'latest_visit'=> $md['latest_visit'],
        ],
        'batches' => $md['batches'],
        'farmers' => $farmersByMuni[$m] ?? [],
    ];
}
$modalDataJson = json_encode($modalData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Survival Rate by Municipality | PCA</title>
    <link href="?__asset=bs.css" rel="stylesheet" onerror="this.onerror=null;this.href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css'">
    <link rel="stylesheet" href="?__asset=bi.css" onerror="this.onerror=null;this.href='https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css'">
    <link rel="stylesheet" href="technician_dashboard.css">
    <style>
        /* Local Inter font (works offline). Falls back to system fonts if the file is missing. */
        @font-face {
            font-family: 'Inter';
            src: url('?__asset=inter.woff2') format('woff2');
            font-weight: 100 900;
            font-style: normal;
            font-display: swap;
        }
        .rate-display { font-size: 1.05rem; font-weight: 800; }
        .rate-pill { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: .72rem; font-weight: 700; letter-spacing: .4px; }
        .rate-high { background: #d1f5dd; color: #137333; }
        .rate-mid  { background: #fff4cc; color: #8a6d00; }
        .rate-low  { background: #f8d7da; color: #842029; }
        .rate-none { background: #e9ecef; color: #495057; }
        .municipality-filter { min-width: 200px; }
        tr.muni-row { cursor: pointer; }
        tr.muni-row td { transition: background 0.2s; }
        tr.muni-row:hover td { background: #f4fdf6 !important; }
        .muni-hint { font-size: .75rem; color: #1b4332; font-weight: 600; margin-top: 2px; }
        .modal-stat {
            background: #f8f9fa;
            border-radius: 12px;
            padding: 12px 14px;
            border-left: 4px solid #2d6a4f;
            min-width: 150px;
            flex: 1 1 150px;
        }
        .modal-stat .label {
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .4px;
            color: #6c757d;
            font-weight: 700;
        }
        .modal-stat .value {
            font-size: 20px;
            font-weight: 800;
            color: #1b4332;
        }
        .modal-muni-rate {
            text-align: center;
            padding: 6px 0 14px;
            margin-bottom: 14px;
            border-bottom: 1px solid #eef2f1;
        }
        .modal-muni-rate .rate-label {
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .6px;
            color: #6c757d;
            font-weight: 700;
            margin-bottom: 10px;
        }
        .rate-ring-wrap {
            position: relative;
            width: 150px;
            height: 150px;
            margin: 0 auto;
        }
        .rate-ring-bg {
            fill: none;
            stroke: #e9ecef;
            stroke-width: 12;
        }
        .rate-ring-fg {
            fill: none;
            stroke-width: 12;
            stroke-linecap: round;
            transform: rotate(-90deg);
            transform-origin: 70px 70px;
            transition: stroke-dashoffset .6s ease;
        }
        .rate-ring-center {
            position: absolute;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 26px;
            font-weight: 900;
        }
        .modal-muni-rate .rate-sub {
            font-size: 13px;
            color: #6c757d;
            margin-top: 8px;
        }
        .farmer-item { padding: 12px 16px; border: 1px solid #eef2f1; border-radius: 10px; margin-bottom: 8px; background: #fafcfb; }
        .farmer-item:hover { background: #f0f8f2; border-color: #cfe3d4; }
        .farmer-item .f-name { font-weight: 700; color: #1b4332; font-size: 14px; }
        .farmer-item .f-meta { font-size: 11px; color: #6c757d; margin-left: 6px; }
        .farmer-item .f-batches { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        .batch-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border: 1px solid #cfe3d4;
            background: #f0f8f2;
            border-radius: 999px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 700;
            color: #1b4332;
            font-family: inherit;
            transition: .2s;
        }
        .batch-chip:hover { background: #d8f3dc; border-color: #b7e4c7; }
        .batch-chip.active { background: #1b4332; border-color: #1b4332; color: #fff; }
        .batch-chip.active .bc-rate { color: #fff !important; }
        .batch-chip .bc-label { font-weight: 700; }
        .batch-chip .bc-rate { font-weight: 800; }
        .modal-hint { font-size: 12px; color: #6c757d; margin: -6px 0 14px; }
        .btn-back-overall {
            display: inline-block;
            padding: 4px 12px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .3px;
            color: #2d6a4f;
            background: transparent;
            border: 1px solid #b7e4c7;
            border-radius: 999px;
            cursor: pointer;
            font-family: inherit;
            transition: .2s;
        }
        .btn-back-overall:hover { background: #d8f3dc; }
        .btn-back-overall[hidden] { display: none; }
        .modal-table { font-size: .875rem; }
        .modal-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .3px; }
        /* ---- Print-only report header (hidden on screen) ---- */
        .print-header { display: none; }

        @page { size: A4 landscape; margin: 12mm; }

        @media print {
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            html, body { background: #fff !important; font-size: 11px; }

            /* Hide everything that is not part of the report */
            .sidebar, .mobile-sidebar-toggle, .btn, .page-badge, .modal,
            .page-header, .no-print, .muni-hint { display: none !important; }

            /* Full-width layout */
            .container-fluid, .container-fluid > .row { margin: 0 !important; padding: 0 !important; display: block !important; }
            .main-content { width: 100% !important; max-width: 100% !important; margin: 0 !important; padding: 0 !important; }

            /* Report header: PCA logo (left) | titles (center) | DA logo (right) */
            .print-header { display: block; margin-bottom: 14px; }
            .print-header .ph-top {
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 14px;
                padding-bottom: 10px;
                border-bottom: 3px double #1b4332;
            }
            .print-header .ph-logo { width: 78px; height: 78px; object-fit: contain; flex: 0 0 78px; }
            .print-header .ph-text { flex: 0 1 auto; text-align: center; line-height: 1.3; }
            .print-header .ph-country { font-size: 11px; color: #333; }
            .print-header .ph-agency { font-size: 13px; font-weight: 700; color: #1b4332; text-transform: uppercase; letter-spacing: .4px; }
            .print-header .ph-title { font-size: 17px; font-weight: 800; color: #000; margin-top: 6px; }
            .print-header .ph-meta {
                display: flex;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 4px 20px;
                margin-top: 8px;
                font-size: 10.5px;
                color: #333;
            }
            .print-header .ph-meta strong { color: #000; }

            /* Summary cards: one tidy row of four */
            .print-stats { display: flex !important; flex-wrap: nowrap !important; margin: 0 -4px 12px !important; }
            .print-stats > [class*="col-"] { flex: 0 0 25% !important; max-width: 25% !important; padding: 0 4px !important; }
            .stat-card { box-shadow: none !important; border: 1px solid #b7e4c7 !important; border-radius: 6px !important; break-inside: avoid; }
            .stat-card .card-body { padding: 8px 10px !important; }
            .stat-card .card-subtitle { font-size: 10px !important; margin-bottom: 2px !important; text-transform: uppercase; letter-spacing: .3px; }
            .stat-card .card-title { font-size: 18px !important; margin: 0 !important; }

            /* Table card */
            .card { box-shadow: none !important; border: 1px solid #cfd8d3 !important; }
            .card-header { background: #fff !important; border-bottom: 2px solid #1b4332 !important; padding: 8px 10px !important; }
            .card-header h5 { font-size: 13px; }
            .table-responsive { overflow: visible !important; }
            table { width: 100% !important; border-collapse: collapse !important; }
            thead { display: table-header-group; }          /* repeat header on each page */
            tfoot { display: table-footer-group; }
            thead th {
                background: #1b4332 !important;
                color: #fff !important;
                font-size: 10px;
                text-transform: uppercase;
                letter-spacing: .3px;
                padding: 6px 6px !important;
                border: 1px solid #1b4332 !important;
                white-space: nowrap;
            }
            tbody td { padding: 5px 6px !important; border: 1px solid #cfd8d3 !important; font-size: 11px; vertical-align: middle; }
            tbody tr:nth-child(even) td { background: #f7faf8 !important; }
            tr { break-inside: avoid; page-break-inside: avoid; }
            .rate-display { font-size: 12px; }
            .rate-pill { font-size: 9px; padding: 2px 8px; }
            .badge { border: 1px solid #b7e4c7; }
            a { text-decoration: none !important; color: inherit !important; }
        }
    </style>
</head>
<body>

<button class="mobile-sidebar-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" onclick="toggleSidebar()">
    <i class="bi bi-list"></i>
</button>

<div class="container-fluid">
    <div class="row">
    <aside class="sidebar">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="brand-logo">
            <p class="brand-name">Philippine Coconut Authority</p>
        </div>

        <ul class="nav-menu">
            <p class="nav-welcome">Welcome, <?= htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php">Dashboard</a></li>
            <li><a href="technician_farmers.php">Beneficiary List</a></li>
            <li><a href="allocate_resources.php">Allocate Seeds</a></li>
            <li><a href="technician_schedules.php">Schedules<?= scheduleNavBadge($pendingScheduleCount) ?></a></li>
            <li><a href="technician_reports.php">Reports</a></li>
            <li><a href="survival_rate.php" class="active">Survival Rate</a></li>
            <li><a href="technician_profile.php">Profile</a></li>
            <li><a href="technician_logout.php">Log Out</a></li>
        </ul>
    </aside>

        <main class="main-content">
            <?php
                $printFilterParts = [];
                $printFilterParts[] = 'Municipality: ' . ($filterMunicipality !== '' ? $filterMunicipality : 'All Assigned');
                $printFilterParts[] = 'Batch: ' . ($filterBatch !== '' ? $filterBatch : 'All');
                $printFilterParts[] = 'Year: ' . ($filterYear > 0 ? $filterYear : 'All');
                $printedAt = (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('F j, Y g:i A');
            ?>
            <div class="print-header">
                <div class="ph-top">
                    <img src="../logo-pca.png" alt="PCA Logo" class="ph-logo">
                    <div class="ph-text">
                        <div class="ph-country">Republic of the Philippines</div>
                        <div class="ph-agency">Department of Agriculture</div>
                        <div class="ph-agency">Philippine Coconut Authority</div>
                        <div class="ph-title">Survival Rate by Municipality</div>
                    </div>
                    <img src="../DA_image.png" alt="DA Logo" class="ph-logo">
                </div>
                <div class="ph-meta">
                    <span><strong>Technician:</strong> <?= htmlspecialchars($full_name) ?></span>
                    <!-- <span><strong>Filters:</strong> <?= htmlspecialchars(implode(' | ', $printFilterParts)) ?></span>
                    <span><strong>Date Printed:</strong> <?= htmlspecialchars($printedAt) ?></span> -->
                </div>
            </div>

            <div class="page-header">
                <div>
                    <h1>Survival Rate by Municipality</h1>
                    <div class="text-muted small">Consolidated seedling survival from actual monitoring and distribution records
                        <?php if (!empty($assignedMunis)): ?>
                            &mdash; showing only your <?= count($assignedMunis) ?> assigned municipalit<?= count($assignedMunis) === 1 ? 'y' : 'ies' ?>
                        <?php endif; ?>
                    </div>
                </div>
                <button onclick="window.print()" class="btn btn-sm px-4" style="background-color: #d8f3dc; border: 1px solid #b7e4c7;">
                    <span>🖨️</span> Print
                </button>
            </div>

            <div class="row g-3 mb-4 print-stats">
                <div class="col-12 col-sm-6 col-lg-3">
                    <div class="card stat-card border-0 shadow-sm">
                        <div class="card-body">
                            <h6 class="card-subtitle mb-2 text-muted">Municipalities Shown</h6>
                            <h2 class="card-title fw-bold text-primary"><?= number_format($summary['municipalities']) ?></h2>
                        </div>
                    </div>
                </div>
                <!-- <div class="col-12 col-sm-6 col-lg-3">
                    <div class="card stat-card border-0 shadow-sm">
                        <div class="card-body">
                            <h6 class="card-subtitle mb-2 text-muted">Batches Tracked</h6>
                            <h2 class="card-title fw-bold text-secondary"><?= number_format($summary['batches']) ?></h2>
                        </div>
                    </div>
                </div> -->
                <div class="col-12 col-sm-6 col-lg-3">
                    <div class="card stat-card border-0 shadow-sm">
                        <div class="card-body">
                            <h6 class="card-subtitle mb-2 text-muted">Survived Seedlings</h6>
                            <h2 class="card-title fw-bold text-success"><?= number_format($summary['survived']) ?></h2>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <div class="card stat-card border-0 shadow-sm">
                        <div class="card-body">
                            <h6 class="card-subtitle mb-2 text-muted">Overall Survival Rate</h6>
                            <h2 class="card-title fw-bold" style="color: <?= $overallRate === null ? '#6c757d' : ($overallRate >= 80 ? '#28a745' : ($overallRate >= 60 ? '#d39e00' : '#dc3545')) ?>;">
                                <?= $overallRate !== null ? number_format($overallRate, 1) . '%' : 'N/A' ?>
                            </h2>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm mb-4 no-print">
                <div class="card-body py-3">
                    <form method="GET" class="row g-3 align-items-end" id="filterForm">
                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-bold text-muted">Municipality</label>
                            <?php if (!empty($assignedMunis)): ?>
                                <select name="municipality" class="form-select municipality-filter" onchange="document.getElementById('filterForm').submit()">
                                    <option value="">All Assigned Municipalities</option>
                                    <?php foreach ($assignedMunis as $m): ?>
                                        <option value="<?= htmlspecialchars($m) ?>" <?= $filterMunicipality === $m ? 'selected' : '' ?>><?= htmlspecialchars($m) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <select name="municipality" class="form-select municipality-filter" disabled>
                                    <option value="">No assigned municipalities</option>
                                </select>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label small fw-bold text-muted">Batch</label>
                            <select name="batch" class="form-select" onchange="document.getElementById('filterForm').submit()">
                                <option value="">All Batches</option>
                                <?php foreach ($batchOptions as $batch): ?>
                                    <option value="<?= htmlspecialchars($batch) ?>" <?= $filterBatch === $batch ? 'selected' : '' ?>><?= htmlspecialchars($batch) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label small fw-bold text-muted">Monitoring Year</label>
                            <select name="year" class="form-select" onchange="document.getElementById('filterForm').submit()">
                                <option value="">All Years</option>
                                <?php foreach ($yearOptions as $yr): ?>
                                    <option value="<?= (int)$yr ?>" <?= $filterYear === (int)$yr ? 'selected' : '' ?>><?= (int)$yr ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-2">
                            <?php if ($hasAnyFilter): ?>
                                <a href="survival_rate.php" class="btn btn-sm btn-outline-secondary w-100">Clear</a>
                            <?php else: ?>
                                <span class="small text-muted">Choose filters to narrow the results.</span>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <div>
                        <h5 class="mb-0 fw-bold">Survival Rate Summary</h5>
                        <div class="text-muted small">One row per municipality &mdash; click a row to view batch-level details</div>
                    </div>
                    <span class="badge bg-success rounded-pill"><?= number_format($summary['municipalities']) ?> Municipalit<?= $summary['municipalities'] === 1 ? 'y' : 'ies' ?></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Municipality</th>
                                    <th class="text-center">Batches</th>
                                    <th class="text-end">Total Distributed</th>
                                    <th class="text-center">Beneficiaries</th>
                                    <th class="text-center">Visits</th>
                                    <th class="text-end">Monitored</th>
                                    <th class="text-end">Survived</th>
                                    <th class="text-end">Died</th>
                                    <th class="text-center">Survival Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($municipalityOrder) > 0): ?>
                                    <?php foreach ($municipalityOrder as $muniKey):
                                        $md = $muniData[$muniKey];
                                        $rate = $md['monitored'] > 0 ? ($md['survived'] / $md['monitored'] * 100) : null;
                                        $rateColor = $rate === null ? '#6c757d' : ($rate >= 80 ? '#28a745' : ($rate >= 60 ? '#d39e00' : '#dc3545'));
                                        $rateClass = $rate === null ? 'rate-none' : ($rate >= 80 ? 'rate-high' : ($rate >= 60 ? 'rate-mid' : 'rate-low'));
                                        $rateLabel = $rate === null ? 'No data' : ($rate >= 80 ? 'High' : ($rate >= 60 ? 'Moderate' : 'Low'));
                                    ?>
                                    <tr class="muni-row" data-muni="<?= htmlspecialchars($muniKey, ENT_QUOTES) ?>" onclick="showMuniDetails(this)">
                                        <td>
                                            <strong class="text-dark"><?= htmlspecialchars($muniKey) ?></strong>
                                            <?php if (!empty($md['province'])): ?>
                                                <br><small class="text-muted"><?= htmlspecialchars($md['province']) ?></small>
                                            <?php endif; ?>
                                            <div class="muni-hint"><i class="bi bi-mouse"></i> Click for batch details</div>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill" style="background-color: #d8f3dc; color: #1b4332; border: 1px solid #b7e4c7;"><?= count($md['batches']) ?> batch<?= count($md['batches']) === 1 ? '' : 'es' ?></span>
                                        </td>
                                        <td class="text-end"><?= number_format($md['distributed']) ?></td>
                                        <td class="text-center fw-semibold"><?= number_format(count($md['farmers'])) ?></td>
                                        <td class="text-center"><?= number_format($md['visits']) ?></td>
                                        <td class="text-end fw-semibold"><?= number_format($md['monitored']) ?></td>
                                        <td class="text-end fw-bold text-success"><?= number_format($md['survived']) ?></td>
                                        <td class="text-end fw-semibold text-danger"><?= number_format($md['died']) ?></td>
                                        <td class="text-center">
                                            <span class="rate-display" style="color: <?= $rateColor ?>;"><?= $rate !== null ? number_format($rate, 1) . '%' : 'N/A' ?></span>
                                            <?php if ($rate !== null): ?>
                                                <br><span class="rate-pill <?= $rateClass ?>"><?= $rateLabel ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="9" class="text-center py-5 text-muted">
                                            <i class="bi bi-clipboard-data" style="font-size: 2.5rem; display: block; margin-bottom: 12px; opacity: .4;"></i>
                                            No survival rate data found<?= $hasAnyFilter ? ' for the selected filters' : '' ?>.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<div class="modal fade" id="muniModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header" style="background: linear-gradient(135deg, #1b4332, #2d6a4f); color: #fff;">
                <div>
                    <h5 class="modal-title fw-bold" id="mTitle"></h5>
                    <div class="small opacity-75" id="mProvince"></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="mRate"></div>
                <div class="text-center mb-1"><button type="button" id="mBackBtn" class="btn-back-overall" onclick="selectBatch(null)" hidden>&lsaquo; Back to Overall</button></div>
                <h6 class="fw-bold text-dark mb-1"><i class="bi bi-people me-2"></i>Beneficiaries &amp; Batches</h6>
                <div class="text-muted small mb-3">Click a batch below to view that beneficiary's survival rate for it</div>
                <div id="mFarmers"></div>
            </div>
        </div>
    </div>
</div>

<script src="?__asset=bs.js"></script>
<script>window.bootstrap || document.write('<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"><\/script>');</script>
<script>
const MUNI_DATA = <?= $modalDataJson ?>;

function esc(s) {
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
}
function rateColor(r) {
    if (r === null || r === undefined) return '#6c757d';
    const v = +r;
    return v >= 80 ? '#28a745' : (v >= 60 ? '#d39e00' : '#dc3545');
}
function rateClass(r) {
    if (r === null || r === undefined) return 'rate-none';
    const v = +r;
    return v >= 80 ? 'rate-high' : (v >= 60 ? 'rate-mid' : 'rate-low');
}
function rateWord(r) {
    if (r === null || r === undefined) return '';
    const v = +r;
    return v >= 80 ? 'High' : (v >= 60 ? 'Moderate' : 'Low');
}
function fmtRate(r) {
    return (r === null || r === undefined) ? 'N/A' : (+r).toFixed(1) + '%';
}
function fmtNumber(n) {
    return (n || 0).toLocaleString();
}
function fmtDate(s) {
    if (!s || s === '0000-00-00') return '<span class="text-muted fst-italic">N/A</span>';
    const dt = new Date(String(s) + 'T00:00:00');
    return dt.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
}
function stat(label, value, color) {
    return '<div class="modal-stat"><div class="label">' + label + '</div><div class="value" style="color:' + color + ';">' + value + '</div></div>';
}
function renderRateRing(rate, monitored, label) {
    const r = 54;
    const CIRC = 2 * Math.PI * r;
    const valid = (rate !== null && rate !== undefined);
    const pct = valid ? Math.max(0, Math.min(100, +rate)) : 0;
    const color = rateColor(rate);
    const offset = CIRC * (1 - pct / 100);
    return '<div class="modal-muni-rate">' +
        '<div class="rate-label">' + esc(label || 'Overall Survival Rate') + '</div>' +
        '<div class="rate-ring-wrap">' +
            '<svg class="rate-ring" viewBox="0 0 140 140" width="150" height="150" aria-hidden="true">' +
                '<circle class="rate-ring-bg" cx="70" cy="70" r="' + r + '"></circle>' +
                '<circle class="rate-ring-fg" cx="70" cy="70" r="' + r + '" stroke="' + color + '" ' +
                    'stroke-dasharray="' + CIRC.toFixed(2) + '" stroke-dashoffset="' + offset.toFixed(2) + '"></circle>' +
            '</svg>' +
            '<div class="rate-ring-center" style="color:' + color + ';">' + fmtRate(rate) + '</div>' +
        '</div>' +
        (monitored > 0 ? '<div class="rate-sub">Based on ' + fmtNumber(monitored) + ' monitored seedlings</div>' : '') +
    '</div>';
}
function renderFarmers(list) {
    if (!list || list.length === 0) {
        return '<p class="text-muted mb-0">No beneficiary records for this municipality under the current filters.</p>';
    }
    let rows = '';
    list.forEach(function (f) {
        const chips = (f.batches && f.batches.length)
            ? f.batches.map(function (b) {
                return '<button type="button" class="batch-chip" data-fid="' + esc(f.fid) + '" data-batch="' + esc(b.label) + '" onclick="selectBatch(this.dataset.batch, this.dataset.fid)">' +
                    '<span class="bc-label">' + esc(b.label) + '</span>' +
                    '<span class="bc-rate" style="color:' + rateColor(b.rate) + ';">' + fmtRate(b.rate) + '</span>' +
                '</button>';
              }).join('')
            : '<span class="f-meta">No batches</span>';
        rows += '<div class="farmer-item">' +
            '<div><span class="f-name">' + esc(f.name) + '</span>' +
                '<span class="f-meta">' + (f.barangay ? '&bull; ' + esc(f.barangay) : '') + '</span></div>' +
            '<div class="f-batches">' + chips + '</div>' +
        '</div>';
    });
    return rows;
}
let activeMuni = null;
function showMuniDetails(el) {
    activeMuni = el.getAttribute('data-muni');
    const d = MUNI_DATA[activeMuni] || null;
    document.getElementById('mTitle').textContent = activeMuni;
    document.getElementById('mProvince').textContent = (d && d.province) ? d.province : '';
    const rateEl = document.getElementById('mRate');
    const farmerEl = document.getElementById('mFarmers');
    if (!d) {
        rateEl.innerHTML = '';
        farmerEl.innerHTML = '<p class="text-muted mb-0">No detailed data available for this municipality.</p>';
    } else {
        rateEl.innerHTML = renderRateRing(d.overall_rate, d.summary.monitored, 'Overall Municipal Survival Rate');
        farmerEl.innerHTML = renderFarmers(d.farmers);
    }
    new bootstrap.Modal(document.getElementById('muniModal')).show();
    document.getElementById('mBackBtn').hidden = true;
}
function selectBatch(label, fid) {
    const d = MUNI_DATA[activeMuni];
    if (!d) return;
    const backBtn = document.getElementById('mBackBtn');
    const chips = document.querySelectorAll('#mFarmers .batch-chip');
    if (!label) {
        document.getElementById('mRate').innerHTML = renderRateRing(
            d.overall_rate,
            d.summary.monitored,
            'Overall Municipal Survival Rate'
        );
        backBtn.hidden = true;
        chips.forEach(function (c) { c.classList.remove('active'); });
        return;
    }
    let farmer = null;
    for (let i = 0; i < (d.farmers || []).length; i++) {
        if (String(d.farmers[i].fid) === String(fid)) { farmer = d.farmers[i]; break; }
    }
    let fb = null;
    if (farmer && farmer.batches) {
        for (let j = 0; j < farmer.batches.length; j++) {
            if (farmer.batches[j].label === label) { fb = farmer.batches[j]; break; }
        }
    }
    const rate = fb ? fb.rate : null;
    const monitored = fb ? fb.monitored : 0;
    const ringLabel = farmer ? (farmer.name + ' \u2014 ' + label) : (label + ' \u2014 Survival Rate');
    document.getElementById('mRate').innerHTML = renderRateRing(rate, monitored, ringLabel);
    chips.forEach(function (c) {
        const same = c.getAttribute('data-fid') === String(fid) && c.getAttribute('data-batch') === label;
        c.classList.toggle('active', same);
    });
    backBtn.hidden = false;
}

function toggleSidebar() {
    const sidebar = document.querySelector('.sidebar');
    const toggle = document.querySelector('.mobile-sidebar-toggle');
    if (!sidebar || !toggle) return;
    const isOpen = sidebar.classList.toggle('show');
    toggle.setAttribute('aria-expanded', String(isOpen));
}
document.querySelectorAll('.nav-menu a').forEach((link) => {
    link.addEventListener('click', () => {
        if (window.innerWidth < 992) {
            document.querySelector('.sidebar')?.classList.remove('show');
            document.querySelector('.mobile-sidebar-toggle')?.setAttribute('aria-expanded', 'false');
        }
    });
});
</script>
</body>
</html>
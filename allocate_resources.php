<?php
session_start();
require_once '../database/db_connect.php';
require_once 'nav_badges.php';


if (!isset($_SESSION['technician_id'])) {
    header("Location: ../login.php");
    exit();
}

$current_tech_id = $_SESSION['technician_id'];
$pendingScheduleCount = getPendingScheduleCount($pdo, (int)$current_tech_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['designate_farm_location'])) {
    $farm_location_farmer_id = isset($_POST['farm_location_farmer_id']) ? (int)$_POST['farm_location_farmer_id'] : 0;
    $farm_latitude = isset($_POST['farm_latitude']) ? trim($_POST['farm_latitude']) : '';
    $farm_longitude = isset($_POST['farm_longitude']) ? trim($_POST['farm_longitude']) : '';

    if ($farm_location_farmer_id > 0 && $farm_latitude !== '' && $farm_longitude !== '') {
        $lat = filter_var($farm_latitude, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($farm_longitude, FILTER_VALIDATE_FLOAT);

        if ($lat !== false && $lng !== false
            && $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
            try {
                $checkStmt = $pdo->prepare("SELECT f.farmer_id FROM farmers f WHERE f.farmer_id = ?
                    AND (f.technician_id = ? OR EXISTS (SELECT 1 FROM farmer_allocations fa
                         WHERE fa.farmer_id = f.farmer_id AND fa.technician_id = ?))");
                $checkStmt->execute([$farm_location_farmer_id, $current_tech_id, $current_tech_id]);

                if ($checkStmt->fetch()) {
                    $updateStmt = $pdo->prepare("UPDATE farmers SET latitude = ?, longitude = ? WHERE farmer_id = ?");
                    $updateStmt->execute([$lat, $lng, $farm_location_farmer_id]);
                    header("Location: allocate_resources.php?farm_location=success");
                    exit();
                }
            } catch (PDOException $e) {
                header("Location: allocate_resources.php?farm_location=error");
                exit();
            }
        }
    }

    header("Location: allocate_resources.php?farm_location=invalid");
    exit();
}

try {
    // Split stock (seedling vs seednut pools) - used by the Distribution form below,
    // so the technician can pick the right item type with an accurate stock count.
    $stmtSplitStock = $pdo->prepare("
        SELECT sd.seedling_id, sd.seedling_qty, cs.seedling_name, cs.variety
        FROM seedling_distribution sd
        JOIN coconut_seedlings cs ON sd.seedling_id = cs.seedling_id
        WHERE sd.technician_id = ? AND sd.seedling_qty > 0
    ");
    $stmtSplitStock->execute([$current_tech_id]);
    $my_split_stock = $stmtSplitStock->fetchAll();

    $distributionStock = [];
    foreach ($my_split_stock as $s) {
        $sid = $s['seedling_id'];
        if (!isset($distributionStock[$sid])) {
            $distributionStock[$sid] = [
                'seedling_id' => $sid,
                'seedling_name' => $s['seedling_name'],
                'variety' => $s['variety'],
                'seedling_qty' => 0
            ];
        }
        $distributionStock[$sid]['seedling_qty'] += (int)$s['seedling_qty'];
    }

    // Inventory panel data. Built from the SAME seedling_qty / seednut_qty figures
    // the allocation form uses, so the two can never disagree. (The old panel read
    // the legacy `quantity` column, which is not kept in sync with the two pools -
    // that is what showed 1200 here while the form only allowed 500.)
    $stockGrouped = [];
    foreach ($distributionStock as $sid => $d) {
        $stockGrouped[$sid] = [
            'seedling_id'   => $d['seedling_id'],
            'seedling_name' => $d['seedling_name'],
            'variety'       => $d['variety'],
            'seedling_qty'  => (int)$d['seedling_qty'],
            'quantity'      => (int)$d['seedling_qty'],
        ];
    }

    // One distributable line per variety AND per item pool, so the form can show
    // an input for every variety the technician actually holds instead of a
    // generic "pick a variety" dropdown. Only pools with stock are listed.
    $allocationRows = [];
    foreach ($distributionStock as $s) {
        foreach ([
            ['type' => 'seedling', 'label' => 'Seedling', 'stock' => (int)$s['seedling_qty']],
        ] as $pool) {
            if ($pool['stock'] <= 0) {
                continue;
            }
            $allocationRows[] = [
                'key'          => ((int)$s['seedling_id']) . '|' . $pool['type'],
                'seedling_id'  => (int)$s['seedling_id'],
                'item_type'    => $pool['type'],
                'item_label'   => $pool['label'],
                'seedling_name'=> (string)$s['seedling_name'],
                'variety'      => (string)$s['variety'],
                'stock'        => $pool['stock'],
            ];
        }
    }
    usort($allocationRows, static function (array $a, array $b): int {
        return [$a['seedling_name'], $a['item_label']] <=> [$b['seedling_name'], $b['item_label']];
    });

    // Catalog for the variety dropdowns in each farmer's allocation modal.
    // Serialized once so the dropdowns are built from these same server-side
    // stock figures instead of a second, hand-kept list.
    $allocationCatalog = [];
    foreach ($allocationRows as $row) {
        $name = (string)$row['seedling_name'];
        $variety = (string)$row['variety'];
        $label = ($variety !== '' && strcasecmp($variety, $name) !== 0)
            ? $name . ' — ' . $variety
            : $name;
        $allocationCatalog[] = [
            'key'         => $row['key'],
            'seedling_id' => (int)$row['seedling_id'],
            'label'       => $label,
            'type'        => $row['item_label'],
            'stock'       => (int)$row['stock'],
        ];
    }

    $municipalityStmt = $pdo->prepare("SELECT DISTINCT municipality FROM technician_municipalities WHERE technician_id = ? ORDER BY municipality ASC");
    $municipalityStmt->execute([$current_tech_id]);
    $assignedMunicipalities = $municipalityStmt->fetchAll(PDO::FETCH_COLUMN);

    /* One spelling-proof key for places, so "Poblacion", "poblacion " and
     * "POBLACION" count as the same barangay everywhere on this page. */
    $normalizePlace = function ($value): string {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$value)), 'UTF-8');
    };

    /* The pickers have to offer the same beneficiaries the Beneficiary List shows
     * for a place. Matching farmers.technician_id alone, and municipalities by
     * exact text, left out beneficiaries in the technician's assigned
     * municipalities, so a barangay listed fewer people here than there. */
    $assignedKeys = [];
    foreach ($assignedMunicipalities as $assignedName) {
        $assignedKeys[$normalizePlace($assignedName)] = trim((string)$assignedName);
    }
    $assignedKeyList = array_keys($assignedKeys);
    $assignedPlaceholders = !empty($assignedKeyList) ? implode(',', array_fill(0, count($assignedKeyList), '?')) : '';

    /* Only offer beneficiaries this technician is actually authorized to distribute
     * to (farmers.technician_id = current technician). Offering farmers matched only
     * by municipality let the technician tick people that process_allocation.php
     * then rejected with "You are not authorized to distribute to one or more
     * selected beneficiaries." */
    $farmerWhere = "f.technician_id = ?";
    $farmerParams = [$current_tech_id, $current_tech_id];

    $stmtFarmers = $pdo->prepare("
        SELECT f.farmer_id, f.first_name, f.last_name, f.barangay, f.municipality, f.province,
               f.latitude, f.longitude,
               fb.batch_id, fb.batch_label
        FROM farmers f
        LEFT JOIN farmer_batches fb
               ON fb.farmer_id = f.farmer_id
              AND fb.technician_id = ?
              AND fb.status = 'Open'
        WHERE $farmerWhere
        ORDER BY f.last_name ASC
    ");
    $stmtFarmers->execute($farmerParams);
    $farmers = $stmtFarmers->fetchAll();

    $farmersByMunicipality = [];
    $beneficiaryTotals = []; // municipality => normalized barangay => everyone listed there
    $seenFarmerIds = [];
    foreach ($farmers as $farmer) {
        if (isset($seenFarmerIds[$farmer['farmer_id']])) {
            continue;
        }
        $seenFarmerIds[$farmer['farmer_id']] = true;
        $municipality = trim((string)($farmer['municipality'] ?? '')) ?: 'Unassigned';
        // File the farmer under the assigned municipality's own spelling.
        $municipalityKey = $normalizePlace($municipality);
        if (isset($assignedKeys[$municipalityKey])) {
            $municipality = $assignedKeys[$municipalityKey];
        }
        $farmer['barangay'] = trim((string)($farmer['barangay'] ?? ''));
        $farmersByMunicipality[$municipality][] = $farmer;

        $barangayKey = $normalizePlace($farmer['barangay']);
        $beneficiaryTotals[$municipality][$barangayKey] = ($beneficiaryTotals[$municipality][$barangayKey] ?? 0) + 1;
    }
    uksort($farmersByMunicipality, 'strnatcasecmp');
    foreach ($farmersByMunicipality as &$municipalityFarmers) {
        usort($municipalityFarmers, static function (array $firstFarmer, array $secondFarmer): int {
            $firstName = trim($firstFarmer['last_name'] . ' ' . $firstFarmer['first_name']);
            $secondName = trim($secondFarmer['last_name'] . ' ' . $secondFarmer['first_name']);
            return strnatcasecmp($firstName, $secondName);
        });
    }
    unset($municipalityFarmers);

    $distributedFarmersByMunicipality = [];
    if (!empty($assignedKeyList)) {
        $distributedFarmersStmt = $pdo->prepare("SELECT DISTINCT f.farmer_id, f.first_name, f.last_name, f.house_no, f.barangay, f.municipality, f.province, f.latitude, f.longitude
            FROM farmers f
            INNER JOIN farmer_allocations fa ON fa.farmer_id = f.farmer_id AND fa.technician_id = ?
            WHERE (f.technician_id = ? OR LOWER(TRIM(f.municipality)) IN ($assignedPlaceholders))
              AND LOWER(TRIM(f.municipality)) IN ($assignedPlaceholders)
            ORDER BY f.municipality ASC, f.last_name ASC");

        $distributedFarmersParams = array_merge([$current_tech_id, $current_tech_id], $assignedKeyList, $assignedKeyList);
        $distributedFarmersStmt->execute($distributedFarmersParams);
        $distributedFarmers = $distributedFarmersStmt->fetchAll();

        $seenDistributedIds = [];
        foreach ($distributedFarmers as $farmer) {
            if (isset($seenDistributedIds[$farmer['farmer_id']])) {
                continue;
            }
            $seenDistributedIds[$farmer['farmer_id']] = true;
            $municipality = $assignedKeys[$normalizePlace($farmer['municipality'] ?? '')] ?? (trim((string)($farmer['municipality'] ?? '')) ?: 'Unassigned');
            $farmer['barangay'] = trim((string)($farmer['barangay'] ?? ''));
            $distributedFarmersByMunicipality[$municipality][] = $farmer;
        }
    }

} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}
        $technicianStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
        $technicianStmt->execute([$current_tech_id]);
        $full_name = $technicianStmt->fetchColumn() ?: 'Technician';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Allocate Resources | PCA</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style id="base-styles">
/* ============================================================
   Embedded base styles (replaces the Bootstrap stylesheet).
   Only the rules this page actually uses are included.
   ============================================================ */
*, *::before, *::after { box-sizing: border-box; }
html { -webkit-text-size-adjust: 100%; }
body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; background-color: #fff; -webkit-tap-highlight-color: transparent; }
[hidden] { display: none !important; }
h1, h2, h3, h4, h5, h6, .h2 { margin-top: 0; margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
h1.h2, h2.h2, .h2 { font-size: calc(1.325rem + .9vw); }
h4 { font-size: calc(1.275rem + .3vw); }
h5 { font-size: 1.25rem; }
h6 { font-size: 1rem; }
@media (min-width: 1200px) { h1.h2, h2.h2, .h2 { font-size: 2rem; } h4 { font-size: 1.5rem; } }
p { margin-top: 0; margin-bottom: 1rem; }
ul { padding-left: 2rem; margin-top: 0; margin-bottom: 1rem; }
b, strong { font-weight: bolder; }
small, .small { font-size: .875em; }
a { color: #0d6efd; text-decoration: underline; }
a:hover { color: #0a58ca; }
img, svg { vertical-align: middle; }
label { display: inline-block; }
button, input, select, textarea { margin: 0; font-family: inherit; font-size: inherit; line-height: inherit; }
button { border-radius: 0; }
button:focus:not(:focus-visible) { outline: 0; }
button:not(:disabled) { cursor: pointer; }
table { caption-side: bottom; border-collapse: collapse; }
th { text-align: inherit; }
thead, tbody, tr, td, th { border-color: inherit; border-style: solid; border-width: 0; }

/* Icons (inline SVG) */
.bi { display: inline-block; width: 1em; height: 1em; fill: currentColor; vertical-align: -.125em; }

/* Layout grid */
.container-fluid { width: 100%; padding-right: .75rem; padding-left: .75rem; margin-right: auto; margin-left: auto; }
.row { --gx: 1.5rem; --gy: 0; display: flex; flex-wrap: wrap; margin-top: calc(-1 * var(--gy)); margin-right: calc(-.5 * var(--gx)); margin-left: calc(-.5 * var(--gx)); }
.row > * { flex-shrink: 0; width: 100%; max-width: 100%; padding-right: calc(var(--gx) * .5); padding-left: calc(var(--gx) * .5); margin-top: var(--gy); }
.g-3 { --gx: 1rem; --gy: 1rem; }
.col-12 { flex: 0 0 auto; width: 100%; }
@media (min-width: 768px) {
    .col-md-3 { flex: 0 0 auto; width: 25%; }
    .col-md-9 { flex: 0 0 auto; width: 75%; }
}
@media (min-width: 992px) {
    .col-lg-4 { flex: 0 0 auto; width: 33.33333333%; }
    .col-lg-8 { flex: 0 0 auto; width: 66.66666667%; }
}

/* Utilities */
.d-none { display: none !important; }
.d-flex { display: flex !important; }
.d-grid { display: grid !important; }
.flex-column { flex-direction: column !important; }
.flex-grow-1 { flex-grow: 1 !important; }
.justify-content-end { justify-content: flex-end !important; }
.justify-content-between { justify-content: space-between !important; }
.align-items-start { align-items: flex-start !important; }
.align-items-center { align-items: center !important; }
.align-items-end { align-items: flex-end !important; }
.align-middle { vertical-align: middle !important; }
.align-baseline { vertical-align: baseline !important; }
.w-100 { width: 100% !important; }
.gap-2 { gap: .5rem !important; }
.gap-3 { gap: 1rem !important; }
.m-0 { margin: 0 !important; }
.mb-0 { margin-bottom: 0 !important; }
.mb-1 { margin-bottom: .25rem !important; }
.mb-2 { margin-bottom: .5rem !important; }
.mb-3 { margin-bottom: 1rem !important; }
.mb-4 { margin-bottom: 1.5rem !important; }
.mt-2 { margin-top: .5rem !important; }
.mt-3 { margin-top: 1rem !important; }
.me-1 { margin-right: .25rem !important; }
.me-2 { margin-right: .5rem !important; }
.ms-2 { margin-left: .5rem !important; }
.p-0 { padding: 0 !important; }
.p-3 { padding: 1rem !important; }
.p-4 { padding: 1.5rem !important; }
.pb-2 { padding-bottom: .5rem !important; }
.ps-4 { padding-left: 1.5rem !important; }
.py-3 { padding-top: 1rem !important; padding-bottom: 1rem !important; }
.py-5 { padding-top: 3rem !important; padding-bottom: 3rem !important; }
.fw-normal { font-weight: 400 !important; }
.fw-semibold { font-weight: 600 !important; }
.fw-bold { font-weight: 700 !important; }
.text-start { text-align: left !important; }
.text-end { text-align: right !important; }
.text-center { text-align: center !important; }
.text-uppercase { text-transform: uppercase !important; }
.text-white { color: #fff !important; }
.text-dark { color: #212529 !important; }
.text-muted { color: #6c757d !important; }
.text-success { color: #198754 !important; }
.text-danger { color: #dc3545 !important; }
.text-warning { color: #ffc107 !important; }
.bg-white { background-color: #fff !important; }
.bg-light { background-color: #f8f9fa !important; }
.bg-secondary { background-color: #6c757d !important; }
.bg-success { background-color: #198754 !important; }
.bg-warning { background-color: #ffc107 !important; }
.border { border: 1px solid #dee2e6 !important; }
.border-0 { border: 0 !important; }
.border-bottom { border-bottom: 1px solid #dee2e6 !important; }
.rounded { border-radius: .375rem !important; }
.shadow-sm { box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .075) !important; }
.list-unstyled { padding-left: 0; list-style: none; }

/* Card */
.card { position: relative; display: flex; flex-direction: column; min-width: 0; word-wrap: break-word; background-color: #fff; background-clip: border-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .375rem; }
.card-body { flex: 1 1 auto; padding: 1rem; }

/* Alerts */
.alert { position: relative; padding: 1rem; margin-bottom: 1rem; border: 1px solid transparent; border-radius: .375rem; }
.alert-success { color: #0f5132; background-color: #d1e7dd; border-color: #badbcc; }
.alert-danger { color: #58151c; background-color: #f8d7da; border-color: #f1aeb5; }
.alert-warning { color: #664d03; background-color: #fff3cd; border-color: #ffecb5; }
.alert-info { color: #055160; background-color: #cff4fc; border-color: #b6effb; }
.alert-secondary { color: #41464b; background-color: #e2e3e5; border-color: #d3d6d8; }

/* Badge */
.badge { display: inline-block; padding: .35em .65em; font-size: .75em; font-weight: 700; line-height: 1; color: #fff; text-align: center; white-space: nowrap; vertical-align: baseline; border-radius: .375rem; }

/* Forms */
.form-label { margin-bottom: .5rem; }
.form-control, .form-select {
    display: block; width: 100%; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5;
    color: #212529; background-color: #fff; background-clip: padding-box; border: 1px solid #dee2e6; border-radius: .375rem;
    appearance: none; transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
}
.form-control:focus, .form-select:focus { color: #212529; background-color: #fff; border-color: #86b7fe; outline: 0; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25); }
.form-control::placeholder { color: rgba(33, 37, 41, .75); opacity: 1; }
.form-control:disabled, .form-select:disabled { background-color: #e9ecef; }
.form-control-sm { min-height: calc(1.5em + .5rem + 2px); padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.form-select {
    padding-right: 2.25rem;
    background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
    background-repeat: no-repeat; background-position: right .75rem center; background-size: 16px 12px;
}
.form-select-lg { padding-top: .5rem; padding-bottom: .5rem; padding-left: 1rem; font-size: 1.25rem; border-radius: .5rem; }
.form-check-input {
    width: 1em; height: 1em; margin-top: .25em; vertical-align: top; background-color: #fff; background-repeat: no-repeat;
    background-position: center; background-size: contain; border: 1px solid rgba(0, 0, 0, .25); appearance: none; print-color-adjust: exact;
}
.form-check-input[type="checkbox"] { border-radius: .25em; }
.form-check-input:focus { border-color: #86b7fe; outline: 0; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25); }
.form-check-input:checked { background-color: #0d6efd; border-color: #0d6efd; }
.form-check-input[type="checkbox"]:checked { background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3e%3cpath fill='none' stroke='%23fff' stroke-linecap='round' stroke-linejoin='round' stroke-width='3' d='m6 10 3 3 6-6'/%3e%3c/svg%3e"); }
.form-control.is-invalid, .form-select.is-invalid { border-color: #dc3545; }
.form-control.is-invalid:focus, .form-select.is-invalid:focus { border-color: #dc3545; box-shadow: 0 0 0 .25rem rgba(220, 53, 69, .25); }

.input-group { position: relative; display: flex; flex-wrap: wrap; align-items: stretch; width: 100%; }
.input-group > .form-control { position: relative; flex: 1 1 auto; width: 1%; min-width: 0; }
.input-group > .btn { position: relative; z-index: 2; }
.input-group > .btn:focus-visible, .input-group > .form-control:focus { z-index: 5; }
.input-group > :not(:last-child) { border-top-right-radius: 0; border-bottom-right-radius: 0; }
.input-group > :not(:first-child) { margin-left: -1px; border-top-left-radius: 0; border-bottom-left-radius: 0; }
.input-group-sm > .form-control, .input-group-sm > .btn { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.input-group-sm > :not(:last-child) { border-top-right-radius: 0; border-bottom-right-radius: 0; }
.input-group-sm > :not(:first-child) { border-top-left-radius: 0; border-bottom-left-radius: 0; }

/* Buttons */
.btn {
    --btn-color: #212529; --btn-bg: transparent; --btn-border: transparent;
    --btn-hover-color: var(--btn-color); --btn-hover-bg: var(--btn-bg); --btn-hover-border: var(--btn-border);
    --btn-active-bg: var(--btn-hover-bg); --btn-active-border: var(--btn-hover-border); --btn-focus: rgba(0, 0, 0, .25);
    display: inline-block; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5;
    color: var(--btn-color); text-align: center; text-decoration: none; vertical-align: middle; user-select: none;
    background-color: var(--btn-bg); border: 1px solid var(--btn-border); border-radius: .375rem;
    transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out, box-shadow .15s ease-in-out;
}
.btn:hover { color: var(--btn-hover-color); background-color: var(--btn-hover-bg); border-color: var(--btn-hover-border); }
.btn:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem var(--btn-focus); }
.btn:active { color: var(--btn-hover-color); background-color: var(--btn-active-bg); border-color: var(--btn-active-border); }
.btn:disabled { pointer-events: none; opacity: .65; }
.btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.btn-lg { padding: .5rem 1rem; font-size: 1.25rem; border-radius: .5rem; }
.btn-success { --btn-color: #fff; --btn-bg: #198754; --btn-border: #198754; --btn-hover-bg: #157347; --btn-hover-border: #146c43; --btn-active-bg: #146c43; --btn-active-border: #13653f; --btn-focus: rgba(60, 153, 110, .5); }
.btn-secondary { --btn-color: #fff; --btn-bg: #6c757d; --btn-border: #6c757d; --btn-hover-bg: #5c636a; --btn-hover-border: #565e64; --btn-active-bg: #565e64; --btn-active-border: #51585e; --btn-focus: rgba(130, 138, 145, .5); }
.btn-outline-success { --btn-color: #198754; --btn-border: #198754; --btn-hover-color: #fff; --btn-hover-bg: #198754; --btn-hover-border: #198754; --btn-focus: rgba(25, 135, 84, .5); }
.btn-outline-secondary { --btn-color: #6c757d; --btn-border: #6c757d; --btn-hover-color: #fff; --btn-hover-bg: #6c757d; --btn-hover-border: #6c757d; --btn-focus: rgba(108, 117, 125, .5); }
.btn-outline-danger { --btn-color: #dc3545; --btn-border: #dc3545; --btn-hover-color: #fff; --btn-hover-bg: #dc3545; --btn-hover-border: #dc3545; --btn-focus: rgba(220, 53, 69, .5); }
.btn-link { --btn-color: #0d6efd; --btn-hover-color: #0a58ca; --btn-focus: rgba(49, 132, 253, .5); text-decoration: underline; }
.btn-close {
    box-sizing: content-box; width: 1em; height: 1em; padding: .25em; color: #000; border: 0; border-radius: .375rem; opacity: .5;
    background: transparent url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23000'%3e%3cpath d='M.293.293a1 1 0 0 1 1.414 0L8 6.586 14.293.293a1 1 0 1 1 1.414 1.414L9.414 8l6.293 6.293a1 1 0 0 1-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 0 1-1.414-1.414L6.586 8 .293 1.707a1 1 0 0 1 0-1.414z'/%3e%3c/svg%3e") center / 1em auto no-repeat;
}
.btn-close:hover { opacity: .75; }
.btn-close:focus-visible { outline: 0; opacity: 1; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25); }
.btn-close-white { filter: invert(1) grayscale(100%) brightness(200%); }

/* Tables */
.table { width: 100%; margin-bottom: 1rem; vertical-align: top; border-color: #dee2e6; }
.table > :not(caption) > * > * { padding: .5rem; background-color: transparent; border-bottom-width: 1px; }
.table > tbody { vertical-align: inherit; }
.table > thead { vertical-align: bottom; }
.table-sm > :not(caption) > * > * { padding: .25rem; }
.table-light > :not(caption) > * > * { color: #000; background-color: #f8f9fa; border-color: #dfe0e1; }
.table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }

/* List group (beneficiary list in the map section) */
.list-group { display: flex; flex-direction: column; padding-left: 0; margin-bottom: 0; border-radius: .375rem; }
.list-group-item { position: relative; display: block; padding: .5rem 1rem; color: #212529; text-decoration: none; background-color: #fff; border: 1px solid rgba(0, 0, 0, .175); }
.list-group-item:first-child { border-top-left-radius: inherit; border-top-right-radius: inherit; }
.list-group-item:last-child { border-bottom-right-radius: inherit; border-bottom-left-radius: inherit; }
.list-group-item + .list-group-item { border-top-width: 0; }

/* Spinner */
.spinner-border { display: inline-block; width: 2rem; height: 2rem; vertical-align: -.125em; border: .25em solid currentColor; border-right-color: transparent; border-radius: 50%; animation: spinner-border .75s linear infinite; }
.spinner-border-sm { width: 1rem; height: 1rem; border-width: .2em; }
@keyframes spinner-border { to { transform: rotate(360deg); } }

/* Dropdown (Select Beneficiaries) */
.dropdown { position: relative; }
#farmerDropdownToggle { padding-right: 2.25rem; }
.dropdown-menu { position: absolute; top: 100%; left: 0; z-index: 1000; display: none; min-width: 10rem; margin: .125rem 0 0; padding: .5rem 0; font-size: 1rem; color: #212529; text-align: left; list-style: none; background-color: #fff; background-clip: padding-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .375rem; }
.dropdown-menu.show { display: block; }

/* Modal */
.fade { transition: opacity .15s linear; }
.fade:not(.show) { opacity: 0; }
body.modal-open { overflow: hidden; }
.modal { position: fixed; top: 0; left: 0; z-index: 1055; display: none; width: 100%; height: 100%; overflow-x: hidden; overflow-y: auto; outline: 0; }
.modal-dialog { position: relative; width: auto; margin: .5rem; pointer-events: none; }
.modal.fade .modal-dialog { transition: transform .3s ease-out; transform: translate(0, -50px); }
.modal.show .modal-dialog { transform: none; }
.modal-dialog-scrollable { height: calc(100% - 1rem); }
.modal-dialog-scrollable .modal-content { max-height: 100%; overflow: hidden; }
.modal-dialog-scrollable .modal-body { overflow-y: auto; }
.modal-dialog-centered { display: flex; align-items: center; min-height: calc(100% - 1rem); }
.modal-content { position: relative; display: flex; flex-direction: column; width: 100%; pointer-events: auto; background-color: #fff; background-clip: padding-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .5rem; outline: 0; }
.modal-backdrop { position: fixed; top: 0; left: 0; z-index: 1050; width: 100vw; height: 100vh; background-color: #000; }
.modal-backdrop.fade { opacity: 0; }
.modal-backdrop.show { opacity: .5; }
.modal-header { display: flex; flex-shrink: 0; align-items: center; padding: 1rem; border-bottom: 1px solid #dee2e6; border-top-left-radius: calc(.5rem - 1px); border-top-right-radius: calc(.5rem - 1px); }
.modal-header .btn-close { padding: .5rem; margin: -.5rem -.5rem -.5rem auto; }
.modal-title { margin-bottom: 0; line-height: 1.5; }
.modal-body { position: relative; flex: 1 1 auto; padding: 1rem; }
.modal-footer { display: flex; flex-shrink: 0; flex-wrap: wrap; align-items: center; justify-content: flex-end; padding: .75rem; border-top: 1px solid #dee2e6; border-bottom-right-radius: calc(.5rem - 1px); border-bottom-left-radius: calc(.5rem - 1px); }
.modal-footer > * { margin: .25rem; }
@media (min-width: 576px) {
    .modal-dialog { max-width: 500px; margin: 1.75rem auto; }
    .modal-dialog-scrollable { height: calc(100% - 3.5rem); }
    .modal-dialog-centered { min-height: calc(100% - 3.5rem); }
}
@media (min-width: 992px) { .modal-lg { max-width: 800px; } }
    </style>
    <link rel="stylesheet" href="technician_dashboard.css">
    <style>
.fd-panel { font-family: 'Inter', system-ui, sans-serif; font-size: 13px; color: #212529; }
.fd-panel .fd-head { font-weight: 800; font-size: 15px; color: #155724; margin-bottom: 8px; }
.fd-panel .fd-info-row { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; }
.fd-panel .fd-info-row span { color: #6c757d; flex-shrink: 0; }
.fd-panel .fd-info-row b { font-weight: 600; text-align: right; min-width: 0; }
.fd-panel .fd-sec-title { font-weight: 700; font-size: 12px; text-transform: uppercase; letter-spacing: .3px; color: #198754; border-top: 1px solid #e9ecef; margin-top: 10px; padding-top: 8px; display: flex; justify-content: space-between; align-items: center; }
.fd-panel .fd-count { color: #adb5bd; font-weight: 600; text-transform: none; letter-spacing: 0; }
.fd-panel .fd-table-wrap { max-height: 180px; overflow-y: auto; border: 1px solid #e9ecef; border-radius: 6px; margin-top: 6px; }
.fd-panel .fd-table { width: 100%; border-collapse: collapse; }
.fd-panel .fd-table th { position: sticky; top: 0; background: #f8f9fa; font-size: 11px; text-transform: uppercase; color: #6c757d; padding: 5px 6px; text-align: left; border-bottom: 1px solid #dee2e6; }
.fd-panel .fd-table td { padding: 5px 6px; border-bottom: 1px solid #f1f3f5; vertical-align: top; }
.fd-panel .fd-table tr:last-child td { border-bottom: 0; }
.fd-panel .fd-table .fd-num { text-align: right; white-space: nowrap; }
.fd-panel .fd-sub { font-size: 11px; color: #adb5bd; }
.fd-panel .fd-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; margin: 6px 0; }
.fd-panel .fd-stat { background: #f8f9fa; border: 1px solid #e9ecef; border-radius: 6px; padding: 6px 8px; text-align: center; }
.fd-panel .fd-stat-val { font-weight: 800; font-size: 14px; }
.fd-panel .fd-stat-lbl { font-size: 10px; text-transform: uppercase; letter-spacing: .3px; color: #6c757d; margin-top: 2px; }
.fd-panel .fd-stat-batch { background: #e7f6ec; border-color: #b7e0c4; }
.fd-panel .fd-stat-batch .fd-stat-val { font-size: 13px; color: #155724; }
.fd-panel .fd-stat-batch .fd-stat-sub { font-size: 10px; color: #4a6b55; margin-top: 3px; line-height: 1.35; }
.fd-panel .fd-stat-batch .fd-stat-sub .fd-na { color: #8aa694; }
.fd-panel .fd-num-col { font-variant-numeric: tabular-nums; }
.fd-panel .fd-green { color: #198754; }
.fd-panel .fd-red { color: #dc3545; }
.fd-panel .fd-warn { color: #d39e00; }
.fd-panel .fd-na { color: #adb5bd; font-style: italic; font-weight: 400; }

/* Inline records panel: the selected farmer's batches as an expandable list.
   Rendered into the page itself, not a map popup or modal. */
.fd-records-wrap { margin-top: 12px; }
.fd-records {
    background: #ffffff;
    border: 1px solid #dee2e6;
    border-radius: 10px;
    padding: 14px 16px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}
.fd-records-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
.fd-records-placeholder { color: #6c757d; font-style: italic; }

.fd-batches { display: flex; flex-direction: column; gap: 6px; margin-top: 6px; }
.fd-batch { border: 1px solid #e9ecef; border-radius: 8px; background: #ffffff; overflow: hidden; }
.fd-batch-head {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 10px;
    background: #ffffff;
    border: 0;
    padding: 9px 12px;
    text-align: left;
    font-size: 13px;
    color: #212529;
    cursor: pointer;
}
.fd-batch-head:hover { background: #f8f9fa; }
.fd-batch-head:focus { outline: 2px solid #198754; outline-offset: -2px; }
.fd-batch-label { font-weight: 700; color: #155724; white-space: nowrap; }
.fd-batch-metrics { display: flex; flex-wrap: wrap; gap: 6px; flex: 1; justify-content: flex-end; }
.fd-chip {
    font-size: 11px;
    font-weight: 600;
    background: #f1f3f5;
    color: #495057;
    border-radius: 20px;
    padding: 2px 9px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.fd-chip.fd-chip-alive { background: #e7f6ec; color: #198754; }
.fd-chip.fd-chip-dead  { background: #fdeaea; color: #dc3545; }
.fd-chip.fd-chip-rate  { background: #e8f0fd; color: #1c4e9c; }
.fd-chip.fd-chip-rate.fd-chip-warn { background: #fff6e0; color: #8a6100; }
.fd-chip.fd-chip-rate.fd-chip-bad  { background: #fdeaea; color: #dc3545; }
.fd-chip.fd-chip-na { background: #f8f9fa; color: #adb5bd; font-style: italic; font-weight: 400; }
.fd-chevron { color: #6c757d; font-size: 12px; transition: transform .15s ease; flex-shrink: 0; }
.fd-batch.is-open .fd-chevron { transform: rotate(180deg); }
.fd-batch.is-open .fd-batch-head { background: #f1f8f4; }
.fd-batch-body { border-top: 1px solid #e9ecef; padding: 10px 12px; background: #fcfdfd; }
.fd-batch-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 6px 14px; margin-bottom: 8px; }
.fd-batch-metric { display: flex; justify-content: space-between; gap: 8px; border-bottom: 1px dotted #e9ecef; padding: 3px 0; }
.fd-batch-metric span { color: #6c757d; font-size: 12px; }
.fd-batch-metric b { font-weight: 700; font-variant-numeric: tabular-nums; }
.fd-empty { color: #adb5bd; font-style: italic; padding: 10px 0; }

/* Hover card listing which farmers received a batch / variety. */
.fd-panel .fd-hover { position: relative; cursor: help; }
.fd-panel .fd-hover-val { border-bottom: 1px dotted #198754; color: #198754; font-weight: 700; }
.fd-panel .fd-tip {
    display: none; position: absolute; z-index: 30; right: 0; top: 100%; margin-top: 4px;
    min-width: 230px; max-width: 320px; max-height: 220px; overflow-y: auto; text-align: left;
    background: #ffffff; border: 1px solid #b7e0c4; border-radius: 8px; padding: 8px 10px;
    box-shadow: 0 6px 18px rgba(0,0,0,.15); font-weight: 400; white-space: normal;
}
.fd-panel .fd-hover:hover .fd-tip, .fd-panel .fd-hover:focus .fd-tip, .fd-panel .fd-hover:focus-within .fd-tip { display: block; }
.fd-panel .fd-tip-title { font-size: 11px; font-weight: 700; text-transform: uppercase; color: #198754; margin-bottom: 4px; }
.fd-panel .fd-tip-row { display: flex; justify-content: space-between; gap: 12px; padding: 2px 0; border-bottom: 1px dotted #e9ecef; font-size: 12px; }
.fd-panel .fd-tip-row:last-child { border-bottom: 0; }
.fd-panel .fd-tip-row b { font-variant-numeric: tabular-nums; }
.fd-panel .fd-stock-wrap { margin-top: 6px; border: 1px solid #e9ecef; border-radius: 6px; overflow: visible; }
.fd-panel .fd-stock-wrap .fd-table th { position: static; }
@media (max-width: 576px) {
    .fd-panel .fd-stats { grid-template-columns: repeat(2, 1fr); }
    .fd-batch-metrics { justify-content: flex-start; }
}
        .leaflet-popup-content { margin: 12px 14px; }
        .leaflet-popup-content-wrapper { border-radius: 10px; }

        .farmer-list-scroll { max-height: 320px; overflow-y: auto; }
        .farmer-list-item { cursor: pointer; }
        .farmer-list-item:hover { background-color: #f1f6f2; }
        .farmer-list-item.active { background-color: #d8f3dc; border-left: 4px solid #198754; }
        .farmer-list-item .set-location-btn { flex-shrink: 0; }
        .farmer-group-municipality { background: #e9f5ee; color: #146c43; font-weight: 700; padding: 6px 12px; border-bottom: 1px solid #cfe5d8; position: sticky; top: 0; z-index: 2; }
        .farmer-group-barangay { background: #f8f9fa; color: #6c757d; font-size: .8rem; font-weight: 600; padding: 4px 12px 4px 20px; border-bottom: 1px solid #eef0f2; }
        .farmer-list-empty { padding: 12px; color: #6c757d; font-size: .9rem; }
        /* ============================================================
           Beneficiary filter UI (Select Beneficiaries dropdown).
           Self-contained styles: none of these controls rely on
           Bootstrap utility classes. Colours come from the PCA green
           scale defined in technician_dashboard.css.
           ============================================================ */
        .filter-panel { border-bottom: 1px solid var(--pca-border); padding-bottom: 0.875rem; margin-bottom: 0.875rem; }
        .filter-field { position: relative; }

        .filter-search-input {
            display: block; width: 100%;
            padding: 0.5rem 0.75rem 0.5rem 2.25rem;
            font-family: inherit; font-size: 0.875rem; line-height: 1.45;
            color: var(--pca-text); background-color: #fff;
            border: 1px solid var(--pca-border); border-radius: 8px;
            appearance: none; transition: border-color .15s ease, box-shadow .15s ease;
        }
        .filter-search-input::placeholder { color: var(--pca-muted); opacity: 1; }
        .filter-search-input:focus { outline: 0; border-color: var(--pca-green-500); box-shadow: 0 0 0 3px rgba(78, 166, 107, .18); }
        .filter-search-icon {
            position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%);
            font-size: 0.8rem; color: var(--pca-muted); pointer-events: none;
        }

        .filter-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem; margin-top: 0.5rem; }
        @media (max-width: 420px) { .filter-grid { grid-template-columns: 1fr; } }

        .filter-select {
            display: block; width: 100%;
            padding: 0.5rem 2rem 0.5rem 0.625rem;
            font-family: inherit; font-size: 0.8125rem; line-height: 1.45;
            color: var(--pca-text); background-color: #fff;
            border: 1px solid var(--pca-border); border-radius: 8px;
            appearance: none; cursor: pointer;
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%2364748b'%3e%3cpath fill-rule='evenodd' d='M4.22 6.22a.75.75 0 0 1 1.06 0L8 8.94l2.72-2.72a.75.75 0 1 1 1.06 1.06l-3.25 3.25a.75.75 0 0 1-1.06 0L4.22 7.28a.75.75 0 0 1 0-1.06Z'/%3e%3c/svg%3e");
            background-repeat: no-repeat; background-position: right 0.5rem center; background-size: 1rem 1rem;
            transition: border-color .15s ease, box-shadow .15s ease;
        }
        .filter-select:focus { outline: 0; border-color: var(--pca-green-500); box-shadow: 0 0 0 3px rgba(78, 166, 107, .18); }
        .filter-select:disabled { color: var(--pca-muted); background-color: #f1f5f2; cursor: not-allowed; }

        .filter-reset-link {
            display: inline-block; margin: 0.25rem 0 0; padding: 0;
            border: 0; background: none;
            font-family: inherit; font-size: 0.875rem; font-weight: 600; line-height: 1.5;
            color: var(--pca-green-500); text-decoration: none; cursor: pointer;
        }
        .filter-reset-link:hover { color: var(--pca-green-600); text-decoration: underline; }
        .filter-reset-link:focus-visible { color: var(--pca-green-700); text-decoration: underline; outline: 2px solid rgba(78, 166, 107, .35); outline-offset: 2px; }
        .filter-reset-link:active { color: var(--pca-green-900); }

        .filter-empty { padding: 0.875rem 0.5rem; text-align: center; font-size: 0.8125rem; color: var(--pca-muted); }
        .filter-empty[hidden] { display: none; }
        .map-popup { font-size: .85rem; max-height: 260px; overflow-y: auto; }
        .map-popup-batch { border-top: 1px solid #e9ecef; padding-top: 6px; margin-top: 6px; }
        .map-popup-rows { margin: 4px 0; padding-left: 18px; }
        #farmLocationMap { min-height: 320px; }
        .main-content > .d-flex.justify-content-between { flex-wrap: wrap; gap: 12px; }
    </style>
</head>
<body>

<button class="mobile-sidebar-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" onclick="toggleSidebar()">
    <svg class="bi" viewBox="0 0 16 16" aria-hidden="true"><path fill-rule="evenodd" d="M2.5 12a.5.5 0 0 1 .5-.5h10a.5.5 0 0 1 0 1H3a.5.5 0 0 1-.5-.5m0-4a.5.5 0 0 1 .5-.5h10a.5.5 0 0 1 0 1H3a.5.5 0 0 1-.5-.5m0-4a.5.5 0 0 1 .5-.5h10a.5.5 0 0 1 0 1H3a.5.5 0 0 1-.5-.5"/></svg>
</button>

<div class="container-fluid">
    <div class="row">
    <aside class="sidebar">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="brand-logo">
            <p class="brand-name">Philippine Coconut Authority</p>
        </div>

        <ul class="nav-menu">
            <p class="nav-welcome">Welcome, <?php echo htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php" >Dashboard</a></li>
            <li><a href="technician_farmers.php" >Beneficiary List</a></li>
            <li><a href="allocate_resources.php" class="active">Allocate Seeds</a></li>
            <li><a href="technician_schedules.php">Schedules<?= scheduleNavBadge($pendingScheduleCount) ?></a></li>
            <li><a href="technician_reports.php">Reports</a></li>
            <li><a href="survival_rate.php">Survival Rate</a></li>
            <li><a href="technician_profile.php" >Profile</a></li>
            <li><a href="technician_logout.php">Log Out</a></li>
        </ul>
    </aside>

        <main class="main-content">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h1 class="h2">Distribute Seedlings to Beneficiary</h1>
                <div>
                    <button id="manageAllocBtn" class="btn btn-success me-2">Manage Allocations</button>
                </div>
            </div>

            <?php if (isset($_GET['farm_location'])): ?>
                <?php if ($_GET['farm_location'] === 'success'): ?>
                    <div class="alert alert-success">Farm location saved successfully.</div>
                <?php elseif ($_GET['farm_location'] === 'invalid'): ?>
                    <div class="alert alert-warning">Please select a beneficiary and enter valid latitude and longitude values.</div>
                <?php else: ?>
                    <div class="alert alert-danger">Unable to save farm location. Please try again.</div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (isset($_GET['error'])): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($_GET['error']); ?></div>
            <?php endif; ?>

            <form action="process_allocation.php" method="POST" id="allocationForm">
                <div class="row">
                    <div class="col-lg-8">
                        <div class="card shadow-sm border-0 p-4 mb-4">
                            <div class="mb-4">
                                <label class="form-label fw-bold">1. Select Beneficiary</label>
                                <div class="dropdown">
                                    <button type="button" id="farmerDropdownToggle" class="btn btn-outline-success form-select form-select-lg text-start" data-dropdown-toggle aria-expanded="false">
                                        Select Beneficiaries
                                    </button>
                                    <div id="farmerSelect" class="dropdown-menu w-100 p-3" aria-label="Select beneficiaries" style="max-height: 320px; overflow-y: auto;">
                                        <div class="filter-panel">
                                            <div class="filter-field">
                                                <svg class="bi filter-search-icon" viewBox="0 0 16 16" aria-hidden="true"><path d="M11.742 10.344a6.5 6.5 0 1 0-1.397 1.398h-.001q.044.06.098.115l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85a1 1 0 0 0-.115-.1zM12 6.5a5.5 5.5 0 1 1-11 0 5.5 5.5 0 0 1 11 0"/></svg>
                                                <input type="search" id="farmerSearch" class="filter-search-input" placeholder="Search name, municipality, or barangay..." autocomplete="off" aria-label="Search beneficiaries by name, municipality, or barangay">
                                            </div>
                                            <div class="filter-grid">
                                                <select id="farmerFilterMunicipality" class="filter-select" aria-label="Filter by municipality">
                                                    <option value="">-- All Municipalities --</option>
                                                    <?php foreach (array_keys($farmersByMunicipality) as $municipality): ?>
                                                        <option value="<?= htmlspecialchars((string)$municipality); ?>"><?= htmlspecialchars((string)$municipality); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <select id="farmerFilterBarangay" class="filter-select" aria-label="Filter by barangay" disabled>
                                                    <option value="">-- All Barangays --</option>
                                                </select>
                                            </div>
                                            <button type="button" id="farmerFilterReset" class="filter-reset-link">Clear filters</button>
                                            <div id="farmerFilterNoResults" class="filter-empty" hidden>No beneficiaries match your filters.</div>
                                        </div>

                                        <?php foreach ($farmersByMunicipality as $municipality => $municipalityFarmers): ?>
                                            <div class="mb-3 farmer-group" data-municipality="<?= htmlspecialchars((string)$municipality); ?>">
                                                <div class="fw-bold text-success border-bottom pb-2 mb-2"><?= htmlspecialchars($municipality); ?></div>
                                                <?php foreach ($municipalityFarmers as $f): ?>
                                                    <?php $farmerBarangay = (string)($f['barangay'] ?? ''); ?>
                                                    <label class="d-flex align-items-center gap-2 mb-2 farmer-option"
                                                        data-barangay="<?= htmlspecialchars($farmerBarangay); ?>"
                                                        data-search="<?= htmlspecialchars(strtolower($f['first_name'] . ' ' . $f['last_name'] . ' ' . (string)$municipality . ' ' . $farmerBarangay)); ?>">
                                                        <input type="checkbox" name="farmer_ids[]" value="<?= (int)$f['farmer_id']; ?>" class="form-check-input farmer-checkbox"
                                                            data-farmer-name="<?= htmlspecialchars($f['first_name'] . ' ' . $f['last_name']); ?>"
                                                            data-latitude="<?= htmlspecialchars((string)($f['latitude'] ?? '')) ?>"
                                                            data-longitude="<?= htmlspecialchars((string)($f['longitude'] ?? '')) ?>"
                                                            data-batch-id="<?= htmlspecialchars((string)($f['batch_id'] ?? '')) ?>"
                                                            data-batch-label="<?= htmlspecialchars((string)($f['batch_label'] ?? '')) ?>">
                                                        <span><?= htmlspecialchars($f['first_name'] . ' ' . $f['last_name']); ?> (Brgy. <?= htmlspecialchars($f['barangay']); ?>)</span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div id="currentBatchBox" class="mt-3 border rounded p-3 bg-light d-none">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <div class="small text-muted mb-1">This distribution will be added to:</div>
                                            <div class="fw-bold text-success" id="currentBatchLabel">—</div>
                                        </div>
                                        <button type="button" id="closeBatchBtn" class="btn btn-sm btn-outline-secondary d-none">
                                            Complete This Batch
                                        </button>
                                    </div>
                                </div>

                                <div id="farmLocationBox" class="mt-3 border rounded p-3 bg-light">
                                    <div class="small text-muted">Select a beneficiary to view their designated farm location.</div>
                                </div>
                            </div>

                            <label class="form-label fw-bold">2. Allocate Seedlings to Each Beneficiary</label>
                            <p class="text-muted small mb-2">
                                <i class="fas fa-info-circle me-1"></i>
                                Tick a farmer above and their allocation window opens, where you choose the seedling
                                variety and quantity. Add another line to give that farmer more than one variety.
                            </p>

                            <div id="noInventoryNotice" class="alert alert-warning d-none">
                                <i class="fas fa-exclamation-triangle me-1"></i>
                                You have no seedlings in your inventory yet. Ask the admin to distribute stock to you first.
                            </div>

                            <div id="noFarmerNotice" class="alert alert-secondary d-none">
                                <i class="fas fa-user me-1"></i>
                                Select at least one farmer above to start allocating seedlings.
                            </div>

                            <div id="farmerAllocationList" class="d-flex flex-column gap-2"></div>

                            <div id="allocationError" class="alert alert-danger d-none mb-3"></div>

                            <div id="allocationSummary" class="alert alert-info d-none mb-3"></div>

                            <div id="allocationPayload"></div>

                            <div class="d-grid">
                                <button type="submit" id="allocationSubmitBtn" class="btn btn-success btn-lg fw-bold py-3">Confirm All Allocations</button>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="card border-0 shadow-sm bg-white">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-uppercase small text-success m-0">Your Current Inventory</h6>
                                    <input id="stockSearch" type="search" class="form-control form-control-sm" placeholder="Search stock..." style="width:220px">
                                </div>
                                <?php if (!empty($stockGrouped)): ?>
                                    <?php foreach ($stockGrouped as $g): ?>
                                        <div class="d-flex justify-content-between align-items-center mb-2 border-bottom pb-2 stock-item" data-name="<?= htmlspecialchars(strtolower($g['seedling_name'] . ' ' . $g['variety'])); ?>" data-seedling-id="<?= $g['seedling_id']; ?>">
                                            <div>
                                                <div class="fw-bold small"><?= htmlspecialchars($g['seedling_name']); ?></div>
                                                <small class="text-muted"><?= htmlspecialchars($g['variety']); ?></small>
                                            </div>
                                            <div class="text-end small">
                                                <b class="stock-qty"><?= number_format((int)$g['seedling_qty']); ?></b>
                                                <span class="text-muted">seedlings</span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                    <p id="stockNoResults" class="text-muted small d-none">No matching seedlings.</p>
                                <?php else: ?>
                                    <p class="text-muted small">You have no seedlings in your inventory.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </form>

            <div class="card shadow-sm border-0 p-4 mb-4">
                <h2 class="h2 text-dark mb-3">Designate Farm Location</h2>
                <form action="allocate_resources.php" method="POST" id="farmLocationForm">
                    <input type="hidden" name="designate_farm_location" value="1">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Municipality</label>
                            <select id="farmLocationMunicipalitySelect" class="form-select">
                                <option value="">-- Choose Municipality --</option>
                                <?php foreach ($assignedMunicipalities as $municipality): ?>
                                    <option value="<?= htmlspecialchars((string)$municipality); ?>"><?= htmlspecialchars((string)$municipality); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label class="form-label fw-bold mt-3" for="farmLocationBarangaySelect">Barangay</label>
                            <select id="farmLocationBarangaySelect" class="form-select">
                                <option value="">-- Choose Barangay --</option>
                            </select>
                            <button type="button" id="farmLocationResetFilters" class="filter-reset-link">Clear filters</button>
                        </div>
                        <div class="col-md-9">
                            <label class="form-label fw-bold">Beneficiaries <span class="fw-normal text-muted small">(received seedlings; choose a municipality or barangay to display them)</span></label>
                            <div id="farmLocationFarmerList" class="list-group farmer-list-scroll"></div>
                        </div>
                        <div class="col-12">
                            <div id="farmLocationMap" class="rounded border" style="height: 420px;"></div>
                        </div>
                        <div class="col-12">
                            <div id="farmFarmerRecords" class="fd-records-wrap"></div>
                        </div>
                        <select id="farmLocationFarmerSelect" name="farm_location_farmer_id" class="d-none" required>
                            <option value="">-- Choose Beneficiary --</option>
                        </select>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Latitude</label>
                            <input type="text" id="farmLatitude" name="farm_latitude" class="form-control" placeholder="e.g. 10.7202" inputmode="decimal" autocomplete="off" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Longitude</label>
                            <input type="text" id="farmLongitude" name="farm_longitude" class="form-control" placeholder="e.g. 122.5621" inputmode="decimal" autocomplete="off" required>
                        </div>
                        <div class="col-md-6">
                            <div class="small text-muted">Pili ug beneficiary, dayon i-type ang Latitude ug Longitude, o i-click ang mapa. Pwede pud i-paste ang "10.7202, 122.5621" gikan sa Google Maps.</div>
                        </div>
                    </div>
                    <div id="farmLocationMunicipalitySummary" class="mt-2 small text-muted"></div>
                    <div id="farmLocationUnavailable" class="mt-2 small text-warning"></div>
                    <div class="d-flex justify-content-end mt-3">
                        <button type="submit" id="saveFarmLocationBtn" class="btn btn-success">Save Location</button>
                    </div>
</form>

            <script type="application/json" id="allocationCatalog"><?= json_encode(
                $allocationCatalog,
                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
            ) ?></script>

            <div class="modal fade" id="allocationModal" tabindex="-1" aria-hidden="true" data-modal-static="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content border-0">
                        <div class="modal-header">
                            <h5 class="modal-title">Allocate Seedlings &mdash; <span id="allocationModalFarmer" class="text-success"></span></h5>
                            <button type="button" class="btn-close" data-dismiss-modal aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-muted small mb-3">
                                Choose a seedling variety from the dropdown and enter how many to give this farmer.
                                Add another line if this farmer should receive more than one variety.
                            </p>

                            <div id="allocationModalError" class="alert alert-danger d-none"></div>

                            <div class="table-responsive">
                                <table class="table align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Seedling Variety</th>
                                            <th style="width: 150px;">Quantity</th>
                                            <th style="width: 140px;" class="text-end">Left After</th>
                                            <th style="width: 50px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="allocationModalBody"></tbody>
                                </table>
                            </div>

                            <button type="button" id="addAllocationRowBtn" class="btn btn-sm btn-outline-success mt-3">
                                <i class="fas fa-plus me-1"></i>Add Another Variety
                            </button>
                        </div>
                        <div class="modal-footer justify-content-between">
                            <span class="text-muted small" id="allocationModalTotal"></span>
                            <div>
                                <button type="button" class="btn btn-outline-secondary" data-dismiss-modal>Cancel</button>
                                <button type="button" id="saveAllocationBtn" class="btn btn-success">Save for This Beneficiary</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            </div>
        </main>
    </div>
</div>

<script>
/* Built-in modal + dropdown behaviour (replaces the Bootstrap JS bundle). */
(function () {
    'use strict';
    var instances = new WeakMap();

    function AppModal(el) {
        if (instances.has(el)) return instances.get(el);
        instances.set(el, this);
        var self = this;
        this.el = el;
        this.shown = false;
        this.busy = false;
        this.backdrop = null;
        this.onKey = function (e) {
            if (e.key === 'Escape' && el.getAttribute('data-modal-keyboard') !== 'false') self.hide();
        };
        el.addEventListener('click', function (e) {
            var closer = e.target.closest('[data-dismiss-modal]');
            if (closer && el.contains(closer)) { self.hide(); return; }
            if (e.target === el && el.getAttribute('data-modal-static') !== 'true') self.hide();
        });
    }

    AppModal.prototype.show = function () {
        if (this.shown || this.busy) return;
        var el = this.el;
        this.shown = true;
        this.backdrop = document.createElement('div');
        this.backdrop.className = 'modal-backdrop fade';
        document.body.appendChild(this.backdrop);
        document.body.classList.add('modal-open');
        el.style.display = 'block';
        el.removeAttribute('aria-hidden');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('role', 'dialog');
        el.scrollTop = 0;
        void el.offsetWidth;
        el.classList.add('show');
        this.backdrop.classList.add('show');
        document.addEventListener('keydown', this.onKey);
        el.focus();
        el.dispatchEvent(new Event('modal-shown', { bubbles: true }));
    };

    AppModal.prototype.hide = function () {
        if (!this.shown || this.busy) return;
        var self = this, el = this.el;
        this.shown = false;
        this.busy = true;
        document.removeEventListener('keydown', this.onKey);
        el.classList.remove('show');
        if (this.backdrop) this.backdrop.classList.remove('show');
        setTimeout(function () {
            el.style.display = 'none';
            el.setAttribute('aria-hidden', 'true');
            el.removeAttribute('aria-modal');
            el.removeAttribute('role');
            if (self.backdrop) { self.backdrop.remove(); self.backdrop = null; }
            if (!document.querySelector('.modal.show')) document.body.classList.remove('modal-open');
            self.busy = false;
            el.dispatchEvent(new Event('modal-hidden', { bubbles: true }));
        }, el.classList.contains('fade') ? 300 : 0);
    };

    window.AppModal = AppModal;

    /* Dropdown: click the toggle to open/close; clicking anywhere outside the menu closes it. */
    document.querySelectorAll('[data-dropdown-toggle]').forEach(function (toggle) {
        var menu = toggle.parentElement && toggle.parentElement.querySelector('.dropdown-menu');
        if (!menu) return;
        function setOpen(open) {
            menu.classList.toggle('show', open);
            toggle.classList.toggle('show', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        toggle.addEventListener('click', function (e) {
            e.preventDefault();
            setOpen(!menu.classList.contains('show'));
        });
        document.addEventListener('click', function (e) {
            if (!menu.classList.contains('show')) return;
            var path = e.composedPath ? e.composedPath() : [];
            if (path.indexOf(menu) !== -1 || path.indexOf(toggle) !== -1) return;
            setOpen(false);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') setOpen(false);
        });
    });
})();
</script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<div class="modal fade" id="manageAllocModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title">Manage Allocations</h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss-modal></button>
            </div>
            <div class="modal-body">
                <div id="allocationsContainer">Loading...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss-modal>Close</button>
            </div>
        </div>
    </div>
</div>

<script>
const farmerSelect = document.getElementById('farmerSelect');
const farmLocationBox = document.getElementById('farmLocationBox');
const currentBatchBox = document.getElementById('currentBatchBox');
const currentBatchLabel = document.getElementById('currentBatchLabel');
const closeBatchBtn = document.getElementById('closeBatchBtn');
const farmerDropdownToggle = document.getElementById('farmerDropdownToggle');
const farmerSearch = document.getElementById('farmerSearch');
const farmerFilterMunicipality = document.getElementById('farmerFilterMunicipality');
const farmerFilterBarangay = document.getElementById('farmerFilterBarangay');
const farmerFilterReset = document.getElementById('farmerFilterReset');
const farmerFilterNoResults = document.getElementById('farmerFilterNoResults');
const farmLocationMunicipalitySelect = document.getElementById('farmLocationMunicipalitySelect');
const farmLocationFarmerSelect = document.getElementById('farmLocationFarmerSelect');
const farmLocationFarmerList = document.getElementById('farmLocationFarmerList');
const farmLatitude = document.getElementById('farmLatitude');
const farmLongitude = document.getElementById('farmLongitude');
const useAddressBtn = document.getElementById('useAddressBtn');
const farmerAddressText = document.getElementById('farmerAddressText');
const farmLocationMunicipalitySummary = document.getElementById('farmLocationMunicipalitySummary');
const farmLocationUnavailable = document.getElementById('farmLocationUnavailable');
const farmLocationBarangaySelect = document.getElementById('farmLocationBarangaySelect');
const farmLocationResetFilters = document.getElementById('farmLocationResetFilters');
let farmMap;
let farmMarker;
let farmLocationMarkers = [];
let activeManualFarmer = null;
const municipalityFarmersByName = <?php echo json_encode($distributedFarmersByMunicipality, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;

// Flat list of every beneficiary who received a distribution, tagged with the
// municipality/barangay keys used for grouping and for the map filters.
const NO_BARANGAY_LABEL = 'No Barangay';
const BARANGAY_VALUE_SEP = '||';
const allDistributedFarmers = [];
// Total beneficiaries per municipality/barangay (received seedlings or not), so
// the summary can reconcile this list with the Beneficiary List.
const beneficiaryTotals = <?php echo json_encode($beneficiaryTotals, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
const barangayLabelByKey = {};
Object.keys(municipalityFarmersByName).forEach(municipalityName => {
    municipalityFarmersByName[municipalityName].forEach(farmer => {
        farmer.municipality_key = municipalityName;
        // Spelling variants of one barangay share the first spelling seen.
        const raw = String(farmer.barangay || '').trim().replace(/\s+/g, ' ');
        const norm = raw.toLowerCase();
        const labelKey = municipalityName + BARANGAY_VALUE_SEP + norm;
        if (!barangayLabelByKey[labelKey]) barangayLabelByKey[labelKey] = raw || NO_BARANGAY_LABEL;
        farmer.barangay_key = barangayLabelByKey[labelKey];
        farmer.barangay_norm = norm;
        allDistributedFarmers.push(farmer);
    });
});
let mapRenderToken = 0;

function compareText(a, b) {
    return String(a).localeCompare(String(b), undefined, { numeric: true, sensitivity: 'base' });
}

function sleep(ms) {
    return new Promise(resolve => setTimeout(resolve, ms));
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

function updateSelectedFarmerDisplay() {
    if (!farmerSelect || !farmerDropdownToggle) return;

    const selectedFarmers = Array.from(farmerSelect.querySelectorAll('.farmer-checkbox:checked'));
    farmerDropdownToggle.textContent = selectedFarmers.length
        ? selectedFarmers.map(farmer => farmer.dataset.farmerName).join(', ')
        : 'Select Beneficiaries';
}

// Rebuilds the barangay dropdown so it only offers barangays inside the
// currently chosen municipality.
/* Case and stray spaces are ignored, so the filter groups a barangay the same way
 * the Beneficiary List does. */
function normalizeBarangay(value) {
    return String(value ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
}

function populateFarmerFilterBarangays() {
    if (!farmerFilterBarangay) return;

    const previous = farmerFilterBarangay.value;
    const selectedMunicipality = farmerFilterMunicipality ? farmerFilterMunicipality.value : '';
    const options = new Map(); // normalized key => { label, count }

    farmerSelect.querySelectorAll('.farmer-group').forEach(group => {
        if (selectedMunicipality && group.getAttribute('data-municipality') !== selectedMunicipality) return;
        group.querySelectorAll('.farmer-option').forEach(option => {
            const raw = (option.getAttribute('data-barangay') || '').trim().replace(/\s+/g, ' ');
            const key = normalizeBarangay(raw);
            if (!options.has(key)) options.set(key, { label: raw, count: 0 });
            options.get(key).count += 1;
        });
    });

    farmerFilterBarangay.innerHTML = '<option value="">-- All Barangays --</option>';
    Array.from(options.entries()).sort((a, b) => compareText(a[1].label, b[1].label)).forEach(([key, info]) => {
        const option = document.createElement('option');
        option.value = key;
        option.textContent = `${info.label || 'No Barangay'} (${info.count})`;
        farmerFilterBarangay.appendChild(option);
    });

    farmerFilterBarangay.value = options.has(previous) ? previous : '';
    if (!options.size) farmerFilterBarangay.disabled = true;
    else if (selectedMunicipality) farmerFilterBarangay.disabled = false;
}

// Filters the beneficiary list by free-text search, municipality and barangay.
// Checked beneficiaries stay visible so a filter can never hide a current pick.
function applyBeneficiaryFilters() {
    if (!farmerSelect) return;

    const terms = (farmerSearch ? farmerSearch.value : '').trim().toLowerCase().split(/\s+/).filter(Boolean);
    const selectedMunicipality = farmerFilterMunicipality ? farmerFilterMunicipality.value : '';
    const selectedBarangay = farmerFilterBarangay ? farmerFilterBarangay.value : '';
    let anyVisible = false;

    farmerSelect.querySelectorAll('.farmer-group').forEach(group => {
        const municipality = group.getAttribute('data-municipality') || '';
        const groupVisibleByMunicipality = !selectedMunicipality || municipality === selectedMunicipality;
        let groupVisible = false;

        group.querySelectorAll('.farmer-option').forEach(option => {
            const barangay = option.getAttribute('data-barangay') || '';
            const searchText = (option.getAttribute('data-search') || '') + ' ' + municipality.toLowerCase() + ' ' + barangay.toLowerCase();
            const matchesText = terms.every(term => searchText.includes(term));
            const matchesBarangay = !selectedBarangay || normalizeBarangay(barangay) === selectedBarangay;
            // Keep a ticked beneficiary on screen even when filtered out.
            const show = (groupVisibleByMunicipality && matchesText && matchesBarangay)
                || option.querySelector('.farmer-checkbox').checked;
            option.classList.toggle('d-none', !show);
            if (show) groupVisible = true;
        });

        group.classList.toggle('d-none', !groupVisible);
        if (groupVisible) anyVisible = true;
    });

    if (farmerFilterNoResults) {
        farmerFilterNoResults.hidden = anyVisible;
    }
}

function clearFarmLocationMarkers() {
    farmLocationMarkers.forEach(marker => {
        if (farmMap) {
            farmMap.removeLayer(marker);
        }
    });
    farmLocationMarkers = [];
}

function isValidCoordinate(latitude, longitude) {
    const lat = parseFloat(latitude);
    const lng = parseFloat(longitude);
    return Number.isFinite(lat) && Number.isFinite(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180;
}

function getFarmerAddress(farmer) {
    return [farmer.barangay, farmer.municipality, farmer.province, 'Philippines']
        .map(value => String(value || '').trim())
        .filter(Boolean)
        .join(', ');
}

async function geocodeFarmer(farmer) {
    const address = getFarmerAddress(farmer);
    if (!address) return null;

    try {
        const url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=5&countrycodes=ph&q=' + encodeURIComponent(address);
        const response = await fetch(url, { headers: { 'Accept': 'application/json' } });
        if (!response.ok) return null;
        const results = await response.json();
        // Accept only a result that really lies in this farmer's municipality,
        // not a same-named barangay somewhere else.
        const muni = String(farmer.municipality || '').toLowerCase()
            .replace(/^(city|municipality) of\s+/, '').replace(/\s+city$/, '').trim();
        const result = (results || []).find(r => muni && String(r.display_name || '').toLowerCase().indexOf(muni) !== -1);
        return result && isValidCoordinate(result.lat, result.lon) ? { latitude: parseFloat(result.lat), longitude: parseFloat(result.lon) } : null;
    } catch (error) {
        return null;
    }
}

function saveGeocodedCoordinates(farmer, coordinates) {
    const payload = new URLSearchParams({
        designate_farm_location: '1',
        farm_location_farmer_id: String(farmer.farmer_id),
        farm_latitude: coordinates.latitude.toFixed(6),
        farm_longitude: coordinates.longitude.toFixed(6)
    });

    fetch('allocate_resources.php', { method: 'POST', body: payload }).catch(() => {
        // The pin remains usable for the current page even if persistence fails.
    });
}

function buildMarkerPopupHtml(farmer, data, errorMessage) {
    const name = escapeHtml(farmer.first_name + ' ' + farmer.last_name);
    const address = escapeHtml(
        [farmer.house_no, farmer.barangay, farmer.municipality, farmer.province]
            .map(value => String(value || '').trim())
            .filter(Boolean)
            .join(', ') || 'Address not set'
    );
    const num = (value) => (value === null || value === undefined) ? 'N/A' : escapeHtml(value);

    let body;
    if (errorMessage) {
        body = '<div class="text-danger">' + escapeHtml(errorMessage) + '</div>';
    } else if (!data) {
        body = '<div class="text-muted">Loading distribution details...</div>';
    } else {
        const batches = (Array.isArray(data.batches) ? data.batches : []).filter(b => Number(b.received) > 0);
        const totals = data.totals || {};
        if (!batches.length) {
            body = '<div class="text-muted">No seedling distributions recorded.</div>';
        } else {
            body = '<div>Total received: <b>' + num(totals.received) + '</b></div>' + batches.map(b => {
                const rows = (Array.isArray(b.rows) ? b.rows : []).map(r =>
                    '<li>' + escapeHtml(r.variety || r.seedling_name || '—') +
                    (r.item_type ? ' <span class="text-muted">(' + escapeHtml(r.item_type) + ')</span>' : '') +
                    ': <b>' + num(r.received) + '</b>' +
                    (r.date_distributed ? ' <span class="text-muted">· ' + escapeHtml(r.date_distributed) + '</span>' : '') +
                    '</li>'
                ).join('');
                const rate = (b.survival_rate === null || b.survival_rate === undefined)
                    ? '' : ' · Rate ' + Number(b.survival_rate).toFixed(1) + '%';
                return '<div class="map-popup-batch">' +
                    '<div class="fw-semibold">' + escapeHtml(b.batch_label || 'Batch 1') + ' — ' + num(b.received) + ' distributed</div>' +
                    (rows ? '<ul class="map-popup-rows">' + rows + '</ul>' : '') +
                    '<div class="text-muted">Planted ' + num(b.planted) + ' · Alive ' + num(b.alive) +
                        ' · Dead ' + num(b.dead) + rate + '</div>' +
                '</div>';
            }).join('');
        }
    }

    return '<div class="map-popup"><div class="fw-bold">' + name + '</div>' +
        '<div class="small text-muted mb-2">' + address + '</div>' + body + '</div>';
}

function fillMarkerPopup(marker, farmer, summaryPromise) {
    marker.setPopupContent(buildMarkerPopupHtml(farmer, null));
    summaryPromise
        .then(json => marker.setPopupContent(buildMarkerPopupHtml(farmer, json)))
        .catch(() => marker.setPopupContent(
            buildMarkerPopupHtml(farmer, null, 'Distribution details could not be loaded.')
        ));
}

function addFarmerMarker(farmer, coordinates) {
    const farmerName = `${farmer.first_name} ${farmer.last_name}`;
    if (farmer.mapMarker) {
        // The marker may have been removed by a filter change; put it back.
        farmer.mapMarker.setLatLng([coordinates.latitude, coordinates.longitude]);
        if (farmMap && !farmMap.hasLayer(farmer.mapMarker)) {
            farmer.mapMarker.addTo(farmMap);
        }
        if (!farmLocationMarkers.includes(farmer.mapMarker)) {
            farmLocationMarkers.push(farmer.mapMarker);
        }
        return farmer.mapMarker;
    }
    const marker = L.marker([coordinates.latitude, coordinates.longitude], { title: farmerName });
    marker.bindTooltip(farmerName, { sticky: true, direction: 'top' });
    marker.bindPopup(buildMarkerPopupHtml(farmer, null), { maxWidth: 340, minWidth: 240 });
    marker.on('click', () => {
        document.querySelectorAll('#farmLocationFarmerList .farmer-list-item').forEach(item => item.classList.remove('active'));
        if (farmer.listRow) farmer.listRow.classList.add('active');
        activeManualFarmer = null;
        farmLocationFarmerSelect.value = String(farmer.farmer_id);
        const position = marker.getLatLng();
        farmer.latitude = position.lat;
        farmer.longitude = position.lng;
        populateFarmLocationFields();

        // One request feeds both the marker popup (quick summary) and the
        // inline records panel below the map (full batch list).
        const summaryPromise = loadFarmerSummary(farmer.farmer_id);
        fillMarkerPopup(marker, farmer, summaryPromise);
        showFarmerRecords(farmer, summaryPromise);
    });
    marker.addTo(farmMap);
    farmLocationMarkers.push(marker);
    farmer.mapMarker = marker;
    return marker;
}

/* ------------------------------------------------------------------ *
 * Selected farmer's records.
 *
 * Rendered inline in the Designate Farm Location section -- deliberately
 * NOT a Leaflet popup or modal, so the batch list stays on screen next to
 * the map and the technician can expand batches without anything covering
 * the map.
 * ------------------------------------------------------------------ */
let farmerRecordsRequest = 0;

function showFarmerRecordsPlaceholder(message) {
    const host = document.getElementById('farmFarmerRecords');
    if (!host) return;
    host.innerHTML = '<div class="fd-records"><div class="fd-records-placeholder">'
        + escapeHtml(message) + '</div></div>';
}

function clearFarmerRecords(message) {
    // Bumping the token makes any in-flight fetch for a previous farmer a no-op.
    farmerRecordsRequest++;
    showFarmerRecordsPlaceholder(
        message || 'Select a beneficiary to see their batch list, planted counts and monitoring status.'
    );
}

function loadFarmerSummary(farmerId) {
    // TEMPORARY: debug=1 shows the real database error. Remove it once everything works.
    return fetch('get_farmer_summary.php?farmer_id=' + encodeURIComponent(farmerId))
        .then(response => response.text().then(text => {
            let json;
            try {
                json = JSON.parse(text);
            } catch (e) {
                throw new Error('HTTP ' + response.status + ' - not JSON: '
                    + text.replace(/<[^>]+>/g, ' ').trim().slice(0, 300));
            }
            if (json.error) {
                throw new Error(json.error + (json.detail ? ': ' + json.detail : ''));
            }
            return json;
        }));
}

function showFarmerRecords(farmer, summaryPromise) {
    if (!farmer) return;
    const host = document.getElementById('farmFarmerRecords');
    if (!host) return;

    // Guards against a slower earlier fetch overwriting a newer farmer's data.
    const requestId = ++farmerRecordsRequest;
    const fullName = farmer.first_name + ' ' + farmer.last_name;

    showFarmerRecordsPlaceholder('Loading ' + fullName + "'s records...");

    (summaryPromise || loadFarmerSummary(farmer.farmer_id))
        .then(json => {
            if (requestId !== farmerRecordsRequest) return;
            host.innerHTML = buildFarmerRecordsPanel(json);
            bindFarmerRecordsPanel(host);
        })
        .catch(err => {
            if (requestId !== farmerRecordsRequest) return;
            console.error('get_farmer_summary failed:', err);
            host.innerHTML = '<div class="fd-records">'
                + '<div class="fd-head">' + escapeHtml(fullName) + '</div>'
                + '<div class="fd-empty">Distribution information could not be loaded.</div>'
                + '<div class="small text-danger mt-2">' + escapeHtml(err.message) + '</div>'
                + '</div>';
        });
}

/* Expand/collapse a batch row in place. Several batches may be open at once so
 * two batches can be compared without toggling back and forth. */
function setBatchOpen(item, open) {
    if (!item) return;
    item.classList.toggle('is-open', open);
    const head = item.querySelector('.fd-batch-head');
    if (head) head.setAttribute('aria-expanded', open ? 'true' : 'false');
    const body = item.querySelector('.fd-batch-body');
    if (body) body.hidden = !open;
}

function bindFarmerRecordsPanel(host) {
    host.querySelectorAll('.fd-batch-head').forEach(button => {
        button.addEventListener('click', () => {
            setBatchOpen(button.closest('.fd-batch'), !button.closest('.fd-batch').classList.contains('is-open'));
        });
    });
    const expandAll = host.querySelector('[data-fd-action="expand-all"]');
    if (expandAll) {
        expandAll.addEventListener('click', () => {
            host.querySelectorAll('.fd-batch').forEach(item => setBatchOpen(item, true));
        });
    }
    const collapseAll = host.querySelector('[data-fd-action="collapse-all"]');
    if (collapseAll) {
        collapseAll.addEventListener('click', () => {
            host.querySelectorAll('.fd-batch').forEach(item => setBatchOpen(item, false));
        });
    }
}

function buildFarmerRecordsPanel(data) {
    const f = data.farmer || {};
    const na = '<span class="fd-na">N/A</span>';

    const location = (f.latitude && f.longitude)
        ? escapeHtml(f.latitude) + ', ' + escapeHtml(f.longitude)
        : na;

    const fmtVal = (value) => (value === null || value === undefined) ? na : escapeHtml(value);

    const rateClass = (rate) => Number(rate) >= 80 ? '' : (Number(rate) >= 60 ? ' fd-chip-warn' : ' fd-chip-bad');
    const rateText = (rate) => (rate === null || rate === undefined) ? 'N/A' : Number(rate).toFixed(1) + '%';

    const chip = (label, value, extraClass) =>
        '<span class="fd-chip' + (extraClass ? ' ' + extraClass : '') + '">' +
        escapeHtml(label) + ' ' + escapeHtml(value) + '</span>';
    const chipRate = (rate) => (rate === null || rate === undefined)
        ? '<span class="fd-chip fd-chip-na">Rate N/A</span>'
        : '<span class="fd-chip fd-chip-rate' + rateClass(rate) + '">Rate ' + escapeHtml(rateText(rate)) + '</span>';
    const chipNa = (label) => '<span class="fd-chip fd-chip-na">' + escapeHtml(label) + ' N/A</span>';

    const batches = Array.isArray(data.batches) ? data.batches : [];
    const t = data.totals || {};

    /* ---------------------------------------------------------------- *
     * One row per batch this farmer received. The row itself carries the
     * headline numbers; the body underneath expands in place with the
     * per-variety breakdown and where the batch came from.
     * ---------------------------------------------------------------- */
    const farmerBatches = batches.filter(b => Number(b.received) > 0);

    let batchListHtml = '';
    if (!farmerBatches.length) {
        batchListHtml = '<div class="fd-empty">No seedling distributions recorded for this beneficiary.</div>';
    } else {
        const items = farmerBatches.map((b, index) => {
            const label = escapeHtml(b.batch_label || 'Batch 1');
            const bodyId = 'fd-batch-body-' + index;

            // Headline chips, always visible on the row.
            const chips = [
                b.received === null || b.received === undefined ? chipNa('Distributed') : chip('Distributed', b.received),
                b.planted === null || b.planted === undefined ? chipNa('Planted') : chip('Planted', b.planted),
                b.alive === null || b.alive === undefined ? chipNa('Alive') : chip('Alive', b.alive, 'fd-chip-alive'),
                b.dead === null || b.dead === undefined ? chipNa('Dead') : chip('Dead', b.dead, 'fd-chip-dead'),
                chipRate(b.survival_rate),
            ].join('');

            // Expanded detail: batch context + per-variety rows.
            const metric = (name, value) =>
                '<div class="fd-batch-metric"><span>' + escapeHtml(name) + '</span><b>' + value + '</b></div>';

            // Whole-batch context only makes sense for batches that were actually
            // drawn from a received batch; otherwise there is nothing to quote.
            const context = b.has_batch_link
                ? metric('Total in received batch', fmtVal(b.total_in_batch)) +
                  metric('Given to all beneficiaries', fmtVal(b.distributed_to_farmers)) +
                  metric('Not yet distributed', fmtVal(b.not_yet_distributed))
                : '';

            const varietyRows = (Array.isArray(b.rows) ? b.rows : []).map(row =>
                '<tr>' +
                    '<td>' + escapeHtml(row.variety || row.seedling_name || '—') +
                        '<div class="fd-sub">' + escapeHtml(row.seedling_name || row.variety || '') +
                        (row.item_type ? ' · ' + escapeHtml(row.item_type) : '') + '</div></td>' +
                    '<td class="fd-num fd-num-col">' + fmtVal(row.received) + '</td>' +
                    '<td class="fd-num fd-num-col">' + fmtVal(row.planted) + '</td>' +
                    '<td class="fd-num fd-num-col">' + fmtVal(row.remaining) + '</td>' +
                    '<td class="fd-num-col">' + fmtVal(row.date_distributed) + '</td>' +
                '</tr>'
            ).join('');

            const varietyTable = varietyRows
                ? '<div class="fd-table-wrap"><table class="fd-table">' +
                    '<thead><tr><th>Variety</th><th>Received</th><th>Planted</th><th>Remaining</th><th>Distributed</th></tr></thead>' +
                    '<tbody>' + varietyRows + '</tbody>' +
                  '</table></div>'
                : '<div class="fd-empty">No per-variety breakdown recorded.</div>';

            const visitLine = b.last_visit
                ? metric('Last monitoring visit', escapeHtml(b.last_visit)) +
                  metric('Monitoring visits', fmtVal(b.visits))
                : metric('Last monitoring visit', na);

            return '<div class="fd-batch">' +
                '<button type="button" class="fd-batch-head" aria-expanded="false" aria-controls="' + bodyId + '">' +
                    '<span class="fd-batch-label">' + label + '</span>' +
                    '<span class="fd-batch-metrics">' + chips + '</span>' +
                    '<svg class="bi fd-chevron" viewBox="0 0 16 16" aria-hidden="true"><path fill-rule="evenodd" d="M1.646 4.646a.5.5 0 0 1 .708 0L8 10.293l5.646-5.647a.5.5 0 0 1 .708.708l-6 6a.5.5 0 0 1-.708 0l-6-6a.5.5 0 0 1 0-.708"/></svg>' +
                '</button>' +
                '<div class="fd-batch-body" id="' + bodyId + '" hidden>' +
                    '<div class="fd-batch-grid">' +
                        metric('Distributed to this beneficiary', fmtVal(b.received)) +
                        metric('Planted', fmtVal(b.planted)) +
                        metric('Alive', fmtVal(b.alive)) +
                        metric('Dead', fmtVal(b.dead)) +
                        metric('Survival Rate', b.survival_rate === null || b.survival_rate === undefined
                            ? na : escapeHtml(rateText(b.survival_rate))) +
                        visitLine +
                        context +
                    '</div>' +
                    varietyTable +
                '</div>' +
            '</div>';
        }).join('');

        batchListHtml = '<div class="fd-batches">' + items + '</div>';
    }


    /* Farm-level strip: batch-wide figures are only quoted when this farmer's
     * seedlings could be traced back to a received batch; the planted/alive/dead
     * figures are always this farm's own standing crop. */
    const strip = (label, value, cls) =>
        '<div class="fd-stat"><div class="fd-stat-val ' + (cls || '') + '">' + fmtVal(value) +
        '</div><div class="fd-stat-lbl">' + label + '</div></div>';
    const batchStat = (label, value) => (t.has_batch_link ? strip(label, value) : '');

    /* One card per batch the Admin distributed to this technician, showing what
     * that particular batch means for the selected farm. Sits in the Farm Totals
     * container, ahead of the batch-wide figures. */
    const batchCards = batches.map(b => {
        const perFarm = [];
        if (b.planted !== null && b.planted !== undefined) {
            perFarm.push('Planted ' + escapeHtml(b.planted));
        }
        if (b.alive !== null && b.alive !== undefined) {
            perFarm.push('Alive ' + escapeHtml(b.alive));
        }
        if (b.dead !== null && b.dead !== undefined) {
            perFarm.push('Dead ' + escapeHtml(b.dead));
        }
        if (b.survival_rate !== null && b.survival_rate !== undefined) {
            perFarm.push('Rate ' + escapeHtml(rateText(b.survival_rate)));
        }
        const detail = perFarm.length
            ? perFarm.join(' · ')
            : (Number(b.received) > 0 ? 'Not yet planted' : 'Nothing given to this farm');

        return '<div class="fd-stat fd-stat-batch">' +
            '<div class="fd-stat-val">' + escapeHtml(b.batch_label || 'Batch 1') + '</div>' +
            '<div class="fd-stat-lbl">' + fmtVal(b.received) + ' to this farm</div>' +
            '<div class="fd-stat-sub">' + detail + '</div>' +
        '</div>';
    }).join('');

    let totalsHtml = '';
    if (batches.length) {
        const farmBatches = t.farm_batch_count !== undefined && t.farm_batch_count !== null
            ? t.farm_batch_count
            : batches.length;
        totalsHtml =
            '<div class="fd-sec-title">Farm Totals <span class="fd-count">' + farmBatches + ' of ' +
                batches.length + ' batch' + (batches.length === 1 ? '' : 'es') + '</span></div>' +
            '<div class="fd-stats">' +
                batchCards +
                batchStat('Total in Batch', t.total_in_batch) +
                batchStat('Given to Beneficiaries', t.distributed_to_farmers) +
                batchStat('Not Yet Distributed', t.not_yet_distributed) +
                strip('Given to This Beneficiary', t.received) +
                strip('Planted', t.planted) +
                strip('Alive', t.alive, 'fd-green') +
                strip('Dead', t.dead, 'fd-red') +
                strip('Survival Rate',
                    t.survival_rate === null || t.survival_rate === undefined
                        ? null
                        : escapeHtml(rateText(t.survival_rate))) +
            '</div>';
    }

    /* Technician's remaining stock: overall, then per received batch. Live from the server. */
    let stockHtml = '';
    const ts = data.technician_stock;
    if (ts) {
        // "N" with a hover card listing every farmer who received it and how many.
        const hoverFarmers = (count, farmers, title) => {
            if (!count) return '<span class="fd-na">0</span>';
            const list = (Array.isArray(farmers) ? farmers : []).map(fm =>
                '<div class="fd-tip-row"><span>' + escapeHtml(fm.name) +
                    (fm.barangay ? ' <span class="fd-sub">Brgy. ' + escapeHtml(fm.barangay) + '</span>' : '') +
                '</span><b>' + escapeHtml(fm.qty) + '</b></div>'
            ).join('');
            return '<span class="fd-hover" tabindex="0"><span class="fd-hover-val">' + escapeHtml(count) + '</span>' +
                '<div class="fd-tip"><div class="fd-tip-title">' + escapeHtml(title) + '</div>' +
                (list || '<div class="fd-sub">No beneficiary details.</div>') + '</div></span>';
        };

        const stockRows = (Array.isArray(ts.by_batch) ? ts.by_batch : []).map(b =>
            '<tr class="table-light">' +
                '<td><b>' + escapeHtml(b.batch_label) + '</b>' +
                    (b.date_received ? '<div class="fd-sub">Received ' + escapeHtml(b.date_received) + '</div>' : '') + '</td>' +
                '<td class="fd-num fd-num-col"><b>' + fmtVal(b.received) + '</b></td>' +
                '<td class="fd-num fd-num-col">' + hoverFarmers(b.distributed, b.farmers, b.batch_label + ' - given to') + '</td>' +
                '<td class="fd-num fd-num-col"><b>' + fmtVal(b.left) + '</b></td>' +
            '</tr>' +
            (Array.isArray(b.items) ? b.items : []).map(i =>
                '<tr>' +
                    '<td class="ps-4">' + escapeHtml(i.variety || i.seedling_name || '—') +
                        (i.seedling_name && i.variety ? ' <span class="fd-sub">' + escapeHtml(i.seedling_name) + '</span>' : '') + '</td>' +
                    '<td class="fd-num fd-num-col">' + fmtVal(i.received) + '</td>' +
                    '<td class="fd-num fd-num-col">' + hoverFarmers(i.distributed, i.farmers,
                        b.batch_label + ' - ' + (i.variety || i.seedling_name || '') + ' given to') + '</td>' +
                    '<td class="fd-num fd-num-col">' + fmtVal(i.left) + '</td>' +
                '</tr>'
            ).join('')
        ).join('');

        stockHtml =
            '<div class="fd-sec-title">Your Stock Left <span class="fd-count">hover a Distributed number to see the beneficiaries</span></div>' +
            '<div class="fd-stats">' +
                strip('Received from Admin', ts.received) +
                strip('Distributed to Beneficiaries', ts.distributed) +
                strip('Total Seedlings Left', ts.total, 'fd-green') +
            '</div>' +
            (stockRows
                ? '<div class="fd-stock-wrap"><table class="fd-table">' +
                    '<thead><tr><th>Batch (from Admin) / Variety</th><th class="fd-num">Received</th><th class="fd-num">Distributed</th><th class="fd-num">Left</th></tr></thead>' +
                    '<tbody>' + stockRows + '</tbody></table></div>'
                : '<div class="fd-empty">No stock recorded.</div>');
    }

    let monitoringHtml = '<div class="fd-sec-title">Latest Monitoring</div>' +
        '<div class="fd-na">No monitoring records yet.</div>';
    if (data.monitoring) {
        const m = data.monitoring;
        monitoringHtml =
            '<div class="fd-sec-title">Latest Monitoring</div>' +
            '<div class="fd-stats">' +
                strip('Survival Rate', m.survival_rate, 'fd-green') +
                strip('Surviving', m.surviving, 'fd-green') +
                strip('Died', m.died, 'fd-red') +
                strip('Good', m.good, 'fd-green') +
                strip('At Risk', m.at_risk, 'fd-warn') +
                strip('Critical', m.critical, 'fd-red') +
            '</div>' +
            '<div class="fd-info-row"><span>Leaf Color</span><b>' + fmtVal(m.leaf_color) + '</b></div>' +
            '<div class="fd-info-row"><span>Pests Detected</span><b>' + fmtVal(m.pests) + '</b></div>' +
            '<div class="fd-info-row"><span>Latest Monitoring</span><b>' + fmtVal(m.latest_date) + '</b></div>';
    }

    const toggleAll = farmerBatches.length > 1
        ? '<span class="fd-count">' +
            '<button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-fd-action="expand-all">Expand all</button>' +
            ' &middot; ' +
            '<button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-fd-action="collapse-all">Collapse all</button>' +
          '</span>'
        : '';

    return '' +
        '<div class="fd-panel">' +
            '<div class="fd-records">' +
                '<div class="fd-records-head">' +
                    '<div>' +
                        '<div class="fd-head">' + escapeHtml(f.name || 'Beneficiary') + '</div>' +
                        '<div class="fd-sub">' +
                            escapeHtml([f.municipality, f.barangay, f.province].filter(Boolean).join(', ') || 'Location not set') +
                        '</div>' +
                    '</div>' +
                    '<div class="fd-info-row"><span>Farm Location</span><b>' + location + '</b></div>' +
                '</div>' +
                totalsHtml +
                '<div class="fd-sec-title">Distribution by Batch ' + toggleAll + '</div>' +
                batchListHtml +
                stockHtml +
                monitoringHtml +
            '</div>' +
        '</div>';
}

function selectFarmerForLocation(farmer) {
    document.querySelectorAll('#farmLocationFarmerList .farmer-list-item').forEach(row => row.classList.remove('active'));
    if (farmer.listRow) farmer.listRow.classList.add('active');

    activeManualFarmer = farmer;
    if (farmLocationFarmerSelect) farmLocationFarmerSelect.value = String(farmer.farmer_id);

    if (farmMarker && farmMap) {
        farmMap.removeLayer(farmMarker);
        farmMarker = null;
    }

    const coordinates = isValidCoordinate(farmer.latitude, farmer.longitude)
        ? { latitude: parseFloat(farmer.latitude), longitude: parseFloat(farmer.longitude) }
        : null;

    if (coordinates) {
        setFarmLocation(coordinates.latitude, coordinates.longitude);
        if (farmLocationMunicipalitySummary) {
            farmLocationMunicipalitySummary.textContent = `${farmer.first_name} ${farmer.last_name}'s saved location is shown on the map. Click Save Location to keep edits.`;
        }
    } else {
        farmLatitude.value = '';
        farmLongitude.value = '';
        if (farmLocationMunicipalitySummary) {
            farmLocationMunicipalitySummary.textContent = `Click the map to set ${farmer.first_name} ${farmer.last_name}'s farm location.`;
        }
    }

    // Records render inline below the map for this farmer only.
    showFarmerRecords(farmer);
    document.getElementById('farmFarmerRecords')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function renderFarmerList(farmers, emptyMessage) {
    if (!farmLocationFarmerList) return;
    farmLocationFarmerList.innerHTML = '';

    if (!farmers.length) {
        const empty = document.createElement('div');
        empty.className = 'farmer-list-empty';
        empty.textContent = emptyMessage || 'No beneficiaries who received seedlings match this filter.';
        farmLocationFarmerList.appendChild(empty);
        return;
    }

    // Counts per municipality and per municipality/barangay for the group headers.
    const municipalityCounts = {};
    const barangayCounts = {};
    farmers.forEach(farmer => {
        municipalityCounts[farmer.municipality_key] = (municipalityCounts[farmer.municipality_key] || 0) + 1;
        const key = farmer.municipality_key + BARANGAY_VALUE_SEP + farmer.barangay_key;
        barangayCounts[key] = (barangayCounts[key] || 0) + 1;
    });

    let lastMunicipality = null;
    let lastBarangay = null;

    farmers.forEach((farmer) => {
        if (farmer.municipality_key !== lastMunicipality) {
            lastMunicipality = farmer.municipality_key;
            lastBarangay = null;
            const header = document.createElement('div');
            header.className = 'farmer-group-municipality';
            header.textContent = `${lastMunicipality} (${municipalityCounts[lastMunicipality]})`;
            farmLocationFarmerList.appendChild(header);
        }
        if (farmer.barangay_key !== lastBarangay) {
            lastBarangay = farmer.barangay_key;
            const header = document.createElement('div');
            header.className = 'farmer-group-barangay';
            const label = lastBarangay === NO_BARANGAY_LABEL ? lastBarangay : `Brgy. ${lastBarangay}`;
            header.textContent = `${label} (${barangayCounts[lastMunicipality + BARANGAY_VALUE_SEP + lastBarangay]})`;
            farmLocationFarmerList.appendChild(header);
        }

        const row = document.createElement('div');
        row.className = 'list-group-item farmer-list-item d-flex justify-content-between align-items-center gap-3';
        row.dataset.farmerId = String(farmer.farmer_id);
        row.setAttribute('role', 'button');
        row.setAttribute('tabindex', '0');
        row.innerHTML = `<div><div class="fw-semibold"></div><div class="small location-status"></div></div><button type="button" class="btn btn-sm btn-outline-success set-location-btn">Set Location</button>`;
        row.querySelector('.fw-semibold').textContent = `${farmer.first_name} ${farmer.last_name}`;
        row.addEventListener('click', () => selectFarmerForLocation(farmer));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                selectFarmerForLocation(farmer);
            }
        });
        farmLocationFarmerList.appendChild(row);
        farmer.listRow = row;
        farmer.locationStatus = row.querySelector('.location-status');
        farmer.setLocationButton = row.querySelector('.set-location-btn');
    });
}

function updateFarmerLocationStatus(farmer, hasLocation, approximate) {
    if (!farmer.locationStatus) return;
    farmer.locationStatus.textContent = !hasLocation ? 'Location Not Set'
        : (approximate ? 'Approximate (from address) - please confirm' : 'Location Set');
    farmer.locationStatus.className = `small location-status ${!hasLocation ? 'text-warning' : (approximate ? 'text-warning' : 'text-success')}`;
    farmer.setLocationButton.classList.toggle('d-none', hasLocation && !approximate);
}

function populateBarangayOptions() {
    if (!farmLocationBarangaySelect) return;

    const selectedMunicipality = farmLocationMunicipalitySelect ? farmLocationMunicipalitySelect.value : '';
    const previous = farmLocationBarangaySelect.value;

    const barangaysByMunicipality = {};
    allDistributedFarmers.forEach(farmer => {
        if (selectedMunicipality && farmer.municipality_key !== selectedMunicipality) return;
        if (!barangaysByMunicipality[farmer.municipality_key]) {
            barangaysByMunicipality[farmer.municipality_key] = new Set();
        }
        barangaysByMunicipality[farmer.municipality_key].add(farmer.barangay_key);
    });

    farmLocationBarangaySelect.innerHTML = '';
    const allOption = document.createElement('option');
    allOption.value = '';
    allOption.textContent = selectedMunicipality ? 'All Barangays' : '-- Choose Barangay --';
    farmLocationBarangaySelect.appendChild(allOption);

    Object.keys(barangaysByMunicipality).sort(compareText).forEach(municipalityName => {
        // With no municipality chosen, barangays are grouped under their municipality.
        let parent = farmLocationBarangaySelect;
        if (!selectedMunicipality) {
            parent = document.createElement('optgroup');
            parent.label = municipalityName;
            farmLocationBarangaySelect.appendChild(parent);
        }
        Array.from(barangaysByMunicipality[municipalityName]).sort(compareText).forEach(barangayName => {
            const option = document.createElement('option');
            option.value = municipalityName + BARANGAY_VALUE_SEP + barangayName;
            option.textContent = barangayName;
            parent.appendChild(option);
        });
    });

    if (previous && Array.from(farmLocationBarangaySelect.options).some(option => option.value === previous)) {
        farmLocationBarangaySelect.value = previous;
    }
}

function getFilteredFarmers() {
    const selectedMunicipality = farmLocationMunicipalitySelect ? farmLocationMunicipalitySelect.value : '';
    const barangayValue = farmLocationBarangaySelect ? farmLocationBarangaySelect.value : '';

    let barangayMunicipality = '';
    let barangayName = '';
    if (barangayValue) {
        const index = barangayValue.indexOf(BARANGAY_VALUE_SEP);
        barangayMunicipality = barangayValue.slice(0, index);
        barangayName = barangayValue.slice(index + BARANGAY_VALUE_SEP.length);
    }

    // Hidden by default: no municipality and no barangay means no beneficiaries.
    if (!selectedMunicipality && !barangayValue) return [];

    return allDistributedFarmers
        .filter(farmer =>
            (!selectedMunicipality || farmer.municipality_key === selectedMunicipality) &&
            (!barangayValue || (farmer.municipality_key === barangayMunicipality && farmer.barangay_key === barangayName))
        )
        .sort((a, b) =>
            compareText(a.municipality_key, b.municipality_key) ||
            compareText(a.barangay_key, b.barangay_key) ||
            compareText(a.last_name + ' ' + a.first_name, b.last_name + ' ' + b.first_name)
        );
}

/* This list only holds beneficiaries who received seedlings, while the Beneficiary
 * List holds everyone. Say how many in the chosen place are not shown here, so the
 * two counts can be reconciled instead of looking like a mistake. */
function getNotReceivedNote(shownFarmers) {
    const municipalities = new Set(shownFarmers.map(f => f.municipality_key));
    let total = 0;
    municipalities.forEach(municipalityName => {
        const byBarangay = beneficiaryTotals[municipalityName] || {};
        const barangayValue = farmLocationBarangaySelect ? farmLocationBarangaySelect.value : '';
        if (barangayValue) {
            const norm = barangayValue.slice(barangayValue.indexOf(BARANGAY_VALUE_SEP) + BARANGAY_VALUE_SEP.length);
            const key = norm === NO_BARANGAY_LABEL ? '' : norm.toLowerCase();
            total += byBarangay[key] || 0;
        } else {
            total += Object.values(byBarangay).reduce((sum, n) => sum + n, 0);
        }
    });
    const missing = total - shownFarmers.length;
    return missing > 0
        ? ` ${missing} other beneficiar${missing === 1 ? 'y' : 'ies'} here ${missing === 1 ? 'has' : 'have'} not received seedlings yet.`
        : '';
}

function fitMapToMarkers() {
    if (!farmMap || !farmLocationMarkers.length) return;
    const bounds = L.latLngBounds(farmLocationMarkers.map(marker => marker.getLatLng()));
    if (bounds.isValid()) {
        farmMap.fitBounds(bounds.pad(0.25), { maxZoom: 15 });
    }
}

// Renders the beneficiaries (list + map pins) for the current Municipality /
// Barangay filter. With no filter chosen, nothing is shown.
async function applyMapFilters() {
    if (!farmLocationMunicipalitySelect || !farmLocationFarmerSelect) return;

    // A newer filter change makes any still-running geocoding pass a no-op.
    const token = ++mapRenderToken;
    const isStale = () => token !== mapRenderToken;

    const selectedMunicipality = farmLocationMunicipalitySelect.value;
    const barangayValue = farmLocationBarangaySelect ? farmLocationBarangaySelect.value : '';
    const farmers = getFilteredFarmers();

    const hasFilter = Boolean(selectedMunicipality || barangayValue);
    let scopeLabel = selectedMunicipality;
    if (barangayValue) {
        const index = barangayValue.indexOf(BARANGAY_VALUE_SEP);
        const barangayMunicipality = barangayValue.slice(0, index);
        const barangayName = barangayValue.slice(index + BARANGAY_VALUE_SEP.length);
        scopeLabel = (barangayName === NO_BARANGAY_LABEL ? barangayName : 'Brgy. ' + barangayName) + ', ' + barangayMunicipality;
    }

    clearFarmLocationMarkers();
    // Records belong to one farmer at a time, so a filter change must not
    // leave the previous farmer's batches (or a half-placed pin) on screen.
    clearFarmerRecords();
    activeManualFarmer = null;
    if (farmMarker && farmMap) {
        farmMap.removeLayer(farmMarker);
        farmMarker = null;
    }
    farmLatitude.value = '';
    farmLongitude.value = '';

    farmLocationFarmerSelect.innerHTML = '<option value="">-- Choose Beneficiary --</option>';
    if (farmLocationUnavailable) farmLocationUnavailable.textContent = '';
    renderFarmerList(
        farmers,
        hasFilter ? null : 'Choose a municipality or barangay to display the beneficiaries who received seedlings.'
    );

    if (!farmers.length) {
        farmLocationFarmerSelect.disabled = true;
        if (farmLocationMunicipalitySummary) {
            farmLocationMunicipalitySummary.textContent = hasFilter
                ? `No beneficiaries who received seedlings were found in ${scopeLabel}.`
                : 'Choose a municipality or barangay to display the beneficiaries who received seedlings.';
        }
        if (farmMap && !hasFilter) {
            farmMap.setView([12.8797, 121.7740], 6);
        }
        return;
    }

    // Pass 1: everyone with a saved location is pinned immediately.
    const pending = [];
    for (const farmer of farmers) {
        const option = document.createElement('option');
        option.value = String(farmer.farmer_id);
        option.textContent = `${farmer.first_name} ${farmer.last_name} (Brgy. ${farmer.barangay || 'N/A'})`;
        option.setAttribute('data-latitude', farmer.latitude || '');
        option.setAttribute('data-longitude', farmer.longitude || '');
        option.setAttribute('data-house-no', farmer.house_no || '');
        option.setAttribute('data-barangay', farmer.barangay || '');
        option.setAttribute('data-municipality', farmer.municipality || '');
        option.setAttribute('data-province', farmer.province || '');
        farmLocationFarmerSelect.appendChild(option);
        farmer.optionEl = option;

        if (isValidCoordinate(farmer.latitude, farmer.longitude)) {
            addFarmerMarker(farmer, { latitude: parseFloat(farmer.latitude), longitude: parseFloat(farmer.longitude) });
            updateFarmerLocationStatus(farmer, true);
        } else {
            pending.push(farmer);
        }
    }
    farmLocationFarmerSelect.disabled = false;
    fitMapToMarkers();

    const notReceivedNote = getNotReceivedNote(farmers);
    if (farmLocationMunicipalitySummary) {
        farmLocationMunicipalitySummary.textContent = (pending.length
            ? `${farmLocationMarkers.length} of ${farmers.length} beneficiaries shown in ${scopeLabel}. Finding ${pending.length} more location(s)...`
            : `${farmLocationMarkers.length} beneficiary location(s) shown in ${scopeLabel}.`) + notReceivedNote;
    }

    // Pass 2: look up the rest from their address (spaced out to respect the
    // geocoder's usage limit) and save what is found.
    const unavailableFarmers = [];
    for (let i = 0; i < pending.length; i++) {
        const farmer = pending[i];
        const coordinates = await geocodeFarmer(farmer);
        if (isStale()) return;

        if (!coordinates) {
            unavailableFarmers.push(`${farmer.first_name} ${farmer.last_name}`);
            updateFarmerLocationStatus(farmer, false);
        } else {
            farmer.latitude = coordinates.latitude;
            farmer.longitude = coordinates.longitude;
            farmer.optionEl.setAttribute('data-latitude', coordinates.latitude.toFixed(6));
            farmer.optionEl.setAttribute('data-longitude', coordinates.longitude.toFixed(6));
            // Address lookups are only a guess: show the pin, but do NOT save it.
            // The technician must confirm it (Set Location -> Save Location).
            farmer.approximate = true;
            addFarmerMarker(farmer, coordinates);
            updateFarmerLocationStatus(farmer, true, true);
        }

        if (i < pending.length - 1) {
            await sleep(1100);
            if (isStale()) return;
        }
    }

    fitMapToMarkers();

    if (farmLocationMunicipalitySummary) {
        farmLocationMunicipalitySummary.textContent = `${farmLocationMarkers.length} of ${farmers.length} beneficiary location(s) shown in ${scopeLabel}.` + notReceivedNote;
    }
    if (farmLocationUnavailable && unavailableFarmers.length) {
        farmLocationUnavailable.textContent = `Location Not Set: ${unavailableFarmers.join(', ')}`;
    }
}

function updateFarmLocation() {
    if (!farmerSelect || !farmLocationBox) return;

    const selectedOption = farmerSelect.querySelector('.farmer-checkbox:checked');
    const latitude = selectedOption ? selectedOption.getAttribute('data-latitude') : '';
    const longitude = selectedOption ? selectedOption.getAttribute('data-longitude') : '';

    if (latitude && longitude) {
        const mapsUrl = `https://www.google.com/maps?q=${encodeURIComponent(latitude)},${encodeURIComponent(longitude)}`;
        farmLocationBox.innerHTML = `
            <div class="fw-bold small text-success mb-2">Designated Farm Location</div>
            <div class="small text-muted mb-2">Latitude: <span class="fw-semibold text-dark">${escapeHtml(latitude)}</span></div>
            <div class="small text-muted mb-2">Longitude: <span class="fw-semibold text-dark">${escapeHtml(longitude)}</span></div>
            <a href="${mapsUrl}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-success">Open in Maps</a>
        `;
    } else {
        const selectedCount = farmerSelect.querySelectorAll('.farmer-checkbox:checked').length;
        farmLocationBox.innerHTML = selectedCount
            ? '<div class="small text-muted">No designated farm location is available for the selected beneficiaries.</div>'
            : '<div class="small text-muted">Select one or more beneficiaries to view their designated farm location.</div>';
    }
}

function updateCurrentBatch() {
    if (!farmerSelect || !currentBatchBox) return;

    const selectedOption = farmerSelect.querySelector('.farmer-checkbox:checked');
    const selectedCount = farmerSelect.querySelectorAll('.farmer-checkbox:checked').length;
    const farmerId = selectedOption ? selectedOption.value : '';

    if (!selectedCount) {
        currentBatchBox.classList.add('d-none');
        return;
    }

    const batchId = selectedOption.getAttribute('data-batch-id');
    const batchLabel = selectedOption.getAttribute('data-batch-label');

    currentBatchBox.classList.remove('d-none');

    if (batchId) {
        currentBatchLabel.textContent = selectedCount > 1 ? `${selectedCount} beneficiaries selected; first beneficiary: ${batchLabel}` : batchLabel;
        closeBatchBtn.classList.add('d-none');
        closeBatchBtn.dataset.farmerId = farmerId;
    } else {
        currentBatchLabel.textContent = selectedCount > 1 ? `${selectedCount} beneficiaries selected` : 'New batch will be started automatically';
        closeBatchBtn.classList.add('d-none');
    }
}

if (farmerSelect) {
    farmerSelect.addEventListener('change', () => {
        updateSelectedFarmerDisplay();
        updateFarmLocation();
        updateCurrentBatch();
        // Each newly ticked farmer needs their own allocation, so open their
        // window to pick the varieties and quantities.
        syncFarmerSelection();
    });
    updateSelectedFarmerDisplay();
    updateFarmLocation();
    updateCurrentBatch();
}

if (farmerSearch) {
    farmerSearch.addEventListener('input', applyBeneficiaryFilters);
    farmerSearch.addEventListener('keyup', applyBeneficiaryFilters);
    // The dropdown closes on any outside click, so typing inside it
    // would otherwise dismiss the menu.
    farmerSearch.addEventListener('click', event => event.stopPropagation());
}

if (farmerFilterMunicipality) {
    farmerFilterMunicipality.addEventListener('change', function () {
        farmerFilterBarangay.value = '';
        populateFarmerFilterBarangays();
        applyBeneficiaryFilters();
    });
    farmerFilterMunicipality.addEventListener('click', event => event.stopPropagation());
}

if (farmerFilterBarangay) {
    farmerFilterBarangay.addEventListener('change', applyBeneficiaryFilters);
    farmerFilterBarangay.addEventListener('click', event => event.stopPropagation());
}

if (farmerFilterReset) {
    farmerFilterReset.addEventListener('click', function () {
        farmerSearch.value = '';
        farmerFilterMunicipality.value = '';
        farmerFilterBarangay.value = '';
        populateFarmerFilterBarangays();
        applyBeneficiaryFilters();
    });
}

if (closeBatchBtn) {
    closeBatchBtn.addEventListener('click', () => {
        const farmerId = closeBatchBtn.dataset.farmerId;
        if (!farmerId) return;
        if (!confirm('Mark the current batch for this beneficiary as completed? The next distribution will automatically start a new batch.')) return;

        fetch('complete_batch.php', {
            method: 'POST',
            body: new URLSearchParams({ farmer_id: farmerId })
        }).then(r => r.json()).then(json => {
            if (json.success) {
                const selectedOption = farmerSelect.querySelector('.farmer-checkbox:checked');
                selectedOption?.setAttribute('data-batch-id', '');
                selectedOption?.setAttribute('data-batch-label', '');
                updateCurrentBatch();
                showResultModal(true, 'Batch Completed', 'The next distribution to this beneficiary will start a new batch.');
            } else {
                showResultModal(false, 'Could Not Complete Batch', json.error || 'Unknown error');
            }
        }).catch(() => showResultModal(false, 'Network Error', 'Could not reach server'));
    });
}

function setFarmLocation(lat, lng) {
    if (!farmLatitude || !farmLongitude) return;

    const parsedLat = parseFloat(lat);
    const parsedLng = parseFloat(lng);

    if (Number.isNaN(parsedLat) || Number.isNaN(parsedLng)) return;

    farmLatitude.value = parsedLat.toFixed(6);
    farmLongitude.value = parsedLng.toFixed(6);

    if (activeManualFarmer) {
        activeManualFarmer.latitude = parsedLat;
        activeManualFarmer.longitude = parsedLng;
        updateFarmerLocationStatus(activeManualFarmer, true);
        if (farmLocationMunicipalitySummary) {
            farmLocationMunicipalitySummary.textContent = `Location selected for ${activeManualFarmer.first_name} ${activeManualFarmer.last_name}. Click Save Location to keep it.`;
        }
    }

    if (farmMap) {
        if (!farmMarker) {
            farmMarker = L.marker([parsedLat, parsedLng], { draggable: true }).addTo(farmMap);
            farmMarker.on('dragend', function (event) {
                const position = event.target.getLatLng();
                setFarmLocation(position.lat, position.lng);
            });
        } else {
            farmMarker.setLatLng([parsedLat, parsedLng]);
        }
        farmMap.setView([parsedLat, parsedLng], 13);
    }
}

function populateFarmLocationFields() {
    if (!farmLocationFarmerSelect || !farmLatitude || !farmLongitude) return;

    const selectedOption = farmLocationFarmerSelect.options[farmLocationFarmerSelect.selectedIndex];
    const latitude = selectedOption ? selectedOption.getAttribute('data-latitude') : '';
    const longitude = selectedOption ? selectedOption.getAttribute('data-longitude') : '';

    if (latitude && longitude) {
        setFarmLocation(latitude, longitude);
    } else {
        farmLatitude.value = '';
        farmLongitude.value = '';
    }
}

// --- Manual latitude / longitude entry ---

// The beneficiary being edited: the one chosen via "Set Location", or the one
// whose pin was clicked on the map (the hidden select always tracks that).
function getEditingFarmer() {
    if (activeManualFarmer) return activeManualFarmer;
    const id = farmLocationFarmerSelect ? farmLocationFarmerSelect.value : '';
    if (!id) return null;
    return allDistributedFarmers.find(f => String(f.farmer_id) === String(id)) || null;
}

function isCoordinateText(value, limit) {
    return /^-?\d+(\.\d+)?$/.test(value) && Math.abs(parseFloat(value)) <= limit;
}

// Typing or changing either box moves the draggable pin to match. The text the
// person typed is never rewritten here, so editing mid-number is safe.
function applyManualCoordinates(pan) {
    if (!farmLatitude || !farmLongitude) return;

    const latText = farmLatitude.value.trim();
    const lngText = farmLongitude.value.trim();
    const latOk = isCoordinateText(latText, 90);
    const lngOk = isCoordinateText(lngText, 180);

    farmLatitude.classList.toggle('is-invalid', latText !== '' && !latOk);
    farmLongitude.classList.toggle('is-invalid', lngText !== '' && !lngOk);

    if (!latOk || !lngOk) {
        if (farmLocationMunicipalitySummary && (latText !== '' || lngText !== '')
            && (farmLatitude.classList.contains('is-invalid') || farmLongitude.classList.contains('is-invalid'))) {
            farmLocationMunicipalitySummary.textContent =
                'Latitude must be between -90 and 90, and Longitude between -180 and 180 (numbers only, use a dot for decimals).';
        }
        return;
    }

    const farmer = getEditingFarmer();
    if (!farmer) {
        if (farmLocationMunicipalitySummary) {
            farmLocationMunicipalitySummary.textContent = 'Select a beneficiary from the list first, then enter the coordinates.';
        }
        return;
    }
    activeManualFarmer = farmer;
    if (farmLocationFarmerSelect) farmLocationFarmerSelect.value = String(farmer.farmer_id);

    const lat = parseFloat(latText);
    const lng = parseFloat(lngText);
    farmer.latitude = lat;
    farmer.longitude = lng;
    farmer.approximate = false;
    updateFarmerLocationStatus(farmer, true, false);

    if (farmMap) {
        if (!farmMarker) {
            farmMarker = L.marker([lat, lng], { draggable: true }).addTo(farmMap);
            farmMarker.on('dragend', function (event) {
                const position = event.target.getLatLng();
                setFarmLocation(position.lat, position.lng);
            });
        } else {
            farmMarker.setLatLng([lat, lng]);
        }
        if (pan) farmMap.setView([lat, lng], Math.max(farmMap.getZoom(), 13));
    }

    // Rough bounding box of the Philippines: catches the common swapped lat/lng mistake.
    const outsidePH = lat < 4 || lat > 22 || lng < 116 || lng > 127;
    if (farmLocationMunicipalitySummary) {
        farmLocationMunicipalitySummary.textContent = outsidePH
            ? 'These coordinates are outside the Philippines. Please double-check: Latitude comes first (about 10-12), then Longitude (about 122-124).'
            : `Location entered for ${farmer.first_name} ${farmer.last_name}. Click Save Location to keep it.`;
    }
}

if (farmLatitude && farmLongitude) {
    [farmLatitude, farmLongitude].forEach(input => {
        input.addEventListener('input', () => applyManualCoordinates(false));
        input.addEventListener('change', () => applyManualCoordinates(true));
        // "10.7202, 122.5621" copied from Google Maps fills both boxes at once.
        input.addEventListener('paste', event => {
            const text = ((event.clipboardData || window.clipboardData).getData('text') || '').trim();
            const match = text.match(/^(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)$/);
            if (!match) return;
            event.preventDefault();
            farmLatitude.value = match[1];
            farmLongitude.value = match[2];
            applyManualCoordinates(true);
        });
    });
}

// --- Address-based geocoding for the Designate Farm Location section ---

function getSelectedFarmerAddress() {
    if (!farmLocationFarmerSelect) return null;
    const opt = farmLocationFarmerSelect.options[farmLocationFarmerSelect.selectedIndex];
    if (!opt || !opt.value) return null;
    return {
        barangay: opt.getAttribute('data-barangay') || '',
        municipality: opt.getAttribute('data-municipality') || '',
        province: opt.getAttribute('data-province') || ''
    };
}

function updateFarmerAddressDisplay() {
    if (!farmerAddressText || !useAddressBtn) return;

    const addr = getSelectedFarmerAddress();
    if (!addr || (!addr.barangay && !addr.municipality && !addr.province)) {
        farmerAddressText.textContent = '—';
        useAddressBtn.disabled = true;
        return;
    }

    farmerAddressText.textContent = 'Address: ' + [addr.barangay, addr.municipality, addr.province].filter(Boolean).join(', ');
    useAddressBtn.disabled = false;
}

async function geocodeFarmerAddress() {
    const addr = getSelectedFarmerAddress();
    if (!addr) return;

    const query = [addr.barangay, addr.municipality, addr.province, 'Philippines'].filter(Boolean).join(', ');
    const originalHtml = useAddressBtn.innerHTML;
    useAddressBtn.disabled = true;
    useAddressBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Locating...';

    try {
        const url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=ph&q=' + encodeURIComponent(query);
        const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
        const results = await res.json();

        if (results && results.length > 0) {
            setFarmLocation(results[0].lat, results[0].lon);
            if (farmMap) {
                farmMap.setView([parseFloat(results[0].lat), parseFloat(results[0].lon)], 14);
            }
        } else {
            showResultModal(false, 'Address Not Found', 'Could not find coordinates for this address. Please place the marker manually on the map.');
        }
    } catch (err) {
        showResultModal(false, 'Network Error', 'Could not reach the geocoding service.');
    } finally {
        useAddressBtn.disabled = false;
        useAddressBtn.innerHTML = originalHtml;
    }
}

if (useAddressBtn) {
    useAddressBtn.addEventListener('click', geocodeFarmerAddress);
}

function initFarmLocationMap() {
    const mapContainer = document.getElementById('farmLocationMap');
    if (!mapContainer || typeof L === 'undefined') return;

    const defaultLat = 12.8797;
    const defaultLng = 121.7740;

    farmMap = L.map('farmLocationMap').setView([defaultLat, defaultLng], 6);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
    }).addTo(farmMap);

    farmMap.on('click', function (event) {
        if (activeManualFarmer) {
            setFarmLocation(event.latlng.lat, event.latlng.lng);
        }
    });

    if (farmLocationFarmerSelect) {
        populateFarmLocationFields();
    }
    // Default view: map and list are empty until a Municipality or Barangay
    // is chosen.
    populateBarangayOptions();
    applyMapFilters();
}

if (farmLocationFarmerSelect) {
    farmLocationFarmerSelect.addEventListener('change', () => {
        populateFarmLocationFields();
        updateFarmerAddressDisplay();
    });
}

if (farmLocationMunicipalitySelect) {
    farmLocationMunicipalitySelect.addEventListener('change', () => {
        populateBarangayOptions();
        applyMapFilters();
    });
}
if (farmLocationBarangaySelect) {
    farmLocationBarangaySelect.addEventListener('change', applyMapFilters);
}
if (farmLocationResetFilters) {
    farmLocationResetFilters.addEventListener('click', () => {
        if (farmLocationMunicipalitySelect) farmLocationMunicipalitySelect.value = '';
        populateBarangayOptions();
        if (farmLocationBarangaySelect) farmLocationBarangaySelect.value = '';
        applyMapFilters();
    });
}

const farmLocationForm = document.getElementById('farmLocationForm');
if (farmLocationForm) {
    farmLocationForm.addEventListener('submit', async (event) => {
        event.preventDefault();

        const editingFarmer = getEditingFarmer();
        if (!editingFarmer || !isCoordinateText(farmLatitude.value.trim(), 90) || !isCoordinateText(farmLongitude.value.trim(), 180)) {
            showResultModal(false, 'Location Required', 'Select a beneficiary, then type the Latitude and Longitude (or click the map) before saving.');
            return;
        }
        activeManualFarmer = editingFarmer;

        const saveButton = document.getElementById('saveFarmLocationBtn');
        const originalText = saveButton ? saveButton.textContent : 'Save Location';
        if (saveButton) {
            saveButton.disabled = true;
            saveButton.textContent = 'Saving...';
        }

        try {
            const response = await fetch(farmLocationForm.action, {
                method: 'POST',
                body: new FormData(farmLocationForm)
            });
            // The server answers with a redirect; only ?farm_location=success means it was saved.
            if (!response.ok || response.url.indexOf('farm_location=success') === -1) throw new Error('Save failed');
            activeManualFarmer.approximate = false;

            const coordinates = { latitude: parseFloat(farmLatitude.value), longitude: parseFloat(farmLongitude.value) };
            addFarmerMarker(activeManualFarmer, coordinates);
            if (farmMarker && farmMap) {
                farmMap.removeLayer(farmMarker);
                farmMarker = null;
            }
            updateFarmerLocationStatus(activeManualFarmer, true, false);
            showResultModal(true, 'Location Saved', `${activeManualFarmer.first_name} ${activeManualFarmer.last_name}'s farm pin is now on the map.`);
            activeManualFarmer = null;
        } catch (error) {
            showResultModal(false, 'Save Failed', 'The farm location could not be saved. Please try again.');
        } finally {
            if (saveButton) {
                saveButton.disabled = false;
                saveButton.textContent = originalText;
            }
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initFarmLocationMap);
} else {
    initFarmLocationMap();
}

// ---------------------------------------------------------------------------
// Per-farmer allocation modal
//
// Every selected farmer opens their own window where the technician picks the
// seedling variety from a dropdown of what is actually in stock and enters a
// quantity for it, and can add further lines to give that same farmer more
// than one variety. State is kept per farmer so switching between farmers
// never loses what was already entered.
//
// A line is capped at the variety's stock minus everything every OTHER line
// has already committed, so the total can never be over-allocated even though
// each farmer's quantity is independent.
// ---------------------------------------------------------------------------

const catalogEl = document.getElementById('allocationCatalog');
const varietyCatalog = catalogEl ? JSON.parse(catalogEl.textContent) : [];
const catalogByKey = {};
const stockByKey = {};
varietyCatalog.forEach(function (v) {
    catalogByKey[v.key] = v;
    stockByKey[v.key] = v.stock;
});

// farmerId (number) -> [{ key: '26|seedling', qty: '5' }, ...]
const allocationState = {};
let activeModalFarmerId = null;
let modalQueue = [];

const allocationModalEl = document.getElementById('allocationModal');
const allocationModal = allocationModalEl && typeof AppModal !== 'undefined'
    ? new AppModal(allocationModalEl)
    : null;

function farmerCheckboxFor(id) {
    return document.querySelector('.farmer-checkbox[value="' + id + '"]');
}

function getSelectedFarmerIds() {
    return Array.from(document.querySelectorAll('#farmerSelect .farmer-checkbox:checked'))
        .map(function (cb) { return Number(cb.value); });
}

function getSelectedFarmerCount() {
    return getSelectedFarmerIds().length;
}

function formatNumber(value) {
    return Number(value).toLocaleString();
}

function farmerNameFor(id) {
    const cb = farmerCheckboxFor(id);
    return (cb && cb.dataset.farmerName) ? cb.dataset.farmerName : ('Beneficiary #' + id);
}

function escapeHtml(value) {
    return String(value === undefined || value === null ? '' : value).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

// Stock left for this variety once every OTHER line (in every farmer's list) has
// taken its share. The line's own current value is deliberately excluded.
function remainingFor(key, farmerId, lineIndex) {
    let used = 0;
    Object.keys(allocationState).forEach(function (fid) {
        allocationState[fid].forEach(function (line, idx) {
            if (Number(fid) === farmerId && idx === lineIndex) return;
            const qty = parseInt(line.qty, 10) || 0;
            if (qty > 0 && line.key === key) used += qty;
        });
    });
    return (stockByKey[key] || 0) - used;
}

function addModalLine(farmerId, key, qty) {
    if (!allocationState[farmerId]) allocationState[farmerId] = [];
    allocationState[farmerId].push({ key: key || '', qty: (qty === undefined || qty === null) ? '' : String(qty) });
}

function renderModalRows() {
    const body = document.getElementById('allocationModalBody');
    if (!body) return;

    const lines = allocationState[activeModalFarmerId] || [];
    body.innerHTML = '';

    if (varietyCatalog.length === 0) {
        body.innerHTML = '<tr><td colspan="4" class="text-muted small">No varieties in your inventory yet.</td></tr>';
        const saveBtn = document.getElementById('saveAllocationBtn');
        if (saveBtn) saveBtn.disabled = true;
        return;
    }

    if (lines.length === 0) {
        body.innerHTML = '<tr><td colspan="4" class="text-muted small">No variety added yet — use “Add Another Variety”.</td></tr>';
    }

    lines.forEach(function (line, index) {
        const tr = document.createElement('tr');
        tr.className = 'allocation-line';

        let options = '<option value="">-- Choose a variety --</option>';
        varietyCatalog.forEach(function (v) {
            const left = remainingFor(v.key, activeModalFarmerId, index);
            const selected = (v.key === line.key) ? ' selected' : '';
            options += '<option value="' + escapeHtml(v.key) + '"' + selected + '>'
                + escapeHtml(v.label) + ' (' + escapeHtml(v.type) + ') — ' + formatNumber(left) + ' left'
                + '</option>';
        });

        tr.innerHTML =
            '<td><select class="form-select allocation-variety">' + options + '</select></td>'
            + '<td><input type="number" class="form-control allocation-qty" min="0" step="1" value="'
            + escapeHtml(line.qty) + '" placeholder="0" aria-label="Quantity to give"></td>'
            + '<td class="text-end"><span class="allocation-left text-muted">—</span></td>'
            + '<td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger allocation-remove" title="Remove this variety">&times;</button></td>';

        body.appendChild(tr);
    });

    body.querySelectorAll('.allocation-variety').forEach(function (select) {
        select.addEventListener('change', function () {
            const index = Array.prototype.indexOf.call(body.children, select.closest('tr'));
            allocationState[activeModalFarmerId][index].key = select.value;
            renderModalRows();
            refreshAllocationSummary();
        });
    });

    body.querySelectorAll('.allocation-qty').forEach(function (input) {
        input.addEventListener('input', function () {
            const index = Array.prototype.indexOf.call(body.children, input.closest('tr'));
            allocationState[activeModalFarmerId][index].qty = input.value;
            validateModal();
        });
    });

    body.querySelectorAll('.allocation-remove').forEach(function (button) {
        button.addEventListener('click', function () {
            const index = Array.prototype.indexOf.call(body.children, button.closest('tr'));
            allocationState[activeModalFarmerId].splice(index, 1);
            renderModalRows();
            refreshAllocationSummary();
        });
    });

    validateModal();
}

function validateModal() {
    const errEl = document.getElementById('allocationModalError');
    const body = document.getElementById('allocationModalBody');
    const lines = allocationState[activeModalFarmerId] || [];
    const problems = [];
    let total = 0;

    lines.forEach(function (line, index) {
        const tr = body ? body.children[index] : null;
        const select = tr ? tr.querySelector('.allocation-variety') : null;
        const input = tr ? tr.querySelector('.allocation-qty') : null;
        const leftEl = tr ? tr.querySelector('.allocation-left') : null;
        const qty = parseInt(line.qty, 10) || 0;

        if (select) select.classList.remove('is-invalid');

        if (!line.key) {
            problems.push('Choose a seedling variety for every line.');
            if (select) select.classList.add('is-invalid');
            if (input) { input.classList.remove('is-invalid'); input.removeAttribute('max'); }
            if (leftEl) { leftEl.textContent = '—'; leftEl.className = 'allocation-left text-muted'; }
            return;
        }

        if (qty <= 0) {
            if (input) { input.classList.remove('is-invalid'); input.removeAttribute('max'); }
            if (leftEl) { leftEl.textContent = '—'; leftEl.className = 'allocation-left text-muted'; }
            return;
        }

        const left = remainingFor(line.key, activeModalFarmerId, index);
        if (input) {
            input.max = Math.max(left, 0);
            input.classList.toggle('is-invalid', qty > left);
        }
        if (qty > left) {
            const v = catalogByKey[line.key];
            problems.push((v ? v.label : line.key) + ': ' + formatNumber(qty)
                + ' requested but only ' + formatNumber(left) + ' available.');
        }

        total += qty;
        const after = left - qty;
        if (leftEl) {
            leftEl.textContent = formatNumber(after);
            leftEl.className = 'allocation-left ' + (after < 0 ? 'text-danger fw-bold' : (after === 0 ? 'text-warning fw-bold' : 'text-success'));
        }
    });

    const uniqueProblems = problems.filter(function (p, i) { return problems.indexOf(p) === i; });

    if (errEl) {
        errEl.classList.toggle('d-none', uniqueProblems.length === 0);
        errEl.innerHTML = uniqueProblems.length
            ? '<i class="fas fa-exclamation-triangle me-1"></i>' + uniqueProblems.join('<br>')
            : '';
    }

    const saveBtn = document.getElementById('saveAllocationBtn');
    if (saveBtn) saveBtn.disabled = uniqueProblems.length > 0;

    const totalEl = document.getElementById('allocationModalTotal');
    if (totalEl) totalEl.textContent = lines.length ? formatNumber(total) + ' seedling(s) for this beneficiary' : '';

    return uniqueProblems.length === 0;
}

function openAllocationModal(farmerId) {
    const checkbox = farmerCheckboxFor(farmerId);
    if (!checkbox || !checkbox.checked) return;
    if (varietyCatalog.length === 0) return;

    if (!allocationState[farmerId]) allocationState[farmerId] = [];
    if (allocationState[farmerId].length === 0) addModalLine(farmerId, '', '');

    activeModalFarmerId = farmerId;
    const nameEl = document.getElementById('allocationModalFarmer');
    if (nameEl) nameEl.textContent = farmerNameFor(farmerId);

    renderModalRows();
    refreshAllocationSummary();
    if (allocationModal) allocationModal.show();
}

function openNextModal() {
    if (modalQueue.length === 0) return;
    const next = modalQueue.shift();
    openAllocationModal(next);
}

// Roll the farmer's filled-in lines up into the card list under the form.
function renderFarmerAllocationList() {
    const list = document.getElementById('farmerAllocationList');
    if (!list) return;

    const ids = getSelectedFarmerIds();
    const noFarmerNotice = document.getElementById('noFarmerNotice');
    if (noFarmerNotice) noFarmerNotice.classList.toggle('d-none', ids.length > 0);

    if (ids.length === 0) {
        list.innerHTML = '';
        return;
    }

    list.innerHTML = ids.map(function (id) {
        const lines = (allocationState[id] || []).filter(function (l) {
            return l.key && (parseInt(l.qty, 10) || 0) > 0;
        });
        const total = lines.reduce(function (sum, l) { return sum + (parseInt(l.qty, 10) || 0); }, 0);

        let bodyHtml;
        if (lines.length === 0) {
            bodyHtml = '<span class="badge bg-warning text-dark">No varieties set yet</span>';
        } else {
            bodyHtml = '<ul class="list-unstyled mb-0 small">' + lines.map(function (l) {
                const v = catalogByKey[l.key];
                return '<li><i class="fas fa-seedling me-1 text-success"></i>' + escapeHtml(v ? v.label : l.key)
                    + (v ? ' <span class="badge bg-secondary">' + escapeHtml(v.type) + '</span>' : '')
                    + ' &rarr; <strong>' + formatNumber(l.qty) + '</strong></li>';
            }).join('') + '</ul>';
        }

        return '<div class="border rounded p-3 bg-light d-flex justify-content-between align-items-start gap-3">'
            + '<div class="flex-grow-1"><div class="fw-bold">' + escapeHtml(farmerNameFor(id)) + '</div>' + bodyHtml + '</div>'
            + '<div class="text-end" style="white-space: nowrap;">'
            + '<div class="small text-muted mb-1">' + formatNumber(total) + ' seedling(s)</div>'
            + '<button type="button" class="btn btn-sm btn-outline-success" data-edit-farmer="' + id + '">'
            + (lines.length === 0 ? 'Set Allocation' : 'Edit Allocation') + '</button>'
            + '</div></div>';
    }).join('');

    list.querySelectorAll('[data-edit-farmer]').forEach(function (button) {
        button.addEventListener('click', function () {
            openAllocationModal(Number(button.dataset.editFarmer));
        });
    });
}

// Tally the whole form: every farmer must have an allocation, and no variety may
// be promised more times than the technician actually holds.
function refreshAllocationSummary() {
    const errEl = document.getElementById('allocationError');
    const summaryEl = document.getElementById('allocationSummary');
    const submitBtn = document.getElementById('allocationSubmitBtn');
    const ids = getSelectedFarmerIds();
    const problems = [];
    const used = {};

    ids.forEach(function (id) {
        const lines = (allocationState[id] || []).filter(function (l) {
            return l.key && (parseInt(l.qty, 10) || 0) > 0;
        });
        if (lines.length === 0) {
            problems.push(farmerNameFor(id) + ' has no allocation set.');
        }
        lines.forEach(function (l) {
            used[l.key] = (used[l.key] || 0) + (parseInt(l.qty, 10) || 0);
        });
    });

    Object.keys(used).forEach(function (key) {
        const available = stockByKey[key] || 0;
        if (used[key] > available) {
            const v = catalogByKey[key];
            problems.push((v ? v.label : key) + ': ' + formatNumber(used[key])
                + ' requested across the selected beneficiaries but only ' + formatNumber(available) + ' available.');
        }
    });

    if (errEl) {
        errEl.classList.toggle('d-none', problems.length === 0);
        errEl.innerHTML = problems.length
            ? '<i class="fas fa-exclamation-triangle me-1"></i><strong>Fix these before confirming:</strong>'
            + '<ul class="mb-0 mt-2">' + problems.map(function (p) { return '<li>' + escapeHtml(p) + '</li>'; }).join('') + '</ul>'
            : '';
    }

    if (submitBtn) submitBtn.disabled = problems.length > 0 || ids.length === 0;

    const totalSeedlings = Object.keys(used).reduce(function (sum, key) { return sum + used[key]; }, 0);
    if (summaryEl) {
        if (ids.length === 0 || totalSeedlings === 0) {
            summaryEl.classList.add('d-none');
            summaryEl.innerHTML = '';
        } else {
            summaryEl.classList.remove('d-none');
            summaryEl.innerHTML = '<i class="fas fa-clipboard-check me-1"></i>'
                + '<strong>' + formatNumber(totalSeedlings) + ' seedling(s) to be given to '
                + ids.length + ' beneficiary' + (ids.length > 1 ? 'ies' : 'y') + '.</strong>';
        }
    }

    return problems.length === 0;
}

const noInventoryNotice = document.getElementById('noInventoryNotice');
if (varietyCatalog.length === 0 && noInventoryNotice) {
    noInventoryNotice.classList.remove('d-none');
}

const addAllocationRowBtn = document.getElementById('addAllocationRowBtn');
if (addAllocationRowBtn) {
    addAllocationRowBtn.addEventListener('click', function () {
        if (activeModalFarmerId === null) return;
        addModalLine(activeModalFarmerId, '', '');
        renderModalRows();
    });
}

const saveAllocationBtn = document.getElementById('saveAllocationBtn');
if (saveAllocationBtn) {
    saveAllocationBtn.addEventListener('click', function () {
        if (!validateModal()) return;
        const farmerId = activeModalFarmerId;
        // Drop lines that were left blank, and clear the farmer entirely if
        // nothing usable remains so the summary can flag them.
        allocationState[farmerId] = (allocationState[farmerId] || []).filter(function (l) {
            return l.key && (parseInt(l.qty, 10) || 0) > 0;
        });
        renderFarmerAllocationList();
        refreshAllocationSummary();
        if (allocationModal) allocationModal.hide();
        openNextModal();
    });
}

if (allocationModalEl) {
    allocationModalEl.addEventListener('modal-hidden', function () {
        activeModalFarmerId = null;
        openNextModal();
    });
}

// Reflect the farmer selection: forget unticked farmers, then open the window
// for any newly ticked farmer that has no allocation yet.
function syncFarmerSelection() {
    document.querySelectorAll('#farmerSelect .farmer-checkbox').forEach(function (cb) {
        if (!cb.checked) delete allocationState[cb.value];
    });

    const ids = getSelectedFarmerIds();
    modalQueue = ids.filter(function (id) {
        return !allocationState[id] || allocationState[id].length === 0;
    });

    renderFarmerAllocationList();
    refreshAllocationSummary();

    if (modalQueue.length > 0) {
        openAllocationModal(modalQueue.shift());
    }
}

const allocationForm = document.getElementById('allocationForm');
if (allocationForm) {
    allocationForm.addEventListener('submit', function (event) {
        const ids = getSelectedFarmerIds();

        if (ids.length === 0) {
            event.preventDefault();
            const errorEl = document.getElementById('allocationError');
            if (errorEl) {
                errorEl.classList.remove('d-none');
                errorEl.innerHTML = '<i class="fas fa-exclamation-triangle me-1"></i>Please select at least one beneficiary.';
            }
            return;
        }

        if (!refreshAllocationSummary()) {
            event.preventDefault();
            const errorEl = document.getElementById('allocationError');
            if (errorEl) errorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }

        // Serialise each farmer's own lines into the nested payload the
        // endpoint expects: alloc[farmerId][row][key] / alloc[farmerId][row][qty].
        const payload = document.getElementById('allocationPayload');
        if (!payload) return;
        payload.innerHTML = '';

        ids.forEach(function (id) {
            const lines = (allocationState[id] || []).filter(function (l) {
                return l.key && (parseInt(l.qty, 10) || 0) > 0;
            });
            lines.forEach(function (l, i) {
                payload.insertAdjacentHTML('beforeend',
                    '<input type="hidden" name="alloc[' + id + '][' + i + '][key]" value="' + escapeHtml(l.key) + '">'
                    + '<input type="hidden" name="alloc[' + id + '][' + i + '][qty]" value="' + parseInt(l.qty, 10) + '">');
            });
        });
    });
}

renderFarmerAllocationList();
refreshAllocationSummary();
</script>

<div class="modal fade" id="successModal" tabindex="-1" aria-hidden="true" data-modal-static="true" data-modal-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0">
            <div class="modal-body text-center py-5">
                <div class="success-modal-icon">✅</div>
                <h4 class="text-success fw-bold mb-2">Allocation Successful!</h4>
                <p class="text-muted mb-4">Your allocations were saved successfully.</p>
                <button type="button" class="btn btn-success" data-dismiss-modal onclick="location.reload();">Continue</button>
            </div>
        </div>
    </div>
</div>
<script>

const manageBtn = document.getElementById('manageAllocBtn');
const manageModalEl = document.getElementById('manageAllocModal');
const allocationsContainer = document.getElementById('allocationsContainer');
let manageModal;

if (manageBtn) {
    manageBtn.addEventListener('click', () => {
        if (!manageModal) manageModal = new AppModal(manageModalEl);
        manageModal.show();
        loadAllocations();
    });
}

function loadAllocations() {
    allocationsContainer.innerHTML = 'Loading...';
    fetch('get_allocations.php')
        .then(r => r.json())
        .then(json => {
            if (json.error) {
                allocationsContainer.innerHTML = '<div class="text-danger">'+json.error+'</div>';
                return;
            }
            renderAllocations(json.data);
        }).catch(err => {
            allocationsContainer.innerHTML = '<div class="text-danger">Error loading allocations</div>';
        });
}

function renderAllocations(rows) {
    if (!rows || rows.length === 0) {
        allocationsContainer.innerHTML = '<p class="text-muted">No allocations found.</p>';
        return;
    }

    // Group by farmer, then by batch, preserving each individual allocation row
    // (each row = one variety + one item type given in one batch) so it can be
    // edited or deleted individually.
    const byFarmer = {};
    rows.forEach(r => {
        const fid = r.farmer_id;
        if (!byFarmer[fid]) {
            byFarmer[fid] = { farmer: r.first_name + ' ' + r.last_name, batches: {} };
        }
        const batchKey = r.batch_id || 'none';
        const batchLabel = r.batch_label || 'No batch';
        if (!byFarmer[fid].batches[batchKey]) {
            byFarmer[fid].batches[batchKey] = { label: batchLabel, items: [] };
        }
        byFarmer[fid].batches[batchKey].items.push(r);
    });

    let html = '';

    for (const fid in byFarmer) {
        const f = byFarmer[fid];
        html += `<div class="mb-4"><h6 class="fw-bold">${escapeHtml(f.farmer)}</h6>`;

        for (const bKey in f.batches) {
            const batch = f.batches[bKey];
            html += `<div class="mb-2 ms-2">
                        <div class="small text-uppercase text-success fw-bold mb-1">${escapeHtml(batch.label)}</div>
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr>
                                    <th>Variety</th>
                                    <th style="width:110px">Type</th>
                                    <th style="width:150px">Quantity</th>
                                    <th style="width:90px">Stock Left</th>
                                    <th style="width:60px"></th>
                                </tr>
                            </thead>
                            <tbody>`;

            batch.items.forEach(it => {
                const typeLabel = it.item_type === 'seednut' ? 'Seednut' : 'Seedling';
                const typeBadge = it.item_type === 'seednut' ? 'bg-warning text-dark' : 'bg-success';
                html += `<tr data-allocation-id="${it.allocation_id}">
                            <td>${escapeHtml(it.seedling_name)} <small class="text-muted">${escapeHtml(it.variety)}</small></td>
                            <td><span class="badge ${typeBadge}">${typeLabel}</span></td>
                            <td>
                                <div class="input-group input-group-sm">
                                    <button class="btn btn-outline-success" type="button" onclick="changeBy(this, -1)">−</button>
                                    <input type="number" class="form-control qty-input" value="${it.quantity_given}" min="0" style="text-align:center;" onchange="setQuantity(this)">
                                    <button class="btn btn-outline-success" type="button" onclick="changeBy(this, 1)">+</button>
                                </div>
                            </td>
                            <td><span class="badge bg-secondary tech-stock">${it.tech_stock}</span></td>
                            <td class="text-center">
                                <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteAllocation(this)" title="Delete">&times;</button>
                            </td>
                        </tr>`;
            });

            html += `</tbody></table></div>`;
        }

        html += `</div>`;
    }

    allocationsContainer.innerHTML = html;
}

function deleteAllocation(btn) {
    const row = btn.closest('tr');
    const allocation_id = row.getAttribute('data-allocation-id');
    if (!confirm('Delete this allocation? Returned seedlings will be added back to your stock.')) return;

    const form = new FormData();
    form.append('allocation_id', allocation_id);
    form.append('delete', '1');

    fetch('adjust_allocation.php', { method: 'POST', body: form })
        .then(r => r.json())
        .then(json => {
            if (json.success) {
  
                row.remove();
                showResultModal(true, 'Allocation Deleted', `Returned ${json.returned_quantity} seedling(s) to your stock.`);
            } else if (json.error) {
                showResultModal(false, 'Delete Failed', json.error || 'Unknown error');
            }
        }).catch(err => {
            showResultModal(false, 'Network Error', 'Could not reach server');
        });
}

function showResultModal(success, title, message) {
    const modalEl = document.getElementById('successModal');
    if (!modalEl) {
        alert(message);
        return;
    }
    const icon = modalEl.querySelector('.success-modal-icon');
    const header = modalEl.querySelector('h4');
    const para = modalEl.querySelector('p');
    if (success) {
        icon.innerText = '✅';
        header.className = 'text-success fw-bold mb-2';
    } else {
        icon.innerText = '❌';
        header.className = 'text-danger fw-bold mb-2';
    }
    header.innerText = title;
    para.innerText = message;
    const bm = new AppModal(modalEl);
    bm.show();
}

function changeBy(btn, delta) {
    const row = btn.closest('tr');
    const input = row.querySelector('.qty-input');
    const current = parseInt(input.value) || 0;
    const newQ = Math.max(0, current + delta);
    updateAllocation(row.getAttribute('data-allocation-id'), newQ, row);
}

function setQuantity(input) {
    const row = input.closest('tr');
    const val = Math.max(0, parseInt(input.value) || 0);
    updateAllocation(row.getAttribute('data-allocation-id'), val, row);
}

function updateAllocation(allocation_id, newQty, rowEl) {
    const form = new FormData();
    form.append('allocation_id', allocation_id);
    form.append('set_quantity', newQty);

    fetch('adjust_allocation.php', { method: 'POST', body: form })
        .then(r => r.json())
        .then(json => {
            if (json.success) {
                rowEl.querySelector('.qty-input').value = json.new_quantity;
                rowEl.querySelector('.tech-stock').innerText = json.tech_stock;
            } else if (json.error) {
                alert('Error: ' + json.error);
                loadAllocations();
            }
        }).catch(err => {
            alert('Network error');
            loadAllocations();
        });
}

function escapeHtml(s){ return String(s).replace(/[&"'<>]/g, function(m){return {'&':'&amp;','"':'&quot;',"'":"&#39;",'<':'&lt;','>':'&gt;'}[m];}); }

window.addEventListener('load', function() {
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('success') === '1' || urlParams.get('success') === 'true') {
        showResultModal(true, 'Allocation Successful', 'Your allocations were saved successfully.');
        window.history.replaceState({}, document.title, window.location.pathname);
    }

    // Auto-check farmer from ?farmer_id=... (Allocate First from schedule)
    const preselectFarmerId = urlParams.get('farmer_id');
    if (preselectFarmerId) {
        const checkbox = document.querySelector('.farmer-checkbox[value="' + preselectFarmerId + '"]');
        if (checkbox && !checkbox.checked) {
            checkbox.checked = true;
            // The change event above runs syncFarmerSelection(), which opens
            // this farmer's allocation window.
            checkbox.dispatchEvent(new Event('change', { bubbles: true }));
            updateSelectedFarmerDisplay();
            updateFarmLocation();
            updateCurrentBatch();
            applyBeneficiaryFilters();

            // Scroll the dropdown toggle to show the selected farmer name
            if (farmerDropdownToggle) {
                farmerDropdownToggle.click();
                setTimeout(function() {
                    const label = checkbox.closest('label');
                    if (label) label.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    // Close dropdown after brief show so user sees selected farmer
                    setTimeout(function() {
                        document.body.click();
                    }, 800);
                }, 200);
            }
        }
        // Clean URL so re-entering page doesn't re-trigger
        window.history.replaceState({}, document.title, window.location.pathname);
    }
});

function updateStockNoResults() {
    const noEl = document.getElementById('stockNoResults');
    if (!noEl) return;
    const visible = Array.from(document.querySelectorAll('.stock-item')).some(e => !e.classList.contains('d-none'));
    noEl.classList.toggle('d-none', visible);
}

document.addEventListener('DOMContentLoaded', () => {
    const stockSearch = document.getElementById('stockSearch');
    if (!stockSearch) return;
    const doFilterWrapper = () => {
        const q = (stockSearch.value || '').trim().toLowerCase();
        document.querySelectorAll('.stock-item').forEach(el => {
            const dataName = (el.getAttribute('data-name') || '').toLowerCase();
            const text = (el.textContent || '').toLowerCase();
            const match = q === '' || dataName.indexOf(q) !== -1 || text.indexOf(q) !== -1;
            el.classList.toggle('d-none', !match);
        });
        updateStockNoResults();
    };
    stockSearch.removeEventListener('input', doFilterWrapper);
    stockSearch.addEventListener('input', doFilterWrapper);
    stockSearch.addEventListener('keyup', doFilterWrapper);
    
    document.querySelectorAll('.stock-item').forEach(item => {
        const seedlingId = item.getAttribute('data-seedling-id');
        const input = item.querySelector('.stock-qty');
        const btnInc = item.querySelector('.btn-increase');
        const btnDec = item.querySelector('.btn-decrease');
        const btnReset = item.querySelector('.btn-reset');

        const updateUI = (newTotal) => {
            if (!input) return;
            input.value = parseInt(newTotal, 10);

            // Keep the modal's dropdown figures honest after an inline stock
            // edit, so a quantity that was fine before cannot silently become
            // an over-allocation. The side panel only edits the seedling pool.
            const catalogKey = seedlingId + '|seedling';
            if (Object.prototype.hasOwnProperty.call(stockByKey, catalogKey)) {
                stockByKey[catalogKey] = parseInt(newTotal, 10) || 0;
                varietyCatalog.forEach(v => {
                    if (v.key === catalogKey) v.stock = stockByKey[catalogKey];
                });
                if (activeModalFarmerId !== null) renderModalRows();
            }

            refreshAllocationSummary();

            const nameEl = item.querySelector('.fw-bold');
            const varietyEl = item.querySelector('.text-muted');
            const label = (nameEl ? nameEl.textContent.trim() : 'Seedling') + (varietyEl ? (' — ' + varietyEl.textContent.trim()) : '');
            showResultModal(true, 'Inventory Updated', `${label} now has ${newTotal} seedling(s) available.`);
        };

        if (btnInc) btnInc.addEventListener('click', () => {
            fetch('update_stock.php', {
                method: 'POST',
                body: new URLSearchParams({ seedling_id: seedlingId, action: 'increment', amount: 1 })
            }).then(r => r.json()).then(json => {
                if (json.success) updateUI(json.new_total);
                else showResultModal(false, 'Update Failed', json.error || 'Update failed');
            }).catch(() => showResultModal(false, 'Network Error', 'Could not reach server'));
        });

        if (btnDec) btnDec.addEventListener('click', () => {
            fetch('update_stock.php', {
                method: 'POST',
                body: new URLSearchParams({ seedling_id: seedlingId, action: 'decrement', amount: 1 })
            }).then(r => r.json()).then(json => {
                if (json.success) updateUI(json.new_total);
                else showResultModal(false, 'Update Failed', json.error || 'Update failed');
            }).catch(() => showResultModal(false, 'Network Error', 'Could not reach server'));
        });


        if (input) {
            let timeout;
            input.addEventListener('input', () => {
                clearTimeout(timeout);
                timeout = setTimeout(() => {
                    const val = parseInt(input.value) || 0;
                    fetch('update_stock.php', {
                        method: 'POST',
                        body: new URLSearchParams({ seedling_id: seedlingId, action: 'set', amount: val })
                    }).then(r => r.json()).then(json => {
                        if (json.success) updateUI(json.new_total);
                        else showResultModal(false, 'Update Failed', json.error || 'Update failed');
                    }).catch(() => showResultModal(false, 'Network Error', 'Could not reach server'));
                }, 600);
            });
        }
    });
});
</script>
</body>
</html>
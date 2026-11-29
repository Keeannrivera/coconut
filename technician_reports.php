<?php
session_start();
require_once '../database/db_connect.php';
require_once '../database/monitoring_visits.php';
require_once 'nav_badges.php';

try {
    $monitoringQuantityColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'monitored_quantity'");
    if (!$monitoringQuantityColumn || !$monitoringQuantityColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN monitored_quantity INT NULL");
    }
    $breakdownColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'height_breakdown'");
    if (!$breakdownColumn || !$breakdownColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN height_breakdown TEXT NULL");
    }
    $deathReasonColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'death_reason'");
    if (!$deathReasonColumn || !$deathReasonColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN death_reason TEXT NULL");
    }
    $pdo->exec("ALTER TABLE monitoring_records MODIFY COLUMN height DECIMAL(10,2) NULL");
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

if (!isset($_SESSION['technician_id'])) {
    header("Location: ../login.php");
    exit();
}

$current_tech_id = $_SESSION['technician_id'];
$pendingScheduleCount = getPendingScheduleCount($pdo, (int)$current_tech_id); 

/**
 * Loads every record's photos together with the seedling condition they were
 * uploaded under ('alive', 'dead', or NULL for photos saved before the split).
 * Adds the photo_condition column if it does not exist yet; if that is not
 * possible, falls back to the old query so the page keeps working.
 */
function fetchRecordPhotoRows(PDO $pdo): array
{
    $hasCondition = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM record_photos LIKE 'photo_condition'")->fetch()) {
            $pdo->exec("ALTER TABLE record_photos ADD COLUMN photo_condition VARCHAR(10) NULL DEFAULT NULL");
        }
    } catch (Throwable $e) {
        $hasCondition = false;
    }
    $sql = $hasCondition
        ? "SELECT record_id, photo_path, photo_condition FROM record_photos ORDER BY photo_id ASC"
        : "SELECT record_id, photo_path, NULL AS photo_condition FROM record_photos ORDER BY photo_id ASC";
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function photoConditionKey($condition): string
{
    return in_array($condition, ['alive', 'dead'], true) ? $condition : 'other';
}

function getTechnicianMonitoringImage($photo_path) {
    if (empty($photo_path)) return '';
    $relative = '../images/monitoring_records/' . $photo_path;
    if (file_exists($relative) && getimagesize($relative)) return $relative;
    return '';
}

try {
  
    $stmtData = $pdo->prepare("
        SELECT 
            (SELECT full_name FROM technicians WHERE technician_id = ?) as tech_name,
            (SELECT COUNT(*) FROM monitoring_records WHERE technician_id = ?) as total_reports,
            (SELECT AVG(survival_rate) FROM monitoring_records WHERE technician_id = ?) as avg_survival,
            (SELECT SUM(dead_seedlings) FROM monitoring_records WHERE technician_id = ?) as total_loss
    ");
    $stmtData->execute([$current_tech_id, $current_tech_id, $current_tech_id, $current_tech_id]);
    $stats = $stmtData->fetch();

    $full_name = $stats['tech_name'] ?? 'Technician';
    $stmtHistory = $pdo->prepare("
        SELECT 
            r.record_id,
            r.farmer_id,
            r.technician_id,
            r.monitored_quantity,
            r.batch_id,
            r.allocation_id,
            r.schedule_id,
            r.uploaded_at,
            r.height_breakdown,
            f.first_name, 
            f.last_name, 
            f.barangay,
            f.municipality,
            f.province,
            r.surviving_seedlings,
            r.dead_seedlings,
            r.survival_rate,
            r.seedling_condition,
            r.height,
            r.leaf_count,
            r.leaf_color,
            COALESCE(r.pests, r.pest) AS pests,
            r.field_notes,
            r.death_reason,
            r.latitude,
            r.longitude,
            r.visit_date,
            fa.item_type,
            fa.quantity_given,
            fa.distribution_batch_id,
            cs.seedling_name,
            cs.variety,
            ms.scheduled_date,
            ms.task_description,
            COALESCE(
                fb.batch_label,
                db.batch_label,
                (SELECT db2.batch_label FROM distribution_batches db2
                 WHERE db2.technician_id = r.technician_id
                 ORDER BY db2.batch_number ASC, db2.batch_id ASC LIMIT 1),
                'Batch 1'
            ) AS batch_label
        FROM monitoring_records r
        JOIN farmers f ON r.farmer_id = f.farmer_id
        LEFT JOIN farmer_allocations fa ON r.allocation_id = fa.allocation_id
        LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
        LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        LEFT JOIN monitoring_schedules ms ON r.schedule_id = ms.schedule_id
        WHERE r.technician_id = ?
        ORDER BY r.visit_date DESC, r.record_id DESC
    ");
    $stmtHistory->execute([$current_tech_id]);
    $reports = $stmtHistory->fetchAll();

    /* Deaths already booked on the visits that PRECEDE each visit, using the
     * same ordering the save handler uses. The edit form needs this so the
     * technician's died figure is measured against the seedlings that were
     * genuinely still standing at that point in the batch's life. */
    $priorDeathsStmt = $pdo->prepare("
        SELECT target.record_id,
               (SELECT COALESCE(SUM(COALESCE(prev.dead_seedlings, 0)), 0)
                  FROM monitoring_records prev
                 WHERE prev.farmer_id = target.farmer_id
                   AND COALESCE(prev.batch_id, 0) = COALESCE(target.batch_id, 0)
                   AND ( prev.visit_date < target.visit_date
                         OR (prev.visit_date = target.visit_date AND prev.record_id < target.record_id) )
               ) AS dead_on_earlier_visits
          FROM monitoring_records target
         WHERE target.technician_id = ?
    ");
    $priorDeathsStmt->execute([$current_tech_id]);
    $priorDeathsByRecord = [];
    foreach ($priorDeathsStmt->fetchAll() as $row) {
        $priorDeathsByRecord[(int)$row['record_id']] = (int)$row['dead_on_earlier_visits'];
    }

    $photosByRecord = [];
    $photoGroupsByRecord = [];
    foreach (fetchRecordPhotoRows($pdo) as $photo) {
        if (getTechnicianMonitoringImage($photo['photo_path'] ?? '') !== '') {
            $rid = (int)$photo['record_id'];
            $photosByRecord[$rid][] = $photo['photo_path'];
            $photoGroupsByRecord[$rid][photoConditionKey($photo['photo_condition'] ?? null)][] = [
                'url'  => '../images/monitoring_records/' . $photo['photo_path'],
                'path' => $photo['photo_path'],
            ];
        }
    }

    $farmerGroups = [];
    $farmerGroupOrder = [];

    foreach ($reports as $row) {
        $total = $row['monitored_quantity'] !== null
            ? (int)$row['monitored_quantity']
            : (($row['surviving_seedlings'] !== null || $row['dead_seedlings'] !== null)
                ? (int)$row['surviving_seedlings'] + (int)$row['dead_seedlings']
                : null);
        $survivalRate = $row['survival_rate'] !== null ? (float)$row['survival_rate'] : null;
        $condition = $row['seedling_condition'] ?? 'N/A';
        $critical = $condition === 'Critical' && $total !== null ? $total : 0;
        $atRisk = $condition === 'At Risk' && $total !== null ? $total : 0;
        $breakdown = json_decode((string)($row['height_breakdown'] ?? ''), true);
        if (is_array($breakdown)) {
            $critical = 0;
            $atRisk = 0;
            foreach ($breakdown as $group) {
                if (!is_array($group)) continue;
                $quantity = max(0, (int)($group['quantity'] ?? 0));
                /* The condition stored with the visit, so this list and the
                 * per-group detail cannot disagree. */
                $groupCondition = !empty($group['condition'])
                    ? (string)$group['condition']
                    : monitoringGroupCondition($group);
                if ($groupCondition === 'Critical') $critical += $quantity;
                elseif ($groupCondition === 'At Risk') $atRisk += $quantity;
            }
        }
        $farmerName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $rawPhotos = $photosByRecord[(int)$row['record_id']] ?? [];
        $photoUrls = array_map(fn($p) => '../images/monitoring_records/' . $p, $rawPhotos);
        $photoGroups = array_replace(['alive' => [], 'dead' => [], 'other' => []], $photoGroupsByRecord[(int)$row['record_id']] ?? []);

        $detailPayload = [
            'record_id' => (int)$row['record_id'],
            'schedule_id' => $row['schedule_id'],
            'allocation_id' => $row['allocation_id'],
            'farmer_id' => (int)$row['farmer_id'],
            'farmer_name' => $farmerName,
            'technician_name' => $full_name,
            'barangay' => $row['barangay'],
            'municipality' => $row['municipality'],
            'province' => $row['province'],
            'seedling_name' => $row['seedling_name'],
            'variety' => $row['variety'],
            'item_type' => $row['item_type'],
            'quantity_given' => $row['quantity_given'],
            'monitored_quantity' => $row['monitored_quantity'],
            'total_seedlings' => $total,
            'surviving_seedlings' => $row['surviving_seedlings'],
            'dead_seedlings' => $row['dead_seedlings'],
            'dead_on_earlier_visits' => $priorDeathsByRecord[(int)$row['record_id']] ?? 0,
            'critical_seedlings' => $critical,
            'at_risk_seedlings' => $atRisk,
            'survival_rate' => $survivalRate !== null ? number_format($survivalRate, 1) . '%' : null,
            'seedling_condition' => $condition,
            'height' => $row['height'],
            'leaf_count' => $row['leaf_count'],
            'leaf_color' => $row['leaf_color'],
            'pests' => $row['pests'],
            'death_reason' => $row['death_reason'],
            'batch_label' => $row['batch_label'],
            'batch_id' => $row['batch_id'],
            'latitude' => $row['latitude'],
            'longitude' => $row['longitude'],
            'field_notes' => $row['field_notes'],
            'visit_date' => $row['visit_date'],
            'uploaded_at' => $row['uploaded_at'],
            'scheduled_date' => $row['scheduled_date'],
            'task_description' => $row['task_description'],
            'height_breakdown' => $row['height_breakdown'],
            'photo_urls' => $photoUrls,
            'photo_paths' => $rawPhotos,
            'photo_groups' => $photoGroups,
        ];

        $fid = (int)$row['farmer_id'];
        if (!isset($farmerGroups[$fid])) {
            $farmerGroups[$fid] = [
                'farmer_id' => $fid,
                'farmer_name' => $farmerName,
                'barangay' => $row['barangay'],
                'municipality' => $row['municipality'],
                'province' => $row['province'],
                'visit_count' => 0,
                'records' => [],
                'latest' => null,
                'latest_key' => -1,
            ];
            $farmerGroupOrder[] = $fid;
        }
        $farmerGroups[$fid]['visit_count']++;
        $farmerGroups[$fid]['records'][] = $detailPayload;

        $recordKey = (!empty($row['visit_date']) && $row['visit_date'] !== '0000-00-00')
            ? strtotime($row['visit_date'])
            : 0;
        if ($recordKey > $farmerGroups[$fid]['latest_key']) {
            $farmerGroups[$fid]['latest_key'] = $recordKey;
            $farmerGroups[$fid]['latest'] = $detailPayload;
        }
    }

    foreach ($farmerGroups as &$group) {
        // Order oldest -> newest (Visit 1, Visit 2, ...) so the sequence reads
        // chronologically, breaking ties on the same day by record id.
        usort($group['records'], static function (array $a, array $b): int {
            $keyA = (!empty($a['visit_date']) && $a['visit_date'] !== '0000-00-00') ? strtotime($a['visit_date']) : 0;
            $keyB = (!empty($b['visit_date']) && $b['visit_date'] !== '0000-00-00') ? strtotime($b['visit_date']) : 0;
            if ($keyA !== $keyB) return $keyA <=> $keyB;
            return (int)$a['record_id'] <=> (int)$b['record_id'];
        });

        /* Number each visit within its own batch, so "Visit 3" is the third
         * monitoring of that batch. The count restarts per batch because the
         * third visit of one batch and the third of another are both "Visit 3";
         * numbering across all of a farmer's batches would make one label mean
         * two different things. A record with no batch is counted on its own
         * rather than folded into a real batch's sequence. */
        $batchTotals = [];
        foreach ($group['records'] as $record) {
            $rawBatchId = $record['batch_id'];
            $batchKey = ($rawBatchId === null || $rawBatchId === '') ? 0 : (int)$rawBatchId;
            $batchTotals[$batchKey] = ($batchTotals[$batchKey] ?? 0) + 1;
        }

        $batchCounters = [];
        foreach ($group['records'] as &$record) {
            $rawBatchId = $record['batch_id'];
            $batchKey = ($rawBatchId === null || $rawBatchId === '') ? 0 : (int)$rawBatchId;
            $batchCounters[$batchKey] = ($batchCounters[$batchKey] ?? 0) + 1;
            $record['visit_number'] = $batchCounters[$batchKey];
            $record['visit_count'] = $batchTotals[$batchKey] ?? 1;
        }
        unset($record);
    }
    unset($group);

    $windowReports = [];
    foreach ($farmerGroups as $group) {
        foreach ($group['records'] as $record) {
            $windowReports[] = $record;
        }
    }

    $total_good_seedlings = 0;
    foreach ($reports as $row) {
        $bd = json_decode((string)($row['height_breakdown'] ?? ''), true);
        if (is_array($bd)) {
            foreach ($bd as $group) {
                $qty = max(0, (int)($group['quantity'] ?? 0));
                $h   = (float)($group['height'] ?? 0);
                $lc  = (int)($group['leaf_count'] ?? 0);
                $lcl = $group['leaf_color'] ?? '';
                $p   = $group['pests'] ?? '';
                $sc  = ($h >= 40 ? 2 : ($h >= 30 ? 1 : -2))
                     + ($lc >= 5 ? 2 : ($lc >= 3 ? 1 : -1))
                     + ($lcl === 'Green' ? 1 : ($lcl === 'Yellow' ? -1 : ($lcl === 'Brown' ? -2 : 0)))
                     + ($p === 'Yes' ? -2 : ($p === 'No' ? 1 : 0));
                if ($sc >= 4) $total_good_seedlings += $qty;
            }
        } elseif (($row['seedling_condition'] ?? '') === 'Good') {
            $total_good_seedlings += $row['monitored_quantity'] !== null
                ? (int)$row['monitored_quantity']
                : (int)($row['surviving_seedlings'] ?? 0) + (int)($row['dead_seedlings'] ?? 0);
        }
    }

    $stmtGen = $pdo->prepare("SELECT tech_report_id, technician_id, region_province_district, barangay_municipality, partner_entity_name, partner_representative, target_no_seednuts, no_seednuts_received, no_seedlings_received, date_seednuts_received, source_of_seednuts, type_variety, no_seednuts_sown, date_seednuts_sown, no_seedlings_germinated, no_ungerminated_seednuts, culled_seednuts_seedlings, no_good_seedlings_produced, polybagged_good_seedlings, no_seedlings_dispatched, remarks, uploaded_at FROM technician_reports WHERE technician_id = ? ORDER BY uploaded_at DESC");
    $stmtGen->execute([$current_tech_id]);
    $generated_reports = $stmtGen->fetchAll();

    if (!empty($generated_reports)) {
        foreach ($generated_reports as &$gr) {
            if (!isset($gr['report_id']) && isset($gr['id'])) $gr['report_id'] = $gr['id'];
        }
        unset($gr);
    }

} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitoring Reports | PCA</title>
    <style>
        /* =====================================================================
           Embedded base styles (replaces the Bootstrap CSS + Bootstrap Icons).
           Everything the page needs lives in this file: reset, grid, cards,
           buttons, forms, tables, modals, alerts and utility classes.
           ===================================================================== */

        /* ---------- Reset ---------- */
        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; -webkit-tap-highlight-color: transparent; }
        body {
            margin: 0;
            font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 1rem;
            font-weight: 400;
            line-height: 1.5;
            color: #212529;
            background-color: #fff;
            text-align: left;
        }
        h1, h2, h3, h4, h5, h6 { margin-top: 0; margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
        h1 { font-size: calc(1.375rem + 1.5vw); }
        h2 { font-size: calc(1.325rem + .9vw); }
        h3 { font-size: calc(1.3rem + .6vw); }
        h4 { font-size: calc(1.275rem + .3vw); }
        h5 { font-size: 1.25rem; }
        h6 { font-size: 1rem; }
        @media (min-width: 1200px) {
            h1 { font-size: 2.5rem; }
            h2 { font-size: 2rem; }
            h3 { font-size: 1.75rem; }
            h4 { font-size: 1.5rem; }
        }
        .h1, .h2, .h3, .h4, .h5, .h6 { margin-top: 0; margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
        .h1 { font-size: calc(1.375rem + 1.5vw); }
        .h2 { font-size: calc(1.325rem + .9vw); }
        .h3 { font-size: calc(1.3rem + .6vw); }
        .h4 { font-size: calc(1.275rem + .3vw); }
        .h5 { font-size: 1.25rem; }
        .h6 { font-size: 1rem; }
        @media (min-width: 1200px) {
            .h1 { font-size: 2.5rem; }
            .h2 { font-size: 2rem; }
            .h3 { font-size: 1.75rem; }
            .h4 { font-size: 1.5rem; }
        }
        p { margin-top: 0; margin-bottom: 1rem; }
        ul, ol { margin-top: 0; margin-bottom: 1rem; padding-left: 2rem; }
        ul ul, ol ol, ul ol, ol ul { margin-bottom: 0; }
        b, strong { font-weight: bolder; }
        small { font-size: .875em; }
        a { color: #0d6efd; text-decoration: underline; }
        a:hover { color: #0a58ca; }
        img, svg { vertical-align: middle; }
        table { caption-side: bottom; border-collapse: collapse; }
        th { text-align: inherit; text-align: -webkit-match-parent; }
        thead, tbody, tfoot, tr, td, th { border-color: inherit; border-style: solid; border-width: 0; }
        label { display: inline-block; }
        button { border-radius: 0; }
        button:focus:not(:focus-visible) { outline: 0; }
        input, button, select, optgroup, textarea { margin: 0; font-family: inherit; font-size: inherit; line-height: inherit; }
        button, select { text-transform: none; }
        select { word-wrap: normal; }
        button, [type="button"], [type="submit"], [type="reset"] { -webkit-appearance: button; appearance: button; }
        button:not(:disabled), [type="button"]:not(:disabled), [type="submit"]:not(:disabled) { cursor: pointer; }
        textarea { resize: vertical; }
        [hidden] { display: none !important; }

        /* ---------- Layout / grid ---------- */
        .container-fluid { width: 100%; padding-right: .75rem; padding-left: .75rem; margin-right: auto; margin-left: auto; }
        .row {
            --gx: 1.5rem;
            --gy: 0;
            display: flex;
            flex-wrap: wrap;
            margin-top: calc(-1 * var(--gy));
            margin-right: calc(-.5 * var(--gx));
            margin-left: calc(-.5 * var(--gx));
        }
        .row > * {
            flex-shrink: 0;
            width: 100%;
            max-width: 100%;
            padding-right: calc(var(--gx) * .5);
            padding-left: calc(var(--gx) * .5);
            margin-top: var(--gy);
        }
        .g-2 { --gx: .5rem; --gy: .5rem; }
        .g-3 { --gx: 1rem; --gy: 1rem; }
        .col-12 { flex: 0 0 auto; width: 100%; }
        @media (min-width: 576px) {
            .col-sm-6 { flex: 0 0 auto; width: 50%; }
        }
        @media (min-width: 768px) {
            .col-md-1  { flex: 0 0 auto; width: 8.33333333%; }
            .col-md-2  { flex: 0 0 auto; width: 16.66666667%; }
            .col-md-3  { flex: 0 0 auto; width: 25%; }
            .col-md-4  { flex: 0 0 auto; width: 33.33333333%; }
            .col-md-6  { flex: 0 0 auto; width: 50%; }
            .col-md-9  { flex: 0 0 auto; width: 75%; }
            .col-md-12 { flex: 0 0 auto; width: 100%; }
        }
        @media (min-width: 992px) {
            .col-lg-10 { flex: 0 0 auto; width: 83.33333333%; }
        }
        @media (min-width: 1200px) {
            .g-xl-4 { --gx: 1.5rem; --gy: 1.5rem; }
        }

        /* ---------- Cards ---------- */
        .card {
            position: relative;
            display: flex;
            flex-direction: column;
            min-width: 0;
            word-wrap: break-word;
            background-color: #fff;
            background-clip: border-box;
            border: 1px solid rgba(0,0,0,.175);
            border-radius: .375rem;
        }
        .card-header {
            padding: .5rem 1rem;
            margin-bottom: 0;
            background-color: rgba(33,37,41,.03);
            border-bottom: 1px solid rgba(0,0,0,.175);
        }
        .card-header:first-child { border-radius: calc(.375rem - 1px) calc(.375rem - 1px) 0 0; }
        .card-body { flex: 1 1 auto; padding: 1rem; }
        .card-title { margin-bottom: .5rem; }
        .card-subtitle { margin-top: -.25rem; margin-bottom: 0; }

        /* ---------- Buttons ---------- */
        .btn {
            display: inline-block;
            padding: .375rem .75rem;
            font-family: inherit;
            font-size: 1rem;
            font-weight: 400;
            line-height: 1.5;
            color: #212529;
            text-align: center;
            text-decoration: none;
            vertical-align: middle;
            cursor: pointer;
            -webkit-user-select: none;
            user-select: none;
            background-color: transparent;
            border: 1px solid transparent;
            border-radius: .375rem;
            transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out, box-shadow .15s ease-in-out;
        }
        .btn:hover { color: #212529; }
        .btn:disabled, .btn.disabled { pointer-events: none; opacity: .65; }
        .btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }

        .btn-success { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-success:hover { color: #fff; background-color: #157347; border-color: #146c43; }
        .btn-success:focus-visible { color: #fff; background-color: #157347; border-color: #146c43; outline: 0; box-shadow: 0 0 0 .25rem rgba(60,153,110,.5); }
        .btn-success:active { color: #fff; background-color: #146c43; border-color: #13653f; }

        .btn-secondary { color: #fff; background-color: #6c757d; border-color: #6c757d; }
        .btn-secondary:hover { color: #fff; background-color: #5c636a; border-color: #565e64; }
        .btn-secondary:focus-visible { color: #fff; background-color: #5c636a; border-color: #565e64; outline: 0; box-shadow: 0 0 0 .25rem rgba(130,138,145,.5); }
        .btn-secondary:active { color: #fff; background-color: #565e64; border-color: #51585e; }

        .btn-warning { color: #000; background-color: #ffc107; border-color: #ffc107; }
        .btn-warning:hover { color: #000; background-color: #ffca2c; border-color: #ffc720; }
        .btn-warning:focus-visible { color: #000; background-color: #ffca2c; border-color: #ffc720; outline: 0; box-shadow: 0 0 0 .25rem rgba(217,164,6,.5); }
        .btn-warning:active { color: #000; background-color: #ffcd39; border-color: #ffc720; }

        .btn-outline-success { color: #198754; border-color: #198754; }
        .btn-outline-success:hover, .btn-outline-success:active { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-outline-success:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(25,135,84,.5); }

        .btn-outline-danger { color: #dc3545; border-color: #dc3545; }
        .btn-outline-danger:hover, .btn-outline-danger:active { color: #fff; background-color: #dc3545; border-color: #dc3545; }
        .btn-outline-danger:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(220,53,69,.5); }

        .btn-group { position: relative; display: inline-flex; vertical-align: middle; }
        .btn-group > .btn { position: relative; flex: 1 1 auto; }
        .btn-group > .btn:hover, .btn-group > .btn:focus-visible, .btn-group > .btn:active { z-index: 1; }
        .btn-group > .btn:not(:first-child) { margin-left: -1px; }
        .btn-group > .btn:not(:last-child) { border-top-right-radius: 0; border-bottom-right-radius: 0; }
        .btn-group > .btn:not(:first-child) { border-top-left-radius: 0; border-bottom-left-radius: 0; }

        .btn-close {
            box-sizing: content-box;
            width: 1em;
            height: 1em;
            padding: .25em;
            color: #000;
            background: transparent url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23000'%3e%3cpath d='M.293.293a1 1 0 0 1 1.414 0L8 6.586 14.293.293a1 1 0 1 1 1.414 1.414L9.414 8l6.293 6.293a1 1 0 0 1-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 0 1-1.414-1.414L6.586 8 .293 1.707a1 1 0 0 1 0-1.414z'/%3e%3c/svg%3e") center / 1em auto no-repeat;
            border: 0;
            border-radius: .375rem;
            opacity: .5;
        }
        .btn-close:hover { color: #000; text-decoration: none; opacity: .75; }
        .btn-close:focus { outline: 0; box-shadow: 0 0 0 .25rem rgba(13,110,253,.25); opacity: 1; }
        .btn-close-white { filter: invert(1) grayscale(100%) brightness(200%); }

        /* ---------- Badges / alerts / spinner ---------- */
        .badge {
            display: inline-block;
            padding: .35em .65em;
            font-size: .75em;
            font-weight: 700;
            line-height: 1;
            color: #fff;
            text-align: center;
            white-space: nowrap;
            vertical-align: baseline;
            border-radius: .375rem;
        }
        .badge:empty { display: none; }

        .alert { position: relative; padding: 1rem; margin-bottom: 1rem; border: 1px solid transparent; border-radius: .375rem; }
        .alert-danger  { color: #58151c; background-color: #f8d7da; border-color: #f1aeb5; }
        .alert-warning { color: #664d03; background-color: #fff3cd; border-color: #ffe69c; }
        .alert-dismissible { padding-right: 3rem; }
        .alert-dismissible .btn-close { position: absolute; top: 0; right: 0; z-index: 2; padding: 1.25rem 1rem; }

        .spinner-border {
            display: inline-block;
            width: 2rem;
            height: 2rem;
            vertical-align: -.125em;
            border: .25em solid currentcolor;
            border-right-color: transparent;
            border-radius: 50%;
            animation: pca-spin .75s linear infinite;
        }
        @keyframes pca-spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner-border { animation-duration: 1.5s; } }

        .fade { transition: opacity .15s linear; }
        .fade:not(.show) { opacity: 0; }

        /* ---------- Forms ---------- */
        .form-label { margin-bottom: .5rem; }
        .form-text { margin-top: .25rem; font-size: .875em; color: rgba(33,37,41,.75); }
        .form-control {
            display: block;
            width: 100%;
            padding: .375rem .75rem;
            font-size: 1rem;
            font-weight: 400;
            line-height: 1.5;
            color: #212529;
            background-color: #fff;
            background-clip: padding-box;
            border: 1px solid #ced4da;
            -webkit-appearance: none;
            appearance: none;
            border-radius: .375rem;
            transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
        }
        .form-control:focus {
            color: #212529;
            background-color: #fff;
            border-color: #86b7fe;
            outline: 0;
            box-shadow: 0 0 0 .25rem rgba(13,110,253,.25);
        }
        .form-control::placeholder { color: rgba(33,37,41,.75); opacity: 1; }
        .form-control:disabled, .form-control[readonly] { background-color: #e9ecef; opacity: 1; }
        .form-control[type="file"] { overflow: hidden; }
        .form-control[type="file"]:not(:disabled):not([readonly]) { cursor: pointer; }
        .form-control::file-selector-button {
            padding: .375rem .75rem;
            margin: -.375rem -.75rem;
            margin-inline-end: .75rem;
            color: #212529;
            background-color: #e9ecef;
            border: 0 solid;
            border-inline-end-width: 1px;
            border-radius: 0;
            pointer-events: none;
        }
        textarea.form-control { min-height: calc(1.5em + .75rem + 2px); }
        .form-control-sm { min-height: calc(1.5em + .5rem + 2px); padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }

        .form-select {
            display: block;
            width: 100%;
            padding: .375rem 2.25rem .375rem .75rem;
            font-size: 1rem;
            font-weight: 400;
            line-height: 1.5;
            color: #212529;
            background-color: #fff;
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
            background-repeat: no-repeat;
            background-position: right .75rem center;
            background-size: 16px 12px;
            border: 1px solid #ced4da;
            border-radius: .375rem;
            -webkit-appearance: none;
            appearance: none;
            transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
        }
        .form-select:focus { border-color: #86b7fe; outline: 0; box-shadow: 0 0 0 .25rem rgba(13,110,253,.25); }
        .form-select:disabled { background-color: #e9ecef; }

        .form-check { display: block; min-height: 1.5rem; padding-left: 1.5em; margin-bottom: .125rem; }
        .form-check .form-check-input { float: left; margin-left: -1.5em; }
        .form-check-inline { display: inline-block; margin-right: 1rem; }
        .form-check-input {
            width: 1em;
            height: 1em;
            margin-top: .25em;
            vertical-align: top;
            background-color: #fff;
            background-repeat: no-repeat;
            background-position: center;
            background-size: contain;
            border: 1px solid rgba(0,0,0,.25);
            -webkit-appearance: none;
            appearance: none;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .form-check-input[type="checkbox"] { border-radius: .25em; }
        .form-check-input[type="radio"] { border-radius: 50%; }
        .form-check-input:focus { border-color: #86b7fe; outline: 0; box-shadow: 0 0 0 .25rem rgba(13,110,253,.25); }
        .form-check-input:checked { background-color: #0d6efd; border-color: #0d6efd; }
        .form-check-input:checked[type="checkbox"] {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3e%3cpath fill='none' stroke='%23fff' stroke-linecap='round' stroke-linejoin='round' stroke-width='3' d='m6 10 3 3 6-6'/%3e%3c/svg%3e");
        }
        .form-check-input:checked[type="radio"] {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='-4 -4 8 8'%3e%3ccircle r='2' fill='%23fff'/%3e%3c/svg%3e");
        }
        .form-check-input:disabled { pointer-events: none; opacity: .5; }

        /* ---------- Tables ---------- */
        .table { width: 100%; margin-bottom: 1rem; color: #000; vertical-align: top; border-color: #dee2e6; }
        .table > :not(caption) > * > * {
            padding: .5rem;
            border-bottom-width: 1px;
            box-shadow: inset 0 0 0 9999px var(--tbl-bg, transparent);
        }
        .table > tbody { vertical-align: inherit; }
        .table > thead { vertical-align: bottom; }
        .table > :not(:first-child) { border-top: 2px solid currentcolor; }
        .table-light { --tbl-bg: #f8f9fa; color: #000; border-color: #dfe0e1; }
        .table-hover > tbody > tr:hover > * { --tbl-bg: rgba(33,37,41,.075); }
        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }

        /* ---------- Modals ---------- */
        .modal {
            position: fixed;
            top: 0;
            left: 0;
            z-index: 1055;
            display: none;
            width: 100%;
            height: 100%;
            overflow-x: hidden;
            overflow-y: auto;
            outline: 0;
        }
        .modal-dialog { position: relative; width: auto; margin: .5rem; pointer-events: none; }
        .modal.fade .modal-dialog { transition: transform .3s ease-out; transform: translate(0, -50px); }
        .modal.show .modal-dialog { transform: none; }
        .modal.modal-static .modal-dialog { transform: scale(1.02); }
        .modal-dialog-scrollable { height: calc(100% - 1rem); }
        .modal-dialog-scrollable .modal-content { max-height: 100%; overflow: hidden; }
        .modal-dialog-scrollable .modal-body { overflow-y: auto; }
        .modal-dialog-centered { display: flex; align-items: center; min-height: calc(100% - 1rem); }
        .modal-content {
            position: relative;
            display: flex;
            flex-direction: column;
            width: 100%;
            pointer-events: auto;
            background-color: #fff;
            background-clip: padding-box;
            border: 1px solid rgba(0,0,0,.175);
            border-radius: .5rem;
            outline: 0;
        }
        .modal-backdrop { position: fixed; top: 0; left: 0; z-index: 1050; width: 100vw; height: 100vh; background-color: #000; }
        .modal-backdrop.fade { opacity: 0; }
        .modal-backdrop.show { opacity: .5; }
        .modal-header {
            display: flex;
            flex-shrink: 0;
            align-items: center;
            padding: 1rem;
            border-bottom: 1px solid #dee2e6;
            border-top-left-radius: calc(.5rem - 1px);
            border-top-right-radius: calc(.5rem - 1px);
        }
        .modal-header .btn-close { padding: .5rem; margin: -.5rem -.5rem -.5rem auto; }
        .modal-title { margin-bottom: 0; line-height: 1.5; }
        .modal-body { position: relative; flex: 1 1 auto; padding: 1rem; }
        .modal-footer {
            display: flex;
            flex-shrink: 0;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            padding: .75rem;
            border-top: 1px solid #dee2e6;
            border-bottom-right-radius: calc(.5rem - 1px);
            border-bottom-left-radius: calc(.5rem - 1px);
        }
        .modal-footer > * { margin: .25rem; }
        @media (min-width: 576px) {
            .modal-dialog { max-width: 500px; margin: 1.75rem auto; }
            .modal-dialog-scrollable { height: calc(100% - 3.5rem); }
            .modal-dialog-centered { min-height: calc(100% - 3.5rem); }
        }
        @media (min-width: 992px) {
            .modal-lg, .modal-xl { max-width: 800px; }
        }
        @media (min-width: 1200px) {
            .modal-xl { max-width: 1140px; }
        }
        .modal-fullscreen { width: 100vw; max-width: none; height: 100%; margin: 0; }
        .modal-fullscreen .modal-content { height: 100%; border: 0; border-radius: 0; }
        .modal-fullscreen .modal-header, .modal-fullscreen .modal-footer { border-radius: 0; }
        .modal-fullscreen .modal-body { overflow-y: auto; }
        @media (max-width: 575.98px) {
            .modal-fullscreen-sm-down { width: 100vw; max-width: none; height: 100%; margin: 0; }
            .modal-fullscreen-sm-down .modal-content { height: 100%; border: 0; border-radius: 0; }
            .modal-fullscreen-sm-down .modal-header, .modal-fullscreen-sm-down .modal-footer { border-radius: 0; }
            .modal-fullscreen-sm-down .modal-body { overflow-y: auto; }
        }
        @media (max-width: 767.98px) {
            .modal-fullscreen-md-down { width: 100vw; max-width: none; height: 100%; margin: 0; }
            .modal-fullscreen-md-down .modal-content { height: 100%; border: 0; border-radius: 0; }
            .modal-fullscreen-md-down .modal-header, .modal-fullscreen-md-down .modal-footer { border-radius: 0; }
            .modal-fullscreen-md-down .modal-body { overflow-y: auto; }
        }
        .modal-open { overflow: hidden; }

        /* ---------- Burger / close icons (inline SVG, no icon font) ---------- */
        .burger-icon { display: inline-flex; align-items: center; justify-content: center; line-height: 1; }
        .burger-icon svg { display: block; width: 1em; height: 1em; }
        .burger-icon .ic-x { display: none; }
        .burger-icon.is-open .ic-list { display: none; }
        .burger-icon.is-open .ic-x { display: block; }

        /* ---------- Utilities ---------- */
        .d-flex { display: flex !important; }
        .d-inline-flex { display: inline-flex !important; }
        .d-block { display: block !important; }
        .d-none { display: none !important; }
        @media (min-width: 768px) { .d-md-none { display: none !important; } }
        .flex-wrap { flex-wrap: wrap !important; }
        @media (min-width: 768px) { .flex-md-nowrap { flex-wrap: nowrap !important; } }
        .align-items-start { align-items: flex-start !important; }
        .align-items-end { align-items: flex-end !important; }
        .align-items-center { align-items: center !important; }
        .align-middle { vertical-align: middle !important; }
        .justify-content-between { justify-content: space-between !important; }
        .gap-2 { gap: .5rem !important; }
        .h-100 { height: 100% !important; }
        .w-100 { width: 100% !important; }
        .position-relative { position: relative !important; }
        .text-center { text-align: center !important; }
        .text-end { text-align: right !important; }
        .text-start { text-align: left !important; }
        .text-nowrap { white-space: nowrap !important; }
        .small { font-size: .875em; }
        .fw-bold { font-weight: 700 !important; }
        .fw-normal { font-weight: 400 !important; }
        .text-muted { color: rgba(33,37,41,.75) !important; }
        .text-success { color: #198754 !important; }
        .text-danger { color: #dc3545 !important; }
        .text-primary { color: #0d6efd !important; }
        .text-white { color: #fff !important; }
        .text-dark { color: #212529 !important; }
        .bg-white { background-color: #fff !important; }
        .bg-light { background-color: #f8f9fa !important; }
        .bg-dark { background-color: #212529 !important; }
        .bg-success { background-color: #198754 !important; }
        .bg-danger { background-color: #dc3545 !important; }
        .bg-warning { background-color: #ffc107 !important; }
        .bg-secondary { background-color: #6c757d !important; }
        .text-bg-danger-subtle { color: #58151c !important; background-color: #f8d7da !important; }
        .border { border: 1px solid #dee2e6 !important; }
        .border-0 { border: 0 !important; }
        .border-top { border-top: 1px solid #dee2e6 !important; }
        .border-bottom { border-bottom: 1px solid #dee2e6 !important; }
        .border-start { border-left: 1px solid #dee2e6 !important; }
        .border-success { border-color: #198754 !important; }
        .border-light { border-color: #f8f9fa !important; }
        .rounded { border-radius: .375rem !important; }
        .rounded-pill { border-radius: 50rem !important; }
        .shadow-sm { box-shadow: 0 .125rem .25rem rgba(0,0,0,.075) !important; }
        .shadow-lg { box-shadow: 0 1rem 3rem rgba(0,0,0,.175) !important; }
        .visually-hidden {
            position: absolute !important;
            width: 1px !important;
            height: 1px !important;
            padding: 0 !important;
            margin: -1px !important;
            overflow: hidden !important;
            clip: rect(0,0,0,0) !important;
            white-space: nowrap !important;
            border: 0 !important;
        }

        /* spacing: m/p + t b s e x y, scale 0-5 */
        .m-0 { margin: 0 !important; }
        .m-1 { margin: .25rem !important; }
        .m-2 { margin: .5rem !important; }
        .m-3 { margin: 1rem !important; }
        .m-4 { margin: 1.5rem !important; }
        .m-5 { margin: 3rem !important; }
        .mt-0 { margin-top: 0 !important; }
        .mt-1 { margin-top: .25rem !important; }
        .mt-2 { margin-top: .5rem !important; }
        .mt-3 { margin-top: 1rem !important; }
        .mt-4 { margin-top: 1.5rem !important; }
        .mt-5 { margin-top: 3rem !important; }
        .mb-0 { margin-bottom: 0 !important; }
        .mb-1 { margin-bottom: .25rem !important; }
        .mb-2 { margin-bottom: .5rem !important; }
        .mb-3 { margin-bottom: 1rem !important; }
        .mb-4 { margin-bottom: 1.5rem !important; }
        .mb-5 { margin-bottom: 3rem !important; }
        .ms-0 { margin-left: 0 !important; }
        .ms-1 { margin-left: .25rem !important; }
        .ms-2 { margin-left: .5rem !important; }
        .ms-3 { margin-left: 1rem !important; }
        .ms-4 { margin-left: 1.5rem !important; }
        .ms-5 { margin-left: 3rem !important; }
        .me-0 { margin-right: 0 !important; }
        .me-1 { margin-right: .25rem !important; }
        .me-2 { margin-right: .5rem !important; }
        .me-3 { margin-right: 1rem !important; }
        .me-4 { margin-right: 1.5rem !important; }
        .me-5 { margin-right: 3rem !important; }
        .mx-0 { margin-left: 0 !important; margin-right: 0 !important; }
        .mx-1 { margin-left: .25rem !important; margin-right: .25rem !important; }
        .mx-2 { margin-left: .5rem !important; margin-right: .5rem !important; }
        .mx-3 { margin-left: 1rem !important; margin-right: 1rem !important; }
        .mx-4 { margin-left: 1.5rem !important; margin-right: 1.5rem !important; }
        .mx-5 { margin-left: 3rem !important; margin-right: 3rem !important; }
        .my-0 { margin-top: 0 !important; margin-bottom: 0 !important; }
        .my-1 { margin-top: .25rem !important; margin-bottom: .25rem !important; }
        .my-2 { margin-top: .5rem !important; margin-bottom: .5rem !important; }
        .my-3 { margin-top: 1rem !important; margin-bottom: 1rem !important; }
        .my-4 { margin-top: 1.5rem !important; margin-bottom: 1.5rem !important; }
        .my-5 { margin-top: 3rem !important; margin-bottom: 3rem !important; }
        .p-0 { padding: 0 !important; }
        .p-1 { padding: .25rem !important; }
        .p-2 { padding: .5rem !important; }
        .p-3 { padding: 1rem !important; }
        .p-4 { padding: 1.5rem !important; }
        .p-5 { padding: 3rem !important; }
        .pt-0 { padding-top: 0 !important; }
        .pt-1 { padding-top: .25rem !important; }
        .pt-2 { padding-top: .5rem !important; }
        .pt-3 { padding-top: 1rem !important; }
        .pt-4 { padding-top: 1.5rem !important; }
        .pt-5 { padding-top: 3rem !important; }
        .pb-0 { padding-bottom: 0 !important; }
        .pb-1 { padding-bottom: .25rem !important; }
        .pb-2 { padding-bottom: .5rem !important; }
        .pb-3 { padding-bottom: 1rem !important; }
        .pb-4 { padding-bottom: 1.5rem !important; }
        .pb-5 { padding-bottom: 3rem !important; }
        .ps-0 { padding-left: 0 !important; }
        .ps-1 { padding-left: .25rem !important; }
        .ps-2 { padding-left: .5rem !important; }
        .ps-3 { padding-left: 1rem !important; }
        .ps-4 { padding-left: 1.5rem !important; }
        .ps-5 { padding-left: 3rem !important; }
        .pe-0 { padding-right: 0 !important; }
        .pe-1 { padding-right: .25rem !important; }
        .pe-2 { padding-right: .5rem !important; }
        .pe-3 { padding-right: 1rem !important; }
        .pe-4 { padding-right: 1.5rem !important; }
        .pe-5 { padding-right: 3rem !important; }
        .px-0 { padding-left: 0 !important; padding-right: 0 !important; }
        .px-1 { padding-left: .25rem !important; padding-right: .25rem !important; }
        .px-2 { padding-left: .5rem !important; padding-right: .5rem !important; }
        .px-3 { padding-left: 1rem !important; padding-right: 1rem !important; }
        .px-4 { padding-left: 1.5rem !important; padding-right: 1.5rem !important; }
        .px-5 { padding-left: 3rem !important; padding-right: 3rem !important; }
        .py-0 { padding-top: 0 !important; padding-bottom: 0 !important; }
        .py-1 { padding-top: .25rem !important; padding-bottom: .25rem !important; }
        .py-2 { padding-top: .5rem !important; padding-bottom: .5rem !important; }
        .py-3 { padding-top: 1rem !important; padding-bottom: 1rem !important; }
        .py-4 { padding-top: 1.5rem !important; padding-bottom: 1.5rem !important; }
        .py-5 { padding-top: 3rem !important; padding-bottom: 3rem !important; }
        .ms-auto { margin-left: auto !important; }
        .mx-auto { margin-left: auto !important; margin-right: auto !important; }
        @media (min-width: 576px) { .ms-sm-auto { margin-left: auto !important; } }
        @media (min-width: 768px) { .px-md-4 { padding-left: 1.5rem !important; padding-right: 1.5rem !important; } }
    </style>
    <link rel="stylesheet" href="technician_dashboard.css">
    <style>
        /* ---------- Embedded from technician_reports.css ---------- */
         @media print {
            #sidebarMenu, .btn, .border-bottom, .search-wrapper { 
                display: none ; 
            }
            
            table th:last-child, 
            table td:last-child { 
                display: none ; 
            }

            main { width: 100%; margin: 0; padding: 0; }
            .card { border: 1px solid #ddd !important; box-shadow: none }
            .detail-section { border-left: 4px solid #28a745}
            .table-responsive { overflow: visible; }
        
            thead { display: table-header-group; }
            tfoot { display: table-footer-group; }
            table, tbody, tr, td, th { page-break-inside: avoid; }
            tr { page-break-after: auto; }
        }
        .image-gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 12px;
            margin-top: 15px;
        }
        .gallery-image {
            position: relative;
            border-radius: 8px;
            overflow: hidden;
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            aspect-ratio: 1;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .search-wrapper { position: relative; }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #6c757d; pointer-events: none; }
        .search-input { padding-left: 45px; border-radius: 10px; border: 1px solid #dee2e6; height: 50px; }

        .gallery-image:hover {
            transform: scale(1.05);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        .gallery-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .detail-section {
            background: #f8f9fa;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
            border-left: 4px solid #28a745;
        }
        .detail-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            border-bottom: 1px solid #e9ecef;
        }
        .detail-row:last-child {
            border-bottom: none;
        }
        .detail-label {
            font-weight: 600;
            color: #555;
            min-width: 150px;
        }
        .detail-value {
            color: #333;
            text-align: right;
            flex-grow: 1;
        }
        .modal-body {
            max-height: 70vh;
            overflow-y: auto;
        }
        .modal-header {
            border-bottom: 2px solid #28a745;
        }
        
        .section-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: #28a745;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: #28a745;
        }
        .gallery-image {
            position: relative;
            border-radius: 8px;
            overflow: hidden;
            background: #f8f9fa;
            border: 2px solid #dee2e6;
            aspect-ratio: 1;
            cursor: pointer;
            transition: all 0.3s;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        .gallery-image:hover {
            transform: scale(1.08);
            box-shadow: 0 6px 15px rgba(40, 167, 69, 0.3);
            border-color: #28a745;
        }
        .gallery-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .image-viewer-modal .modal-body {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 !important;
            background: #000;
        }
        .image-viewer-modal img {
            max-width: 100%;
            max-height: 75vh;
            object-fit: contain;
        }

        .report-section .report-key {
            font-weight: 600;
            color: #343a40;
        }
        .report-section .report-value {
            color: #212529;
            min-width: 200px;
            text-align: right;
        }
        .report-section .badge {
            font-size: 0.95rem;
            padding: 0.45rem 0.6rem;
        }
        .modal-header .modal-title {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .modal-header .modal-title::before {
            content: '\1F4C4'; 
        }
        .report-section .card-header { background: #f8f9fa; }

        /* Farmer monitoring history modal */
        #reportHistoryTable tr.clickable-row { cursor: pointer; }
        #reportHistoryTable tr.clickable-row:hover { background-color: #d8f3dc; }
        .visit-badge {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            background: linear-gradient(135deg, #157347, #198754);
            color: white;
            white-space: nowrap;
        }
        .status {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .status-good { background: #d1f5dd; color: #137333; }
        .status-risk { background: #fff4cc; color: #8a6d00; }
        .status-critical { background: #f8d7da; color: #842029; }
        .status-default { background: #e9ecef; color: #495057; }

        #farmerHistoryBody .record-modal-section { margin-bottom: 24px; }
        #farmerHistoryBody .record-modal-section:last-child { margin-bottom: 0; }
        #farmerHistoryBody .record-modal-section-title {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 12px;
            color: #198754;
            font-size: 15px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .04em;
        }
        #farmerHistoryBody .record-detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 16px;
        }
        #farmerHistoryBody .record-detail-item {
            background: #f8f9fa;
            border-radius: 12px;
            padding: 12px 16px;
        }
        #farmerHistoryBody .record-detail-label {
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #6c757d;
            font-weight: 600;
            margin-bottom: 4px;
        }
        #farmerHistoryBody .record-detail-value {
            font-size: 15px;
            color: #212529;
            font-weight: 500;
            word-break: break-word;
        }
        #farmerHistoryBody .record-modal-notes {
            margin: 0;
            padding: 14px 16px;
            background: #f8f9fa;
            border-left: 4px solid #198754;
            border-radius: 8px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }
        #farmerHistoryBody .record-modal-photo-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
            gap: 10px;
        }
        #farmerHistoryBody .record-modal-photo-grid img {
            width: 100%;
            aspect-ratio: 4 / 3;
            object-fit: cover;
            border-radius: 8px;
            cursor: zoom-in;
        }
        .farmer-modal-meta {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 8px;
        }
        .history-visit {
            background: #f8f9fa;
            border: 1px solid #e9ecef;
            border-radius: 14px;
            margin-bottom: 20px;
            overflow: hidden;
        }
        .history-visit:last-child { margin-bottom: 0; }
        .history-visit-head {
            background: linear-gradient(135deg, #157347, #198754);
            color: white;
            padding: 12px 18px;
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .history-visit-num { font-weight: 700; font-size: 15px; white-space: nowrap; }
        .history-visit-date { opacity: 0.92; font-size: 13px; }
        .history-visit-head .status { background: rgba(255,255,255,0.22); color: white; }
        .history-visit-head .btn { text-transform: none; letter-spacing: normal; padding: 0.25rem 0.6rem; font-size: 0.8rem; }
        .history-visit-body { padding: 20px; }
        .history-visit-body .record-modal-section { margin-bottom: 16px; }
        .history-visit-body .record-modal-section-title { font-size: 13px; margin-bottom: 10px; }
        .history-visit-body .record-detail-grid { grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 10px; }
        .history-visit-body .record-detail-item { padding: 10px 14px; }
        .history-empty { text-align: center; padding: 40px; color: #6c757d; }

        /* Visit list (click farmer -> pick a visit) */
        .history-visit-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .history-visit-list-row {
            display: flex;
            align-items: center;
            gap: 14px;
            width: 100%;
            text-align: left;
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-left: 4px solid #198754;
            border-radius: 12px;
            padding: 14px 18px;
            cursor: pointer;
            transition: all 0.2s;
            color: #212529;
            font-family: inherit;
            font-size: 14px;
        }
        .history-visit-list-row:hover {
            background: linear-gradient(135deg, #d8f3dc, #f0fbf1);
            border-color: #198754;
            transform: translateX(4px);
        }
        .history-visit-list-row .history-visit-num {
            font-weight: 700;
            color: #198754;
        }
        .history-visit-list-row .history-visit-date {
            color: #6c757d;
            font-size: 13px;
            margin-left: auto;
        }
        .history-visit-list-row .status {
            margin-left: 6px;
        }
        .history-visit-arrow {
            font-size: 20px;
            color: #198754;
            font-weight: 700;
            margin-left: 6px;
        }

        /* Modal layering fix:
           The fixed sidebar (z-index 10; mobile 1100) and the mobile sidebar
           toggle (z-index 1200) sit above the default modal stacking
           (1055/backdrop 1050), so an open modal can appear behind them.
           Raise every modal + backdrop above all page chrome. Painting order
           among stacked modals is handled by bringModalToFront(). */
        .modal {
            z-index: 1340 !important;
        }
        .modal-backdrop {
            z-index: 1330 !important;
        }

        /* ---------- Page-specific styles ---------- */
        /* ---------- Mobile burger menu / off-canvas sidebar ---------- */
        .mobile-sidebar-toggle { display: none; }
        .sidebar-overlay { display: none; }

        @media (max-width: 767.98px) {
            .mobile-sidebar-toggle {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                position: fixed;
                top: calc(.75rem + env(safe-area-inset-top, 0px));
                left: .75rem;
                z-index: 1046;
                width: 44px;
                height: 44px;
                padding: 0;
                font-size: 1.75rem;
                line-height: 1;
                color: #fff;
                background: #1b4332;
                border: 0;
                border-radius: .5rem;
                box-shadow: 0 2px 8px rgba(0,0,0,.3);
                cursor: pointer;
                -webkit-tap-highlight-color: transparent;
            }
            .mobile-sidebar-toggle:focus-visible { outline: 3px solid #95d5b2; outline-offset: 2px; }

            /* leave room so the fixed burger never covers page content */
            body { padding-top: 3.75rem; }
            main { margin-left: 0 !important; width: 100% !important; }

            .sidebar {
                display: flex !important;
                flex-direction: column;
                position: fixed !important;
                top: 0;
                left: 0;
                bottom: 0;
                width: 270px;
                max-width: 85vw;
                height: 100% !important;
                margin: 0 !important;
                overflow-y: auto;
                -webkit-overflow-scrolling: touch;
                z-index: 1045;
                transform: translateX(-100%);
                visibility: hidden;
                transition: transform .28s ease, visibility 0s linear .28s;
                box-shadow: none;
            }
            .sidebar.open {
                transform: translateX(0);
                visibility: visible;
                transition: transform .28s ease, visibility 0s;
                box-shadow: 4px 0 18px rgba(0,0,0,.35);
            }

            .sidebar-overlay {
                display: block;
                position: fixed;
                inset: 0;
                z-index: 1044;
                background: rgba(0,0,0,.5);
                opacity: 0;
                pointer-events: none;
                transition: opacity .28s ease;
            }
            .sidebar-overlay.show { opacity: 1; pointer-events: auto; }

            body.sidebar-open { overflow: hidden; }
        }
        @media (prefers-reduced-motion: reduce) {
            .sidebar, .sidebar-overlay { transition: none !important; }
        }
                .toggle-btn-active { background-color: #198754; color: white; border-color: #198754; }

        /* Summary tiles. Three equal cards: the column is a flex box so every
         * card fills its cell, and the value sits on the same baseline in all
         * three because the label block reserves two lines and the value is
         * pushed down with margin-top:auto. */
        .summary-stats { row-gap: 1rem; }
        .summary-stats > [class*="col-"] { display: flex; }

        .stat-card {
            width: 100%;
            border-left: 4px solid var(--stat-accent, #0d6efd);
        }

        .stat-card .card-body {
            display: flex;
            flex-direction: column;
            flex: 1 1 auto;
            min-height: 104px;
            padding: 1.15rem 1.35rem 1.25rem;
        }

        .stat-card .card-subtitle {
            margin: 0 0 .55rem;
            min-height: 2.6em;
            font-size: .78rem;
            font-weight: 600;
            letter-spacing: .04em;
            line-height: 1.3;
        }

        .stat-card .card-title {
            margin: 0;
            margin-top: auto;
            font-size: clamp(1.6rem, 1.1rem + 1.5vw, 2.25rem);
            line-height: 1.1;
            font-variant-numeric: tabular-nums;
            overflow-wrap: break-word;
        }

        /* Visit number inside a history list row. The shared .visit-badge is sized
         * for a table cell, which is too tall for these single-line rows. */
        .history-visit-list-row .visit-badge {
            padding: 2px 9px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .02em;
            white-space: nowrap;
            flex: 0 0 auto;
        }

        /* Died seedlings in each history visit row. */
        .history-visit-list-row .history-visit-died {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex: 0 0 auto;
            padding: 2px 10px;
            border: 1px solid #f1aeb5;
            border-radius: 999px;
            background: #f8d7da;
            color: #842029;
            font-size: 12px;
            line-height: 1.4;
            white-space: nowrap;
        }
        /* Photo viewer: big X always visible over the photo. */
        #imageViewerModal .modal-body { position: relative; text-align: center; background: #111; }
        #imageViewerModal #viewerImage { max-width: 100%; max-height: 80vh; object-fit: contain; }
        #imageViewerModal .viewer-x-btn {
            position: absolute; top: 10px; right: 14px; z-index: 5;
            width: 40px; height: 40px; border: 0; border-radius: 50%;
            background: rgba(0,0,0,.65); color: #fff; font-size: 28px; line-height: 38px;
            cursor: pointer;
        }
        #imageViewerModal .viewer-x-btn:hover { background: #dc3545; }

        /* Alive seedlings in each history visit row, as submitted by the technician. */
        .history-visit-list-row .history-visit-alive {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex: 0 0 auto;
            padding: 2px 10px;
            border: 1px solid #a3cfbb;
            border-radius: 999px;
            background: #d1e7dd;
            color: #0f5132;
            font-size: 12px;
            line-height: 1.4;
            white-space: nowrap;
        }
        .history-visit-list-row .history-visit-alive .alive-label { font-weight: 600; text-transform: uppercase; letter-spacing: .03em; font-size: 10.5px; }
        .history-visit-list-row .history-visit-alive .alive-count { font-weight: 700; font-variant-numeric: tabular-nums; }
        .history-visit-list-row .history-visit-died .died-label { font-weight: 600; text-transform: uppercase; letter-spacing: .03em; font-size: 10.5px; }
        .history-visit-list-row .history-visit-died .died-count { font-weight: 700; font-variant-numeric: tabular-nums; }

        /* Monitoring report modal: uses the whole screen and stays usable on phones. */
        #reportDetailModal.report-fullscreen .modal-dialog {
            width: 100%;
            max-width: none;
            height: 100%;
            margin: 0;
        }
        #reportDetailModal.report-fullscreen .modal-content {
            height: 100%;
            border-radius: 0;
        }
        #reportDetailModal.report-fullscreen .modal-body {
            padding: 1.25rem 1.5rem;
            overflow-x: hidden;
            -webkit-overflow-scrolling: touch;
        }
        #reportDetailModal.report-fullscreen #reportContent {
            width: 100%;
            max-width: 1400px;
            margin: 0 auto;
            overflow-wrap: anywhere;
        }
        #reportDetailModal.report-fullscreen #reportContent img { max-width: 100%; height: auto; }
        #reportDetailModal.report-fullscreen #reportContent table { display: block; max-width: 100%; overflow-x: auto; }
        #reportDetailModal.report-fullscreen .record-detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 230px), 1fr));
            gap: .75rem;
        }
        #reportDetailModal.report-fullscreen .modal-footer {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: .5rem;
            padding-bottom: calc(.75rem + env(safe-area-inset-bottom, 0px));
        }
        #reportDetailModal.report-fullscreen .modal-footer > .btn { margin: 0; }
        @media (max-width: 575.98px) {
            #reportDetailModal.report-fullscreen .modal-body { padding: .85rem; }
            #reportDetailModal.report-fullscreen .modal-header { padding: .75rem .85rem; }
            #reportDetailModal.report-fullscreen .modal-footer { justify-content: stretch; padding-left: .85rem; padding-right: .85rem; }
            #reportDetailModal.report-fullscreen .modal-footer > .btn { flex: 1 1 calc(50% - .5rem); white-space: normal; }
            #reportDetailModal.report-fullscreen .modal-footer > .btn-warning { flex-basis: 100%; order: -1; }
        }
    </style>

</head>
<body>
<button class="mobile-sidebar-toggle" id="sidebarToggle" type="button" aria-label="Toggle navigation" aria-controls="appSidebar" aria-expanded="false" onclick="toggleSidebar()">
    <span class="burger-icon" id="sidebarToggleIcon" aria-hidden="true"><svg class="ic-list" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M2 4h12M2 8h12M2 12h12"/></svg><svg class="ic-x" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M3 3l10 10M13 3L3 13"/></svg></span>
</button>
<div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<div class="container-fluid">

<div class="container-fluid">
    <div class="row">
    <aside class="sidebar" id="appSidebar">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="brand-logo">
            <p class="brand-name">Philippine Coconut Authority</p>
        </div>

        <ul class="nav-menu">
            <p class="nav-welcome">Welcome, <?php echo htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php" >Dashboard</a></li>
            <li><a href="technician_farmers.php" >Beneficiary List</a></li>
            <li><a href="allocate_resources.php">Allocate Seeds</a></li>
            <li><a href="technician_schedules.php">Schedules<?= scheduleNavBadge($pendingScheduleCount) ?></a></li>
            <li><a href="technician_reports.php"  class="active">Reports</a></li>
            <li><a href="survival_rate.php">Survival Rate </a></li>
            <li><a href="technician_profile.php" >Profile</a></li>
            <li><a href="technician_logout.php">Log Out</a></li>
        </ul>
    </aside>

        <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4">
            <div class="d-md-none p-3 mb-3 d-flex justify-content-between align-items-center bg-dark text-white rounded mt-2">
                <h5 class="m-0">Philippine Coconut Authority</h5>
            </div>

            <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                <div>
                    <h1 class="h2">Monitoring Reports</h1>
                    <!-- <p class="text-muted small">Generated for <?php echo htmlspecialchars($full_name); ?></p> -->
                </div>
                <div>
                <div class="d-inline-flex align-items-center gap-2 me-1">
                    <label for="printMonth" class="small text-muted mb-0">Month</label>
                    <input type="month" id="printMonth" class="form-control form-control-sm" style="width: 160px;">
                </div>
                <button type="button" onclick="printReportTable()" class="btn btn-sm px-4" style="background-color: #d8f3dc; border: 1px solid #b7e4c7;">
                    <span>🖨️</span> Print PDF
                </button>
                <!-- <button type="button" class="btn btn-sm btn-success ms-2" onclick="openGenerateReportModal()">
                    <span>📝</span> Generate Report
                </button> -->
                </div>
            </div>

            <div class="row g-3 g-xl-4 mb-4 summary-stats">
                <div class="col-12 col-sm-6 col-md-4">
                    <div class="card stat-card border-0 shadow-sm h-100" style="--stat-accent: #0d6efd;">
                        <div class="card-body">
                            <h6 class="card-subtitle text-muted">Total Visits</h6>
                            <h2 class="card-title fw-bold text-primary"><?= $stats['total_reports'] ?? 0; ?></h2>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-md-4">
                    <div class="card stat-card border-0 shadow-sm h-100" style="--stat-accent: #198754;">
                        <div class="card-body">
                            <h6 class="card-subtitle text-muted">Avg. Survival Rate</h6>
                            <h2 class="card-title fw-bold text-success"><?= number_format($stats['avg_survival'] ?? 0, 1); ?>%</h2>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-md-4">
                    <div class="card stat-card border-0 shadow-sm h-100" style="--stat-accent: #dc3545;">
                        <div class="card-body">
                            <h6 class="card-subtitle text-muted">Total Dead Seedlings</h6>
                            <h2 class="card-title fw-bold text-danger"><?= $stats['total_loss'] ?? 0; ?></h2>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Optional fourth tile. Kept out of the grid so it does not leave a
                 blank column; restore it by adding a col-12 col-sm-6 col-md-3
                 wrapper inside the row above.
                 <div class="card stat-card border-0 shadow-sm h-100" style="--stat-accent: #198754;">
                     <div class="card-body">
                         <h6 class="card-subtitle text-muted">Good Seedlings</h6>
                         <h2 class="card-title fw-bold text-success"><?= number_format($total_good_seedlings); ?></h2>
                     </div>
                 </div>
            -->

            <div class="search-wrapper mb-4 shadow-sm">
                <span class="search-icon">🔍</span>
                <input type="text" id="reportSearch" class="form-control search-input" placeholder="Search reports by beneficiary, barangay, date or survival rate...">
            </div>

            <div class="card shadow-sm border-0 mb-5">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <div>
                        <h5 class="mb-0 fw-bold">Monitoring Record History</h5>
                        <div class="text-muted small">View monitoring visits or technician-generated reports</div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <div class="btn-group" role="group" aria-label="Report view toggle">
                            <button type="button" id="btnShowMonitoring" class="btn btn-sm btn-outline-success toggle-btn-active">Monitoring Records</button>
                            <!-- <button type="button" id="btnShowGenerated" class="btn btn-sm btn-outline-success">Generated Reports</button> -->
                        </div>
                        <button type="button" id="exportGeneratedBtn" class="btn btn-sm btn-success" title="Export the monitoring records to CSV">Export CSV</button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" id="monitoringWrapper">
                        <table id="reportHistoryTable" class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Latest Visit</th>
                                    <th>Beneficiary Name</th>
                                    <th>Barangay</th>
                                    <th>Visits</th>
                                    <th>Total Monitored</th>
                                    <th>Alive Seedlings</th>
                                    <th>Died Seedlings</th>
                                    <th>Critical</th>
                                    <th>At Risk</th>
                                    <th>Rate</th>
                                    <th>Condition</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($farmerGroups)): ?>
                                    <?php foreach ($farmerGroupOrder as $fid):
                                        $g = $farmerGroups[$fid];
                                        $latest = $g['latest'];
                                        $farmerPayload = $g;
                                        unset($farmerPayload['latest'], $farmerPayload['latest_key']);
                                        $latestRate = $latest['survival_rate'] !== null
                                            ? (float)str_replace('%', '', (string)$latest['survival_rate'])
                                            : null;
                                    ?>
                                    <tr class="clickable-row" data-farmer="<?= htmlspecialchars(json_encode($farmerPayload), ENT_QUOTES, 'UTF-8'); ?>">
                                        <td>
                                            <?php if (!empty($latest['visit_date']) && $latest['visit_date'] !== '0000-00-00'): ?>
                                                <strong><?= date('M d, Y', strtotime($latest['visit_date'])); ?></strong>
                                            <?php else: ?>
                                                <span class="text-muted">N/A</span>
                                            <?php endif; ?>
                                            <?php if (!empty($latest['uploaded_at']) && $latest['uploaded_at'] !== '0000-00-00 00:00:00'): ?>
                                                <br><small class="text-muted">Submitted <?= date('M d, Y h:i A', strtotime($latest['uploaded_at'])); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="fw-bold">
                                            <?= htmlspecialchars($g['farmer_name']); ?>
                                            <?php if (!empty($g['municipality'])): ?>
                                                <br><small class="text-muted fw-normal"><?= htmlspecialchars($g['municipality']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($g['barangay']); ?></td>
                                        <td><span class="visit-badge"><?= (int)$g['visit_count']; ?> visit<?= $g['visit_count'] > 1 ? 's' : ''; ?></span></td>
                                        <td>
                                            <span class="fw-bold text-dark"><?= $latest['total_seedlings'] !== null ? number_format($latest['total_seedlings']) : 'N/A'; ?></span>
                                        </td>
                                        <td>
                                            <span class="text-success"><?= $latest['surviving_seedlings'] !== null ? number_format((int)$latest['surviving_seedlings']) : 'N/A'; ?></span>
                                        </td>
                                        <td>
                                            <span class="fw-bold text-danger"><?= $latest['dead_seedlings'] !== null ? number_format((int)$latest['dead_seedlings']) : 'N/A'; ?></span>
                                        </td>
                                        <td>
                                            <span class="fw-bold text-danger"><?= number_format((int)$latest['critical_seedlings']); ?></span>
                                        </td>
                                        <td>
                                            <span class="fw-bold" style="color:#a16207;"><?= number_format((int)$latest['at_risk_seedlings']); ?></span>
                                        </td>
                                        <td>
                                            <span class="fw-bold <?= $latestRate === null ? 'text-muted' : ($latestRate < 70 ? 'text-danger' : 'text-success'); ?>">
                                                <?= $latest['survival_rate'] !== null ? $latest['survival_rate'] : 'N/A'; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php
                                                $badge = 'bg-secondary';
                                                if ($latest['seedling_condition'] == 'Good') $badge = 'bg-success';
                                                elseif ($latest['seedling_condition'] == 'At Risk') $badge = 'bg-warning text-dark';
                                                elseif ($latest['seedling_condition'] == 'Critical') $badge = 'bg-danger';
                                            ?>
                                            <span class="badge rounded-pill <?= $badge; ?>">
                                                <?= htmlspecialchars($latest['seedling_condition'] ?: 'N/A'); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-sm btn-outline-success" onclick="event.stopPropagation(); openFarmerHistory(this.closest('tr').dataset.farmer);">
                                                View History
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="12" class="text-center py-4 text-muted">No monitoring reports found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="table-responsive" id="generatedWrapper" style="display: none;">
                        <table id="generatedReportsTable" class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Uploaded</th>
                                    <th>Region / District</th>
                                    <th>Barangay / Municipality</th>
                                    <th>Partner</th>
                                    <th class="text-end">Seednuts Received</th>
                                    <th class="text-end">Seedlings Received</th>
                                    <th class="text-end">Dispatched</th>
                                    <th class="text-end">Good Produced</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($generated_reports)): ?>
                                    <?php foreach ($generated_reports as $g): ?>
                                        <tr>
                                                                    <td><?= date('M d, Y', strtotime($g['uploaded_at'])); ?></td>
                                                                    <td><?= htmlspecialchars($g['region_province_district']); ?></td>
                                                                    <td><?= htmlspecialchars($g['barangay_municipality']); ?></td>
                                                                    <td><?= htmlspecialchars($g['partner_entity_name'] . (empty($g['partner_representative']) ? '' : ' — ' . $g['partner_representative'])); ?></td>
                                                                    <td class="text-end"><?= number_format((int)($g['no_seednuts_received'] ?? 0)); ?></td>
                                                                    <td class="text-end"><?= number_format((int)($g['no_seedlings_received'] ?? 0)); ?></td>
                                                                    <td class="text-end"><?= number_format((int)($g['no_seedlings_dispatched'] ?? 0)); ?></td>
                                                                    <td class="text-end"><?= number_format((int)($g['no_good_seedlings_produced'] ?? 0)); ?></td>
                                            <td>
                                                <div class="d-flex gap-2">
                                                    <button class="btn btn-sm btn-outline-success" onclick="viewGeneratedReport(<?= (int)$g['tech_report_id']; ?>)">View</button>
                                                    <button class="btn btn-sm btn-outline-success" onclick="editGeneratedReport(<?= (int)$g['tech_report_id']; ?>)">Edit</button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php else: ?>
                                    <tr><td colspan="9" class="text-center py-4 text-muted">No generated reports found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<div class="modal fade" id="generateReportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable modal-fullscreen-md-down">
        <div class="modal-content generate-modal">
            <form id="generateReportForm" action="process_generate_report.php" method="POST">
                
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">Generate Technician Report</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                
                <div class="modal-body">
                    <input type="hidden" name="technician_id" value="<?= htmlspecialchars($current_tech_id); ?>">
                    <input type="hidden" name="action" id="reportFormAction" value="create">
                    <input type="hidden" name="report_id" id="reportFormId" value="">
                    <input type="hidden" name="region_province_district" id="rpt_region_province_district">

                    <?php
                    $assignedRows = [];
                    $amStmt = $pdo->prepare("SELECT DISTINCT province, municipality FROM technician_municipalities WHERE technician_id = ? ORDER BY province, municipality");
                    $amStmt->execute([$current_tech_id]);
                    while ($r = $amStmt->fetch(PDO::FETCH_ASSOC)) {
                        $assignedRows[] = $r;
                    }
                    $provinces = [];
                    $municipalitiesByProvince = [];
                    foreach ($assignedRows as $row) {
                        $p = $row['province'];
                        $m = $row['municipality'];
                        if (!in_array($p, $provinces)) $provinces[] = $p;
                        if (!isset($municipalitiesByProvince[$p])) $municipalitiesByProvince[$p] = [];
                        $municipalitiesByProvince[$p][] = $m;
                    }
                    ?>

                    <div class="card border-0 shadow-sm mb-3 border-start border-success" style="border-width: 4px !important;">
                        <div class="card-header bg-light border-0">
                            <h6 class="mb-0 fw-bold text-success">📍 Location</h6>
                        </div>
                        <div class="card-body">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Region</label>
                                    <input type="text" class="form-control bg-light" value="Region VI – Western Visayas" readonly>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Province</label>
                                    <select id="rpt_province" class="form-select">
                                        <option value="">-- Select Province --</option>
                                        <?php foreach ($provinces as $prov): ?>
                                            <option value="<?= htmlspecialchars($prov) ?>"><?= htmlspecialchars($prov) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">District</label>
                                    <input type="text" id="rpt_district" class="form-control bg-light" readonly placeholder="Auto-filled based on municipality">
                                </div>
                            </div>
                            <div class="row g-3 mt-1">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Municipality</label>
                                    <select id="rpt_municipality" class="form-select">
                                        <option value="">-- Select Province first --</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Barangay</label>
                                    <select id="rpt_barangay" name="barangay_municipality" class="form-select">
                                        <option value="">-- Select Municipality first --</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <script>
                    (function() {
                        const provData   = <?= json_encode($municipalitiesByProvince) ?>;
                        const provSel    = document.getElementById('rpt_province');
                        const distIn     = document.getElementById('rpt_district');
                        const muniSel    = document.getElementById('rpt_municipality');
                        const brgySel    = document.getElementById('rpt_barangay');
                        const rpdIn      = document.getElementById('rpt_region_province_district');

                        function buildRpd() {
                            const region = 'Region VI';
                            const prov   = provSel.value;
                            const dist   = distIn.value;
                            const muni   = muniSel.value;
                            let parts = [region];
                            if (prov) parts.push(prov);
                            if (dist) parts.push(dist);
                            rpdIn.value = parts.join(' / ');
                        }

                        function updateMunicipalities() {
                            const prov = provSel.value;
                            const munis = provData[prov] || [];
                            muniSel.innerHTML = '';
                            brgySel.innerHTML = '<option value="">-- Select Municipality first --</option>';
                            distIn.value = '';
                            if (munis.length === 0) {
                                muniSel.innerHTML = '<option value="">-- No municipalities assigned --</option>';
                            } else {
                                muniSel.innerHTML = '<option value="">-- Select Municipality --</option>';
                                munis.forEach(function(m) {
                                    const opt = document.createElement('option');
                                    opt.value = m;
                                    opt.textContent = m;
                                    muniSel.appendChild(opt);
                                });
                            }
                            buildRpd();
                        }

                        function fetchMunicipalityData() {
                            const muni = muniSel.value;
                            const prov = provSel.value;
                            if (!muni || !prov) {
                                brgySel.innerHTML = '<option value="">-- Select Municipality first --</option>';
                                distIn.value = '';
                                buildRpd();
                                return;
                            }
                            brgySel.innerHTML = '<option value="">Loading...</option>';
                            fetch('get_municipality_data.php?municipality=' + encodeURIComponent(muni) + '&province=' + encodeURIComponent(prov))
                                .then(r => r.json())
                                .then(data => {
                                    if (data.error) {
                                        brgySel.innerHTML = '<option value="">-- Error loading data --</option>';
                                        return;
                                    }
                                    // Populate barangays
                                    brgySel.innerHTML = '';
                                    if (data.barangays && data.barangays.length > 0) {
                                        brgySel.innerHTML = '<option value="">-- Select Barangay --</option>';
                                        data.barangays.forEach(function(b) {
                                            const opt = document.createElement('option');
                                            opt.value = b;
                                            opt.textContent = b;
                                            brgySel.appendChild(opt);
                                        });
                                    } else {
                                        brgySel.innerHTML = '<option value="">-- No barangays found --</option>';
                                    }
                                    // Set district
                                    distIn.value = data.district || '';
                                    buildRpd();
                                    // Populate seedling data
                                    document.getElementById('rpt_no_seedlings_received').value = data.no_seedlings_received || 0;
                                    document.getElementById('rpt_no_seednuts_received').value = data.no_seednuts_received || 0;
                                    document.getElementById('rpt_date_seedlings_received').value = data.date_seedlings_received || '';
                                    document.getElementById('rpt_date_seednuts_received').value = data.date_seedlings_received || '';
                                    document.getElementById('rpt_type_variety').value = data.type_variety || '';
                                    document.getElementById('rpt_no_seedlings_dispatched').value = data.no_seedlings_dispatched || 0;
                                    document.getElementById('rpt_no_seednuts_sown').value = data.no_seednuts_received || 0;
                                    document.getElementById('rpt_date_seednuts_sown').value = data.date_seedlings_received || '';
                                    document.getElementById('rpt_source_of_seednuts').value = prov ? 'PCA ' + prov : 'PCA';
                                })
                                .catch(() => {
                                    brgySel.innerHTML = '<option value="">-- Error loading data --</option>';
                                });
                        }

                        provSel.addEventListener('change', function() {
                            updateMunicipalities();
                        });
                        muniSel.addEventListener('change', function() {
                            fetchMunicipalityData();
                        });

                        if (provSel.value) {
                            updateMunicipalities();
                        }
                    })();
                    </script>
                    <div class="card border-0 shadow-sm mb-3 border-start border-success" style="border-width: 4px !important;">
                        <div class="card-header bg-light border-0">
                            <h6 class="mb-0 fw-bold text-success">🤝 Partner Details</h6>
                        </div>
                        <div class="card-body">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Partner Entity Name</label>
                                    <input name="partner_entity_name" class="form-control" placeholder="Organization name">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Partner Representative</label>
                                    <input name="partner_representative" class="form-control" placeholder="Representative's full name">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card border-0 shadow-sm mb-3 border-start border-success" style="border-width: 4px !important;">
                        <div class="card-header bg-light border-0">
                            <h6 class="mb-0 fw-bold text-success">🌾 Seednuts Delivery</h6>
                        </div>
                        <div class="card-body">
                            <div class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Target No. Seednuts</label>
                                    <input type="number" name="target_no_seednuts" class="form-control" min="0">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">No. Seednuts Received</label>
                                    <input type="number" name="no_seednuts_received" id="rpt_no_seednuts_received" class="form-control bg-light" min="0" readonly>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">No. Seedlings Received</label>
                                    <input type="number" name="no_seedlings_received" id="rpt_no_seedlings_received" class="form-control bg-light" min="0" readonly>
                                </div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Date Seednuts Received</label>
                                    <input type="text" name="date_seednuts_received" id="rpt_date_seednuts_received" class="form-control bg-light" readonly placeholder="Auto-calculated">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Source of Seednuts</label>
                                    <input name="source_of_seednuts" id="rpt_source_of_seednuts" class="form-control bg-light" readonly placeholder="Auto-filled">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Type / Variety</label>
                                    <input name="type_variety" id="rpt_type_variety" class="form-control bg-light" readonly placeholder="Auto-filled">
                                </div>
                            </div>
                            <div class="row g-3 mt-1">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Date Seedlings Received</label>
                                    <input type="text" name="date_seedlings_received" id="rpt_date_seedlings_received" class="form-control bg-light" readonly placeholder="Auto-calculated">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card border-0 shadow-sm mb-3 border-start border-success" style="border-width: 4px !important;">
                        <div class="card-header bg-light border-0">
                            <h6 class="mb-0 fw-bold text-success">🌱 Sowing & Germination</h6>
                        </div>
                        <div class="card-body">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">No. Seednuts Sown</label>
                                    <input type="number" name="no_seednuts_sown" id="rpt_no_seednuts_sown" class="form-control bg-light" min="0" readonly>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Date Seednuts Sown</label>
                                    <input type="text" name="date_seednuts_sown" id="rpt_date_seednuts_sown" class="form-control bg-light" readonly placeholder="Auto-calculated">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">No. Seedlings Germinated</label>
                                    <input type="number" name="no_seedlings_germinated" class="form-control" min="0" placeholder="Enter manually">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card border-0 shadow-sm mb-3 border-start border-success" style="border-width: 4px !important;">
                        <div class="card-header bg-light border-0">
                            <h6 class="mb-0 fw-bold text-success">📦 Production & Dispatch</h6>
                        </div>
                        <div class="card-body">
                            <div class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">No. Ungerminated Seednuts</label>
                                    <input type="number" name="no_ungerminated_seednuts" class="form-control" min="0" placeholder="Enter manually">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Culled Seednuts / Seedlings</label>
                                    <input type="number" name="culled_seednuts_seedlings" class="form-control" min="0" placeholder="Enter manually">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">No. Good Seedlings Produced</label>
                                    <input type="number" name="no_good_seedlings_produced" class="form-control" min="0" placeholder="Enter manually">
                                </div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Polybagged Good Seedlings</label>
                                    <input type="number" name="polybagged_good_seedlings" class="form-control" min="0" placeholder="Enter manually">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">No. Seedlings Dispatched</label>
                                    <input type="number" name="no_seedlings_dispatched" id="rpt_no_seedlings_dispatched" class="form-control bg-light" min="0" readonly>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card border-0 shadow-sm mb-3 border-start border-success" style="border-width: 4px !important;">
                        <div class="card-header bg-light border-0">
                            <h6 class="mb-0 fw-bold text-success">💬 Remarks</h6>
                        </div>
                        <div class="card-body">
                            <textarea name="remarks" class="form-control" rows="3" placeholder="Optional notes, observations, delivery issues..."></textarea>
                        </div>
                    </div>
                </div>
                
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" id="reportSubmitButton">Send Report</button>
                </div>

            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editMonitoringModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content border-0 shadow-lg">
            <form action="process_monitoring.php" method="POST" enctype="multipart/form-data" id="editMonitoringForm">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title fw-bold">Edit Monitoring Visit</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="record_id" id="editMonitoringRecordId" value="">
                    <input type="hidden" name="schedule_id" id="editMonitoringScheduleId" value="">
                    <input type="hidden" name="allocation_id" id="editMonitoringAllocationId" value="">
                    <input type="hidden" name="farmer_id" id="editMonitoringFarmerId" value="">
                    <input type="hidden" name="total_allocated" id="editMonitoringTotalAllocated" value="">
                        <input type="hidden" id="editMonitoringDeadOnEarlierVisits" value="0">
                    <input type="hidden" name="height_breakdown_data" id="editHeightBreakdownData">
                    <input type="hidden" name="height" id="editInputHeight" value="">

                    <div class="row g-3">
                        <div class="col-md-12">
                            <div class="card border-light bg-light mb-3">
                                <div class="card-body">
                                    <h6 class="text-muted mb-2">Beneficiary Information</h6>
                                    <p class="mb-1"><small class="text-muted">Beneficiary:</small> <span id="editMonitoringFarmerName" class="fw-bold text-dark"></span></p>
                                    <p class="mb-1"><small class="text-muted">Municipality:</small> <span id="editMonitoringMunicipality" class="fw-bold text-dark"></span></p>
                                    <p class="mb-0"><small class="text-muted">Allocated Total:</small> <span id="editMonitoringAllocatedTotal" class="fw-bold text-dark"></span></p>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold">Monitoring Date</label>
                            <input type="date" name="visit_date" id="editMonitoringVisitDate" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Coconut Seedling Batch</label>
                            <input type="text" id="editMonitoringBatchDisplay" class="form-control bg-light" readonly>
                            <input type="hidden" name="batch_id" id="editMonitoringBatchId" value="">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-bold">Died Seedlings</label>
                            <input type="number" name="dead" id="editMonitoringDied" class="form-control" required min="0" step="1" value="0">
                            <small class="text-muted">Deaths seen on this visit only.</small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Surviving Seedlings</label>
                            <input type="number" name="surviving" id="editMonitoringSurviving" class="form-control bg-light" readonly min="0">
                            <small class="text-muted">Allocated total minus all recorded deaths.</small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Survival Rate (%)</label>
                            <input type="text" id="editMonitoringDisplayRate" class="form-control bg-light" readonly>
                            <input type="hidden" name="survival_rate" id="editMonitoringHiddenRate">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Available for Height Groups</label>
                            <input type="text" id="editMonitoringAvailable" class="form-control bg-light" readonly value="0">
                            <small class="text-muted">The grouped seedlings cannot exceed this.</small>
                        </div>

                        <?php $dr_prefix = 'edr'; include __DIR__ . '/_death_reasons_field.php'; ?>

                        <div class="col-md-12">
                            <div class="border rounded p-3 bg-light">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <small class="text-muted fw-bold">Height Breakdown Groups</small>
                                    <button type="button" id="editAddHeightGroupBtn" class="btn btn-sm btn-outline-success">+ Add Group</button>
                                </div>
                                <div id="editHeightBreakdownContainer"></div>
                                <div class="mt-3 border-top pt-3 d-flex justify-content-between align-items-center">
                                    <span class="small text-muted">Weighted average height</span>
                                    <strong id="editAverageHeightDisplay" class="text-success">0.00 cm</strong>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <label class="form-label fw-bold">Field Notes</label>
                            <textarea name="notes" id="editMonitoringNotes" class="form-control" rows="2" placeholder="Observations, pests, soil moisture, irrigation..."></textarea>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold">Latitude</label>
                            <input type="text" name="lat" id="editMonitoringLat" class="form-control" placeholder="e.g., 10.7202">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Longitude</label>
                            <input type="text" name="lng" id="editMonitoringLng" class="form-control" placeholder="e.g., 122.5621">
                        </div>

                        <div class="col-md-12">
                            <div class="border rounded p-3" style="border-color:#198754 !important;background:#f6fbf8;">
                                <label class="form-label fw-bold text-success">Alive Seedlings Photos</label>
                                <input type="file" name="alive_seedling_images[]" id="editMonitoringImageInput" class="form-control" accept="image/*" multiple>
                                <small class="text-muted d-block mt-1">JPG, PNG, GIF, WebP | Max 10MB per image</small>
                            </div>
                        </div>

                        <div class="col-md-12 d-none" id="editDeadPhotoBox">
                            <div class="border rounded p-3" style="border-color:#dc3545 !important;background:#fdf6f6;">
                                <label class="form-label fw-bold text-danger">Dead Seedlings Photos</label>
                                <input type="file" name="dead_seedling_images[]" id="editDeadImageInput" class="form-control" accept="image/*" multiple disabled>
                                <small class="text-muted d-block mt-1">Shown when Died Seedlings is more than 0 | JPG, PNG, GIF, WebP | Max 10MB per image</small>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="successModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0">
            <div class="modal-body text-center py-5">
                <div class="success-modal-icon">✅</div>
                <h4 id="successModalTitle" class="text-success fw-bold mb-2">Success</h4>
                <p id="successModalMessage" class="text-muted mb-4">Action completed successfully.</p>
                <button type="button" class="btn btn-success" data-bs-dismiss="modal" onclick="location.reload();">Continue</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="reportDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold">📋 Monitoring Report</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="reportContent">
                    <div class="text-center py-5">
                        <div class="spinner-border text-success mb-3" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="text-muted">Loading report details...</p>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light border-top">
                <button type="button" class="btn btn-success" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade image-viewer-modal" id="imageViewerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content border-0">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title">📸 Photo Viewer <span id="viewerLabel" class="badge ms-2 bg-light text-dark">Monitoring Photo</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close photo viewer"></button>
            </div>
            <div class="modal-body" id="viewerBody" title="Click outside the photo to close">
                <button type="button" class="viewer-x-btn" data-bs-dismiss="modal" aria-label="Close photo viewer">&times;</button>
                <img id="viewerImage" src="" alt="Monitoring photo">
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="farmerHistoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold">👥 Beneficiary Monitoring History</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="farmerHistoryBody">
                <div class="text-center py-5">
                    <div class="spinner-border text-success mb-3" role="status">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <p class="text-muted">Loading beneficiary history...</p>
                </div>
            </div>
            <div class="modal-footer bg-light border-top">
                <button type="button" class="btn btn-success" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
/* Built-in modal handler (replaces the Bootstrap JS bundle).
   Keeps the same calls the page already makes, so nothing else had to change:
     new bootstrap.Modal(el).show() / .hide()    bootstrap.Modal.getInstance(el)
     data-bs-dismiss="modal"   data-bs-backdrop="static"   data-bs-keyboard="false"
     'show.bs.modal' / 'shown.bs.modal' / 'hide.bs.modal' / 'hidden.bs.modal' events
   The "bootstrap" name is only a label for this small object - no Bootstrap code is loaded. */
(function () {
    var instances = new WeakMap();
    var openStack = [];
    var FADE_MS = 300;
    var downTarget = null;

    function fire(el, name) {
        var ev = new CustomEvent(name, { bubbles: true, cancelable: true });
        el.dispatchEvent(ev);
        return ev.defaultPrevented;
    }

    function lockScroll() {
        var b = document.body;
        if (b.classList.contains('modal-open')) return;
        var sw = window.innerWidth - document.documentElement.clientWidth;
        b.dataset.pcaPad = b.style.paddingRight || '';
        b.dataset.pcaOverflow = b.style.overflow || '';
        if (sw > 0) b.style.paddingRight = ((parseFloat(getComputedStyle(b).paddingRight) || 0) + sw) + 'px';
        b.style.overflow = 'hidden';
        b.classList.add('modal-open');
    }

    function unlockScroll() {
        var b = document.body;
        if (!b.classList.contains('modal-open')) return;
        b.style.paddingRight = b.dataset.pcaPad || '';
        b.style.overflow = b.dataset.pcaOverflow || '';
        delete b.dataset.pcaPad;
        delete b.dataset.pcaOverflow;
        b.classList.remove('modal-open');
    }

    function Modal(el, options) {
        if (typeof el === 'string') el = document.querySelector(el);
        if (!el) throw new Error('Modal element not found');
        var existing = instances.get(el);
        if (existing) {
            if (options) existing._configure(options);
            return existing;
        }
        this._el = el;
        this._shown = false;
        this._backdropEl = null;
        this._pendingHide = null;
        this._configure(options);
        instances.set(el, this);
    }

    Modal.prototype._configure = function (options) {
        var d = this._el.dataset || {};
        var cfg = { backdrop: true, keyboard: true, focus: true };
        if (d.bsBackdrop === 'static') cfg.backdrop = 'static';
        else if (d.bsBackdrop === 'false') cfg.backdrop = false;
        if (d.bsKeyboard === 'false') cfg.keyboard = false;
        if (options) { for (var k in options) { cfg[k] = options[k]; } }
        this._cfg = cfg;
    };

    Modal.prototype.show = function () {
        var self = this, el = this._el;
        if (this._pendingHide) this._pendingHide();
        if (this._shown) return;
        if (fire(el, 'show.bs.modal')) return;
        this._shown = true;
        openStack.push(this);
        lockScroll();

        if (this._cfg.backdrop !== false) {
            var b = document.createElement('div');
            b.className = 'modal-backdrop' + (el.classList.contains('fade') ? ' fade' : '');
            document.body.appendChild(b);
            this._backdropEl = b;
            void b.offsetWidth;
            b.classList.add('show');
        }

        // Last in <body> = painted on top of its own backdrop and of any modal already open.
        document.body.appendChild(el);
        el.style.display = 'block';
        el.removeAttribute('aria-hidden');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('role', 'dialog');
        el.scrollTop = 0;
        var body = el.querySelector('.modal-body');
        if (body) body.scrollTop = 0;
        void el.offsetWidth;
        el.classList.add('show');

        var done = function () {
            if (!self._shown) return;
            if (self._cfg.focus) el.focus();
            fire(el, 'shown.bs.modal');
        };
        if (el.classList.contains('fade')) setTimeout(done, FADE_MS); else done();
    };

    Modal.prototype.hide = function () {
        var self = this, el = this._el;
        if (!this._shown) return;
        if (fire(el, 'hide.bs.modal')) return;
        this._shown = false;
        var i = openStack.indexOf(this);
        if (i > -1) openStack.splice(i, 1);

        el.classList.remove('show');
        var b = this._backdropEl;
        this._backdropEl = null;
        if (b) b.classList.remove('show');

        var timer;
        var finish = function () {
            clearTimeout(timer);
            if (self._pendingHide !== finish) return;
            self._pendingHide = null;
            el.style.display = 'none';
            el.setAttribute('aria-hidden', 'true');
            el.removeAttribute('aria-modal');
            el.removeAttribute('role');
            if (b && b.parentNode) b.parentNode.removeChild(b);
            if (!openStack.length) unlockScroll();
            fire(el, 'hidden.bs.modal');
        };
        this._pendingHide = finish;
        if (el.classList.contains('fade')) timer = setTimeout(finish, FADE_MS); else finish();
    };

    Modal.prototype.toggle = function () { return this._shown ? this.hide() : this.show(); };
    Modal.prototype.handleUpdate = function () {};
    Modal.prototype.dispose = function () { this.hide(); instances.delete(this._el); };
    Modal.prototype._bump = function () {
        var el = this._el;
        el.classList.add('modal-static');
        setTimeout(function () { el.classList.remove('modal-static'); }, FADE_MS);
    };

    Modal.getInstance = function (el) {
        if (typeof el === 'string') el = document.querySelector(el);
        return el ? (instances.get(el) || null) : null;
    };
    Modal.getOrCreateInstance = function (el, options) {
        return Modal.getInstance(el) || new Modal(el, options);
    };

    document.addEventListener('mousedown', function (e) { downTarget = e.target; });

    document.addEventListener('click', function (e) {
        var closer = e.target.closest ? e.target.closest('[data-bs-dismiss="modal"]') : null;
        if (closer) {
            var m = closer.closest('.modal');
            if (m) {
                if (closer.tagName === 'A' || closer.tagName === 'AREA') e.preventDefault();
                Modal.getOrCreateInstance(m).hide();
            }
            return;
        }
        var top = openStack[openStack.length - 1];
        if (top && e.target === top._el && downTarget === top._el) {
            if (top._cfg.backdrop === 'static') top._bump();
            else if (top._cfg.backdrop !== false) top.hide();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var top = openStack[openStack.length - 1];
        if (!top) return;
        if (top._cfg.keyboard) { e.preventDefault(); top.hide(); }
        else if (top._cfg.backdrop === 'static') top._bump();
    });

    window.bootstrap = window.bootstrap || {};
    window.bootstrap.Modal = Modal;
})();
</script>
<script>
/* ---------- Burger menu ---------- */
(function () {
    var MOBILE_MAX = 767.98;
    function els() {
        return {
            sidebar: document.getElementById('appSidebar'),
            overlay: document.getElementById('sidebarOverlay'),
            btn: document.getElementById('sidebarToggle'),
            icon: document.getElementById('sidebarToggleIcon')
        };
    }
    function setSidebar(open) {
        var e = els();
        if (!e.sidebar) return;
        e.sidebar.classList.toggle('open', open);
        if (e.overlay) e.overlay.classList.toggle('show', open);
        document.body.classList.toggle('sidebar-open', open);
        if (e.btn) {
            e.btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            e.btn.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
        }
        if (e.icon) {
            e.icon.classList.toggle('is-open', open);
        }
    }
    window.openSidebar  = function () { setSidebar(true); };
    window.closeSidebar = function () { setSidebar(false); };
    window.toggleSidebar = function () {
        var e = els();
        setSidebar(!(e.sidebar && e.sidebar.classList.contains('open')));
    };

    document.addEventListener('DOMContentLoaded', function () {
        var e = els();
        // close after tapping a nav link (covers same-page links / bfcache)
        if (e.sidebar) {
            e.sidebar.addEventListener('click', function (ev) {
                if (ev.target.closest('a')) setSidebar(false);
            });
        }
        // Escape closes
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') setSidebar(false);
        });
        // leaving mobile width resets state
        window.addEventListener('resize', function () {
            if (window.innerWidth > MOBILE_MAX) setSidebar(false);
        });
        // back/forward cache restore
        window.addEventListener('pageshow', function () { setSidebar(false); });
    });
})();
</script>
<script>
function bringModalToFront(modalId) {
    // Re-appending an element that is already in <body> moves it to the end of
    // the DOM, making it paint above the other open modals (same z-index).
    const el = document.getElementById(modalId);
    if (el) document.body.appendChild(el);
}

function viewReport(recordId) {
    bringModalToFront('reportDetailModal');
    setReportModalFullscreen(true);
    const modal = new bootstrap.Modal(document.getElementById('reportDetailModal'));
    modal.show();

    const modalTitleEl = document.querySelector('#reportDetailModal .modal-title');
    if (modalTitleEl) modalTitleEl.innerHTML = '📋 Monitoring Report';
    const modalFooter = document.querySelector('#reportDetailModal .modal-footer');
    if (modalFooter) modalFooter.innerHTML = '<button type="button" class="btn btn-outline-success" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-warning text-dark" onclick="editMonitoringReport(' + recordId + ')">Edit Monitoring Visit</button><button type="button" class="btn btn-success" onclick="printMonitoringVisit(' + recordId + ')"><i class="bi bi-printer"></i> Print</button>';

    fetch('get_report_details.php?record_id=' + recordId)
        .then(response => response.text())
        .then(html => {
            const content = document.getElementById('reportContent');
            content.innerHTML = html;
            removeSeedlingTypeFrom(content);
        })
        .catch(error => {
            document.getElementById('reportContent').innerHTML = '<div class="alert alert-danger">Error loading report details</div>';
        });
}

/* The shared report modal shows monitoring reports full screen; the generated
 * technician report keeps its normal dialog size. */
function setReportModalFullscreen(on) {
    const modalEl = document.getElementById('reportDetailModal');
    if (!modalEl) return;
    const dialog = modalEl.querySelector('.modal-dialog');
    modalEl.classList.toggle('report-fullscreen', !!on);
    if (!dialog) return;
    dialog.classList.toggle('modal-fullscreen', !!on);
    dialog.classList.toggle('modal-lg', !on);
    dialog.classList.toggle('modal-dialog-centered', !on);
    dialog.classList.toggle('modal-fullscreen-sm-down', !on);
}

/* Takes the Seedling Type entry out of server-rendered report markup. */
function removeSeedlingTypeFrom(root) {
    if (!root) return;
    const labelOnly = /^seedling\s*type\s*:?$/i;
    const labelWithValue = /^seedling\s*type\s*:/i;
    Array.from(root.querySelectorAll('*')).forEach(function (el) {
        if (!el.isConnected || el.children.length !== 0) return;
        const text = (el.textContent || '').trim();
        if (labelOnly.test(text)) {
            const parent = el.parentElement;
            if (parent && parent !== root && parent.children.length <= 3) {
                parent.remove();
            } else {
                const next = el.nextElementSibling;
                if (next) next.remove();
                el.remove();
            }
        } else if (labelWithValue.test(text)) {
            el.remove();
        }
    });
}

function deathReasonsText(record) {
    const dead = Math.max(0, parseInt(record.dead_seedlings || 0, 10) || 0);
    if (dead <= 0) return '';
    let parsed = null;
    try {
        parsed = (typeof record.death_reason === 'string' && record.death_reason)
            ? JSON.parse(record.death_reason) : record.death_reason;
    } catch (e) { parsed = null; }
    const causes = parsed && Array.isArray(parsed.causes) ? parsed.causes : [];
    const other = parsed && parsed.other ? String(parsed.other) : '';
    const groups = parsed && Array.isArray(parsed.groups) ? parsed.groups : [];
    if (!causes.length && !other) return 'Not specified';
    const quantities = {};
    groups.forEach(function (g) {
        const reason = String((g && g.reason) || '');
        if (reason) quantities[reason] = (quantities[reason] || 0) + Math.max(0, parseInt(g.quantity || 0, 10) || 0);
    });
    return causes.map(function (cause) {
        let label = (cause === 'Other' && other) ? 'Other: ' + other : String(cause);
        if (quantities[cause] > 0) label += ' (' + quantities[cause] + ')';
        return label;
    }).join(', ');
}

/* Reads one "Label: value" pair out of the report HTML the modal displays
 * (get_report_details.php), so the printout can use exactly what the screen
 * shows when the page's own record data does not carry that value. */
function readReportField(root, label) {
    if (!root) return '';
    const re = new RegExp('^' + label + '\\s*:?$', 'i');
    const empty = /^(not recorded|n\/a|none|-|—)$/i;
    const nodes = root.querySelectorAll('*');
    for (let i = 0; i < nodes.length; i++) {
        const el = nodes[i];
        if (el.children.length) continue;
        const labelText = (el.textContent || '').trim();
        if (!re.test(labelText)) continue;

        const sib = el.nextElementSibling;
        let found = sib ? (sib.textContent || '').trim() : '';
        if (!found && el.parentElement) {
            found = (el.parentElement.textContent || '').trim().replace(labelText, '').trim();
        }
        if (!found && el.parentElement && el.parentElement.nextElementSibling) {
            found = (el.parentElement.nextElementSibling.textContent || '').trim();
        }
        return empty.test(found) ? '' : found;
    }
    return '';
}

async function getDisplayedReportRoot(recordId) {
    const live = document.getElementById('reportContent');
    if (live && readReportField(live, 'Latitude') !== '') return live;
    try {
        const html = await (await fetch('get_report_details.php?record_id=' + encodeURIComponent(recordId))).text();
        const holder = document.createElement('div');
        holder.innerHTML = html;
        return holder;
    } catch (e) {
        return live;
    }
}

/* Prints the one monitoring visit that is open in the report modal, laid out
 * as a clean one-page form: header, key figures, grouped details, height
 * breakdown table and signature lines. */
async function printMonitoringVisit(recordId) {
    const record = (window.monitoringReports || []).find(r => parseInt(r.record_id, 10) === parseInt(recordId, 10));
    if (!record) {
        alert('Monitoring report not found.');
        return;
    }

    /* Opened right away, inside the click, so the browser does not block it
     * while the displayed report is read below. */
    const w = window.open('', '_blank');
    if (!w) {
        alert('Please allow pop-ups to print the report.');
        return;
    }
    const shownRoot = await getDisplayedReportRoot(recordId);
    const shown = label => readReportField(shownRoot, label);

    const esc = escapeModalHtml;
    const blank = '<span class="na">&mdash;</span>';
    const val = v => (v === null || v === undefined || v === '') ? blank : esc(v);
    const withUnit = (v, unit) => (v === null || v === undefined || v === '') ? blank : esc(v) + ' ' + unit;
    const dateOnly = v => (!v || v === '0000-00-00') ? blank : modalDate(v);
    const condClass = c => c === 'Critical' ? 'bad' : (c === 'At Risk' ? 'warn' : (c === 'Good' ? 'good' : ''));
    const condBadge = c => c ? '<span class="pill ' + condClass(c) + '">' + esc(c) + '</span>' : blank;

    const visitNumber = parseInt(record.visit_number || 0, 10);
    const visitTotal = parseInt(record.visit_count || 0, 10);
    const visitLabel = visitNumber > 0 ? 'Visit ' + visitNumber + (visitTotal > 0 ? ' of ' + visitTotal : '') : '';
    const clean = v => (v === null || v === undefined) ? '' : String(v).trim();
    const barangay = clean(record.barangay) || shown('Barangay');
    const municipality = clean(record.municipality) || shown('Municipality');
    const province = clean(record.province) || shown('Province');
    /* Full address, skipping parts that are empty or repeat the previous one. */
    const addressParts = [];
    [barangay, municipality, province].forEach(function (part) {
        if (part && !addressParts.some(x => x.toLowerCase() === part.toLowerCase())) addressParts.push(part);
    });
    const fullAddress = addressParts.join(', ') || shown('Farm Location');

    /* GPS reading: only a real coordinate pair inside the valid range is shown
     * as a position; anything else is flagged instead of printed as fact. */
    const latRaw = clean(record.latitude) || shown('Latitude');
    const lngRaw = clean(record.longitude) || shown('Longitude');
    const latNum = latRaw === '' ? NaN : Number(latRaw);
    const lngNum = lngRaw === '' ? NaN : Number(lngRaw);
    const coordsValid = Number.isFinite(latNum) && Number.isFinite(lngNum)
        && Math.abs(latNum) <= 90 && Math.abs(lngNum) <= 180
        && !(latNum === 0 && lngNum === 0);
    const coordCell = (raw, num, valid) => {
        if (raw === '') return blank + ' <span class="na">not recorded</span>';
        if (valid) return esc(num.toFixed(6));
        return esc(raw) + ' <span class="na">(unverified)</span>';
    };
    const itemType = record.item_type === 'seednut' ? 'Seednut' : 'Seedling';
    const monitored = (record.monitored_quantity !== null && record.monitored_quantity !== undefined)
        ? record.monitored_quantity : record.total_seedlings;
    const causes = deathReasonsText(record);

    let breakdown = [];
    try {
        breakdown = Array.isArray(record.height_breakdown)
            ? record.height_breakdown
            : (typeof record.height_breakdown === 'string' && record.height_breakdown ? JSON.parse(record.height_breakdown) : []);
    } catch (e) { breakdown = []; }
    if (!Array.isArray(breakdown)) breakdown = [];

    /* Label/value pairs laid out two per row. */
    const grid = pairs => {
        const items = pairs.filter(Boolean);
        let rows = '';
        for (let i = 0; i < items.length; i += 2) {
            const a = items[i], b = items[i + 1];
            rows += '<tr><th>' + esc(a[0]) + '</th><td' + (b ? '' : ' colspan="3"') + '>' + a[1] + '</td>'
                + (b ? '<th>' + esc(b[0]) + '</th><td>' + b[1] + '</td>' : '') + '</tr>';
        }
        return '<table class="kv"><tbody>' + rows + '</tbody></table>';
    };
    const section = (title, inner) => '<div class="sec"><h3>' + title + '</h3>' + inner + '</div>';

    const stats = [
        ['Monitored', val(monitored)],
        ['Alive Seedlings', val(record.surviving_seedlings)],
        ['Died Seedlings', val(record.dead_seedlings)],
        ['Survival Rate', val(record.survival_rate)],
        ['Condition', condBadge(record.seedling_condition)]
    ].map(s => '<div class="stat"><div class="stat-v">' + s[1] + '</div><div class="stat-l">' + s[0] + '</div></div>').join('');

    let body = '<div class="stats">' + stats + '</div>';

    body += section('Visit Information', grid([
        ['Visit', visitLabel ? esc(visitLabel) : blank],
        ['Monitoring Date', dateOnly(record.visit_date)],
        ['Submitted', dateOnly(record.uploaded_at) === blank ? blank : modalDate(record.uploaded_at, true)],
        ['Scheduled Date', dateOnly(record.scheduled_date)],
        ['Schedule', val(record.task_description)],
        ['Technician', val(record.technician_name)]
    ]));

    body += section('Beneficiary &amp; Batch', grid([
        ['Beneficiary', val(record.farmer_name)],
        ['Batch', val(record.batch_label)],
        ['Item Type', esc(itemType)],
        ['Variety', val(record.variety)],
        ['Qty. Allocated', val(record.quantity_given)],
        ['Qty. Monitored', val(monitored)]
    ]));

    body += section('Location', grid([
        ['Farm Address', fullAddress ? esc(fullAddress) : blank],
        ['Province', val(province)],
        ['Municipality', val(municipality)],
        ['Barangay', val(barangay)],
        ['Latitude', coordCell(latRaw, latNum, coordsValid)],
        ['Longitude', coordCell(lngRaw, lngNum, coordsValid)],
        coordsValid ? ['GPS Position', esc(latNum.toFixed(6) + ', ' + lngNum.toFixed(6))] : null
    ]));

    body += section('Monitoring Results', grid([
        ['Alive Seedlings', val(record.surviving_seedlings)],
        ['Died Seedlings', val(record.dead_seedlings)],
        ['Total Died (All Visits)', val((parseInt(record.dead_on_earlier_visits || 0, 10) || 0) + (parseInt(record.dead_seedlings || 0, 10) || 0))],
        ['Critical', val(record.critical_seedlings)],
        ['At Risk', val(record.at_risk_seedlings)],
        ['Avg. Height', withUnit(record.height, 'cm')],
        ['Leaf Count', withUnit(record.leaf_count, 'leaves')],
        ['Leaf Color', val(record.leaf_color)],
        ['Pests Present', val(record.pests)],
        causes ? ['Cause(s) of Death', esc(causes)] : null
    ]));

    if (breakdown.length) {
        const rows = breakdown.map(function (group, index) {
            const name = group.group_name || group.label || 'Group ' + (index + 1);
            const condition = group.condition || monitoringGroupCondition(group);
            return '<tr><td>' + esc(name) + '</td><td class="c">' + val(group.quantity) + '</td><td class="c">' + val(group.height)
                + '</td><td class="c">' + val(group.leaf_count) + '</td><td>' + val(group.leaf_color) + '</td><td class="c">' + val(group.pests)
                + '</td><td>' + condBadge(condition) + '</td></tr>';
        }).join('');
        body += section('Height Breakdown', '<table class="grid"><thead><tr><th>Group</th><th class="c">Qty.</th><th class="c">Height (cm)</th>'
            + '<th class="c">Leaves</th><th>Leaf Color</th><th class="c">Pests</th><th>Condition</th></tr></thead><tbody>' + rows + '</tbody></table>');
    }

    body += section('Observations', '<div class="notes">' + (record.field_notes ? esc(record.field_notes) : blank) + '</div>');

    body += '<div class="sign"><div><div class="line"></div>Prepared by: ' + (record.technician_name ? esc(record.technician_name) : 'Technician') + '<br><small>Technician</small></div>';

    const navLogo = document.querySelector('img.brand-logo');
    const logoUrl = (navLogo && navLogo.src) ? navLogo.src : new URL('../logopca.png', window.location.href).href;
    const title = 'Monitoring Report' + (visitLabel ? ' — ' + visitLabel : '');
    const printedOn = new Date().toLocaleString('en-US', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });

    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${esc(title)}</title>
        <style>
            @page { size: A4 portrait; margin: 12mm; }
            * { box-sizing: border-box; }
            body { font-family: Arial, Helvetica, sans-serif; color: #1b1b1b; font-size: 11.5px; line-height: 1.4; margin: 0; padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .head { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; border-bottom: 3px solid #198754; padding-bottom: 8px; margin-bottom: 12px; }
            .brand { display: flex; align-items: center; gap: 12px; }
            .logo { height: 58px; width: auto; display: block; }
            .org { font-size: 10px; letter-spacing: .08em; text-transform: uppercase; color: #555; }
            h1 { margin: 2px 0 0; font-size: 20px; color: #146c43; }
            .visit-tag { background: #198754; color: #fff; font-weight: 700; padding: 5px 12px; border-radius: 4px; font-size: 13px; white-space: nowrap; }
            .meta { color: #666; font-size: 10px; margin: -6px 0 12px; }
            .stats { display: grid; grid-template-columns: repeat(5, 1fr); gap: 8px; margin-bottom: 12px; }
            .stat { border: 1px solid #cfd8d3; background: #f4faf6; border-radius: 4px; padding: 8px 6px; text-align: center; }
            .stat-v { font-size: 17px; font-weight: 700; color: #146c43; }
            .stat-l { font-size: 9.5px; text-transform: uppercase; letter-spacing: .05em; color: #666; margin-top: 2px; }
            .sec { margin-bottom: 11px; page-break-inside: avoid; }
            h3 { margin: 0 0 4px; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #146c43; border-bottom: 1px solid #b7d4c3; padding-bottom: 3px; }
            table { width: 100%; border-collapse: collapse; }
            .kv th, .kv td { border: 1px solid #d5d9d7; padding: 4px 7px; text-align: left; vertical-align: top; }
            .kv th { width: 19%; background: #f6f7f7; font-weight: 600; color: #444; }
            .kv td { width: 31%; }
            .grid th, .grid td { border: 1px solid #d5d9d7; padding: 4px 7px; text-align: left; }
            .grid thead th { background: #d8f3dc; font-size: 10.5px; }
            .grid tbody tr:nth-child(even) td { background: #fafafa; }
            .c { text-align: center !important; }
            .notes { border: 1px solid #d5d9d7; padding: 7px 9px; min-height: 36px; white-space: pre-wrap; overflow-wrap: anywhere; }
            .pill { display: inline-block; padding: 1px 8px; border-radius: 10px; font-weight: 700; font-size: 10px; border: 1px solid #999; }
            .pill.good { background: #d1e7dd; border-color: #198754; color: #0f5132; }
            .pill.warn { background: #fff3cd; border-color: #d39e00; color: #664d03; }
            .pill.bad { background: #f8d7da; border-color: #dc3545; color: #842029; }
            .na { color: #999; }
            .sign { display: flex; gap: 40px; margin-top: 34px; page-break-inside: avoid; }
            .sign > div { flex: 1; text-align: center; font-size: 11px; }
            .sign .line { border-bottom: 1px solid #333; height: 26px; margin-bottom: 4px; }
            .sign small { color: #777; }
            @media (max-width: 600px) { .stats { grid-template-columns: repeat(2, 1fr); } .head { flex-direction: column; align-items: flex-start; } }
        </style></head><body>
        <div class="head">
            <div class="brand">
                <img class="logo" src="${esc(logoUrl)}" alt="PCA Logo">
                <div><div class="org">Philippine Coconut Authority</div><h1>Monitoring Visit Report</h1></div>
            </div>
            ${visitLabel ? '<div class="visit-tag">' + esc(visitLabel) + '</div>' : ''}
        </div>
        <div class="meta">Printed: ${esc(printedOn)}</div>
        ${body}
        </body></html>`);
    w.document.close();

    /* Print only once the logo has loaded, so it is never missing from the page. */
    let printed = false;
    const doPrint = () => { if (printed) return; printed = true; w.focus(); w.print(); };
    const logo = w.document.querySelector('.logo');
    if (logo && !logo.complete) {
        logo.onload = doPrint;
        logo.onerror = doPrint;
        setTimeout(doPrint, 2500);
    } else {
        setTimeout(doPrint, 300);
    }
}

function escapeModalHtml(value) {
    return String(value ?? 'N/A').replace(/[&<>"']/g, c => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[c]));
}

function modalValue(value, fallback) {
    return (value === null || value === undefined || value === '')
        ? (fallback !== undefined ? fallback : 'Not recorded')
        : escapeModalHtml(value);
}

function modalDate(value, includeTime) {
    if (!value || value === '0000-00-00') return 'Not recorded';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return escapeModalHtml(String(value));
    const opts = includeTime
        ? { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }
        : { year: 'numeric', month: 'short', day: 'numeric' };
    return escapeModalHtml(date.toLocaleString('en-US', opts));
}

function modalItem(label, value) {
    return `<div class="record-detail-item">
        <div class="record-detail-label">${escapeModalHtml(label)}</div>
        <div class="record-detail-value">${value}</div>
    </div>`;
}

/**
 * Per-group seedling condition, derived from the height, leaf count, leaf colour
 * and pest reading of one visit. This mirrors the scoring used when the visit is
 * saved, so a group shows the condition implied by the very figures printed next
 * to it. A group with no seedlings is reported as N/A rather than scored.
 */
function monitoringGroupCondition(group) {
    const quantity = Math.max(0, parseInt((group && group.quantity) || '0', 10) || 0);
    if (quantity <= 0) return 'N/A';

    /* A blank is a measurement that was not taken and scores nothing, matching
     * monitoringGroupCondition() on the server. */
    const rawHeight = group && group.height;
    const height = (rawHeight === null || rawHeight === undefined || rawHeight === '') ? NaN : parseFloat(rawHeight);
    const rawLeaves = group && group.leaf_count;
    const leaves = (rawLeaves === null || rawLeaves === undefined || rawLeaves === '') ? NaN : parseInt(rawLeaves, 10);
    const color = (group && group.leaf_color) || '';
    const pests = (group && group.pests) || '';

    let score = 0;
    if (!Number.isNaN(height)) score += height >= 40 ? 2 : (height >= 30 ? 1 : -2);
    if (!Number.isNaN(leaves)) score += leaves >= 5 ? 2 : (leaves >= 3 ? 1 : -1);
    if (color === 'Green') score += 1;
    else if (color === 'Yellow') score -= 1;
    else if (color === 'Brown') score -= 2;
    if (pests === 'Yes') score -= 2;
    else if (pests === 'No') score += 1;

    if (score >= 4) return 'Good';
    if (score <= -1) return 'Critical';
    return 'At Risk';
}

/* Badges for the causes of death on a visit with dead seedlings, each showing
 * how many seedlings died from that cause. Records saved before the breakdown
 * existed have no quantities, so their causes are listed without a count. */
function deathReasonsHtml(record) {
    const dead = Math.max(0, parseInt(record.dead_seedlings || 0, 10) || 0);
    if (dead <= 0) return '';

    let causes = [];
    let other = '';
    let groups = [];
    try {
        const parsed = (typeof record.death_reason === 'string' && record.death_reason)
            ? JSON.parse(record.death_reason)
            : record.death_reason;
        if (parsed && Array.isArray(parsed.causes)) causes = parsed.causes;
        if (parsed && parsed.other) other = String(parsed.other);
        if (parsed && Array.isArray(parsed.groups)) groups = parsed.groups;
    } catch (e) { /* left as defaults */ }

    if (causes.length === 0 && other === '') {
        return modalItem('Probable Cause(s) of Death', modalValue('Not specified'));
    }

    const quantities = {};
    groups.forEach(function (group) {
        const reason = String(group?.reason || '');
        if (reason === '') return;
        const quantity = Math.max(0, parseInt(group.quantity || 0, 10) || 0);
        quantities[reason] = (quantities[reason] || 0) + quantity;
    });

    const badges = causes.map(function (cause) {
        let label = escapeModalHtml(cause);
        if (cause === 'Other' && other) {
            label = 'Other: <span class="fw-bold">' + escapeModalHtml(other) + '</span>';
        }
        const quantity = quantities[cause] || 0;
        if (quantity > 0) {
            label += ' <span class="fw-bold">&middot; ' + quantity + '</span>';
        }
        return '<span class="badge rounded-pill text-bg-danger-subtle border px-2 py-1">' + label + '</span>';
    }).join(' ');
    return modalItem('Probable Cause(s) of Death', badges);
}

function buildRecordDetailHtml(record) {
    let html = '';

    const conditionClass = record.seedling_condition === 'Critical'
        ? 'status-critical'
        : record.seedling_condition === 'At Risk' ? 'status-risk' : 'status-good';
    const itemType = record.item_type === 'seednut' ? 'Seednut' : 'Seedling';
    const photos = Array.isArray(record.photo_urls) ? record.photo_urls : [];
    const photoPaths = Array.isArray(record.photo_paths) ? record.photo_paths : [];

    /* Which visit this is, counted within its own batch. Shown as a badge on the
     * modal title as well, because the title is what stays visible while
     * scrolling a long report. */
    const visitNumber = parseInt(record.visit_number || 0, 10);
    const visitTotal = parseInt(record.visit_count || 0, 10);
    const visitLabel = visitNumber > 0
        ? `Visit ${visitNumber}${visitTotal > 0 ? ` of ${visitTotal}` : ''}`
        : null;

    html += `<div class="record-modal-section">
        <h4 class="record-modal-section-title">📄 Report Information</h4>
        <div class="record-detail-grid">
            ${visitLabel ? modalItem('Visit', escapeModalHtml(visitLabel)) : ''}
            ${modalItem('Report ID', modalValue(record.record_id))}
            ${modalItem('Monitoring Date', modalDate(record.visit_date))}
            ${modalItem('Submitted', modalDate(record.uploaded_at, true))}
            ${modalItem('Technician', modalValue(record.technician_name, 'Unassigned'))}
            ${modalItem('Schedule', modalValue(record.task_description, 'Not linked'))}
            ${modalItem('Scheduled Date', modalDate(record.scheduled_date))}
        </div>
    </div>`;
    html += `<div class="record-modal-section">
        <h4 class="record-modal-section-title">🌱 Beneficiary and Seedling Information</h4>
        <div class="record-detail-grid">
            ${modalItem('Beneficiary', modalValue(record.farmer_name))}
            ${modalItem('Farm Location', modalValue([record.barangay, record.municipality, record.province].filter(Boolean).join(', ')))}
            ${modalItem('Variety', modalValue(record.variety))}
            ${modalItem('Item Type', modalValue(itemType))}
            ${modalItem('Quantity Allocated', modalValue(record.quantity_given))}
            ${modalItem('Quantity Monitored', modalValue(record.monitored_quantity !== null && record.monitored_quantity !== undefined ? record.monitored_quantity : record.total_seedlings))}
            ${modalItem('Batch', modalValue(record.batch_label, 'Not linked'))}
        </div>
    </div>`;
    html += `<div class="record-modal-section">
        <h4 class="record-modal-section-title">💚 Monitoring Details</h4>
        <div class="record-detail-grid">
            ${modalItem('Alive Seedlings', modalValue(record.surviving_seedlings, '0'))}
            ${modalItem('Died Seedlings', modalValue(record.dead_seedlings, '0'))}
            ${deathReasonsHtml(record)}
            ${modalItem('Critical Seedlings', modalValue(record.critical_seedlings, '0'))}
            ${modalItem('At-Risk Seedlings', modalValue(record.at_risk_seedlings, '0'))}
            ${modalItem('Survival Rate', modalValue(record.survival_rate, '0%'))}
            ${modalItem('Condition', `<span class="status ${conditionClass}">${modalValue(record.seedling_condition)}</span>`)}
            ${modalItem('Average Height', record.height === null || record.height === '' ? 'Not recorded' : `${escapeModalHtml(record.height)} cm`)}
            ${modalItem('Leaf Count', record.leaf_count === null || record.leaf_count === '' ? 'Not recorded' : `${escapeModalHtml(record.leaf_count)} leaves`)}
            ${modalItem('Leaf Color', modalValue(record.leaf_color))}
            ${modalItem('Pests Present', modalValue(record.pests))}
        </div>
    </div>`;
    html += `<div class="record-modal-section">
        <h4 class="record-modal-section-title">📍 Recorded Location</h4>
        <div class="record-detail-grid">
            ${modalItem('Latitude', modalValue(record.latitude))}
            ${modalItem('Longitude', modalValue(record.longitude))}
        </div>
    </div>`;
    html += `<div class="record-modal-section">
        <h4 class="record-modal-section-title">📝 Observations</h4>
        <p class="record-modal-notes">${modalValue(record.field_notes, 'N/A')}</p>
    </div>`;

    const breakdown = Array.isArray(record.height_breakdown)
        ? record.height_breakdown
        : (typeof record.height_breakdown === 'string' ? (() => { try { return JSON.parse(record.height_breakdown); } catch (e) { return []; } })() : []);

    if (breakdown.length) {
        /* Each height group keeps its own condition, computed and stored with the
         * visit. Older records predate that field, so the condition is derived
         * from the group's own measurements as a fallback. */
        html += `<div class="record-modal-section">
            <h4 class="record-modal-section-title">📏 Height Breakdown</h4>
            <div class="record-detail-grid">${breakdown.map((group, index) => {
                const groupName = group.group_name || group.label || `Group ${index + 1}`;
                const condition = group.condition || monitoringGroupCondition(group);
                const conditionClass = condition === 'Critical'
                    ? 'status-critical'
                    : condition === 'At Risk' ? 'status-risk' : 'status-good';
                const summary = `${modalValue(group.quantity, 'N/A')} seedlings, ${modalValue(group.height, 'N/A')} cm, ${modalValue(group.leaf_count, 'N/A')} leaves, ${modalValue(group.leaf_color)}; pests: ${modalValue(group.pests)}`;
                return modalItem(groupName, `${summary}<br><span class="status ${conditionClass}">${escapeModalHtml(condition)}</span>`);
            }).join('')}</div>
        </div>`;
    }

    /* Photos are shown by the seedling condition they were uploaded under.
     * Photos saved before the alive/dead split have no condition and stay under
     * "Submitted Photos". Records without grouped data fall back to one list. */
    const photoGroups = record.photo_groups && typeof record.photo_groups === 'object' ? record.photo_groups : null;
    const photoSection = (title, items, label) => items.length ? `<div class="record-modal-section">
            <h4 class="record-modal-section-title">${title} (${items.length})</h4>
            <div class="record-modal-photo-grid">${items.map(item =>
                `<img src="${escapeModalHtml(item.url)}" data-photo-src="${escapeModalHtml(item.url)}" data-photo-path="${escapeModalHtml(item.path || '')}" data-photo-label="${escapeModalHtml(label || 'Submitted Photo')}" title="${escapeModalHtml(label || 'Submitted Photo')}" alt="${escapeModalHtml(label || 'Submitted Photo')}">`
            ).join('')}</div>
        </div>` : '';
    if (photoGroups) {
        html += photoSection('🌱 Alive Seedlings Photos', photoGroups.alive || [], 'Alive Seedling');
        html += photoSection('🥀 Dead Seedlings Photos', photoGroups.dead || [], 'Dead Seedling');
        html += photoSection('📸 Submitted Photos', photoGroups.other || [], 'Submitted Photo');
    } else {
        html += photoSection('📸 Submitted Photos', photos.map((url, idx) => ({ url, path: photoPaths[idx] || '' })));
    }

    return html;
}

function bindHistoryPhotos(root) {
    if (!root) return;
    root.querySelectorAll('.record-modal-photo-grid img').forEach(photo => {
        photo.addEventListener('click', () => {
            const path = photo.dataset.photoPath;
            if (path) openImage(path, photo.dataset.photoLabel);
        });
    });
}

let techFarmerHistoryMeta = null;
let techFarmerHistoryRecords = [];

/**
 * Splits a farmer's records into one list per batch, preserving the order the
 * records already arrived in (oldest visit first, as the server sorts them).
 * A record with no batch id lands in its own "not yet assigned" group rather
 * than being merged into a real batch's sequence.
 */
function techFarmerBatchGroups(records) {
    const order = [];
    const groups = new Map();

    (records || []).forEach((record) => {
        const rawBatch = record.batch_id;
        const batchId = (rawBatch === null || rawBatch === undefined || rawBatch === '') ? 0 : parseInt(rawBatch, 10) || 0;
        if (!groups.has(batchId)) {
            const group = { batchId, label: record.batch_label || '', records: [] };
            groups.set(batchId, group);
            order.push(group);
        }
        groups.get(batchId).records.push(record);
    });

    return order;
}

function openFarmerHistory(farmerJson) {
    if (!farmerJson) return;

    let farmer;
    try {
        farmer = JSON.parse(farmerJson);
    } catch (err) {
        console.error('Failed to parse farmer data:', err);
        return;
    }

    techFarmerHistoryMeta = farmer;
    techFarmerHistoryRecords = Array.isArray(farmer.records) ? farmer.records : [];
    renderTechFarmerVisitList();

    bringModalToFront('farmerHistoryModal');
    new bootstrap.Modal(document.getElementById('farmerHistoryModal')).show();
}

function renderTechFarmerVisitList() {
    const farmer = techFarmerHistoryMeta;
    const records = techFarmerHistoryRecords;
    const body = document.getElementById('farmerHistoryBody');
    if (!farmer || !body) return;

    const location = [farmer.barangay, farmer.municipality, farmer.province].filter(Boolean).join(', ');
    const firstDate = records.length ? records[0].visit_date : null;
    const lastDate = records.length ? records[records.length - 1].visit_date : null;
    const batchGroups = techFarmerBatchGroups(records);

    let html = `<div class="record-modal-section">
        <h4 class="record-modal-section-title">🧑‍🌾 Beneficiary Information</h4>
        <div class="farmer-modal-meta">
            ${modalItem('Beneficiary', modalValue(farmer.farmer_name))}
            ${modalItem('Farm Location', modalValue(location))}
            ${modalItem('Barangay', modalValue(farmer.barangay))}
            ${modalItem('Municipality', modalValue(farmer.municipality))}
            ${modalItem('Batches Monitored', modalValue(batchGroups.length, '0'))}
            ${modalItem('Total Visits', modalValue(farmer.visit_count, '0'))}
            ${modalItem('First Monitoring', modalDate(firstDate))}
            ${modalItem('Latest Monitoring', modalDate(lastDate))}
        </div>
    </div>`;

    if (!records.length) {
        html += `<div class="history-empty"><p>No monitoring reports recorded for this beneficiary.</p></div>`;
    } else {
        /* Grouped by batch, because "Visit 3" only means something for a given
         * batch: the third monitoring of one batch and the third of another are
         * both "Visit 3". Each batch is listed from its own first visit on. */
        batchGroups.forEach((batch) => {
            const label = batch.label || (batch.batchId ? `Batch #${batch.batchId}` : 'No batch assigned');
            html += `<div class="record-modal-section">
                <h4 class="record-modal-section-title">🌴 ${escapeModalHtml(label)} — ${batch.records.length} visit${batch.records.length > 1 ? 's' : ''}</h4>
                <div class="history-visit-list">`;

            batch.records.forEach((record) => {
                const visitDate = record.visit_date || null;
                const condition = record.seedling_condition || 'N/A';
                const conditionClass = condition === 'Critical'
                    ? 'status-critical'
                    : condition === 'At Risk' ? 'status-risk' : 'status-good';
                /* The visit number is scoped to this batch, which is why the
                 * batch heading above carries the total. */
                const visitNumber = parseInt(record.visit_number || 0, 10);
                const visitTotal = parseInt(record.visit_count || 0, 10);
                const visitLabel = visitNumber > 0
                    ? `Visit ${visitNumber}${visitTotal > 0 ? ` of ${visitTotal}` : ''}`
                    : '';

                html += `<button type="button" class="history-visit-list-row" onclick="viewReport(${record.record_id})">
                    ${visitLabel ? `<span class="visit-badge">${escapeModalHtml(visitLabel)}</span>` : ''}
                    <span class="history-visit-date">${modalDate(visitDate)}${record.uploaded_at ? `<br><small class="text-muted">Submitted ${modalDate(record.uploaded_at, true)}</small>` : ''}</span>
                    <span class="history-visit-alive" title="Alive seedlings"><span class="alive-label">Alive</span><span class="alive-count">${record.surviving_seedlings !== null && record.surviving_seedlings !== undefined && record.surviving_seedlings !== '' ? escapeModalHtml(record.surviving_seedlings) : 'N/A'}</span></span>
                    <span class="history-visit-died" title="Died seedlings"><span class="died-label">Died</span><span class="died-count">${record.dead_seedlings !== null && record.dead_seedlings !== undefined && record.dead_seedlings !== '' ? escapeModalHtml(record.dead_seedlings) : 'N/A'}</span></span>
                    <span class="status ${conditionClass}">${escapeModalHtml(condition)}</span>
                    <span class="history-visit-arrow">&rsaquo;</span>
                </button>`;
            });

            html += `</div></div>`;
        });
    }

    body.innerHTML = html;
    bindHistoryPhotos(body);
}

function closeFarmerHistory() {
    const modal = bootstrap.Modal.getInstance(document.getElementById('farmerHistoryModal'));
    if (modal) modal.hide();
}

function resetGenerateReportForm() {
    const form = document.getElementById('generateReportForm');
    if (!form) return;
    form.reset();
    const actionInput = document.getElementById('reportFormAction');
    const idInput = document.getElementById('reportFormId');
    if (actionInput) actionInput.value = 'create';
    if (idInput) idInput.value = '';

    const modalTitleEl = document.querySelector('#generateReportModal .modal-title');
    if (modalTitleEl) modalTitleEl.innerText = 'Generate Technician Report';

    const submitBtn = document.getElementById('reportSubmitButton');
    if (submitBtn) submitBtn.innerText = 'Send Report';
}

function openGenerateReportModal(report = null) {
    const form = document.getElementById('generateReportForm');
    if (!form) return;

    resetGenerateReportForm();

    const provSel  = document.getElementById('rpt_province');
    const distIn   = document.getElementById('rpt_district');
    const muniSel  = document.getElementById('rpt_municipality');
    const brgySel  = document.getElementById('rpt_barangay');
    const rpdIn    = document.getElementById('rpt_region_province_district');

    if (report) {
        const actionInput = document.getElementById('reportFormAction');
        const idInput = document.getElementById('reportFormId');
        if (actionInput) actionInput.value = 'update';
        if (idInput) idInput.value = report.tech_report_id || '';

        const modalTitleEl = document.querySelector('#generateReportModal .modal-title');
        if (modalTitleEl) modalTitleEl.innerText = 'Edit Technician Report';

        const submitBtn = document.getElementById('reportSubmitButton');
        if (submitBtn) submitBtn.innerText = 'Save Changes';

        const fields = [
            'partner_entity_name', 'partner_representative',
            'target_no_seednuts', 'no_seednuts_received', 'no_seedlings_received', 'date_seednuts_received', 'source_of_seednuts', 'type_variety',
            'no_seednuts_sown', 'date_seednuts_sown', 'no_seedlings_germinated', 'no_ungerminated_seednuts', 'culled_seednuts_seedlings',
            'no_good_seedlings_produced', 'polybagged_good_seedlings', 'no_seedlings_dispatched', 'remarks'
        ];

        fields.forEach(fieldName => {
            const input = form.querySelector(`[name="${fieldName}"]`);
            if (input) {
                input.value = report[fieldName] ?? '';
                input.classList.remove('bg-light');
                input.removeAttribute('readonly');
            }
        });

        // Parse saved region/province/district and set dropdowns
        const rpdParts = (report.region_province_district || '').split('/');
        if (rpdParts.length >= 2) {
            const savedProvince = rpdParts[1].trim();
            if (provSel) {
                for (let i = 0; i < provSel.options.length; i++) {
                    if (provSel.options[i].value.toLowerCase() === savedProvince.toLowerCase()) {
                        provSel.selectedIndex = i;
                        break;
                    }
                }
                provSel.dispatchEvent(new Event('change'));
            }
        }
        // Set municipality and trigger barangay fetch
        const savedMuni = (report.barangay_municipality || '').trim();
        if (muniSel && savedMuni) {
            setTimeout(function() {
                for (let i = 0; i < muniSel.options.length; i++) {
                    if (muniSel.options[i].value.toLowerCase() === savedMuni.toLowerCase()) {
                        muniSel.selectedIndex = i;
                        break;
                    }
                }
                muniSel.dispatchEvent(new Event('change'));
                // Set barangay after fetch completes
                if (report.barangay_municipality) {
                    setTimeout(function() {
                        const savedBrgy = (report.barangay_municipality || '').trim();
                        for (let i = 0; i < brgySel.options.length; i++) {
                            if (brgySel.options[i].value.toLowerCase() === savedBrgy.toLowerCase()) {
                                brgySel.selectedIndex = i;
                                break;
                            }
                        }
                    }, 500);
                }
                if (rpdIn) rpdIn.value = report.region_province_district || '';
            }, 100);
        }

    } else {
        // Create mode - province/municipality selects are already populated from PHP
    }

    bringModalToFront('generateReportModal');
    const modal = new bootstrap.Modal(document.getElementById('generateReportModal'));
    modal.show();
}

function editGeneratedReport(reportId) {
    const report = (window.generatedReports || []).find(r => parseInt(r.tech_report_id) === parseInt(reportId));
    if (!report) {
        alert('Report not found.');
        return;
    }
    openGenerateReportModal(report);
}

function computeConditionFromLeaves(count) {
    if (count === null || count === undefined || count === '' || Number.isNaN(Number(count))) return 'N/A';
    const n = parseInt(count, 10);
    if (n <= 0) return 'N/A';
    if (n >= 12) return 'Good';
    if (n >= 6) return 'At Risk';
    return 'Critical';
}

function editMonitoringReport(recordId) {
    const record = (window.monitoringReports || []).find(r => parseInt(r.record_id) === parseInt(recordId));
    if (!record) {
        alert('Monitoring visit not found.');
        return;
    }

    /* Reconstruct the original allocation from what the visit recorded plus
     * the losses booked on the visits before it. The technician then re-enters
     * only this visit's deaths, and the surviving count follows. */
    const priorDeaths = Math.max(0, parseInt(record.dead_on_earlier_visits || 0, 10) || 0);
    const storedSurviving = Math.max(0, parseInt(record.surviving_seedlings || 0, 10) || 0);
    const storedDied = Math.max(0, parseInt(record.dead_seedlings || 0, 10) || 0);
    const totalAllocated = storedSurviving + storedDied + priorDeaths;

    document.getElementById('editMonitoringRecordId').value = record.record_id || '';
    document.getElementById('editMonitoringScheduleId').value = record.schedule_id || '';
    document.getElementById('editMonitoringAllocationId').value = record.allocation_id || '';
    document.getElementById('editMonitoringFarmerId').value = record.farmer_id || '';
    document.getElementById('editMonitoringFarmerName').textContent = `${record.first_name || ''} ${record.last_name || ''}`.trim();
    document.getElementById('editMonitoringMunicipality').textContent = record.municipality || 'N/A';
    document.getElementById('editMonitoringAllocatedTotal').textContent = totalAllocated;
    document.getElementById('editMonitoringTotalAllocated').value = totalAllocated;
    document.getElementById('editMonitoringDeadOnEarlierVisits').value = priorDeaths;
    document.getElementById('editMonitoringVisitDate').value = record.visit_date ? record.visit_date.split(' ')[0] : '';
    document.getElementById('editMonitoringBatchId').value = record.batch_id || '';
    document.getElementById('editMonitoringBatchDisplay').value = record.batch_label || (record.batch_id ? 'Batch #' + record.batch_id : 'N/A');
    document.getElementById('editMonitoringDied').value = storedDied;
    const editAliveImg = document.getElementById('editMonitoringImageInput');
    if (editAliveImg) editAliveImg.value = '';
    const editDeadImg = document.getElementById('editDeadImageInput');
    if (editDeadImg) editDeadImg.value = '';
    updateEditDeadPhotoBox();
    document.getElementById('editMonitoringNotes').value = record.field_notes ?? '';
    document.getElementById('editMonitoringLat').value = record.latitude || '';
    document.getElementById('editMonitoringLng').value = record.longitude || '';

    // Restore the cause-by-cause breakdown saved on the visit, including the
    // "Other" text.
    const editDrBox = document.getElementById('edr_box');
    if (editDrBox && typeof editDrBox._setDeathReasons === 'function') {
        editDrBox._setDeathReasons(record.death_reason || '');
    }

    // The surviving count, the grouping allowance and the rate are all derived
    // from the died figure, so they are never transcribed from storage.
    recalcEditSurvivalStats();

    // Populate height breakdown groups
    const container = document.getElementById('editHeightBreakdownContainer');
    container.innerHTML = '';
    let breakdown = [];
    if (record.height_breakdown) {
        try {
            breakdown = typeof record.height_breakdown === 'string' ? JSON.parse(record.height_breakdown) : record.height_breakdown;
        } catch (e) { breakdown = []; }
    }

    if (breakdown.length > 0) {
        breakdown.forEach(function(group, index) {
            addEditHeightGroupRow(
                group.quantity || '',
                group.height || '',
                group.leaf_count || '',
                group.leaf_color || '',
                group.pests || '',
                group.condition || '',
                group.group_name || group.label || `Group ${index + 1}`
            );
        });
    } else {
        // If no groups, create one default row with the summary data
        addEditHeightGroupRow(
            totalAllocated || '',
            record.height || '',
            record.leaf_count || '',
            record.leaf_color || '',
            record.pests || '',
            record.seedling_condition || '',
            'Group 1'
        );
    }
    recalcEditAverageHeight();
    recalcEditSurvivalStats();

    bringModalToFront('editMonitoringModal');
    const modal = new bootstrap.Modal(document.getElementById('editMonitoringModal'));
    modal.show();
}

/* Dead-seedling photo box in the edit form: shown (and submitted) only while
 * Died Seedlings is more than 0. */
function updateEditDeadPhotoBox() {
    const box = document.getElementById('editDeadPhotoBox');
    const input = document.getElementById('editDeadImageInput');
    if (!box || !input) return;
    const died = Math.max(0, parseInt(document.getElementById('editMonitoringDied')?.value || '0', 10) || 0);
    box.classList.toggle('d-none', died === 0);
    input.disabled = died === 0;
    if (died === 0) input.value = '';
}
document.getElementById('editMonitoringDied')?.addEventListener('input', updateEditDeadPhotoBox);

/* Phone photos are often 3-6 MB, and many servers (XAMPP's default
 * upload_max_filesize is 2 MB) silently refuse anything bigger. Shrink big
 * photos in the browser first (max 1600 px, JPEG) so they actually upload. */
async function compressPhoto(file) {
    try {
        if (!file || !file.type || !file.type.startsWith('image/') || file.type === 'image/gif') return file;
        if (file.size <= 1.5 * 1024 * 1024) return file;
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.82));
        if (!blob || blob.size >= file.size) return file;
        return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg', lastModified: file.lastModified });
    } catch (err) {
        return file;
    }
}

/* Tells the technician when the server could not keep some photos. */
(function showPhotoUploadWarning() {
    const run = function () {
        const params = new URLSearchParams(window.location.search);
        const failed = params.get('photos_failed');
        if (!failed) return;
        const text = failed === 'too_large'
            ? 'The photos were too large for the server, so the report was NOT saved. Use fewer or smaller photos and submit again.'
            : failed + ' photo' + (failed === '1' ? '' : 's') + ' could not be saved (too large or not a valid image). The rest of the report was saved. Edit the report to add the photo' + (failed === '1' ? '' : 's') + ' again.';
        const box = document.createElement('div');
        box.className = 'alert alert-warning alert-dismissible fade show';
        box.setAttribute('role', 'alert');
        box.style.cssText = 'position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:3000;max-width:90vw;width:560px;box-shadow:0 6px 20px rgba(0,0,0,.25)';
        box.innerHTML = '<strong>Photo upload:</strong> ';
        box.appendChild(document.createTextNode(text));
        const x = document.createElement('button');
        x.type = 'button'; x.className = 'btn-close'; x.setAttribute('aria-label', 'Close');
        x.addEventListener('click', () => box.remove());
        box.appendChild(x);
        document.body.appendChild(box);
        params.delete('photos_failed');
        const qs = params.toString();
        window.history.replaceState({}, document.title, window.location.pathname + (qs ? '?' + qs : ''));
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
})();

['editMonitoringImageInput', 'editDeadImageInput'].forEach(function (id) {
    const input = document.getElementById(id);
    if (!input) return;
    input.addEventListener('change', async function () {
        const picked = await Promise.all(Array.from(input.files).map(compressPhoto));
        const dt = new DataTransfer();
        picked.forEach(f => dt.items.add(f));
        input.files = dt.files;
    });
});

/* Full-size viewer for the photos inside a monitoring report: labelled
 * Alive / Dead, with an X, Esc and click-outside to close. */
window.openMonitoringPhoto = function (src, label) {
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;inset:0;z-index:2000;background:rgba(0,0,0,.9);display:flex;flex-direction:column;align-items:center;justify-content:center;padding:16px;cursor:zoom-out';
    const isAlive = /^alive/i.test(label || '');
    const isDead = /^dead/i.test(label || '');
    const tag = document.createElement('div');
    tag.textContent = label || 'Monitoring Photo';
    tag.style.cssText = 'margin-bottom:10px;padding:4px 14px;border-radius:999px;color:#fff;font-weight:600;font-size:14px;background:' + (isAlive ? '#198754' : isDead ? '#dc3545' : '#6c757d');
    const img = document.createElement('img');
    img.src = src;
    img.alt = label || 'Monitoring photo';
    img.style.cssText = 'max-width:100%;max-height:calc(100% - 50px);border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.5);cursor:default';
    img.addEventListener('click', (e) => e.stopPropagation());
    const close = document.createElement('button');
    close.type = 'button';
    close.innerHTML = '&times;';
    close.setAttribute('aria-label', 'Close photo');
    close.style.cssText = 'position:absolute;top:14px;right:18px;border:0;background:#fff;color:#000;width:42px;height:42px;border-radius:50%;font-size:28px;line-height:40px;cursor:pointer';
    const dismiss = () => { overlay.remove(); document.removeEventListener('keydown', onKey, true); };
    const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); dismiss(); } };
    overlay.addEventListener('click', dismiss);
    close.addEventListener('click', (e) => { e.stopPropagation(); dismiss(); });
    document.addEventListener('keydown', onKey, true);
    overlay.appendChild(tag);
    overlay.appendChild(img);
    overlay.appendChild(close);
    document.body.appendChild(overlay);
};

function openImage(imagePath, label) {
    document.getElementById('viewerImage').src = '../images/monitoring_records/' + imagePath;
    const labelEl = document.getElementById('viewerLabel');
    if (labelEl) {
        labelEl.textContent = label || 'Monitoring Photo';
        labelEl.className = 'badge ms-2 ' + (/^alive/i.test(label || '') ? 'bg-success' : /^dead/i.test(label || '') ? 'bg-danger' : 'bg-light text-dark');
    }
    bringModalToFront('imageViewerModal');
    const imageModal = new bootstrap.Modal(document.getElementById('imageViewerModal'));
    imageModal.show();
}

// ---- Edit modal: height breakdown group management ----

function buildEditHeightGroupRow(quantity, heightValue, leafCount, leafColor, pests, seedlingCondition, groupName) {
    const row = document.createElement('div');
    row.className = 'height-group-row mb-3';
    // Group quantity rows are not capped: their combined total is the total
    // monitored for this visit (used by the survival-rate recalculation).
    const maxValue = '';

    const cond = seedlingCondition || 'N/A';
    /* The group's name is kept on the row so an edit does not re-label it by
     * position. It is not shown here: editing a past visit should not quietly
     * rename the groups that visit recorded. */
    row.dataset.groupName = String(groupName || '').trim();
    row.innerHTML = `
        <div class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small mb-1">Seedlings</label>
                <input type="number" class="form-control edit-height-qty" name="height_group_quantity[]" min="1" value="${quantity}" placeholder="Qty" required${maxValue}>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Height (cm)</label>
                <input type="number" class="form-control edit-height-value" name="height_group_height[]" min="0" step="0.1" value="${heightValue}" placeholder="e.g. 42" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small mb-1">Leaf Count</label>
                <input type="number" class="form-control edit-height-leaf-count" name="height_group_leaf_count[]" min="0" value="${leafCount}" placeholder="e.g. 8">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Leaf Color</label>
                <select class="form-select edit-height-leaf-color" name="height_group_leaf_color[]">
                    <option value="">Select</option>
                    <option value="Green" ${leafColor === 'Green' ? 'selected' : ''}>Green</option>
                    <option value="Yellow" ${leafColor === 'Yellow' ? 'selected' : ''}>Yellow</option>
                    <option value="Brown" ${leafColor === 'Brown' ? 'selected' : ''}>Brown</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Pests?</label>
                <select class="form-select edit-height-pests" name="height_group_pests[]">
                    <option value="">Select</option>
                    <option value="Yes" ${pests === 'Yes' ? 'selected' : ''}>Yes</option>
                    <option value="No" ${pests === 'No' ? 'selected' : ''}>No</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Condition</label>
                <select class="form-select edit-height-condition" name="height_group_condition[]" disabled>
                    <option value="Good" ${cond === 'Good' ? 'selected' : ''}>Good</option>
                    <option value="At Risk" ${cond === 'At Risk' ? 'selected' : ''}>At Risk</option>
                    <option value="Critical" ${cond === 'Critical' ? 'selected' : ''}>Critical</option>
                    <option value="N/A" ${cond === 'N/A' ? 'selected' : ''}>N/A</option>
                </select>
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button type="button" class="btn btn-outline-danger btn-sm remove-edit-height-row w-100%">x</button>
            </div>
        </div>
    `;

    row.querySelector('.edit-height-qty').addEventListener('input', function() {
        recalcEditSurvivalStats();
        recalcEditAverageHeight();
        updateEditConditionFromBreakdown();
    });

    row.querySelector('.edit-height-value').addEventListener('input', () => { recalcEditAverageHeight(); updateGroupCondition(row); });
    row.querySelector('.edit-height-leaf-count').addEventListener('input', () => { updateGroupCondition(row); updateEditConditionFromBreakdown(); });
    row.querySelector('.edit-height-leaf-color').addEventListener('change', () => updateEditConditionFromBreakdown());
    row.querySelector('.edit-height-pests').addEventListener('change', () => updateEditConditionFromBreakdown());
    row.querySelector('.remove-edit-height-row').addEventListener('click', () => {
        row.remove();
        recalcEditSurvivalStats();
        recalcEditAverageHeight();
        updateEditConditionFromBreakdown();
    });

    updateGroupCondition(row);
    return row;
}

function updateGroupCondition(row) {
    const condSelect = row.querySelector('.edit-height-condition');
    if (!condSelect) return;
    /* Scored with the same rule the server saves, so the verdict shown while
     * editing is the one that will be stored. A blank is a measurement that was
     * not taken and is passed through as such rather than as a zero reading. */
    const quantity = row.querySelector('.edit-height-qty')?.value || '0';
    const rawHeight = row.querySelector('.edit-height-value')?.value ?? '';
    const rawLeafCount = row.querySelector('.edit-height-leaf-count')?.value ?? '';
    const leafColor = row.querySelector('.edit-height-leaf-color')?.value || '';
    const pests = row.querySelector('.edit-height-pests')?.value || '';

    if (rawHeight === '' && rawLeafCount === '' && !leafColor && !pests) {
        condSelect.value = 'N/A';
        return;
    }

    condSelect.value = monitoringGroupCondition({
        quantity: quantity,
        height: rawHeight,
        leaf_count: rawLeafCount,
        leaf_color: leafColor,
        pests: pests
    });
}

function addEditHeightGroupRow(quantity, heightValue, leafCount, leafColor, pests, seedlingCondition, groupName) {
    const container = document.getElementById('editHeightBreakdownContainer');
    if (!container) return;
    container.appendChild(buildEditHeightGroupRow(quantity || '', heightValue || '', leafCount || '', leafColor || '', pests || '', seedlingCondition || '', groupName || ''));
    recalcEditAverageHeight();
    recalcEditSurvivalStats();
}

function recalcEditAverageHeight() {
    const rows = [...document.querySelectorAll('#editHeightBreakdownContainer .height-group-row')];
    let weightedTotal = 0, totalQuantity = 0;
    rows.forEach(row => {
        const quantity = parseInt(row.querySelector('.edit-height-qty')?.value || '0', 10);
        const heightVal = parseFloat(row.querySelector('.edit-height-value')?.value || '0');
        if (!isNaN(quantity) && quantity > 0 && !isNaN(heightVal) && heightVal >= 0) {
            weightedTotal += quantity * heightVal;
            totalQuantity += quantity;
        }
    });
    const avg = totalQuantity > 0 ? weightedTotal / totalQuantity : 0;
    const display = document.getElementById('editAverageHeightDisplay');
    const hidden = document.getElementById('editInputHeight');
    if (display) display.textContent = avg.toFixed(2) + ' cm';
    if (hidden) hidden.value = avg > 0 ? avg.toFixed(2) : '';
}

/**
 * Keeps the edit form's cause breakdown in step with the died figure, so an
 * edit cannot save a total the causes no longer explain.
 *
 * @return {boolean} true when the breakdown may be submitted
 */
function validateEditDeathCauseBreakdown() {
    const editDrBox = document.getElementById('edr_box');
    if (!editDrBox || typeof editDrBox._validateDeathReasons !== 'function') {
        return true;
    }
    const died = Math.max(0, parseInt(document.getElementById('editMonitoringDied')?.value || '0', 10) || 0);
    return editDrBox._validateDeathReasons(died);
}

function currentEditTotalMonitored() {
    // The ceiling for the height groups is the number of seedlings still alive
    // for this visit, which is the surviving count the technician's died figure
    // produces. Group quantities can never exceed it.
    const allocated = parseInt(document.getElementById('editMonitoringTotalAllocated')?.value || '0', 10) || 0;
    const priorDeaths = Math.max(0, parseInt(document.getElementById('editMonitoringDeadOnEarlierVisits')?.value || '0', 10) || 0);
    const died = Math.max(0, parseInt(document.getElementById('editMonitoringDied')?.value || '0', 10) || 0);
    return Math.max(0, allocated - priorDeaths - died);
}

/**
 * Single source of truth for the surviving count, the grouping allowance and
 * the survival rate when editing a stored visit. Mirrors
 * process_monitoring.php exactly, so what the technician sees is what gets
 * saved.
 */
function recalcEditSurvivalStats() {
    const allocated = Math.max(0, parseInt(document.getElementById('editMonitoringTotalAllocated')?.value || '0', 10) || 0);
    const priorDeaths = Math.max(0, parseInt(document.getElementById('editMonitoringDeadOnEarlierVisits')?.value || '0', 10) || 0);
    const diedInput = document.getElementById('editMonitoringDied');
    const standingBefore = Math.max(0, allocated - priorDeaths);

    let died = Math.max(0, parseInt(diedInput?.value || '0', 10) || 0);
    if (died > standingBefore) {
        died = standingBefore;
        if (diedInput) diedInput.value = died;
    }
    if (diedInput) diedInput.max = standingBefore;

    const surviving = Math.max(0, standingBefore - died);
    const monitored = surviving + died;
    const rate = monitored > 0 ? ((surviving / monitored) * 100).toFixed(2) : '0.00';

    const survivingInput = document.getElementById('editMonitoringSurviving');
    if (survivingInput) {
        survivingInput.value = surviving;
        survivingInput.max = standingBefore;
    }
    const availableEl = document.getElementById('editMonitoringAvailable');
    if (availableEl) availableEl.value = surviving;
    const rateEl = document.getElementById('editMonitoringDisplayRate');
    if (rateEl) rateEl.value = rate + '%';
    const hiddenRate = document.getElementById('editMonitoringHiddenRate');
    if (hiddenRate) hiddenRate.value = rate;
    const totalDisplay = document.getElementById('editMonitoringAllocatedTotal');
    if (totalDisplay) totalDisplay.textContent = allocated;

    // The cause breakdown is measured against the same died figure.
    if (typeof validateEditDeathCauseBreakdown === 'function') {
        validateEditDeathCauseBreakdown();
    }
}

/**
 * Re-applies the allowance to the height-group quantity boxes. Earlier groups
 * keep the value the technician gave them and the last group absorbs whatever
 * room is left, so shrinking the allowance never wipes out a valid group.
 */
function applyEditGroupQuantityLimits() {
    const limit = Math.max(0, currentEditTotalMonitored());
    const qtyInputs = Array.from(document.querySelectorAll('#editHeightBreakdownContainer .height-group-row .edit-height-qty'));
    if (limit <= 0) {
        qtyInputs.forEach(input => { input.removeAttribute('max'); });
        return;
    }

    let running = 0;
    qtyInputs.forEach((input, index) => {
        const value = Math.max(0, parseInt(input.value || '0', 10) || 0);
        const room = limit - running;
        if (value > room) {
            input.value = index === qtyInputs.length - 1 ? Math.max(0, room) : 0;
        }
        input.max = limit;
        running += Math.max(0, parseInt(input.value || '0', 10) || 0);
    });
}

function updateEditConditionFromBreakdown() {
    const rows = [...document.querySelectorAll('#editHeightBreakdownContainer .height-group-row')];
    rows.forEach(row => updateGroupCondition(row));
}

document.addEventListener('DOMContentLoaded', function() {
    // Add Group button for edit modal
    const editAddBtn = document.getElementById('editAddHeightGroupBtn');
    if (editAddBtn) {
        editAddBtn.addEventListener('click', function() {
            addEditHeightGroupRow();
        });
    }

    /* Died Seedlings is the technician's figure; the surviving count, the
     * grouping allowance and the rate are all derived from it. */
    const editDied = document.getElementById('editMonitoringDied');
    if (editDied) {
        editDied.addEventListener('input', function() {
            recalcEditSurvivalStats();
            applyEditGroupQuantityLimits();
            recalcEditAverageHeight();
        });
    }

    // Serialize groups on form submit
    const editForm = document.getElementById('editMonitoringForm');
    if (editForm) {
        editForm.addEventListener('submit', function(event) {
            // Recompute from the entered deaths so a stale readout can never let
            // an inconsistent set of figures through.
            recalcEditSurvivalStats();
            const available = currentEditTotalMonitored();
            const totalHeightQty = Array.from(document.querySelectorAll('#editHeightBreakdownContainer .height-group-row .edit-height-qty'))
                .reduce((sum, input) => sum + (parseInt(input.value || '0', 10) || 0), 0);

            if (available === 0 && totalHeightQty > 0) {
                event.preventDefault();
                alert('Every seedling for this batch has died, so no seedlings are available for the height groups.');
                return;
            }

            if (totalHeightQty > available) {
                event.preventDefault();
                alert(`The height breakdown accounts for ${totalHeightQty} seedlings but only ${available} are alive for this visit. Remove ${totalHeightQty - available} seedling(s) from the groups.`);
                const overflowing = Array.from(document.querySelectorAll('#editHeightBreakdownContainer .height-group-row .edit-height-qty'))
                    .filter(input => (parseInt(input.value || '0', 10) || 0) > 0);
                if (overflowing.length > 0) overflowing[overflowing.length - 1].focus();
                return;
            }

            if (!validateEditDeathCauseBreakdown()) {
                event.preventDefault();
                const causeRows = Array.from(document.querySelectorAll('#edr_rows .dr-reason'));
                const causeQtys = Array.from(document.querySelectorAll('#edr_rows .dr-qty'));
                const died = Math.max(0, parseInt(editDied?.value || '0', 10) || 0);
                if (died === 0 && causeRows.length > 0) {
                    alert('No seedlings died on this visit, so there is nothing to attribute to a cause. Remove the cause lines.');
                } else {
                    const qtyTotal = causeQtys.reduce((sum, input) => sum + (parseInt(input.value || '0', 10) || 0), 0);
                    alert(`Your cause lines add up to ${qtyTotal}, but the visit records ${died} as Died Seedlings. They must match exactly.`);
                }
                if (causeRows.length) causeRows[causeRows.length - 1].focus();
                else document.getElementById('edr_add')?.click();
                return;
            }

            /* group_name is carried so editing a visit cannot re-label its groups
             * by position, and condition is recomputed from this row's own
             * figures so what is saved matches what the select above shows. */
            const breakdownRows = Array.from(document.querySelectorAll('#editHeightBreakdownContainer .height-group-row')).map((row, index) => {
                const rawHeight = row.querySelector('.edit-height-value')?.value ?? '';
                const rawLeafCount = row.querySelector('.edit-height-leaf-count')?.value ?? '';
                const group = {
                    group_name: row.dataset.groupName || `Group ${index + 1}`,
                    quantity: parseInt(row.querySelector('.edit-height-qty')?.value || '0', 10) || 0,
                    height: rawHeight,
                    leaf_count: rawLeafCount,
                    leaf_color: row.querySelector('.edit-height-leaf-color')?.value || '',
                    pests: row.querySelector('.edit-height-pests')?.value || ''
                };
                group.condition = monitoringGroupCondition(group);
                return group;
            }).filter(item => item.quantity > 0 || item.height || item.leaf_count || item.leaf_color || item.pests);

            document.getElementById('editHeightBreakdownData').value = JSON.stringify(breakdownRows);
            recalcEditAverageHeight();
        });
    }
});

window.addEventListener('load', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const status = urlParams.get('status_update');
    if (status) {
        const titleEl = document.getElementById('successModalTitle');
        const msgEl = document.getElementById('successModalMessage');
        if (status === 'report_generated') {
            titleEl.innerText = 'Report Sent!';
            msgEl.innerText = 'The report was sent successfully';
        } else if (status === 'report_failed') {
            titleEl.innerText = 'Report Failed';
            msgEl.innerText = 'An error occurred while saving the report. Please try again.';
        } else if (status === 'monitoring_updated') {
            titleEl.innerText = 'Monitoring Updated!';
            msgEl.innerText = 'The monitoring visit was updated successfully.';
        } else if (status === 'monitoring_update_failed') {
            titleEl.innerText = 'Update Failed';
            msgEl.innerText = 'Unable to update the monitoring visit. Please try again.';
        } else if (status === 'invalid_died') {
            titleEl.innerText = 'Check the Died Seedlings';
            msgEl.innerText = 'The number of seedlings you entered as died must be zero or more, and cannot exceed the seedlings still standing for that batch.';
        } else if (status === 'group_limit_exceeded') {
            titleEl.innerText = 'Height Groups Exceed Survivors';
            msgEl.innerText = 'The seedlings listed in the height breakdown cannot exceed the number still alive for that visit.';
        } else if (status === 'death_breakdown_mismatch') {
            titleEl.innerText = 'Causes Do Not Add Up';
            msgEl.innerText = 'Your cause lines must add up to exactly the number of Died Seedlings. Nothing was saved.';
        } else if (status === 'death_breakdown_invalid') {
            titleEl.innerText = 'Cause Line Missing';
            msgEl.innerText = 'Every cause line needs a quantity and a cause. Nothing was saved.';
        } else {
            titleEl.innerText = 'Notice';
            msgEl.innerText = 'Status: ' + status;
        }
        bringModalToFront('successModal');
        const successModal = new bootstrap.Modal(document.getElementById('successModal'));
        successModal.show();
        const url = new URL(window.location);
        url.searchParams.delete('status_update');
        window.history.replaceState({}, document.title, url.pathname + url.search);
    }

    const reportSearch = document.getElementById('reportSearch');
    if (reportSearch) {
        reportSearch.addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            const monitoringRows = document.querySelectorAll('#monitoringWrapper table tbody tr');
            const generatedRows = document.querySelectorAll('#generatedWrapper table tbody tr');
            monitoringRows.forEach(row => {
                const text = row.innerText.toLowerCase();
                row.style.display = text.includes(filter) ? '' : 'none';
            });
            generatedRows.forEach(row => {
                const text = row.innerText.toLowerCase();
                row.style.display = text.includes(filter) ? '' : 'none';
            });
        });
    }
});

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('#reportHistoryTable tr.clickable-row[data-farmer]').forEach(row => {
        row.addEventListener('click', function() {
            openFarmerHistory(this.dataset.farmer);
        });
    });
});

['generateReportModal','reportDetailModal','imageViewerModal','successModal','editMonitoringModal','farmerHistoryModal'].forEach(id => {
    const el = document.getElementById(id);
    if (el && el.parentNode !== document.body) document.body.appendChild(el);
});

document.getElementById('viewerBody')?.addEventListener('click', function (e) {
    if (e.target.id === 'viewerImage') return;
    const inst = bootstrap.Modal.getInstance(document.getElementById('imageViewerModal'));
    if (inst) inst.hide();
});

const generateReportModalEl = document.getElementById('generateReportModal');
if (generateReportModalEl) {
    generateReportModalEl.addEventListener('hidden.bs.modal', resetGenerateReportForm);
}

const btnMonitoring = document.getElementById('btnShowMonitoring');
const btnGenerated = document.getElementById('btnShowGenerated');
const monitoringWrapper = document.getElementById('monitoringWrapper');
const generatedWrapper = document.getElementById('generatedWrapper');
const exportBtn = document.getElementById('exportGeneratedBtn');
if (btnMonitoring && btnGenerated) {
    btnMonitoring.addEventListener('click', () => {
        monitoringWrapper.style.display = '';
        generatedWrapper.style.display = 'none';
        btnMonitoring.classList.add('toggle-btn-active');
        btnGenerated.classList.remove('toggle-btn-active');
    });
    btnGenerated.addEventListener('click', () => {
        monitoringWrapper.style.display = 'none';
        generatedWrapper.style.display = '';
        btnGenerated.classList.add('toggle-btn-active');
        btnMonitoring.classList.remove('toggle-btn-active');
    });
}

window.generatedReports = <?php echo json_encode($generated_reports ?? []); ?>;
window.monitoringReports = <?php echo json_encode($windowReports ?? []); ?>;

if (exportBtn) {
    exportBtn.addEventListener('click', exportReportsCSV);
}

/* Neutralises spreadsheet formulas and quotes a value for CSV. */
function csvCell(value) {
    let text = (value === null || value === undefined) ? '' : String(value);
    if (/^[=+\-@]/.test(text) && Number.isNaN(Number(text))) text = "'" + text;
    return '"' + text.replace(/"/g, '""') + '"';
}

function downloadCSV(lines, filename) {
    /* BOM + CRLF so Excel opens accents and line breaks correctly. */
    const blob = new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function csvStamp() {
    const d = new Date();
    const pad = n => String(n).padStart(2, '0');
    return d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()) + '_' + pad(d.getHours()) + pad(d.getMinutes()) + pad(d.getSeconds());
}

/* The Export CSV button follows whichever list is on screen. */
function exportReportsCSV() {
    const showingGenerated = generatedWrapper && generatedWrapper.style.display !== 'none';
    if (showingGenerated) exportGeneratedCSV();
    else exportMonitoringCSV();
}

async function exportMonitoringCSV() {
    const records = (window.monitoringReports || []).slice();
    if (!records.length) {
        alert('No monitoring records to export.');
        return;
    }

    const btn = document.getElementById('exportGeneratedBtn');
    const originalLabel = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Exporting...'; }

    try {
        /* Coordinates are read from the same report the screen shows
         * (get_report_details.php) when the page's own record has none. */
        const gps = {};
        const emptyDate = v => { const t = String(v ?? '').trim(); return t === '' || /^0000-00-00/.test(t); };
        const missing = records.filter(r => !String(r.latitude ?? '').trim() || !String(r.longitude ?? '').trim()
            || emptyDate(r.visit_date) || emptyDate(r.uploaded_at));
        for (let i = 0; i < missing.length; i += 5) {
            await Promise.all(missing.slice(i, i + 5).map(async function (r) {
                try {
                    const html = await (await fetch('get_report_details.php?record_id=' + encodeURIComponent(r.record_id))).text();
                    const holder = document.createElement('div');
                    holder.innerHTML = html;
                    gps[r.record_id] = {
                        lat: readReportField(holder, 'Latitude'),
                        lng: readReportField(holder, 'Longitude'),
                        visit: readReportField(holder, 'Monitoring Date') || readReportField(holder, 'Visit Date'),
                        submitted: readReportField(holder, 'Submitted')
                    };
                } catch (e) { /* left blank */ }
            }));
        }

        records.sort((a, b) =>
            String(a.farmer_name || '').localeCompare(String(b.farmer_name || '')) ||
            (parseInt(a.batch_id || 0, 10) - parseInt(b.batch_id || 0, 10)) ||
            (parseInt(a.visit_number || 0, 10) - parseInt(b.visit_number || 0, 10))
        );

        const num = v => {
            const n = parseInt(v ?? '', 10);
            return Number.isFinite(n) ? n : 0;
        };
        const cleanText = v => (v === null || v === undefined) ? '' : String(v).replace(/\s+/g, ' ').trim();
        /* Dates and times are split straight from the stored text (no timezone
         * conversion), so they match the record exactly. */
        const pad2 = n => String(n).padStart(2, '0');
        const dtParts = v => {
            const t = cleanText(v);
            if (!t || /^0000-00-00/.test(t)) return null;
            const m = t.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
            if (m) return { date: m[1] + '-' + m[2] + '-' + m[3], h: m[4] !== undefined ? parseInt(m[4], 10) : null, min: m[5] };
            const d = new Date(t);
            if (Number.isNaN(d.getTime())) return { date: t, h: null, min: null };
            const hasTime = /\d{1,2}:\d{2}/.test(t);
            return {
                date: d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()),
                h: hasTime ? d.getHours() : null,
                min: hasTime ? pad2(d.getMinutes()) : null
            };
        };
        const dateText = v => { const p = dtParts(v); return p ? p.date : ''; };
        const timeText = v => {
            const p = dtParts(v);
            if (!p || p.h === null || p.h === undefined) return '';
            const h12 = p.h % 12 === 0 ? 12 : p.h % 12;
            return h12 + ':' + p.min + ' ' + (p.h >= 12 ? 'PM' : 'AM');
        };
        const coord = v => {
            const t = cleanText(v);
            return (t !== '' && Number.isFinite(Number(t))) ? Number(t).toFixed(6) : t;
        };
        const pct = v => {
            const n = parseFloat(String(v ?? '').replace('%', ''));
            return Number.isFinite(n) ? n.toFixed(1) : '';
        };

        const headers = ['No.', 'Beneficiary', 'Barangay', 'Municipality', 'Province', 'Batch', 'Visit', 'Visit Date',
            'Item Type', 'Qty Allocated', 'Qty Monitored', 'Surviving', 'Died', 'Critical', 'At Risk', 'Survival Rate (%)', 'Condition',
            'Avg Height (cm)', 'Leaf Count', 'Leaf Color', 'Pests Present', 'Cause(s) of Death',
            'Latitude', 'Longitude', 'Field Notes', 'Submitted Date', 'Submitted Time'];

        const totals = { monitored: 0, surviving: 0, dead: 0, critical: 0, atRisk: 0 };
        const dataLines = records.map(function (r, i) {
            const g = gps[r.record_id] || {};
            const monitored = (r.monitored_quantity !== null && r.monitored_quantity !== undefined) ? r.monitored_quantity : r.total_seedlings;
            totals.monitored += num(monitored);
            totals.surviving += num(r.surviving_seedlings);
            totals.dead += num(r.dead_seedlings);
            totals.critical += num(r.critical_seedlings);
            totals.atRisk += num(r.at_risk_seedlings);

            const visit = r.visit_number
                ? 'Visit ' + r.visit_number + (r.visit_count ? ' of ' + r.visit_count : '')
                : '';
            return [
                i + 1, cleanText(r.farmer_name), cleanText(r.barangay), cleanText(r.municipality), cleanText(r.province),
                cleanText(r.batch_label), visit, dateText(r.visit_date) || dateText(g.visit),
                r.item_type === 'seednut' ? 'Seednut' : 'Seedling', cleanText(r.quantity_given), cleanText(monitored),
                cleanText(r.surviving_seedlings), cleanText(r.dead_seedlings), cleanText(r.critical_seedlings), cleanText(r.at_risk_seedlings),
                pct(r.survival_rate), cleanText(r.seedling_condition),
                cleanText(r.height), cleanText(r.leaf_count), cleanText(r.leaf_color), cleanText(r.pests), cleanText(deathReasonsText(r)),
                coord(String(r.latitude ?? '').trim() || g.lat), coord(String(r.longitude ?? '').trim() || g.lng),
                cleanText(r.field_notes),
                dateText(r.uploaded_at) || dateText(g.submitted),
                timeText(r.uploaded_at) || timeText(g.submitted)
            ].map(csvCell).join(',');
        });

        const overallRate = (totals.surviving + totals.dead) > 0
            ? (totals.surviving / (totals.surviving + totals.dead) * 100).toFixed(1) : '';
        const totalRow = headers.map(function (h) {
            switch (h) {
                case 'Beneficiary': return 'TOTAL';
                case 'Qty Monitored': return totals.monitored;
                case 'Surviving': return totals.surviving;
                case 'Died': return totals.dead;
                case 'Critical': return totals.critical;
                case 'At Risk': return totals.atRisk;
                case 'Survival Rate (%)': return overallRate;
                default: return '';
            }
        }).map(csvCell).join(',');

        const exportedOn = new Date().toLocaleString('en-US', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        const lines = [
            csvCell('Philippine Coconut Authority - Monitoring Records'),
            csvCell('Technician: ' + TECHNICIAN_NAME),
            csvCell('Exported: ' + exportedOn),
            csvCell('Total visits: ' + records.length),
            '',
            headers.map(csvCell).join(','),
            ...dataLines,
            totalRow
        ];

        downloadCSV(lines, 'monitoring_records_' + csvStamp() + '.csv');
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = originalLabel; }
    }
}

function exportGeneratedCSV() {
    const rows = (window.generatedReports || []);
    if (!rows.length) {
        alert('No generated reports to export.');
        return;
    }
    const fields = ['tech_report_id','technician_id','uploaded_at','region_province_district','barangay_municipality','partner_entity_name','partner_representative','target_no_seednuts','no_seednuts_received','no_seedlings_received','date_seednuts_received','source_of_seednuts','type_variety','no_seednuts_sown','date_seednuts_sown','no_seedlings_germinated','no_ungerminated_seednuts','culled_seednuts_seedlings','no_good_seedlings_produced','polybagged_good_seedlings','no_seedlings_dispatched','remarks'];
    const csv = [fields.join(',')];
    rows.forEach(r => {
        const line = fields.map(f => '"' + ((r[f] === null || r[f] === undefined) ? '' : String(r[f]).replace(/"/g, '""')) + '"').join(',');
        csv.push(line);
    });
    downloadCSV(csv, 'generated_reports_' + csvStamp() + '.csv');
}

function viewGeneratedReport(reportId) {
    bringModalToFront('reportDetailModal');
    setReportModalFullscreen(false);
    const modal = new bootstrap.Modal(document.getElementById('reportDetailModal'));
    const report = (window.generatedReports || []).find(r => parseInt(r.tech_report_id) === parseInt(reportId));
    if (!report) {
        document.getElementById('reportContent').innerHTML = '<div class="alert alert-danger">Report not found.</div>';
        modal.show();
        return;
    }
  
    const modalTitleEl = document.querySelector('#reportDetailModal .modal-title');
    if (modalTitleEl) modalTitleEl.innerHTML = '📄 Technician Report';
    const modalFooter = document.querySelector('#reportDetailModal .modal-footer');
    if (modalFooter) modalFooter.innerHTML = '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-success ms-2" onclick="printGeneratedReport(' + report.tech_report_id + ')">Print</button>';


    const sections = {
        'Location & Partner': [
            ['Region / Province / District', report.region_province_district || ''],
            ['Barangay / Municipality', report.barangay_municipality || ''],
            ['Partner Entity', report.partner_entity_name || ''],
            ['Partner Representative', report.partner_representative || '']
        ],
        'Seednuts Delivery': [
            ['Target No. Seednuts', report.target_no_seednuts || 0],
            ['No. Seednuts Received', report.no_seednuts_received || 0],
            ['No. Seedlings Received', report.no_seedlings_received || 0],
            ['Date Seednuts Received', report.date_seednuts_received || ''],
            ['Source of Seednuts', report.source_of_seednuts || ''],
            ['Type / Variety', report.type_variety || '']
        ],
        'Sowing & Germination': [
            ['No. Seednuts Sown', report.no_seednuts_sown || 0],
            ['Date Seednuts Sown', report.date_seednuts_sown || ''],
            ['No. Seedlings Germinated', report.no_seedlings_germinated || 0],
            ['No. Ungerminated Seednuts', report.no_ungerminated_seednuts || 0]
        ],
        'Production & Dispatch': [
            ['Culled Seednuts / Seedlings', report.culled_seednuts_seedlings || 0],
            ['No. Good Seedlings Produced', report.no_good_seedlings_produced || 0],
            ['Polybagged Good Seedlings', report.polybagged_good_seedlings || 0],
            ['No. Seedlings Dispatched', report.no_seedlings_dispatched || 0]
        ],
        'Remarks': [
            ['Remarks', report.remarks || '']
        ]
    };

    let html = '';

    html += '<div class="mb-3 small text-muted">Uploaded: ' + (report.uploaded_at ? new Date(report.uploaded_at).toLocaleString() : '') + '</div>';
    for (const [title, items] of Object.entries(sections)) {
        html += '<div class="card mb-3 report-section">';
        html += '<div class="card-header bg-light"> <strong>' + title + '</strong> </div>';
        html += '<div class="card-body py-2">';
        items.forEach(it => {
            html += '<div class="d-flex justify-content-between align-items-start py-1">';
            html += '<div class="report-key">' + it[0] + '</div>';

            if (typeof it[1] === 'number' || String(it[1]).match(/^\d+$/)) {
                html += '<div class="report-value"><span class="badge bg-success">' + it[1] + '</span></div>';
            } else {
                html += '<div class="report-value text-muted">' + (it[1] || '') + '</div>';
            }
            html += '</div>';
        });
        html += '</div></div>';
    }

    document.getElementById('reportContent').innerHTML = html;
    modal.show();
}

/* ------------------------------------------------------------------
 * Printing. Every print goes through a dedicated window that contains
 * only a titled, bordered table, instead of printing the whole page
 * (sidebar, cards, search bar and all).
 * ------------------------------------------------------------------ */
const TECHNICIAN_NAME = <?= json_encode($full_name); ?>;

/* The month being printed. Defaults to the current month; the technician can
 * pick another one with the month field beside the Print PDF button. */
function currentMonthValue() {
    const now = new Date();
    return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0');
}

function getPrintMonth() {
    const input = document.getElementById('printMonth');
    const value = (input && input.value) ? input.value : currentMonthValue();
    const [year, month] = value.split('-').map(Number);
    const label = new Date(year, month - 1, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
    return { value, label };
}

function inPrintMonth(dateValue, monthValue) {
    return !!dateValue && dateValue !== '0000-00-00' && String(dateValue).slice(0, 7) === monthValue;
}

document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('printMonth');
    if (input && !input.value) input.value = currentMonthValue();
});

function printCell(value) {
    return (value === null || value === undefined || value === '') ? '' : escapeModalHtml(value);
}

function openPrintWindow(title, tableHtml, landscape) {
    const w = window.open('', '_blank');
    if (!w) {
        alert('Please allow pop-ups to print the report.');
        return;
    }
    const printedOn = new Date().toLocaleString('en-US', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${escapeModalHtml(title)}</title>
        <style>
            @page { size: ${landscape ? 'A4 landscape' : 'A4 portrait'}; margin: 12mm; }
            body { font-family: Arial, Helvetica, sans-serif; color: #111; font-size: 11px; }
            h2 { margin: 0 0 2px; font-size: 16px; }
            .meta { margin: 0 0 10px; color: #444; font-size: 11px; }
            table { width: 100%; border-collapse: collapse; }
            th, td { border: 1px solid #333; padding: 4px 6px; text-align: left; vertical-align: top; }
            thead th { background: #d8f3dc; font-weight: 700; }
            thead { display: table-header-group; }
            tr { page-break-inside: avoid; }
            .num { text-align: right; }
            .section th { background: #eee; text-transform: uppercase; font-size: 10px; letter-spacing: .04em; }
            .key { width: 38%; font-weight: 600; background: #fafafa; }
        </style></head><body>
        <h2>Philippine Coconut Authority — ${escapeModalHtml(title)}</h2>
        <p class="meta">Technician: ${escapeModalHtml(TECHNICIAN_NAME)} &nbsp;|&nbsp; Printed: ${escapeModalHtml(printedOn)}</p>
        ${tableHtml}
        </body></html>`);
    w.document.close();
    w.focus();
    setTimeout(() => { w.print(); }, 300);
}

function printReportTable() {
    const showingGenerated = generatedWrapper && generatedWrapper.style.display !== 'none';
    if (showingGenerated) printGeneratedTable();
    else printMonitoringTable();
}

function printMonitoringTable() {
    const pm = getPrintMonth();
    const records = (window.monitoringReports || []).filter(r => inPrintMonth(r.visit_date, pm.value));
    if (!records.length) {
        alert('No monitoring records for ' + pm.label + '.');
        return;
    }

    // Group by farmer, then batch, then visit order.
    records.sort((a, b) =>
        String(a.farmer_name || '').localeCompare(String(b.farmer_name || '')) ||
        (parseInt(a.batch_id || 0, 10) - parseInt(b.batch_id || 0, 10)) ||
        (parseInt(a.visit_number || 0, 10) - parseInt(b.visit_number || 0, 10))
    );

    const sum = key => records.reduce((t, r) => t + (parseInt(r[key] || 0, 10) || 0), 0);
    const totalMonitored = sum('total_seedlings');
    const totalSurviving = sum('surviving_seedlings');
    const totalDead = sum('dead_seedlings');
    const totalCritical = sum('critical_seedlings');
    const totalAtRisk = sum('at_risk_seedlings');
    const overallRate = (totalSurviving + totalDead) > 0
        ? ((totalSurviving / (totalSurviving + totalDead)) * 100).toFixed(1) + '%'
        : '';

    const rows = records.map((r, i) => {
        const rate = r.survival_rate || '';
        return `<tr>
            <td class="num">${i + 1}</td>
            <td>${printCell(r.farmer_name)}</td>
            <td>${printCell([r.barangay, r.municipality].filter(Boolean).join(', '))}</td>
            <td>${printCell(r.batch_label)}</td>
            <td>${r.visit_number ? 'Visit ' + escapeModalHtml(r.visit_number) : ''}</td>
            <td>${r.visit_date && r.visit_date !== '0000-00-00' ? modalDate(r.visit_date) : ''}</td>
            <td class="num">${printCell(r.total_seedlings)}</td>
            <td class="num">${printCell(r.surviving_seedlings)}</td>
            <td class="num">${printCell(r.dead_seedlings)}</td>
            <td class="num">${printCell(r.critical_seedlings)}</td>
            <td class="num">${printCell(r.at_risk_seedlings)}</td>
            <td class="num">${printCell(rate)}</td>
            <td class="num">${r.height !== null && r.height !== '' && r.height !== undefined ? escapeModalHtml(r.height) : ''}</td>
            <td>${printCell(r.seedling_condition)}</td>
        </tr>`;
    }).join('');

    const table = `<table>
        <thead><tr>
            <th>#</th><th>Beneficiary</th><th>Barangay / Municipality</th><th>Batch</th><th>Visit</th>
            <th>Visit Date</th><th class="num">Monitored</th><th class="num">Surviving</th><th class="num">Dead</th>
            <th class="num">Critical</th><th class="num">At Risk</th><th class="num">Survival Rate</th>
            <th class="num">Avg. Height (cm)</th><th>Condition</th>
        </tr></thead>
        <tbody>${rows}</tbody>
        <tfoot><tr>
            <th colspan="6" class="num">Total for ${escapeModalHtml(pm.label)}</th>
            <th class="num">${totalMonitored}</th>
            <th class="num">${totalSurviving}</th>
            <th class="num">${totalDead}</th>
            <th class="num">${totalCritical}</th>
            <th class="num">${totalAtRisk}</th>
            <th class="num">${overallRate}</th>
            <th colspan="2"></th>
        </tr></tfoot>
    </table>`;

    openPrintWindow('Monthly Monitoring Report — ' + pm.label, table, true);
}

function printGeneratedTable() {
    const pm = getPrintMonth();
    const reports = (window.generatedReports || []).filter(r => inPrintMonth(r.uploaded_at, pm.value));
    if (!reports.length) {
        alert('No generated reports for ' + pm.label + '.');
        return;
    }

    const cols = [
        ['uploaded_at', 'Uploaded', false],
        ['region_province_district', 'Region / Province / District', false],
        ['barangay_municipality', 'Barangay / Municipality', false],
        ['partner_entity_name', 'Partner Entity', false],
        ['partner_representative', 'Representative', false],
        ['target_no_seednuts', 'Target Seednuts', true],
        ['no_seednuts_received', 'Seednuts Received', true],
        ['no_seedlings_received', 'Seedlings Received', true],
        ['date_seednuts_received', 'Date Received', false],
        ['source_of_seednuts', 'Source', false],
        ['type_variety', 'Type / Variety', false],
        ['no_seednuts_sown', 'Seednuts Sown', true],
        ['date_seednuts_sown', 'Date Sown', false],
        ['no_seedlings_germinated', 'Germinated', true],
        ['no_ungerminated_seednuts', 'Ungerminated', true],
        ['culled_seednuts_seedlings', 'Culled', true],
        ['no_good_seedlings_produced', 'Good Produced', true],
        ['polybagged_good_seedlings', 'Polybagged', true],
        ['no_seedlings_dispatched', 'Dispatched', true],
        ['remarks', 'Remarks', false]
    ];

    const head = cols.map(c => `<th${c[2] ? ' class="num"' : ''}>${c[1]}</th>`).join('');
    const body = reports.map(r => '<tr>' + cols.map(c => {
        let v = r[c[0]];
        if (c[0] === 'uploaded_at' && v) v = new Date(String(v).replace(' ', 'T')).toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
        return `<td${c[2] ? ' class="num"' : ''}>${printCell(v)}</td>`;
    }).join('') + '</tr>').join('');

    openPrintWindow('Monthly Generated Reports — ' + pm.label, `<table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table>`, true);
}

function printGeneratedReport(reportId) {
    const report = (window.generatedReports || []).find(r => parseInt(r.tech_report_id) === parseInt(reportId));
    if (!report) return alert('Report not found');

    const sections = [
        ['Location & Partner', [
            ['Region / Province / District', 'region_province_district'],
            ['Barangay / Municipality', 'barangay_municipality'],
            ['Partner Entity', 'partner_entity_name'],
            ['Partner Representative', 'partner_representative']
        ]],
        ['Seednuts Delivery', [
            ['Target No. Seednuts', 'target_no_seednuts'],
            ['No. Seednuts Received', 'no_seednuts_received'],
            ['No. Seedlings Received', 'no_seedlings_received'],
            ['Date Seednuts Received', 'date_seednuts_received'],
            ['Source of Seednuts', 'source_of_seednuts'],
            ['Type / Variety', 'type_variety']
        ]],
        ['Sowing & Germination', [
            ['No. Seednuts Sown', 'no_seednuts_sown'],
            ['Date Seednuts Sown', 'date_seednuts_sown'],
            ['No. Seedlings Germinated', 'no_seedlings_germinated'],
            ['No. Ungerminated Seednuts', 'no_ungerminated_seednuts']
        ]],
        ['Production & Dispatch', [
            ['Culled Seednuts / Seedlings', 'culled_seednuts_seedlings'],
            ['No. Good Seedlings Produced', 'no_good_seedlings_produced'],
            ['Polybagged Good Seedlings', 'polybagged_good_seedlings'],
            ['No. Seedlings Dispatched', 'no_seedlings_dispatched']
        ]],
        ['Remarks', [['Remarks', 'remarks']]]
    ];

    let rows = `<tr><td class="key">Uploaded</td><td>${report.uploaded_at ? escapeModalHtml(new Date(String(report.uploaded_at).replace(' ', 'T')).toLocaleString()) : ''}</td></tr>`;
    sections.forEach(([title, items]) => {
        rows += `<tr class="section"><th colspan="2">${title}</th></tr>`;
        items.forEach(([label, field]) => {
            rows += `<tr><td class="key">${label}</td><td>${printCell(report[field])}</td></tr>`;
        });
    });

    openPrintWindow('Technician Report', `<table><tbody>${rows}</tbody></table>`, false);
}
</script>
</body>
</html>
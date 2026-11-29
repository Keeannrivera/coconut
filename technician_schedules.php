<?php
session_start();
require_once '../database/db_connect.php';
require_once '../database/monitoring_visits.php';
require_once '../database/technician_assignments.php';
require_once 'nav_badges.php';

if (!isset($_SESSION['technician_id'])) {
    header("Location: technician_login.php");
    exit();
}

$current_tech_id = $_SESSION['technician_id'];
selfHealTechnicianAssignments($pdo, (int)$current_tech_id);

date_default_timezone_set('Asia/Manila');
$todayDate = date('Y-m-d');

$pendingScheduleCount = getPendingScheduleCount($pdo, (int)$current_tech_id);

function batchIsMonitorable(?string $firstMonitored, ?string $distributed): bool
{
    $start = $firstMonitored ?: $distributed;
    if (!$start) {
        return true;
    }
    try {
        $end = (new DateTime($start))->modify('+3 years');
        return $end > new DateTime('today');
    } catch (Exception $e) {
        return true;
    }
}

try {
        $batchColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'batch_id'");
        if ($batchColumn && !$batchColumn->fetch()) {
            $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN batch_id INT NULL, ADD INDEX idx_monitoring_batch (batch_id)");
        }
        $pdo->exec("UPDATE monitoring_records mr
            INNER JOIN farmer_allocations fa ON fa.allocation_id = mr.allocation_id
            SET mr.batch_id = fa.batch_id
            WHERE mr.batch_id IS NULL AND fa.batch_id IS NOT NULL");

        $ensureScheduleLocationColumn = function ($pdo) {
            try {
                $checkStmt = $pdo->query("SHOW COLUMNS FROM monitoring_schedules LIKE 'visit_location'");
                if ($checkStmt && $checkStmt->fetch()) {
                    return;
                }
                $pdo->exec("ALTER TABLE monitoring_schedules ADD COLUMN visit_location VARCHAR(255) NULL AFTER task_description");
            } catch (PDOException $e) {
                if (strpos($e->getMessage(), 'Duplicate column name') === false && strpos($e->getMessage(), 'already exists') === false) {
                    throw $e;
                }
            }
        };
        $ensureScheduleLocationColumn($pdo);

        $technicianStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
        $technicianStmt->execute([$current_tech_id]);
        $full_name = $technicianStmt->fetchColumn() ?: 'Technician';

        $selectedScheduleDate = isset($_GET['schedule_date']) ? trim((string)$_GET['schedule_date']) : '';
        if ($selectedScheduleDate !== '') {
            $selectedDateObject = DateTime::createFromFormat('Y-m-d', $selectedScheduleDate);
            if (!$selectedDateObject || $selectedDateObject->format('Y-m-d') !== $selectedScheduleDate) {
                $selectedScheduleDate = '';
            }
        }

        $scheduleSql = "SELECT 
                        s.schedule_id, s.scheduled_date, s.task_description, s.visit_location, s.status AS visit_status,
                        f.first_name, f.last_name, f.barangay, f.municipality, f.farmer_id,
                        CASE WHEN EXISTS (SELECT 1 FROM monitoring_records mr_status WHERE mr_status.schedule_id = s.schedule_id) THEN 1 ELSE 0 END AS monitoring_completed,
                        (SELECT mr_latest.record_id
                         FROM monitoring_records mr_latest
                         WHERE mr_latest.schedule_id = s.schedule_id
                         ORDER BY mr_latest.visit_date DESC, mr_latest.record_id DESC
                         LIMIT 1) AS latest_monitoring_record_id,
                        GROUP_CONCAT(cs.seedling_name ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') as seed_names,
                        GROUP_CONCAT(cs.variety ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') as seed_varieties,
                        GROUP_CONCAT(fa.quantity_given ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') as seed_quantities,
                        GROUP_CONCAT(fa.date_distributed ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') as allocation_dates,
                        GROUP_CONCAT(fa.allocation_id ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') as allocation_ids,
                        GROUP_CONCAT(COALESCE(fb.batch_label, 'No Batch') ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') as allocation_batches,
                        SUM(COALESCE(fa.quantity_given, 0)) as total_visit_allocated
                FROM monitoring_schedules s
                JOIN farmers f ON s.farmer_id = f.farmer_id
                LEFT JOIN farmer_allocations fa ON f.farmer_id = fa.farmer_id
                LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
                LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
                WHERE " . technicianCoverageCondition('f');
        $scheduleParams = [$current_tech_id];
        if ($selectedScheduleDate !== '') {
            $scheduleSql .= " AND DATE(s.scheduled_date) = ?";
            $scheduleParams[] = $selectedScheduleDate;
        }
        $scheduleSql .= "
                GROUP BY s.schedule_id
                ORDER BY s.scheduled_date ASC, s.schedule_id ASC";
        $stmt = $pdo->prepare($scheduleSql);
    $stmt->execute($scheduleParams);
    $schedules = $stmt->fetchAll();

    $municipalityStmt = $pdo->prepare("SELECT DISTINCT municipality FROM technician_municipalities WHERE technician_id = ? ORDER BY municipality ASC");
    $municipalityStmt->execute([$current_tech_id]);
    $assignedMunicipalities = $municipalityStmt->fetchAll(PDO::FETCH_COLUMN);
    $normalizePlace = function ($value): string {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$value)), 'UTF-8');
    };
    $assignedKeys = [];
    foreach ($assignedMunicipalities as $assignedName) {
        $assignedKeys[$normalizePlace($assignedName)] = trim((string)$assignedName);
    }

    $farmerStmt = $pdo->prepare(
        "SELECT f.farmer_id, f.first_name, f.last_name, f.barangay, f.municipality
         FROM farmers f
         WHERE " . technicianCoverageCondition('f') . "
         ORDER BY f.first_name, f.last_name ASC"
    );
    $farmerStmt->execute([$current_tech_id]);
    $farmers = $farmerStmt->fetchAll();

    $farmersByMunicipality = [];
    $seenFarmerIds = [];
    foreach ($farmers as $farmer) {
        if (isset($seenFarmerIds[$farmer['farmer_id']])) {
            continue;
        }
        $seenFarmerIds[$farmer['farmer_id']] = true;
        $municipality = trim((string)($farmer['municipality'] ?? ''));
        if ($municipality === '') {
            $municipality = 'Unassigned';
        }
        $municipalityKey = $normalizePlace($municipality);
        if (isset($assignedKeys[$municipalityKey])) {
            $municipality = $assignedKeys[$municipalityKey];
        }
        $farmer['barangay'] = trim((string)($farmer['barangay'] ?? ''));
        $farmersByMunicipality[$municipality][] = $farmer;
    }

    $latestSurvivalMap = [];
    $firstMonitorMap = [];
    $cumulativeDeathMap = [];
    $previousVisitMap = [];
    $visitCountMap    = [];
    $historyRows      = [];
    $historyHasMonitoredQty = (bool)($pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'monitored_quantity'")->fetch());
    $historyStmt = $pdo->query("
        SELECT farmer_id, COALESCE(batch_id, 0) AS batch_id, record_id, visit_date, uploaded_at,
               height, height_breakdown, surviving_seedlings, dead_seedlings
               " . ($historyHasMonitoredQty ? ", monitored_quantity" : "") . "
        FROM monitoring_records
        ORDER BY farmer_id, COALESCE(batch_id, 0), visit_date, record_id
    ");
    foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $historyRow) {
        $historyRows[(int)$historyRow['farmer_id'] . ':' . (int)$historyRow['batch_id']][] = $historyRow;
    }
    foreach ($historyRows as $mapKey => $records) {
        $visitCountMap[$mapKey] = count($records);
        $previous = latestMonitoringVisit($records);
        if ($previous !== null) {
            $previousVisitMap[$mapKey] = $previous;
        }
    }
    $latestSurvivalStmt = $pdo->query("SELECT mr.farmer_id, COALESCE(mr.batch_id, 0) AS batch_id, mr.surviving_seedlings
        FROM monitoring_records mr
        INNER JOIN (
            SELECT farmer_id, COALESCE(batch_id, 0) AS batch_id, MAX(visit_date) AS latest_visit_date
            FROM monitoring_records
            GROUP BY farmer_id, COALESCE(batch_id, 0)
        ) latest ON mr.farmer_id = latest.farmer_id
            AND COALESCE(mr.batch_id, 0) = latest.batch_id
            AND mr.visit_date = latest.latest_visit_date");
    foreach ($latestSurvivalStmt->fetchAll() as $row) {
        $latestSurvivalMap[(int)$row['farmer_id'] . ':' . (int)$row['batch_id']] = (int)$row['surviving_seedlings'];
    }

    $firstMonitorStmt = $pdo->query("SELECT farmer_id, COALESCE(batch_id, 0) AS batch_id, MIN(visit_date) AS first_visit
        FROM monitoring_records
        GROUP BY farmer_id, COALESCE(batch_id, 0)");
    foreach ($firstMonitorStmt->fetchAll() as $row) {
        $firstMonitorMap[(int)$row['farmer_id'] . ':' . (int)$row['batch_id']] = $row['first_visit'];
    }

    $cumulativeDeathStmt = $pdo->query("SELECT farmer_id, COALESCE(batch_id, 0) AS batch_id,
            SUM(COALESCE(dead_seedlings, 0)) AS dead_so_far
        FROM monitoring_records
        GROUP BY farmer_id, COALESCE(batch_id, 0)");
    foreach ($cumulativeDeathStmt->fetchAll() as $row) {
        $cumulativeDeathMap[(int)$row['farmer_id'] . ':' . (int)$row['batch_id']] = (int)$row['dead_so_far'];
    }

    $batchesByFarmer = [];
    $farmerIds = array_values(array_unique(array_map('intval', array_column($schedules, 'farmer_id'))));
    if (!empty($farmerIds)) {
        $placeholders = implode(',', array_fill(0, count($farmerIds), '?'));
        $batchStmt = $pdo->prepare("
            SELECT
                fa.farmer_id,
                COALESCE(fa.batch_id, 0) AS batch_id,
                MAX(COALESCE(fb.batch_label, 'No Batch')) AS batch_label,
                MIN(COALESCE(fb.date_opened, fa.date_distributed)) AS date_opened,
                GROUP_CONCAT(fa.allocation_id ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') AS allocation_ids,
                GROUP_CONCAT(cs.seedling_name ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') AS seed_names,
                GROUP_CONCAT(COALESCE(cs.variety, '') ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') AS seed_varieties,
                GROUP_CONCAT(fa.quantity_given ORDER BY fa.date_distributed DESC, fa.allocation_id DESC SEPARATOR '|') AS seed_quantities,
                SUM(COALESCE(fa.quantity_given, 0)) AS total
            FROM farmer_allocations fa
            LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
            LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
            WHERE fa.farmer_id IN ($placeholders)
            GROUP BY fa.farmer_id, COALESCE(fa.batch_id, 0)
            ORDER BY MIN(COALESCE(fb.date_opened, fa.date_distributed)) DESC
        ");
        $batchStmt->execute($farmerIds);
        foreach ($batchStmt->fetchAll() as $batchRow) {
            $farmerId = (int)$batchRow['farmer_id'];
            $batchId = (int)$batchRow['batch_id'];
            $mapKey = $farmerId . ':' . $batchId;
            $firstVisit = $firstMonitorMap[$mapKey] ?? null;
            $distributed = $batchRow['date_opened'] ?? null;
            $eligible = batchIsMonitorable($firstVisit, $distributed);
            $batchesByFarmer[$farmerId][] = [
                'batch_id' => $batchId,
                'batch_label' => $batchRow['batch_label'] ?: 'No Batch',
                'date_opened' => $distributed,
                'allocation_ids' => $batchRow['allocation_ids'] ?? '',
                'seed_names' => $batchRow['seed_names'] ?? '',
                'seed_varieties' => $batchRow['seed_varieties'] ?? '',
                'seed_quantities' => $batchRow['seed_quantities'] ?? '',
                'total' => (int)$batchRow['total'],
                'last_surviving' => $latestSurvivalMap[$mapKey] ?? 0,
                'dead_so_far' => $cumulativeDeathMap[$mapKey] ?? 0,
                'first_monitored' => $firstVisit,
                'eligible' => $eligible,
                'visit_count' => $visitCountMap[$mapKey] ?? 0,
                'next_visit_number' => ($visitCountMap[$mapKey] ?? 0) + 1,
                'previous_visit_date' => $previousVisitMap[$mapKey]['visit_date'] ?? null,
                'previous_groups' => $previousVisitMap[$mapKey]['groups'] ?? [],
            ];
        }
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
    <title>Technician Schedules | PCA</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; background-color: #fff; -webkit-text-size-adjust: 100%; -webkit-tap-highlight-color: transparent; }
        body.modal-open { overflow: hidden; }
        h1, h2, h3, h4, h5, h6 { margin-top: 0; margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
        h1 { font-size: calc(1.375rem + 1.5vw); }
        h2 { font-size: calc(1.325rem + .9vw); }
        h3 { font-size: calc(1.3rem + .6vw); }
        h4 { font-size: calc(1.275rem + .3vw); }
        h5 { font-size: 1.25rem; }
        h6 { font-size: 1rem; }
        .h2 { font-size: calc(1.325rem + .9vw); }
        @media (min-width: 1200px) { h1 { font-size: 2.5rem; } h2, .h2 { font-size: 2rem; } h3 { font-size: 1.75rem; } h4 { font-size: 1.5rem; } }
        p { margin-top: 0; margin-bottom: 1rem; }
        ul, ol { margin-top: 0; margin-bottom: 1rem; padding-left: 2rem; }
        a { color: #0d6efd; text-decoration: underline; }
        a:hover { color: #0a58ca; }
        img, svg { vertical-align: middle; }
        label { display: inline-block; }
        button, input, select, textarea { margin: 0; font-family: inherit; font-size: inherit; line-height: inherit; }
        button { border-radius: 0; }
        textarea { resize: vertical; }
        table { border-collapse: collapse; caption-side: bottom; }
        th { text-align: left; }
        [hidden] { display: none !important; }

        .app-shell { width: 100%; padding-right: 12px; padding-left: 12px; margin-right: auto; margin-left: auto; }
        .app-row { display: flex; flex-wrap: wrap; margin-right: -12px; margin-left: -12px; }
        .app-row > * { flex-shrink: 0; width: 100%; max-width: 100%; padding-right: 12px; padding-left: 12px; }

        .row { --gx: 1.5rem; --gy: 0; display: flex; flex-wrap: wrap; margin-top: calc(-1 * var(--gy)); margin-right: calc(-.5 * var(--gx)); margin-left: calc(-.5 * var(--gx)); }
        .row > * { flex-shrink: 0; width: 100%; max-width: 100%; padding-right: calc(var(--gx) * .5); padding-left: calc(var(--gx) * .5); margin-top: var(--gy); }
        .g-2 { --gx: .5rem; --gy: .5rem; }
        .g-3 { --gx: 1rem; --gy: 1rem; }
        .g-4 { --gx: 1.5rem; --gy: 1.5rem; }
        .col-1 { flex: 0 0 auto; width: 8.333333%; }
        .col-2 { flex: 0 0 auto; width: 16.666667%; }
        .col-3 { flex: 0 0 auto; width: 25%; }
        .col-4 { flex: 0 0 auto; width: 33.333333%; }
        .col-5 { flex: 0 0 auto; width: 41.666667%; }
        .col-6 { flex: 0 0 auto; width: 50%; }
        .col-7 { flex: 0 0 auto; width: 58.333333%; }
        .col-8 { flex: 0 0 auto; width: 66.666667%; }
        .col-9 { flex: 0 0 auto; width: 75%; }
        .col-10 { flex: 0 0 auto; width: 83.333333%; }
        .col-11 { flex: 0 0 auto; width: 91.666667%; }
        .col-12 { flex: 0 0 auto; width: 100%; }
        @media (min-width: 576px) {
            .col-sm-1 { flex: 0 0 auto; width: 8.333333%; }
            .col-sm-2 { flex: 0 0 auto; width: 16.666667%; }
            .col-sm-3 { flex: 0 0 auto; width: 25%; }
            .col-sm-4 { flex: 0 0 auto; width: 33.333333%; }
            .col-sm-5 { flex: 0 0 auto; width: 41.666667%; }
            .col-sm-6 { flex: 0 0 auto; width: 50%; }
            .col-sm-7 { flex: 0 0 auto; width: 58.333333%; }
            .col-sm-8 { flex: 0 0 auto; width: 66.666667%; }
            .col-sm-9 { flex: 0 0 auto; width: 75%; }
            .col-sm-10 { flex: 0 0 auto; width: 83.333333%; }
            .col-sm-11 { flex: 0 0 auto; width: 91.666667%; }
            .col-sm-12 { flex: 0 0 auto; width: 100%; }
        }
        @media (min-width: 768px) {
            .col-md-1 { flex: 0 0 auto; width: 8.333333%; }
            .col-md-2 { flex: 0 0 auto; width: 16.666667%; }
            .col-md-3 { flex: 0 0 auto; width: 25%; }
            .col-md-4 { flex: 0 0 auto; width: 33.333333%; }
            .col-md-5 { flex: 0 0 auto; width: 41.666667%; }
            .col-md-6 { flex: 0 0 auto; width: 50%; }
            .col-md-7 { flex: 0 0 auto; width: 58.333333%; }
            .col-md-8 { flex: 0 0 auto; width: 66.666667%; }
            .col-md-9 { flex: 0 0 auto; width: 75%; }
            .col-md-10 { flex: 0 0 auto; width: 83.333333%; }
            .col-md-11 { flex: 0 0 auto; width: 91.666667%; }
            .col-md-12 { flex: 0 0 auto; width: 100%; }
        }
        @media (min-width: 992px) {
            .col-lg-1 { flex: 0 0 auto; width: 8.333333%; }
            .col-lg-2 { flex: 0 0 auto; width: 16.666667%; }
            .col-lg-3 { flex: 0 0 auto; width: 25%; }
            .col-lg-4 { flex: 0 0 auto; width: 33.333333%; }
            .col-lg-5 { flex: 0 0 auto; width: 41.666667%; }
            .col-lg-6 { flex: 0 0 auto; width: 50%; }
            .col-lg-7 { flex: 0 0 auto; width: 58.333333%; }
            .col-lg-8 { flex: 0 0 auto; width: 66.666667%; }
            .col-lg-9 { flex: 0 0 auto; width: 75%; }
            .col-lg-10 { flex: 0 0 auto; width: 83.333333%; }
            .col-lg-11 { flex: 0 0 auto; width: 91.666667%; }
            .col-lg-12 { flex: 0 0 auto; width: 100%; }
        }

        .small { font-size: .875em; }
        .fs-4 { font-size: calc(1.275rem + .3vw); }
        @media (min-width: 1200px) { .fs-4 { font-size: 1.5rem; } }
        .fw-bold { font-weight: 700 !important; }
        .fw-semibold { font-weight: 600 !important; }
        .text-center { text-align: center !important; }
        .text-end { text-align: right !important; }
        .text-uppercase { text-transform: uppercase !important; }
        .text-decoration-none { text-decoration: none !important; }
        .text-white { color: #fff !important; }
        .text-dark { color: #212529 !important; }
        .text-muted { color: rgba(33, 37, 41, .75) !important; }
        .text-secondary { color: #6c757d !important; }
        .text-success { color: #198754 !important; }
        .text-success-emphasis { color: #0a3622 !important; }
        .text-warning { color: #ffc107 !important; }
        .text-danger { color: #dc3545 !important; }
        .bg-light { background-color: #f8f9fa !important; }
        .bg-secondary { background-color: #6c757d !important; }
        .bg-success { background-color: #198754 !important; }
        .bg-warning { background-color: #ffc107 !important; }
        .bg-success-subtle { background-color: #d1e7dd !important; }
        .bg-warning-subtle { background-color: #fff3cd !important; }
        .bg-danger-subtle { background-color: #f8d7da !important; }
        .border { border: 1px solid #dee2e6 !important; }
        .border-0 { border: 0 !important; }
        .border-top { border-top: 1px solid #dee2e6 !important; }
        .border-light { border-color: #f8f9fa !important; }
        .border-success-subtle { border-color: #a3cfbb !important; }
        .rounded { border-radius: .375rem !important; }
        .shadow-sm { box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .075) !important; }
        .d-block { display: block !important; }
        .d-flex { display: flex !important; }
        .flex-wrap { flex-wrap: wrap !important; }
        .flex-grow-1 { flex-grow: 1 !important; }
        .align-items-center { align-items: center !important; }
        .align-items-end { align-items: flex-end !important; }
        .justify-content-between { justify-content: space-between !important; }
        .gap-2 { gap: .5rem !important; }
        .min-width-0 { min-width: 0; }
        .align-middle { vertical-align: middle !important; }
        .p-0 { padding: 0 !important; }
        .p-3 { padding: 1rem !important; }
        .pt-3 { padding-top: 1rem !important; }
        .px-4 { padding-right: 1.5rem !important; padding-left: 1.5rem !important; }
        .py-4 { padding-top: 1.5rem !important; padding-bottom: 1.5rem !important; }
        .py-5 { padding-top: 3rem !important; padding-bottom: 3rem !important; }
        .mb-0 { margin-bottom: 0 !important; }
        .mb-1 { margin-bottom: .25rem !important; }
        .mb-2 { margin-bottom: .5rem !important; }
        .mb-3 { margin-bottom: 1rem !important; }
        .mb-4 { margin-bottom: 1.5rem !important; }
        .mt-1 { margin-top: .25rem !important; }
        .mt-2 { margin-top: .5rem !important; }
        .mt-3 { margin-top: 1rem !important; }
        .me-1 { margin-right: .25rem !important; }
        .me-2 { margin-right: .5rem !important; }
        .ms-1 { margin-left: .25rem !important; }
        .ms-2 { margin-left: .5rem !important; }
        .img-fluid { max-width: 100%; height: auto; }

        .btn { display: inline-block; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; text-align: center; text-decoration: none; vertical-align: middle; cursor: pointer; user-select: none; background-color: transparent; border: 1px solid transparent; border-radius: .375rem; transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out, box-shadow .15s ease-in-out; }
        .btn:disabled { pointer-events: none; opacity: .65; }
        .btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
        .btn-success { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-success:hover { color: #fff; background-color: #157347; border-color: #146c43; }
        .btn-secondary { color: #fff; background-color: #6c757d; border-color: #6c757d; }
        .btn-secondary:hover { color: #fff; background-color: #5c636a; border-color: #565e64; }
        .btn-outline-success { color: #198754; border-color: #198754; }
        .btn-outline-success:hover { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-outline-secondary { color: #6c757d; border-color: #6c757d; }
        .btn-outline-secondary:hover { color: #fff; background-color: #6c757d; border-color: #6c757d; }
        .btn-outline-danger { color: #dc3545; border-color: #dc3545; }
        .btn-outline-danger:hover { color: #fff; background-color: #dc3545; border-color: #dc3545; }
        .btn-link { color: #0d6efd; font-weight: 400; text-decoration: underline; }
        .btn-link:hover { color: #0a58ca; }
        .btn:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(25, 135, 84, .35); }
        .btn-close { box-sizing: content-box; width: 1em; height: 1em; padding: .25em; color: #000; background: transparent url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23000'%3e%3cpath d='M.293.293a1 1 0 0 1 1.414 0L8 6.586 14.293.293a1 1 0 1 1 1.414 1.414L9.414 8l6.293 6.293a1 1 0 0 1-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 0 1-1.414-1.414L6.586 8 .293 1.707a1 1 0 0 1 0-1.414z'/%3e%3c/svg%3e") center / 1em auto no-repeat; border: 0; border-radius: .375rem; opacity: .5; cursor: pointer; }
        .btn-close:hover { opacity: .75; }
        .btn-close-white { filter: invert(1) grayscale(100%) brightness(200%); }

        .card { position: relative; display: flex; flex-direction: column; min-width: 0; word-wrap: break-word; background-color: #fff; background-clip: border-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .375rem; }
        .card-body { flex: 1 1 auto; padding: 1rem; }
        .badge { display: inline-block; padding: .35em .65em; font-size: .75em; font-weight: 700; line-height: 1; color: #fff; text-align: center; white-space: nowrap; vertical-align: baseline; border-radius: .375rem; }
        .badge:empty { display: none; }
        .alert { position: relative; padding: 1rem; margin-bottom: 1rem; border: 1px solid transparent; border-radius: .375rem; }
        .alert-danger { color: #58151c; background-color: #f8d7da; border-color: #f1aeb5; }
        .spinner-border { display: inline-block; width: 2rem; height: 2rem; vertical-align: -.125em; border: .25em solid currentcolor; border-right-color: transparent; border-radius: 50%; animation: spinner-border .75s linear infinite; }
        .spinner-border-sm { width: 1rem; height: 1rem; border-width: .2em; }
        @keyframes spinner-border { to { transform: rotate(360deg); } }

        .form-control, .form-select { display: block; width: 100%; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; background-color: #fff; background-clip: padding-box; border: 1px solid #ced4da; border-radius: .375rem; appearance: none; transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out; }
        .form-control:focus, .form-select:focus { outline: 0; }
        .form-control::placeholder { color: rgba(33, 37, 41, .75); opacity: 1; }
        .form-control:disabled, .form-select:disabled { background-color: #e9ecef; }
        .form-control[type="file"] { padding: .375rem .75rem; line-height: 1.5; }
        textarea.form-control { min-height: calc(1.5em + .75rem + 2px); }
        .form-select { padding-right: 2.25rem; background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e"); background-repeat: no-repeat; background-position: right .75rem center; background-size: 16px 12px; }
        .form-check { display: block; min-height: 1.5rem; padding-left: 1.5em; margin-bottom: .125rem; }
        .form-check .form-check-input { float: left; margin-left: -1.5em; }
        .form-check-input { width: 1em; height: 1em; margin-top: .25em; vertical-align: top; accent-color: #198754; }
        .form-check-label { display: inline; }

        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .table { width: 100%; margin-bottom: 1rem; color: #212529; vertical-align: top; }
        .table > :not(caption) > * > * { padding: .5rem; border-bottom: 1px solid #dee2e6; }
        .table > thead { vertical-align: bottom; }
        .table-sm > :not(caption) > * > * { padding: .25rem; }
        .table-striped > tbody > tr:nth-of-type(odd) > * { background-color: rgba(0, 0, 0, .05); }

        .fade { transition: opacity .15s linear; }
        .fade:not(.show) { opacity: 0; }
        .modal { position: fixed; top: 0; left: 0; z-index: 1055; display: none; width: 100%; height: 100%; overflow-x: hidden; overflow-y: auto; outline: 0; }
        .modal-dialog { position: relative; width: auto; margin: .5rem; pointer-events: none; }
        .modal.fade .modal-dialog { transition: transform .3s ease-out; transform: translate(0, -50px); }
        .modal.show .modal-dialog { transform: none; }
        .modal-dialog-centered { display: flex; align-items: center; min-height: calc(100% - 1rem); }
        .modal-dialog-scrollable { height: calc(100% - 1rem); }
        .modal-dialog-scrollable .modal-content { max-height: 100%; overflow: hidden; }
        .modal-dialog-scrollable .modal-body { overflow-y: auto; }
        .modal-content { position: relative; display: flex; flex-direction: column; width: 100%; pointer-events: auto; background-color: #fff; background-clip: padding-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .5rem; outline: 0; }
        .modal-backdrop { position: fixed; top: 0; left: 0; z-index: 1050; width: 100vw; height: 100vh; background-color: #000; }
        .modal-backdrop.fade { opacity: 0; }
        .modal-backdrop.show { opacity: .5; }
        .modal-header { display: flex; flex-shrink: 0; align-items: center; padding: 1rem; border-bottom: 1px solid #dee2e6; border-radius: calc(.5rem - 1px) calc(.5rem - 1px) 0 0; }
        .modal-header .btn-close { margin: -.5rem -.5rem -.5rem auto; }
        .modal-title { margin-bottom: 0; line-height: 1.5; }
        .modal-body { position: relative; flex: 1 1 auto; padding: 1rem; }
        .modal-footer { display: flex; flex-wrap: wrap; flex-shrink: 0; align-items: center; justify-content: flex-end; gap: .5rem; padding: .75rem; border-top: 1px solid #dee2e6; border-radius: 0 0 calc(.5rem - 1px) calc(.5rem - 1px); }
        @media (min-width: 576px) {
            .modal-dialog { max-width: 500px; margin: 1.75rem auto; }
            .modal-dialog-centered { min-height: calc(100% - 3.5rem); }
            .modal-dialog-scrollable { height: calc(100% - 3.5rem); }
        }
        @media (min-width: 768px) {
            .modal-lg { max-width: 700px; }
            .modal-xl { max-width: 720px; }
        }
        @media (min-width: 992px) {
            .modal-lg { max-width: 800px; }
            .modal-xl { max-width: 900px; }
        }
        @media (min-width: 1200px) { .modal-xl { max-width: 1140px; } }
    </style>
    <link rel="stylesheet" href="technician_dashboard.css">
    <style>
        .date-badge { flex-shrink: 0; min-width: 65px; text-align: center; background: #d8f3dc; color: #1b4332; border-radius: 10px; padding: 10px; border: 1px solid #eee; }
        .seed-badge { margin-right: 4px; margin-bottom: 4px; display: inline-block; }
        .bg-seed-info{ background: #d8f3dc; color: #1b4332; }
        .photo-upload-alive { border-color: #198754 !important; background: #f6fbf8; }
        .photo-upload-dead { border-color: #dc3545 !important; background: #fdf6f6; }
        .image-preview-container { display: grid; grid-template-columns: repeat(auto-fill, minmax(100px, 1fr)); gap: 8px; margin-top: 10px; }
        .image-preview-item { position: relative; border: 2px solid #dee2e6; border-radius: 6px; overflow: hidden; background: #f8f9fa; }
        .image-preview-item img { width: 100%; height: 100px; object-fit: cover; }
        .image-remove-btn { position: absolute; top: 2px; right: 2px; background: rgba(220, 53, 69, 0.9); color: white; border: none; border-radius: 50%; width: 24px; height: 24px; padding: 0; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 11px; }
        .image-remove-btn:hover { background: rgba(220, 53, 69, 1); }
        .modal-header { border-bottom: 2px solid #28a745; }
        .form-label { font-weight: 500; color: #333; margin-bottom: 6px; }
        .form-control:focus, .form-select:focus { border-color: #28a745; box-shadow: 0 0 0 0.2rem rgba(40, 167, 69, 0.25); }
        .btn-outline-success:hover { background-color: #198754; border-color: rgba(40, 167, 69, 0.5); color: white; }
        .btn-success:focus { box-shadow: 0 0 0 0.25rem rgba(40, 167, 69, 0.5); }
        .success-modal-icon { font-size: 3rem; margin-bottom: 1rem; }
        .search-wrapper { position: relative; }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #6c757d; }
        .search-input { padding-left: 45px; border-radius: 10px; border: 1px solid #dee2e6; height: 50px; }
        .schedule-card-body {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
            width: 100%;
        }
        .schedule-card-main {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex: 1 1 540px;
            min-width: 0;
        }
        .schedule-card-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.75rem;
            flex-wrap: wrap;
            margin-left: auto;
        }
        .schedule-card-actions .btn {
            white-space: nowrap;
        }

        .nav-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            margin-left: 4px;
            position: relative;
            top: -9px;
            background: #e41e3f !important;
            color: #fff !important;
            font-size: 11px;
            font-weight: 700;
            line-height: 1;
            border-radius: 999px;
            border: 2px solid #e41e3f;
            box-shadow: none;
        }

        .main-content { min-width: 0; }

        .schedule-page-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; margin-bottom: 1.5rem; }
        .schedule-page-header h1 { margin: 0; min-width: 0; overflow-wrap: anywhere; }

        .schedule-toolbar { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; align-items: end; margin-bottom: 1.5rem; }
        .schedule-search { min-width: 0; }
        .search-input { width: 100%; }
        .schedule-filter-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .75rem; align-items: end; margin: 0; }
        .filter-field { min-width: 0; }
        .filter-field .form-control, .filter-field .form-select { width: 100%; }
        .filter-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
        @media (min-width: 992px) {
            .schedule-toolbar { grid-template-columns: minmax(0, 5fr) minmax(0, 7fr); }
        }
        .schedule-list { display: flex; flex-direction: column; gap: 1.5rem; }
        .schedule-card-wrapper { min-width: 0; }
        .calendar-card { width: 100%; }
        .schedule-card-body { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; width: 100%; }
        .schedule-card-main { display: flex; align-items: center; gap: 1rem; flex: 1 1 320px; min-width: 0; }
        .schedule-card-main > .flex-grow-1 { min-width: 0; }
        .schedule-card-main p, .schedule-card-main h5, .schedule-farmer-name { overflow-wrap: anywhere; }
        .schedule-farmer-name { text-align: left; white-space: normal; }
        .schedule-card-main .badge { white-space: normal; text-align: left; line-height: 1.25; margin-bottom: .25rem; }
        .schedule-card-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .75rem; margin-left: auto; }
        .schedule-card-actions .btn { white-space: nowrap; }
        .schedule-empty { padding: 3rem 0; text-align: center; }

        @media (max-width: 991.98px) {
            .schedule-card-actions { flex: 1 1 100%; margin-left: 0; justify-content: flex-start; }
            .schedule-card-actions .btn { flex: 1 1 180px; }
        }
        .modal-header .modal-title { min-width: 0; overflow-wrap: anywhere; }
        .table-responsive > .table { min-width: 480px; }
        #monitoringReportContainer { overflow-x: auto; }
        #monitoringReportContainer img { max-width: 100%; height: auto; }
        #monitoringReportContainer table { max-width: 100%; }
        @media (max-width: 767.98px) {
            .height-group-row { padding: .75rem; background: #fff; border: 1px solid #dee2e6; border-radius: .5rem; }
            .height-group-row .row > [class*="col-md-"] { width: 50%; }
            .height-group-row .row > .col-md-1 { width: 100%; }
            .height-group-row .remove-height-row { width: 100%; }
            .height-group-row .height-condition-summary { overflow-wrap: anywhere; }
            .form-control, .form-select { font-size: 16px; } 
        }

        @media (max-width: 575.98px) {
            .schedule-page-header .btn { width: 100%; }
            .schedule-filter-form { grid-template-columns: minmax(0, 1fr); }
            .filter-actions .btn { flex: 1 1 0; }
            .schedule-list { gap: 1rem; }
            .schedule-card-main { align-items: flex-start; gap: .75rem; }
            .date-badge { min-width: 54px; padding: 8px; }
            .schedule-card-actions .btn { flex: 1 1 100%; white-space: normal; }
            .modal-header { padding: .75rem .875rem; }
            .modal-body { padding: .875rem; }
            .modal-footer .btn { flex: 1 1 auto; }
        }
    </style>
</head>
<body>
    <script>
        window.PCAA_TECHNICIAN = {
            id: <?= json_encode((int)$current_tech_id); ?>,
            name: <?= json_encode($full_name, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        };
    </script>

<button class="mobile-sidebar-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" onclick="toggleSidebar()">
    <i class="bi bi-list"></i>
</button>

<div class="app-shell">
    <div class="app-row">
    <aside class="sidebar">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="brand-logo">
            <p class="brand-name">Philippine Coconut Authority</p>
        </div>

        <ul class="nav-menu">
            <p class="nav-welcome">Welcome, <?= htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php" >Dashboard</a></li>
            <li><a href="technician_farmers.php">Beneficiary List</a></li>
            <li><a href="allocate_resources.php">Allocate Seeds</a></li>
            <li><a href="technician_schedules.php" class="active">Schedules<span id="scheduleNavBadgeWrap"><?= scheduleNavBadge($pendingScheduleCount) ?></span></a></li>
            <li><a href="technician_reports.php">Reports</a></li>
            <li><a href="survival_rate.php">Survival Rate</a></li>
            <li><a href="technician_profile.php" >Profile</a></li>
            <li><a href="technician_logout.php">Log Out</a></li>
        </ul>
    </aside>

        <main class="main-content">
            <div class="page-header schedule-page-header">
                <h1 class="h2">Visit Schedules</h1>
                <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#newScheduleModal">
                    + Schedule Visit
                </button>
            </div>

            <div class="schedule-toolbar">
                <div class="schedule-search">
                    <div class="search-wrapper shadow-sm">
                        <span class="search-icon">🔍</span>
                        <input type="text" id="scheduleSearch" class="form-control search-input" placeholder="Search by beneficiary, barangay, date or notes...">
                    </div>
                </div>
                <form method="GET" action="technician_schedules.php" class="schedule-filter-form">
                    <div class="filter-field">
                        <label for="filterMunicipalitySchedule" class="form-label mb-1">Municipality</label>
                        <select id="filterMunicipalitySchedule" class="form-select">
                            <option value="">All Municipalities</option>
                            <?php foreach ($assignedMunicipalities as $muni): ?>
                                <option value="<?= htmlspecialchars($muni) ?>"><?= htmlspecialchars($muni) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label for="scheduleDateFilter" class="form-label mb-1">Schedule Date</label>
                        <input type="date" id="scheduleDateFilter" name="schedule_date" class="form-control" value="<?= htmlspecialchars($selectedScheduleDate); ?>">
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="btn btn-success">Filter</button>
                        <?php if ($selectedScheduleDate !== ''): ?>
                            <a href="technician_schedules.php" class="btn btn-outline-secondary">All</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <div class="schedule-list">
                <?php if (!empty($schedules)): ?>
                    <?php foreach ($schedules as $task): 
                        $names = explode('|', $task['seed_names'] ?? '');
                        $quants = explode('|', $task['seed_quantities'] ?? '');
                    ?>
                        <div class="schedule-card-wrapper" data-municipality="<?= htmlspecialchars($task['municipality'] ?? '') ?>">
                            <div class="card shadow-sm border-0 calendar-card">
                                <div class="card-body schedule-card-body">
                                    <div class="schedule-card-main">
                                        <div class="date-badge me-2">
                                            <div class="fw-bold fs-4"><?= date('d', strtotime($task['scheduled_date'])); ?></div>
                                            <div class="small text-uppercase"><?= date('M', strtotime($task['scheduled_date'])); ?></div>
                                        </div>
                                        
                                        <div class="flex-grow-1 min-width-0">
                                            <?php if (!empty($task['latest_monitoring_record_id'])): ?>
                                                <button type="button" class="btn btn-link p-0 mb-1 fw-bold text-dark text-decoration-none schedule-farmer-name"
                                                    data-record-id="<?= (int)$task['latest_monitoring_record_id']; ?>">
                                                    <?= htmlspecialchars($task['first_name'] . ' ' . $task['last_name']); ?>
                                                </button>
                                            <?php else: ?>
                                                <h5 class="mb-1 fw-bold"><?= htmlspecialchars($task['first_name'] . ' ' . $task['last_name']); ?></h5>
                                            <?php endif; ?>
                                            <p class="text-muted mb-0 small">📍 <?= htmlspecialchars($task['barangay']); ?> | 📝 <?= htmlspecialchars($task['task_description']); ?></p>
                                            <div class="mt-2">
                                                <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle">
                                                    <i class="bi bi-geo-alt-fill me-1"></i>
                                                    <?= htmlspecialchars($task['visit_location'] ?: 'General Area'); ?>
                                                </span>
                                                <?php $reportSubmitted = !empty($task['monitoring_completed']) || $task['visit_status'] === 'Completed'; ?>
                                                <span data-role="schedule-status-badge" class="badge <?= $task['visit_status'] === 'Completed' ? 'bg-success' : ($task['visit_status'] === 'Rescheduled' ? 'bg-secondary' : 'bg-warning text-dark'); ?> ms-1">
                                                    Schedule: <?= htmlspecialchars($task['visit_status']); ?>
                                                </span>
                                                <span data-role="report-status-badge" class="badge <?= $reportSubmitted ? 'bg-success' : 'bg-light text-dark border'; ?> ms-1">
                                                    Report: <?= $reportSubmitted ? 'Submitted' : 'Not Submitted'; ?>
                                                </span>
                                            </div>
                                            <div class="mt-2">
                                                <?php if (!empty($task['allocation_ids'])): ?>
                                                    <?php
                                                        $seedMap = [];
                                                        for ($i = 0; $i < count($names); $i++) {
                                                            $n = trim($names[$i]);
                                                            $q = (int)($quants[$i] ?? 0);
                                                            if ($n === '') continue;
                                                            if (!isset($seedMap[$n])) $seedMap[$n] = 0;
                                                            $seedMap[$n] += $q;
                                                        }
                                                        foreach ($seedMap as $sname => $sqty):
                                                    ?>
                                                        <span class="badge bg-seed-info text-dark seed-badge">
                                                            🥥 <?= htmlspecialchars($sname); ?> (<?= $sqty; ?>)
                                                        </span>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="schedule-card-actions">
                                        <?php if ($reportSubmitted || $task['visit_status'] === 'Rescheduled'): ?>
                                            <button type="button" class="btn btn-outline-secondary px-4" disabled>
                                                <?= $reportSubmitted ? 'Report Submitted' : 'Schedule archived'; ?>
                                            </button>
                                        <?php elseif (!empty($task['allocation_ids'])): ?>
                                            <?php
                                                $farmerBatches = $batchesByFarmer[(int)$task['farmer_id']] ?? [];
                                                $eligibleBatches = array_values(array_filter($farmerBatches, static function ($batch) {
                                                    return !empty($batch['eligible']);
                                                }));
                                                $batchesJson = htmlspecialchars(json_encode($farmerBatches, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                            ?>
                                            <?php
                                                $scheduledDay = date('Y-m-d', strtotime($task['scheduled_date']));
                                                $canStartVisit = ($todayDate >= $scheduledDay);
                                            ?>
                                            <?php if (!empty($eligibleBatches) && !$canStartVisit): ?>
                                            <button type="button" class="btn btn-outline-secondary px-4" disabled
                                                title="You can start this visit on <?= date('F j, Y', strtotime($scheduledDay)); ?>.">
                                                <i class="bi bi-lock-fill me-1"></i>Available <?= date('M j', strtotime($scheduledDay)); ?>
                                            </button>
                                            <?php elseif (!empty($eligibleBatches)): ?>
                                            <button type="button" class="btn btn-success px-4 start-visit-btn" 
                                                data-bs-toggle="modal" data-bs-target="#monitoringModal"
                                                data-scheduleid="<?= $task['schedule_id']; ?>"
                                                data-allocationids="<?= $task['allocation_ids']; ?>"
                                                data-farmerid="<?= $task['farmer_id']; ?>"
                                                data-farmername="<?= htmlspecialchars($task['first_name'] . ' ' . $task['last_name']); ?>"
                                                data-seednames="<?= htmlspecialchars($task['seed_names'] ?? ''); ?>"
                                                data-seedvarieties="<?= htmlspecialchars($task['seed_varieties'] ?? ''); ?>"
                                                data-seedquantities="<?= htmlspecialchars($task['seed_quantities'] ?? ''); ?>"
                                                data-allocationdates="<?= htmlspecialchars($task['allocation_dates'] ?? ''); ?>"
                                                data-allocationbatches="<?= htmlspecialchars($task['allocation_batches'] ?? ''); ?>"
                                                data-batches="<?= $batchesJson; ?>">
                                                Start Visit
                                            </button>
                                            <?php else: ?>
                                            <button type="button" class="btn btn-outline-secondary px-4" disabled title="All batches for this beneficiary have completed the 3-year monitoring period.">
                                                Monitoring complete
                                            </button>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <a href="allocate_resources.php?farmer_id=<?= $task['farmer_id']; ?>" class="btn btn-outline-success">Allocate First</a>
                                        <?php endif; ?>

                                        <?php if (!$reportSubmitted): ?>
                                            <button type="button" 
                                                class="btn btn-outline-success px-4" 
                                                data-bs-toggle="modal" data-bs-target="#rescheduleModal"
                                                data-scheduleid="<?= $task['schedule_id']; ?>"
                                                data-farmername="<?= htmlspecialchars($task['first_name'] . ' ' . $task['last_name']); ?>"
                                                data-currentdate="<?= htmlspecialchars($task['scheduled_date']); ?>"
                                                data-taskdescription="<?= htmlspecialchars($task['task_description']); ?>">
                                                Reschedule Visit
                                            </button>
                                        <?php endif; ?>

                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="schedule-empty"><p class="text-muted">No visits scheduled.</p></div>
                <?php endif; ?>
            </div>
        </main>
    </div>
</div>

<div class="modal fade" id="monitoringModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form id="monitoringForm" action="process_monitoring.php" method="POST" enctype="multipart/form-data">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">🌾 Field Monitoring Report</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <input type="hidden" name="schedule_id" id="modal_schedule_id">
                        <input type="hidden" name="allocation_id" id="modal_allocation_id">
                        <input type="hidden" name="farmer_id" id="modal_farmer_id">
                        <input type="hidden" name="total_allocated" id="modal_total_allocated">
                        <input type="hidden" name="visit_date" id="modal_visit_date">
                        <input type="hidden" name="height_breakdown_data" id="height_breakdown_data">
                        
                        <div class="col-md-12">
                            <div class="card border-light bg-light mb-3">
                                <div class="card-body">
                                    <h6 class="text-muted mb-2">👨‍🌾 Beneficiary Information</h6>
                                    <p class="mb-1"><small class="text-muted">Beneficiary:</small> <span id="display_farmer_name" class="fw-bold text-dark"></span></p>
                                    <p class="mb-0"><small class="text-muted">Allocated Total:</small> <span id="display_total" class="fw-bold text-dark"></span></p>
                                                    <button type="button" id="viewAllocationsButton" class="btn btn-sm btn-outline-success mt-2"
                                                        data-bs-toggle="modal" data-bs-target="#allocationDetailsModal">
                                        <i class="bi bi-list-ul me-1"></i> View All Allocations
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <label class="form-label">Coconut Seedling Batch</label>
                            <select name="batch_id" id="modal_batch_id" class="form-select" required>
                                <option value="">Select a batch to monitor...</option>
                            </select>
                            <small id="monitoringBatchHint" class="text-muted">Only batches still within the 3-year monitoring period can be selected.</small>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Died Seedlings</label>
                            <input type="number" name="dead" id="input_died" class="form-control" min="0" step="1" value="0" placeholder="0">
                            <small class="text-muted">Leave at 0 if no seedlings died. <span id="diedLimitText" class="fw-semibold"></span></small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Surviving Seedlings</label>
                            <input type="number" name="surviving" id="input_surviving" class="form-control bg-light" readonly min="0">
                            <small class="text-muted">Allocated total minus all recorded deaths.</small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Survival Rate (%)</label>
                            <input type="text" id="display_rate" class="form-control bg-light" readonly>
                            <input type="hidden" name="survival_rate" id="hidden_rate">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Available for Height Groups</label>
                            <input type="text" id="display_available" class="form-control bg-light" readonly value="0">
                            <small class="text-muted">The grouped seedlings cannot exceed this.</small>
                        </div>

                        <div id="deathReasonsWrap" style="display: contents;">
                            <?php $dr_prefix = 'dr'; include __DIR__ . '/_death_reasons_field.php'; ?>
                        </div>

                        <div class="col-md-12">
                            <!-- <label class="form-label">Height Breakdown</label> -->
                            <div class="border rounded p-3 bg-light">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <small class="text-muted">Add one or more height group</small>
                                    <button type="button" id="addHeightGroupBtn" class="btn btn-sm btn-outline-success">+ Add Group</button>
                                </div>
                                <div id="heightBreakdownContainer"></div>

                            </div>
                            <input type="hidden" name="height" id="input_height" value="">
                        </div>

                        <div class="col-md-12">
                            <label class="form-label">Field Notes</label>
                            <textarea name="notes" class="form-control" rows="2" placeholder="Observations, pests, soil moisture, irrigation..."></textarea>
                        </div>

                        <div class="col-md-12" id="alivePhotoBox">
                            <div class="border rounded p-3 photo-upload-box photo-upload-alive">
                                <label class="form-label fw-semibold text-success">Alive Seedlings Photos</label>
                                <input type="file" name="alive_seedling_images[]" id="imageInput" class="form-control" accept="image/*" multiple>
                                <small class="text-muted d-block mt-1">JPG, PNG, GIF, WebP | Max 10MB per image</small>
                                <div id="imagePreviewContainer" class="image-preview-container"></div>
                            </div>
                        </div>

                        <div class="col-md-12 d-none" id="deadPhotoBox">
                            <div class="border rounded p-3 photo-upload-box photo-upload-dead">
                                <label class="form-label fw-semibold text-danger">Dead Seedlings Photos</label>
                                <input type="file" name="dead_seedling_images[]" id="deadImageInput" class="form-control" accept="image/*" multiple disabled>
                                <small class="text-muted d-block mt-1">Shown when Died Seedlings is more than 0 | JPG, PNG, GIF, WebP | Max 10MB per image</small>
                                <div id="deadImagePreviewContainer" class="image-preview-container"></div>
                            </div>
                        </div>

                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">✅ Submit Report</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="allocationDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="bi bi-list-ul me-2"></i>Allocation Details</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3"><small class="text-muted">Beneficiary:</small> <strong id="allocationDetailsFarmer"></strong></p>
                <div class="table-responsive">
                    <table class="table table-sm table-striped align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Batch</th>
                                <th>Date Distributed</th>
                                <th>Seedling</th>
                                <th>Variety</th>
                                <th class="text-end">Quantity</th>
                            </tr>
                        </thead>
                        <tbody id="allocationDetailsBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="newScheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form id="newScheduleForm" action="process_schedule_status.php" method="POST">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">🗓️ Schedule New Visit</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="new_status" value="Create Schedule">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Municipality</label>
                            <select name="municipality" id="new_schedule_municipality" class="form-select" required>
                                <option value="">Select municipality...</option>
                                <?php foreach ($assignedMunicipalities as $municipality): ?>
                                    <option value="<?= htmlspecialchars($municipality); ?>"><?= htmlspecialchars($municipality); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Barangay</label>
                            <select id="new_schedule_barangay" class="form-select" disabled>
                                <option value="">Select municipality first...</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Visit Date</label>
                            <input type="date" name="new_date" id="new_schedule_date" class="form-control" required>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Beneficiaries</label>
                            <div id="farmerSelectionContainer" class="border rounded p-3 bg-light" style="display:none; max-height: 220px; overflow-y: auto;">
                                <div class="small text-muted mb-2">Choose one or more beneficiaries for this municipality.</div>
                            </div>
                            <small class="text-muted">Select a municipality first to show the beneficiaries assigned to it.</small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Visit Notes</label>
                            <textarea name="task_description" id="new_schedule_description" class="form-control" rows="3" placeholder="Mention purpose of visit, follow-up items, or special instructions..."></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">Save Visit</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="rescheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form id="rescheduleForm" action="process_schedule_status.php" method="POST">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">🔁 Reschedule Visit</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="schedule_id" id="reschedule_schedule_id">
                    <input type="hidden" name="new_status" value="Pending Reschedule">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <div class="card border-light bg-light mb-3">
                                <div class="card-body">
                                    <h6 class="text-muted mb-2">👨‍🌾 Beneficiary</h6>
                                    <p id="reschedule_farmer_name" class="fw-bold text-dark"></p>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">New Visit Date</label>
                            <input type="date" name="new_date" id="reschedule_new_date" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Reason</label>
                            <input type="text" name="reschedule_reason" id="reschedule_reason_input" class="form-control" placeholder="Optional note (e.g., beneficiary requested)">
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">Save Reschedule</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="farmerReportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md">
        <form id="farmerReportForm" action="process_schedule_status.php" method="POST">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">📝 Allow Beneficiary to Submit Report?</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="schedule_id" id="farmerreport_schedule_id">
                    <input type="hidden" name="new_status" value="In_Progress_Farmer_Report">
                    <p class="mb-2">Are you sure you want to let the beneficiary submit the report instead?</p>
                    <p class="fw-bold" id="farmerreport_farmer_name"></p>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">No, I don't</button>
                    <button type="submit" class="btn btn-success">Yes, I do</button>
                </div>
            </div>
        </form>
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

<div class="modal fade" id="monitoringReportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title">Monitoring Report</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="monitoringReportContainer">
                <div class="text-center text-muted py-4">Loading monitoring report...</div>
            </div>
        </div>
    </div>
</div>

<script src="../assets/js/bootstrap.bundle.min.js"></script>
<script>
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

window.addEventListener('resize', () => {
    if (window.innerWidth >= 992) {
        document.querySelector('.sidebar')?.classList.remove('show');
        document.querySelector('.mobile-sidebar-toggle')?.setAttribute('aria-expanded', 'false');
    }
});

const monitoringForm = document.getElementById('monitoringForm');
const modal = document.getElementById('monitoringModal');
const imageInput = document.getElementById('imageInput');
const imagePreviewContainer = document.getElementById('imagePreviewContainer');
const deadImageInput = document.getElementById('deadImageInput');
const deadImagePreviewContainer = document.getElementById('deadImagePreviewContainer');
const deadPhotoBox = document.getElementById('deadPhotoBox');
const heightBreakdownContainer = document.getElementById('heightBreakdownContainer');
const averageHeightDisplay = document.getElementById('averageHeightDisplay');
const heightHiddenInput = document.getElementById('input_height');
const addHeightGroupBtn = document.getElementById('addHeightGroupBtn');
let selectedFiles = [];
let deadSelectedFiles = [];
let currentMonitoringBaseTotal = 0;
let currentMonitoringBatches = [];
let currentMonitoringDeadSoFar = 0;
let currentMonitoringIsFirstVisit = true;

function formatBatchDate(value) {
    if (!value) return '';
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) return value;
    return parsed.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

function resetMonitoringDeathReasons() {
    const drBox = document.getElementById('dr_box');
    if (drBox && typeof drBox._resetDeathReasons === 'function') {
        drBox._resetDeathReasons();
    }
    validateDeathCauseBreakdown();
}

function validateDeathCauseBreakdown() {
    const drBox = document.getElementById('dr_box');
    if (!drBox || typeof drBox._validateDeathReasons !== 'function') {
        return true;
    }
    const died = Math.max(0, parseInt(document.getElementById('input_died')?.value || '0', 10) || 0);

    const wrap = document.getElementById('deathReasonsWrap');
    const noDeaths = died === 0;
    if (wrap) {
        wrap.classList.toggle('d-none', noDeaths);
        wrap.querySelectorAll('input, select, textarea, button').forEach(el => { el.disabled = noDeaths; });
    }
    if (noDeaths) {
        if (document.querySelector('#dr_rows .dr-reason')) {
            drBox._resetDeathReasons();
            if (wrap) wrap.querySelectorAll('input, select, textarea, button').forEach(el => { el.disabled = true; });
        }
        return true;
    }
    enforceDeathCauseLimits(died);
    return drBox._validateDeathReasons(died);
}

function enforceDeathCauseLimits(died, editedInput) {
    const qtyInputs = Array.from(document.querySelectorAll('#dr_rows .dr-qty'));
    if (!qtyInputs.length) {
        updateDeathCauseRemaining(died, 0);
        return;
    }
    const valueOf = el => Math.max(0, parseInt(el.value || '0', 10) || 0);

    if (editedInput && qtyInputs.includes(editedInput)) {
        const others = qtyInputs.filter(el => el !== editedInput).reduce((sum, el) => sum + valueOf(el), 0);
        const cap = Math.max(0, died - others);
        if (valueOf(editedInput) > cap) editedInput.value = cap;
    } else {
        let running = 0;
        qtyInputs.forEach(el => {
            const cap = Math.max(0, died - running);
            if (valueOf(el) > cap) el.value = cap;
            running += valueOf(el);
        });
    }

    const total = qtyInputs.reduce((sum, el) => sum + valueOf(el), 0);
    qtyInputs.forEach(el => {
        const maxForLine = Math.max(0, died - (total - valueOf(el)));
        el.max = maxForLine;
        el.setAttribute('max', maxForLine);
    });
    updateDeathCauseRemaining(died, total);
}

function updateDeathCauseRemaining(died, total) {
    const rows = document.getElementById('dr_rows');
    if (!rows) return;
    let hint = document.getElementById('drRemainingHint');
    if (!hint) {
        hint = document.createElement('div');
        hint.id = 'drRemainingHint';
        hint.className = 'small text-muted mt-1';
        rows.insertAdjacentElement('afterend', hint);
    }
    const remaining = Math.max(0, died - total);
    hint.textContent = `Causes assigned: ${total} of ${died} died seedlings (${remaining} left to assign).`;
}

document.addEventListener('input', function (event) {
    const target = event.target;
    if (target && target.classList && target.classList.contains('dr-qty') && target.closest('#dr_rows')) {
        const died = Math.max(0, parseInt(document.getElementById('input_died')?.value || '0', 10) || 0);
        enforceDeathCauseLimits(died, target);
    }
});
document.addEventListener('click', function (event) {
    if (event.target.closest && event.target.closest('#dr_box')) {
        setTimeout(() => validateDeathCauseBreakdown(), 0);
    }
});

function recalculateMonitoringAvailability() {
    const total = Math.max(0, parseInt(document.getElementById('modal_total_allocated')?.value || '0', 10) || 0);
    const diedInput = document.getElementById('input_died');
    const diedCeiling = Math.max(0, total - currentMonitoringDeadSoFar);
    let died = Math.max(0, parseInt(diedInput?.value || '0', 10) || 0);
    if (diedInput) {
        diedInput.max = diedCeiling;
        diedInput.setAttribute('max', diedCeiling);
    }
    const limitText = document.getElementById('diedLimitText');
    if (limitText) {
        limitText.textContent = total > 0 ? `Maximum: ${diedCeiling} (seedlings still standing).` : '';
    }
    if (died > diedCeiling) {
        died = diedCeiling;
        if (diedInput) diedInput.value = died;
    }

    const surviving = Math.max(0, total - currentMonitoringDeadSoFar - died);
    const monitored = surviving + died;
    const rate = monitored > 0 ? (surviving / monitored) * 100 : 0;

    currentMonitoringBaseTotal = surviving;

    const survivingInput = document.getElementById('input_surviving');
    if (survivingInput) survivingInput.value = surviving;

    const availableEl = document.getElementById('display_available');
    if (availableEl) availableEl.value = surviving;

    document.getElementById('display_rate').value = monitored > 0 ? rate.toFixed(2) + '%' : '0.00%';
    document.getElementById('hidden_rate').value = monitored > 0 ? rate.toFixed(2) : '0.00';

    applyGroupQuantityLimits();

    if (typeof validateDeathCauseBreakdown === 'function') {
        validateDeathCauseBreakdown();
    }
    return surviving;
}
function applyGroupQuantityLimits() {
    const limit = Math.max(0, currentMonitoringBaseTotal || 0);
    const qtyInputs = Array.from(document.querySelectorAll('.height-qty'));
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

function applySelectedMonitoringBatch() {
    const batchSelect = document.getElementById('modal_batch_id');
    const submitBtn = monitoringForm ? monitoringForm.querySelector('button[type="submit"]') : null;
    const hint = document.getElementById('monitoringBatchHint');
    const selectedOption = batchSelect ? batchSelect.options[batchSelect.selectedIndex] : null;
    const selectedBatch = selectedOption && selectedOption.dataset.batch
        ? JSON.parse(selectedOption.dataset.batch)
        : null;

    if (!selectedBatch) {
        currentMonitoringBaseTotal = 0;
        currentMonitoringDeadSoFar = 0;
        currentMonitoringIsFirstVisit = true;
        document.getElementById('modal_allocation_id').value = '';
        document.getElementById('modal_total_allocated').value = '0';
        document.getElementById('display_total').innerText = '0';
        document.getElementById('input_died').value = '0';
        updateDeadPhotoBox();
        document.getElementById('input_surviving').value = '0';
        document.getElementById('display_available').value = '0';
        document.getElementById('display_rate').value = '0.00%';
        document.getElementById('hidden_rate').value = '0.00';
        resetMonitoringDeathReasons();
        const clearedVisit = document.getElementById('monitoringVisitNumber');
        if (clearedVisit) clearedVisit.textContent = '';
        if (submitBtn) submitBtn.disabled = true;
        populateHeightBreakdown('', '', 0, null);
        return;
    }

    const totalAllocated = parseInt(selectedBatch.total || '0', 10) || 0;
    const allocationIds = String(selectedBatch.allocation_ids || '').split('|').filter(Boolean);

    currentMonitoringDeadSoFar = Math.min(
        Math.max(0, parseInt(selectedBatch.dead_so_far || '0', 10) || 0),
        totalAllocated
    );
    currentMonitoringIsFirstVisit = (parseInt(selectedBatch.next_visit_number || '1', 10) || 1) <= 1;

    document.getElementById('modal_allocation_id').value = allocationIds[0] || '';
    document.getElementById('modal_total_allocated').value = totalAllocated;
    document.getElementById('display_total').innerText = totalAllocated;
    document.getElementById('input_died').value = 0;
    updateDeadPhotoBox();
    document.getElementById('input_died').max = Math.max(0, totalAllocated - currentMonitoringDeadSoFar);
    document.getElementById('input_died').setAttribute('max', Math.max(0, totalAllocated - currentMonitoringDeadSoFar));
    resetMonitoringDeathReasons();
    monitoringForm.dataset.seedNames = selectedBatch.seed_names || '';
    monitoringForm.dataset.seedQuantities = selectedBatch.seed_quantities || '';
    if (submitBtn) submitBtn.disabled = false;

    const nextVisitNumber = parseInt(selectedBatch.next_visit_number || '1', 10) || 1;
    const visitNumberEl = document.getElementById('monitoringVisitNumber');
    if (visitNumberEl) visitNumberEl.textContent = `Visit ${nextVisitNumber}`;

    const previousGroups = Array.isArray(selectedBatch.previous_groups) ? selectedBatch.previous_groups : [];
    const previousDate = formatBatchDate(selectedBatch.previous_visit_date);

    if (hint) {
        if (previousGroups.length > 0) {
            hint.textContent = `Recording Visit ${nextVisitNumber}. The groups and heights below are carried over from ${previousDate ? 'Visit ' + (nextVisitNumber - 1) + ' on ' + previousDate : 'your last visit'}; enter this visit's measurements.`;
        } else if (currentMonitoringIsFirstVisit) {
            hint.textContent = selectedBatch.first_monitored
                ? `This is the first recorded visit for this batch. Monitoring since ${formatBatchDate(selectedBatch.first_monitored)}.`
                : 'This is the first recorded visit for this batch. Only batches within the 3-year monitoring period can be selected.';
        } else {
            hint.textContent = `Recording Visit ${nextVisitNumber}. The last visit recorded no height groups, so describe this visit's seedlings from scratch.`;
        }
    }

    const available = recalculateMonitoringAvailability();
    populateHeightBreakdown(
        monitoringForm.dataset.seedNames,
        monitoringForm.dataset.seedQuantities,
        available,
        previousGroups,
        !currentMonitoringIsFirstVisit
    );
}

function populateMonitoringBatches(batches) {
    const batchSelect = document.getElementById('modal_batch_id');
    const hint = document.getElementById('monitoringBatchHint');
    const submitBtn = monitoringForm ? monitoringForm.querySelector('button[type="submit"]') : null;
    if (!batchSelect) return;

    currentMonitoringBatches = Array.isArray(batches) ? batches : [];
    const eligible = currentMonitoringBatches.filter(batch => batch && batch.eligible);
    batchSelect.innerHTML = '';

    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = eligible.length ? 'Select a batch to monitor...' : 'No batches available for monitoring';
    batchSelect.appendChild(placeholder);

    eligible.forEach(batch => {
        const option = document.createElement('option');
        option.value = String(batch.batch_id);
        const distributed = formatBatchDate(batch.date_opened);
        option.textContent = `${batch.batch_label} — ${batch.total} seedlings${distributed ? ' (distributed ' + distributed + ')' : ''}`;
        option.dataset.batch = JSON.stringify(batch);
        batchSelect.appendChild(option);
    });

    if (eligible.length >= 1) {
        batchSelect.value = String(eligible[0].batch_id);
    }

    if (hint) {
        const hiddenCount = currentMonitoringBatches.length - eligible.length;
        hint.textContent = hiddenCount > 0
            ? `${hiddenCount} batch${hiddenCount === 1 ? '' : 'es'} hidden because the 3-year monitoring period has ended.`
            : 'Only batches still within the 3-year monitoring period can be selected.';
    }

    if (submitBtn) submitBtn.disabled = eligible.length === 0;
    applySelectedMonitoringBatch();
}

if (modal) {
    modal.addEventListener('show.bs.modal', function (event) {
        const btn = event.relatedTarget;
        if(!btn) return; 

        monitoringForm.reset();
        selectedFiles = [];
        imagePreviewContainer.innerHTML = '';
        if (imageInput) imageInput.value = '';
        deadSelectedFiles = [];
        if (deadImagePreviewContainer) deadImagePreviewContainer.innerHTML = '';
        if (deadImageInput) deadImageInput.value = '';
        updateDeadPhotoBox();

        document.getElementById('modal_schedule_id').value = btn.getAttribute('data-scheduleid');
        document.getElementById('modal_farmer_id').value = btn.getAttribute('data-farmerid');
        document.getElementById('display_farmer_name').innerText = btn.getAttribute('data-farmername');
        const viewAllocationsButton = document.getElementById('viewAllocationsButton');
        if (viewAllocationsButton) {
            viewAllocationsButton.dataset.farmername = btn.getAttribute('data-farmername') || '';
            viewAllocationsButton.dataset.allocationids = btn.getAttribute('data-allocationids') || '';
            viewAllocationsButton.dataset.seednames = btn.getAttribute('data-seednames') || '';
            viewAllocationsButton.dataset.seedvarieties = btn.getAttribute('data-seedvarieties') || '';
            viewAllocationsButton.dataset.seedquantities = btn.getAttribute('data-seedquantities') || '';
            viewAllocationsButton.dataset.allocationdates = btn.getAttribute('data-allocationdates') || '';
            viewAllocationsButton.dataset.allocationbatches = btn.getAttribute('data-allocationbatches') || '';
        }

        let batches = [];
        try {
            batches = JSON.parse(btn.getAttribute('data-batches') || '[]');
        } catch (e) {
            batches = [];
        }
        populateMonitoringBatches(batches);
    });
}

const batchSelectInput = document.getElementById('modal_batch_id');
if (batchSelectInput) {
    batchSelectInput.addEventListener('change', applySelectedMonitoringBatch);
}

let resumeMonitoringAfterAllocations = false;
const viewAllocationsBtn = document.getElementById('viewAllocationsButton');
if (viewAllocationsBtn) {
    viewAllocationsBtn.addEventListener('click', () => { resumeMonitoringAfterAllocations = true; });
}

const allocationDetailsModal = document.getElementById('allocationDetailsModal');
if (allocationDetailsModal) {
    allocationDetailsModal.addEventListener('hidden.bs.modal', function () {
        if (!resumeMonitoringAfterAllocations) return;
        resumeMonitoringAfterAllocations = false;
        if (modal) bootstrap.Modal.getOrCreateInstance(modal).show();
    });
    allocationDetailsModal.addEventListener('show.bs.modal', function (event) {
        const btn = event.relatedTarget;
        if (!btn) return;

        const allocationIds = (btn.dataset.allocationids || '').split('|');
        const batches = (btn.dataset.allocationbatches || '').split('|');
        const seedNames = (btn.dataset.seednames || '').split('|');
        const seedVarieties = (btn.dataset.seedvarieties || '').split('|');
        const quantities = (btn.dataset.seedquantities || '').split('|');
        const dates = (btn.dataset.allocationdates || '').split('|');
        const detailsBody = document.getElementById('allocationDetailsBody');
        document.getElementById('allocationDetailsFarmer').textContent = btn.dataset.farmername || '';
        detailsBody.innerHTML = '';

        allocationIds.forEach((allocationId, index) => {
            if (!allocationId) return;
            const row = document.createElement('tr');
            [batches[index] || 'No Batch', dates[index] || '', seedNames[index] || '', seedVarieties[index] || 'N/A', quantities[index] || '0']
                .forEach((value, cellIndex) => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    if (cellIndex === 4) cell.className = 'text-end fw-semibold';
                    row.appendChild(cell);
                });
            detailsBody.appendChild(row);
        });

        if (!detailsBody.children.length) {
            detailsBody.innerHTML = '<tr><td colspan="5" class="text-muted text-center">No allocation details available.</td></tr>';
        }
    });
}

const municipalityFarmers = <?= json_encode($farmersByMunicipality, JSON_UNESCAPED_UNICODE); ?>;
const newScheduleModal = document.getElementById('newScheduleModal');
if (newScheduleModal) {
    newScheduleModal.addEventListener('show.bs.modal', function() {
        const form = document.getElementById('newScheduleForm');
        if (form) form.reset();
        const dateInput = document.getElementById('new_schedule_date');
        if (dateInput) {
            const today = new Date().toISOString().split('T')[0];
            dateInput.value = today;
        }
        const locationInput = document.getElementById('new_schedule_location');
        if (locationInput) {
            locationInput.value = '';
        }
        const farmerContainer = document.getElementById('farmerSelectionContainer');
        if (farmerContainer) {
            farmerContainer.style.display = 'none';
            farmerContainer.innerHTML = '<div class="small text-muted mb-2">Choose one or more beneficiaries for this municipality.</div>';
        }
        resetBarangayFilter();
    });
}

const barangaySelectInput = document.getElementById('new_schedule_barangay');

function resetBarangayFilter() {
    if (!barangaySelectInput) return;
    barangaySelectInput.innerHTML = '<option value="">Select municipality first...</option>';
    barangaySelectInput.disabled = true;
}
function normalizeBarangay(value) {
    return String(value ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
}

function populateBarangayFilter(farmers) {
    if (!barangaySelectInput) return;
    const barangayMap = new Map();
    farmers.forEach(f => {
        const key = normalizeBarangay(f.barangay);
        if (key && !barangayMap.has(key)) barangayMap.set(key, String(f.barangay).trim().replace(/\s+/g, ' '));
    });
    const barangays = Array.from(barangayMap.entries()).sort((a, b) => a[1].localeCompare(b[1]));

    barangaySelectInput.innerHTML = '';
    const allOpt = document.createElement('option');
    allOpt.value = '';
    allOpt.textContent = 'All Barangays';
    barangaySelectInput.appendChild(allOpt);
    barangays.forEach(([key, label]) => {
        const count = farmers.filter(f => normalizeBarangay(f.barangay) === key).length;
        const opt = document.createElement('option');
        opt.value = key;
        opt.textContent = `${label} (${count})`;
        barangaySelectInput.appendChild(opt);
    });
    barangaySelectInput.disabled = barangays.length === 0;
}

function escapeScheduleHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function renderScheduleFarmers() {
    const farmerContainer = document.getElementById('farmerSelectionContainer');
    const selectedMunicipality = municipalitySelectInput ? municipalitySelectInput.value : '';
    if (!farmerContainer) return;

    const checkedIds = new Set(
        Array.from(farmerContainer.querySelectorAll('input[name="farmer_id[]"]:checked')).map(el => el.value)
    );

    farmerContainer.innerHTML = '<div class="small text-muted mb-2">Choose one or more beneficiaries for this municipality.</div>';
    if (!selectedMunicipality || !municipalityFarmers[selectedMunicipality]) {
        farmerContainer.style.display = 'none';
        return;
    }

    const selectedBarangay = barangaySelectInput ? barangaySelectInput.value : '';
    const farmers = (municipalityFarmers[selectedMunicipality] || []).filter(farmer =>
        !selectedBarangay || normalizeBarangay(farmer.barangay) === selectedBarangay
    );
    farmerContainer.style.display = 'block';

    if (farmers.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'small text-muted';
        empty.textContent = 'No beneficiaries found for this barangay.';
        farmerContainer.appendChild(empty);
        return;
    }

    const countNote = document.createElement('div');
    countNote.className = 'small text-muted mb-2';
    countNote.textContent = `${farmers.length} beneficiar${farmers.length === 1 ? 'y' : 'ies'} listed.`;
    farmerContainer.appendChild(countNote);

    farmers.forEach(farmer => {
        const row = document.createElement('div');
        row.className = 'form-check';
        row.innerHTML = `
            <input class="form-check-input" type="checkbox" name="farmer_id[]" value="${farmer.farmer_id}" id="farmer_${farmer.farmer_id}" ${checkedIds.has(String(farmer.farmer_id)) ? 'checked' : ''}>
            <label class="form-check-label" for="farmer_${farmer.farmer_id}">
                ${escapeScheduleHtml(farmer.first_name)} ${escapeScheduleHtml(farmer.last_name)} ${farmer.barangay ? `- ${escapeScheduleHtml(farmer.barangay)}` : ''}
            </label>
        `;
        farmerContainer.appendChild(row);
    });
}

if (barangaySelectInput) {
    barangaySelectInput.addEventListener('change', renderScheduleFarmers);
}

const municipalitySelectInput = document.getElementById('new_schedule_municipality');
if (municipalitySelectInput) {
    municipalitySelectInput.addEventListener('change', function() {
        const selectedMunicipality = this.value;
        const locationInput = document.getElementById('new_schedule_location');
        if (locationInput && selectedMunicipality) {
            locationInput.value = selectedMunicipality;
        }

        const farmerContainer = document.getElementById('farmerSelectionContainer');
        if (farmerContainer) farmerContainer.innerHTML = '';
        if (selectedMunicipality && municipalityFarmers[selectedMunicipality]) {
            populateBarangayFilter(municipalityFarmers[selectedMunicipality]);
        } else {
            resetBarangayFilter();
        }
        renderScheduleFarmers();
    });
}

if (addHeightGroupBtn) {
    addHeightGroupBtn.addEventListener('click', function() {
        addHeightGroupRow('', '', '', '', '', '', null, !currentMonitoringIsFirstVisit);
    });
}


const resModal = document.getElementById('rescheduleModal');
resModal.addEventListener('show.bs.modal', function(event) {
    const btn = event.relatedTarget;
    if (!btn) return;
    document.getElementById('reschedule_schedule_id').value = btn.getAttribute('data-scheduleid');
    document.getElementById('reschedule_farmer_name').innerText = btn.getAttribute('data-farmername');
    const currentDate = btn.getAttribute('data-currentdate');
    if (currentDate) document.getElementById('reschedule_new_date').value = currentDate.split(' ')[0];
    const reasonInput = document.getElementById('reschedule_reason_input');
    if (reasonInput) reasonInput.value = '';
});

const monitoringReportModal = document.getElementById('monitoringReportModal');
const monitoringReportContainer = document.getElementById('monitoringReportContainer');
document.querySelectorAll('.schedule-farmer-name').forEach((farmerNameButton) => {
    farmerNameButton.addEventListener('click', async () => {
        const recordId = farmerNameButton.getAttribute('data-record-id');
        if (!recordId || !monitoringReportModal || !monitoringReportContainer) return;

        monitoringReportContainer.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>Loading monitoring report...</div>';
        bootstrap.Modal.getOrCreateInstance(monitoringReportModal).show();

        try {
            const response = await fetch(`get_report_details.php?record_id=${encodeURIComponent(recordId)}`);
            if (!response.ok) throw new Error('Report unavailable');
            monitoringReportContainer.innerHTML = await response.text();
        } catch (error) {
            monitoringReportContainer.innerHTML = '<div class="alert alert-danger mb-0">Unable to load the monitoring report.</div>';
        }
    });
});

const frModal = document.getElementById('farmerReportModal');
frModal.addEventListener('show.bs.modal', function(event) {
    const btn = event.relatedTarget;
    if (!btn) return;
    document.getElementById('farmerreport_schedule_id').value = btn.getAttribute('data-scheduleid');
    document.getElementById('farmerreport_farmer_name').innerText = btn.getAttribute('data-farmername');
});

function getGroupConditionSummary(quantity, height, leafCount, leafColor, pests) {
    const count = Math.max(0, parseInt(quantity || '0', 10) || 0);
    const heightBlank = height === null || height === undefined || String(height).trim() === '';
    const heightValue = heightBlank ? NaN : parseFloat(height);
    const leafBlank = leafCount === null || leafCount === undefined || String(leafCount).trim() === '';
    const leaves = leafBlank ? NaN : parseInt(leafCount, 10);
    const color = leafColor || '';
    const pestPresence = pests || '';

    if (count <= 0) {
        return { status: 'N/A', counts: { good: 0, atRisk: 0, critical: 0 } };
    }

    const meetsGoodBasis =
        !Number.isNaN(heightValue) && heightValue >= 39.9 &&
        !Number.isNaN(leaves) && leaves >= 3 &&
        color === 'Green' &&
        pestPresence === 'No';

    let score = 0;

    if (!Number.isNaN(heightValue)) {
        if (heightValue >= 40) score += 2;
        else if (heightValue >= 30) score += 1;
        else score -= 2;
    }

    if (!Number.isNaN(leaves)) {
        if (leaves >= 5) score += 2;
        else if (leaves >= 3) score += 1;
        else score -= 1;
    }

    if (color === 'Green') score += 1;
    else if (color === 'Yellow') score -= 1;
    else if (color === 'Brown') score -= 2;

    if (pestPresence === 'Yes') score -= 2;
    else if (pestPresence === 'No') score += 1;

    let status = 'At Risk';
    if (score <= -1) status = 'Critical';

    if (meetsGoodBasis) status = 'Good';

    const counts = { good: 0, atRisk: 0, critical: 0 };
    if (status === 'Good') counts.good = count;
    else if (status === 'At Risk') counts.atRisk = count;
    else counts.critical = count;

    return { status, counts };
}

function updateConditionSummary(row) {
    const qty = parseInt(row.querySelector('.height-qty')?.value || '0', 10) || 0;
    const heightValue = row.querySelector('.height-value')?.value || '';
    const leafCount = row.querySelector('.height-leaf-count')?.value || '';
    const leafColor = row.querySelector('.height-leaf-color')?.value || '';
    const pests = row.querySelector('.height-pests')?.value || '';
    const { status, counts } = getGroupConditionSummary(qty, heightValue, leafCount, leafColor, pests);
    const summaryEl = row.querySelector('.height-condition-summary');

    if (summaryEl) {
        const statusClass = status === 'Good' ? 'text-success' : status === 'At Risk' ? 'text-warning' : 'text-danger';
        summaryEl.innerHTML = `
            <div class="fw-semibold ${statusClass}">Seedling Condition: ${status}</div>
            <div class="mt-1">
                <span class="badge bg-success-subtle text-success me-1">Good: ${counts.good}</span>
                <span class="badge bg-warning-subtle text-warning me-1">At Risk: ${counts.atRisk}</span>
                <span class="badge bg-danger-subtle text-danger">Critical: ${counts.critical}</span>
            </div>
        `;
    }
}

function buildHeightGroupRow(quantity = '', heightValue = '', leafCount = '', leafColor = '', pests = '', groupName = '', previousHeight = null, showComparison = true, previousLeafCount = null) {
    const row = document.createElement('div');
    row.className = 'height-group-row mb-3';
    const previousText = (previousHeight === null || previousHeight === undefined || previousHeight === '')
        ? '<span class="text-muted">&mdash;</span>'
        : `${parseFloat(previousHeight).toFixed(2)} cm`;
    const hasPreviousLeaf = !(previousLeafCount === null || previousLeafCount === undefined || String(previousLeafCount).trim() === '' || isNaN(parseInt(previousLeafCount, 10)));
    const previousLeafText = hasPreviousLeaf
        ? String(parseInt(previousLeafCount, 10))
        : '<span class="text-muted">&mdash;</span>';
    const comparisonCells = showComparison ? `
            <div class="col-md-2">
                <label class="form-label small mb-1">Group</label>
                <input type="text" class="form-control height-group-name" name="height_group_name[]" value="${String(groupName || '').replace(/"/g, '&quot;')}" placeholder="Group 1">
            </div>` : '';
    const previousCell = showComparison ? `
            <div class="col-md-2">
                <label class="form-label small mb-1">Previous</label>
                <div class="form-control bg-light height-previous">${previousText}</div>
            </div>` : '';
    const changeCell = showComparison ? `
            <div class="col-md-2">
                <label class="form-label small mb-1">Change</label>
                <div class="form-control bg-light height-delta text-muted">&mdash;</div>
            </div>` : '';
    const previousLeafCell = showComparison ? `
            <div class="col-md-2">
                <label class="form-label small mb-1">Previous Leaf Count</label>
                <div class="form-control bg-light leaf-previous">${previousLeafText}</div>
            </div>` : '';
    const leafChangeCell = showComparison ? `
            <div class="col-md-2">
                <label class="form-label small mb-1">Change</label>
                <div class="form-control bg-light leaf-delta text-muted">&mdash;</div>
            </div>` : '';
    const qtyCol = showComparison ? 'col-md-2' : 'col-md-4';
    const heightCol = showComparison ? 'col-md-2' : 'col-md-4';

    row.innerHTML = `
        <div class="row g-2 align-items-end">
            ${comparisonCells}
            <div class="${qtyCol}">
                <label class="form-label small mb-1">Seedlings</label>
                <input type="number" class="form-control height-qty" name="height_group_quantity[]" min="1" value="${quantity}" placeholder="Qty" required>
            </div>
            ${previousCell}
            <div class="${heightCol}">
                <label class="form-label small mb-1">Height (cm)</label>
                <input type="number" class="form-control height-value" name="height_group_height[]" min="0" step="0.1" value="${heightValue}" placeholder="e.g. 42" required>
            </div>
            ${changeCell}
            <div class="col-md-1 d-flex align-items-end">
                <button type="button" class="btn btn-outline-danger btn-sm remove-height-row w-100%" title="Remove group">&times;</button>
            </div>
        </div>
        <div class="row g-2 align-items-end mt-1">
            ${previousLeafCell}
            <div class="${showComparison ? 'col-md-2' : 'col-md-4'}">
                <label class="form-label small mb-1">Leaf Count</label>
                <input type="number" class="form-control height-leaf-count" name="height_group_leaf_count[]" min="0" value="${leafCount}" placeholder="e.g. 8">
            </div>
            ${leafChangeCell}
            <div class="${showComparison ? 'col-md-3' : 'col-md-4'}">
                <label class="form-label small mb-1">Leaf Color</label>
                <select class="form-select height-leaf-color" name="height_group_leaf_color[]">
                    <option value="">Select</option>
                    <option value="Green" ${leafColor === 'Green' ? 'selected' : ''}>Green</option>
                    <option value="Yellow" ${leafColor === 'Yellow' ? 'selected' : ''}>Yellow</option>
                    <option value="Brown" ${leafColor === 'Brown' ? 'selected' : ''}>Brown</option>
                </select>
            </div>
            <div class="${showComparison ? 'col-md-3' : 'col-md-4'}">
                <label class="form-label small mb-1">Pests?</label>
                <select class="form-select height-pests" name="height_group_pests[]">
                    <option value="">Select</option>
                    <option value="Yes" ${pests === 'Yes' ? 'selected' : ''}>Yes</option>
                    <option value="No" ${pests === 'No' ? 'selected' : ''}>No</option>
                </select>
            </div>
        </div>
        <div class="height-condition-summary mt-2 small text-muted"></div>
    `;
    row.dataset.previousHeight = (previousHeight === null || previousHeight === undefined) ? '' : String(previousHeight);
    row.dataset.previousLeafCount = hasPreviousLeaf ? String(parseInt(previousLeafCount, 10)) : '';
    row.dataset.groupName = String(groupName || '').trim();
    const groupNameInput = row.querySelector('.height-group-name');
    if (groupNameInput) {
        groupNameInput.addEventListener('input', () => {
            row.dataset.groupName = groupNameInput.value.trim();
        });
    }

    const qtyInput = row.querySelector('.height-qty');
    const heightInput = row.querySelector('.height-value');

    qtyInput.addEventListener('input', function() {
        applyGroupQuantityLimits();
        recalculateAverageHeight();
        updateConditionSummary(row);
    });

    heightInput.addEventListener('input', () => {
        updateGroupChange(row);
        updateConditionSummary(row);
    });

    const leafCountInput = row.querySelector('.height-leaf-count');
    const leafColorInput = row.querySelector('.height-leaf-color');
    const pestsInput = row.querySelector('.height-pests');
    if (leafCountInput) leafCountInput.addEventListener('input', () => {
        updateLeafChange(row);
        updateConditionSummary(row);
    });
    if (leafColorInput) {
        leafColorInput.addEventListener('input', () => updateConditionSummary(row));
        leafColorInput.addEventListener('change', () => updateConditionSummary(row));
    }
    if (pestsInput) {
        pestsInput.addEventListener('input', () => updateConditionSummary(row));
        pestsInput.addEventListener('change', () => updateConditionSummary(row));
    }

    row.querySelector('.remove-height-row').addEventListener('click', () => {
        row.remove();
        recalculateAverageHeight();
        updateConditionFromBreakdown();
    });
    updateGroupChange(row);
    updateLeafChange(row);
    updateConditionSummary(row);
    return row;
}

function updateGroupChange(row) {
    const cell = row.querySelector('.height-delta');
    if (!cell) return;
    const previousRaw = row.dataset.previousHeight || '';
    const newRaw = row.querySelector('.height-value')?.value || '';
    if (previousRaw === '' || newRaw === '') {
        cell.textContent = '—';
        cell.className = 'form-control bg-light height-delta text-muted';
        return;
    }
    const delta = parseFloat(newRaw) - parseFloat(previousRaw);
    if (isNaN(delta)) {
        cell.textContent = '—';
        cell.className = 'form-control bg-light height-delta text-muted';
        return;
    }
    const rounded = Math.round(delta * 100) / 100;
    let text, cls;
    if (rounded > 0) { text = `▲ +${rounded.toFixed(2)} cm`; cls = 'text-success fw-semibold'; }
    else if (rounded < 0) { text = `▼ ${rounded.toFixed(2)} cm`; cls = 'text-danger fw-semibold'; }
    else { text = '= 0.00 cm'; cls = 'text-secondary'; }
    cell.textContent = text;
    cell.className = `form-control bg-light height-delta ${cls}`;
}

function updateLeafChange(row) {
    const cell = row.querySelector('.leaf-delta');
    if (!cell) return;
    const base = 'form-control bg-light leaf-delta';
    const previousRaw = row.dataset.previousLeafCount || '';
    const newRaw = row.querySelector('.height-leaf-count')?.value || '';
    const previous = parseInt(previousRaw, 10);
    const current = parseInt(newRaw, 10);
    if (previousRaw === '' || newRaw === '' || isNaN(previous) || isNaN(current)) {
        cell.textContent = '—';
        cell.className = `${base} text-muted`;
        return;
    }
    const delta = current - previous;
    if (delta > 0) { cell.textContent = `▲ +${delta}`; cell.className = `${base} text-success fw-semibold`; }
    else if (delta < 0) { cell.textContent = `▼ ${delta}`; cell.className = `${base} text-danger fw-semibold`; }
    else { cell.textContent = '= 0'; cell.className = `${base} text-secondary`; }
}

function recalculateAverageHeight() {
    const rows = [...document.querySelectorAll('.height-group-row')];
    let weightedTotal = 0;
    let totalQuantity = 0;

    rows.forEach(row => {
        const quantity = parseInt(row.querySelector('.height-qty')?.value || '0', 10);
        const heightValue = parseFloat(row.querySelector('.height-value')?.value || '0');

        if (!isNaN(quantity) && quantity > 0 && !isNaN(heightValue) && heightValue >= 0) {
            weightedTotal += quantity * heightValue;
            totalQuantity += quantity;
        }
    });

    const averageHeight = totalQuantity > 0 ? weightedTotal / totalQuantity : 0;
    if (averageHeightDisplay) averageHeightDisplay.textContent = `${averageHeight.toFixed(2)} cm`;
    heightHiddenInput.value = averageHeight > 0 ? averageHeight.toFixed(2) : '';
}

function addHeightGroupRow(quantity = '', heightValue = '', leafCount = '', leafColor = '', pests = '', groupName = '', previousHeight = null, showComparison = true, previousLeafCount = null) {
    if (!heightBreakdownContainer) return;
    heightBreakdownContainer.appendChild(buildHeightGroupRow(quantity, heightValue, leafCount, leafColor, pests, groupName, previousHeight, showComparison, previousLeafCount));

    applyGroupQuantityLimits();
    recalculateAverageHeight();
}
function populateHeightBreakdown(seedNames, seedQuantities, baselineTotal = 0, previousGroups = null, showComparison = true) {
    heightBreakdownContainer.innerHTML = '';
    const names = (seedNames || '').split('|').filter(Boolean);
    const quantities = (seedQuantities || '').split('|').filter(Boolean);
    const livingBase = baselineTotal > 0 ? baselineTotal : parseInt(document.getElementById('input_surviving')?.value || '0', 10) || 0;

    if (Array.isArray(previousGroups) && previousGroups.length > 0) {
        const carriedTotal = previousGroups.reduce((sum, group) =>
            sum + Math.max(0, parseInt(group.quantity || 0, 10) || 0), 0);
        const carriedShares = previousGroups.map(group => ({
            group,
            quantity: Math.max(0, parseInt(group.quantity || 0, 10) || 0),
        }));

        if (livingBase > 0 && carriedTotal > livingBase) {
            let assigned = 0;
            carriedShares.forEach((entry, index) => {
                const share = index === carriedShares.length - 1
                    ? livingBase - assigned
                    : Math.min(entry.quantity, Math.round((entry.quantity / carriedTotal) * livingBase));
                entry.quantity = Math.max(0, share);
                assigned += entry.quantity;
            });
        }

        carriedShares.forEach((entry, index) => {
            const group = entry.group;
            const groupName = group.group_name || group.label || `Group ${index + 1}`;
            addHeightGroupRow(
                entry.quantity || '',
                group.height === null || group.height === undefined ? '' : group.height,
                group.leaf_count === null || group.leaf_count === undefined ? '' : group.leaf_count,
                group.leaf_color || '',
                group.pests || '',
                groupName,
                group.height === null || group.height === undefined ? null : group.height,
                showComparison,
                group.leaf_count === null || group.leaf_count === undefined || group.leaf_count === '' ? null : group.leaf_count
            );
        });
        return;
    }

    const rows = [];
    names.forEach((name, index) => {
        const qty = parseInt(quantities[index] || '0', 10);
        if (qty > 0) rows.push({ quantity: qty });
    });

    const allocatedTotal = rows.reduce((sum, row) => sum + row.quantity, 0);
    if (livingBase > 0 && allocatedTotal > livingBase) {
        let assigned = 0;
        rows.forEach((row, index) => {
            const share = index === rows.length - 1
                ? livingBase - assigned
                : Math.min(row.quantity, Math.round((row.quantity / allocatedTotal) * livingBase));
            row.quantity = Math.max(0, share);
            assigned += row.quantity;
        });
    }

    if (rows.length === 0) {
        addHeightGroupRow('', '', '', '', '', 'Group 1', null, showComparison);
        return;
    }

    rows.forEach((row, index) => {
        addHeightGroupRow(row.quantity, '', '', '', '', `Group ${index + 1}`, null, showComparison);
    });
}

if (monitoringForm) {
    monitoringForm.addEventListener('submit', function (event) {
        // A blank Died Seedlings field means none died.
        const diedField = document.getElementById('input_died');
        if (diedField && diedField.value.trim() === '') diedField.value = '0';

        const batchSelect = document.getElementById('modal_batch_id');
        if (!batchSelect || !batchSelect.value) {
            event.preventDefault();
            alert('Please select which coconut seedling batch to monitor.');
            return;
        }

        // Recompute from the entered deaths so a stale readout can never let an
        // inconsistent set of figures through.
        const available = recalculateMonitoringAvailability();
        const totalAllocated = Math.max(0, parseInt(document.getElementById('modal_total_allocated')?.value || '0', 10) || 0);
        const diedNow = Math.max(0, parseInt(document.getElementById('input_died')?.value || '0', 10) || 0);
        const surviving = Math.max(0, totalAllocated - currentMonitoringDeadSoFar - diedNow);
        const monitored = surviving + diedNow;

        if (totalAllocated > 0 && surviving !== parseInt(document.getElementById('input_surviving')?.value || '-1', 10)) {
            event.preventDefault();
            alert('The surviving seedlings could not be recalculated. Please re-enter the died seedlings.');
            document.getElementById('input_died').focus();
            return;
        }

        const totalHeightQty = Array.from(document.querySelectorAll('.height-qty'))
            .reduce((sum, input) => sum + (parseInt(input.value || '0', 10) || 0), 0);

        if (monitored > 0 && totalHeightQty > available) {
            event.preventDefault();
            alert(`The height breakdown accounts for ${totalHeightQty} seedlings but only ${available} are alive for this visit. Remove ${totalHeightQty - available} seedling(s) from the groups.`);
            const overflowing = Array.from(document.querySelectorAll('.height-qty'))
                .filter(input => (parseInt(input.value || '0', 10) || 0) > 0);
            if (overflowing.length > 0) overflowing[overflowing.length - 1].focus();
            return;
        }

        if (available === 0 && totalHeightQty > 0) {
            event.preventDefault();
            alert(`All ${totalAllocated} seedlings for this batch have died, so no seedlings are available for the height groups.`);
            return;
        }

        if (!validateDeathCauseBreakdown()) {
            event.preventDefault();
            const causeRows = Array.from(document.querySelectorAll('#dr_rows .dr-reason'));
            const causeQtys = Array.from(document.querySelectorAll('#dr_rows .dr-qty'));
            if (diedNow === 0 && causeRows.length > 0) {
                alert('No seedlings died on this visit, so there is nothing to attribute to a cause. Remove the cause lines.');
            } else {
                const qtyTotal = causeQtys.reduce((sum, input) => sum + (parseInt(input.value || '0', 10) || 0), 0);
                alert(`Your cause lines add up to ${qtyTotal}, but you entered ${diedNow} as Died Seedlings. They must match exactly.`);
            }
            if (causeRows.length) causeRows[causeRows.length - 1].focus();
            else document.getElementById('dr_add')?.click();
            return;
        }

        const breakdownRows = Array.from(document.querySelectorAll('.height-group-row')).map((row, index) => ({
            group_name: row.dataset.groupName || row.querySelector('.height-group-name')?.value.trim() || `Group ${index + 1}`,
            quantity: parseInt(row.querySelector('.height-qty')?.value || '0', 10) || 0,
            height: row.querySelector('.height-value')?.value || '',
            leaf_count: row.querySelector('.height-leaf-count')?.value || '',
            leaf_color: row.querySelector('.height-leaf-color')?.value || '',
            pests: row.querySelector('.height-pests')?.value || ''
        })).filter(item => item.quantity > 0 || item.height || item.leaf_count || item.leaf_color || item.pests);

        document.getElementById('height_breakdown_data').value = JSON.stringify(breakdownRows);

        recalculateAverageHeight();
        if (!heightHiddenInput.value) {
            heightHiddenInput.value = '0';
        }
    });
}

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

const MAX_PHOTOS = 10;
const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

function syncImageInput() {
    if (!imageInput) return;
    const dt = new DataTransfer();
    selectedFiles.forEach(file => dt.items.add(file));
    imageInput.files = dt.files;
}

if (imageInput) {
    imageInput.addEventListener('change', async function (e) {
        const incoming = await Promise.all(Array.from(e.target.files).map(compressPhoto));
        const problems = [];
        incoming.forEach(file => {
            const duplicate = selectedFiles.some(f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
            if (duplicate) return;
            if (!file.type.startsWith('image/')) problems.push(`${file.name} is not an image and was skipped.`);
            else if (file.size > MAX_PHOTO_BYTES) problems.push(`${file.name} is over 10MB and was skipped.`);
            else if (selectedFiles.length >= MAX_PHOTOS) problems.push(`Only ${MAX_PHOTOS} photos are allowed; ${file.name} was skipped.`);
            else selectedFiles.push(file);
        });
        if (problems.length) alert(problems.join('\n'));
        syncImageInput();
        updateImagePreview();
    });
}

function updateImagePreview() {
    imagePreviewContainer.innerHTML = '';
    selectedFiles.forEach((file, index) => {
        const previewItem = document.createElement('div');
        previewItem.className = 'image-preview-item';

        const img = document.createElement('img');
        img.alt = 'Preview';
        img.src = URL.createObjectURL(file);
        img.onload = () => URL.revokeObjectURL(img.src);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'image-remove-btn';
        removeBtn.title = 'Remove image';
        removeBtn.textContent = '\u2715';
        removeBtn.addEventListener('click', () => removeImage(index));

        previewItem.appendChild(img);
        previewItem.appendChild(removeBtn);
        imagePreviewContainer.appendChild(previewItem);
    });
    if (selectedFiles.length) {
        const count = document.createElement('div');
        count.className = 'small text-muted';
        count.style.gridColumn = '1 / -1';
        count.textContent = `${selectedFiles.length} photo${selectedFiles.length === 1 ? '' : 's'} selected`;
        imagePreviewContainer.appendChild(count);
    }
}

function removeImage(index) {
    selectedFiles.splice(index, 1);
    syncImageInput();
    updateImagePreview();
}

/* Dead-seedling photo box: same picker behaviour as above, but its own list and
 * its own <input name="dead_seedling_images[]">. It is only shown (and only
 * submitted) while Died Seedlings is more than 0. */
function syncDeadImageInput() {
    if (!deadImageInput) return;
    const dt = new DataTransfer();
    deadSelectedFiles.forEach(file => dt.items.add(file));
    deadImageInput.files = dt.files;
}

if (deadImageInput) {
    deadImageInput.addEventListener('change', async function (e) {
        const incoming = await Promise.all(Array.from(e.target.files).map(compressPhoto));
        const problems = [];
        incoming.forEach(file => {
            const duplicate = deadSelectedFiles.some(f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
            if (duplicate) return;
            if (!file.type.startsWith('image/')) problems.push(`${file.name} is not an image and was skipped.`);
            else if (file.size > MAX_PHOTO_BYTES) problems.push(`${file.name} is over 10MB and was skipped.`);
            else if (deadSelectedFiles.length >= MAX_PHOTOS) problems.push(`Only ${MAX_PHOTOS} photos are allowed; ${file.name} was skipped.`);
            else deadSelectedFiles.push(file);
        });
        if (problems.length) alert(problems.join('\n'));
        syncDeadImageInput();
        updateDeadImagePreview();
    });
}

function updateDeadImagePreview() {
    if (!deadImagePreviewContainer) return;
    deadImagePreviewContainer.innerHTML = '';
    deadSelectedFiles.forEach((file, index) => {
        const previewItem = document.createElement('div');
        previewItem.className = 'image-preview-item';

        const img = document.createElement('img');
        img.alt = 'Preview';
        img.src = URL.createObjectURL(file);
        img.onload = () => URL.revokeObjectURL(img.src);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'image-remove-btn';
        removeBtn.title = 'Remove image';
        removeBtn.textContent = '\u2715';
        removeBtn.addEventListener('click', () => removeDeadImage(index));

        previewItem.appendChild(img);
        previewItem.appendChild(removeBtn);
        deadImagePreviewContainer.appendChild(previewItem);
    });
    if (deadSelectedFiles.length) {
        const count = document.createElement('div');
        count.className = 'small text-muted';
        count.style.gridColumn = '1 / -1';
        count.textContent = `${deadSelectedFiles.length} photo${deadSelectedFiles.length === 1 ? '' : 's'} selected`;
        deadImagePreviewContainer.appendChild(count);
    }
}

function removeDeadImage(index) {
    deadSelectedFiles.splice(index, 1);
    syncDeadImageInput();
    updateDeadImagePreview();
}

/* Show the dead-seedling photo box only when seedlings died; hide it, clear it
 * and disable its input otherwise so nothing from it is submitted. */
function updateDeadPhotoBox() {
    if (!deadPhotoBox || !deadImageInput) return;
    const died = Math.max(0, parseInt(document.getElementById('input_died')?.value || '0', 10) || 0);
    const hasDead = died > 0;
    deadPhotoBox.classList.toggle('d-none', !hasDead);
    deadImageInput.disabled = !hasDead;
    if (!hasDead && deadSelectedFiles.length) {
        deadSelectedFiles = [];
        deadImageInput.value = '';
        updateDeadImagePreview();
    }
}
(function () {
    const died = document.getElementById('input_died');
    if (died) {
        died.addEventListener('input', updateDeadPhotoBox);
        died.addEventListener('change', updateDeadPhotoBox);
    }
})();

/* Full-size viewer for the photos shown in a submitted report. */
function openMonitoringPhoto(src, label) {
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;inset:0;z-index:2000;background:rgba(0,0,0,.88);display:flex;align-items:center;justify-content:center;padding:16px;cursor:zoom-out';
    const img = document.createElement('img');
    img.src = src;
    img.style.cssText = 'max-width:100%;max-height:100%;border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.5)';
    const close = document.createElement('button');
    close.type = 'button';
    close.textContent = '\u2715';
    close.setAttribute('aria-label', 'Close photo');
    close.style.cssText = 'position:absolute;top:14px;right:18px;border:0;background:#fff;color:#000;width:38px;height:38px;border-radius:50%;font-size:18px;cursor:pointer';
    const dismiss = () => { overlay.remove(); document.removeEventListener('keydown', onKey); };
    const onKey = (e) => { if (e.key === 'Escape') dismiss(); };
    overlay.addEventListener('click', dismiss);
    document.addEventListener('keydown', onKey);
    if (label) {
        const tag = document.createElement('div');
        tag.textContent = label;
        tag.style.cssText = 'position:absolute;top:18px;left:50%;transform:translateX(-50%);padding:4px 14px;border-radius:999px;color:#fff;font-weight:600;font-size:14px;background:' + (/^alive/i.test(label) ? '#198754' : /^dead/i.test(label) ? '#dc3545' : '#6c757d');
        overlay.appendChild(tag);
    }
    overlay.appendChild(img);
    overlay.appendChild(close);
    document.body.appendChild(overlay);
}

/* Died Seedlings is the technician's figure; the surviving count, the grouping
 * allowance and the rate are all derived from it. */
const diedInput = document.getElementById('input_died');
if (diedInput) {
    diedInput.addEventListener('input', function () {
        recalculateMonitoringAvailability();
        validateDeathCauseBreakdown();
    });
}

const conditionDisplay = document.getElementById('select_condition_display');
const hiddenCondition = document.getElementById('hidden_condition');

// Default thresholds (can be adjusted):
// >=12 leaves => Good, 6-11 => At Risk, 0-5 => Critical, 0 => N/A
function computeConditionFromLeaves(count) {
    if (count === null || count === undefined || count === '' || isNaN(count)) return 'N/A';
    const n = parseInt(count, 10);
    if (n <= 0) return 'N/A';
    if (n >= 12) return 'Good';
    if (n >= 6) return 'At Risk';
    return 'Critical';
}

function updateConditionFromBreakdown() {
    const rows = Array.from(document.querySelectorAll('.height-group-row'));
    let totalLeaves = 0;
    let totalSeedlings = 0;

    rows.forEach(row => {
        const quantity = parseInt(row.querySelector('.height-qty')?.value || '0', 10) || 0;
        const leaves = parseInt(row.querySelector('.height-leaf-count')?.value || '0', 10) || 0;
        if (quantity > 0) {
            totalSeedlings += quantity;
            totalLeaves += (leaves * quantity);
        }
    });

    const averageLeaves = totalSeedlings > 0 ? totalLeaves / totalSeedlings : 0;
    const cond = computeConditionFromLeaves(averageLeaves);

    /* The hidden field and the dropdown are commented out of the form, so they
     * may not exist. Guarding them keeps this from throwing before the
     * per-group summaries below get refreshed. */
    if (hiddenCondition) hiddenCondition.value = cond;

    if (conditionDisplay) {
        for (let i = 0; i < conditionDisplay.options.length; i++) {
            conditionDisplay.options[i].selected = (conditionDisplay.options[i].value === cond);
        }
    }

    rows.forEach(row => updateConditionSummary(row));
}

if (conditionDisplay && hiddenCondition) {
    conditionDisplay.addEventListener('change', function() {
        hiddenCondition.value = this.value;
    });
}

document.addEventListener('input', function(event) {
    const target = event.target;
    if (target && target.classList && target.classList.contains('height-leaf-count')) {
        updateConditionFromBreakdown();
    }
});

if (conditionDisplay) {
    updateConditionFromBreakdown();
}

window.addEventListener('load', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const status = urlParams.get('status_update');
    if (status) {
        const titleEl = document.getElementById('successModalTitle');
        const msgEl = document.getElementById('successModalMessage');
        if (status === 'reschedule_success') {
            titleEl.innerText = 'Visit Rescheduled!';
            msgEl.innerText = 'Kindly wait for the PCA Admin to approve your reschedule notif.';
        } else if (status === 'farmer_success') {
            titleEl.innerText = 'Beneficiary Report Enabled';
            msgEl.innerText = 'The beneficiary may now submit their monitoring report.';
        } else if (status === 'schedule_created') {
            titleEl.innerText = 'Visit Scheduled';
            msgEl.innerText = 'The new visit has been added to the technician schedule.';
        } else if (status === 'invalid_farmer') {
            titleEl.innerText = 'Invalid Beneficiary';
            msgEl.innerText = 'Please select a valid beneficiary before submitting the schedule.';
        } else if (status === 'invalid_schedule') {
            titleEl.innerText = 'Invalid Schedule';
            msgEl.innerText = 'This monitoring report does not match the selected technician schedule and farmer.';
        } else if (status === 'invalid_batch') {
            titleEl.innerText = 'Invalid Batch';
            msgEl.innerText = 'Please select a valid coconut seedling batch for this farmer.';
        } else if (status === 'batch_expired') {
            titleEl.innerText = 'Batch No Longer Monitorable';
            msgEl.innerText = 'That batch has already been monitored for three years and can no longer be selected.';
        } else if (status === 'batch_limit_exceeded') {
            titleEl.innerText = 'Limit Exceeded';
            msgEl.innerText = 'The surviving seedlings count cannot exceed the quantity allocated for that batch.';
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
        } else if (status === 'already_reported') {
            titleEl.innerText = 'Report Already Submitted';
            msgEl.innerText = 'A monitoring report has already been submitted for this visit, so it can no longer be rescheduled.';
        } else if (status === 'success') {
            titleEl.innerText = 'Success';
            msgEl.innerText = 'Action completed successfully.';
        } else if (status === 'invalid_date') {
            titleEl.innerText = 'Invalid Date';
            msgEl.innerText = 'Please provide a valid date for rescheduling.';
        } else {
            titleEl.innerText = 'Notice';
            msgEl.innerText = 'Status: ' + status;
        }

        // Append the email delivery outcome so the technician knows whether the
        // beneficiaries were actually reached, rather than assuming they were.
        const notified = parseInt(urlParams.get('notified') || '0', 10);
        const notifyFailed = parseInt(urlParams.get('notify_failed') || '0', 10);
        if (notified > 0 || notifyFailed > 0) {
            const parts = [];
            if (notified > 0) {
                parts.push('Email notification sent to ' + notified + (notified === 1 ? ' beneficiary.' : ' beneficiaries.'));
            }
            if (notifyFailed > 0) {
                parts.push('Could not send email to ' + notifyFailed + (notifyFailed === 1 ? ' beneficiary' : ' beneficiaries') + ' - check that a valid email address is on file and that SMTP is configured.');
            }
            msgEl.innerText = msgEl.innerText + ' ' + parts.join(' ');
        }

        const successModal = new bootstrap.Modal(document.getElementById('successModal'));
        successModal.show();
        const url = new URL(window.location);
        url.searchParams.delete('status_update');
        url.searchParams.delete('notified');
        url.searchParams.delete('notify_failed');
        window.history.replaceState({}, document.title, url.pathname + url.search);
    }

    const scheduleSearch = document.getElementById('scheduleSearch');
    const filterMuni = document.getElementById('filterMunicipalitySchedule');

    function applyScheduleFilters() {
        const textFilter = (scheduleSearch?.value || '').toLowerCase();
        const muniFilter = filterMuni?.value || '';
        document.querySelectorAll('.schedule-card-wrapper').forEach(wrapper => {
            const card = wrapper.querySelector('.calendar-card');
            if (!card) return;
            const cardText = card.innerText.toLowerCase();
            const cardMuni = wrapper.getAttribute('data-municipality') || '';
            const matchText = textFilter === '' || cardText.includes(textFilter);
            const matchMuni = muniFilter === '' || cardMuni === muniFilter;
            wrapper.style.display = (matchText && matchMuni) ? '' : 'none';
        });
    }

    if (scheduleSearch) {
        scheduleSearch.addEventListener('keyup', applyScheduleFilters);
    }
    if (filterMuni) {
        filterMuni.addEventListener('change', applyScheduleFilters);
    }
});
</script>
<script src="../assets/js/technician-offline-storage.js"></script>
<script src="../assets/js/technician-offline-monitoring.js"></script>
</body>
</html>
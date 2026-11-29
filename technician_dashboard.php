<?php
session_start();
require_once '../database/db_connect.php';
require_once 'nav_badges.php';

if (!isset($_SESSION['technician_id'])) {
    header("Location: ../login.php");
    exit();
}

$current_tech_id = $_SESSION['technician_id'];

// Parehas nga numero sa Schedules page (tan-awa ang nav_badges.php)
$pendingScheduleCount = getPendingScheduleCount($pdo, (int)$current_tech_id);

function batchIsMonitorableDb(?string $firstMonitored, ?string $distributed): bool
{
    $start = $firstMonitored ?: $distributed;
    if (!$start) return true;
    try {
        $end = (new DateTime($start))->modify('+3 years');
        return $end > new DateTime('today');
    } catch (Exception $e) {
        return true;
    }
}

try {
    $stmtData = $pdo->prepare("
        SELECT 
            (SELECT full_name FROM technicians WHERE technician_id = ?) as tech_name,
            (SELECT COUNT(*) FROM monitoring_schedules WHERE technician_id = ?) as total_assigned,
            (SELECT COUNT(*) FROM monitoring_schedules WHERE technician_id = ? AND status IN ('Pending', 'In Progress')) as pending_count,
            (SELECT COUNT(*) FROM monitoring_records WHERE technician_id = ?) as completed_count
    ");
    $stmtData->execute([$current_tech_id, $current_tech_id, $current_tech_id, $current_tech_id]);
    $data = $stmtData->fetch();

    $full_name = $data['tech_name'] ?? 'Technician';
    $stats = $data;

    $stmtTasks = $pdo->prepare("
        SELECT 
            s.schedule_id, s.scheduled_date, s.status AS visit_status, s.task_description, s.visit_location,
            f.first_name, f.last_name, f.barangay, f.farmer_id,
            COUNT(fa.allocation_id) AS allocation_count
        FROM monitoring_schedules s
        JOIN farmers f ON s.farmer_id = f.farmer_id
        LEFT JOIN farmer_allocations fa ON f.farmer_id = fa.farmer_id
        WHERE s.technician_id = ? 
          AND s.status IN ('Pending', 'In Progress')
        GROUP BY s.schedule_id
        ORDER BY s.scheduled_date ASC 
        LIMIT 10
    ");
    $stmtTasks->execute([$current_tech_id]);
    $tasks = $stmtTasks->fetchAll();

    $farmerIds = array_values(array_unique(array_map('intval', array_column($tasks, 'farmer_id'))));
    $eligibleCountByFarmer = [];

    if (!empty($farmerIds)) {
        $placeholders = implode(',', array_fill(0, count($farmerIds), '?'));

        $batchStmt = $pdo->prepare("
            SELECT fa.farmer_id,
                   COALESCE(fa.batch_id, 0) AS batch_id,
                   MIN(COALESCE(fb.date_opened, fa.date_distributed)) AS date_opened
            FROM farmer_allocations fa
            LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
            WHERE fa.farmer_id IN ($placeholders)
            GROUP BY fa.farmer_id, COALESCE(fa.batch_id, 0)
        ");
        $batchStmt->execute($farmerIds);
        $batchRows = $batchStmt->fetchAll();

        $firstStmt = $pdo->prepare("
            SELECT farmer_id, COALESCE(batch_id, 0) AS batch_id, MIN(visit_date) AS first_visit
            FROM monitoring_records
            WHERE farmer_id IN ($placeholders)
            GROUP BY farmer_id, COALESCE(batch_id, 0)
        ");
        $firstStmt->execute($farmerIds);
        $firstMonitorMap = [];
        foreach ($firstStmt->fetchAll() as $row) {
            $firstMonitorMap[(int)$row['farmer_id'] . ':' . (int)$row['batch_id']] = $row['first_visit'];
        }

        foreach ($batchRows as $row) {
            $fid = (int)$row['farmer_id'];
            $key = $fid . ':' . (int)$row['batch_id'];
            if (batchIsMonitorableDb($firstMonitorMap[$key] ?? null, $row['date_opened'] ?? null)) {
                $eligibleCountByFarmer[$fid] = ($eligibleCountByFarmer[$fid] ?? 0) + 1;
            }
        }
    }

} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}
// ---------------------------------------------------------------------------
// Survival Rate Summary (assigned municipalities only, this technician's records only)
// Computed live from monitoring_records on every page load, so it updates
// automatically whenever a monitoring record is submitted or edited.
// Only the LATEST record per allocation is counted, so seedlings that were
// monitored on several visits are not double-counted.
// ---------------------------------------------------------------------------
$srMunicipalities = [];
$srTotals = ['monitored' => 0, 'alive' => 0, 'dead' => 0, 'rate' => 0.0];
$srError = null;

try {
    $stmtSr = $pdo->prepare("
        SELECT tm.municipality,
               COALESCE(SUM(mr.surviving_seedlings), 0) AS alive,
               COALESCE(SUM(mr.dead_seedlings), 0)      AS dead
        FROM technician_municipalities tm
        LEFT JOIN farmers f
               ON f.municipality = tm.municipality
        LEFT JOIN monitoring_records mr
               ON mr.farmer_id = f.farmer_id
              AND mr.technician_id = :tid_rec
              AND mr.record_id = (
                    SELECT mr2.record_id
                    FROM monitoring_records mr2
                    WHERE mr2.allocation_id = mr.allocation_id
                      AND mr2.technician_id = :tid_latest
                    ORDER BY mr2.visit_date DESC, mr2.record_id DESC
                    LIMIT 1
              )
        WHERE tm.technician_id = :tid_assigned
        GROUP BY tm.municipality
        ORDER BY tm.municipality ASC
    ");
    $stmtSr->execute([
        ':tid_rec'      => $current_tech_id,
        ':tid_latest'   => $current_tech_id,
        ':tid_assigned' => $current_tech_id,
    ]);

    foreach ($stmtSr->fetchAll() as $row) {
        $alive = (int)$row['alive'];
        $dead  = (int)$row['dead'];
        $total = $alive + $dead;
        $srMunicipalities[] = [
            'municipality' => $row['municipality'],
            'monitored'    => $total,
            'alive'        => $alive,
            'dead'         => $dead,
            'rate'         => $total > 0 ? ($alive / $total) * 100 : 0.0,
        ];
        $srTotals['alive']     += $alive;
        $srTotals['dead']      += $dead;
        $srTotals['monitored'] += $total;
    }
    $srTotals['rate'] = $srTotals['monitored'] > 0
        ? ($srTotals['alive'] / $srTotals['monitored']) * 100
        : 0.0;
} catch (Exception $e) {
    // Kept separate so a problem here never breaks the rest of the dashboard.
    $srError = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Technician Dashboard | PCA</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <style>
        /* ===== Base styles (embedded; replaces Bootstrap) ===== */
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
        @media (min-width: 1200px) { h1 { font-size: 2.5rem; } h2 { font-size: 2rem; } h3 { font-size: 1.75rem; } h4 { font-size: 1.5rem; } }
        p { margin-top: 0; margin-bottom: 1rem; }
        ul { margin-top: 0; margin-bottom: 1rem; padding-left: 2rem; }
        a { color: #0d6efd; text-decoration: underline; }
        a:hover { color: #0a58ca; }
        img, svg { vertical-align: middle; }
        label { display: inline-block; }
        button, input { margin: 0; font-family: inherit; font-size: inherit; line-height: inherit; }
        button { border-radius: 0; }
        table { border-collapse: collapse; }
        th { text-align: left; }
        [hidden] { display: none !important; }

        /* Small helpers */
        .small { font-size: .875em; }
        .text-end { text-align: right !important; }
        .text-uppercase { text-transform: uppercase !important; }
        .fw-bold { font-weight: 700 !important; }
        .fw-semibold { font-weight: 600 !important; }
        .text-muted { color: rgba(33, 37, 41, .75) !important; }
        .text-dark { color: #212529 !important; }
        .text-primary { color: #0d6efd !important; }
        .text-success { color: #198754 !important; }
        .text-warning { color: #ffc107 !important; }
        .text-danger { color: #dc3545 !important; }
        .icon-sm { margin-right: .25rem; }
        .icon-md { margin-right: .5rem; }

        /* Page shell (sidebar + main) */
        .app-shell { width: 100%; padding-right: 12px; padding-left: 12px; margin-right: auto; margin-left: auto; }
        .app-row { display: flex; flex-wrap: wrap; margin-right: -12px; margin-left: -12px; }
        .app-row > * { flex-shrink: 0; width: 100%; max-width: 100%; padding-right: 12px; padding-left: 12px; }

        /* Grids */
        .stat-row { display: grid; grid-template-columns: 1fr; gap: 1rem; margin-bottom: 1.5rem; }
        .sr-row { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; }
        .form-grid { display: grid; grid-template-columns: 1fr; gap: 1rem; }
        .form-full { grid-column: 1 / -1; }
        @media (min-width: 576px) { .stat-row { grid-template-columns: repeat(3, 1fr); } }
        @media (min-width: 768px) { .sr-row { grid-template-columns: repeat(4, 1fr); } .form-grid { grid-template-columns: repeat(2, 1fr); } }

        /* Buttons */
        .btn { display: inline-block; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; text-align: center; text-decoration: none; vertical-align: middle; cursor: pointer; user-select: none; background-color: transparent; border: 1px solid transparent; border-radius: .375rem; transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out, box-shadow .15s ease-in-out; }
        .btn:disabled { pointer-events: none; opacity: .65; }
        .btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
        .btn-gap { margin-left: .25rem; }
        .btn-success { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-success:hover { color: #fff; background-color: #157347; border-color: #146c43; }
        .btn-secondary { color: #fff; background-color: #6c757d; border-color: #6c757d; }
        .btn-secondary:hover { color: #fff; background-color: #5c636a; border-color: #565e64; }
        .btn-outline-success { color: #198754; border-color: #198754; }
        .btn-outline-success:hover { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-outline-secondary { color: #6c757d; border-color: #6c757d; }
        .btn-outline-secondary:hover { color: #fff; background-color: #6c757d; border-color: #6c757d; }
        .btn:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(25, 135, 84, .35); }

        /* Cards */
        .card { position: relative; display: flex; flex-direction: column; min-width: 0; word-wrap: break-word; background-color: #fff; background-clip: border-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .375rem; }
        .card-header { padding: .5rem 1rem; margin-bottom: 0; background-color: rgba(33, 37, 41, .03); border-bottom: 1px solid rgba(0, 0, 0, .175); }
        .card-header:first-child { border-radius: calc(.375rem - 1px) calc(.375rem - 1px) 0 0; }
        .card-header-row { display: flex; justify-content: space-between; align-items: center; }
        .card-header-row h5 { margin: 0; }
        .card-body { flex: 1 1 auto; padding: 1rem; }
        .card-body-flush { padding: 0; }
        .card-title { margin-bottom: .5rem; }
        .card-subtitle { margin-top: 0; margin-bottom: .5rem; }
        .card-flat { border: 0 !important; box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .075) !important; }
        .card-message { margin: 0; }
        .section-card { margin-bottom: 1.5rem; }
        .pending-section { margin-bottom: 3rem; }
        .card-info { margin-bottom: 1rem; background-color: #f8f9fa; border-color: #f8f9fa; }
        .card-info-title { margin-bottom: .5rem; }

        /* Survival summary */
        .sr-label { margin-bottom: .25rem; }
        .sr-value { margin: 0; font-weight: 700; }
        .collapse-panel { display: none; margin-top: 1.5rem; }
        .collapse-panel.open { display: block; }

        /* Tables */
        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .data-table { width: 100%; margin-bottom: 0; color: #212529; }
        .data-table th, .data-table td { padding: .5rem; vertical-align: middle; border-bottom: 1px solid #dee2e6; }
        .data-table thead th { background-color: #f8f9fa; color: #000; vertical-align: bottom; }
        .data-table tbody { border-top: 2px solid currentColor; }
        .data-table tbody tr:hover > td { background-color: rgba(33, 37, 41, .075); }

        /* Pending visits list */
        .pending-row { display: flex; align-items: center; }
        .pending-info { flex-grow: 1; }
        .pending-name { margin-bottom: .25rem; font-weight: 700; }
        .pending-meta { margin-bottom: .25rem; font-size: .875em; }
        .meta-sep { margin: 0 .25rem; }
        .date-day { font-size: 1.25rem; }
        .status-wrap { margin-top: .25rem; }
        .pending-actions { margin-left: auto; text-align: right; flex-shrink: 0; }
        .empty-state { padding: 3rem 0; text-align: center; }
        .empty-text { margin-top: 1rem; }

        /* Badges */
        .badge { display: inline-block; padding: .35em .65em; font-size: .75em; font-weight: 700; line-height: 1; color: #fff; text-align: center; white-space: nowrap; vertical-align: baseline; border-radius: .375rem; }
        .badge:empty { display: none; }
        .badge-pill { color: #212529; border-radius: 50rem; }
        .badge-location { margin-bottom: .25rem; color: #0a3622; background-color: #d1e7dd; border: 1px solid #a3cfbb; }

        /* Form controls */
        .form-control { display: block; width: 100%; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; background-color: #fff; background-clip: padding-box; border: 1px solid #ced4da; border-radius: .375rem; appearance: none; transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out; }
        .form-control:focus { outline: 0; }
        .form-control::placeholder { color: rgba(33, 37, 41, .75); opacity: 1; }

        /* Modal */
        .modal { display: none; position: fixed; top: 0; left: 0; z-index: 1055; width: 100%; height: 100%; overflow-x: hidden; overflow-y: auto; background-color: rgba(0, 0, 0, .5); outline: 0; }
        .modal.open { display: block; }
        .modal-dialog { position: relative; width: auto; margin: .5rem; }
        @media (min-width: 576px) { .modal-dialog { max-width: 500px; margin: 1.75rem auto; } }
        @media (min-width: 992px) { .modal-lg { max-width: 800px; } }
        .modal-content { display: flex; flex-direction: column; width: 100%; background-color: #fff; background-clip: padding-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .5rem; outline: 0; }
        .modal-header { display: flex; flex-shrink: 0; align-items: center; padding: 1rem; border-bottom: 1px solid #dee2e6; border-radius: calc(.5rem - 1px) calc(.5rem - 1px) 0 0; }
        .modal-header-success { background-color: #198754 !important; color: #fff !important; }
        .modal-title { margin-bottom: 0; line-height: 1.5; }
        .modal-close { margin-left: auto; padding: 0 .25rem; font-size: 1.75rem; line-height: 1; color: #fff; background: none; border: 0; opacity: .85; cursor: pointer; }
        .modal-close:hover { opacity: 1; }
        .modal-body { position: relative; flex: 1 1 auto; padding: 1rem; }
        .modal-footer { display: flex; flex-wrap: wrap; flex-shrink: 0; align-items: center; justify-content: flex-end; gap: .5rem; padding: .75rem; background-color: #f8f9fa; border-top: 1px solid #dee2e6; border-radius: 0 0 calc(.5rem - 1px) calc(.5rem - 1px); }
    </style>
    <link rel="stylesheet" href="technician_dashboard.css">
    <style>
        .date-badge { margin-right: 1rem; flex-shrink: 0; min-width: 65px; text-align: center; background: #d8f3dc; color: #1b4332; border-radius: 10px; padding: 10px; border: 1px solid #eee; }
        .pending-card { padding: 1rem; border-bottom: 1px solid #dee2e6; transition: transform 0.15s ease, box-shadow 0.15s ease; }
        .pending-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.1) !important; }
        .modal-header { border-bottom: 2px solid #28a745; }
        .form-label { display: inline-block; font-weight: 500; color: #333; margin-bottom: 6px; }
        .form-control:focus, .form-select:focus { border-color: #28a745; box-shadow: 0 0 0 0.2rem rgba(40, 167, 69, 0.25); }
        .btn-outline-success:hover { background-color: #198754; border-color: rgba(40, 167, 69, 0.5); color: white; }
        .btn-success:focus { box-shadow: 0 0 0 0.25rem rgba(40, 167, 69, 0.5); }

        /* Messenger-style notification badge, upper right of the menu name */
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

        /* User Manual button + modal */
        .portal-actions { display: inline-flex; align-items: center; flex-wrap: wrap; gap: .75rem; }
        .manual-toc { display: flex; flex-wrap: wrap; gap: .4rem; margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid #dee2e6; }
        .manual-toc a { font-size: .8rem; padding: .2rem .6rem; border-radius: 50rem; background: #d8f3dc; color: #1b4332; text-decoration: none; }
        .manual-toc a:hover { background: #b7e4c7; color: #1b4332; }
        .manual-body { max-height: 70vh; overflow-y: auto; }
        .manual-section { margin-bottom: 1.5rem; scroll-margin-top: 8px; }
        .manual-section h6 { color: #1b4332; font-weight: 700; font-size: 1.05rem; margin-bottom: .4rem; }
        .manual-section h6 i { margin-right: .4rem; color: #198754; }
        .manual-section p { margin-bottom: .5rem; }
        .manual-section ol { margin: 0 0 .5rem; padding-left: 1.4rem; }
        .manual-section li { margin-bottom: .25rem; }
    </style>
</head>
<body>
    <div id="technicianOfflinePreparation" role="status" aria-live="polite" hidden style="position:sticky;top:0;z-index:1100;background:#fff3cd;color:#664d03;padding:10px 16px;"></div>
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
            <p class="nav-welcome">Welcome, <?php echo htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php" class="active">Dashboard</a></li>
            <li><a href="technician_farmers.php">Beneficiary List</a></li>
            <li><a href="allocate_resources.php">Allocate Seeds</a></li>
            <li><a href="technician_schedules.php">Schedules<?= scheduleNavBadge($pendingScheduleCount) ?></a></li>
            <li><a href="technician_reports.php">Reports</a></li>
            <li><a href="survival_rate.php">Survival Rate</a></li>
            <li><a href="technician_profile.php">Profile</a></li>
            <li><a href="technician_logout.php">Log Out</a></li>
        </ul>
    </aside>

        <main class="main-content">
            <div class="page-header">
                <h1>Welcome, <?php echo htmlspecialchars($full_name); ?></h1>
                <div class="portal-actions">
                    <span class="page-badge">Technician Portal</span>
                    <button type="button" class="btn btn-outline-success btn-sm" id="openManualBtn" aria-haspopup="dialog">
                        <i class="bi bi-book icon-sm"></i>User Manual
                    </button>
                </div>
            </div>

            <div class="stat-row">
                <div class="card stat-card card-flat">
                        <div class="card-body">
                            <h6 class="card-subtitle text-muted">Total Assigned</h6>
                            <h2 class="card-title fw-bold text-primary"><?= $stats['total_assigned'] ?? 0; ?></h2>
                        </div>
                    </div>
                <div class="card stat-card card-flat">
                        <div class="card-body">
                            <h6 class="card-subtitle text-muted">Pending Visits</h6>
                            <h2 class="card-title fw-bold text-warning"><?= $stats['pending_count'] ?? 0; ?></h2>
                        </div>
                    </div>
                <div class="card stat-card card-flat">
                        <div class="card-body">
                            <h6 class="card-subtitle text-muted">Completed Reports</h6>
                            <h2 class="card-title fw-bold text-success"><?= $stats['completed_count'] ?? 0; ?></h2>
                        </div>
                    </div>
            </div>

            <div class="card card-flat section-card">
                <div class="card-header card-header-row">
                    <h5><i class="bi bi-graph-up-arrow icon-md"></i>Survival Rate Summary</h5>
                    <button class="btn btn-sm btn-outline-success" type="button" data-toggle-target="#survivalByMunicipality" aria-expanded="false" aria-controls="survivalByMunicipality">
                        <i class="bi bi-table icon-sm"></i>View per Municipality
                    </button>
                </div>
                <div class="card-body">
                    <?php if ($srError !== null): ?>
                        <p class="text-muted card-message">Survival rate summary is currently unavailable.</p>
                    <?php elseif (empty($srMunicipalities)): ?>
                        <p class="text-muted card-message">No municipalities are assigned to you yet.</p>
                    <?php else: ?>
                        <div class="sr-row">
                            <div class="sr-item">
                                <h6 class="sr-label text-muted">Total Seedlings Monitored</h6>
                                <h3 class="sr-value text-primary"><?= number_format($srTotals['monitored']); ?></h3>
                            </div>
                            <div class="sr-item">
                                <h6 class="sr-label text-muted">Total Alive</h6>
                                <h3 class="sr-value text-success"><?= number_format($srTotals['alive']); ?></h3>
                            </div>
                            <div class="sr-item">
                                <h6 class="sr-label text-muted">Total Dead</h6>
                                <h3 class="sr-value text-danger"><?= number_format($srTotals['dead']); ?></h3>
                            </div>
                            <div class="sr-item">
                                <h6 class="sr-label text-muted">Overall Survival Rate</h6>
                                <h3 class="sr-value text-success"><?= number_format($srTotals['rate'], 2); ?>%</h3>
                            </div>
                        </div>

                        <div class="collapse-panel" id="survivalByMunicipality">
                            <div class="table-responsive">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Municipality</th>
                                            <th class="text-end">Total Monitored</th>
                                            <th class="text-end">Alive</th>
                                            <th class="text-end">Dead</th>
                                            <th class="text-end">Survival Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($srMunicipalities as $m): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($m['municipality']); ?></td>
                                            <td class="text-end"><?= number_format($m['monitored']); ?></td>
                                            <td class="text-end"><?= number_format($m['alive']); ?></td>
                                            <td class="text-end"><?= number_format($m['dead']); ?></td>
                                            <td class="text-end fw-semibold"><?= number_format($m['rate'], 2); ?>%</td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card pending-section">
                <div class="card-header card-header-row">
                    <h5><i class="bi bi-clock-history icon-md"></i>Pending Visits</h5>
                    <a href="technician_schedules.php" class="btn btn-sm btn-outline-success">View All</a>
                </div>
                <div class="card-body card-body-flush">
                    <?php if (!empty($tasks)): ?>
                        <?php foreach ($tasks as $task):
                            $fid = (int)$task['farmer_id'];
                            $sid = (int)$task['schedule_id'];
                            $hasAllocations = (int)$task['allocation_count'] > 0;
                            $hasEligible = ($eligibleCountByFarmer[$fid] ?? 0) > 0;
                        ?>
                        <div class="pending-card">
                            <div class="pending-row">
                                <div class="date-badge">
                                    <div class="fw-bold date-day"><?= date('d', strtotime($task['scheduled_date'])); ?></div>
                                    <div class="small text-uppercase"><?= date('M', strtotime($task['scheduled_date'])); ?></div>
                                </div>
                                <div class="pending-info">
                                    <h6 class="pending-name"><?= htmlspecialchars($task['first_name'] . ' ' . $task['last_name']); ?></h6>
                                    <p class="pending-meta text-muted">
                                        <i class="bi bi-geo-alt icon-sm"></i><?= htmlspecialchars($task['barangay']); ?>
                                        <span class="meta-sep">|</span>
                                        <i class="bi bi-card-text icon-sm"></i><?= htmlspecialchars($task['task_description']); ?>
                                    </p>
                                    <?php if (!empty($task['visit_location'])): ?>
                                        <span class="badge badge-location">
                                            <i class="bi bi-geo-alt-fill icon-sm"></i><?= htmlspecialchars($task['visit_location']); ?>
                                        </span>
                                    <?php endif; ?>
                                    <div class="status-wrap">
                                        <span class="badge badge-pill" style="background-color: <?= $task['visit_status'] === 'In Progress' ? '#fff3cd' : '#d8f3dc'; ?>; border: 1px solid <?= $task['visit_status'] === 'In Progress' ? '#ffeeba' : '#b7e4c7'; ?>;">
                                            <?= htmlspecialchars($task['visit_status']); ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="pending-actions">
                                    <?php if ($hasAllocations): ?>
                                        <?php if ($hasEligible): ?>
                                            <a href="technician_schedules.php?start_visit=<?= $sid; ?>#schedule-<?= $sid; ?>"
                                               class="btn btn-success btn-sm start-visit-btn">
                                                <i class="bi bi-play-circle icon-sm"></i>Start Visit
                                            </a>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-outline-secondary btn-sm" disabled title="All batches have completed the 3-year monitoring period.">
                                                <i class="bi bi-check-circle icon-sm"></i>Monitoring complete
                                            </button>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <a href="allocate_resources.php?farmer_id=<?= $fid; ?>" class="btn btn-outline-success btn-sm">
                                            <i class="bi bi-plus-circle icon-sm"></i>Allocate First
                                        </a>
                                    <?php endif; ?>
                                    <button type="button"
                                        class="btn btn-outline-success btn-sm btn-gap"
                                        data-modal-open="rescheduleModal"
                                        data-scheduleid="<?= $sid; ?>"
                                        data-farmername="<?= htmlspecialchars($task['first_name'] . ' ' . $task['last_name']); ?>"
                                        data-currentdate="<?= htmlspecialchars($task['scheduled_date']); ?>">
                                        <i class="bi bi-calendar-event icon-sm"></i>Reschedule
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="bi bi-check-circle text-success" style="font-size: 3rem;"></i>
                            <p class="text-muted empty-text">No pending visits. Great job!</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<!-- Reschedule Modal -->
<div class="modal" id="rescheduleModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="rescheduleTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form id="rescheduleForm" action="process_schedule_status.php" method="POST">
            <div class="modal-content">
                <div class="modal-header modal-header-success">
                    <h5 class="modal-title" id="rescheduleTitle"><i class="bi bi-calendar-event icon-md"></i>Reschedule Visit</h5>
                    <button type="button" class="modal-close" data-modal-close aria-label="Close">&times;</button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="schedule_id" id="reschedule_schedule_id">
                    <input type="hidden" name="new_status" value="Pending Reschedule">
                    <div class="form-grid">
                        <div class="form-full">
                            <div class="card card-info">
                                <div class="card-body">
                                    <h6 class="card-info-title text-muted"><i class="bi bi-person icon-sm"></i>Beneficiary</h6>
                                    <p id="reschedule_farmer_name" class="fw-bold text-dark"></p>
                                </div>
                            </div>
                        </div>
                        <div>
                            <label class="form-label">New Visit Date</label>
                            <input type="date" name="new_date" id="reschedule_new_date" class="form-control" required>
                        </div>
                        <div>
                            <label class="form-label">Reason</label>
                            <input type="text" name="reschedule_reason" id="reschedule_reason_input" class="form-control" placeholder="Optional note (e.g., beneficiary requested)">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-modal-close>Cancel</button>
                    <button type="submit" class="btn btn-success">Save Reschedule</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- User Manual Modal -->
<div class="modal" id="manualModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="manualTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header modal-header-success">
                <h5 class="modal-title" id="manualTitle"><i class="bi bi-book icon-md"></i>Technician User Manual</h5>
                <button type="button" class="modal-close" data-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="modal-body manual-body" id="manualBody">
                <p class="text-muted">This guide explains how to use each part of the Technician Portal. Pick a topic to jump to it.</p>
                <nav class="manual-toc" aria-label="Manual topics">
                    <a href="#man-dashboard">Dashboard</a>
                    <a href="#man-beneficiary">Beneficiary List</a>
                    <a href="#man-allocate">Allocate Seeds</a>
                    <a href="#man-location">Designate Farm Location</a>
                    <a href="#man-schedules">Schedules</a>
                    <a href="#man-reports">Reports</a>
                    <a href="#man-survival">Survival Rate</a>
                    <a href="#man-profile">Profile</a>
                </nav>

                <section class="manual-section" id="man-dashboard">
                    <h6><i class="bi bi-speedometer2"></i>1. Dashboard</h6>
                    <p>After you log in, you land on the Dashboard. It gives you an overview of your work:</p>
                    <ol>
                        <li><strong>Total Assigned</strong> shows the beneficiaries assigned to you.</li>
                        <li><strong>Pending Visits</strong> shows your upcoming farm visits. The Pending Visits list below the summary shows each visit's date and beneficiary so you can see what is next.</li>
                        <li><strong>Completed Reports</strong> shows the monitoring reports you have already submitted.</li>
                        <li><strong>Survival Rate Summary</strong> shows the total seedlings monitored, total alive, total dead, and the overall survival rate.</li>
                    </ol>
                </section>

                <section class="manual-section" id="man-beneficiary">
                    <h6><i class="bi bi-people"></i>2. Beneficiary List</h6>
                    <p>Use this page to see and manage the beneficiaries assigned to you.</p>
                    <ol>
                        <li>Open <strong>Beneficiary List</strong> from the sidebar to view all beneficiaries you are handling.</li>
                        <li>To add a beneficiary who has applied to the coconut seedling program, add them as a new beneficiary and complete their profile information.</li>
                        <li>Once the beneficiary is registered, create an account for them so they can view their own information and records.</li>
                    </ol>
                </section>

                <section class="manual-section" id="man-allocate">
                    <h6><i class="bi bi-box-seam"></i>3. Allocate Seeds</h6>
                    <p>Use this page to give the seedlings you received from the PCA to your beneficiaries.</p>
                    <ol>
                        <li>Open <strong>Allocate Seeds</strong> from the sidebar.</li>
                        <li>Select the beneficiary.</li>
                        <li>Choose the seedling variety.</li>
                        <li>Enter the quantity to be distributed, then save.</li>
                    </ol>
                    <p>The system records the distribution and links it to the beneficiary and the matching batch, so you and the administrator can track how many seedlings each beneficiary received.</p>
                </section>

                <section class="manual-section" id="man-location">
                    <h6><i class="bi bi-geo-alt"></i>4. Designate Farm Location</h6>
                    <p>This is on the Allocate Seeds page. Use it to record the actual location of a beneficiary's farm.</p>
                    <ol>
                        <li>Select a <strong>Municipality</strong>. Then, if you want, filter by <strong>Barangay</strong>. The map shows beneficiaries in that area who already received seedlings.</li>
                        <li>Select a beneficiary. Their farm information and map location are displayed.</li>
                        <li>Save the farm's <strong>latitude and longitude</strong> so the real farm location is recorded and shown on the map.</li>
                        <li>Check the seedling information by batch: seedlings given, planted, alive, dead, and the survival rate, plus the latest monitoring date and status.</li>
                    </ol>
                    <p>The saved location can be used as a reference during future monitoring visits and reports.</p>
                </section>

                <section class="manual-section" id="man-schedules">
                    <h6><i class="bi bi-calendar-event"></i>5. Schedules</h6>
                    <p>Use this page to plan your farm visits and carry out monitoring. The red number beside <strong>Schedules</strong> in the sidebar shows pending visits.</p>
                    <ol>
                        <li>Open <strong>Schedules</strong> from the sidebar.</li>
                        <li>Select the municipality and barangay, choose the beneficiary, and set the date of the farm visit.</li>
                        <li>On the day of the visit, start the visit from the Schedules page and fill in the monitoring form. On a beneficiary's second or later visit, the form shows the previous height and leaf count so you can see the change.</li>
                        <li>To move a visit to another day, use the reschedule option on that visit in the Pending Visits list, pick the new date, and save.</li>
                    </ol>
                </section>

                <section class="manual-section" id="man-reports">
                    <h6><i class="bi bi-file-earmark-text"></i>6. Reports</h6>
                    <p>Use this page to review the monitoring reports you have already submitted.</p>
                    <ol>
                        <li>Open <strong>Reports</strong> from the sidebar.</li>
                        <li>Each report shows what was collected during the farm visit: seedlings monitored, alive and dead seedlings, growth conditions, and other monitoring information.</li>
                    </ol>
                </section>

                <section class="manual-section" id="man-survival">
                    <h6><i class="bi bi-graph-up"></i>7. Survival Rate</h6>
                    <p>Use this page to follow how seedlings are doing in the municipalities assigned to you.</p>
                    <ol>
                        <li>Open <strong>Survival Rate</strong> from the sidebar.</li>
                        <li>Read the number of alive and dead seedlings and the survival rate for each municipality.</li>
                        <li>Compare municipalities to see which areas are performing well and which need attention.</li>
                    </ol>
                </section>

                <section class="manual-section" id="man-profile">
                    <h6><i class="bi bi-person-circle"></i>8. Profile</h6>
                    <p>Use this page to manage your own account.</p>
                    <ol>
                        <li>Open <strong>Profile</strong> from the sidebar.</li>
                        <li>Edit your personal and account details.</li>
                        <li>Change your username and password when needed.</li>
                        <li>Update your profile picture, then save your changes.</li>
                    </ol>
                    <p>When you are done, choose <strong>Log Out</strong> from the sidebar.</p>
                </section>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-modal-close>Close</button>
            </div>
        </div>
    </div>
</div>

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

// Collapsible panels (e.g. Survival Rate "View per Municipality")
document.querySelectorAll('[data-toggle-target]').forEach((btn) => {
    btn.addEventListener('click', () => {
        const target = document.querySelector(btn.getAttribute('data-toggle-target'));
        if (!target) return;
        const isOpen = target.classList.toggle('open');
        btn.setAttribute('aria-expanded', String(isOpen));
    });
});

// Reschedule modal
const resModal = document.getElementById('rescheduleModal');

function openModal(modal) {
    modal.classList.add('open');
    modal.removeAttribute('aria-hidden');
    document.body.classList.add('modal-open');
}

function closeModal(modal) {
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('modal-open');
}

if (resModal) {
    document.querySelectorAll('[data-modal-open="rescheduleModal"]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.getElementById('reschedule_schedule_id').value = btn.getAttribute('data-scheduleid');
            document.getElementById('reschedule_farmer_name').innerText = btn.getAttribute('data-farmername');
            const currentDate = btn.getAttribute('data-currentdate');
            if (currentDate) document.getElementById('reschedule_new_date').value = currentDate.split(' ')[0];
            const reasonInput = document.getElementById('reschedule_reason_input');
            if (reasonInput) reasonInput.value = '';
            openModal(resModal);
        });
    });

    resModal.querySelectorAll('[data-modal-close]').forEach((btn) => {
        btn.addEventListener('click', () => closeModal(resModal));
    });

    // Click on the dark backdrop closes the modal
    resModal.addEventListener('click', (event) => {
        if (event.target === resModal) closeModal(resModal);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && resModal.classList.contains('open')) closeModal(resModal);
    });
}

// User Manual modal
const manualModal = document.getElementById('manualModal');
if (manualModal) {
    const manualBody = document.getElementById('manualBody');
    document.getElementById('openManualBtn')?.addEventListener('click', () => {
        openModal(manualModal);
        if (manualBody) manualBody.scrollTop = 0;
    });
    manualModal.querySelectorAll('[data-modal-close]').forEach((btn) => {
        btn.addEventListener('click', () => closeModal(manualModal));
    });
    manualModal.addEventListener('click', (event) => {
        if (event.target === manualModal) closeModal(manualModal);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && manualModal.classList.contains('open')) closeModal(manualModal);
    });
    // Topic links scroll inside the modal instead of jumping the page
    manualModal.querySelectorAll('.manual-toc a').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            const target = manualModal.querySelector(link.getAttribute('href'));
            if (target && manualBody) manualBody.scrollTo({ top: target.offsetTop - manualBody.offsetTop, behavior: 'smooth' });
        });
    });
}
</script>
<script src="../assets/js/technician-offline-storage.js"></script>
<script src="../assets/js/technician-dashboard-offline.js"></script>
</body>
</html>
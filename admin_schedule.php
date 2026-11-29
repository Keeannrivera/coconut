<?php
session_start();
require_once './database/db_connect.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

$full_name = $_SESSION['full_name'];

$filterDate = null;
if (isset($_GET['filter_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['filter_date'])) {
    $filterDate = $_GET['filter_date'];
}

$filterTechnician = null;
if (isset($_GET['filter_technician']) && trim($_GET['filter_technician']) !== '') {
    $filterTechnician = trim($_GET['filter_technician']);
}

$filterMunicipality = null;
if (isset($_GET['filter_municipality']) && trim($_GET['filter_municipality']) !== '') {
    $filterMunicipality = trim($_GET['filter_municipality']);
}

$filterFarmer = null;
if (isset($_GET['filter_farmer']) && trim($_GET['filter_farmer']) !== '') {
    $filterFarmer = trim($_GET['filter_farmer']);
}

$filterStatus = null;
if (isset($_GET['filter_status']) && trim($_GET['filter_status']) !== '') {
    $filterStatus = trim($_GET['filter_status']);
}

$hasScheduleFilter = ($filterDate !== null || $filterTechnician !== null || $filterMunicipality !== null || $filterFarmer !== null || $filterStatus !== null);

// /**
//  * Builds an AND-ed name predicate for a free-text search box.
//  *
//  * The same box can be filled from the suggestions ("Celia Castro"), typed by
//  * hand as a fragment ("cel") or copied from the table ("Castro, Celia"). A
//  * single CONCAT comparison only ever matched one of those spellings - picking a
//  * beneficiary from the list returned zero rows - so the query is split on
//  * spaces/commas and every token must hit one of the person's name columns.
//  *
//  * @param string   $search   Raw text from the filter input.
//  * @param string[] $columns  Qualified name columns to search (e.g. f.first_name).
//  * @param array    $params   Placeholder values, appended in placeholder order.
//  * @return string|null  SQL fragment, or null when the search has no tokens.
//  */
function buildNameSearch($search, array $columns, array &$params) {
    $tokens = preg_split('/[\s,]+/', trim((string)$search), -1, PREG_SPLIT_NO_EMPTY);
    if (empty($tokens)) {
        return null;
    }

    $clauses = [];
    foreach ($tokens as $token) {
        $alternatives = [];
        foreach ($columns as $column) {
            $alternatives[] = "$column LIKE ?";
            $params[] = '%' . $token . '%';
        }
        $clauses[] = '(' . implode(' OR ', $alternatives) . ')';
    }

    return implode(' AND ', $clauses);
}
function jsonForScript($value) {
    return json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
    );
}

function fetchAllSchedules($pdo, $filters = []) {
    $where = ["1=1"];
    $params = [];

    if (!empty($filters['date'])) {
        $where[] = "ms.scheduled_date = ?";
        $params[] = $filters['date'];
    }
    if (!empty($filters['technician'])) {
        $technicianSql = buildNameSearch(
            $filters['technician'],
            ['t.first_name', 't.middle_name', 't.last_name'],
            $params
        );
        if ($technicianSql !== null) {
            $where[] = $technicianSql;
        }
    }
    if (!empty($filters['municipality'])) {
        $where[] = "f.municipality LIKE ?";
        $params[] = "%" . $filters['municipality'] . "%";
    }
    if (!empty($filters['farmer'])) {
        $farmerSql = buildNameSearch(
            $filters['farmer'],
            ['f.first_name', 'f.middle_name', 'f.last_name'],
            $params
        );
        if ($farmerSql !== null) {
            $where[] = $farmerSql;
        }
    }
    if (!empty($filters['status'])) {
        $where[] = "ms.status = ?";
        $params[] = $filters['status'];
    }

    $whereSQL = implode(' AND ', $where);

    $sql = "
        SELECT 
            ms.schedule_id,
            ms.farmer_id,
            ms.technician_id,
            ms.scheduled_date,
            ms.task_description,
            ms.status,
            ms.created_at,
            CONCAT(f.last_name, ', ', f.first_name) as farmer_name,
            t.full_name as technician_name,
            f.municipality as farmer_municipality,
            GROUP_CONCAT(CONCAT(cs.seedling_name, ' (', fa.quantity_given, ')') SEPARATOR ', ') as allocation_info
        FROM monitoring_schedules ms
        LEFT JOIN farmers f ON ms.farmer_id = f.farmer_id
        LEFT JOIN technicians t ON ms.technician_id = t.technician_id
        LEFT JOIN farmer_allocations fa ON f.farmer_id = fa.farmer_id AND fa.technician_id = ms.technician_id
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        WHERE {$whereSQL}
        GROUP BY ms.schedule_id
        ORDER BY ms.scheduled_date ASC, ms.created_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function normalizeScheduleStatus($status) {
    $normalized = trim((string)$status);
    $map = [
        'Completed' => 'Complete',
        'Pending Reschedule' => 'Pending',
        'Rescheduled' => 'Pending',
        'In Progress' => 'In Progress',
        'Pending' => 'Pending',
        'Cancelled' => 'Cancelled',
    ];

    return $map[$normalized] ?? ($normalized !== '' ? $normalized : 'Pending');
}

function renderScheduleRow($schedule) {
    $status_value = normalizeScheduleStatus($schedule['status']);
    $status_class = strtolower(str_replace(' ', '-', $status_value));
    if ($status_value == 'Pending') $status_class = 'pending';
    if ($status_value == 'Complete') $status_class = 'completed';

    $farmer_name = (string)($schedule['farmer_name'] ?? '');
    $technician_name = (string)($schedule['technician_name'] ?? '');
    $municipality = (string)($schedule['farmer_municipality'] ?? '');
    $allocation_info = (string)($schedule['allocation_info'] ?? '');

    ob_start();
    ?>
    <tr id="row-<?php echo $schedule['schedule_id']; ?>" data-updated="<?php echo htmlspecialchars($schedule['status'] . '|' . $schedule['scheduled_date']); ?>">
        <td><strong style="color: #1b4332;"><?php echo htmlspecialchars($farmer_name); ?></strong></td>
        <td><?php echo htmlspecialchars($technician_name); ?></td>
        <td><?php echo $municipality !== '' ? htmlspecialchars($municipality) : '<span style="color: #999;">—</span>'; ?></td>
        <td><?php echo $allocation_info !== '' ? htmlspecialchars($allocation_info) : '<span style="color: #999;">No data</span>'; ?></td>
        <td><strong><?php echo date('M d, Y', strtotime($schedule['scheduled_date'])); ?></strong></td>
        <td>
            <span class="status-badge status-<?php echo $status_class; ?>"><?php echo htmlspecialchars($status_value); ?></span>
        </td>
        <td class="action-cell" id="action-<?php echo $schedule['schedule_id']; ?>">
            <?php if ($schedule['status'] == 'Completed' || $schedule['status'] == 'Cancelled' || $schedule['status'] == 'Rescheduled'): ?>
                <span style="color: #999; font-size: 11px;">No Action</span>
            <?php else: ?>
                <button class="btn-reschedule" onclick="showRescheduleForm(<?php echo $schedule['schedule_id']; ?>, '<?php echo $schedule['scheduled_date']; ?>', '<?php echo addslashes($farmer_name); ?>', '<?php echo addslashes($technician_name); ?>')">
                    Reschedule
                </button>
            <?php endif; ?>
        </td>
    </tr>
    <?php
    return ob_get_clean();
}

function renderScheduleTableBody($schedules) {
    if (empty($schedules)) {
        return '<tr id="empty-row"><td colspan="7"><div class="empty-state"><h3>No Schedules Found</h3><p>There are no monitoring schedules created yet.</p></div></td></tr>';
    }
    $html = '';
    foreach ($schedules as $schedule) {
        $html .= renderScheduleRow($schedule);
    }
    return $html;
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajax_reschedule') {

    ob_start();

    $schedule_id = (int)$_POST['schedule_id'];
    $new_date = $_POST['new_date'];
    $reason = $_POST['reason'];
    $notes = $_POST['notes'] ?? '';

    $reason_text = $reason;
    if ($reason == 'Other') {
        $reason_text = $notes ?: 'Other reason specified';
    }

    try {
        $fetch_stmt = $pdo->prepare("SELECT * FROM monitoring_schedules WHERE schedule_id = ?");
        $fetch_stmt->execute([$schedule_id]);
        $old_schedule = $fetch_stmt->fetch();

        if ($old_schedule) {
            $archive_status = 'Rescheduled';
            $archive_note = " | Rescheduled on " . date('Y-m-d H:i:s') . " [" . $reason_text . "]";

            $update_stmt = $pdo->prepare("UPDATE monitoring_schedules SET status = ?, task_description = CONCAT(task_description, ?) WHERE schedule_id = ?");
            $update_stmt->execute([$archive_status, $archive_note, $schedule_id]);

            $insert_stmt = $pdo->prepare("INSERT INTO monitoring_schedules (farmer_id, technician_id, scheduled_date, task_description, status) VALUES (?, ?, ?, ?, 'Pending')");
            $inserted = $insert_stmt->execute([
                $old_schedule['farmer_id'],
                $old_schedule['technician_id'],
                $new_date,
                $old_schedule['task_description']
            ]);

            ob_end_clean();

            if ($inserted) {
                echo json_encode(['success' => true, 'message' => 'Schedule rescheduled successfully!']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Error: Unable to create new schedule.']);
            }
        } else {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'Original schedule not found.']);
        }
    } catch (PDOException $e) {
        ob_end_clean();
        echo json_encode(['success' => false, 'message' => 'Database Error: ' . htmlspecialchars($e->getMessage())]);
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'ajax_fetch_schedules') {
    ob_start();
    try {
        $ajaxFilters = [];
        if (!empty($_POST['filter_date'])) $ajaxFilters['date'] = $_POST['filter_date'];
        if (!empty($_POST['filter_technician'])) $ajaxFilters['technician'] = trim($_POST['filter_technician']);
        if (!empty($_POST['filter_municipality'])) $ajaxFilters['municipality'] = $_POST['filter_municipality'];
        if (!empty($_POST['filter_farmer'])) $ajaxFilters['farmer'] = $_POST['filter_farmer'];
        if (!empty($_POST['filter_status'])) $ajaxFilters['status'] = $_POST['filter_status'];

        $schedules = fetchAllSchedules($pdo, $ajaxFilters);
        $html = renderScheduleTableBody($schedules);
        $fingerprint = md5($html);

        ob_end_clean(); 

        echo json_encode([
            'success' => true,
            'html' => $html,
            'count' => count($schedules),
            'fingerprint' => $fingerprint
        ]);
    } catch (PDOException $e) {
        ob_end_clean();
        echo json_encode(['success' => false, 'message' => 'Database Error: ' . htmlspecialchars($e->getMessage())]);
    }
    exit();
}

try {
    $activeFilters = [];
    if ($filterDate !== null) $activeFilters['date'] = $filterDate;
    if ($filterTechnician !== null) $activeFilters['technician'] = $filterTechnician;
    if ($filterMunicipality !== null) $activeFilters['municipality'] = $filterMunicipality;
    if ($filterFarmer !== null) $activeFilters['farmer'] = $filterFarmer;
    if ($filterStatus !== null) $activeFilters['status'] = $filterStatus;

    $schedules = fetchAllSchedules($pdo, $activeFilters);

    $filterTechnicians = $pdo->query(
        "SELECT t.technician_id, t.full_name
         FROM technicians t
         WHERE t.technician_id IN (
             SELECT DISTINCT technician_id FROM monitoring_schedules WHERE technician_id IS NOT NULL
         )
         ORDER BY t.full_name"
    )->fetchAll(PDO::FETCH_ASSOC);

    $filterMunicipalities = $pdo->query(
        "SELECT DISTINCT f.municipality
         FROM monitoring_schedules ms
         JOIN farmers f ON f.farmer_id = ms.farmer_id
         WHERE f.municipality IS NOT NULL AND f.municipality != ''
         ORDER BY f.municipality"
    )->fetchAll(PDO::FETCH_COLUMN);

    $filterBeneficiaries = $pdo->query(
        "SELECT DISTINCT CONCAT(f.first_name, ' ', f.last_name) AS full_name
         FROM monitoring_schedules ms
         JOIN farmers f ON f.farmer_id = ms.farmer_id
         WHERE f.first_name IS NOT NULL AND f.first_name != ''
         ORDER BY full_name"
    )->fetchAll(PDO::FETCH_COLUMN);

    $filterStatuses = $pdo->query("SELECT DISTINCT status FROM monitoring_schedules WHERE status IS NOT NULL AND status != '' ORDER BY status")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

$today = date("F d, Y");
$time_now = date("h:i A");

$initialFingerprint = md5(renderScheduleTableBody($schedules));
?>

<!DOCTYPE html>
<html>
<head>
<title>Schedule Management - PCA Admin</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; font-family: "Segoe UI", Arial, sans-serif; }
body { display: flex; background: #f1f5f3; }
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
.nav a:hover { background: rgba(255,255,255,0.15); padding-left: 18px; }
.main { margin-left: 250px; padding: 30px; width: 100%; }
.header { margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; }
.header h1 { font-size: 22px; color: #1b4332; }
.header p { color: #666; font-size: 13px; }
.live-indicator { font-size: 12px; color: #2d6a4f; display: flex; align-items: center; gap: 6px; }
.live-dot { width: 8px; height: 8px; border-radius: 50%; background: #28a745; animation: pulse 1.5s infinite; }
@keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.3; } 100% { opacity: 1; } }
.panel { background: white; padding: 20px; border-radius: 14px; box-shadow: 0 6px 14px rgba(0,0,0,0.06); margin-bottom: 20px; }
.panel h3 { margin-bottom: 15px; color: #1b4332; }
.table-container { overflow-x: auto; margin-top: 15px; }
.schedule-table { width: 100%; border-collapse: collapse; font-size: 14px; }
.schedule-table th, .schedule-table td { padding: 12px 8px; text-align: left; border-bottom: 1px solid #eee; }
.schedule-table th { background: #f8f9fa; font-weight: 600; color: #1b4332; position: sticky; top: 0; }
.schedule-table tr:hover { background: #f8f9fa; }
.schedule-table tr.new-row { animation: highlightRow 2.5s ease-out; }
@keyframes highlightRow { 0% { background: #d4edda; } 100% { background: transparent; } }
.status-badge { padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; }
.status-scheduled { background: #17a2b8; color: white; }
.status-completed { background: #28a745; color: white; }
.status-pending-reschedule { background: #ffc107; color: #000; }
.status-cancelled { background: #dc3545; color: white; }
.status-rescheduled { background: #fd7b14; color: white; }
.status-in-progress { background: #6f42c1; color: white; }
.status-pending { background: #6c757d; color: white; }
.btn-reschedule { background: #ff6b6b; color: white; border: none; padding: 6px 12px; border-radius: 6px; cursor: pointer; font-size: 12px; transition: 0.3s; font-weight: 600; }
.btn-reschedule:hover { background: #ff5252; transform: translateY(-1px); }
.btn-confirm { background: #28a745; color: white; border: none; padding: 6px 12px; border-radius: 6px; cursor: pointer; font-size: 12px; font-weight: 600; }
.btn-confirm:hover { background: #218838; }
.btn-cancel { background: #6c757d; color: white; border: none; padding: 6px 12px; border-radius: 6px; cursor: pointer; font-size: 12px; font-weight: 600; margin-left: 5px; }
.alert { padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; }
.alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
.alert-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
.empty-state { text-align: center; padding: 50px 20px; color: #666; }
.empty-state h3 { margin-bottom: 10px; color: #1b4332; }

.filter-bar {
    background: linear-gradient(135deg, #f8fbf9 0%, #eef5f1 100%);
    border: 1px solid #dfe9e3;
    border-radius: 14px;
    padding: 18px 22px 16px;
    margin-bottom: 20px;
    box-shadow: 0 6px 14px rgba(27, 67, 50, 0.06);
}
.filter-bar-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(25, 135, 84, 0.15);
}
.filter-bar-head h3 {
    margin: 0;
    font-size: 15px;
    font-weight: 700;
    color: #1b4332;
    display: flex;
    align-items: center;
    gap: 8px;
}
.filter-bar-head h3 i { color: #198754; }

.filter-bar label {
    display: block;
    font-size: 0.7rem;
    font-weight: 600;
    color: #6c757d;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 5px;
}
.filter-field { position: relative; }
.filter-field > i {
    position: absolute;
    left: 13px;
    top: 50%;
    transform: translateY(-50%);
    color: #2d6a4f;
    font-size: 13px;
    pointer-events: none;
    z-index: 2;
}
.filter-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 8px;
    align-items: end;
}
.filter-col { min-width: 0; }

.filter-input,
.filter-select {
    display: block;
    width: 100%;
    height: 42px;
    font-size: 13px;
    line-height: 1.5;
    color: #212529;
    background-color: #fff;
    border: 1px solid #dee2e6;
    border-radius: 10px;
    padding: 0 14px 0 38px;
    outline: none;
    transition: border-color .2s, box-shadow .2s;
}
.filter-select {
    appearance: none;
    -webkit-appearance: none;
    -moz-appearance: none;
    padding-right: 34px;
    cursor: pointer;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath fill='none' stroke='%23495057' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round' d='M1 1.5l5 5 5-5'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 13px center;
}
.filter-input:focus,
.filter-select:focus {
    border-color: #198754;
    box-shadow: 0 0 0 3px rgba(25, 135, 84, 0.15);
}
.filter-input::placeholder { color: #adb5bd; }

.filter-bar-tools {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.filter-bar .btn-clear {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 6px 14px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 600;
    color: #dc3545;
    background: transparent;
    border: 1px solid #dc3545;
    border-radius: 20px;
    cursor: pointer;
    transition: .2s;
    white-space: nowrap;
}
.filter-bar .btn-clear:not(.disabled):hover {
    background: #dc3545;
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 4px 10px rgba(220, 53, 69, 0.3);
}
.filter-bar .btn-clear.disabled { opacity: .5; cursor: not-allowed; pointer-events: none; }

.filter-count {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 600;
    color: #1b4332;
    background: #fff;
    border: 1px solid #dfe9e3;
    padding: 5px 12px;
    border-radius: 20px;
    white-space: nowrap;
}
.filter-count i { color: #198754; }

@media(max-width: 992px) {
    .filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media(max-width: 768px) {
    .filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media(max-width: 576px) {
    .filter-bar-head { flex-direction: column; align-items: flex-start; gap: 8px; }
    .filter-bar-tools { width: 100%; justify-content: space-between; }
    .filter-grid { grid-template-columns: 1fr; }
}

@media(max-width: 768px){
    .sidebar { width: 100%; height: auto; position: relative; }
    .main { margin-left: 0; }
    .schedule-table { font-size: 12px; }
}
</style>
</head>
<body>

<div class="sidebar">
    <div class="profile">Welcome,<br><strong>ADMIN</strong></div>
    <div class="nav">
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>

        <a href="technicians.php">Technicians</a>
        <a href="admin_schedule.php" style="background: rgba(255,255,255,0.2);">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="main">
    <div class="header">
        <div>
            <h1>Monitoring Schedule Management</h1>
            <p><?php echo $today . " | " . $time_now; ?></p>
        </div>
        <div class="live-indicator"><span class="live-dot"></span> Live</div>
    </div>

    <div id="alertContainer"></div>

    <!-- FILTER BAR -->
    <div class="filter-bar">
        <div class="filter-bar-head">
            <h3><i class="fas fa-filter"></i>Schedule Filters</h3>
            <div class="filter-bar-tools">
                <div class="filter-count" id="filterCount">
                    <?php if ($hasScheduleFilter): ?>
                    <i class="fas fa-filter"></i>Showing <?= count($schedules) ?> schedule(s) matching your filters.
                    <?php else: ?>
                    <i class="fas fa-list"></i>Showing all <?= count($schedules) ?> schedule(s).
                    <?php endif; ?>
                </div>
                <?php /* Rendered as a real <button> and enabled from live filter
                         state on the client - the old markup keyed this off the
                         query string only, so the button stayed permanently
                         disabled once filtering moved to AJAX. */ ?>
                <button type="button" class="btn-clear<?= $hasScheduleFilter ? '' : ' disabled' ?>" id="btnClearFilters" aria-disabled="<?= $hasScheduleFilter ? 'false' : 'true' ?>" tabindex="<?= $hasScheduleFilter ? '0' : '-1' ?>"><i class="fas fa-rotate-left"></i>Clear Filters</button>
            </div>
        </div>
        <form id="scheduleFilterForm" method="GET" action="admin_schedule.php" autocomplete="off">
            <div class="filter-grid">
                <div class="filter-col">
                    <label for="filterDate">Date</label>
                    <div class="filter-field">
                        <i class="fas fa-calendar-alt"></i>
                        <input type="date" name="filter_date" class="filter-input" id="filterDate" value="<?= htmlspecialchars($filterDate ?? '') ?>">
                    </div>
                </div>
                <div class="filter-col">
                    <label for="filterTechnicianInput">Technician</label>
                    <div class="filter-field">
                        <i class="fas fa-user-tie"></i>
                        <input type="text" name="filter_technician" class="filter-input" id="filterTechnicianInput" placeholder="Search technician..." value="<?= htmlspecialchars($filterTechnician ?? '') ?>" list="schedTechList">
                    </div>
                    <datalist id="schedTechList">
                        <?php foreach ($filterTechnicians as $ft): ?>
                        <option value="<?= htmlspecialchars($ft['full_name']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="filter-col">
                    <label for="filterMunicipality">Municipality</label>
                    <div class="filter-field">
                        <i class="fas fa-map-marker-alt"></i>
                        <input type="text" name="filter_municipality" class="filter-input" id="filterMunicipality" placeholder="Search municipality..." value="<?= htmlspecialchars($filterMunicipality ?? '') ?>" list="schedMunList">
                    </div>
                    <datalist id="schedMunList">
                        <?php foreach ($filterMunicipalities as $mun): ?>
                        <option value="<?= htmlspecialchars($mun) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="filter-col">
                    <label for="filterFarmer">Beneficiary</label>
                    <div class="filter-field">
                        <i class="fas fa-user"></i>
                        <input type="text" name="filter_farmer" class="filter-input" id="filterFarmer" placeholder="Search beneficiary..." value="<?= htmlspecialchars($filterFarmer ?? '') ?>" list="schedFarmerList">
                    </div>
                    <datalist id="schedFarmerList">
                        <?php foreach ($filterBeneficiaries as $fb): ?>
                        <option value="<?= htmlspecialchars($fb) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="filter-col">
                    <label for="filterStatus">Status</label>
                    <div class="filter-field">
                        <i class="fas fa-flag"></i>
                        <select name="filter_status" class="filter-select" id="filterStatus">
                            <option value="">All Statuses</option>
                            <?php foreach ($filterStatuses as $fs): ?>
                            <option value="<?= htmlspecialchars($fs) ?>"<?= $filterStatus === $fs ? ' selected' : '' ?>><?= htmlspecialchars($fs) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <div class="panel">
        <h3>All Scheduled Visits</h3>
        <div class="table-container">
            <table class="schedule-table">
                <thead>
                    <tr>
                        <th>Beneficiary</th>
                        <th>Technician</th>
                        <th>Municipality</th>
                        <th>Seedlings</th>
                        <th>Scheduled Date</th>
                        <th>Status</th>
                        <th style="width: 200px;">Action</th>
                    </tr>
                </thead>
                <tbody id="scheduleTableBody">
                    <?php echo renderScheduleTableBody($schedules); ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
// Tracks schedule_ids that currently have an open reschedule form,
// so a background poll never clobbers something the admin is mid-typing.
const editingIds = new Set();

let knownRowIds = new Set(<?php echo json_encode(array_map(function($s){ return (string)$s['schedule_id']; }, $schedules)); ?>);

// Fingerprint of the table body PHP just rendered, so the first poll is a no-op
// instead of an immediate rebuild of markup that is already correct.
let lastFingerprint = <?php echo json_encode($initialFingerprint) ?>;

const POLL_INTERVAL_MS = 8000;

// Current filter values for polling
const currentFilters = {
    date: <?= jsonForScript($filterDate ?? '') ?>,
    technician: <?= jsonForScript($filterTechnician ?? '') ?>,
    municipality: <?= jsonForScript($filterMunicipality ?? '') ?>,
    farmer: <?= jsonForScript($filterFarmer ?? '') ?>,
    status: <?= jsonForScript($filterStatus ?? '') ?>
};

function showRescheduleForm(scheduleId, currentDate, farmer, tech) {
    editingIds.add(scheduleId);
    const actionCell = document.getElementById('action-' + scheduleId);
    const dateObj = new Date(currentDate);
    const formattedDate = dateObj.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });

    actionCell.innerHTML = `
        <div style="margin-bottom: 8px;">
            <small style="color: #666;">Current: <strong>${formattedDate}</strong></small>
        </div>
        <input type="date" id="new-date-${scheduleId}" style="padding: 6px; margin-bottom: 8px; width: 100%;" min="<?php echo date('Y-m-d'); ?>">
        <select id="reason-${scheduleId}" style="padding: 6px; margin-bottom: 8px; width: 100%;">
            <option value="">Select reason...</option>
            <option value="Technician Unavailable">Technician Unavailable</option>
            <option value="Weather Condition">Weather Condition</option>
            <option value="Farmer Request">Beneficiary Request</option>
            <option value="Emergency">Emergency</option>
            <option value="Conflict">Conflict with other schedule</option>
            <option value="Other">Other</option>
        </select>
        <div id="notes-${scheduleId}" style="display: none; margin-bottom: 8px;">
            <textarea id="notes-text-${scheduleId}" style="padding: 6px; width: 100%;" rows="2" placeholder="Specify reason..."></textarea>
        </div>
        <div>
            <button class="btn-confirm" onclick="submitReschedule(${scheduleId})">Confirm</button>
            <button class="btn-cancel" onclick="cancelReschedule(${scheduleId}, '${currentDate}', '${farmer}', '${tech}')">Cancel</button>
        </div>
    `;

    document.getElementById(`reason-${scheduleId}`).addEventListener('change', function() {
        const notesDiv = document.getElementById(`notes-${scheduleId}`);
        notesDiv.style.display = this.value === 'Other' ? 'block' : 'none';
    });
}

function cancelReschedule(scheduleId, currentDate, farmer, tech) {
    editingIds.delete(scheduleId);
    const actionCell = document.getElementById('action-' + scheduleId);
    actionCell.innerHTML = `
        <button class="btn-reschedule" onclick="showRescheduleForm(${scheduleId}, '${currentDate}', '${farmer}', '${tech}')">Reschedule</button>
    `;
}

function submitReschedule(scheduleId) {
    const newDate = document.getElementById(`new-date-${scheduleId}`).value;
    const reason = document.getElementById(`reason-${scheduleId}`).value;
    const notes = document.getElementById(`notes-text-${scheduleId}`) ? document.getElementById(`notes-text-${scheduleId}`).value : '';

    if (!newDate || !reason) {
        showAlert('Please fill in all required fields!', 'danger');
        return;
    }

    const actionCell = document.getElementById(`action-${scheduleId}`);
    actionCell.innerHTML = '<span style="color: #666;">Processing...</span>';

    $.ajax({
        url: 'admin_schedule.php',
        type: 'POST',
        data: {
            action: 'ajax_reschedule',
            schedule_id: scheduleId,
            new_date: newDate,
            reason: reason,
            notes: notes
        },
        success: function(response) {
            const result = JSON.parse(response);
            editingIds.delete(scheduleId);
            if (result.success) {
                showAlert(result.message, 'success');
                // Pull the fresh table immediately instead of a full page reload.
                fetchSchedules(true);
            } else {
                showAlert(result.message, 'danger');
                cancelReschedule(scheduleId, new Date().toISOString().split('T')[0], 'Farmer', 'Technician');
            }
        },
        error: function(xhr) {
            editingIds.delete(scheduleId);
            console.error('Reschedule request failed:', xhr.status, xhr.responseText);
            showAlert('An error occurred. Please try again.', 'danger');
        }
    });
}

function showAlert(message, type) {
    const alertContainer = document.getElementById('alertContainer');
    const alertClass = type === 'success' ? 'alert-success' : 'alert-danger';

    alertContainer.innerHTML = `
        <div class="alert ${alertClass}">
            <strong>${type === 'success' ? 'Success!' : 'Error!'}</strong> ${message}
        </div>
    `;

    setTimeout(() => {
        alertContainer.innerHTML = '';
    }, 5000);
}

// Polls the server for the current schedule list. New rows (e.g. a
// technician just created a visit) get a brief highlight animation.
function fetchSchedules(force) {
    // Never stomp on a row the admin currently has a reschedule form open in.
    if (editingIds.size > 0 && !force) {
        return;
    }

    $.ajax({
        url: 'admin_schedule.php',
        type: 'POST',
        data: {
            action: 'ajax_fetch_schedules',
            filter_date: currentFilters.date,
            filter_technician: currentFilters.technician,
            filter_municipality: currentFilters.municipality,
            filter_farmer: currentFilters.farmer,
            filter_status: currentFilters.status
        },
        dataType: 'json',
        success: function(result) {
            if (!result.success) return;

            // Updated before the fingerprint check: two different filters that
            // both yield zero rows render identical markup, and the count pill
            // still has to reflect which filter is actually in effect.
            updateFilterCount(result.count);

            if (result.fingerprint === lastFingerprint) return;

            lastFingerprint = result.fingerprint;

            const tbody = document.getElementById('scheduleTableBody');
            tbody.innerHTML = result.html;

            // Figure out which rows are brand new and give them a highlight.
            const newKnownIds = new Set();
            tbody.querySelectorAll('tr[id^="row-"]').forEach(function(row) {
                const id = row.id.replace('row-', '');
                newKnownIds.add(id);
                if (!knownRowIds.has(id)) {
                    row.classList.add('new-row');
                }
            });
            knownRowIds = newKnownIds;
        },
        error: function(xhr) {
            console.error('Schedule poll failed:', xhr.status, xhr.responseText);
        }
    });
}

setInterval(fetchSchedules, POLL_INTERVAL_MS);
fetchSchedules(true);

const FILTER_FIELDS = {
    date: 'filterDate',
    technician: 'filterTechnicianInput',
    municipality: 'filterMunicipality',
    farmer: 'filterFarmer',
    status: 'filterStatus'
};

const FILTER_PARAM = {
    date: 'filter_date',
    technician: 'filter_technician',
    municipality: 'filter_municipality',
    farmer: 'filter_farmer',
    status: 'filter_status'
};

const filterForm = document.getElementById('scheduleFilterForm');

function hasActiveFilters() {
    return Object.keys(FILTER_FIELDS).some(function(key) {
        return String(currentFilters[key] || '').trim() !== '';
    });
}
function readFiltersIntoCurrent() {
    Object.keys(FILTER_FIELDS).forEach(function(key) {
        const input = document.getElementById(FILTER_FIELDS[key]);
        currentFilters[key] = input ? input.value.trim() : '';
    });
    return currentFilters;
}

function syncUrlToFilters() {
    if (!window.history || !window.history.replaceState) return;
    const params = new URLSearchParams();
    Object.keys(FILTER_PARAM).forEach(function(key) {
        const value = String(currentFilters[key] || '').trim();
        if (value !== '') params.set(FILTER_PARAM[key], value);
    });
    const query = params.toString();
    history.replaceState(null, '', query ? 'admin_schedule.php?' + query : 'admin_schedule.php');
}

function updateFilterCount(count) {
    const countEl = document.getElementById('filterCount');
    if (!countEl) return;
    countEl.innerHTML = hasActiveFilters()
        ? '<i class="fas fa-filter"></i>Showing ' + count + ' schedule(s) matching your filters.'
        : '<i class="fas fa-list"></i>Showing all ' + count + ' schedule(s).';
}

function updateClearButton() {
    const btn = document.getElementById('btnClearFilters');
    if (!btn) return;
    const active = hasActiveFilters();
    btn.classList.toggle('disabled', !active);
    btn.setAttribute('aria-disabled', active ? 'false' : 'true');
    btn.setAttribute('tabindex', active ? '0' : '-1');
}

function applyFilters() {
    readFiltersIntoCurrent();
    syncUrlToFilters();
    updateClearButton();
    fetchSchedules(true);
}

let debounceTimer = null;
function debounceFetch() {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(applyFilters, 350);
}

filterForm.addEventListener('submit', function(event) {
    event.preventDefault();
    applyFilters();
});

['filterFarmer', 'filterMunicipality', 'filterTechnicianInput'].forEach(function(id) {
    document.getElementById(id).addEventListener('keydown', function(event) {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        clearTimeout(debounceTimer);
        applyFilters();
    });
});

document.getElementById('filterFarmer').addEventListener('input', debounceFetch);
document.getElementById('filterMunicipality').addEventListener('input', debounceFetch);
document.getElementById('filterTechnicianInput').addEventListener('input', debounceFetch);

document.getElementById('filterDate').addEventListener('change', applyFilters);
document.getElementById('filterStatus').addEventListener('change', applyFilters);

document.getElementById('btnClearFilters').addEventListener('click', function() {
    Object.keys(FILTER_FIELDS).forEach(function(key) {
        const input = document.getElementById(FILTER_FIELDS[key]);
        if (input) input.value = '';
    });
    applyFilters();
});

updateClearButton();
</script>

</body>
</html>
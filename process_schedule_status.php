<?php
session_start();
require_once '../database/db_connect.php';
require_once '../includes/visit_notification.php';

// How many beneficiaries were reached by the visit notice, and how many were
// not. Tracked so the technician is told the truth rather than assuming the
// notification went out.
$notifiedCount    = 0;
$notifyFailedCount = 0;

if (!isset($_SESSION['technician_id'])) {
    header('Location: technician_login.php');
    exit();
}

$tech_id = $_SESSION['technician_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: technician_schedules.php');
    exit();
}


$schedule_id = isset($_POST['schedule_id']) ? (int)$_POST['schedule_id'] : 0;
$new_status = isset($_POST['new_status']) ? trim($_POST['new_status']) : '';
$new_date = isset($_POST['new_date']) ? trim($_POST['new_date']) : null;
$municipality = isset($_POST['municipality']) ? trim($_POST['municipality']) : '';
$rawFarmerIds = $_POST['farmer_id'] ?? [];
if (!is_array($rawFarmerIds)) {
    $rawFarmerIds = [$rawFarmerIds];
}
$selectedFarmerIds = [];
foreach ($rawFarmerIds as $fid) {
    $value = (int)$fid;
    if ($value > 0) {
        $selectedFarmerIds[] = $value;
    }
}
$farmer_id = !empty($selectedFarmerIds) ? (int)$selectedFarmerIds[0] : 0;
$task_description = isset($_POST['task_description']) ? trim($_POST['task_description']) : '';
$visit_location = isset($_POST['visit_location']) ? trim($_POST['visit_location']) : '';

$reschedule_reason = isset($_POST['reschedule_reason']) ? trim($_POST['reschedule_reason']) : null;
$farmer_report_note = isset($_POST['farmer_report_note']) ? trim($_POST['farmer_report_note']) : null;

$allowed = [
    'Create Schedule',
    'Pending Reschedule',
    'In_Progress_Farmer_Report'
];

if ($new_status === '' || !in_array($new_status, $allowed, true)) {
    header('Location: technician_schedules.php?status_update=invalid');
    exit();
}

if ($new_status === 'Create Schedule') {
    if (empty($selectedFarmerIds) || $new_date === null || $new_date === '') {
        header('Location: technician_schedules.php?status_update=invalid');
        exit();
    }
    if ($municipality === '') {
        header('Location: technician_schedules.php?status_update=invalid');
        exit();
    }
} else {
    if ($schedule_id <= 0) {
        header('Location: technician_schedules.php?status_update=invalid');
        exit();
    }
}

try {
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

    if ($new_status === 'Create Schedule') {
        $dt = DateTime::createFromFormat('Y-m-d', $new_date);
        if (!$dt || $dt->format('Y-m-d') !== $new_date) {
            header('Location: technician_schedules.php?status_update=invalid_date');
            exit();
        }

        $location = $visit_location !== '' ? $visit_location : $municipality;
        if ($location === '') {
            $location = 'General Area';
        }

        $createdScheduleCount = 0;
        $scheduleDescriptionBase = $task_description !== '' ? $task_description : 'Regular Monitoring Visit';

        // Pass 1: keep only beneficiaries assigned to this technician
        // (farmers.technician_id). Same rule as the schedule form and the
        // Allocate Seeds page, so the lists and the save steps agree.
        $farmerCheck = $pdo->prepare("SELECT farmer_id, first_name, last_name FROM farmers WHERE farmer_id = ? AND technician_id = ?");
        $validFarmers = [];
        foreach (array_unique($selectedFarmerIds) as $farmerId) {
            $farmerCheck->execute([$farmerId, $tech_id]);
            $farmerRow = $farmerCheck->fetch();
            if ($farmerRow) {
                $validFarmers[] = $farmerRow;
            } else {
                error_log("process_schedule_status: farmer_id=$farmerId not found for technician_id=$tech_id");
            }
        }

        $validFarmerNames = array_map(function ($f) {
            return $f['first_name'] . ' ' . $f['last_name'];
        }, $validFarmers);

        $description = $scheduleDescriptionBase;
        if (count($validFarmers) > 1) {
            $description .= ' | Beneficiaries: ' . implode(', ', $validFarmerNames);
        }

        // Pass 2: insert one schedule per valid farmer, each with the full group list.
        $insertStmt = $pdo->prepare("INSERT INTO monitoring_schedules (farmer_id, technician_id, scheduled_date, task_description, visit_location, status) VALUES (?, ?, ?, ?, ?, 'Pending')");
        foreach ($validFarmers as $farmerRow) {
            $farmerId = (int)$farmerRow['farmer_id'];
            $insertStmt->execute([$farmerId, $tech_id, $new_date, $description, $location]);
            $createdScheduleCount++;

            // Notify only after the row is stored, so the beneficiary is never
            // told about a visit that failed to save.
            if (pcaSendVisitNotification($pdo, $farmerId, $new_date, (int)$tech_id, false, $location)) {
                $notifiedCount++;
            } else {
                $notifyFailedCount++;
            }
        }

        if ($createdScheduleCount === 0) {
            header('Location: technician_schedules.php?status_update=invalid_farmer');
            exit();
        }
    } elseif ($new_status === 'Pending Reschedule' && $new_date) {

        $dt = DateTime::createFromFormat('Y-m-d', $new_date);
        if ($dt && $dt->format('Y-m-d') === $new_date) {

            $q = $pdo->prepare("SELECT farmer_id, task_description, visit_location, status FROM monitoring_schedules WHERE schedule_id = ? AND technician_id = ?");
            $q->execute([$schedule_id, $tech_id]);
            $row = $q->fetch();
            if (!$row) {
                header('Location: technician_schedules.php?status_update=notfound');
                exit();
            }

            // A visit whose monitoring report is already submitted cannot be moved.
            $reportedStmt = $pdo->prepare("SELECT 1 FROM monitoring_records WHERE schedule_id = ? LIMIT 1");
            $reportedStmt->execute([$schedule_id]);
            if ($reportedStmt->fetchColumn() || ($row['status'] ?? '') === 'Completed') {
                header('Location: technician_schedules.php?status_update=already_reported');
                exit();
            }

            $current_desc = $row['task_description'] ?? '';
            $first_line = trim(preg_replace('/\s*\|\s*Rescheduled on .*$/s', '', $current_desc));
            if ($first_line !== '') {
                $first_line = strtok($first_line, "\n");
            }
            if (!$first_line) {
                $first_line = 'Regular Monitoring Visit';
            }

            $reason = $reschedule_reason ?: 'Technician Unavailable';
            $new_task_desc = $first_line . ' | Rescheduled: ' . $reason;

            $archiveStmt = $pdo->prepare("UPDATE monitoring_schedules SET status = 'Rescheduled', task_description = CONCAT(task_description, ?) WHERE schedule_id = ? AND technician_id = ?");
            $archiveStmt->execute([' | Rescheduled on ' . date('Y-m-d H:i:s') . ' [' . $reason . ' ]', $schedule_id, $tech_id]);

            $stmt = $pdo->prepare("INSERT INTO monitoring_schedules (farmer_id, technician_id, scheduled_date, task_description, visit_location, status) VALUES (?, ?, ?, ?, ?, 'Pending')");
            $stmt->execute([
                (int)$row['farmer_id'],
                $tech_id,
                $new_date,
                $new_task_desc,
                $row['visit_location'] ?? '',
            ]);

            if (pcaSendVisitNotification($pdo, (int)$row['farmer_id'], $new_date, (int)$tech_id, true, (string)($row['visit_location'] ?? ''))) {
                $notifiedCount++;
            } else {
                $notifyFailedCount++;
            }
        } else {
            header('Location: technician_schedules.php?status_update=invalid_date');
            exit();
        }
    } else {

        $stmt = $pdo->prepare("UPDATE monitoring_schedules SET status = ? WHERE schedule_id = ? AND technician_id = ?");
        $stmt->execute([$new_status, $schedule_id, $tech_id]);

    }
    $mailQuery = ($notifiedCount > 0 || $notifyFailedCount > 0)
        ? '&notified=' . $notifiedCount . '&notify_failed=' . $notifyFailedCount
        : '';

    if ($new_status === 'Create Schedule' || (isset($stmt) && $stmt->rowCount() > 0)) {
        if ($new_status === 'Create Schedule') {
            header('Location: technician_schedules.php?status_update=schedule_created' . $mailQuery);
            exit();
        }
        if ($new_status === 'Pending Reschedule') {
            header('Location: technician_schedules.php?status_update=reschedule_success' . $mailQuery);
            exit();
        }
        if ($new_status === 'In_Progress_Farmer_Report') {
            header('Location: technician_schedules.php?status_update=farmer_success' . $mailQuery);
            exit();
        }
        header('Location: technician_schedules.php?status_update=success' . $mailQuery);
        exit();
    } else {
        header('Location: technician_schedules.php?status_update=notfound');
        exit();
    }

} catch (PDOException $e) {
    header('Location: technician_schedules.php?status_update=error');
    exit();
}

?>
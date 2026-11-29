<?php
session_start();

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

$full_name = $_SESSION['full_name'] ?? "Admin";

require_once 'database/db_connect.php';

if (!isset($pdo)) {
    die("Database connection failed.");
}

// Fetch technician reports with technician names
$stmt = $pdo->query("
    SELECT tr.*, t.full_name 
    FROM technician_reports tr
    JOIN technicians t ON tr.technician_id = t.technician_id
    ORDER BY tr.uploaded_at DESC
");
$reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html>
<head>
<title>Technician Reports - PCA</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">

<style>
* { margin:0; padding:0; box-sizing:border-box; font-family:"Segoe UI",sans-serif; }
body { display:flex; background:#f1f5f3; min-height:100vh; }

.sidebar {
    width:250px; height:100vh; background:linear-gradient(180deg,#1b4332,#2d6a4f);
    color:white; padding:20px; position:fixed; overflow-y:auto;
}
.sidebar h4 { text-align:center; margin-bottom:30px; font-size:20px; }
.sidebar a {
    display:block; padding:12px; margin-bottom:8px; color:white; 
    text-decoration:none; border-radius:8px; transition:0.3s;
}
.sidebar a:hover, .sidebar a.active { background:rgba(255,255,255,0.15); padding-left:18px; }

.main { margin-left:250px; padding:30px; width:calc(100% - 250px); position:relative; }
.header h2 { color:#1b4332; margin-bottom:10px; }

.panel { background:white; border-radius:18px; padding:25px; margin-top:30px; box-shadow:0 8px 25px rgba(0,0,0,0.08); }
.panel h4 { color:#1b4332; margin-bottom:20px; }

.table { border-radius:12px; overflow:hidden; }
.table thead th { background:#198754; color:white; border:none; font-weight:500; }
.table td { vertical-align:middle; border-bottom:1px solid #eee; }
.badge-status { padding:6px 12px; border-radius:20px; font-size:12px; font-weight:600; }
.text-muted { font-size:14px; }

@media(max-width:768px){
    .sidebar { width:100%; height:auto; position:relative; }
    .main { margin-left:0; width:100%; padding:20px; }
}
</style>
</head>

<body>
<div class="sidebar">
    <h4>Welcome,<br><strong>ADMIN</strong></h4>
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php">Add Technicians</a>
        <a href="technician_view.php">View All Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="view_technician_reports.php" style="background: rgba(255,255,255,0.2);">Technician Reports</a>
<!-- <a href="scholarship.php">Scholarships</a> -->
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Activity / Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
</div>

<div class="main">
    <div class="header">
        <h2><i class="fas fa-file-alt me-2 text-success"></i>Technician Activity Reports</h2>
        <p>View reports submitted by technicians from the field</p>
    </div>

    <div class="panel">
        <h4>
            <i class="fas fa-list-alt me-2"></i>Submitted Records
            <span class="badge bg-secondary ms-2"><?= count($reports) ?></span>
        </h4>
        
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Technician</th>
                        <th>Date Submitted</th>
                        <th>Region/Entity</th>
                        <th>Location (Brgy/Municipality)</th>
                        <th>Target Seednuts</th>
                        <th>Received</th>
                        <th>Produced</th>
                        <th>Dispatched</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(count($reports) > 0): ?>
                        <?php foreach($reports as $report): ?>
                        <tr>
                            <td class="fw-bold text-success"><?= htmlspecialchars($report['full_name']) ?></td>
                            <td><?= date('M d, Y', strtotime($report['uploaded_at'])) ?></td>
                            <td>
                                <?= htmlspecialchars($report['partner_entity_name'] ?: 'N/A') ?>
                                <?php if($report['region_province_district']): ?>
                                    <br><small class="text-muted"><?= htmlspecialchars($report['region_province_district']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($report['barangay_municipality']) ?></td>
                            <td><?= number_format($report['target_no_seednuts']) ?></td>
                            <td>
                                <span class="text-primary fw-bold"><?= number_format($report['no_seedlings_received']) ?></span>
                                <br><small class="text-muted">seedlings</small>
                            </td>
                            <td>
                                <span class="text-success fw-bold"><?= number_format($report['no_good_seedlings_produced']) ?></span>
                            </td>
                            <td>
                                <span class="text-warning fw-bold"><?= number_format($report['no_seedlings_dispatched']) ?></span>
                            </td>
                            <td>
                                <?php if(!empty($report['remarks'])): ?>
                                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="tooltip" title="<?= htmlspecialchars($report['remarks']) ?>">
                                    <i class="fas fa-eye"></i> View
                                </button>
                                <?php else: ?>
                                <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" class="text-center p-5 text-muted">
                                <i class="fas fa-folder-open fa-3x mb-3 opacity-50"></i>
                                <h5>No reports found</h5>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Enable tooltips
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl)
    });
});
</script>
</body>
</html>
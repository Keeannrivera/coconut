<?php
session_start();

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

require_once 'database/db_connect.php';
require_once 'database/login_activity.php';

ensureLoginActivityTable($pdo);

$type = isset($_GET['type']) ? $_GET['type'] : 'all';
if (!in_array($type, ['all', 'technicians', 'farmers'], true)) {
    $type = 'all';
}

$params = [];
$sql = "SELECT user_type, user_id, full_name, username, login_at FROM login_activity";
if ($type === 'technicians') {
    $sql .= " WHERE user_type = 'Technician'";
} elseif ($type === 'farmers') {
    $sql .= " WHERE user_type = 'Farmer'";
}
$sql .= " ORDER BY login_at DESC";

$rows = [];
$totals = ['all' => 0, 'Technician' => 0, 'Farmer' => 0];
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $tot = $pdo->query("SELECT COUNT(*) AS c, user_type AS ut FROM login_activity GROUP BY user_type")->fetchAll();
    $totals['all'] = (int)array_sum(array_column($tot, 'c'));
    foreach ($tot as $t) {
        $totals[$t['ut']] = (int)$t['c'];
    }
} catch (PDOException $e) {
    error_log('user_activity query: ' . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activity / Active Users - PCA</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%); margin: 0; font-size: 1rem; line-height: 1.5; color: #212529; }
        button, select { font-family: inherit; font-size: inherit; line-height: inherit; margin: 0; }
        .sidebar {
            width: 250px; height: 100vh;
            background: linear-gradient(180deg, #1b4332, #2d6a4f);
            color: white; padding: 20px; position: fixed; overflow-y: auto;
        }
        .profile { text-align: center; font-size: 25px; margin-bottom: 25px; padding-bottom: 20px; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .profile strong { display: block; font-size: 24px; margin-top: 4px; letter-spacing: 0.5px; }
        .nav a {
            display: block; width: 100%; box-sizing: border-box; text-align: left;
            padding: 12px; margin-bottom: 8px; color: white; text-decoration: none;
            border-radius: 8px; transition: 0.3s;
        }
        .nav a:hover { background: rgba(255,255,255,0.15); padding-left: 18px; }
        .nav a.active { background: rgba(255,255,255,0.2); padding-left: 18px; font-weight: 600; }
        .main { margin-left: 260px; padding: 40px; min-height: 100vh; }
        .card { background: white; padding: 30px; border-radius: 16px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); margin-bottom: 30px; border: none; }
        .card-header {
            background: linear-gradient(135deg, #2d6a4f, #40916c); color: white;
            padding: 20px 25px; border-radius: 12px 12px 0 0; margin: -30px -30px 25px -30px;
            display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
        }
        .card-header h2 { margin: 0; font-size: 1.4rem; font-weight: 500; line-height: 1.2; }
        .card-header .sub { font-size: 0.85rem; opacity: 0.85; margin-top: 4px; }
        .stat-chip {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(255,255,255,0.18); color: white; border-radius: 20px;
            padding: 6px 14px; font-size: 0.85rem; font-weight: 600; white-space: nowrap;
        }
        .stat-chip .fa-circle { font-size: 0.55rem; }
        .filter-bar {
            background: white; padding: 12px 18px; border-radius: 16px; margin-bottom: 25px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.06); display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
        }
        .filter-bar label { font-weight: 600; color: #1b4332; margin: 0; white-space: nowrap; font-size: 0.88rem; }
        .filter-bar select {
            min-width: 180px; padding: 7px 14px; font-size: 0.88rem; border-radius: 8px;
            border: 2px solid #e9ecef; cursor: pointer; background: #fff; color: #212529;
        }
        .filter-bar .refresh-btn {
            background: #2d6a4f; color: white; border: none; border-radius: 8px;
            padding: 7px 16px; font-weight: 600; font-size: 0.85rem; cursor: pointer; transition: 0.2s;
            display: inline-flex; align-items: center; gap: 7px;
        }
        .filter-bar .refresh-btn:hover { background: #1b4332; }

        /* Table (replaces Bootstrap's .table, .table-hover, .align-middle, .table-responsive) */
        .table-responsive { overflow-x: auto; }
        .activity-table { width: 100%; margin-bottom: 16px; border-collapse: collapse; color: #212529; }
        .activity-table th, .activity-table td { padding: 8px; text-align: left; vertical-align: middle; border-bottom: 1px solid #dee2e6; }
        .activity-table tbody tr:hover > td { background: rgba(0,0,0,0.075); }
        .activity-table thead th {
            background: #f1f7f3; color: #1b4332; font-size: 0.8rem; text-transform: uppercase;
            letter-spacing: 0.04em; border-bottom: 2px solid #dbe8df;
        }

        .type-badge {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 4px 12px; border-radius: 20px; font-size: 0.78rem; font-weight: 700;
        }
        .type-badge.technician { background: #e8f5e8; color: #1b4332; border: 1px solid #a8d5b5; }
        .type-badge.farmer { background: #e8f0fa; color: #1b4d7a; border: 1px solid #a9c7e8; }
        .login-date { color: #1b4332; font-weight: 600; }
        .time-ago { color: #6c757d; font-size: 0.82rem; margin-top: 2px; }
        .empty-state { text-align: center; padding: 45px 20px; color: #6c757d; }
        .empty-state i { font-size: 2.6rem; color: #b3c6b8; margin-bottom: 12px; }
        .user-avatar {
            width: 38px; height: 38px; border-radius: 50%; flex-shrink: 0;
            display: inline-flex; align-items: center; justify-content: center;
            font-weight: 700; color: white; font-size: 0.9rem;
        }
        .user-cell { display: flex; align-items: center; gap: 12px; }
        .user-cell .user-meta { line-height: 1.25; }
        .user-cell .user-meta .u-name { font-weight: 600; color: #212529; }
        .user-cell .user-meta .u-uname { color: #6c757d; font-size: 0.8rem; }
        @media (max-width: 768px) {
            .sidebar { position: relative; width: 100%; height: auto; }
            .main { margin-left: 0; padding: 20px; }
            .filter-bar select { width: 100%; }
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
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php" style="background: rgba(255,255,255,0.2);">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="main">
    <div class="card">
        <div class="card-header">
            <div>
                <h2><i class="fas fa-street-view" style="margin-right: 10px;"></i>Active Users</h2>
                <div class="sub">Latest login activity of Technicians and Beneficiary account holders</div>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <span class="stat-chip"><i class="fas fa-circle" style="color:#8fce00;"></i>Technicians: <?php echo (int)$totals['Technician']; ?></span>
                <span class="stat-chip"><i class="fas fa-circle" style="color:#7fb3e8;"></i>Beneficiaries: <?php echo (int)$totals['Farmer']; ?></span>
                <span class="stat-chip"><i class="fas fa-signal"></i>Total: <?php echo (int)$totals['all']; ?></span>
            </div>
        </div>

        <form method="GET" action="user_activity.php" class="filter-bar">
            <label for="type"><i class="fas fa-filter" style="margin-right: 5px;"></i>Filter:</label>
            <select name="type" id="type" onchange="this.form.submit()">
                <option value="all" <?php echo $type === 'all' ? 'selected' : ''; ?>>All Users</option>
                <option value="technicians" <?php echo $type === 'technicians' ? 'selected' : ''; ?>>Technicians</option>
                <option value="farmers" <?php echo $type === 'farmers' ? 'selected' : ''; ?>>Beneficiaries</option>
            </select>
            <button type="button" class="refresh-btn" onclick="location.reload()"><i class="fas fa-sync-alt"></i> Refresh</button>
            <span style="margin-left:auto; color:#6c757d; font-size:0.82rem;"><i class="fas fa-circle-info"></i> Updates automatically on every login</span>
        </form>

        <div class="table-responsive">
            <table class="activity-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Username</th>
                        <th>User Type</th>
                        <th>Last Login</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="4">
                                <div class="empty-state">
                                    <i class="fas fa-user-clock"></i>
                                    <div style="font-weight:600; font-size:1.05rem; color:#495057;">No login activity yet</div>
                                    <div>Activity appears here the next time a Technician or Beneficiary signs in.</div>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <?php
                                $isTech = $r['user_type'] === 'Technician';
                                $avatarColor = $isTech ? '#2d6a4f' : '#1b4d7a';
                                $initials = strtoupper(substr(trim($r['full_name']), 0, 1));
                                $loginDate = date('F j, Y', strtotime($r['login_at'])) . ' &ndash; ' . date('g:i A', strtotime($r['login_at']));
                                $ago = timeAgo($r['login_at']);
                            ?>
                            <tr>
                                <td>
                                    <div class="user-cell">
                                        <span class="user-avatar" style="background: <?php echo $avatarColor; ?>;"><?php echo htmlspecialchars($initials); ?></span>
                                        <div class="user-meta">
                                            <div class="u-name"><?php echo htmlspecialchars($r['full_name']); ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td style="color:#495057;"><?php echo htmlspecialchars($r['username']); ?></td>
                                <td>
                                    <span class="type-badge <?php echo $isTech ? 'technician' : 'farmer'; ?>">
                                        <i class="fas fa-<?php echo $isTech ? 'user-gear' : 'user'; ?>"></i>
                                        <?php echo htmlspecialchars($r['user_type']); ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="login-date"><?php echo $loginDate; ?></div>
                                    <div class="time-ago"><?php echo htmlspecialchars($ago); ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

</body>
</html>
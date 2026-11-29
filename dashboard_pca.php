<?php
session_start();

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

require_once 'database/db_connect.php';

$full_name = $_SESSION['full_name'];

$today = date("F d, Y");
$time_now = date("h:i A");
?>
<!DOCTYPE html>
<html>
<head>
<title>PCA Dashboard</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: "Segoe UI", Arial, sans-serif;
}

body {
    display: flex;
    background: #f7f8f7;
    color: #333;
}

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

.nav a:hover {
    background: rgba(255,255,255,0.15);
    padding-left: 18px;
}

.nav a.active {
    background: rgba(255,255,255,0.18);
    color: #fff;
    font-weight: 600;
}

.main {
    margin-left: 250px;
    width: calc(100% - 250px);
    min-height: 100vh;
}

.dashboard-cover {
    position: relative;
    min-height: 100vh;
    width: 100%;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 40px;
    background:
        linear-gradient(rgba(0, 0, 0, 0.12), rgba(0, 0, 0, 0.12)),
        url("admin_dash.png") center center / cover no-repeat;
}

.dashboard-cover::before {
    content: "";
    position: absolute;
    inset: 0;
    z-index: 0;
    pointer-events: none;
    background: linear-gradient(
        180deg,
        rgba(23, 70, 38, 0.05) 0%,
        rgba(23, 70, 38, 0.12) 45%,
        rgba(23, 70, 38, 0.18) 100%
    );
}

.dashboard-banner {
    position: relative;
    z-index: 1;
    width: min(1100px, 94%);
    background: rgba(15, 105, 52, 0.90);
    border: 1px solid rgba(255,255,255,0.18);
    box-shadow: 0 18px 50px rgba(0,0,0,0.22);
    padding: 28px 34px 32px;
    color: #fff;
}

.dashboard-brand-row {
    display: flex;
    align-items: center;
    gap: 18px;
    margin-bottom: 22px;
}

.pca-logo-wrap {
    width: 82px;
    height: 82px;
    border-radius: 50%;
    background: rgba(255,255,255,0.96);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    box-shadow: 0 5px 16px rgba(0,0,0,0.16);
}

.pca-logo {
    width: 68px;
    height: 68px;
    object-fit: contain;
    display: block;
}

.logo-fallback {
    font-size: 13px;
    font-weight: 800;
    color: #1b4332;
    text-align: center;
    line-height: 1.15;
}

.pca-name {
    font-size: 17px;
    font-weight: 800;
    letter-spacing: 1.2px;
    text-transform: uppercase;
}

.pca-region {
    margin-top: 3px;
    font-size: 12px;
    color: rgba(255,255,255,0.80);
    letter-spacing: 0.5px;
}

.system-title {
    max-width: 980px;
    font-size: clamp(30px, 4.4vw, 60px);
    line-height: 1.06;
    font-weight: 900;
    letter-spacing: 0.4px;
    text-transform: uppercase;
    color: #ffd76a;
    text-shadow: 0 3px 10px rgba(0,0,0,0.18);
}

.system-subtitle {
    margin-top: 20px;
    font-size: clamp(12px, 1.25vw, 16px);
    font-weight: 700;
    letter-spacing: 1.8px;
    text-transform: uppercase;
    color: rgba(255,255,255,0.90);
}

@media (max-width: 768px) {
    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
    }

    body {
        display: block;
    }

    .main {
        margin-left: 0;
        width: 100%;
    }

    .dashboard-cover {
        min-height: 72vh;
        padding: 24px 14px;
    }

    .dashboard-banner {
        width: 100%;
        padding: 22px 20px 26px;
    }

    .dashboard-brand-row {
        gap: 12px;
        margin-bottom: 18px;
    }

    .pca-logo-wrap {
        width: 66px;
        height: 66px;
    }

    .pca-logo {
        width: 54px;
        height: 54px;
    }

    .pca-name {
        font-size: 14px;
    }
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
        <a href="dashboard_pca.php" class="active">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php">Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="main">
    <section class="dashboard-cover">
        <div class="dashboard-banner">
            <div class="dashboard-brand-row">
                <div class="pca-logo-wrap">
                    <?php
                        $pca_logo_path = "logo-pca.png";
                        if (file_exists($pca_logo_path)) {
                            echo '<img class="pca-logo" src="' . htmlspecialchars($pca_logo_path) . '" alt="PCA Logo">';
                        } else {
                            echo '<div class="logo-fallback">PCA<br>LOGO</div>';
                        }
                    ?>
                </div>

                <div>
                    <div class="pca-name">Philippine Coconut Authority</div>
                    <div class="pca-region">Region VI · Western Visayas</div>
                </div>
            </div>

            <h1 class="system-title">
                COCO-TECH: COCONUT SEEDLING MONITORING AND WEB-BASED REPORTING INFORMATION SYSTEM
            </h1>
        </div>
    </section>
</div>

</body>
</html>
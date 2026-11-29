<?php
session_start();

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

$full_name = $_SESSION['full_name'] ?? 'Admin';

require_once 'database/db_connect.php';
require_once 'database/monitoring_visits.php';

if (!isset($pdo)) {
    die("Database connection failed.");
}

try {
    $monitoringQuantityColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'monitored_quantity'");
    if (!$monitoringQuantityColumn || !$monitoringQuantityColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN monitored_quantity INT NULL");
    }
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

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

function getMonitoringImage($photo_path) {
    if (empty($photo_path)) return '';
    
    $fullPath = 'images/monitoring_records/' . basename($photo_path);
    
    if (file_exists($fullPath) && getimagesize($fullPath)) {
        return $fullPath;
    }
    
    return '';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Monitoring Reports - PCA</title>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<style>
* {
    box-sizing: border-box;
}
[hidden] { display: none !important; }
body {
    margin: 0;
    font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif;
    background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
    min-height: 100vh;
    line-height: 1.6;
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
.main {
    margin-left: 270px;
    padding: 40px;
    min-height: 100vh;
}
.card {
    background: white;
    padding: 30px;
    border-radius: 20px;
    margin-bottom: 30px;
    box-shadow: 0 20px 40px rgba(0,0,0,0.08);
    border: 1px solid rgba(255,255,255,0.2);
}
.card-header {
    background: linear-gradient(135deg, #2d6a4f, #40916c);
    color: white;
    padding: 24px 28px;
    border-radius: 16px 16px 0 0;
    margin: -30px -30px 30px -30px;
    display: flex;
    align-items: center;
    gap: 12px;
}
.card-header h3 {
    margin: 0;
    font-size: 24px;
    font-weight: 600;
}
.card-header .count {
    margin-left: auto;
    font-size: 14px;
    opacity: 0.9;
    background: rgba(255,255,255,0.2);
    padding: 6px 12px;
    border-radius: 20px;
}
.table-responsive {
    overflow-x: auto;
    border-radius: 16px;
    box-shadow: 0 8px 24px rgba(0,0,0,0.06);
}
table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0 10px;
    background: white;
    min-width: 1000px;
}
th {
    background: linear-gradient(135deg, #2d6a4f, #40916c);
    color: white;
    padding: 18px 16px;
    text-align: left;
    font-weight: 600;
    font-size: 14px;
    position: sticky;
    top: 0;
    z-index: 20;
    white-space: nowrap;
}
td {
    padding: 16px 14px;
    background: #f8f9fa;
    border: none;
    vertical-align: middle;
    font-size: 14px;
}
tr.clickable-row {
    cursor: pointer;
}
tr:hover td {
    background: linear-gradient(135deg, #e8f5e8, #f0f8f0);
    transform: scale(1.01);
    transition: all 0.2s;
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

.report-section-title {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 15px;
    font-weight: 700;
    color: #1b4332;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-bottom: 12px;
}
.report-section-title small {
    font-weight: 500;
    text-transform: none;
    letter-spacing: 0;
    color: #6c757d;
    font-size: 12px;
}
.drill-list {
    list-style: none;
    margin: 0;
    padding: 0;
}
.tech-item {
    display: flex;
    align-items: center;
    gap: 14px;
    width: 100%;
    text-align: left;
    background: #fff;
    border: 0;
    border-bottom: 1px solid #eef1f4;
    padding: 15px 12px;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.15s;
    color: #212529;
}
.tech-list .drill-item:first-child,
.farmer-list .drill-item:first-child { border-top: 1px solid #eef1f4; }
.drill-item:hover { background: #f0f8f2; }
.tech-item .tr-icon {
    color: #2d6a4f;
    font-size: 16px;
    width: 22px;
    text-align: center;
    flex-shrink: 0;
}
.tech-item .tr-main {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 2px;
    overflow: hidden;
}
.tech-item .tr-name {
    font-weight: 600;
    font-size: 15px;
    color: #1b4332;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.tech-item .tr-sub { font-size: 13px; color: #6c757d; }
.tech-item .tr-arrow { color: #2d6a4f; font-size: 13px; flex-shrink: 0; }

.farmer-item {
    display: flex;
    align-items: center;
    gap: 14px;
    width: 100%;
    text-align: left;
    background: #fff;
    border: 0;
    border-bottom: 1px solid #eef1f4;
    padding: 13px 12px;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.15s;
    color: #212529;
}
.farmer-item .fi-photo { flex-shrink: 0; }
.farmer-item .fi-photo .monitoring-image { width: 46px; height: 46px; }
.farmer-item .fi-main {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 3px;
    min-width: 0;
}
.farmer-item .fi-top {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 4px 10px;
}
.farmer-item .fi-name {
    font-weight: 700;
    font-size: 15px;
    color: #1b4332;
}
.farmer-item .fi-loc { font-size: 13px; color: #6c757d; }
.farmer-item .fi-stats {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 14px;
    font-size: 12px;
    color: #6c757d;
}
.farmer-item .fi-metrics {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 12px;
    font-size: 13px;
    flex-shrink: 0;
}
.farmer-item .fi-metric-critical { color: #842029; font-weight: 700; }
.farmer-item .fi-metric-critical i { margin-right: 4px; }
.farmer-item .fi-metric-risk { color: #a16207; font-weight: 700; }
.farmer-item .fi-metric-risk i { margin-right: 4px; }
.farmer-item .fi-metric-dead { color: #495057; font-weight: 700; }
.farmer-item .fi-metric-dead i { margin-right: 4px; }
.farmer-item .fi-survival { font-size: 15px; font-weight: 800; }
.farmer-item .fi-arrow { color: #2d6a4f; font-size: 14px; flex-shrink: 0; }
.farmer-empty {
    text-align: center;
    padding: 50px 20px;
    color: #6c757d;
}
.farmer-empty i {
    font-size: 48px;
    opacity: 0.4;
    margin-bottom: 14px;
    display: inline-block;
}
.farmer-filters {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}
.filter-search { position: relative; flex: 1; min-width: 220px; }
.filter-search i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: #6c757d;
    font-size: 13px;
    pointer-events: none;
}
.filter-search input {
    width: 100%;
    padding: 9px 12px 9px 34px;
    border: 1px solid #dde3ea;
    border-radius: 10px;
    font-family: inherit;
    font-size: 14px;
    outline: none;
    transition: border-color 0.2s;
}
.filter-search input:focus { border-color: #2d6a4f; }
.filter-cond { position: relative; }
.filter-cond i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: #6c757d;
    font-size: 12px;
    pointer-events: none;
}
.filter-cond select {
    padding: 9px 10px 9px 32px;
    border: 1px solid #dde3ea;
    border-radius: 10px;
    font-family: inherit;
    font-size: 14px;
    background: #fff;
    cursor: pointer;
    outline: none;
    transition: border-color 0.2s;
}
.filter-cond select:focus { border-color: #2d6a4f; }
.filter-count { font-size: 13px; color: #6c757d; white-space: nowrap; }
.no-reports-note {
    text-align: center;
    padding: 40px;
    color: #6c757d;
    background: #fafafa;
    border: 1px dashed #dee2e6;
    border-radius: 14px;
}
.no-reports-note h3 { color: #495057; margin-bottom: 12px; }
.no-reports-note p { font-size: 15px; }
.drill-breadcrumb {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    background: #f0f8f2;
    border: 1px solid #d8f3dc;
    border-radius: 12px;
    padding: 10px 14px;
    margin-bottom: 18px;
    font-size: 14px;
    color: #1b4332;
}
.drill-breadcrumb .bc-sep { color: #6c757d; }
.drill-breadcrumb strong { color: #1b4332; }
.back-btn {
    background: transparent;
    border: 1px solid #2d6a4f;
    color: #2d6a4f;
    border-radius: 999px;
    padding: 5px 12px;
    font-weight: 600;
    font-size: 12px;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.2s;
    white-space: nowrap;
}
.back-btn:hover { background: #2d6a4f; color: #fff; }

/* ===== Drill-down shell: Technician -> Farmer -> Visits ===== */
.drill-steps {
    display: flex;
    align-items: stretch;
    flex-wrap: wrap;
    gap: 10px;
    list-style: none;
    margin: 0 0 24px;
    padding: 0;
}
.drill-step {
    flex: 1 1 190px;
    display: flex;
    align-items: center;
    gap: 11px;
    background: #f1f3f5;
    border: 1px solid #e2e6ea;
    border-radius: 12px;
    padding: 11px 14px;
    font-size: 13px;
    font-weight: 700;
    color: #6c757d;
    transition: all 0.2s;
    text-align: left;
    font-family: inherit;
}
.drill-step .step-num {
    width: 27px;
    height: 27px;
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: #dee2e6;
    color: #495057;
    font-size: 13px;
    font-weight: 700;
}
.drill-step .step-label {
    display: flex;
    flex-direction: column;
    line-height: 1.3;
    min-width: 0;
}
.drill-step .step-label small {
    font-weight: 500;
    font-size: 11.5px;
    color: #868e96;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.drill-step.is-clickable { cursor: pointer; }
.drill-step.is-clickable:hover { border-color: #2d6a4f; }
.drill-step.is-done { background: #e8f5e8; border-color: #b7dfc4; color: #1b4332; }
.drill-step.is-done .step-num { background: #2d6a4f; color: #fff; }
.drill-step.is-done .step-label small { color: #4b6b5a; }
.drill-step.is-active {
    background: linear-gradient(135deg, #2d6a4f, #40916c);
    border-color: #2d6a4f;
    color: #fff;
    box-shadow: 0 6px 16px rgba(45, 106, 79, 0.28);
}
.drill-step.is-active .step-num { background: rgba(255,255,255,0.25); color: #fff; }
.drill-step.is-active .step-label small { color: rgba(255,255,255,0.88); }
.drill-panel[hidden] { display: none !important; }
.drill-panel { animation: drillFade 0.22s ease; }
@keyframes drillFade {
    from { opacity: 0; transform: translateY(6px); }
    to { opacity: 1; transform: none; }
}
.drill-note {
    font-size: 12.5px;
    color: #6c757d;
    margin: -4px 0 14px;
}

/* Technician severity tiles: Critical and At Risk are tracked separately */
.tech-groups {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 2px;
}
.tech-group-tile {
    display: flex;
    flex-direction: column;
    gap: 1px;
    background: #f8f9fa;
    border: 1px solid #e9ecef;
    border-left: 4px solid #adb5bd;
    border-radius: 10px;
    padding: 7px 11px;
    min-width: 104px;
}
.tech-group-tile .tgt-head {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 10.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .05em;
    color: #495057;
}
.tech-group-tile .tgt-value { font-size: 16px; font-weight: 800; line-height: 1.25; color: #212529; }
.tech-group-tile .tgt-sub { font-size: 11.5px; color: #6c757d; }
.tech-group-tile.tgt-critical { background: #fdf0f1; border-color: #f5c2c7; border-left-color: #dc3545; }
.tech-group-tile.tgt-critical .tgt-head,
.tech-group-tile.tgt-critical .tgt-value { color: #842029; }
.tech-group-tile.tgt-risk { background: #fff8e1; border-color: #ffe08a; border-left-color: #d39e00; }
.tech-group-tile.tgt-risk .tgt-head,
.tech-group-tile.tgt-risk .tgt-value { color: #8a6d00; }
.tech-group-tile.tgt-good { background: #eaf7ee; border-color: #b7dfc4; border-left-color: #28a745; }
.tech-group-tile.tgt-good .tgt-head,
.tech-group-tile.tgt-good .tgt-value { color: #137333; }
.tech-group-tile.tgt-dead { background: #eef0f2; border-color: #d3d8dc; border-left-color: #495057; }
.tech-group-tile.tgt-dead .tgt-head,
.tech-group-tile.tgt-dead .tgt-value { color: #343a40; }
.tech-group-tile.is-zero { opacity: .5; }

/* Grouped list headers (farmers by severity, visits by severity) */
.group-head {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    background: #f1f3f5;
    border-top: 1px solid #dee2e6;
    border-bottom: 1px solid #dee2e6;
    font-size: 12.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #495057;
}
.group-head .gh-count {
    margin-left: auto;
    background: #fff;
    border: 1px solid #dee2e6;
    border-radius: 999px;
    padding: 2px 10px;
    font-size: 12px;
    font-weight: 700;
    color: #495057;
    letter-spacing: 0;
    text-transform: none;
}
.group-head.gh-critical { background: #fdf0f1; color: #842029; border-bottom-color: #f5c2c7; }
.group-head.gh-risk { background: #fff8e1; color: #8a6d00; border-bottom-color: #ffe08a; }
.group-head.gh-good { background: #eaf7ee; color: #137333; border-bottom-color: #b7dfc4; }

/* Severity filter chips */
.filter-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid #dde3ea;
    background: #fff;
    color: #495057;
    border-radius: 999px;
    padding: 6px 14px;
    font-size: 12.5px;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.2s;
    white-space: nowrap;
}
.chip:hover { border-color: #2d6a4f; color: #2d6a4f; }
.chip .chip-count { font-weight: 700; opacity: .7; }
.chip.is-active { background: #2d6a4f; border-color: #2d6a4f; color: #fff; }
.chip.is-active .chip-count { opacity: .9; }
.chip.chip-critical.is-active { background: #b02a37; border-color: #b02a37; }
.chip.chip-risk.is-active { background: #b58105; border-color: #b58105; }
.chip.chip-good.is-active { background: #1d7a37; border-color: #1d7a37; }

/* Step 3: farmer visit summary + grouped visit records */
.visit-summary {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(148px, 1fr));
    gap: 10px;
    margin-bottom: 18px;
}
.visit-summary-item {
    background: #f8f9fa;
    border: 1px solid #e9ecef;
    border-radius: 12px;
    padding: 10px 14px;
}
.visit-summary-item .vsi-label {
    font-size: 10.5px;
    text-transform: uppercase;
    letter-spacing: .05em;
    color: #6c757d;
    font-weight: 700;
    margin-bottom: 2px;
}
.visit-summary-item .vsi-value { font-size: 17px; font-weight: 800; color: #1b4332; }
.visit-summary-item.vsi-critical { background: #fdf0f1; border-color: #f5c2c7; }
.visit-summary-item.vsi-critical .vsi-value { color: #842029; }
.visit-summary-item.vsi-risk { background: #fff8e1; border-color: #ffe08a; }
.visit-summary-item.vsi-risk .vsi-value { color: #8a6d00; }
.visit-summary-item.vsi-good { background: #eaf7ee; border-color: #b7dfc4; }
.visit-summary-item.vsi-good .vsi-value { color: #137333; }
.visit-summary-item.vsi-dead { background: #eef0f2; border-color: #d3d8dc; }
.visit-summary-item.vsi-dead .vsi-value { color: #343a40; }

.visit-groups { display: flex; flex-direction: column; gap: 18px; }
.visit-group {
    border: 1px solid #e2e6ea;
    border-radius: 16px;
    overflow: hidden;
    background: #fff;
}
.visit-group[hidden] { display: none !important; }
.visit-group-head {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 12px 18px;
    color: #fff;
}
.visit-group-head .vgh-title {
    font-size: 13.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
}
.visit-group-head .vgh-note { font-size: 12px; opacity: .9; }
.visit-group-head .vgh-count {
    margin-left: auto;
    background: rgba(255,255,255,0.22);
    border-radius: 999px;
    padding: 3px 11px;
    font-size: 12px;
    font-weight: 700;
}
.visit-group-head .vgh-dead {
    background: rgba(0,0,0,0.2);
    border-radius: 999px;
    padding: 3px 11px;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}
.vg-critical .visit-group-head { background: linear-gradient(135deg, #b02a37, #dc3545); }
.vg-risk .visit-group-head { background: linear-gradient(135deg, #997404, #d39e00); }
.vg-good .visit-group-head { background: linear-gradient(135deg, #1d7a37, #2f9e44); }
.visit-group-body {
    padding: 14px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    background: #f7f9fa;
}

.visit-card {
    border: 1px solid #e2e6ea;
    border-radius: 14px;
    background: #fff;
    overflow: hidden;
}
.visit-card-head {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 11px 16px;
    background: #f1f3f5;
    border-bottom: 1px solid #e2e6ea;
}
.visit-card-head .vc-num { font-weight: 800; font-size: 14px; color: #1b4332; white-space: nowrap; }
.visit-card-head .vc-date { font-size: 12.5px; color: #6c757d; white-space: nowrap; }
.visit-card-head .vc-submitted { font-size: 11.5px; color: #8d8d8d; white-space: nowrap; font-weight: 500; }
.visit-card-head .submitted-time { color: #1b4332; }
.visit-card-head .vc-metrics {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-left: auto;
    font-size: 12.5px;
}
.vc-metric { font-weight: 700; white-space: nowrap; }
.vc-metric-critical { color: #842029; }
.vc-metric-risk { color: #8a6d00; }
.vc-metric-dead { color: #495057; }
.vc-metric-survival { color: #1b4332; }
.vc-died-causes {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    font-size: 12.5px;
    color: #842029;
    font-weight: 600;
}
.vc-btn {
    border: 1px solid #2d6a4f;
    background: #fff;
    color: #2d6a4f;
    border-radius: 999px;
    padding: 4px 12px;
    font-size: 12px;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.2s;
    white-space: nowrap;
}
.vc-btn:hover { background: #2d6a4f; color: #fff; }
.visit-card-body { padding: 16px; }
.visit-card-body .record-modal-section { margin-bottom: 16px; }
.visit-card-body .record-modal-section:last-child { margin-bottom: 0; }
.visit-card-body .record-modal-section-title { font-size: 13px; margin-bottom: 10px; }
.visit-more > summary {
    cursor: pointer;
    font-weight: 700;
    font-size: 13px;
    color: #2d6a4f;
    background: #f1f3f5;
    border: 1px dashed #ced4da;
    border-radius: 10px;
    padding: 9px 14px;
    list-style: none;
    display: flex;
    align-items: center;
    gap: 8px;
    user-select: none;
}
.visit-more > summary::-webkit-details-marker { display: none; }
.visit-more > summary:hover { border-color: #2d6a4f; background: #e8f5e8; }
.visit-more[open] > summary { margin-bottom: 14px; }
.drill-empty {
    text-align: center;
    padding: 46px 20px;
    color: #6c757d;
    background: #fafafa;
    border: 1px dashed #dee2e6;
    border-radius: 14px;
}
.drill-empty i { font-size: 44px; opacity: 0.4; margin-bottom: 14px; display: inline-block; }
.drill-empty h3 { color: #495057; margin-bottom: 8px; font-size: 18px; }

.image-container {
    position: relative;
    display: inline-block;
}
.monitoring-image {
    width: 60px;
    height: 60px;
    object-fit: cover;
    border-radius: 12px;
    border: 3px solid #e9ecef;
    cursor: zoom-in !important;
    transition: all 0.3s ease;
    box-shadow: 0 4px 12px rgba(0,0,0,0.1);
    display: block;
}
.monitoring-image:hover {
    transform: scale(1.1);
    border-color: #2d6a4f;
    box-shadow: 0 12px 30px rgba(45, 106, 79, 0.4);
    z-index: 10;
    position: relative;
}
.no-photo {
    width: 60px;
    height: 60px;
    background: linear-gradient(135deg, #e9ecef, #dee2e6);
    border: 3px dashed #adb5bd;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #6c757d;
    font-size: 20px;
    transition: all 0.3s;
    cursor: default;
}
.no-photo:hover {
    background: linear-gradient(135deg, #f8f9fa, #e9ecef);
    transform: scale(1.05);
}

.image-modal {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    width: 100vw;
    height: 100vh;
    background: rgba(0,0,0,0.95);
    z-index: 10000;
    backdrop-filter: blur(8px);
}
.modal-content {
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    max-width: 95vw;
    max-height: 95vh;
    width: auto;
    height: auto;
    object-fit: contain;
    border-radius: 16px;
    box-shadow: 0 25px 60px rgba(0,0,0,0.6);
    cursor: zoom-out;
    transition: all 0.3s ease;
}
.modal-content:hover {
    box-shadow: 0 35px 80px rgba(0,0,0,0.8);
}
.modal-close {
    position: absolute;
    top: 30px;
    right: 40px;
    color: white;
    font-size: 36px;
    font-weight: bold;
    cursor: pointer;
    background: rgba(255,255,255,0.2);
    width: 55px;
    height: 55px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.3s;
    backdrop-filter: blur(10px);
    z-index: 10001;
}
.modal-close:hover {
    background: rgba(255,255,255,0.4);
    transform: scale(1.1);
}
.modal-nav {
    position: absolute;
    top: 50%;
    transform: translateY(-50%);
    background: rgba(255,255,255,0.2);
    color: white;
    font-size: 28px;
    font-weight: bold;
    width: 60px;
    height: 90px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    border-radius: 12px;
    backdrop-filter: blur(10px);
    transition: all 0.3s;
    user-select: none;
    z-index: 10001;
}
.modal-nav:hover {
    background: rgba(255,255,255,0.4);
    transform: translateY(-50%) scale(1.1);
}
.modal-prev { left: 40px; }
.modal-next { right: 40px; }
.modal-nav.hidden { display: none !important; }

.record-modal {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    width: 100vw;
    height: 100vh;
    background: rgba(0,0,0,0.6);
    z-index: 10000;
    backdrop-filter: blur(4px);
    align-items: center;
    justify-content: center;
}
.record-modal-box {
    background: white;
    width: 90%;
    max-width: 640px;
    max-height: 85vh;
    overflow-y: auto;
    border-radius: 20px;
    box-shadow: 0 25px 60px rgba(0,0,0,0.4);
    position: relative;
}
.record-modal-header {
    background: linear-gradient(135deg, #2d6a4f, #40916c);
    color: white;
    padding: 22px 28px;
    border-radius: 20px 20px 0 0;
    display: flex;
    align-items: center;
    gap: 12px;
    position: sticky;
    top: 0;
    z-index: 2;
}
.record-modal-header h3 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
}
.record-modal-close {
    margin-left: auto;
    cursor: pointer;
    font-size: 26px;
    line-height: 1;
    background: rgba(255,255,255,0.2);
    width: 36px;
    height: 36px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.3s;
}
.record-modal-close:hover {
    background: rgba(255,255,255,0.4);
    transform: scale(1.1);
}
.record-modal-body {
    padding: 28px;
}
.record-modal-section {
    margin-bottom: 24px;
}
.record-modal-section:last-child {
    margin-bottom: 0;
}
.record-modal-section-title {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 12px;
    color: #2d6a4f;
    font-size: 15px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
}
.record-modal-notes {
    margin: 0;
    padding: 14px 16px;
    background: #f8f9fa;
    border-left: 4px solid #40916c;
    border-radius: 8px;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.record-modal-photo-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
    gap: 10px;
}
.record-modal-photo-grid img {
    width: 100%;
    aspect-ratio: 4 / 3;
    object-fit: cover;
    border-radius: 8px;
    cursor: zoom-in;
}
.record-modal-photo {
    width: 100%;
    max-height: 260px;
    object-fit: cover;
    border-radius: 14px;
    margin-bottom: 20px;
    display: block;
}
.record-detail-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
    gap: 16px;
}
.record-detail-item {
    background: #f8f9fa;
    border-radius: 12px;
    padding: 12px 16px;
}
.record-detail-label {
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #6c757d;
    font-weight: 600;
    margin-bottom: 4px;
}
.record-detail-value {
    font-size: 15px;
    color: #212529;
    font-weight: 500;
    word-break: break-word;
}

/* (farmer history modal styles removed - the drill-down replaced them) */

@media (max-width: 1200px) {
    .main { margin-left: 270px; }
}
@media (max-width: 1024px) {
    .main { margin-left: 0; padding: 20px; }
    .sidebar { 
        position: relative; 
        width: 100%; 
        height: auto; 
        padding: 15px;
    }
    .monitoring-image, .no-photo { width: 50px; height: 50px; }
    .no-photo { font-size: 16px; }
    .tech-group-tile { min-width: 92px; }
}
@media (max-width: 768px) {
    .modal-close { top: 20px; right: 20px; width: 45px; height: 45px; font-size: 28px; }
    .modal-nav { width: 45px; height: 70px; font-size: 24px; }
    .modal-prev { left: 15px; }
    .modal-next { right: 15px; }
    th, td { padding: 12px 8px; font-size: 13px; }
    .drill-steps { flex-direction: column; }
    .drill-step { flex: 1 1 auto; }
    .visit-card-head .vc-metrics { margin-left: 0; width: 100%; }
    .visit-summary { grid-template-columns: repeat(auto-fill, minmax(128px, 1fr)); }
}
@media (max-width: 480px) {
    .card { padding: 20px; }
    .card-header { padding: 20px; }
    .monitoring-image, .no-photo { width: 45px; height: 45px; }
    .record-modal-box { max-height: 90vh; }
    .record-modal-body { padding: 20px; }
    .visit-summary { grid-template-columns: 1fr 1fr; }
}
</style>
</head>

<body>

<div class="sidebar">
    <div class="profile">
        Welcome,<br>
        <strong>ADMIN</strong>
    </div>
    <div class="nav">
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php">Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
        <a href="monitoring.php"style="background: rgba(255,255,255,0.2);">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="main">
    <div class="card">
        <div class="card-header">
            <i class="fas fa-clipboard-check" style="font-size: 28px;"></i>
            <h3>Monitoring Reports</h3>
            <span class="count">
                <?php 
                try {
                    $countStmt = $pdo->query("SELECT COUNT(*) as cnt FROM monitoring_records");
                    echo $countStmt ? $countStmt->fetch(PDO::FETCH_ASSOC)['cnt'] : 0;
                } catch (PDOException $e) {
                    echo 0;
                }
                ?> Reports
            </span>
        </div>

        <?php
        $techSummaries = [];
        $overallFarmerCount = 0;
        $overallVisitCount = 0;
        try {
            $techStmt = $pdo->prepare("
                SELECT t.technician_id, COALESCE(t.full_name, 'Unassigned') AS technician_name,
                       COUNT(DISTINCT m.farmer_id) AS farmer_count,
                       COUNT(m.record_id) AS visit_count,
                       COUNT(DISTINCT CASE WHEN m.seedling_condition = 'Critical' THEN m.farmer_id END) AS critical_farmer_count,
                       COALESCE(SUM(CASE WHEN m.seedling_condition = 'Critical' THEN 1 ELSE 0 END), 0) AS critical_visit_count,
                       COUNT(DISTINCT CASE WHEN m.seedling_condition = 'At Risk' THEN m.farmer_id END) AS at_risk_farmer_count,
                       COALESCE(SUM(CASE WHEN m.seedling_condition = 'At Risk' THEN 1 ELSE 0 END), 0) AS at_risk_visit_count,
                       COUNT(DISTINCT CASE WHEN m.seedling_condition IS NULL OR m.seedling_condition NOT IN ('Critical', 'At Risk') THEN m.farmer_id END) AS good_farmer_count,
                       COALESCE(SUM(CASE WHEN m.seedling_condition IS NULL OR m.seedling_condition NOT IN ('Critical', 'At Risk') THEN 1 ELSE 0 END), 0) AS good_visit_count,
                       COALESCE(SUM(m.dead_seedlings), 0) AS dead_total,
                       COALESCE(SUM(CASE WHEN m.dead_seedlings > 0 THEN 1 ELSE 0 END), 0) AS dead_visit_count
                FROM monitoring_records m
                LEFT JOIN technicians t ON m.technician_id = t.technician_id
                GROUP BY t.technician_id, COALESCE(t.full_name, 'Unassigned')
                ORDER BY technician_name ASC
            ");
            $techStmt->execute();
            $techSummaries = $techStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $techSummaries = [];
        }
        $overallFarmerCount = (int)array_sum(array_column($techSummaries, 'farmer_count'));
        $overallVisitCount = (int)array_sum(array_column($techSummaries, 'visit_count'));
        ?>

        <ol class="drill-steps" id="drillSteps">
            <li class="drill-step is-active" data-step-target="1">
                <span class="step-num">1</span>
                <span class="step-label">Technician<small id="step1Name">Select a technician</small></span>
            </li>
            <li class="drill-step" data-step-target="2">
                <span class="step-num">2</span>
                <span class="step-label">Beneficiaries<small id="step2Name">Not selected</small></span>
            </li>
            <li class="drill-step" data-step-target="3">
                <span class="step-num">3</span>
                <span class="step-label">Monitoring Visits<small id="step3Name">Not selected</small></span>
            </li>
        </ol>

        <div id="techListView" class="drill-panel">
            <div class="report-section-title">
                <i class="fas fa-user-tie"></i> Technicians
                <small>Select a technician to view their assigned beneficiaries.</small>
            </div>

            <div class="farmer-filters">
                <div class="filter-search">
                    <i class="fas fa-search"></i>
                    <input type="text" id="techSearch" placeholder="Search technicians by name..." autocomplete="off">
                </div>
                <span class="filter-count" id="techFilterCount"></span>
            </div>

            <?php if (count($techSummaries) > 0): ?>
            <ul class="drill-list tech-list">
                <?php foreach ($techSummaries as $ts): ?>
                <?php
                    $techCriticalFarmers = (int)($ts['critical_farmer_count'] ?? 0);
                    $techCriticalVisits = (int)($ts['critical_visit_count'] ?? 0);
                    $techRiskFarmers = (int)($ts['at_risk_farmer_count'] ?? 0);
                    $techRiskVisits = (int)($ts['at_risk_visit_count'] ?? 0);
                    $techGoodFarmers = (int)($ts['good_farmer_count'] ?? 0);
                    $techGoodVisits = (int)($ts['good_visit_count'] ?? 0);
                    $techDeadTotal = (int)($ts['dead_total'] ?? 0);
                    $techDeadVisits = (int)($ts['dead_visit_count'] ?? 0);
                ?>
                <li class="drill-item tech-item" data-tech="<?= (int)$ts['technician_id'] ?>" data-tech-name="<?= htmlspecialchars($ts['technician_name'], ENT_QUOTES) ?>" onclick="showTechnician(this.dataset.tech)">
                    <span class="tr-icon"><i class="fas fa-user-tie"></i></span>
                    <span class="tr-main">
                        <span class="tr-name"><?= htmlspecialchars($ts['technician_name']) ?></span>
                        <span class="tr-sub"><?= (int)$ts['farmer_count'] ?> beneficiar<?= $ts['farmer_count'] == 1 ? 'y' : 'ies' ?> · <?= (int)$ts['visit_count'] ?> visit<?= $ts['visit_count'] == 1 ? '' : 's' ?></span>
                        <span class="tech-groups">
                            <span class="tech-group-tile tgt-critical<?= $techCriticalVisits === 0 ? ' is-zero' : '' ?>">
                                <span class="tgt-head"><i class="fas fa-triangle-exclamation"></i> Critical</span>
                                <span class="tgt-value"><?= number_format($techCriticalFarmers) ?></span>
                                <span class="tgt-sub"><?= number_format($techCriticalVisits) ?> visit<?= $techCriticalVisits === 1 ? '' : 's' ?></span>
                            </span>
                            <span class="tech-group-tile tgt-risk<?= $techRiskVisits === 0 ? ' is-zero' : '' ?>">
                                <span class="tgt-head"><i class="fas fa-exclamation"></i> At Risk</span>
                                <span class="tgt-value"><?= number_format($techRiskFarmers) ?></span>
                                <span class="tgt-sub"><?= number_format($techRiskVisits) ?> visit<?= $techRiskVisits === 1 ? '' : 's' ?></span>
                            </span>
                            <span class="tech-group-tile tgt-good<?= $techGoodVisits === 0 ? ' is-zero' : '' ?>">
                                <span class="tgt-head"><i class="fas fa-circle-check"></i> Good</span>
                                <span class="tgt-value"><?= number_format($techGoodFarmers) ?></span>
                                <span class="tgt-sub"><?= number_format($techGoodVisits) ?> visit<?= $techGoodVisits === 1 ? '' : 's' ?></span>
                            </span>
                            <span class="tech-group-tile tgt-dead<?= $techDeadTotal === 0 ? ' is-zero' : '' ?>">
                                <span class="tgt-head"><i class="fas fa-skull-crossbones"></i> Died</span>
                                <span class="tgt-value"><?= number_format($techDeadTotal) ?></span>
                                <span class="tgt-sub"><?= number_format($techDeadVisits) ?> visit<?= $techDeadVisits === 1 ? '' : 's' ?></span>
                            </span>
                        </span>
                    </span>
                    <span class="tr-arrow"><i class="fas fa-chevron-right"></i></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <p class="drill-note">Critical and At Risk are counted separately. Tiles show farmers with at least one record in that condition, plus how many visits fall into it. &ldquo;Died&rdquo; is the total number of seedlings lost across the technician&rsquo;s visits.</p>
            <?php else: ?>
            <div class="no-reports-note">
                <i class="fas fa-clipboard-list" style="font-size: 48px; margin-bottom: 16px; opacity: 0.4;"></i>
                <h3>No Monitoring Reports Yet</h3>
                <p>Waiting for technicians to submit their field reports...</p>
            </div>
            <?php endif; ?>
        </div>

        <div id="farmerListView" class="drill-panel" hidden>
            <div class="drill-breadcrumb">
                <button type="button" class="back-btn" onclick="showAllTechnicians()"><i class="fas fa-arrow-left"></i> All Technicians</button>
                <span class="bc-sep">&rsaquo;</span>
                <span><i class="fas fa-user-tie"></i> <strong id="techContextName"></strong></span>
            </div>

            <div class="report-section-title">
                <i class="fas fa-users"></i> Beneficiaries of <span id="farmerContextName"></span>
                <small>Grouped by condition. Click a beneficiary to see the monitoring visits recorded for them.</small>
            </div>

            <div class="farmer-filters">
                <div class="filter-search">
                    <i class="fas fa-search"></i>
                    <input type="text" id="farmerSearch" placeholder="Search beneficiary, barangay, or municipality..." autocomplete="off">
                </div>
                <div class="filter-cond">
                    <i class="fas fa-filter"></i>
                    <select id="conditionFilter">
                        <option value="">All Conditions</option>
                        <option value="Critical">Critical</option>
                        <option value="At Risk">At Risk</option>
                        <option value="Good">Good</option>
                    </select>
                </div>
                <div class="filter-chips" id="farmerGroupChips">
                    <button type="button" class="chip is-active" data-group="">All</button>
                    <button type="button" class="chip chip-critical" data-group="critical"><i class="fas fa-triangle-exclamation"></i> Critical <span class="chip-count" data-count-for="critical">0</span></button>
                    <button type="button" class="chip chip-risk" data-group="risk"><i class="fas fa-exclamation"></i> At Risk <span class="chip-count" data-count-for="risk">0</span></button>
                    <button type="button" class="chip chip-good" data-group="good"><i class="fas fa-circle-check"></i> Good <span class="chip-count" data-count-for="good">0</span></button>
                </div>
                <span class="filter-count" id="filterCount"></span>
            </div>

            <ul id="farmerList" class="drill-list farmer-list">
                <li class="group-head gh-critical" data-farmer-group="critical">
                    <i class="fas fa-triangle-exclamation"></i> Critical Beneficiaries
                    <span class="gh-count" data-farmer-group-count="critical">0</span>
                </li>
                <li class="group-head gh-risk" data-farmer-group="risk" hidden>
                    <i class="fas fa-exclamation"></i> At Risk Beneficiaries
                    <span class="gh-count" data-farmer-group-count="risk">0</span>
                </li>
                <li class="group-head gh-good" data-farmer-group="good" hidden>
                    <i class="fas fa-circle-check"></i> Good Condition Beneficiaries
                    <span class="gh-count" data-farmer-group-count="good">0</span>
                </li>

<?php
try {
    $breakdownColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'height_breakdown'");
    if (!$breakdownColumn || !$breakdownColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN height_breakdown TEXT NULL");
    }
    $deathReasonColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'death_reason'");
    if (!$deathReasonColumn || !$deathReasonColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN death_reason TEXT NULL");
    }
    $pdo->exec("ALTER TABLE monitoring_records MODIFY COLUMN height DECIMAL(10,2) NULL");
    $farmerHasLatLng = false;
    try {
        $farmerLatColumn = $pdo->query("SHOW COLUMNS FROM farmers LIKE 'latitude'");
        $farmerLngColumn = $pdo->query("SHOW COLUMNS FROM farmers LIKE 'longitude'");
        $farmerHasLatLng = $farmerLatColumn && $farmerLatColumn->fetch()
            && $farmerLngColumn && $farmerLngColumn->fetch();
    } catch (PDOException $e) {
        $farmerHasLatLng = false;
    }

    $farmerLatLngSelect = $farmerHasLatLng
        ? "f.latitude AS farmer_latitude,\n            f.longitude AS farmer_longitude,"
        : "NULL AS farmer_latitude,\n            NULL AS farmer_longitude,";

    $query = "
        SELECT 
            m.record_id, m.schedule_id, m.allocation_id, m.monitored_quantity,
            m.farmer_id, m.technician_id, m.surviving_seedlings,
            m.dead_seedlings, m.survival_rate, m.seedling_condition,
            m.height, m.leaf_count, m.leaf_color, COALESCE(m.pests, m.pest) AS pests,
            m.height_breakdown,
            m.latitude, m.longitude, m.field_notes, m.death_reason, m.visit_date, m.uploaded_at,
            f.first_name,
            f.last_name,
            f.barangay, f.municipality, f.province,
            $farmerLatLngSelect
            t.full_name as technician_name,
            fa.batch_id, db.batch_label, cs.seedling_name, cs.variety, fa.item_type, fa.quantity_given,
            ms.scheduled_date, ms.task_description
        FROM monitoring_records m
        LEFT JOIN farmers f ON m.farmer_id = f.farmer_id
        LEFT JOIN technicians t ON m.technician_id = t.technician_id
        LEFT JOIN farmer_allocations fa ON m.allocation_id = fa.allocation_id
        LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        LEFT JOIN monitoring_schedules ms ON m.schedule_id = ms.schedule_id
        ORDER BY m.record_id DESC
    ";

    $stmt = $pdo->prepare($query);
    $stmt->execute();
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $photosByRecord = [];
    $photoGroupsByRecord = [];
    foreach (fetchRecordPhotoRows($pdo) as $photo) {
        $photoPath = getMonitoringImage($photo['photo_path'] ?? '');
        if ($photoPath) {
            $rid = (int)$photo['record_id'];
            $photosByRecord[$rid][] = $photoPath;
            $photoGroupsByRecord[$rid][photoConditionKey($photo['photo_condition'] ?? null)][] = $photoPath;
        }
    }
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}
$techBatchLabels = [];
foreach ($pdo->query("SELECT technician_id, batch_label FROM distribution_batches ORDER BY batch_number ASC, batch_id ASC") as $dbRow) {
    $dbTech = (int)$dbRow['technician_id'];
    if (!isset($techBatchLabels[$dbTech])) {
        $techBatchLabels[$dbTech] = (string)$dbRow['batch_label'];
    }
}

$farmerGroups = [];
$farmerGroupOrder = [];

function classifyMonitoringGroup(array $record): string
{
    $condition = trim((string)($record['seedling_condition'] ?? ''));
    if ($condition === 'Critical' || (int)($record['critical_seedlings'] ?? 0) > 0) {
        return 'critical';
    }
    if ($condition === 'At Risk' || (int)($record['at_risk_seedlings'] ?? 0) > 0) {
        return 'risk';
    }
    return 'good';
}

foreach ($records as $row):
    $total = $row['monitored_quantity'] !== null
        ? (int)$row['monitored_quantity']
        : (($row['surviving_seedlings'] !== null || $row['dead_seedlings'] !== null)
            ? (int)$row['surviving_seedlings'] + (int)$row['dead_seedlings']
            : null);
    $surviving = $row['surviving_seedlings'] !== null ? (int)$row['surviving_seedlings'] : null;
    $dead = $row['dead_seedlings'] !== null ? (int)$row['dead_seedlings'] : null;
    $survivalRate = $row['survival_rate'] !== null ? (float)$row['survival_rate'] : null;
    $recordPhotos = $photosByRecord[(int)$row['record_id']] ?? [];
    $imagePath = $recordPhotos[0] ?? '';
    $recordPhotoGroups = array_replace(['alive' => [], 'dead' => [], 'other' => []], $photoGroupsByRecord[(int)$row['record_id']] ?? []);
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
            $groupCondition = !empty($group['condition'])
                ? (string)$group['condition']
                : monitoringGroupCondition($group);
            if ($groupCondition === 'Critical') $critical += $quantity;
            elseif ($groupCondition === 'At Risk') $atRisk += $quantity;
        }
    }
    $conditionClass = match($condition) {
        'Good' => 'status-good',
        'At Risk' => 'status-risk',
        'Critical' => 'status-critical',
        default => 'status-default'
    };
    $farmerName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));

    $displayLatitude = ($row['latitude'] !== null && $row['latitude'] !== '')
        ? $row['latitude']
        : ($row['farmer_latitude'] ?? null);
    $displayLongitude = ($row['longitude'] !== null && $row['longitude'] !== '')
        ? $row['longitude']
        : ($row['farmer_longitude'] ?? null);

    $batchLabel = (string)($row['batch_label'] ?? '');
    if ($batchLabel === '') {
        $batchLabel = $techBatchLabels[(int)$row['technician_id']] ?? 'Batch 1';
    }

    $detailPayload = $row;
    $detailPayload['farmer_name'] = $farmerName;
    $detailPayload['technician_name'] = $row['technician_name'] ?? 'Unassigned';
    $detailPayload['total_seedlings'] = $total;
    $detailPayload['critical_seedlings'] = $critical;
    $detailPayload['at_risk_seedlings'] = $atRisk;
    $detailPayload['survival_rate'] = $survivalRate !== null ? number_format($survivalRate, 1) . '%' : null;
    $detailPayload['batch_label'] = $batchLabel;
    $detailPayload['latitude'] = $displayLatitude;
    $detailPayload['longitude'] = $displayLongitude;
    $detailPayload['photo_url'] = $imagePath;
    $detailPayload['photo_urls'] = $recordPhotos;
    $detailPayload['photo_groups'] = $recordPhotoGroups;
    unset($detailPayload['first_name'], $detailPayload['last_name'], $detailPayload['farmer_latitude'], $detailPayload['farmer_longitude']);

    $group = classifyMonitoringGroup($detailPayload);
    $detailPayload['group'] = $group;

    $fid = (int)$row['farmer_id'];
    if (!isset($farmerGroups[$fid])) {
        $farmerGroups[$fid] = [
            'farmer_id' => $fid,
            'farmer_name' => $farmerName,
            'barangay' => $row['barangay'],
            'municipality' => $row['municipality'],
            'province' => $row['province'],
            'technician_name' => $row['technician_name'] ?? 'Unassigned',
            'technician_id' => (int)$row['technician_id'],
            'visit_count' => 0,
            'dead_total' => 0,
            'dead_visits' => 0,
            'group_counts' => ['critical' => 0, 'risk' => 0, 'good' => 0],
            'records' => [],
            'latest' => null,
            'latest_key' => -1,
        ];
        $farmerGroupOrder[] = $fid;
    }
    $farmerGroups[$fid]['visit_count']++;
    $farmerGroups[$fid]['group_counts'][$group]++;
    $farmerGroups[$fid]['dead_total'] += max(0, $dead !== null ? (int)$dead : 0);
    if ($dead !== null && (int)$dead > 0) {
        $farmerGroups[$fid]['dead_visits']++;
    }
    $farmerGroups[$fid]['records'][] = $detailPayload;

    $recordKey = (!empty($row['visit_date']) && $row['visit_date'] !== '0000-00-00')
        ? strtotime($row['visit_date'])
        : 0;
    if ($recordKey > $farmerGroups[$fid]['latest_key']) {
        $farmerGroups[$fid]['latest_key'] = $recordKey;
        $farmerGroups[$fid]['latest'] = $detailPayload;
    }
endforeach;

foreach ($farmerGroups as &$group) {
    usort($group['records'], static function (array $a, array $b): int {
        $keyA = (!empty($a['visit_date']) && $a['visit_date'] !== '0000-00-00') ? strtotime($a['visit_date']) : 0;
        $keyB = (!empty($b['visit_date']) && $b['visit_date'] !== '0000-00-00') ? strtotime($b['visit_date']) : 0;
        if ($keyA !== $keyB) return $keyA <=> $keyB;
        return (int)$a['record_id'] <=> (int)$b['record_id'];
    });
    foreach ($group['records'] as $visitIndex => &$record) {
        $record['visit_number'] = $visitIndex + 1;
    }
    unset($record);
}
unset($group);

if (count($farmerGroups) > 0):
    foreach ($farmerGroupOrder as $fid):
        $g = $farmerGroups[$fid];
        $latest = $g['latest'];
        $latestDate = $latest['visit_date'] ?? null;
        $latestSurviving = $latest['surviving_seedlings'] !== null ? (int)$latest['surviving_seedlings'] : null;
        $latestDead = $latest['dead_seedlings'] !== null ? (int)$latest['dead_seedlings'] : null;
        $latestTotal = $latest['total_seedlings'];
        $latestCritical = (int)$latest['critical_seedlings'];
        $latestAtRisk = (int)$latest['at_risk_seedlings'];
        $latestSurvivalRate = $latest['survival_rate'] ? (float)str_replace('%', '', $latest['survival_rate']) : null;
        $latestCondition = $latest['seedling_condition'] ?? 'N/A';
        $latestConditionClass = match($latestCondition) {
            'Good' => 'status-good',
            'At Risk' => 'status-risk',
            'Critical' => 'status-critical',
            default => 'status-default'
        };
        $latestPhoto = (string)($latest['photo_url'] ?? '');

        $farmerPayload = [
            'farmer_id' => $g['farmer_id'],
            'farmer_name' => $g['farmer_name'],
            'barangay' => $g['barangay'],
            'municipality' => $g['municipality'],
            'province' => $g['province'],
            'technician_name' => $g['technician_name'],
            'technician_id' => (int)$g['technician_id'],
            'visit_count' => $g['visit_count'],
            'dead_total' => (int)$g['dead_total'],
            'dead_visits' => (int)$g['dead_visits'],
            'group_counts' => $g['group_counts'],
            'records' => $g['records'],
        ];
        $gc = $g['group_counts'];
        $group = classifyMonitoringGroup($latest);
?>
<li class="drill-item farmer-item clickable-row" data-group="<?= $group ?>" data-tech="<?= (int)$g['technician_id'] ?>" data-farmer="<?= htmlspecialchars(json_encode($farmerPayload), ENT_QUOTES, 'UTF-8') ?>">
    <div class="fi-photo">
        <?php if ($latestPhoto): ?>
            <img src="<?= htmlspecialchars($latestPhoto) ?>"
                 data-full-src="<?= htmlspecialchars($latestPhoto) ?>"
                 class="monitoring-image"
                 alt="Monitoring photo for <?= htmlspecialchars($g['farmer_name']) ?>"
                 title="Click to view full size (<?= strtoupper(pathinfo($latestPhoto, PATHINFO_EXTENSION)) ?> image)"
                 loading="lazy">
        <?php else: ?>
            <div class="no-photo" title="No photo available">📷</div>
        <?php endif; ?>
    </div>
    <div class="fi-main">
        <div class="fi-top">
            <span class="fi-name"><?= htmlspecialchars($g['farmer_name']) ?></span>
            <?php if (!empty($g['barangay']) || !empty($g['municipality'])): ?>
                <span class="fi-loc"><?= htmlspecialchars(trim(trim((string)$g['barangay'] . ', ' . (string)$g['municipality'], ', '))) ?></span>
            <?php endif; ?>
        </div>
        <div class="fi-stats">
            <span>
                <?= empty($latestDate) || $latestDate === '0000-00-00'
                    ? 'No visits recorded yet'
                    : 'Latest Visit: ' . date('M j, Y', strtotime($latestDate)) ?>
            </span>
            <span><i class="fas fa-list-check"></i> <?= (int)$g['visit_count'] ?> visit<?= $g['visit_count'] > 1 ? 's' : '' ?></span>
            <span><i class="fa-solid fa-layer-group"></i> <?= (int)$gc['critical'] ?> critical / <?= (int)$gc['risk'] ?> at-risk / <?= (int)$gc['good'] ?> good visit<?= $g['visit_count'] > 1 ? 's' : '' ?></span>
        </div>
    </div>
    <div class="fi-metrics">
        <span class="fi-metric-critical"><i class="fas fa-triangle-exclamation"></i>Critical: <?= number_format($latestCritical) ?></span>
        <span class="fi-metric-risk"><i class="fas fa-exclamation"></i>At Risk: <?= number_format($latestAtRisk) ?></span>
        <span class="fi-metric-dead"><i class="fa-solid fa-skull-crossbones"></i>Died: <?= $latestDead !== null ? number_format($latestDead) : 'N/A' ?></span>
        <span class="fi-survival" style="color: <?= $latestSurvivalRate >= 80 ? '#28a745' : ($latestSurvivalRate >= 60 ? '#ffc107' : '#dc3545') ?>;"><?= $latestSurvivalRate !== null ? number_format($latestSurvivalRate, 1) . '%' : 'N/A' ?></span>
        <span class="status <?= $latestConditionClass ?>"><?= htmlspecialchars($latestCondition) ?></span>
    </div>
    <span class="fi-arrow"><i class="fas fa-chevron-right"></i></span>
</li>

<?php
    endforeach;
endif;
?>

            </ul>
        </div>

        <div id="visitListView" class="drill-panel" hidden>
            <div class="drill-breadcrumb">
                <button type="button" class="back-btn" onclick="showAllTechnicians()"><i class="fas fa-arrow-left"></i> All Technicians</button>
                <span class="bc-sep">&rsaquo;</span>
                <span><i class="fas fa-user-tie"></i> <strong id="visitTechName"></strong></span>
                <span class="bc-sep">&rsaquo;</span>
                <span><i class="fas fa-users"></i> <strong id="visitFarmerName"></strong></span>
            </div>

            <div class="farmer-filters">
                <div class="filter-search">
                    <i class="fas fa-search"></i>
                    <input type="text" id="visitSearch" placeholder="Search notes, batch, or condition..." autocomplete="off">
                </div>
                <div class="filter-chips" id="visitGroupChips">
                    <button type="button" class="chip is-active" data-group="">All</button>
                    <button type="button" class="chip chip-critical" data-group="critical"><i class="fas fa-triangle-exclamation"></i> Critical <span class="chip-count" data-count-for="critical">0</span></button>
                    <button type="button" class="chip chip-risk" data-group="risk"><i class="fas fa-exclamation"></i> At Risk <span class="chip-count" data-count-for="risk">0</span></button>
                    <button type="button" class="chip chip-good" data-group="good"><i class="fas fa-circle-check"></i> Good <span class="chip-count" data-count-for="good">0</span></button>
                </div>
                <span class="filter-count" id="visitFilterCount"></span>
            </div>

            <div id="visitSummary" class="visit-summary"></div>

            <div id="visitGroups" class="visit-groups"></div>
        </div>
    </div>
</div>

<div id="imageModal" class="image-modal">
    <span class="modal-close" onclick="closeImageModal()">&times;</span>
    <span class="modal-nav modal-prev" onclick="prevImage()">&lsaquo;</span>
    <img id="modalImage" class="modal-content" alt="Full size image">
    <span class="modal-nav modal-next" onclick="nextImage()">&rsaquo;</span>
</div>

<div id="recordModal" class="record-modal">
    <div class="record-modal-box">
        <div class="record-modal-header">
            <i class="fas fa-clipboard-list"></i>
            <h3>Monitoring Record Details</h3>
            <span class="record-modal-close" onclick="closeRecordModal()">&times;</span>
        </div>
        <div class="record-modal-body" id="recordModalBody">
        </div>
    </div>
</div>

<script>
let currentImageIndex = -1;
let imageGallery = [];

document.addEventListener('DOMContentLoaded', function() {
    console.log('🚀 Initializing Image Viewer...');
    
    imageGallery = Array.from(document.querySelectorAll('.monitoring-image'))
        .filter(img => img.dataset.fullSrc && img.dataset.fullSrc.trim() !== '')
        .map((img, index) => ({ 
            src: img.dataset.fullSrc, 
            element: img,
            index: index 
        }));
    
    console.log(`✅ Found ${imageGallery.length} images ready to view`);
    
    document.querySelectorAll('.monitoring-image').forEach((img, index) => {

        img.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            console.log('🖼️ Image clicked:', this.dataset.fullSrc);
            openImageModal(this.dataset.fullSrc);
        });
        
        img.addEventListener('mouseenter', function() {
            this.style.transform = 'scale(1.05)';
            this.style.borderColor = '#2d6a4f';
        });
        img.addEventListener('mouseleave', function() {
            this.style.transform = 'scale(1)';
            this.style.borderColor = '#e9ecef';
        });
    });
    
    document.querySelectorAll('.farmer-item').forEach(row => {
        row.style.transition = 'background 0.2s ease, transform 0.2s ease';
        row.addEventListener('mouseenter', () => {
            row.style.transform = 'translateX(4px)';
        });
        row.addEventListener('mouseleave', () => {
            row.style.transform = 'translateX(0)';
        });
    });

    // Make each farmer row clickable to open their monitoring visits (level 3).
    document.querySelectorAll('.farmer-item[data-farmer]').forEach(row => {
        row.addEventListener('click', function(e) {
            // Don't drill in if the click was on the photo
            // (that already opens the image modal via its own handler).
            if (e.target.closest('.monitoring-image')) return;
            openFarmerVisits(this.dataset.farmer);
        });
    });

    // Step 1 filter: technician search.
    const techSearch = document.getElementById('techSearch');
    if (techSearch) techSearch.addEventListener('input', applyTechFilters);

    // Step 2 filters: live search + condition dropdown + severity chips.
    const searchInput = document.getElementById('farmerSearch');
    if (searchInput) searchInput.addEventListener('input', applyFilters);
    const conditionSelect = document.getElementById('conditionFilter');
    if (conditionSelect) conditionSelect.addEventListener('change', applyFilters);
    document.querySelectorAll('#farmerGroupChips .chip').forEach(chip => {
        chip.addEventListener('click', () => {
            document.querySelectorAll('#farmerGroupChips .chip').forEach(c => c.classList.remove('is-active'));
            chip.classList.add('is-active');
            applyFilters();
        });
    });

    // Step 3 filters: search + severity chips.
    const visitSearch = document.getElementById('visitSearch');
    if (visitSearch) visitSearch.addEventListener('input', applyVisitFilters);
    document.querySelectorAll('#visitGroupChips .chip').forEach(chip => {
        chip.addEventListener('click', () => {
            document.querySelectorAll('#visitGroupChips .chip').forEach(c => c.classList.remove('is-active'));
            chip.classList.add('is-active');
            applyVisitFilters();
        });
    });
    document.querySelectorAll('.drill-step[data-step-target]').forEach(step => {
        step.addEventListener('click', () => {
            const target = step.dataset.stepTarget;
            if (target === '1') showAllTechnicians();
            else if (target === '2' && activeTech) showTechnician(activeTech);
        });
    });

    console.log('🎉 Image viewer fully loaded! Click any thumbnail to test.');
});

let activeTech = null;
let activeFarmer = null;
let activeFarmerGroup = '';
let activeVisitGroup = '';

function showTechnician(techId) {
    activeTech = String(techId);
    activeFarmer = null;
    activeFarmerMeta = null;

    document.getElementById('techListView').hidden = true;
    document.getElementById('visitListView').hidden = true;
    document.getElementById('farmerListView').hidden = false;

    const techItem = document.querySelector('.tech-item[data-tech="' + activeTech + '"]');
    const techName = techItem
        ? (techItem.dataset.techName || techItem.querySelector('.tr-name').textContent)
        : 'Technician';
    const nameEl = document.getElementById('techContextName');
    if (nameEl) nameEl.textContent = techName;
    const farmerCtx = document.getElementById('farmerContextName');
    if (farmerCtx) farmerCtx.textContent = techName;
    setStep(2, techName);

    renderFarmerList();
}

function showAllTechnicians() {
    activeTech = null;
    activeFarmer = null;
    activeFarmerMeta = null;
    document.getElementById('techListView').hidden = false;
    document.getElementById('farmerListView').hidden = true;
    document.getElementById('visitListView').hidden = true;
    const search = document.getElementById('farmerSearch');
    const cond = document.getElementById('conditionFilter');
    if (search) search.value = '';
    if (cond) cond.value = '';
    document.querySelectorAll('#farmerGroupChips .chip').forEach((c, i) => c.classList.toggle('is-active', i === 0));
    renderFarmerList();
    applyTechFilters();
    setStep(1);
}

// Highlight the active step and mark the earlier ones as done.
function setStep(level, label) {
    document.querySelectorAll('.drill-step').forEach(step => {
        const target = Number(step.dataset.stepTarget);
        step.classList.toggle('is-active', target === level);
        step.classList.toggle('is-done', target < level);
    });
    if (level >= 2) {
        const s2 = document.getElementById('step2Name');
        if (s2) s2.textContent = label || 'Not selected';
    }
    if (level >= 3) {
        const s3 = document.getElementById('step3Name');
        if (s3) s3.textContent = label || 'Not selected';
    }
}

// Show/hide the farmer rows that match the active technician and the filters.
function renderFarmerList() {
    const rows = document.querySelectorAll('.farmer-item[data-farmer]');
    const searchEl = document.getElementById('farmerSearch');
    const condEl = document.getElementById('conditionFilter');
    const query = (searchEl ? searchEl.value : '').trim().toLowerCase();
    const condition = condEl ? condEl.value : '';
    const activeChip = document.querySelector('#farmerGroupChips .chip.is-active');
    const group = activeChip ? activeChip.dataset.group : '';

    let visible = 0;
    let techVisible = 0;
    const groupCounts = { critical: 0, risk: 0, good: 0 };

    rows.forEach(row => {
        const techMatch = !activeTech || row.dataset.tech === activeTech;
        if (techMatch) techVisible++;

        const name = row.querySelector('.fi-name') ? row.querySelector('.fi-name').textContent : '';
        const loc = row.querySelector('.fi-loc') ? row.querySelector('.fi-loc').textContent : '';
        const searchMatch = !query || (name + ' ' + loc).toLowerCase().includes(query);

        const statusEl = row.querySelector('.status');
        const condMatch = !condition || (statusEl && statusEl.textContent.trim() === condition);
        const groupMatch = !group || row.dataset.group === group;

        const show = techMatch && searchMatch && condMatch && groupMatch;
        row.style.display = show ? '' : 'none';
        if (show) {
            visible++;
            if (techMatch && row.dataset.group) groupCounts[row.dataset.group]++;
        }
    });

    // Group headers only render when they have rows to label.
    document.querySelectorAll('[data-farmer-group]').forEach(head => {
        const key = head.dataset.farmerGroup;
        const count = groupCounts[key] || 0;
        head.hidden = count === 0;
        const badge = head.querySelector('[data-farmer-group-count]');
        if (badge) badge.textContent = count;
    });
    document.querySelectorAll('#farmerGroupChips [data-count-for]').forEach(badge => {
        badge.textContent = groupCounts[badge.dataset.countFor] || 0;
    });

    let empty = document.getElementById('techEmptyRow');
    if (visible === 0) {
        if (!empty) {
            const list = document.getElementById('farmerList');
            if (list && rows.length > 0) {
                empty = document.createElement('li');
                empty.id = 'techEmptyRow';
                empty.className = 'farmer-empty';
                list.appendChild(empty);
            }
        }
        if (empty) {
            empty.innerHTML = (techVisible === 0)
                ? '<i class="fas fa-user-slash"></i><br>No monitoring reports for this technician yet.'
                : '<i class="fas fa-search"></i><br>No farmers match the current filter.';
            empty.style.display = '';
        }
    } else if (empty) {
        empty.style.display = 'none';
    }

    const countEl = document.getElementById('filterCount');
    if (countEl && rows.length > 0) {
        const total = activeTech ? techVisible : rows.length;
        countEl.textContent = 'Showing ' + visible + ' of ' + total + ' farmer' + (total === 1 ? '' : 's');
    }
}

function applyFilters() {
    renderFarmerList();
}

// Step 1: filter the technician list by name.
function applyTechFilters() {
    const rows = document.querySelectorAll('.tech-item[data-tech]');
    const el = document.getElementById('techSearch');
    const query = (el ? el.value : '').trim().toLowerCase();
    let visible = 0;
    rows.forEach(row => {
        const nameEl = row.querySelector('.tr-name');
        const name = nameEl ? nameEl.textContent : '';
        const show = !query || name.toLowerCase().includes(query);
        row.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const countEl = document.getElementById('techFilterCount');
    if (countEl && rows.length > 0) {
        countEl.textContent = 'Showing ' + visible + ' of ' + rows.length + ' technician' + (rows.length === 1 ? '' : 's');
    }
}

function escapeModalHtml(value) {
    return String(value ?? 'N/A').replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[character]));
}

function modalValue(value, fallback = 'Not recorded') {
    return value === null || value === undefined || value === '' ? fallback : escapeModalHtml(value);
}

function modalDate(value, includeTime = false) {
    if (!value || value === '0000-00-00') return 'Not recorded';
    const date = new Date(value.replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return escapeModalHtml(value);
    const options = includeTime
        ? { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }
        : { year: 'numeric', month: 'short', day: 'numeric' };
    return escapeModalHtml(date.toLocaleString('en-US', options));
}

function modalItem(label, value) {
    return `<div class="record-detail-item">
        <div class="record-detail-label">${escapeModalHtml(label)}</div>
        <div class="record-detail-value">${value}</div>
    </div>`;
}

function buildReportInfoHtml(record) {
    return `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="fas fa-file-lines"></i> Report Information</h4>
        <div class="record-detail-grid">
            ${modalItem('Report ID', modalValue(record.record_id))}
            ${modalItem('Monitoring Date', modalDate(record.visit_date))}
            ${modalItem('Submitted', modalDate(record.uploaded_at, true))}
            ${modalItem('Technician', modalValue(record.technician_name, 'Unassigned'))}
            ${modalItem('Schedule', modalValue(record.task_description, 'Not linked'))}
            ${modalItem('Scheduled Date', modalDate(record.scheduled_date))}
        </div>
    </div>`;
}

function buildFarmerSeedlingHtml(record) {
    const itemType = record.item_type === 'seednut' ? 'Seednut' : 'Seedling';
    return `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="fas fa-seedling"></i> Beneficiary and Seedling Information</h4>
        <div class="record-detail-grid">
            ${modalItem('Farmer', modalValue(record.farmer_name))}
            ${modalItem('Farm Location', modalValue([record.barangay, record.municipality, record.province].filter(Boolean).join(', ')))}
            ${modalItem('Seedling Type', modalValue(record.seedling_name))}
            ${modalItem('Variety', modalValue(record.variety))}
            ${modalItem('Item Type', modalValue(itemType))}
            ${modalItem('Quantity Allocated', modalValue(record.quantity_given))}
            ${modalItem('Quantity Monitored', modalValue(record.monitored_quantity ?? record.total_seedlings))}
            ${modalItem('Batch', modalValue(record.batch_label, 'Not linked'))}
        </div>
    </div>`;
}

/* Per-cause quantities read from the stored breakdown, keyed by cause. Records
 * saved before the breakdown existed return null, so their causes are listed
 * without a count rather than pretending to be zero. */
function deathReasonQuantities(record) {
    let groups = [];
    try {
        const parsed = (typeof record.death_reason === 'string' && record.death_reason)
            ? JSON.parse(record.death_reason)
            : record.death_reason;
        if (parsed && Array.isArray(parsed.groups)) groups = parsed.groups;
    } catch (e) { /* no breakdown stored */ }

    const quantities = {};
    groups.forEach(function (group) {
        const reason = String(group?.reason || '');
        if (reason === '') return;
        quantities[reason] = (quantities[reason] || 0) + Math.max(0, parseInt(group.quantity || 0, 10) || 0);
    });
    return groups.length ? quantities : null;
}

/* Badges for the causes of death on a visit with dead seedlings, each showing
 * how many seedlings died from that cause. */
function deathReasonsHtml(record) {
    const dead = Math.max(0, parseInt(record.dead_seedlings || 0, 10) || 0);
    if (dead <= 0) return '';

    let causes = [];
    let other = '';
    try {
        const parsed = (typeof record.death_reason === 'string' && record.death_reason)
            ? JSON.parse(record.death_reason)
            : record.death_reason;
        if (parsed && Array.isArray(parsed.causes)) causes = parsed.causes;
        if (parsed && parsed.other) other = String(parsed.other);
    } catch (e) { /* left as defaults */ }

    if (causes.length === 0 && other === '') {
        return modalItem('Probable Cause(s) of Death', modalValue('Not specified'));
    }

    const quantities = deathReasonQuantities(record);
    const badges = causes.map(function (cause) {
        let label = escapeModalHtml(cause);
        if (cause === 'Other' && other) {
            label = 'Other: <span class="fw-bold">' + escapeModalHtml(other) + '</span>';
        }
        if (quantities) {
            const quantity = quantities[cause] || 0;
            if (quantity > 0) label += ' <span class="fw-bold">&middot; ' + quantity + '</span>';
        }
        return '<span class="badge rounded-pill text-bg-danger-subtle border px-2 py-1">' + label + '</span>';
    }).join(' ');
    return modalItem('Probable Cause(s) of Death', badges);
}

/* Compact cause badges shown directly on each visit card in the farmer's visit
 * list, so the admin sees WHY seedlings were lost without opening anything. */
function deathReasonsInlineHtml(record) {
    const dead = Math.max(0, parseInt(record.dead_seedlings || 0, 10) || 0);
    if (dead <= 0) return '';

    let causes = [];
    let other = '';
    try {
        const parsed = (typeof record.death_reason === 'string' && record.death_reason)
            ? JSON.parse(record.death_reason)
            : record.death_reason;
        if (parsed && Array.isArray(parsed.causes)) causes = parsed.causes;
        if (parsed && parsed.other) other = String(parsed.other);
    } catch (e) { /* left as defaults */ }

    if (causes.length === 0 && other === '') return '';

    const quantities = deathReasonQuantities(record);
    const badges = causes.map(function (cause) {
        let label = escapeModalHtml(cause);
        if (cause === 'Other' && other) {
            label = 'Other: <b>' + escapeModalHtml(other) + '</b>';
        }
        if (quantities) {
            const quantity = quantities[cause] || 0;
            if (quantity > 0) label += ' <b>&middot; ' + quantity + '</b>';
        }
        return '<span class="badge rounded-pill bg-danger-subtle text-danger-emphasis border border-danger-subtle px-2 py-1">' + label + '</span>';
    }).join(' ');
    return '<div class="vc-died-causes"><i class="fa-solid fa-skull-crossbones"></i> Cause(s) of death: ' + badges + '</div>';
}

function buildMonitoringDetailsHtml(record) {
    const conditionClass = record.seedling_condition === 'Critical'
        ? 'status-critical'
        : record.seedling_condition === 'At Risk' ? 'status-risk' : 'status-good';
    return `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="fas fa-heartbeat"></i> Monitoring Details</h4>
        <div class="record-detail-grid">
            ${modalItem('Surviving Seedlings', modalValue(record.surviving_seedlings, '0'))}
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
}

function buildLocationHtml(record) {
    return `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="fas fa-location-dot"></i> Recorded Location</h4>
        <div class="record-detail-grid">
            ${modalItem('Latitude', modalValue(record.latitude))}
            ${modalItem('Longitude', modalValue(record.longitude))}
        </div>
    </div>`;
}

function buildObservationsHtml(record) {
    return `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="fas fa-note-sticky"></i> Observations</h4>
        <p class="record-modal-notes">${modalValue(record.field_notes, 'N/A')}</p>
    </div>`;
}

/**
 * Per-group seedling condition, mirroring the shared PHP rule so the admin view
 * cannot reach a different verdict than the technician's report. Only used for
 * records written before the condition was stored with the visit.
 */
function monitoringGroupCondition(group) {
    const quantity = Math.max(0, parseInt((group && group.quantity) || '0', 10) || 0);
    if (quantity <= 0) return 'N/A';

    let score = 0;
    const rawHeight = (group && group.height);
    if (rawHeight !== null && rawHeight !== undefined && rawHeight !== '' && !Number.isNaN(parseFloat(rawHeight))) {
        const height = parseFloat(rawHeight);
        score += height >= 40 ? 2 : (height >= 30 ? 1 : -2);
    }
    const rawLeaves = (group && group.leaf_count);
    if (rawLeaves !== null && rawLeaves !== undefined && rawLeaves !== '' && !Number.isNaN(parseInt(rawLeaves, 10))) {
        const leaves = parseInt(rawLeaves, 10);
        score += leaves >= 5 ? 2 : (leaves >= 3 ? 1 : -1);
    }
    const color = (group && group.leaf_color) || '';
    score += color === 'Green' ? 1 : (color === 'Yellow' ? -1 : (color === 'Brown' ? -2 : 0));
    const pests = (group && group.pests) || '';
    score += pests === 'Yes' ? -2 : (pests === 'No' ? 1 : 0);

    if (score >= 4) return 'Good';
    if (score <= -1) return 'Critical';
    return 'At Risk';
}

function buildBreakdownHtml(record) {
    const breakdown = Array.isArray(record.height_breakdown)
        ? record.height_breakdown
        : (typeof record.height_breakdown === 'string' ? (() => { try { return JSON.parse(record.height_breakdown); } catch (e) { return []; } })() : []);
    if (!breakdown.length) return '';
    /* Every group is listed under its own name and with its own condition, so a
     * visit with two or more groups does not read as several identical rows.
     * The condition is the one stored with the visit; records written before it
     * was stored are scored from the group's own figures instead. */
    return `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="fas fa-ruler-vertical"></i> Height Breakdown</h4>
        <div class="record-detail-grid">${breakdown.map((group, index) => {
            const groupName = (group && (group.group_name || group.label)) || `Group ${index + 1}`;
            const condition = (group && group.condition) || monitoringGroupCondition(group);
            const conditionClass = condition === 'Critical'
                ? 'status-critical'
                : condition === 'At Risk' ? 'status-risk' : 'status-good';
            const summary = `${modalValue(group.quantity, 'N/A')} seedlings, ${modalValue(group.height, 'N/A')} cm, ${modalValue(group.leaf_count, 'N/A')} leaves, ${modalValue(group.leaf_color)}; pests: ${modalValue(group.pests)}`;
            return modalItem(escapeModalHtml(groupName), `${summary}<br><span class="status ${conditionClass}">${escapeModalHtml(condition)}</span>`);
        }).join('')}</div>
    </div>`;
}

function buildPhotosHtml(record) {
    /* Photos are shown by the seedling condition they were uploaded under.
     * Photos saved before the alive/dead split have no condition and stay under
     * "Submitted Photos". Records without grouped data fall back to one list. */
    const section = (title, icon, photos) => photos.length ? `<div class="record-modal-section">
        <h4 class="record-modal-section-title"><i class="${icon}"></i> ${title} (${photos.length})</h4>
        <div class="record-modal-photo-grid">${photos.map(photo =>
            `<img src="${escapeModalHtml(photo)}" data-photo-src="${escapeModalHtml(photo)}" alt="Monitoring report photo">`
        ).join('')}</div>
    </div>` : '';

    const groups = record.photo_groups && typeof record.photo_groups === 'object' ? record.photo_groups : null;
    if (groups) {
        return section('Alive Seedlings Photos', 'fas fa-seedling', groups.alive || [])
            + section('Dead Seedlings Photos', 'fas fa-skull-crossbones', groups.dead || [])
            + section('Submitted Photos', 'fas fa-camera', groups.other || []);
    }
    const photos = Array.isArray(record.photo_urls) ? record.photo_urls : (record.photo_url ? [record.photo_url] : []);
    return section('Submitted Photos', 'fas fa-camera', photos);
}

function buildRecordDetailHtml(record) {
    return buildReportInfoHtml(record)
        + buildFarmerSeedlingHtml(record)
        + buildMonitoringDetailsHtml(record)
        + buildLocationHtml(record)
        + buildObservationsHtml(record)
        + buildBreakdownHtml(record)
        + buildPhotosHtml(record);
}

function bindModalPhotos(root) {
    if (!root) return;
    root.querySelectorAll('.record-modal-photo-grid img').forEach(photo => {
        photo.addEventListener('click', () => openImageModal(photo.dataset.photoSrc));
    });
}

function openRecordModal(recordJson) {
    if (!recordJson) return;

    let record;
    try {
        record = JSON.parse(recordJson);
    } catch (err) {
        console.error('Failed to parse record data:', err);
        return;
    }

    const body = document.getElementById('recordModalBody');
    body.innerHTML = buildRecordDetailHtml(record);
    bindModalPhotos(body);

    const modal = document.getElementById('recordModal');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

let activeFarmerMeta = null;

// Level 2 -> 3: show the monitoring visits recorded for the selected farmer.
function openFarmerVisits(farmerJson) {
    if (!farmerJson) return;

    let farmer;
    try {
        farmer = JSON.parse(farmerJson);
    } catch (err) {
        console.error('Failed to parse farmer data:', err);
        return;
    }

    activeFarmerMeta = farmer;
    activeVisitGroup = '';

    document.getElementById('farmerListView').hidden = true;
    document.getElementById('visitListView').hidden = false;

    const techName = document.getElementById('techContextName');
    const visitTech = document.getElementById('visitTechName');
    if (visitTech) visitTech.textContent = techName ? techName.textContent : (farmer.technician_name || 'Unassigned');
    const visitFarmer = document.getElementById('visitFarmerName');
    if (visitFarmer) visitFarmer.textContent = farmer.farmer_name || 'Farmer';

    const search = document.getElementById('visitSearch');
    if (search) search.value = '';
    document.querySelectorAll('#visitGroupChips .chip').forEach((c, i) => c.classList.toggle('is-active', i === 0));

    setStep(3, farmer.farmer_name);
    renderVisitGroups();
}

const VISIT_GROUP_META = {
    critical: { title: 'Critical', note: 'Needs immediate intervention', cls: 'vg-critical' },
    risk: { title: 'At Risk', note: 'Monitor closely on the next visit', cls: 'vg-risk' },
    good: { title: 'Good Condition', note: 'Tracking as expected', cls: 'vg-good' }
};

function renderVisitGroups() {
    const farmer = activeFarmerMeta;
    const host = document.getElementById('visitGroups');
    const summary = document.getElementById('visitSummary');
    if (!farmer || !host) return;

    const records = Array.isArray(farmer.records) ? farmer.records : [];
    const grouped = { critical: [], risk: [], good: [] };
    records.forEach((record, index) => {
        const key = ['critical', 'risk', 'good'].includes(record.group) ? record.group : 'good';
        grouped[key].push({ record, index });
    });

    // Farmer-level roll-up, so the numbers above the groups stay honest.
    // Critical / At Risk / Good are counted in SEEDLINGS, not visits, so the
    // tiles line up with the per-visit seedling metrics on each card.
    const totals = { visits: records.length, critical: 0, risk: 0, good: 0, dead: 0, deadVisits: 0 };
    records.forEach(record => {
        const total = Number(record.monitored_quantity ?? record.total_seedlings);
        const critical = Number(record.critical_seedlings) || 0;
        const atRisk = Number(record.at_risk_seedlings) || 0;
        if (!Number.isNaN(critical)) totals.critical += critical;
        if (!Number.isNaN(atRisk)) totals.risk += atRisk;
        if (!Number.isNaN(total)) totals.good += Math.max(0, total - critical - atRisk);
        const dead = Number(record.dead_seedlings);
        if (!Number.isNaN(dead) && dead > 0) { totals.dead += dead; totals.deadVisits++; }
    });

    if (summary) {
        summary.innerHTML = [
            { label: 'Total Visits', value: totals.visits, cls: '' },
            { label: 'Critical Seedlings', value: totals.critical, cls: 'vsi-critical' },
            { label: 'At-Risk Seedlings', value: totals.risk, cls: 'vsi-risk' },
            { label: 'Good Seedlings', value: totals.good, cls: 'vsi-good' },
            { label: 'Died Seedlings', value: totals.dead, cls: 'vsi-dead' }
        ].map(item => `<div class="visit-summary-item ${item.cls}">
            <div class="vsi-label">${item.label}</div>
            <div class="vsi-value">${Number(item.value).toLocaleString()}</div>
        </div>`).join('');
    }

    if (!records.length) {
        host.innerHTML = `<div class="drill-empty">
            <i class="fas fa-folder-open"></i>
            <h3>No monitoring visits</h3>
            <p>No reports have been recorded for this beneficiary yet.</p>
        </div>`;
        return;
    }

    host.innerHTML = Object.keys(VISIT_GROUP_META).map(key => {
        const meta = VISIT_GROUP_META[key];
        const items = grouped[key];
        const deadTotal = items.reduce((sum, item) => {
            const dead = Number(item.record.dead_seedlings);
            return Number.isNaN(dead) ? sum : sum + dead;
        }, 0);
        const deadBadge = deadTotal > 0
            ? `<span class="vgh-dead"><i class="fa-solid fa-skull-crossbones"></i> ${deadTotal.toLocaleString()} died</span>`
            : '';
        const cards = items.map(entry => buildVisitCardHtml(entry.record, entry.index)).join('');
        return `<section class="visit-group ${meta.cls}" data-visit-group="${key}"${items.length ? '' : ' hidden'}>
            <div class="visit-group-head">
                <span class="vgh-title"><i class="fas fa-list-check"></i> ${meta.title}</span>
                <span class="vgh-note">${meta.note}</span>
                ${deadBadge}
                <span class="vgh-count">${items.length} visit${items.length === 1 ? '' : 's'}</span>
            </div>
            <div class="visit-group-body">${cards}</div>
        </section>`;
    }).join('');

    bindModalPhotos(host);
    applyVisitFilters();
}

// A single visit: compact header with the key numbers, details collapsed.
function buildVisitCardHtml(record, index) {
    const visitLabel = record.visit_number || (index + 1);
    const conditionClass = record.seedling_condition === 'Critical'
        ? 'status-critical'
        : record.seedling_condition === 'At Risk' ? 'status-risk' : 'status-good';
    const dead = Number(record.dead_seedlings);
    const critical = Number(record.critical_seedlings) || 0;
    const atRisk = Number(record.at_risk_seedlings) || 0;
    const survival = record.survival_rate;

    let html = `<article class="visit-card">
        <div class="visit-card-head">
            <span class="vc-num">Visit ${escapeModalHtml(visitLabel)}</span>
            <span class="vc-date"><i class="fas fa-calendar-day"></i> ${modalDate(record.visit_date)}</span>
            ${record.uploaded_at ? `<span class="vc-submitted"><i class="fa-solid fa-clock"></i> Submitted <span class="submitted-time">${modalDate(record.uploaded_at, true)}</span></span>` : ''}
            <span class="status ${conditionClass}">${modalValue(record.seedling_condition)}</span>
            <div class="vc-metrics">
                <span class="vc-metric vc-metric-critical"><i class="fas fa-triangle-exclamation"></i> Critical: ${critical.toLocaleString()}</span>
                <span class="vc-metric vc-metric-risk"><i class="fas fa-exclamation"></i> At Risk: ${atRisk.toLocaleString()}</span>
                <span class="vc-metric vc-metric-dead"><i class="fa-solid fa-skull-crossbones"></i> Died: ${Number.isNaN(dead) ? 'N/A' : dead.toLocaleString()}</span>
                <span class="vc-metric vc-metric-survival"><i class="fas fa-seedling"></i> ${modalValue(survival, 'N/A')}</span>
            </div>
            ${deathReasonsInlineHtml(record)}
            <button type="button" class="vc-btn" onclick="openRecordModal(this.closest('.visit-card').dataset.record)"><i class="fas fa-expand"></i> Full details</button>
        </div>
        <div class="visit-card-body">
            <details class="visit-more">
                <summary><i class="fas fa-chevron-down"></i> Show visit details</summary>
                ${buildMonitoringDetailsHtml(record)}
                ${buildObservationsHtml(record)}
                ${buildBreakdownHtml(record)}
                ${buildPhotosHtml(record)}
            </details>
        </div>
    </article>`;

    return html.replace('<article class="visit-card">',
        `<article class="visit-card" data-record="${escapeModalHtml(JSON.stringify(record))}">`);
}

function applyVisitFilters() {
    const host = document.getElementById('visitGroups');
    if (!host || !activeFarmerMeta) return;

    const el = document.getElementById('visitSearch');
    const query = (el ? el.value : '').trim().toLowerCase();
    const activeChip = document.querySelector('#visitGroupChips .chip.is-active');
    const filter = activeChip ? activeChip.dataset.group : '';

    let visible = 0;
    host.querySelectorAll('.visit-group').forEach(group => {
        const key = group.dataset.visitGroup;
        const groupMatch = !filter || key === filter;
        let groupVisible = 0;
        group.querySelectorAll('.visit-card').forEach(card => {
            const text = card.textContent.toLowerCase();
            const show = groupMatch && (!query || text.includes(query));
            card.hidden = !show;
            if (show) groupVisible++;
        });
        group.hidden = groupVisible === 0;
        visible += groupVisible;
    });

    document.querySelectorAll('#visitGroupChips [data-count-for]').forEach(badge => {
        const key = badge.dataset.countFor;
        const group = host.querySelector('.visit-group[data-visit-group="' + key + '"]');
        badge.textContent = group ? group.querySelectorAll('.visit-card').length : 0;
    });

    const countEl = document.getElementById('visitFilterCount');
    if (countEl) {
        const total = activeFarmerMeta.records ? activeFarmerMeta.records.length : 0;
        countEl.textContent = 'Showing ' + visible + ' of ' + total + ' visit' + (total === 1 ? '' : 's');
    }
}

function closeRecordModal() {
    const modal = document.getElementById('recordModal');
    modal.style.display = 'none';
    document.body.style.overflow = '';
}

document.getElementById('recordModal').addEventListener('click', function(e) {
    if (e.target === this) closeRecordModal();
});

function openImageModal(imageSrc) {
    console.log('🔍 Opening modal for:', imageSrc);
    
    if (!imageSrc) {
        alert('No image available');
        return;
    }
    
    const modal = document.getElementById('imageModal');
    const modalImg = document.getElementById('modalImage');
    
    currentImageIndex = imageGallery.findIndex(img => img.src === imageSrc);
    
    modalImg.src = imageSrc;
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    document.body.style.paddingRight = `${window.innerWidth - document.documentElement.clientWidth}px`;
    
    const hasMultiple = imageGallery.length > 1;
    document.querySelector('.modal-prev').classList.toggle('hidden', !hasMultiple);
    document.querySelector('.modal-next').classList.toggle('hidden', !hasMultiple);
    
    preloadNearbyImages();
}

function closeImageModal() {
    const modal = document.getElementById('imageModal');
    modal.style.display = 'none';
    document.body.style.overflow = '';
    document.body.style.paddingRight = '';
    currentImageIndex = -1;
}

function prevImage() {
    if (currentImageIndex > 0) {
        currentImageIndex--;
        document.getElementById('modalImage').src = imageGallery[currentImageIndex].src;
        preloadNearbyImages();
    }
}

function nextImage() {
    if (currentImageIndex < imageGallery.length - 1 && currentImageIndex !== -1) {
        currentImageIndex++;
        document.getElementById('modalImage').src = imageGallery[currentImageIndex].src;
        preloadNearbyImages();
    }
}

function preloadNearbyImages() {
    if (currentImageIndex === -1) return;
    
    const preloadCount = 2;
    for (let i = Math.max(0, currentImageIndex - preloadCount); 
         i <= Math.min(imageGallery.length - 1, currentImageIndex + preloadCount); i++) {
        if (i !== currentImageIndex) {
            const img = new Image();
            img.src = imageGallery[i].src;
        }
    }
}

document.getElementById('imageModal').addEventListener('click', function(e) {
    if (e.target === this) closeImageModal();
});

document.addEventListener('keydown', function(e) {
    const imgModal = document.getElementById('imageModal');
    const recModal = document.getElementById('recordModal');
    if (imgModal.style.display === 'block') {
        switch(e.key) {
            case 'Escape': closeImageModal(); break;
            case 'ArrowLeft': prevImage(); break;
            case 'ArrowRight': nextImage(); break;
        }
    } else if (recModal.style.display === 'flex') {
        if (e.key === 'Escape') closeRecordModal();
    } else if (e.key === 'Escape') {
        // Escape walks back up the drill-down, one level at a time.
        const visitPanel = document.getElementById('visitListView');
        const farmerPanel = document.getElementById('farmerListView');
        if (visitPanel && !visitPanel.hidden) {
            activeFarmerMeta = null;
            visitPanel.hidden = true;
            farmerPanel.hidden = false;
            if (activeTech) showTechnician(activeTech);
        } else if (farmerPanel && !farmerPanel.hidden) {
            showAllTechnicians();
        }
    }
});

let startX = 0;
const modalImage = document.getElementById('modalImage');
modalImage.addEventListener('touchstart', e => startX = e.touches[0].clientX);
modalImage.addEventListener('touchend', e => {
    const endX = e.changedTouches[0].clientX;
    const diffX = startX - endX;
    if (Math.abs(diffX) > 50) {
        if (diffX > 0) nextImage();
        else prevImage();
    }
});

window.addEventListener('load', () => {
    if (window.scrollY > 0) {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
});
</script>

</body>
</html>
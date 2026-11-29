<?php
session_start();
require_once '../database/db_connect.php';

if (!isset($_SESSION['farmer_id'])) {
    header("Location: farmer_login.php");
    exit();
}

$current_farmer_id = (int)$_SESSION['farmer_id'];

try {
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_allocations,
            COALESCE(SUM(quantity_given), 0) as total_seedlings,
            COUNT(DISTINCT seedling_id) as unique_varieties
        FROM farmer_allocations 
        WHERE farmer_id = ?
    ");
    $stmt->execute([$current_farmer_id]);
    $allocation_summary = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $total_seedlings = (int)$allocation_summary['total_seedlings'];
    $total_allocations = (int)$allocation_summary['total_allocations'];
    $unique_varieties = (int)$allocation_summary['unique_varieties'];
    
    $allocStmt = $pdo->prepare("
        SELECT 
            fa.allocation_id,
            fa.quantity_given,
            fa.date_distributed,
            cs.seedling_name,
            cs.variety,
            t.full_name as technician_name
        FROM farmer_allocations fa
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        LEFT JOIN technicians t ON fa.technician_id = t.technician_id
        WHERE fa.farmer_id = ?
        ORDER BY fa.date_distributed DESC
    ");
    $allocStmt->execute([$current_farmer_id]);
    $allocations_list = $allocStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $techStmt = $pdo->prepare("
        SELECT GROUP_CONCAT(DISTINCT t.full_name SEPARATOR ', ') as technicians
        FROM farmer_allocations fa
        LEFT JOIN technicians t ON fa.technician_id = t.technician_id
        WHERE fa.farmer_id = ?
    ");
    $techStmt->execute([$current_farmer_id]);
    $techRow = $techStmt->fetch(PDO::FETCH_ASSOC);
    $technicians = $techRow['technicians'] ?? null;

    $stmt = $pdo->prepare("
        SELECT 
            mr.surviving_seedlings,
            mr.survival_rate,
            mr.seedling_condition,
            mr.uploaded_at as report_date,
            s.task_description,
            s.status as schedule_status,
            t.full_name as technician_name,
            GROUP_CONCAT(DISTINCT cs.seedling_name SEPARATOR ', ') as seedlings
        FROM monitoring_records mr
        LEFT JOIN monitoring_schedules s ON mr.schedule_id = s.schedule_id
        LEFT JOIN farmer_allocations fa ON mr.allocation_id = fa.allocation_id
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        LEFT JOIN technicians t ON mr.technician_id = t.technician_id
        WHERE mr.farmer_id = ?
        GROUP BY mr.record_id
        ORDER BY mr.uploaded_at DESC
        LIMIT 5
    ");
    $stmt->execute([$current_farmer_id]);
    $recent_reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("
        SELECT 
            s.schedule_id,
            s.scheduled_date, 
            s.task_description, 
            s.status,
            t.full_name as technician_name
        FROM monitoring_schedules s
        LEFT JOIN technicians t ON s.technician_id = t.technician_id
        WHERE s.farmer_id = ? 
        AND (s.status IS NULL OR s.status <> 'Completed')
        AND (
            s.scheduled_date >= CURDATE()
            OR (
                (
                    LOWER(COALESCE(s.status, '')) LIKE '%cancel%'
                    OR LOWER(COALESCE(s.status, '')) LIKE '%resched%'
                    OR COALESCE(s.task_description, '') LIKE '%Rescheduled on%'
                )
                AND EXISTS (
                    SELECT 1
                    FROM monitoring_schedules n
                    WHERE n.farmer_id = s.farmer_id
                    AND n.schedule_id > s.schedule_id
                    AND n.scheduled_date >= CURDATE()
                    AND (n.status IS NULL OR LOWER(n.status) <> 'completed')
                    AND LOWER(COALESCE(n.status, '')) NOT LIKE '%cancel%'
                    AND LOWER(COALESCE(n.status, '')) NOT LIKE '%resched%'
                    AND COALESCE(n.task_description, '') NOT LIKE '%Rescheduled on%'
                )
            )
        )
        ORDER BY s.scheduled_date ASC, s.schedule_id ASC
        LIMIT 8
    ");
    $stmt->execute([$current_farmer_id]);
    $upcoming_visits = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $countStmt = $pdo->prepare("
        SELECT COUNT(*) as total_upcoming
        FROM monitoring_schedules s
        WHERE s.farmer_id = ?
        AND s.scheduled_date >= CURDATE()
        AND (s.status IS NULL OR s.status NOT IN ('Completed', 'Cancelled', 'Canceled', 'Rescheduled'))
        AND LOWER(COALESCE(s.status, '')) NOT LIKE '%cancel%'
        AND LOWER(COALESCE(s.status, '')) NOT LIKE '%resched%'
        AND COALESCE(s.task_description, '') NOT LIKE '%Rescheduled on%'
    ");
    $countStmt->execute([$current_farmer_id]);
    $total_upcoming_visits = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total_upcoming'] ?? 0);

} catch (PDOException $e) {
    error_log("Dashboard error: " . $e->getMessage());
    $total_seedlings = 0;
    $total_allocations = 0;
    $unique_varieties = 0;
    $technicians = null;
    $allocations_list = [];
    $recent_reports = [];
    $upcoming_visits = [];
    $total_upcoming_visits = 0;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Beneficiary Dashboard | PCA Coconut Seedlings</title>
    <style>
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
        }
        h1, h2, h3, h4, h5, h6, .h1, .h2, .h3, .h4, .h5, .h6 { margin-top: 0; margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
        h1, .h1 { font-size: calc(1.375rem + 1.5vw); }
        h2, .h2 { font-size: calc(1.325rem + .9vw); }
        h3, .h3 { font-size: calc(1.3rem + .6vw); }
        h4, .h4 { font-size: calc(1.275rem + .3vw); }
        h5, .h5 { font-size: 1.25rem; }
        h6, .h6 { font-size: 1rem; }
        @media (min-width: 1200px) {
            h1, .h1 { font-size: 2.5rem; }
            h2, .h2 { font-size: 2rem; }
            h3, .h3 { font-size: 1.75rem; }
            h4, .h4 { font-size: 1.5rem; }
        }
        p { margin-top: 0; margin-bottom: 1rem; }
        ul, ol { margin-top: 0; margin-bottom: 1rem; padding-left: 2rem; }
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
        button, [type="button"], [type="submit"] { -webkit-appearance: button; appearance: button; }
        button:not(:disabled), [type="button"]:not(:disabled) { cursor: pointer; }
        [hidden] { display: none !important; }
        .icon {
            width: 1em;
            height: 1em;
            flex-shrink: 0;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.4;
            stroke-linecap: round;
            stroke-linejoin: round;
            vertical-align: -.125em;
        }
        .nav { display: flex; flex-wrap: wrap; padding-left: 0; margin-bottom: 0; list-style: none; }
        .nav-link {
            display: block;
            padding: .5rem 1rem;
            color: #0d6efd;
            text-decoration: none;
            background: none;
            border: 0;
            transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out;
        }
        .nav-link:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(255,255,255,.35); }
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
        .g-5 { --gx: 3rem; --gy: 3rem; }
        .col { flex: 1 0 0%; }
        .col-auto { flex: 0 0 auto; width: auto; }
        .col-12 { flex: 0 0 auto; width: 100%; }
        @media (min-width: 992px) { .col-lg-6 { flex: 0 0 auto; width: 50%; } }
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
        .btn:disabled { pointer-events: none; opacity: .65; }
        .btn-lg { padding: .5rem 1rem; font-size: 1.25rem; border-radius: .5rem; }
        .btn-primary { color: #fff; background-color: #0d6efd; border-color: #0d6efd; }
        .btn-primary:hover { color: #fff; background-color: #0b5ed7; border-color: #0a58ca; }
        .btn-primary:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(49,132,253,.5); }
        .btn-primary:active { color: #fff; background-color: #0a58ca; border-color: #0a53be; }
        .btn-success { color: #fff; background-color: #198754; border-color: #198754; }
        .btn-success:hover { color: #fff; background-color: #157347; border-color: #146c43; }
        .btn-success:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(60,153,110,.5); }
        .btn-outline-light { color: #f8f9fa; border-color: #f8f9fa; }
        .btn-outline-light:hover, .btn-outline-light:active { color: #000; background-color: #f8f9fa; border-color: #f8f9fa; }
        .btn-outline-light:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem rgba(248,249,250,.5); }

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
        .table { width: 100%; margin-bottom: 1rem; color: #000; vertical-align: top; border-color: #dee2e6; }
        .table > :not(caption) > * > * { padding: .5rem; border-bottom-width: 1px; }
        .table > tbody { vertical-align: inherit; }
        .table > thead { vertical-align: bottom; }
        .table > :not(:first-child) { border-top: 2px solid currentcolor; }
        .table-sm > :not(caption) > * > * { padding: .25rem; }
        .table-bordered > :not(caption) > * { border-width: 1px 0; }
        .table-bordered > :not(caption) > * > * { border-width: 0 1px; }
        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .d-flex { display: flex !important; }
        .d-block { display: block !important; }
        @media (min-width: 992px) {
            .d-lg-none { display: none !important; }
            .d-lg-block { display: block !important; }
        }
        .flex-column { flex-direction: column !important; }
        .flex-grow-1 { flex-grow: 1 !important; }
        .align-items-center { align-items: center !important; }
        .justify-content-center { justify-content: center !important; }
        .align-middle { vertical-align: middle !important; }
        .h-100 { height: 100% !important; }
        .position-fixed { position: fixed !important; }
        .position-absolute { position: absolute !important; }
        .position-sticky { position: sticky !important; }
        .img-fluid { max-width: 100%; height: auto; }
        .text-center { text-align: center !important; }
        .text-start { text-align: left !important; }
        .small { font-size: .875em; }
        .fw-bold { font-weight: 700 !important; }
        .fw-semibold { font-weight: 600 !important; }
        .text-muted { color: rgba(33,37,41,.75) !important; }
        .text-primary { color: #0d6efd !important; }
        .text-white { color: #fff !important; }
        .text-white-50 { color: rgba(255,255,255,.5) !important; }
        .text-dark { color: #212529 !important; }
        .bg-primary { background-color: #0d6efd !important; }
        .bg-secondary { background-color: #6c757d !important; }
        .border-bottom { border-bottom: 1px solid #dee2e6 !important; }
        .border-dark-subtle { border-color: #adb5bd !important; }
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
        .mt-auto { margin-top: auto !important; }
        .mx-auto { margin-left: auto !important; margin-right: auto !important; }
        @media (min-width: 992px) { .mb-lg-0 { margin-bottom: 0 !important; } }
    </style>
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --secondary-gradient: linear-gradient(135deg, #10b981 0%, #34d399 100%);
            --card-shadow: 0 10px 30px rgba(0,0,0,0.08);
            --card-shadow-hover: 0 20px 40px rgba(0,0,0,0.12);
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
            min-height: 100vh;
            line-height: 1.6;
        }

        .sidebar {
            background:linear-gradient(180deg, #1b4332, #2d6a4f);
            box-shadow: 4px 0 20px rgba(0,0,0,0.1);
            height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            z-index: 1000;
            width: 280px;
        }

        .sidebar-logo {
            width: 60px;
            height: auto;
            border-radius: 12px;
        }

        .nav-link {
            color: rgba(255,255,255,0.8) !important;
            padding: 14px 20px;
            border-radius: 12px;
            margin: 4px 16px;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            font-weight: 500;
            font-size: 0.95rem;
        }

        .nav-link:hover, .nav-link.active {
            background: rgba(255,255,255,0.15);
            color: white !important;
            transform: translateX(8px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }

        .main-content {
            margin-left: 280px;
            padding: 2.5rem;
            min-height: 100vh;
        }

        .stats-row {
            margin-bottom: 3rem;
        }

        .stat-card {
            background: white;
            border-radius: 24px;
            padding: 3rem 2.5rem;
            box-shadow: var(--card-shadow);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            border: none;
            text-align: center;
            height: 100%;
            position: relative;
            overflow: hidden;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 6px;
        }

        .seedlings-card::before {
            background: var(--primary-gradient);
        }

        .visits-card::before {
            background: var(--secondary-gradient);
        }

        .stat-card:hover {
            transform: translateY(-8px);
            box-shadow: var(--card-shadow-hover);
        }

        .stat-icon {
            width: 80px;
            height: 80px;
            border-radius: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            margin: 0 auto 1.5rem;
            color: white;
        }

        .seedlings-icon {
            box-shadow: 0 12px 32px rgba(102, 126, 234, 0.3);
            background: var(--primary-gradient);
        }

        .visits-icon {
            box-shadow: 0 12px 32px rgba(16, 185, 129, 0.3);
            background: var(--secondary-gradient);
        }

        .stat-number {
            font-size: 3.5rem;
            font-weight: 800;
            background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            line-height: 1;
            margin-bottom: 0.75rem;
            letter-spacing: -0.02em;
        }

        .stat-label {
            font-size: 1.125rem;
            font-weight: 600;
            color: #64748b;
            margin-bottom: 1rem;
            letter-spacing: -0.01em;
        }

        .stat-badge {
            font-size: 0.85rem;
            padding: 0.4rem 1rem;
            border-radius: 50px;
            font-weight: 600;
        }

        .content-card {
            background: white;
            border-radius: 20px;
            box-shadow: var(--card-shadow);
            overflow: hidden;
            height: 100%;
        }

        .card-header {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
            padding: 1.75rem 2rem;
            border-bottom: 1px solid #e2e8f0;
            margin-bottom: 0;
        }

        .card-title {
            font-size: 1.375rem;
            font-weight: 700;
            color: #1e293b;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .card-title i, .card-title .icon {
            color: #667eea;
            width: 24px;
        }

        .card-body {
            padding: 2rem;
        }

        .recent-item {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 1.75rem;
            margin-bottom: 1.25rem;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
            overflow: hidden;
        }

        .recent-item::before {
            content: '';
            position: absolute;
            left: 0;
            top: 0;
            bottom: 0;
            width: 4px;
            background: linear-gradient(180deg, #10b981 0%, #34d399 100%);
        }

        .recent-item:hover {
            background: white;
            box-shadow: 0 12px 32px rgba(0,0,0,0.08);
            transform: translateX(4px);
            border-color: #cbd5e1;
        }

        .item-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 1.25rem;
            gap: 1rem;
        }

        .item-date {
            font-size: 1.1rem;
            font-weight: 700;
            color: #1e293b;
            margin: 0;
        }

        .item-tech {
            font-size: 0.875rem;
            color: #64748b;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .status-badge, .condition-badge {
            padding: 0.5rem 1rem;
            border-radius: 50px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: capitalize;
        }

        .status-pending { background: #dbeafe; color: #1e40af; }
        .status-completed { background: #d1fae5; color: #047857; }
        .status-cancelled { background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; }
        .status-in_progress { background: #fef3c7; color: #d97706; }
        
        .condition-good { background: #d1fae5; color: #047857; }
        .condition-at_risk, .condition-risk, .condition-at-risk { background: #fef3c7; color: #d97706; }
        .condition-critical { background: #fee2e2; color: #dc2626; }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 1.5rem;
        }

        .detail-item {
            text-align: center;
        }

        .detail-label {
            font-size: 0.8rem;
            color: #64748b;
            font-weight: 500;
            margin-bottom: 0.25rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .detail-value {
            font-size: 1.1rem;
            font-weight: 700;
            color: #1e293b;
        }

        .detail-value.success { color: #10b981; }
        .detail-value.primary { color: #3b82f6; }

        .empty-state {
            text-align: center;
            padding: 4rem 2rem;
            color: #64748b;
        }

        .empty-icon {
            font-size: 4rem;
            opacity: 0.4;
            margin-bottom: 1.5rem;
        }

        .visit-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1.25rem;
            background: #f8fafc;
            border-radius: 12px;
            margin-bottom: 0.75rem;
            border: 1px solid #e2e8f0;
        }

        .visit-date-badge {
            background: linear-gradient(135deg, #10b981 0%, #34d399 100%);
            color: white;
            padding: 0.5rem 1rem;
            border-radius: 10px;
            font-weight: 700;
            min-width: 80px;
            text-align: center;
        }

        .visit-details {
            flex: 1;
            margin-left: 1rem;
        }

        .visit-task {
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 0.25rem;
        }

        .visit-tech {
            font-size: 0.875rem;
            color: #64748b;
        }
        .visit-item.visit-cancelled {
            background: #fef2f2;
            border-color: #fecaca;
            border-left: 4px solid #dc2626;
        }

        .visit-item.visit-cancelled .visit-date-badge {
            background: #fee2e2;
            color: #dc2626;
            border: 1px solid #fecaca;
        }

        .visit-item.visit-cancelled .visit-task {
            color: #94a3b8;
            text-decoration: line-through;
        }

        .visit-item.visit-cancelled .visit-tech {
            color: #94a3b8;
        }
        .sidebar-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
            z-index: 1040;
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.3s ease, visibility 0.3s ease;
        }
        .sidebar-backdrop.show {
            opacity: 1;
            visibility: visible;
        }
        .sidebar-close { display: none; }

        /* Stops the page behind the open panel from scrolling on touch. */
        @media (max-width: 991.98px) {
            body.sidebar-open { overflow: hidden; }
        }

        @media (max-width: 992px) {
            .main-content { margin-left: 0; padding: 1.5rem; }
            .sidebar {
                transform: translateX(-100%);
                transition: transform 0.3s ease;
                /* Never wider than the viewport, or it covers everything and
                   leaves no visible backdrop to tap. */
                width: min(280px, 82vw);
                /* dvh keeps the panel within the visible area so the last nav
                   item cannot hide behind mobile browser chrome. */
                height: 100vh;
                height: 100dvh;
                overflow-y: auto;
                overscroll-behavior: contain;
                z-index: 1050;
            }
            .sidebar.show { transform: translateX(0); }
            .sidebar-close { display: inline-flex; }
            .stat-card { margin-bottom: 2rem; padding: 2.5rem 2rem; }
        }

        @media (max-width: 768px) {
            .main-content { padding: 1.25rem 1rem; }
            .detail-grid { grid-template-columns: 1fr 1fr; }
            .item-header { flex-direction: column; align-items: flex-start; gap: 0.5rem; }
        }

        @media (max-width: 480px) {
            .main-content { padding: 1rem 0.75rem; }
            .detail-grid { grid-template-columns: 1fr; }
            .stat-card { padding: 1.75rem 1.25rem; margin-bottom: 1.25rem; }
            /* 3.5rem numerals overflow a 320-360px card once the value grows. */
            .stat-number { font-size: 2.5rem; }
            .stat-icon { width: 64px; height: 64px; font-size: 1.6rem; margin-bottom: 1rem; }
            .stat-label { font-size: 1rem; }
            /* The hover lift is meaningless on touch and can stick after a tap. */
            .stat-card:hover { transform: none; }
            .allocation-item { flex-wrap: wrap; gap: 0.5rem; }
        }

        .allocation-item {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            margin-bottom: 0.75rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .allocation-info {
            flex: 1;
        }

        .allocation-seedling {
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 0.25rem;
        }

        .allocation-date {
            font-size: 0.8rem;
            color: #64748b;
        }

        .allocation-qty {
            background: var(--primary-gradient);
            color: white;
            padding: 0.4rem 1rem;
            border-radius: 20px;
            font-weight: 700;
            font-size: 0.9rem;
        }

        .alert-info {
            background: #dbeafe;
            border: none;
            border-radius: 12px;
            color: #1e40af;
            padding: 1rem 1.5rem;
        }

        .debug-card {
            background: #fff3cd;
            border: 1px solid #ffc107;
            border-radius: 12px;
            padding: 1.5rem;
            margin-bottom: 2rem;
        }
    </style>
</head>
<body>
    <svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
        <defs>
            <symbol id="i-box-arrow-right" viewBox="0 0 16 16"><path d="M6.5 3h-4v10h4M6 8h8M11 5l3 3-3 3"/></symbol>
            <symbol id="i-calendar-event" viewBox="0 0 16 16"><rect x="2" y="3" width="12" height="11" rx="1.5"/><path d="M2 6.5h12M5 1.5v3M11 1.5v3"/><rect x="9.3" y="8.8" width="2.6" height="2.6" rx=".4"/></symbol>
            <symbol id="i-calendar-x" viewBox="0 0 16 16"><rect x="2" y="3" width="12" height="11" rx="1.5"/><path d="M2 6.5h12M5 1.5v3M11 1.5v3M6.3 8.8l3.4 3.4M9.7 8.8l-3.4 3.4"/></symbol>
            <symbol id="i-calendar3" viewBox="0 0 16 16"><rect x="2" y="3" width="12" height="11" rx="1.5"/><path d="M2 6.5h12M5 1.5v3M11 1.5v3"/></symbol>
            <symbol id="i-clock-history" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></symbol>
            <symbol id="i-database" viewBox="0 0 16 16"><ellipse cx="8" cy="4" rx="5" ry="2"/><path d="M3 4v8c0 1.1 2.2 2 5 2s5-.9 5-2V4M3 8c0 1.1 2.2 2 5 2s5-.9 5-2"/></symbol>
            <symbol id="i-file-bar-graph" viewBox="0 0 16 16"><path d="M4 1.5h5.5L13 5v9.5H4zM9.5 1.5V5H13M6 12.5v-2M8.5 12.5v-4M11 12.5v-3"/></symbol>
            <symbol id="i-file-earmark-plus" viewBox="0 0 16 16"><path d="M4 1.5h5.5L13 5v9.5H4zM9.5 1.5V5H13M8.5 8v4M6.5 10h4"/></symbol>
            <symbol id="i-flower3" viewBox="0 0 16 16"><path d="M8 14.5V8M8 9.5C4.8 9.5 3.3 7.6 3.3 4.5 6.2 4.5 8 6.2 8 9.5zM8 8.2c0-2.8 1.6-4.7 4.7-4.7 0 2.9-1.7 4.7-4.7 4.7z"/></symbol>
            <symbol id="i-house-door" viewBox="0 0 16 16"><path d="M2 8l6-5.5L14 8M3.5 7v6.5h9V7M6.5 13.5v-4h3v4"/></symbol>
            <symbol id="i-list" viewBox="0 0 16 16"><path d="M2 4h12M2 8h12M2 12h12"/></symbol>
            <symbol id="i-person" viewBox="0 0 16 16"><circle cx="8" cy="5" r="2.5"/><path d="M3 14c.6-3 2.7-4.5 5-4.5s4.4 1.5 5 4.5"/></symbol>
            <symbol id="i-person-badge" viewBox="0 0 16 16"><rect x="3" y="1.5" width="10" height="13" rx="1.5"/><circle cx="8" cy="7" r="1.8"/><path d="M5.5 12.2c.5-1.4 1.4-2 2.5-2s2 .6 2.5 2M6.5 3.8h3"/></symbol>
            <symbol id="i-person-circle" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6.5"/><circle cx="8" cy="6.5" r="2"/><path d="M3.8 12.8c.8-2 2.4-3 4.2-3s3.4 1 4.2 3"/></symbol>
            <symbol id="i-seedling" viewBox="0 0 16 16"><path d="M8 14.5V7.5M8 8C8 5 6 3 3 3c0 3 2 5 5 5zM8 10.5c0-2 1.5-3.5 4-3.5 0 2.5-1.5 3.5-4 3.5z"/></symbol>
            <symbol id="i-speedometer2" viewBox="0 0 16 16"><path d="M2 11.5a6 6 0 1 1 12 0M8 11.5l3-4.5M4 11.5h1M11 11.5h1"/></symbol>
            <symbol id="i-x-lg" viewBox="0 0 16 16"><path d="M3 3l10 10M13 3L3 13"/></symbol>
        </defs>
    </svg>
    <button class="btn btn-primary position-fixed mobile-menu-toggle d-lg-none"
            id="mobileMenuToggle" type="button"
            style="top: 1rem; left: 1rem; z-index: 1030;"
            aria-label="Open navigation menu" aria-expanded="false" aria-controls="sidebarMenu"
            onclick="toggleSidebar()">
        <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-list"/></svg>
    </button>

    <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true" onclick="toggleSidebar(false)"></div>

    <nav id="sidebarMenu" class="sidebar d-lg-block" aria-label="Main navigation">
        <button type="button" class="btn btn-outline-light sidebar-close position-absolute"
                style="top: .75rem; right: .75rem; z-index: 1051; line-height: 1;"
                aria-label="Close navigation menu" onclick="toggleSidebar(false)">
            <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-x-lg"/></svg>
        </button>
        <div class="position-sticky pt-5 px-4 pb-4 h-100 d-flex flex-column">
            <div class="text-center mb-5 pb-4 border-bottom border-dark-subtle">
                <img src="../logopca.png" alt="PCA Logo" class="img-fluid sidebar-logo mb-3 mx-auto">
                <h5 class="text-white fw-bold mb-1">Beneficiary Portal</h5>
                <p class="text-white-50 small mb-0">Coconut Seedlings</p>
            </div>
            
            <ul class="nav flex-column flex-grow-1 mt-4">
                <li class="nav-item">
                    <a class="nav-link active" href="farmer_dashboard.php">
                        <svg class="icon me-3" aria-hidden="true" focusable="false"><use href="#i-house-door"/></svg> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="farmer_profile.php">
                        <svg class="icon me-3" aria-hidden="true" focusable="false"><use href="#i-person-circle"/></svg> Profile
                    </a>
                </li>
                <li class="nav-item mt-auto">
                    <a class="nav-link" href="farmer_logout.php">
                        <svg class="icon me-3" aria-hidden="true" focusable="false"><use href="#i-box-arrow-right"/></svg> Log Out
                    </a>
                </li>
            </ul>
        </div>
    </nav>

    <main class="main-content">
        <div class="container-fluid px-0">

            <div class="row align-items-center mb-5">
                <div class="col">
                    <h1 class="h2 fw-bold text-dark mb-1">
                        <svg class="icon text-primary me-2 align-middle" aria-hidden="true" focusable="false"><use href="#i-speedometer2"/></svg>
                        Dashboard
                    </h1>
                    <p class="text-muted mb-0">Welcome back! Here's your coconut seedlings overview.</p>
                </div>
            </div>

            <?php if (!empty($debug_allocations)): ?>
            <div class="debug-card mb-4">
                <h6 class="fw-bold mb-3"><svg class="icon me-2" aria-hidden="true" focusable="false"><use href="#i-database"/></svg>Debug: Your Allocations</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Seedling</th>
                                <th>Quantity</th>
                                <th>Technician</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($debug_allocations as $alloc): ?>
                            <tr>
                                <td><?= $alloc['allocation_id'] ?></td>
                                <td><?= htmlspecialchars($alloc['seedling_name'] ?? 'Unknown') ?></td>
                                <td><?= $alloc['quantity_given'] ?></td>
                                <td><?= htmlspecialchars($alloc['technician_name'] ?? 'Unknown') ?></td>
                                <td><?= date('M d, Y', strtotime($alloc['date_distributed'])) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>

<div class="row stats-row">
    <div class="col-lg-6 mb-4 mb-lg-0">
        <div class="stat-card seedlings-card">
            <div class="stat-icon seedlings-icon">
                <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-seedling"/></svg>
            </div>
            <div class="stat-number"><?= number_format($total_seedlings); ?></div>
            <div class="stat-label">Total Seedlings Received</div>
            <div class="row g-2 justify-content-center mb-3">
                <div class="col-auto">
                    <span class="badge bg-primary stat-badge">
                        <?= $unique_varieties ?> Varieties
                    </span>
                </div>
                <div class="col-auto">
                    <span class="badge bg-secondary stat-badge">
                        <?= $total_allocations ?> Distributions
                    </span>
                </div>
            </div>
            
            <!-- <?php if (!empty($allocations_list)): ?>
                <div class="mt-3 text-start px-3">
                    <h6 class="text-muted mb-2 fw-semibold">Distribution History:</h6>
                    <?php foreach ($allocations_list as $alloc): ?>
                        <div class="allocation-item">
                            <div class="allocation-info">
                                <div class="allocation-seedling">
                                    <?= htmlspecialchars($alloc['seedling_name'] ?? 'Unknown Variety') ?>
                                </div>
                                <div class="allocation-date">
                                    <svg class="icon me-1" aria-hidden="true" focusable="false"><use href="#i-person-badge"/></svg>
                                    <?= htmlspecialchars($alloc['technician_name'] ?? 'Unknown Tech') ?> • 
                                    <svg class="icon ms-1" aria-hidden="true" focusable="false"><use href="#i-calendar3"/></svg>
                                    <?= date('M d, Y', strtotime($alloc['date_distributed'])) ?>
                                </div>
                            </div>
                            <div class="allocation-qty">
                                +<?= (int)$alloc['quantity_given'] ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?> -->
            
            <?php if ($technicians): ?>
                <small class="text-muted d-block mt-3">
                    <svg class="icon me-1" aria-hidden="true" focusable="false"><use href="#i-person-badge"/></svg>
                    Managed by: <?= htmlspecialchars($technicians); ?>
                </small>
            <?php endif; ?>
        </div>
    </div>
    
    <div class="col-lg-6">
        <div class="stat-card visits-card">
            <div class="stat-icon visits-icon">
                <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-calendar-event"/></svg>
            </div>
            <div class="stat-number"><?= number_format($total_upcoming_visits); ?></div>
            <div class="stat-label">Upcoming Technician Visits</div>
            <?php if (!empty($upcoming_visits)): ?>
                <div class="mt-3 text-start px-3">
                    <?php foreach ($upcoming_visits as $visit): ?>
                        <?php
                            $status_key = strtolower(str_replace(' ', '-', trim($visit['status'] ?? '')));
                            $is_cancelled = in_array($status_key, ['cancelled', 'canceled', 'rescheduled'], true)
                                || strpos($status_key, 'cancel') !== false
                                || strpos($status_key, 'resched') !== false
                                || stripos($visit['task_description'] ?? '', 'Rescheduled on') !== false;

                            $status_class = 'pending';
                            $status_label = $visit['status'] ?? 'Pending';
                            if ($status_key === 'completed') {
                                $status_class = 'completed';
                            } elseif ($is_cancelled) {
                                $status_class = 'cancelled';
                                $status_label = 'Cancelled';
                            } elseif ($status_key === 'in-progress' || $status_key === 'in_progress') {
                                $status_class = 'in_progress';
                            }
                        ?>
                        <div class="visit-item <?= $is_cancelled ? 'visit-cancelled' : ''; ?>">
                            <div class="visit-date-badge">
                                <?= date('M d', strtotime($visit['scheduled_date'])); ?>
                            </div>
                            <div class="visit-details">
                                <div class="visit-task">
                                    <?php
                                        $task_text = trim(preg_replace('/\s*\|\s*Rescheduled on .*$/s', '', $visit['task_description'] ?? ''));
                                        if ($task_text === '') {
                                            $task_text = 'Regular Monitoring Visit';
                                        }
                                    ?>
                                    <?= htmlspecialchars($task_text); ?>
                                </div>
                                <div class="visit-tech">
                                    <svg class="icon me-1" aria-hidden="true" focusable="false"><use href="#i-person"/></svg>
                                    <?= htmlspecialchars($visit['technician_name'] ?? 'TBD'); ?>
                                </div>
                            </div>
                            <span class="status-badge status-<?= $status_class; ?>">
                                <?= htmlspecialchars($status_label); ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="mt-3 text-muted">
                    <svg class="icon me-2" aria-hidden="true" focusable="false"><use href="#i-calendar-x"/></svg>
                    No upcoming visits scheduled
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

            <!-- Recent Reports Section -->
            <!-- <div class="row g-5">
                <div class="col-12">
                    <div class="content-card h-100">
                        <div class="card-header">
                            <h3 class="card-title">
                                <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-clock-history"/></svg>
                                Recent Monitoring Reports
                            </h3>
                        </div> -->
                        <!-- <div class="card-body">
                            <?php if (!empty($recent_reports)): ?>
                                <?php foreach ($recent_reports as $report): ?>
                                    <div class="recent-item">
                                        <div class="item-header">
                                            <div>
                                                <h5 class="item-date mb-0">
                                                    <?= date('M j, Y g:i A', strtotime($report['report_date'])); ?>
                                                </h5>
                                                <div class="item-tech">
                                                    <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-person"/></svg>
                                                    <?= htmlspecialchars($report['technician_name'] ?? 'N/A'); ?>
                                                </div>
                                            </div>
                                            <?php 
                                                $condition_class = 'good';
                                                $condition_text = $report['seedling_condition'] ?? 'N/A';
                                                if (is_array($condition_text)) {
                                                    $condition_text = implode(', ', $condition_text);
                                                }
                                                $condition_lower = strtolower(str_replace([' ', '_', '-'], '', $condition_text));
                                                if (strpos($condition_lower, 'atrisk') !== false || strpos($condition_lower, 'at-risk') !== false) {
                                                    $condition_class = 'at_risk';
                                                } elseif (strpos($condition_lower, 'critical') !== false) {
                                                    $condition_class = 'critical';
                                                }
                                            ?>
                                            <span class="condition-badge condition-<?= $condition_class; ?>">
                                                <?= ucwords(str_replace('_', ' ', $condition_text)); ?>
                                            </span>
                                        </div>
                                        <div class="detail-grid">
                                            <div class="detail-item">
                                                <div class="detail-label">Surviving</div>
                                                <div class="detail-value success">
                                                    <?= htmlspecialchars($report['surviving_seedlings'] ?? '0'); ?>
                                                </div>
                                            </div>
                                            <div class="detail-item">
                                                <div class="detail-label">Survival Rate</div>
                                                <div class="detail-value success">
                                                    <?= htmlspecialchars($report['survival_rate'] ?? '0'); ?>%
                                                </div>
                                            </div>
                                            <div class="detail-item">
                                                <div class="detail-label">Varieties</div>
                                                <div class="detail-value">
                                                    <?= htmlspecialchars($report['seedlings'] ?? 'N/A'); ?>
                                                </div>
                                            </div>
                                            <div class="detail-item">
                                                <div class="detail-label">Task</div>
                                                <div class="detail-value primary">
                                                    <?= htmlspecialchars(substr($report['task_description'] ?? 'Monitoring', 0, 25)); ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div> -->
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="empty-state">
                                    <div class="empty-icon">
                                        <svg class="icon" aria-hidden="true" focusable="false"><use href="#i-file-earmark-plus"/></svg>
                                    </div>
                                    <h5 class="fw-semibold mb-2">No reports submitted yet</h5>
                                    <p class="mb-0">Monitoring reports from technicians will appear here.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <script>
        function toggleSidebar(force) {
            const sidebar = document.getElementById('sidebarMenu');
            if (!sidebar) return;

            const isOpen = typeof force === 'boolean'
                ? force
                : !sidebar.classList.contains('show');

            sidebar.classList.toggle('show', isOpen);
            document.getElementById('sidebarBackdrop').classList.toggle('show', isOpen);
            document.getElementById('mobileMenuToggle').setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            document.body.classList.toggle('sidebar-open', isOpen);
        }

        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') toggleSidebar(false);
        });

        document.querySelectorAll('#sidebarMenu .nav-link').forEach(function(link) {
            link.addEventListener('click', function() {
                if (window.innerWidth < 992) toggleSidebar(false);
            });
        });

        window.addEventListener('resize', function() {
            if (window.innerWidth >= 992) toggleSidebar(false);
        });
    </script>
</body>
</html>
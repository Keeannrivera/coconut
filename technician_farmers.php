<?php
session_start();
require_once '../database/db_connect.php';
require_once 'nav_badges.php';

// Technicians only. The technician id ALWAYS comes from the login session.
if (!isset($_SESSION['technician_id'])) {
    header("Location: ../login.php");
    exit();
}

$current_tech_id = (int)$_SESSION['technician_id'];
$pendingScheduleCount = getPendingScheduleCount($pdo, $current_tech_id);

if (empty($_SESSION['ben_csrf'])) {
    $_SESSION['ben_csrf'] = bin2hex(random_bytes(16));
}

$search = trim($_GET['search'] ?? ($_POST['return_search'] ?? ''));
$self   = 'technician_farmers.php' . ($search !== '' ? '?search=' . urlencode($search) : '');

function benValidDate(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

function techPfpUrl(?string $raw): string {
    $p = trim((string)$raw);
    if ($p === '') return '';
    $p = ltrim(preg_replace('#^(\.\./)+#', '', str_replace('\\', '/', $p)), '/');
    if (!file_exists(dirname(__DIR__) . '/' . $p)) return '';
    return '../' . $p;
}

$coverage = [];         
try {
    $covStmt = $pdo->prepare("SELECT province, municipality FROM technician_municipalities WHERE technician_id = ? ORDER BY province, municipality");
    $covStmt->execute([$current_tech_id]);
    foreach ($covStmt->fetchAll() as $c) {
        $coverage[$c['province']][] = $c['municipality'];
    }
} catch (PDOException $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ben_save'])) {
    $fail = function (string $msg) use ($self) {
        $_SESSION['error_message'] = $msg;
        $old = $_POST; unset($old['csrf'], $old['password']);
        $_SESSION['ben_old'] = $old;
        header("Location: $self"); exit;
    };

    if (!hash_equals($_SESSION['ben_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $fail('Your session expired. Please try again.');
    }

    $id             = (int)($_POST['ben_id'] ?? 0);
    $first_name     = mb_substr(trim($_POST['first_name'] ?? ''), 0, 100);
    $middle_name    = mb_substr(trim($_POST['middle_name'] ?? ''), 0, 100);
    $last_name      = mb_substr(trim($_POST['last_name'] ?? ''), 0, 100);
    $suffix         = mb_substr(trim($_POST['suffix'] ?? ''), 0, 20);
    $sex            = trim($_POST['sex'] ?? '');
    $birthdate      = trim($_POST['birthdate'] ?? '');
    $place_of_birth = mb_substr(trim($_POST['place_of_birth'] ?? ''), 0, 150);
    $civil_status   = trim($_POST['civil_status'] ?? '');
    $contact_number = trim($_POST['contact_number'] ?? '');
    $house_no       = mb_substr(trim($_POST['house_no'] ?? ''), 0, 50);
    $region         = mb_substr(trim($_POST['region'] ?? ''), 0, 100);
    $province       = mb_substr(trim($_POST['province'] ?? ''), 0, 100);
    $municipality   = mb_substr(trim($_POST['municipality'] ?? ''), 0, 100);
    $barangay       = mb_substr(trim($_POST['barangay'] ?? ''), 0, 100);
    $pwd            = trim($_POST['pwd'] ?? '');
    $indigenous     = trim($_POST['indigenous'] ?? '');
    $username       = trim($_POST['username'] ?? '');
    $new_password   = (string)($_POST['password'] ?? '');

    if ($first_name === '' || $last_name === '' || $barangay === '' || $municipality === '' || $province === '') {
        $fail('Please fill in first name, last name, province, municipality and barangay.');
    }
    if ($sex !== '' && !in_array($sex, ['M', 'F'], true)) $fail('Please select a valid sex.');
    if ($civil_status !== '' && !in_array($civil_status, ['Single', 'Married', 'Widowed', 'Separated'], true)) $fail('Please select a valid civil status.');
    if (($pwd !== '' && !in_array($pwd, ['Yes', 'No'], true)) || ($indigenous !== '' && !in_array($indigenous, ['Yes', 'No'], true))) $fail('Invalid PWD / Indigenous value.');
    if ($birthdate !== '' && !benValidDate($birthdate)) $fail('Please enter a valid date.');
    if ($contact_number !== '' && !preg_match('/^09\d{9}$/', $contact_number)) $fail('Please enter a valid mobile number (09xxxxxxxxx).');

    if ($username !== '' && (mb_strlen($username) < 4 || mb_strlen($username) > 100)) $fail('Username must be between 4 and 100 characters.');
    if ($new_password !== '' && strlen($new_password) < 8) $fail('Password must be at least 8 characters.');

    if (!$coverage) $fail('You have no assigned municipality yet. Please contact the administrator.');

    $hasAccount = false;
    try {
        if ($id > 0) {
            // EDIT: the record must already belong to this technician
            $own = $pdo->prepare("SELECT farmer_id, province, municipality FROM farmers WHERE farmer_id = ? AND technician_id = ?");
            $own->execute([$id, $current_tech_id]);
            $existing = $own->fetch();
            if (!$existing) $fail('You can only edit your own beneficiaries.');
            $accStmt = $pdo->prepare("SELECT id FROM farmer_accounts WHERE farmer_id = ?");
            $accStmt->execute([$id]);
            $hasAccount = (bool)$accStmt->fetch();
            if ($hasAccount && $username === '') $fail('Username cannot be empty for a beneficiary that already has an account.');
            if (!$hasAccount && (($username === '') !== ($new_password === ''))) {
                $fail('To create a login account, enter both a username and a password (or leave both blank).');
            }
            $unchanged = ($existing['province'] === $province && $existing['municipality'] === $municipality);
            if (!$unchanged && !in_array($municipality, $coverage[$province] ?? [], true)) {
                $fail('That province / municipality is not in your assigned area.');
            }
        } else {
            if (!in_array($municipality, $coverage[$province] ?? [], true)) {
                $fail('That province / municipality is not in your assigned area.');
            }
            if ($username === '' || $new_password === '') $fail('Please enter a username and a password (min. 8 characters) for the beneficiary login account.');
            $dup = $pdo->prepare("SELECT farmer_id FROM farmers WHERE first_name = ? AND last_name = ? AND (birthdate <=> ?) LIMIT 1");
            $dup->execute([$first_name, $last_name, $birthdate !== '' ? $birthdate : null]);
            if ($dup->fetch()) $fail('A beneficiary with the same name and birthdate already exists.');
        }

        $vals = [
            $last_name, $first_name, $middle_name !== '' ? $middle_name : null, $suffix !== '' ? $suffix : null,
            $sex !== '' ? $sex : null, $birthdate !== '' ? $birthdate : null, $place_of_birth !== '' ? $place_of_birth : null,
            $civil_status !== '' ? $civil_status : null, $contact_number !== '' ? $contact_number : null,
            $house_no !== '' ? $house_no : null, $region !== '' ? $region : null, $province, $municipality, $barangay,
            $pwd !== '' ? $pwd : null, $indigenous !== '' ? $indigenous : null,
        ];

        if ($username !== '') {
            $uq = $pdo->prepare("SELECT farmer_id FROM farmer_accounts WHERE username = ? AND farmer_id != ?");
            $uq->execute([$username, $id]);
            if ($uq->fetch()) $fail('The username "' . $username . '" is already taken. Please choose another one.');
        }
        $pdo->beginTransaction();
        if ($id > 0) {
            $pdo->prepare("UPDATE farmers SET last_name=?, first_name=?, middle_name=?, suffix=?, sex=?, birthdate=?, place_of_birth=?,
                    civil_status=?, contact_number=?, house_no=?, region=?, province=?, municipality=?, barangay=?,
                    pwd=?, indigenous=?
                    WHERE farmer_id=? AND technician_id=?")
                ->execute(array_merge($vals, [$id, $current_tech_id]));
            $farmerId = $id;
            $msg = 'Beneficiary updated successfully!';
        } else {
            $pdo->prepare("INSERT INTO farmers (last_name, first_name, middle_name, suffix, sex, birthdate, place_of_birth,
                    civil_status, contact_number, house_no, region, province, municipality, barangay,
                    pwd, indigenous, longitude, latitude, technician_id)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'','',?)")
                ->execute(array_merge($vals, [$current_tech_id]));
            $farmerId = (int)$pdo->lastInsertId();
            $msg = 'Beneficiary added to your list!';
        }

        if ($username !== '') {
            if ($hasAccount) {
                if ($new_password !== '') {
                    $pdo->prepare("UPDATE farmer_accounts SET username=?, password=?, plain_password=? WHERE farmer_id=?")
                        ->execute([$username, password_hash($new_password, PASSWORD_DEFAULT), $new_password, $farmerId]);
                } else {
                    $pdo->prepare("UPDATE farmer_accounts SET username=? WHERE farmer_id=?")->execute([$username, $farmerId]);
                }
            } else {
                $pdo->prepare("INSERT INTO farmer_accounts (farmer_id, username, password, plain_password) VALUES (?, ?, ?, ?)")
                    ->execute([$farmerId, $username, password_hash($new_password, PASSWORD_DEFAULT), $new_password]);
                $msg .= ' Login account created.';
            }
        }
        $pdo->commit();
        $_SESSION['success_message'] = $msg;
        unset($_SESSION['ben_old']);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $fail('Could not save the beneficiary. Please check the details and try again.');
    }
    header("Location: $self"); exit;
}

/* ---------------- DELETE (own beneficiaries only) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ben_delete'])) {
    $delId = (int)($_POST['ben_id'] ?? 0);

    if (!hash_equals($_SESSION['ben_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['error_message'] = 'Your session expired. Please try again.';
    } elseif ($delId <= 0) {
        $_SESSION['error_message'] = 'Invalid beneficiary.';
    } else {
        try {
            $own = $pdo->prepare("SELECT first_name, last_name FROM farmers WHERE farmer_id = ? AND technician_id = ?");
            $own->execute([$delId, $current_tech_id]);
            $row = $own->fetch();

            if (!$row) {
                $_SESSION['error_message'] = 'You can only delete your own beneficiaries.';
            } else {
                // monitoring_records has a restricting foreign key to farmers: deleting would fail, so explain why.
                $mon = $pdo->prepare("SELECT COUNT(*) FROM monitoring_records WHERE farmer_id = ?");
                $mon->execute([$delId]);
                $monCount = (int)$mon->fetchColumn();

                if ($monCount > 0) {
                    $_SESSION['error_message'] = 'Cannot delete ' . trim($row['first_name'] . ' ' . $row['last_name'])
                        . ' because there ' . ($monCount === 1 ? 'is 1 monitoring record' : 'are ' . $monCount . ' monitoring records')
                        . ' for this beneficiary.';
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare("DELETE FROM farmer_accounts WHERE farmer_id = ?")->execute([$delId]);
                    $del = $pdo->prepare("DELETE FROM farmers WHERE farmer_id = ? AND technician_id = ?");
                    $del->execute([$delId, $current_tech_id]);
                    $pdo->commit();
                    $_SESSION['success_message'] = trim($row['first_name'] . ' ' . $row['last_name']) . ' was deleted successfully.';
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error_message'] = 'Could not delete this beneficiary because other records still reference it.';
        }
    }
    header("Location: $self"); exit;
}

$success_message = $_SESSION['success_message'] ?? '';
$error_message   = $_SESSION['error_message'] ?? '';
$ben_old         = $_SESSION['ben_old'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message'], $_SESSION['ben_old']);

/* ---------------- LIST (read live from the database on every load) ---------------- */
$full_name = 'Technician';
$farmers   = [];
$total_assigned = 0;
$db_error  = '';

try {
    $nameStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
    $nameStmt->execute([$current_tech_id]);
    $full_name = $nameStmt->fetchColumn() ?: 'Technician';

    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM farmers WHERE technician_id = ?");
    $cntStmt->execute([$current_tech_id]);
    $total_assigned = (int)$cntStmt->fetchColumn();

    $where  = ["f.technician_id = ?"];
    $params = [$current_tech_id];
    if ($search !== '') {
        $where[] = "(f.first_name LIKE ? OR f.middle_name LIKE ? OR f.last_name LIKE ? OR f.contact_number LIKE ? OR f.barangay LIKE ? OR f.municipality LIKE ? OR f.ncfrs_reg_no LIKE ? OR CONCAT(f.first_name, ' ', f.last_name) LIKE ?)";
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
    }

    $stmt = $pdo->prepare("SELECT f.*,
            (SELECT MIN(fal.date_distributed) FROM farmer_allocations fal WHERE fal.farmer_id = f.farmer_id) AS date_received,
            (SELECT fac.username FROM farmer_accounts fac WHERE fac.farmer_id = f.farmer_id ORDER BY fac.id LIMIT 1) AS account_username,
            (SELECT COUNT(*) FROM farmer_allocations fa2 WHERE fa2.farmer_id = f.farmer_id) AS allocation_count,
            (SELECT COUNT(*) FROM monitoring_schedules ms WHERE ms.farmer_id = f.farmer_id) AS schedule_count,
            (SELECT COUNT(*) FROM monitoring_records mr WHERE mr.farmer_id = f.farmer_id) AS monitoring_count
        FROM farmers f
        WHERE " . implode(' AND ', $where) . "
        ORDER BY f.last_name ASC, f.first_name ASC, f.middle_name ASC");
    $stmt->execute($params);
    $farmers = $stmt->fetchAll();
} catch (PDOException $e) {
    $db_error = 'Unable to load beneficiaries right now. Please try again.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Beneficiaries | PCA</title>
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

    <style>
        .ben-toolbar { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; padding:1rem; border-bottom:1px solid #dee2e6; }
        .ben-toolbar .form-control { flex:1 1 240px; max-width:420px; }
        .ben-toolbar .spacer { flex:1 1 auto; }
        .ben-avatar { width:38px; height:38px; border-radius:50%; object-fit:cover; background:#d8f3dc; color:#1b4332; display:inline-flex; align-items:center; justify-content:center; font-weight:700; flex-shrink:0; }
        .ben-name { display:flex; align-items:center; gap:.6rem; }
        .ben-actions { display:flex; gap:.4rem; flex-wrap:wrap; }
        .detail-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:.75rem 1.25rem; }
        .detail-grid .lbl { font-size:.75rem; text-transform:uppercase; color:#6c757d; margin:0; }
        .detail-grid .val { margin:0; font-weight:500; word-break:break-word; }
        .detail-pic { width:96px; height:96px; border-radius:50%; object-fit:cover; display:block; margin:0 auto 1rem; }
        .ben-form-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:.85rem 1rem; }
        .ben-form-grid .full { grid-column:1 / -1; }
        .ben-form-grid label { display:block; font-weight:500; font-size:.9rem; margin-bottom:4px; }
        .ben-section { grid-column:1 / -1; margin:.4rem 0 -.2rem; padding-top:.6rem; border-top:1px solid #dee2e6; font-weight:700; color:#1b4332; }
        .ben-section:first-child { border-top:0; padding-top:0; margin-top:0; }
        .req { color:#dc3545; }
        .flash { margin-bottom:1rem; padding:.75rem 1rem; border-radius:.5rem; border:1px solid transparent; }
        .flash.ok  { background:#d1e7dd; color:#0a3622; border-color:#a3cfbb; }
        .flash.err { background:#f8d7da; color:#58151c; border-color:#f1aeb5; }
        .d-none { display:none !important; }
        .modal-body.scroll { max-height:70vh; overflow-y:auto; }
        .hint { font-size:.78rem; color:#6c757d; }
        .count-pill { display:inline-flex; align-items:center; gap:.4rem; padding:.3rem .75rem; border-radius:50rem; background:#d8f3dc; color:#1b4332; font-size:.85rem; font-weight:600; }
        .count-pill i { font-size:.95rem; }
        .count-pill .num { font-weight:800; }
        tr.js-row { cursor:pointer; }
        tr.js-row:focus-visible { outline:2px solid #198754; outline-offset:-2px; }
        .detail-section { grid-column:1 / -1; margin:.6rem 0 -.1rem; padding-top:.6rem; border-top:1px solid #dee2e6; font-weight:700; color:#1b4332; font-size:.9rem; }
        .detail-section:first-child { border-top:0; margin-top:0; padding-top:0; }
        .detail-head { text-align:center; margin-bottom:1rem; }
        .detail-head .nm { font-size:1.15rem; font-weight:700; margin:0; }
        .detail-head .sub { color:#6c757d; font-size:.85rem; margin:0; }
        .modal-footer.icon-actions { justify-content:space-between; }
        .icon-actions .acts { display:flex; gap:.5rem; }
        .toast-notification-container { position:fixed; top:24px; right:24px; z-index:2000; display:flex; flex-direction:column; gap:14px; max-width:440px; }
        .toast-notification { border-radius:14px; padding:20px 24px; box-shadow:0 14px 38px rgba(0,0,0,.2); display:flex; align-items:flex-start; gap:14px; position:relative; overflow:hidden; background:#fff; animation:toastSlideIn .35s ease forwards; }
        .toast-notification::before { content:''; position:absolute; top:0; left:0; height:4px; width:100%; background:linear-gradient(90deg,#2d6a4f,#40916c); }
        .toast-notification.toast-success { color:#155724; border-left:6px solid #2d6a4f; }
        .toast-notification.toast-error { color:#721c24; border-left:6px solid #dc3545; }
        .toast-notification i.toast-icon { font-size:1.7rem; margin-top:2px; }
        .toast-notification.toast-success i.toast-icon { color:#2d6a4f; }
        .toast-notification.toast-error i.toast-icon { color:#dc3545; }
        .toast-notification .toast-body { flex:1; font-size:1rem; line-height:1.5; }
        .toast-notification .toast-title { font-weight:700; margin-bottom:2px; display:block; font-size:1.1rem; }
        .toast-notification .toast-close { background:none; border:none; font-size:1.3rem; color:inherit; opacity:.6; cursor:pointer; line-height:1; }
        .toast-notification .toast-close:hover { opacity:1; }
        @keyframes toastSlideIn { from { opacity:0; transform:translateX(40px); } to { opacity:1; transform:translateX(0); } }
        .toast-notification.toast-hide { animation:toastSlideOut .3s ease forwards; }
        @keyframes toastSlideOut { from { opacity:1; transform:translateX(0); } to { opacity:0; transform:translateX(40px); } }
        @media (max-width:768px) { .toast-notification-container { left:12px; right:12px; max-width:none; } }

        .delete-confirm-icon { width:72px; height:72px; margin:4px auto 18px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:#fff3cd; color:#dc3545; font-size:2rem; }
        .delete-confirm-name { color:#dc3545; font-weight:700; }
        .modal-dialog.dialog-sm { max-width:400px; margin:12vh auto 0; }
        .modal-content.borderless { border:0; box-shadow:0 1rem 3rem rgba(0,0,0,.25); }
        .delete-body { text-align:center; padding:1.5rem; }
        .delete-body h5 { margin-bottom:.5rem; }
        .delete-body p { margin:0 0 1.25rem; color:#6c757d; }
        .delete-note { background:#fff3cd; color:#664d03; border-radius:.5rem; padding:.6rem .8rem; font-size:.85rem; text-align:left; margin-bottom:1.25rem !important; }
        .delete-note.block { background:#f8d7da; color:#58151c; }
        .delete-actions { display:flex; justify-content:center; gap:.6rem; }
        .btn-danger { color:#fff; background-color:#dc3545; border-color:#dc3545; }
        .btn-danger:hover { color:#fff; background-color:#bb2d3b; border-color:#b02a37; }
        .btn-danger:disabled { opacity:.55; cursor:not-allowed; }
        .btn-light { color:#212529; background-color:#f8f9fa; border-color:#dee2e6; }
        .btn-light:hover { background-color:#e9ecef; }
        .act-btn { display:inline-flex; align-items:center; gap:.45rem; padding:.5rem .9rem; border-radius:.5rem; border:1px solid #198754; background:#fff; color:#198754; font-size:.9rem; font-weight:600; cursor:pointer; text-decoration:none; line-height:1.2; transition:background .15s,color .15s; }
        .act-btn:hover { background:#198754; color:#fff; }
        .act-btn.solid { background:#198754; color:#fff; }
        .act-btn.solid:hover { background:#157347; }
        .act-btn.danger { border-color:#dc3545; color:#dc3545; }
        .act-btn.danger:hover { background:#dc3545; color:#fff; }
        .act-btn.plain { border-color:#ced4da; color:#495057; }
        .act-btn.plain:hover { background:#e9ecef; color:#212529; }
        .icon-actions .acts { flex-wrap:wrap; }
        .icon-btn { display:inline-flex; align-items:center; justify-content:center; width:42px; height:42px; border-radius:50%; border:1px solid #198754; background:#fff; color:#198754; font-size:1.1rem; cursor:pointer; text-decoration:none; transition:background .15s,color .15s; }
        .icon-btn:hover { background:#198754; color:#fff; }
        .icon-btn.solid { background:#198754; color:#fff; }
        .icon-btn.solid:hover { background:#157347; }
    </style>
</head>
<body>
<div class="toast-notification-container" id="toastContainer"></div>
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
            <li><a href="technician_dashboard.php">Dashboard</a></li>
            <li><a href="technician_farmers.php" class="active">Beneficiary List</a></li>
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
            <h1>My Beneficiaries</h1>
            <div class="portal-actions">
                <span class="count-pill" title="Total beneficiaries you handle"><i class="bi bi-people-fill"></i><span class="num"><?= (int)$total_assigned ?></span> beneficiaries</span>
                <span class="page-badge">Technician Portal</span>
            </div>
        </div>

        <div class="card section-card">
            <form method="get" class="ben-toolbar">
                <input type="text" name="search" class="form-control" placeholder="Search name, contact, NCFRS no. or location..." value="<?= htmlspecialchars($search) ?>">
                <button type="submit" class="btn btn-success"><i class="bi bi-search icon-sm"></i> Search</button>
                <?php if ($search !== ''): ?>
                    <a href="technician_farmers.php" class="btn btn-outline-secondary">Clear</a>
                    <span class="text-muted small"><?= count($farmers) ?> result(s)</span>
                <?php endif; ?>
                <span class="spacer"></span>
                <button type="button" class="btn btn-success" id="addBenBtn"<?= $coverage ? '' : ' disabled title="No assigned municipality yet"' ?>><i class="bi bi-plus-lg icon-sm"></i> Add Beneficiary</button>
            </form>

            <?php if ($db_error): ?>
                <div class="card-body"><p class="text-danger"><?= htmlspecialchars($db_error) ?></p></div>
            <?php elseif (!$farmers): ?>
                <div class="empty-state">
                    <p class="empty-text text-muted">
                        <?php if (!$coverage): ?>You have no assigned municipality yet. Please contact the administrator.<br><?php endif; ?>
                        <?= $search !== '' ? 'No beneficiaries match your search.' : 'No beneficiaries yet. Click “Add Beneficiary” to add your first one.' ?>
                    </p>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Beneficiary</th>
                            <th>Contact</th>
                            <th>Address</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($farmers as $i => $f):
                        $middle  = trim($f['middle_name'] ?? '');
                        $suffix  = trim($f['suffix'] ?? '');
                        $nameFull = trim(($f['first_name'] ?? '') . ' ' . ($middle !== '' ? mb_substr($middle, 0, 1) . '. ' : '') . ($f['last_name'] ?? '') . ($suffix !== '' ? ' ' . $suffix : ''));
                        $addr = implode(', ', array_filter([trim($f['house_no'] ?? ''), trim($f['barangay'] ?? ''), trim($f['municipality'] ?? ''), trim($f['province'] ?? '')]));
                        $sexLabel = ($f['sex'] ?? '') === 'M' ? 'Male' : (($f['sex'] ?? '') === 'F' ? 'Female' : '—');
                        $pfp = techPfpUrl($f['profile_picture'] ?? '');
                        $initial = mb_strtoupper(mb_substr($f['first_name'] ?? '?', 0, 1));
                        $fmtDate = fn($d) => !empty($d) ? date('M d, Y', strtotime($d)) : '—';
                        $hasVal = fn($v) => $v !== null && $v !== '';
                        $hect = $hasVal($f['hectares'] ?? null) ? rtrim(rtrim(number_format((float)$f['hectares'], 2, '.', ''), '0'), '.') : '';
                        $detail = [
                            'Personal Information' => [
                                'Sex'            => $sexLabel,
                                'Birthdate'      => $fmtDate($f['birthdate'] ?? null),
                                'Place of Birth' => $f['place_of_birth'] ?? '',
                                'Civil Status'   => $f['civil_status'] ?? '',
                                'Contact Number' => $f['contact_number'] ?? '',
                                'PWD'            => $f['pwd'] ?? '',
                                'Indigenous'     => $f['indigenous'] ?? '',
                            ],
                            'Address' => [
                                'House No.'      => $f['house_no'] ?? '',
                                'Barangay'       => $f['barangay'] ?? '',
                                'Municipality'   => $f['municipality'] ?? '',
                                'Province'       => $f['province'] ?? '',
                                'Region'         => $f['region'] ?? '',
                            ],
                            'Coconut Farm Details' => [
                                'NCFRS Reg. No.' => $f['ncfrs_reg_no'] ?? '',
                                'No. of Trees'   => $hasVal($f['num_trees'] ?? null) ? (int)$f['num_trees'] : '',
                                'Hectares'       => $hect,
                                'Longitude'      => $f['longitude'] ?? '',
                                'Latitude'       => $f['latitude'] ?? '',
                            ],
                            'Account' => [
                                'Login Username' => $f['account_username'] ?? 'No account yet',
                                'Date Received'  => $fmtDate($f['date_received'] ?? null),
                            ],
                        ];
                        $editData = [];
                        foreach (['farmer_id','first_name','middle_name','last_name','suffix','sex','birthdate','place_of_birth','civil_status','contact_number','house_no','region','province','municipality','barangay','pwd','indigenous'] as $k) {
                            $editData[$k] = $f[$k] ?? '';
                        }
                        $editData['username'] = $f['account_username'] ?? '';
                        $rowData = [
                            'name'     => $nameFull,
                            'subtitle' => $addr,
                            'pic'      => $pfp,
                            'detail'   => $detail,
                            'edit'     => $editData,
                            'allocate' => 'allocate_resources.php?farmer_id=' . (int)$f['farmer_id'],
                            'delete'   => [
                                'id'    => (int)$f['farmer_id'],
                                'alloc' => (int)($f['allocation_count'] ?? 0),
                                'sched' => (int)($f['schedule_count'] ?? 0),
                                'mon'   => (int)($f['monitoring_count'] ?? 0),
                            ],
                        ];
                    ?>
                        <tr class="js-row" tabindex="0" role="button" aria-label="View details of <?= htmlspecialchars($nameFull) ?>"
                            data-row="<?= htmlspecialchars(json_encode($rowData, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>">
                            <td><?= $i + 1 ?></td>
                            <td>
                                <div class="ben-name">
                                    <?php if ($pfp): ?>
                                        <img src="<?= htmlspecialchars($pfp) ?>" alt="" class="ben-avatar">
                                    <?php else: ?>
                                        <span class="ben-avatar"><?= htmlspecialchars($initial) ?></span>
                                    <?php endif; ?>
                                    <span class="fw-semibold"><?= htmlspecialchars($nameFull) ?></span>
                                </div>
                            </td>
                            <td><?= htmlspecialchars(($f['contact_number'] ?? '') !== '' ? $f['contact_number'] : 'N/A') ?></td>
                            <td><?= htmlspecialchars($addr !== '' ? $addr : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </main>
    </div>
</div>

<div class="modal" id="benModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="benModalTitle">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header modal-header-success">
                <h5 class="modal-title" id="benModalTitle">Beneficiary Details</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <div class="modal-body scroll">
                <img id="benPic" class="detail-pic" alt="" style="display:none">
                <div class="detail-head"><p class="nm" id="benName"></p><p class="sub" id="benSub"></p></div>
                <div class="detail-grid" id="benGrid"></div>
            </div>
            <div class="modal-footer icon-actions">
                <div class="acts">
                    <button type="button" class="act-btn" id="benEditBtn" aria-label="Edit beneficiary"><i class="bi bi-pencil-square"></i> Edit</button>
                    <a href="#" class="act-btn solid" id="benAllocBtn" aria-label="Allocate seedlings"><i class="bi bi-box-seam"></i> Allocate</a>
                    <button type="button" class="act-btn danger" id="benDeleteBtn" aria-label="Delete beneficiary"><i class="bi bi-trash3"></i> Delete</button>
                </div>
                <button type="button" class="act-btn plain" data-close aria-label="Close"><i class="bi bi-x-lg"></i> Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal" id="deleteModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="deleteTitle">
    <div class="modal-dialog dialog-sm">
        <div class="modal-content borderless">
            <form method="post" action="technician_farmers.php" id="deleteForm">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ben_csrf']) ?>">
                <input type="hidden" name="ben_delete" value="1">
                <input type="hidden" name="ben_id" id="d_id" value="">
                <input type="hidden" name="return_search" value="<?= htmlspecialchars($search) ?>">
                <div class="delete-body">
                    <div class="delete-confirm-icon"><i class="bi bi-trash3"></i></div>
                    <h5 id="deleteTitle">Delete beneficiary?</h5>
                    <p>Are you sure you want to delete <span class="delete-confirm-name" id="d_name"></span>? Their login account will be removed too. This action cannot be undone.</p>
                    <p class="delete-note d-none" id="d_note"></p>
                    <div class="delete-actions">
                        <button type="button" class="btn btn-light" data-close-delete>Cancel</button>
                        <button type="submit" class="btn btn-danger" id="d_submit"><i class="bi bi-trash3"></i> Delete</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add / Edit beneficiary -->
<div class="modal" id="formModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="formModalTitle">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post" action="technician_farmers.php" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ben_csrf']) ?>">
            <input type="hidden" name="ben_save" value="1">
            <input type="hidden" name="ben_id" id="f_id" value="">
            <input type="hidden" name="return_search" value="<?= htmlspecialchars($search) ?>">
            <div class="modal-header modal-header-success">
                <h5 class="modal-title" id="formModalTitle">Add Beneficiary</h5>
                <button type="button" class="modal-close" data-close-form aria-label="Close">&times;</button>
            </div>
            <div class="modal-body scroll">
                <p class="hint" style="margin-top:0">This beneficiary will be added to <strong>your</strong> list. Fields marked <span class="req">*</span> are required. Address choices are limited to your assigned area.</p>
                <div class="ben-form-grid">
                    <div class="ben-section">Personal Information</div>
                    <div><label>First Name <span class="req">*</span></label><input type="text" class="form-control" name="first_name" id="f_first_name" maxlength="100" required></div>
                    <div><label>Middle Name</label><input type="text" class="form-control" name="middle_name" id="f_middle_name" maxlength="100"></div>
                    <div><label>Last Name <span class="req">*</span></label><input type="text" class="form-control" name="last_name" id="f_last_name" maxlength="100" required></div>
                    <div><label>Suffix</label><input type="text" class="form-control" name="suffix" id="f_suffix" maxlength="20" placeholder="Jr., Sr., III"></div>
                    <div><label>Sex</label>
                        <select class="form-control" name="sex" id="f_sex"><option value="">Select</option><option value="M">Male</option><option value="F">Female</option></select></div>
                    <div><label>Birthdate</label><input type="date" class="form-control" name="birthdate" id="f_birthdate" max="<?= date('Y-m-d') ?>"></div>
                    <div><label>Place of Birth</label><input type="text" class="form-control" name="place_of_birth" id="f_place_of_birth" maxlength="150"></div>
                    <div><label>Civil Status</label>
                        <select class="form-control" name="civil_status" id="f_civil_status"><option value="">Select</option><option>Single</option><option>Married</option><option>Widowed</option><option>Separated</option></select></div>
                    <div><label>Contact Number</label><input type="text" class="form-control" name="contact_number" id="f_contact_number" maxlength="11" placeholder="09xxxxxxxxx" inputmode="numeric"></div>
                    <div><label>PWD</label>
                        <select class="form-control" name="pwd" id="f_pwd"><option value="">Select</option><option>Yes</option><option>No</option></select></div>
                    <div><label>Indigenous</label>
                        <select class="form-control" name="indigenous" id="f_indigenous"><option value="">Select</option><option>Yes</option><option>No</option></select></div>

                    <div class="ben-section">Address</div>
                    <div><label>House / Lot No.</label><input type="text" class="form-control" name="house_no" id="f_house_no" maxlength="50"></div>
                    <div><label>Region</label><input type="text" class="form-control" name="region" id="b_region" value="Western Visayas (Region VI)" readonly></div>
                    <div><label>Province <span class="req">*</span></label><select class="form-control" name="province" id="b_province" required><option value="">Select province</option></select></div>
                    <div><label>Municipality <span class="req">*</span></label><select class="form-control" name="municipality" id="b_municipality" required disabled><option value="">Select province first</option></select></div>
                    <div><label>Barangay <span class="req">*</span></label><select class="form-control" name="barangay" id="b_barangay" required disabled><option value="">Select municipality first</option></select></div>
                    <div class="full d-none" id="addrWarn"><span class="hint" style="color:#664d03">Could not load the address list (no internet?). Existing values are kept; try again when online.</span></div>

                    <div class="ben-section">Login Account</div>
                    <div><label>Username <span class="req" id="f_user_req">*</span></label><input type="text" class="form-control" name="username" id="f_username" minlength="4" maxlength="100" placeholder="e.g. juan@gmail.com" autocomplete="off"></div>
                    <div><label>Password <span class="req" id="f_pass_req">*</span></label><input type="password" class="form-control" name="password" id="f_password" minlength="8" autocomplete="new-password" placeholder="Minimum 8 characters"></div>
                    <div class="full"><span class="hint" id="f_account_hint">The beneficiary uses this username and password to log in.</span></div>

                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-form>Cancel</button>
                <button type="submit" class="btn btn-success" id="f_submit">Save Beneficiary</button>
            </div>
        </form>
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

/* ---------- Details modal (click a row) ---------- */
const benModal = document.getElementById('benModal');
const benGrid  = document.getElementById('benGrid');
const benPic   = document.getElementById('benPic');
let currentRow = null;
const deleteModal = document.getElementById('deleteModal');
function closeDelete() { deleteModal.classList.remove('open'); document.body.classList.remove('modal-open'); }
deleteModal.querySelectorAll('[data-close-delete]').forEach((b) => b.addEventListener('click', closeDelete));
deleteModal.addEventListener('click', (e) => { if (e.target === deleteModal) closeDelete(); });
document.getElementById('deleteForm').addEventListener('submit', () => {
    const b = document.getElementById('d_submit'); b.disabled = true; b.textContent = 'Deleting...';
});

/* ---------- Toast notifications (same look as the admin page) ---------- */
function showToast(type, message, autoHideMs) {
    const container = document.getElementById('toastContainer');
    if (!container) return;
    const toast = document.createElement('div');
    toast.className = 'toast-notification ' + (type === 'success' ? 'toast-success' : 'toast-error');
    const icon = document.createElement('i');
    icon.className = 'bi ' + (type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill') + ' toast-icon';
    const body = document.createElement('div'); body.className = 'toast-body';
    const title = document.createElement('span'); title.className = 'toast-title'; title.textContent = type === 'success' ? 'Success' : 'Error';
    body.append(title, document.createTextNode(message));
    const close = document.createElement('button'); close.type = 'button'; close.className = 'toast-close'; close.setAttribute('aria-label', 'Close'); close.innerHTML = '&times;';
    toast.append(icon, body, close);
    container.appendChild(toast);
    const removeToast = () => { toast.classList.add('toast-hide'); setTimeout(() => toast.remove(), 300); };
    close.addEventListener('click', removeToast);
    if (autoHideMs !== 0) setTimeout(removeToast, autoHideMs || 6000);
}
<?php if ($success_message): ?>showToast('success', <?= json_encode($success_message, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);<?php endif; ?>
<?php if ($error_message): ?>showToast('error', <?= json_encode($error_message, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 8000);<?php endif; ?>
function closeBen() { benModal.classList.remove('open'); document.body.classList.remove('modal-open'); }

function openRow(tr) {
    let row = {};
    try { row = JSON.parse(tr.dataset.row || '{}'); } catch (e) { return; }
    currentRow = row;
    document.getElementById('benModalTitle').textContent = 'Beneficiary Details';
    document.getElementById('benName').textContent = row.name || '';
    document.getElementById('benSub').textContent  = row.subtitle || '';
    benGrid.innerHTML = '';
    Object.entries(row.detail || {}).forEach(([section, fields]) => {
        const h = document.createElement('div'); h.className = 'detail-section'; h.textContent = section;
        benGrid.appendChild(h);
        Object.entries(fields).forEach(([label, value]) => {
            const wrap = document.createElement('div');
            const l = document.createElement('p'); l.className = 'lbl'; l.textContent = label;
            const v = document.createElement('p'); v.className = 'val'; v.textContent = (value === '' || value === null || value === undefined) ? '—' : value;
            wrap.append(l, v);
            benGrid.appendChild(wrap);
        });
    });
    if (row.pic) { benPic.src = row.pic; benPic.style.display = 'block'; } else { benPic.style.display = 'none'; }
    document.getElementById('benAllocBtn').setAttribute('href', row.allocate || '#');
    benModal.classList.add('open');
    document.body.classList.add('modal-open');
    benModal.querySelector('.modal-body').scrollTop = 0;
}

document.querySelectorAll('tr.js-row').forEach((tr) => {
    tr.addEventListener('click', () => openRow(tr));
    tr.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openRow(tr); }
    });
});
document.getElementById('benEditBtn').addEventListener('click', () => {
    if (!currentRow) return;
    const data = currentRow.edit || {};
    closeBen();
    openBenForm(data);
});
document.getElementById('benDeleteBtn').addEventListener('click', () => {
    if (!currentRow) return;
    const d = currentRow.delete || {};
    document.getElementById('d_id').value = d.id || '';
    document.getElementById('d_name').textContent = currentRow.name || 'this beneficiary';
    const note = document.getElementById('d_note');
    const submit = document.getElementById('d_submit');
    note.classList.add('d-none'); note.classList.remove('block'); note.textContent = '';
    submit.disabled = false;
    if (d.mon > 0) {
        note.textContent = 'This beneficiary has ' + d.mon + ' monitoring record' + (d.mon === 1 ? '' : 's') + ' and cannot be deleted.';
        note.classList.add('block'); note.classList.remove('d-none');
        submit.disabled = true;
    } else if (d.alloc > 0 || d.sched > 0) {
        const parts = [];
        if (d.alloc > 0) parts.push(d.alloc + ' seedling allocation record' + (d.alloc === 1 ? '' : 's'));
        if (d.sched > 0) parts.push(d.sched + ' monitoring schedule' + (d.sched === 1 ? '' : 's'));
        note.textContent = 'Also removed with this beneficiary: ' + parts.join(' and ') + '.';
        note.classList.remove('d-none');
    }
    closeBen();
    deleteModal.classList.add('open');
    document.body.classList.add('modal-open');
});
benModal.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', closeBen));
benModal.addEventListener('click', (e) => { if (e.target === benModal) closeBen(); });

/* ---------- Add / Edit modal ---------- */
const formModal = document.getElementById('formModal');
function closeForm() { formModal.classList.remove('open'); document.body.classList.remove('modal-open'); }
formModal.querySelectorAll('[data-close-form]').forEach((b) => b.addEventListener('click', closeForm));

const FIELD_IDS = {
    farmer_id: 'f_id', first_name: 'f_first_name', middle_name: 'f_middle_name', last_name: 'f_last_name', suffix: 'f_suffix',
    sex: 'f_sex', birthdate: 'f_birthdate', place_of_birth: 'f_place_of_birth', civil_status: 'f_civil_status',
    contact_number: 'f_contact_number', pwd: 'f_pwd', indigenous: 'f_indigenous', house_no: 'f_house_no',
    username: 'f_username'
};

function openBenForm(data) {
    data = data || {};
    const editing = !!(data.farmer_id || data.ben_id);
    document.getElementById('formModalTitle').textContent = editing ? 'Edit Beneficiary' : 'Add Beneficiary';
    document.getElementById('f_submit').textContent = editing ? 'Save Changes' : 'Save Beneficiary';
    Object.entries(FIELD_IDS).forEach(([key, id]) => {
        const v = key === 'farmer_id' ? (data.farmer_id || data.ben_id) : data[key];
        document.getElementById(id).value = (v === null || v === undefined) ? '' : v;
    });
    document.getElementById('b_region').value = data.region || 'Western Visayas (Region VI)';
    document.getElementById('f_password').value = '';
    const hasAcc = editing && !!data.username;
    const user = document.getElementById('f_username'), pass = document.getElementById('f_password');
    user.required = !editing || hasAcc;          // add: required; edit with account: required; edit without: optional
    pass.required = !editing;                    // add: required; edit: blank keeps the current password
    document.getElementById('f_user_req').style.display = user.required ? '' : 'none';
    document.getElementById('f_pass_req').style.display = pass.required ? '' : 'none';
    document.getElementById('f_account_hint').textContent = !editing
        ? 'The beneficiary uses this username and password to log in.'
        : (hasAcc ? 'Leave the password blank to keep the current one.'
                  : 'No login account yet. Enter a username AND a password to create one, or leave both blank.');
    loadAddress(data);
    formModal.classList.add('open');
    document.body.classList.add('modal-open');
}

document.getElementById('addBenBtn').addEventListener('click', () => openBenForm({}));

/* ---------- Address dropdowns (same loader as the admin page) ---------- */
// Only the province(s) / municipality(ies) assigned to the logged-in technician (from technician_municipalities).
const TECH_COVERAGE = <?= json_encode($coverage, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const PSGC_BASE  = 'https://psgc.gitlab.io/api';
const psgcCache  = {};
let addrToken    = 0;

const $addr = {
    prov:  () => document.getElementById('b_province'),
    mun:   () => document.getElementById('b_municipality'),
    brgy:  () => document.getElementById('b_barangay'),
    warn:  () => document.getElementById('addrWarn')
};

function normName(s) {
    return String(s || '').toLowerCase()
        .replace(/\(.*?\)/g, ' ')
        .replace(/\u00f1/g, 'n')
        .replace(/\bsta\.?\s/g, 'santa ')
        .replace(/\bsto\.?\s/g, 'santo ')
        .replace(/\bcity of\b|\bmunicipality of\b|\bcity\b/g, ' ')
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

async function psgcFetch(path) {
    if (psgcCache[path]) return psgcCache[path];
    let lastErr;
    for (const url of [PSGC_BASE + path + '/', PSGC_BASE + path + '.json']) {
        try {
            const res = await fetch(url);
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const json = await res.json();
            psgcCache[path] = json;
            return json;
        } catch (e) { lastErr = e; }
    }
    throw lastErr;
}

const byName = (a, b) => a.name.localeCompare(b.name);

async function getProvinces() {
    const names = Object.keys(TECH_COVERAGE).sort((a, b) => a.localeCompare(b));
    let all = [];
    try { all = await psgcFetch('/provinces'); } catch (e) { $addr.warn().classList.remove('d-none'); }
    return names.map(n => {
        const hit = all.find(p => normName(p.name) === normName(n));
        return { name: n, code: hit ? hit.code : '' };
    });
}

async function getMunicipalities(provName, provCode) {
    const allowed = TECH_COVERAGE[provName] || [];
    let psgc = [];
    if (provCode) {
        try { psgc = await psgcFetch('/provinces/' + provCode + '/cities-municipalities'); }
        catch (e) { $addr.warn().classList.remove('d-none'); }
    }
    // Keep the exact names stored for the technician; use PSGC only to find the code for the barangay list.
    return allowed.map(n => {
        const hit = psgc.find(m => normName(m.name) === normName(n));
        return { name: n, code: hit ? hit.code : '' };
    }).sort(byName);
}

async function getBarangays(provName, munName, munCode) {
    if (window.region6Data) {
        const node = (region6Data[provName] || {})[munName] || [];
        return node.map(b => ({ name: (b && b.name) || b })).sort(byName);
    }
    if (!munCode) return [];
    const list = await psgcFetch('/cities-municipalities/' + munCode + '/barangays');
    return list.map(b => ({ name: b.name })).sort(byName);
}

function resetSelect(sel, text, disabled) {
    sel.innerHTML = '';
    const o = document.createElement('option');
    o.value = ''; o.textContent = text;
    sel.appendChild(o);
    sel.disabled = !!disabled;
}

/* Fill a <select>. The record's saved value stays selected (and is kept as-is on save) even if
   the list spells it a little differently, or if it is not in the list at all. */
function fillSelect(sel, items, placeholder, saved) {
    resetSelect(sel, placeholder, false);
    const savedNorm = normName(saved);
    let matched = false;
    items.forEach(it => {
        const o = document.createElement('option');
        o.textContent = it.name;
        o.value = it.name;
        o.dataset.name = it.name;
        if (it.code) o.dataset.code = it.code;
        if (saved && !matched && normName(it.name) === savedNorm) {
            o.value = saved;
            o.selected = true;
            matched = true;
        }
        sel.appendChild(o);
    });
    if (saved && !matched) {
        const o = document.createElement('option');
        o.value = saved;
        o.textContent = saved + ' (current)';
        o.selected = true;
        sel.appendChild(o);
    }
}

async function populateBarangays(token, savedBrgy) {
    const P = $addr.prov(), M = $addr.mun(), B = $addr.brgy();
    if (!M.value) { resetSelect(B, 'Select municipality first', true); return; }
    resetSelect(B, 'Loading barangays…', true);
    const pOpt = P.selectedOptions[0], mOpt = M.selectedOptions[0];
    let items = [];
    try {
        items = await getBarangays(pOpt.dataset.name || '', mOpt.dataset.name || '', mOpt.dataset.code || '');
    } catch (e) { $addr.warn().classList.remove('d-none'); }
    if (token !== addrToken) return;
    fillSelect(B, items, 'Select barangay', savedBrgy);
}

async function populateMunicipalities(token, savedMun, savedBrgy) {
    const P = $addr.prov(), M = $addr.mun(), B = $addr.brgy();
    if (!P.value) {
        resetSelect(M, 'Select province first', true);
        resetSelect(B, 'Select municipality first', true);
        return;
    }
    resetSelect(M, 'Loading municipalities…', true);
    resetSelect(B, 'Select municipality first', true);
    const pOpt = P.selectedOptions[0];
    let items = [];
    try {
        items = await getMunicipalities(pOpt.dataset.name || '', pOpt.dataset.code || '');
    } catch (e) { $addr.warn().classList.remove('d-none'); }
    if (token !== addrToken) return;
    fillSelect(M, items, 'Select municipality', savedMun);
    await populateBarangays(token, savedBrgy);
}

async function loadAddress(data) {
    const token = ++addrToken;
    const P = $addr.prov();
    $addr.warn().classList.add('d-none');
    resetSelect(P, 'Loading provinces…', true);
    resetSelect($addr.mun(), 'Select province first', true);
    resetSelect($addr.brgy(), 'Select municipality first', true);

    const provinces = await getProvinces();
    if (token !== addrToken) return;
    fillSelect(P, provinces, 'Select province', data.province || '');
    await populateMunicipalities(token, data.municipality || '', data.barangay || '');
}

document.addEventListener('change', function (e) {
    if (e.target.id === 'b_province') {
        populateMunicipalities(++addrToken, '', '');
    } else if (e.target.id === 'b_municipality') {
        populateBarangays(++addrToken, '');
    }
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { closeBen(); closeForm(); closeDelete(); }
});

<?php if (!empty($ben_old)): ?>
// A save failed validation: re-open the form with what the technician had typed.
openBenForm(<?= json_encode($ben_old, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
<?php endif; ?>
</script>
</body>
</html>
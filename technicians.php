<?php
session_start();
require_once './database/db_connect.php';
require_once './database/technician_assignments.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

// Refresh the session timestamp on every request so PHP's session
// garbage collection never expires the session while the admin is
// working on a long form (which would otherwise bounce them to login.php).
$_SESSION['last_activity'] = time();

$full_name = $_SESSION['full_name'] ?? 'Admin';

define('SITE_ROOT', __DIR__); // admin file lives at the project root

function normalizePfpPath(?string $path): string {
    $path = trim((string)$path);
    if ($path === '') return '';
    $path = str_replace('\\', '/', $path);
    while (strpos($path, '../') === 0) {
        $path = substr($path, 3);
    }
    return ltrim($path, '/');
}

function resolvePfpUrl(?string $rawPfp): string {
    $relative = normalizePfpPath($rawPfp);
    if ($relative === '') return '';
    if (!file_exists(SITE_ROOT . '/' . $relative)) return '';
    return $relative; // admin is at root, so root-relative == usable URL as-is
}

function getAllowedRegionVIMunicipalities(): array {
    return ['Aklan', 'Antique', 'Capiz', 'Guimaras', 'Iloilo'];
}

function isAllowedRegionVIMunicipality(string $province): bool {
    return in_array(trim($province), getAllowedRegionVIMunicipalities(), true);
}

function parseAssignedMunicipalities(array $rawValues): array {
    $pairs = [];
    $seen  = [];

    foreach ($rawValues as $value) {
        if (!is_string($value) || strpos($value, '||') === false) {
            continue;
        }
        [$prov, $muni] = explode('||', $value, 2);
        $prov = trim($prov);
        $muni = trim($muni);
        if ($prov === '' || $muni === '' || !isAllowedRegionVIMunicipality($prov)) {
            continue;
        }
        $key = $prov . '||' . $muni;
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $pairs[] = ['province' => $prov, 'municipality' => $muni];
    }

    return $pairs;
}

function saveAssignedMunicipalities(PDO $pdo, int $technicianId, array $pairs): void {
    $del = $pdo->prepare("DELETE FROM technician_municipalities WHERE technician_id = ?");
    $del->execute([$technicianId]);

    if (empty($pairs)) {
        return;
    }

    $ins = $pdo->prepare("INSERT INTO technician_municipalities (technician_id, province, municipality) VALUES (?, ?, ?)");
    foreach ($pairs as $pair) {
        $ins->execute([$technicianId, $pair['province'], $pair['municipality']]);
    }
}

function getTechnicianForMunicipality(PDO $pdo, string $province, string $municipality): ?int {
    $stmt = $pdo->prepare("SELECT technician_id FROM technician_municipalities WHERE province = ? AND municipality = ? LIMIT 1");
    $stmt->execute([$province, $municipality]);
    $row = $stmt->fetch();
    return $row ? (int)$row['technician_id'] : null;
}

function findMunicipalityConflicts(PDO $pdo, array $pairs, ?int $excludeTechnicianId = null): array {
    if (empty($pairs)) {
        return [];
    }

    $conflicts = [];
    $sql = "SELECT tm.technician_id, t.full_name
            FROM technician_municipalities tm
            JOIN technicians t ON t.technician_id = tm.technician_id
            WHERE tm.province = ? AND tm.municipality = ?";
    $stmt = $pdo->prepare($sql);

    foreach ($pairs as $pair) {
        $stmt->execute([$pair['province'], $pair['municipality']]);
        $row = $stmt->fetch();
        if ($row && (int)$row['technician_id'] !== (int)$excludeTechnicianId) {
            $conflicts[] = $pair['municipality'] . ' (' . $pair['province'] . ') is already assigned to ' . $row['full_name'];
        }
    }

    return $conflicts;
}

/* ADD TECHNICIAN */
if (isset($_POST['add'])) {
    $first_name      = mb_substr(trim($_POST['first_name'] ?? ''), 0, 100);
    $middle_name     = mb_substr(trim($_POST['middle_name'] ?? ''), 0, 100);
    $last_name       = mb_substr(trim($_POST['last_name'] ?? ''), 0, 100);
    $suffix          = mb_substr(trim($_POST['suffix'] ?? ''), 0, 20);
    $birthdate       = trim($_POST['birthdate'] ?? '');
    $place_of_birth  = mb_substr(trim($_POST['place_of_birth'] ?? ''), 0, 150);
    $username        = trim($_POST['username'] ?? '');
    $raw_password    = $_POST['password'] ?? '';
    $contact_number  = trim($_POST['contact_number'] ?? '');
    $gender          = trim($_POST['gender'] ?? '');
    $marital_status  = trim($_POST['marital_status'] ?? '');
    $region          = mb_substr(trim($_POST['region'] ?? ''), 0, 100);
    $province        = mb_substr(trim($_POST['province'] ?? ''), 0, 100);
    $municipality    = mb_substr(trim($_POST['municipality'] ?? ''), 0, 100);
    $barangay        = mb_substr(trim($_POST['barangay'] ?? ''), 0, 100);

    $full_name_tech = mb_substr(trim($first_name . ' ' . ($middle_name !== '' ? $middle_name . ' ' : '') . $last_name . ($suffix !== '' ? ' ' . $suffix : '')), 0, 100);

    $assigned_raw = $_POST['assigned_municipalities'] ?? [];
    $assigned_pairs = parseAssignedMunicipalities($assigned_raw);

    if ($first_name === '' || $last_name === '' || $birthdate === '' || $place_of_birth === '' || $username === '' || $raw_password === '' || $contact_number === '' || $gender === '' || $marital_status === '' || $region === '' || $province === '' || $municipality === '' || $barangay === '') {
        $_SESSION['error_message'] = "Please fill in all required fields.";
        header("Location: technicians.php");
        exit;
    }
    if (strlen($username) < 4 || strlen($username) > 50) {
        $_SESSION['error_message'] = "Username must be between 4-50 characters!";
        header("Location: technicians.php");
        exit;
    }
    if (strlen($raw_password) < 8) {
        $_SESSION['error_message'] = "Password must be at least 8 characters!";
        header("Location: technicians.php");
        exit;
    }
    if (!preg_match('/^09\d{9}$/', $contact_number)) {
        $_SESSION['error_message'] = "Please enter a valid Philippine mobile number (09xxxxxxxxx).";
        header("Location: technicians.php");
        exit;
    }
    if (!in_array($gender, ['Male', 'Female', 'Other'], true) || !in_array($marital_status, ['Single', 'Married', 'Widowed', 'Separated'], true)) {
        $_SESSION['error_message'] = "Please select a valid gender and marital status.";
        header("Location: technicians.php");
        exit;
    }
    if (DateTime::createFromFormat('Y-m-d', $birthdate) === false || DateTime::getLastErrors()['warning_count'] > 0) {
        $_SESSION['error_message'] = "Please enter a valid birth date.";
        header("Location: technicians.php");
        exit;
    }
    if (empty($assigned_pairs)) {
        $_SESSION['error_message'] = "Please select at least one assigned municipality within Region VI.";
        $_SESSION['error_type'] = 'warning';
        header("Location: technicians.php");
        exit;
    }
    if (count($assigned_pairs) > 5) {
        $_SESSION['error_message'] = "A technician can be assigned to a maximum of 5 municipalities.";
        header("Location: technicians.php");
        exit;
    }

    try {
        $check = $pdo->prepare("SELECT technician_id FROM technicians WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            $_SESSION['error_message'] = "Username \"{$username}\" already exists! Please choose another one.";
            header("Location: technicians.php");
            exit;
        }

        $conflicts = findMunicipalityConflicts($pdo, $assigned_pairs, null);
        if (!empty($conflicts)) {
            $_SESSION['error_message'] = "Some municipalities are already assigned to another technician: " . implode('; ', $conflicts);
            header("Location: technicians.php");
            exit;
        }

        $pdo->beginTransaction();

        $password = password_hash($raw_password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO technicians 
            (full_name, first_name, middle_name, last_name, suffix, birthdate, place_of_birth,
             username, password, plain_password, contact_number, gender, marital_status, region, province, municipality, barangay, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            $full_name_tech, $first_name, $middle_name, $last_name, $suffix, $birthdate, $place_of_birth,
            $username, $password, $raw_password, $contact_number, $gender, $marital_status, $region, $province, $municipality, $barangay
        ]);

        $new_technician_id = (int)$pdo->lastInsertId();
        saveAssignedMunicipalities($pdo, $new_technician_id, $assigned_pairs);

        // A newly added technician always starts with 0 beneficiaries.
        // Beneficiaries are NOT transferred by municipality anymore.

        $pdo->commit();

        $_SESSION['success_message'] = "Technician added successfully!";
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error_message'] = "Database Error: " . $e->getMessage();
    }

    header("Location: technicians.php");
    exit;
}

/* EDIT TECHNICIAN */
if (isset($_POST['update'])) {
    $id                = (int)($_POST['id'] ?? 0);
    $first_name        = mb_substr(trim($_POST['first_name'] ?? ''), 0, 100);
    $middle_name       = mb_substr(trim($_POST['middle_name'] ?? ''), 0, 100);
    $last_name         = mb_substr(trim($_POST['last_name'] ?? ''), 0, 100);
    $suffix            = mb_substr(trim($_POST['suffix'] ?? ''), 0, 20);
    $birthdate         = trim($_POST['birthdate'] ?? '');
    $place_of_birth    = mb_substr(trim($_POST['place_of_birth'] ?? ''), 0, 150);
    $username          = trim($_POST['username'] ?? '');
    $new_password      = $_POST['password'] ?? '';
    $current_password  = $_POST['current_password'] ?? '';
    $contact_number    = trim($_POST['contact_number'] ?? '');
    $gender            = trim($_POST['gender'] ?? '');
    $marital_status    = trim($_POST['marital_status'] ?? '');
    $region            = mb_substr(trim($_POST['region'] ?? ''), 0, 100);
    $province          = mb_substr(trim($_POST['province'] ?? ''), 0, 100);
    $municipality      = mb_substr(trim($_POST['municipality'] ?? ''), 0, 100);
    $barangay          = mb_substr(trim($_POST['barangay'] ?? ''), 0, 100);

    $full_name_tech = mb_substr(trim($first_name . ' ' . ($middle_name !== '' ? $middle_name . ' ' : '') . $last_name . ($suffix !== '' ? ' ' . $suffix : '')), 0, 100);

    $assigned_raw = $_POST['assigned_municipalities'] ?? [];
    $assigned_pairs = parseAssignedMunicipalities($assigned_raw);

    if ($id <= 0 || $first_name === '' || $last_name === '' || $birthdate === '' || $place_of_birth === '' || $username === '' || $contact_number === '' || $gender === '' || $marital_status === '' || $region === '' || $province === '' || $municipality === '' || $barangay === '') {
        $_SESSION['error_message'] = "Invalid data for update.";
        header("Location: technicians.php");
        exit;
    }
    if (strlen($username) < 4 || strlen($username) > 50) {
        $_SESSION['error_message'] = "Username must be between 4-50 characters!";
        header("Location: technicians.php");
        exit;
    }
    if ($new_password !== '' && strlen($new_password) < 8) {
        $_SESSION['error_message'] = "Password must be at least 8 characters!";
        header("Location: technicians.php");
        exit;
    }
    if (!preg_match('/^09\d{9}$/', $contact_number)) {
        $_SESSION['error_message'] = "Please enter a valid Philippine mobile number (09xxxxxxxxx).";
        header("Location: technicians.php");
        exit;
    }
    if (!in_array($gender, ['Male', 'Female'], true) || !in_array($marital_status, ['Single', 'Married', 'Widowed', 'Separated'], true)) {
        $_SESSION['error_message'] = "Please select a valid gender and marital status.";
        header("Location: technicians.php");
        exit;
    }
    if (DateTime::createFromFormat('Y-m-d', $birthdate) === false || DateTime::getLastErrors()['warning_count'] > 0) {
        $_SESSION['error_message'] = "Please enter a valid birth date.";
        header("Location: technicians.php");
        exit;
    }
    if (empty($assigned_pairs)) {
        $_SESSION['error_message'] = "Please select at least one assigned municipality within Region VI.";
        $_SESSION['error_type'] = 'warning';
        header("Location: technicians.php");
        exit;
    }
    if (count($assigned_pairs) > 5) {
        $_SESSION['error_message'] = "A technician can be assigned to a maximum of 5 municipalities.";
        header("Location: technicians.php");
        exit;
    }

    try {
        $check = $pdo->prepare("SELECT technician_id FROM technicians WHERE username = ? AND technician_id != ?");
        $check->execute([$username, $id]);
        if ($check->fetch()) {
            $_SESSION['error_message'] = "Username \"{$username}\" already exists for another technician!";
            header("Location: technicians.php");
            exit;
        }

        $conflicts = findMunicipalityConflicts($pdo, $assigned_pairs, $id);
        if (!empty($conflicts)) {
            $_SESSION['error_message'] = "Some municipalities are already assigned to another technician: " . implode('; ', $conflicts);
            header("Location: technicians.php");
            exit;
        }

        $pdo->beginTransaction();

        $password = $new_password !== '' ? password_hash($new_password, PASSWORD_DEFAULT) : $current_password;
        $plain_password = $new_password !== '';
        if ($plain_password) {
            $new_plain_password = $new_password;
        } else {
            $cur_plain = $pdo->prepare("SELECT plain_password FROM technicians WHERE technician_id = ?");
            $cur_plain->execute([$id]);
            $new_plain_password = $cur_plain->fetchColumn() ?: null;
        }

        $stmt = $pdo->prepare("UPDATE technicians SET
            full_name=?, first_name=?, middle_name=?, last_name=?, suffix=?,
            birthdate=?, place_of_birth=?,
            username=?, password=?, plain_password=?, contact_number=?, gender=?, marital_status=?,
            region=?, province=?, municipality=?, barangay=?
            WHERE technician_id=?");
        $stmt->execute([
            $full_name_tech, $first_name, $middle_name, $last_name, $suffix,
            $birthdate, $place_of_birth,
            $username, $password, $new_plain_password, $contact_number, $gender, $marital_status,
            $region, $province, $municipality, $barangay,
            $id
        ]);

        saveAssignedMunicipalities($pdo, $id, $assigned_pairs);

        // Coverage changed: beneficiaries (and their schedules) in added
        // municipalities move to this technician, those in removed ones are
        // released, so no one keeps seeing records they no longer cover.
        syncTechnicianAssignments($pdo);

        $pdo->commit();

        $_SESSION['success_message'] = "Technician updated successfully!";
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error_message'] = "Database Error: " . $e->getMessage();
    }

    header("Location: technicians.php");
    exit;
}

/* DELETE TECHNICIAN */
if (isset($_POST['delete'])) {
    $id = (int)($_POST['id'] ?? 0);

    if ($id > 0) {
        try {
            $stmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();

            if ($row) {
                $tech_name = $row['full_name'];

                // Let the technician's schedules, batches, allocations and
                // monitoring records survive as "unassigned" instead of being
                // cascade-deleted (or blocking the delete). DDL commits
                // implicitly, so this must run before the transaction opens.
                ensureTechnicianDetachSchema($pdo);

                $pdo->beginTransaction();

                // Delete every beneficiary handled by this technician (and their records).
                $fs = $pdo->prepare("SELECT farmer_id FROM farmers WHERE technician_id = ?");
                $fs->execute([$id]);
                $farmerIds = $fs->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($farmerIds)) {
                    $in = implode(',', array_fill(0, count($farmerIds), '?'));

                    // monitoring_records.farmer_id has no ON DELETE CASCADE, so remove it first
                    // (record_photos are removed through ON DELETE CASCADE).
                    $pdo->prepare("DELETE FROM monitoring_records WHERE farmer_id IN ($in)")->execute($farmerIds);
                    $pdo->prepare("DELETE FROM seedling_distribution WHERE farmer_id IN ($in)")->execute($farmerIds);

                    // farmer_accounts, farmer_allocations, farmer_batches and
                    // monitoring_schedules are removed automatically (ON DELETE CASCADE).
                    $pdo->prepare("DELETE FROM farmers WHERE farmer_id IN ($in)")->execute($farmerIds);
                }

                foreach (['monitoring_schedules', 'farmer_allocations', 'farmer_batches', 'monitoring_records'] as $detachTable) {
                    if (assignmentColumnIsNullable($pdo, $detachTable)) {
                        $pdo->prepare("UPDATE `$detachTable` SET technician_id = NULL WHERE technician_id = ?")->execute([$id]);
                    }
                }

                try {
                    $unassignReports = $pdo->prepare("UPDATE technician_reports SET technician_id = NULL WHERE technician_id = ?");
                    $unassignReports->execute([$id]);
                } catch (PDOException $e) {
                    // technician_id on technician_reports may be NOT NULL — fall back to
                    // deleting that technician's reports so the FK no longer blocks the delete.
                    $delReports = $pdo->prepare("DELETE FROM technician_reports WHERE technician_id = ?");
                    $delReports->execute([$id]);
                }

                $delMuni = $pdo->prepare("DELETE FROM technician_municipalities WHERE technician_id = ?");
                $delMuni->execute([$id]);

                $del = $pdo->prepare("DELETE FROM technicians WHERE technician_id = ?");
                if ($del->execute([$id])) {
                    $pdo->commit();
                    $_SESSION['success_message'] = "Technician <strong>$tech_name</strong> deleted successfully!";
                } else {
                    $pdo->rollBack();
                    $_SESSION['error_message'] = "Error deleting technician.";
                }
            } else {
                $_SESSION['error_message'] = "Technician not found!";
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['error_message'] = "Database Error: " . $e->getMessage();
        }
    } else {
        $_SESSION['error_message'] = "Invalid technician ID.";
    }

    header("Location: technicians.php");
    exit;
}

$success_message = $_SESSION['success_message'] ?? '';
$error_message   = $_SESSION['error_message'] ?? '';
$error_type      = $_SESSION['error_type'] ?? 'error';
unset($_SESSION['success_message'], $_SESSION['error_message'], $_SESSION['error_type']);

$regionVIProvinces = getAllowedRegionVIMunicipalities();

$selected_region        = trim($_GET['region'] ?? '');
$selected_province     = trim($_GET['province'] ?? '');
$selected_municipality = trim($_GET['municipality'] ?? '');
$selected_barangay      = trim($_GET['barangay'] ?? '');
$search_query           = trim($_GET['search'] ?? '');

$provinceList = ['Aklan', 'Antique', 'Capiz', 'Guimaras', 'Iloilo'];

try {
    $where  = [];
    $params = [];

    if ($selected_region !== '') {
        $where[] = "region = ?";
        $params[] = $selected_region;
    }
    if ($selected_province !== '') {
        $where[] = "province = ?";
        $params[] = $selected_province;
    }
    if ($selected_municipality !== '') {
        $where[] = "municipality = ?";
        $params[] = $selected_municipality;
    }
    if ($selected_barangay !== '') {
        $where[] = "barangay = ?";
        $params[] = $selected_barangay;
    }
    if ($search_query !== '') {
        $where[] = "(full_name LIKE ? OR username LIKE ? OR contact_number LIKE ?)";
        $searchTerm = '%' . $search_query . '%';
        $params[] = $searchTerm;
        $params[] = $searchTerm;
        $params[] = $searchTerm;
    }

    $sql = "SELECT * FROM technicians";
    if (!empty($where)) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }
    $sql .= " ORDER BY full_name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $technicians = $stmt->fetchAll();

    $assignmentsByTechnician = [];
    $assignStmt = $pdo->query("SELECT technician_id, province, municipality FROM technician_municipalities ORDER BY province, municipality");
    foreach ($assignStmt->fetchAll() as $assignRow) {
        $assignmentsByTechnician[$assignRow['technician_id']][] = [
            'province'     => $assignRow['province'],
            'municipality' => $assignRow['municipality'],
        ];
    }
    foreach ($technicians as &$techRow) {
        $techRow['assigned_municipalities'] = $assignmentsByTechnician[$techRow['technician_id']] ?? [];
        $techRow['pfp_url'] = resolvePfpUrl($techRow['pfp'] ?? '');
    }
    
    unset($techRow);

    // Count the beneficiaries actually assigned to each technician (farmers.technician_id).
    $farmerCountStmt = $pdo->query(
        "SELECT technician_id, COUNT(*) AS beneficiary_count
         FROM farmers
         WHERE technician_id IS NOT NULL
         GROUP BY technician_id"
    );
    $beneficiaryCountByTechnician = [];
    foreach ($farmerCountStmt->fetchAll() as $countRow) {
        $beneficiaryCountByTechnician[(int)$countRow['technician_id']] = (int)$countRow['beneficiary_count'];
    }
    foreach ($technicians as &$techRow) {
        $techRow['beneficiary_count'] = $beneficiaryCountByTechnician[(int)$techRow['technician_id']] ?? 0;
    }
    unset($techRow);
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

$takenMunicipalities = [];
try {
    $techNameStmt = $pdo->query("SELECT technician_id, full_name FROM technicians");
    $technicianNamesById = [];
    foreach ($techNameStmt->fetchAll() as $t) {
        $technicianNamesById[$t['technician_id']] = $t['full_name'];
    }

    $allAssignStmt = $pdo->query("SELECT technician_id, province, municipality FROM technician_municipalities");
    foreach ($allAssignStmt->fetchAll() as $a) {
        $value = $a['province'] . '||' . $a['municipality'];
        $takenMunicipalities[$value] = [
            'technician_id'   => (int)$a['technician_id'],
            'technician_name' => $technicianNamesById[$a['technician_id']] ?? 'another technician',
        ];
    }
} catch (PDOException $e) {
    $takenMunicipalities = [];
}

try {
    $total_technicians = $pdo->query("SELECT COUNT(*) as total FROM technicians")->fetch()['total'] ?? 0;
} catch (PDOException $e) {
    $total_technicians = 0;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Technicians Management - PCA</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        /* ================= Base styles (replaces the Bootstrap stylesheet) ================= */
        *, *::before, *::after { box-sizing: border-box; }
        body { font-size: 1rem; line-height: 1.5; color: #212529; }
        h1, h2, h3, h4, h5, h6 { margin: 0 0 .5rem; font-weight: 500; line-height: 1.2; }
        h3 { font-size: 1.75rem; } h5 { font-size: 1.25rem; }
        p { margin: 0 0 1rem; }
        a { color: #0d6efd; }
        img { vertical-align: middle; }
        small, .small { font-size: .875em; }
        strong { font-weight: 700; }
        code { font-size: .875em; color: #d63384; }
        label { display: inline-block; }
        button, input, select, textarea { font-family: inherit; font-size: inherit; line-height: inherit; }
        button { cursor: pointer; }

        /* Layout helpers */
        .d-flex { display: flex !important; } .d-none { display: none !important; } .d-block { display: block !important; }
        .flex-wrap { flex-wrap: wrap !important; }
        .align-items-center { align-items: center !important; }
        .justify-content-between { justify-content: space-between !important; }
        .justify-content-center { justify-content: center !important; }
        .gap-1 { gap: .25rem !important; } .gap-2 { gap: .5rem !important; }
        .mx-auto { margin-left: auto !important; margin-right: auto !important; }

        /* Spacing */
        .me-1 { margin-right: .25rem !important; } .me-2 { margin-right: .5rem !important; } .ms-1 { margin-left: .25rem !important; }
        .mt-1 { margin-top: .25rem !important; } .mt-2 { margin-top: .5rem !important; } .mt-3 { margin-top: 1rem !important; }
        .mb-1 { margin-bottom: .25rem !important; } .mb-2 { margin-bottom: .5rem !important; }
        .mb-3 { margin-bottom: 1rem !important; } .mb-4 { margin-bottom: 1.5rem !important; }
        .p-4 { padding: 1.5rem !important; }
        .py-0 { padding-top: 0 !important; padding-bottom: 0 !important; }
        .px-1 { padding-left: .25rem !important; padding-right: .25rem !important; }
        .py-5 { padding-top: 3rem !important; padding-bottom: 3rem !important; }

        /* Text, colour, border */
        .text-center { text-align: center !important; }
        .text-white { color: #fff !important; } .text-muted { color: #6c757d !important; }
        .text-danger { color: #dc3545 !important; } .text-success { color: #198754 !important; }
        .text-primary { color: #0d6efd !important; } .text-warning { color: #ffc107 !important; }
        .text-success-emphasis { color: #0a3622 !important; }
        .text-decoration-none { text-decoration: none !important; }
        .text-truncate { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .fw-bold { font-weight: 700 !important; } .fw-semibold { font-weight: 600 !important; }
        .bg-light { background-color: #f8f9fa !important; } .bg-primary { background-color: #0d6efd !important; }
        .bg-secondary { background-color: #6c757d !important; } .bg-success-subtle { background-color: #d1e7dd !important; }
        .border { border: 1px solid #dee2e6 !important; } .border-0 { border: 0 !important; }
        .border-success-subtle { border-color: #a3cfbb !important; }
        .shadow-lg { box-shadow: 0 1rem 3rem rgba(0,0,0,.175) !important; }
        .badge {
            display: inline-block; padding: .35em .65em; font-size: .75em; font-weight: 700; line-height: 1;
            color: #fff; text-align: center; white-space: nowrap; vertical-align: baseline; border-radius: .375rem;
        }

        /* Grid: 12 columns from tablet up, stacked on phones. --g is the gap. */
        .row { --g: 1.5rem; display: flex; flex-wrap: wrap; gap: var(--g); }
        .g-3 { --g: 1rem; } .g-4 { --g: 1.5rem; }
        .row > [class*="col-"] { width: 100%; min-width: 0; }
        @media (min-width: 768px) {
            .col-md-2  { width: calc((100% - 11 * var(--g)) / 12 * 2  + 1  * var(--g)) !important; }
            .col-md-3  { width: calc((100% - 11 * var(--g)) / 12 * 3  + 2  * var(--g)) !important; }
            .col-md-4  { width: calc((100% - 11 * var(--g)) / 12 * 4  + 3  * var(--g)) !important; }
            .col-md-6  { width: calc((100% - 11 * var(--g)) / 12 * 6  + 5  * var(--g)) !important; }
            .col-md-8  { width: calc((100% - 11 * var(--g)) / 12 * 8  + 7  * var(--g)) !important; }
            .col-md-12 { width: 100% !important; }
        }
        .col-12 { width: 100%; }

        /* Buttons */
        .btn {
            display: inline-block; padding: .375rem .75rem; font-weight: 400; text-align: center; text-decoration: none;
            color: #212529; background: transparent; border: 1px solid transparent; border-radius: .375rem;
            transition: color .15s, background-color .15s, border-color .15s;
        }
        .btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
        .btn-primary { color: #fff; background: #0d6efd; border-color: #0d6efd; } .btn-primary:hover { background: #0b5ed7; }
        .btn-success { color: #fff; background: #198754; border-color: #198754; } .btn-success:hover { background: #157347; }
        .btn-danger { color: #fff; background: #dc3545; border-color: #dc3545; } .btn-danger:hover { background: #bb2d3b; }
        .btn-secondary { color: #fff; background: #6c757d; border-color: #6c757d; } .btn-secondary:hover { background: #5c636a; }
        .btn-light { color: #000; background: #f8f9fa; border-color: #f8f9fa; } .btn-light:hover { background: #d3d4d5; }
        .btn-outline-secondary { color: #6c757d; border-color: #6c757d; }
        .btn-outline-secondary:hover { color: #fff; background: #6c757d; }
        :focus-visible { outline: 3px solid rgba(45,106,79,.45); outline-offset: 2px; }

        /* Forms */
        .form-label { display: inline-block; margin-bottom: .5rem; }
        .form-text { margin-top: .25rem; font-size: .875em; color: #6c757d; }
        .form-control, .form-select {
            display: block; width: 100%; padding: .375rem .75rem; line-height: 1.5; color: #212529;
            background-color: #fff; border: 1px solid #ced4da; border-radius: .375rem;
        }
        .form-control:focus, .form-select:focus { outline: 0; }
        .form-control:disabled, .form-select:disabled { background-color: #e9ecef; }
        .form-select {
            appearance: none; padding-right: 2.25rem;
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
            background-repeat: no-repeat; background-position: right .75rem center; background-size: 16px 12px;
        }

        /* Table (low specificity so the page's own table styles below always win) */
        .table-responsive { overflow-x: auto; }
        :where(.table) { width: 100%; margin-bottom: 1rem; border-collapse: collapse; vertical-align: top; }
        :where(.table) :where(th, td) { padding: .5rem; text-align: left; border-bottom: 1px solid #dee2e6; }
        :where(.table) thead { vertical-align: bottom; }

        /* Collapse */
        .collapse:not(.show) { display: none; }

        /* Modal (no framework) */
        .modal {
            position: fixed; inset: 0; z-index: 1055; display: none; overflow-y: auto;
            background: rgba(0,0,0,.5); padding: 1.75rem .75rem;
        }
        .modal.open { display: block; animation: modalFade .15s ease-out; }
        @keyframes modalFade { from { opacity: 0; } to { opacity: 1; } }
        .modal-dialog { width: 100%; max-width: 500px; margin: 0 auto; }
        .modal-dialog.modal-lg { max-width: 800px; }
        .modal-dialog.modal-sm { max-width: 300px; }
        .modal-dialog-centered { display: flex; align-items: center; min-height: calc(100vh - 3.5rem); }
        .modal-content {
            width: 100%; display: flex; flex-direction: column; overflow: hidden; background: #fff;
            border: 1px solid rgba(0,0,0,.175); border-radius: .5rem; box-shadow: 0 .5rem 1rem rgba(0,0,0,.15);
        }
        .modal-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 1rem; border-bottom: 1px solid #dee2e6; }
        .modal-title { margin: 0; font-size: 1.25rem; line-height: 1.5; }
        .modal-body { padding: 1rem; }
        .modal-footer { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .5rem; padding: .75rem; border-top: 1px solid #dee2e6; }
        body.modal-open { overflow: hidden; }
        .btn-close {
            flex: none; width: 1.75rem; height: 1.75rem; padding: 0; border: 0; border-radius: .375rem;
            background: transparent; color: #000; opacity: .5; font-size: 1.6rem; line-height: 1;
        }
        .btn-close::before { content: "\00d7"; }
        .btn-close:hover { opacity: .85; }
        .btn-close-white { color: #fff; opacity: .85; }

        /* ================= Page styles ================= */
        body { font-family: 'Segoe UI', sans-serif; background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%); margin:0; }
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
        .main { margin-left: 260px; padding: 40px; min-height: 100vh; }
        .card { background: white; padding: 30px; border-radius: 16px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); margin-bottom: 30px; border: none; }
        .card-header {
            background: linear-gradient(135deg, #2d6a4f, #40916c); color: white;
            padding: 20px 25px; border-radius: 12px 12px 0 0; margin: -30px -30px 25px -30px;
        }
        .add-btn {
            background: linear-gradient(135deg, #2d6a4f, #40916c); color: white;
            border: none; padding: 12px 24px; border-radius: 10px; cursor: pointer;
            font-weight: 600; transition: all 0.3s;
        }
        .add-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(45,106,79,0.4); }

        .search-bar {
            background: white; padding: 18px 25px; border-radius: 14px; margin-bottom: 20px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.06); display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
        }
        .search-bar .search-input-wrap { position: relative; flex: 1; min-width: 240px; }
        .search-bar .search-input-wrap i.fa-search {
            position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #6c757d;
        }
        .search-bar input[type="text"] { padding-left: 42px; }
        .search-bar .clear-search-link { white-space: nowrap; }

        .filter-toggle-row {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 12px;
        }
        .filter-toggle-btn {
            background: white; border: 2px solid #e9ecef; color: #1b4332; font-weight: 600;
            padding: 8px 16px; border-radius: 10px; cursor: pointer; transition: all 0.2s;
            display: inline-flex; align-items: center; gap: 8px;
        }
        .filter-toggle-btn:hover { border-color: #2d6a4f; color: #2d6a4f; }
        .filter-toggle-btn .chevron { transition: transform 0.25s ease; }
        .filter-toggle-btn[aria-expanded="true"] .chevron { transform: rotate(180deg); }
        .filter-active-badge {
            background: #2d6a4f; color: white; font-size: 0.7rem; font-weight: 700;
            border-radius: 20px; padding: 2px 9px; margin-left: 4px;
        }

        .filter-bar {
            background: white; padding: 12px 18px; border-radius: 16px; margin-bottom: 25px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.06); display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
        }
        .filter-bar label { font-weight: 600; color: #1b4332; margin: 0; white-space: nowrap; font-size: 0.88rem; }
        .filter-bar select {
            min-width: 150px; flex: 1; padding: 7px 14px; font-size: 0.88rem;
            border-radius: 20px; border: 2px solid #e9ecef;
        }
        .filter-bar select:focus { border-color: #2d6a4f; box-shadow: 0 0 0 0.15rem rgba(45,106,79,0.2); }
        .filter-bar .btn-outline-secondary { border-radius: 20px; padding: 7px 16px; font-size: 0.85rem; }

        table th { background: linear-gradient(135deg, #2d6a4f, #40916c); color: white; padding: 15px; }
        table td { padding: 15px; background: #f8f9fa; }
        tr:hover td { background: #e8f5e8; }
        .tech-row:hover td { background: #e8f5e8; }
        .tech-row:hover .tech-name { color: #40916c !important; transform: translateX(8px); }

        .tech-name {
            font-size: 1.2rem; font-weight: 700; color: #2d6a4f !important;
            display: block; text-decoration: none;
            transition: all 0.3s ease; padding: 5px 0;
        }
        .tech-name i { color: #007bff; margin-right: 8px; }

        .profile-pic-large { width: 150px; height: 150px; border-radius: 50%; object-fit: cover; border: 5px solid rgba(255,255,255,0.3); box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .profile-pic-placeholder-large {
            width: 150px; height: 150px; border-radius: 50%;
            background: linear-gradient(135deg, #2d6a4f, #40916c);
            display: flex; align-items: center; justify-content: center;
            font-size: 4rem; color: white; border: 5px solid rgba(255,255,255,0.3); box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }

        .form-control, .form-select { border-radius: 10px; border: 2px solid #e9ecef; padding: 12px 16px; transition: all 0.3s; }
        .form-control:focus, .form-select:focus { border-color: #2d6a4f; box-shadow: 0 0 0 0.2rem rgba(45,106,79,0.25); }
        .is-invalid { border-color: #dc3545 !important; }
        .section-divider { border-top: 2px solid #e9ecef; margin: 30px 0; padding-top: 20px; }

        /* Assigned Municipalities searchable multi-select */
        .assigned-muni-multiselect { position: relative; }
        .muni-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
        .muni-chips:empty { margin-bottom: 0; }
        .muni-chip {
            background: #e8f5e8; color: #1b4332; border: 1px solid #a8d5b5;
            border-radius: 20px; padding: 6px 8px 6px 14px; font-size: 0.85rem; font-weight: 600;
            display: inline-flex; align-items: center; gap: 8px; white-space: nowrap;
        }
        .muni-chip .muni-chip-province { color: #52796f; font-weight: 500; margin-left: 2px; }
        .muni-chip .muni-chip-remove {
            cursor: pointer; background: rgba(45,106,79,0.15); border-radius: 50%;
            width: 20px; height: 20px; display: inline-flex; align-items: center; justify-content: center;
            font-size: 0.9rem; color: #1b4332; line-height: 1; flex-shrink: 0;
        }
        .muni-chip .muni-chip-remove:hover { background: #dc3545; color: white; }
        .muni-search-wrap { position: relative; }
        .muni-search-wrap i.fa-search { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #6c757d; }
        .muni-search-input { padding-left: 42px; }
        .muni-filter-row {
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
            margin-top: 10px; flex-wrap: wrap;
        }
        .muni-filter-btn {
            display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px;
            border: 1px solid #ced4da; border-radius: 20px; background: #fff;
            color: #495057; font-size: 0.82rem; font-weight: 600; cursor: pointer;
            transition: all 0.2s ease;
        }
        .muni-filter-btn:hover { border-color: #2d6a4f; color: #2d6a4f; }
        .muni-filter-btn.active { background: #e8f5e8; border-color: #2d6a4f; color: #1b4332; }
        .muni-filter-btn .fa-check { display: none; }
        .muni-filter-btn.active .fa-check { display: inline-block; }
        .muni-filter-status { color: #6c757d; font-size: 0.78rem; }
        .muni-dropdown {
            position: absolute; top: calc(100% + 6px); left: 0; right: 0; z-index: 1080;
            background: white; border: 1px solid #e9ecef; border-radius: 10px;
            max-height: 260px; overflow-y: auto; box-shadow: 0 12px 32px rgba(0,0,0,0.18);
            display: none;
        }
        .muni-dropdown.show { display: block; }
        .muni-dropdown-group-label {
            padding: 8px 16px 6px; font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.04em; color: #2d6a4f; background: #f1f7f3;
            position: sticky; top: 0; border-bottom: 1px solid #e2ede5;
        }
        .muni-dropdown-item {
            padding: 9px 16px 9px 24px; cursor: pointer; display: flex; justify-content: space-between; align-items: center;
        }
        .muni-dropdown-item:hover { background: #e8f5e8; }
        .muni-dropdown-item .muni-item-province { color: #6c757d; font-size: 0.8rem; }
        .muni-dropdown-item.disabled {
            cursor: not-allowed;
            opacity: 0.55;
        }
        .muni-dropdown-item.disabled:hover { background: transparent; }
        .muni-dropdown-item .muni-item-taken {
            font-size: 0.72rem;
            color: #adb5bd;
            font-style: italic;
            white-space: nowrap;
            margin-left: 8px;
        }
        .muni-dropdown-empty { padding: 12px 16px; color: #6c757d; font-size: 0.9rem; }

        /* Toast notification */
        .toast-notification-container {
            position: fixed; top: 24px; right: 24px; z-index: 2000;
            display: flex; flex-direction: column; gap: 14px; max-width: 440px;
        }
        .delete-confirm-icon {
            width: 72px; height: 72px; margin: 4px auto 18px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            background: #fff3cd; color: #dc3545; font-size: 2rem;
        }
        .delete-confirm-name { color: #dc3545; font-weight: 700; }
        .toast-notification {
            border-radius: 14px; padding: 24px 28px; box-shadow: 0 14px 38px rgba(0,0,0,0.2);
            display: flex; align-items: flex-start; gap: 16px; position: relative; overflow: hidden;
            animation: toastSlideIn 0.35s ease forwards;
        }
        .toast-notification::before {
            content: ''; position: absolute; top: 0; left: 0; height: 4px; width: 100%;
        }
        .toast-notification.toast-success { background: #ffffff; color: #155724; border-left: 6px solid #2d6a4f; }
        .toast-notification.toast-error { background: #ffffff; color: #721c24; border-left: 6px solid #dc3545; }
        .toast-notification i.toast-icon { font-size: 1.9rem; margin-top: 2px; }
        .toast-notification.toast-success i.toast-icon { color: #2d6a4f; }
        .toast-notification.toast-error i.toast-icon { color: #dc3545; }
        .toast-notification .toast-body { flex: 1; font-size: 1.08rem; line-height: 1.5; }
        .toast-notification .toast-title { font-weight: 700; margin-bottom: 4px; display: block; font-size: 1.2rem; }
        .toast-notification .toast-close {
            background: none; border: none; font-size: 1.3rem; color: inherit; opacity: 0.6; cursor: pointer; line-height: 1;
        }
        .toast-notification .toast-close:hover { opacity: 1; }

        /* Warning toast (missing / incomplete required input) */
        .toast-notification.toast-warning { background: #fffbf0; color: #664d03; border-left: 6px solid #f0ad4e; }
        .toast-notification.toast-warning i.toast-icon { color: #e08e0b; }
        .toast-notification .toast-hint {
            display: block; margin-top: 6px; font-size: 0.92rem; color: #7a6a3a;
        }

        /* Assigned municipalities: required-field error state */
        .assigned-muni-multiselect.has-error {
            border: 2px dashed #dc3545; background: #fff5f5; border-radius: 12px; padding: 14px;
            animation: muniShake 0.45s ease;
        }
        .assigned-muni-multiselect.has-error .muni-search-input { border-color: #dc3545; }
        .assigned-muni-multiselect.has-error .muni-search-input:focus {
            box-shadow: 0 0 0 0.2rem rgba(220,53,69,0.2);
        }
        .muni-error-note {
            display: flex; align-items: center; gap: 8px; margin-top: 12px;
            color: #b02a37; font-size: 0.88rem; font-weight: 600;
        }
        @keyframes muniShake {
            0%, 100% { transform: translateX(0); }
            20% { transform: translateX(-7px); }
            40% { transform: translateX(7px); }
            60% { transform: translateX(-4px); }
            80% { transform: translateX(4px); }
        }
        @media (prefers-reduced-motion: reduce) {
            .assigned-muni-multiselect.has-error { animation: none; }
        }
        @keyframes toastSlideIn {
            from { opacity: 0; transform: translateX(40px); }
            to { opacity: 1; transform: translateX(0); }
        }
        .toast-notification.toast-hide { animation: toastSlideOut 0.3s ease forwards; }
        @keyframes toastSlideOut {
            from { opacity: 1; transform: translateX(0); }
            to { opacity: 0; transform: translateX(40px); }
        }

        @media (max-width: 768px) {
            .sidebar { position: relative; width: 100%; height: auto; }
            .main { margin-left: 0; padding: 20px; }
            .filter-bar select { width: 100%; }
            .toast-notification-container { left: 12px; right: 12px; max-width: none; }
        }
    </style>
</head>
<body>

<div class="toast-notification-container" id="toastContainer"></div>

<div class="sidebar">
    <div class="profile">Welcome,<br><strong>ADMIN</strong></div>
    <div class="nav">
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php" style="background: rgba(255,255,255,0.2);">Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
<!-- <a href="scholarship.php">Scholarships</a> -->
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    </div>
</div>

<div class="main">

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3><i class="fas fa-users-cog"></i> Technicians Directory</h3>
                <small>
                    Total: <strong><?= $total_technicians ?></strong> technicians
                    <?php if ($selected_region || $selected_province || $selected_municipality || $selected_barangay || $search_query !== ''): ?>
                        &middot; Showing: <strong>
                        <?php
                            $showing_parts = array_filter([$selected_region, $selected_province, $selected_municipality, $selected_barangay]);
                            if ($search_query !== '') {
                                $showing_parts[] = 'search: "' . htmlspecialchars($search_query) . '"';
                            }
                            echo htmlspecialchars(implode(' / ', $showing_parts));
                        ?>
                        </strong> (<?= count($technicians) ?>)
                    <?php endif; ?>
                </small>
            </div>
            <button class="add-btn" data-toggle="modal" data-target="#addTechnicianModal">
                <i class="fas fa-plus"></i> Add Technician
            </button>
        </div>

        <!-- Search Bar: search technicians by name, username, or contact number -->
        <form method="GET" class="search-bar" id="searchForm">
            <?php if ($selected_region !== ''): ?><input type="hidden" name="region" value="<?= htmlspecialchars($selected_region) ?>"><?php endif; ?>
            <?php if ($selected_province !== ''): ?><input type="hidden" name="province" value="<?= htmlspecialchars($selected_province) ?>"><?php endif; ?>
            <?php if ($selected_municipality !== ''): ?><input type="hidden" name="municipality" value="<?= htmlspecialchars($selected_municipality) ?>"><?php endif; ?>
            <?php if ($selected_barangay !== ''): ?><input type="hidden" name="barangay" value="<?= htmlspecialchars($selected_barangay) ?>"><?php endif; ?>

            <div class="search-input-wrap">
                <i class="fas fa-search"></i>
                <input type="text" name="search" class="form-control" placeholder="Search technicians by name, username, or contact..." value="<?= htmlspecialchars($search_query) ?>">
            </div>
            <button type="submit" class="add-btn"><i class="fas fa-search"></i> Search</button>
            <?php if ($search_query !== ''): ?>
                <a href="?<?= http_build_query(array_filter([
                    'region' => $selected_region,
                    'province' => $selected_province,
                    'municipality' => $selected_municipality,
                    'barangay' => $selected_barangay
                ])) ?>" class="btn btn-outline-secondary clear-search-link">
                    <i class="fas fa-times"></i> Clear Search
                </a>
            <?php endif; ?>
        </form>

        <!-- Filter toggle -->
        <div class="filter-toggle-row">
            <button class="filter-toggle-btn" type="button" data-toggle="collapse" data-target="#locationFilterCollapse"
                    aria-expanded="<?= ($selected_region || $selected_province || $selected_municipality || $selected_barangay) ? 'true' : 'false' ?>"
                    aria-controls="locationFilterCollapse" id="filterToggleBtn">
                <i class="fas fa-filter"></i> Filter by Location
                <?php if ($selected_region || $selected_province || $selected_municipality || $selected_barangay): ?>
                    <span class="filter-active-badge">Active</span>
                <?php endif; ?>
                <i class="fas fa-chevron-down chevron"></i>
            </button>
        </div>

        <div class="collapse<?= ($selected_region || $selected_province || $selected_municipality || $selected_barangay) ? ' show' : '' ?>" id="locationFilterCollapse">
            <form method="GET" class="filter-bar" id="locationFilterForm">
                <?php if ($search_query !== ''): ?><input type="hidden" name="search" value="<?= htmlspecialchars($search_query) ?>"><?php endif; ?>

                <label><i class="fas fa-filter me-1"></i> Filter by Location:</label>

                <select name="region" id="region_filter" class="form-select" onchange="onRegionFilterChange()">
                    <option value="">-- Region --</option>
                </select>

                <select name="province" id="province_filter" class="form-select" onchange="onProvinceFilterChange()">
                    <option value="">-- Province --</option>
                </select>

                <select name="municipality" id="municipality_filter" class="form-select" onchange="onMunicipalityFilterChange()">
                    <option value="">-- Municipality --</option>
                </select>

                <select name="barangay" id="barangay_filter" class="form-select" onchange="this.form.submit()">
                    <option value="">-- Barangay --</option>
                </select>

                <?php if ($selected_region !== '' || $selected_province !== '' || $selected_municipality !== '' || $selected_barangay !== ''): ?>
                    <a href="technicians.php<?= $search_query !== '' ? '?search=' . urlencode($search_query) : '' ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="fas fa-times"></i> Clear Filter
                    </a>
                <?php endif; ?>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th width="22%"><i class="fas fa-user me-1"></i> Technician Name</th>
                        <th width="16%"><i class="fas fa-map-marker-alt me-1"></i> Address</th>
                        <th width="24%"><i class="fas fa-diagram-project me-1"></i> Assigned Municipalities</th>
                        <th width="12%"><i class="fas fa-phone me-1"></i> Contact</th>
                        <th width="26%"><i class="fas fa-key me-1"></i> Login Account</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!empty($technicians)): ?>
                    <?php foreach ($technicians as $row): ?>
                    <tr class="tech-row" onclick='showProfile(<?= htmlspecialchars(json_encode($row), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>)' style="cursor: pointer;" title="View technician details">
                        <td>
    <span class="tech-name d-flex align-items-center gap-2">
        <?php if (!empty($row['pfp_url'])): ?>
            <img src="<?= htmlspecialchars($row['pfp_url']) ?>" alt=""
                 style="width:32px;height:32px;border-radius:50%;object-fit:cover;flex-shrink:0;">
        <?php else: ?>
            <i class="fas fa-user-circle"></i>
        <?php endif; ?>
        <a href="farmers.php?technician_id=<?= (int)$row['technician_id'] ?>"
           class="text-decoration-none"
           onclick="event.stopPropagation();"
           title="View beneficiaries assigned to this technician"><?= htmlspecialchars($row['full_name']) ?></a>
    </span>
    <a href="farmers.php?technician_id=<?= (int)$row['technician_id'] ?>"
       class="badge bg-success-subtle text-success-emphasis border border-success-subtle text-decoration-none mt-1"
       onclick="event.stopPropagation();"
       title="View beneficiaries assigned to this technician">
        <i class="fas fa-users me-1"></i><?= (int)($row['beneficiary_count'] ?? 0) ?> Beneficiar<?= ((int)($row['beneficiary_count'] ?? 0)) === 1 ? 'y' : 'ies' ?>
    </a>
</td>
                        <td>
                            <strong><?= htmlspecialchars($row['barangay']) ?></strong><br>
                            <small><?= htmlspecialchars($row['municipality']) ?>, <?= htmlspecialchars($row['province']) ?></small>
                        </td>
                        <td>
                            <?php if (!empty($row['assigned_municipalities'])): ?>
                                <?php
                                    $muniCount = count($row['assigned_municipalities']);
                                    $preview = array_slice($row['assigned_municipalities'], 0, 3);
                                ?>
                                <?php foreach ($preview as $assignment): ?>
                                    <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle mb-1"><?= htmlspecialchars($assignment['municipality']) ?></span>
                                <?php endforeach; ?>
                                <?php if ($muniCount > 3): ?>
                                    <span class="badge bg-secondary">+<?= $muniCount - 3 ?> more</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted small"><i class="fas fa-triangle-exclamation text-warning"></i> None assigned</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($row['contact_number'] ?? 'N/A') ?></td>
                        <td>
                            <?php
                                $techPlainPass = $row['plain_password'] ?? '';
                                $techHasUser   = !empty($row['username']);
                            ?>
                            <?php if ($techHasUser): ?>
                                <div class="small">
                                    <div class="fw-semibold text-truncate" style="max-width:220px;" title="<?= htmlspecialchars($row['username']) ?>">
                                        <?= htmlspecialchars($row['username']) ?>
                                    </div>
                                    <?php if ($techPlainPass !== '' && $techPlainPass !== null): ?>
                                        <div class="d-flex align-items-center gap-1 mt-1">
                                            <code class="pw-cell" data-pw="<?= htmlspecialchars($techPlainPass) ?>">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code>
                                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 pw-toggle" title="Show password">
                                                <i class="fas fa-eye"></i>
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 pw-copy" data-pw="<?= htmlspecialchars($techPlainPass) ?>" title="Copy password">
                                                <i class="fas fa-copy"></i>
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small"><i class="fas fa-lock"></i> Legacy &mdash; not retrievable</span>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <span class="badge bg-secondary">No Username</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center py-5">
                            <i class="fas fa-users-cog fa-3x text-muted mb-3"></i>
                            <h5 class="text-muted">
                                <?= ($selected_region || $selected_province || $selected_municipality || $selected_barangay || $search_query !== '') ? 'No technicians found matching this filter' : 'No technicians found' ?>
                            </h5>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add Technician Modal -->
<div class="modal fade" id="addTechnicianModal" tabindex="-1" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background: linear-gradient(135deg, #1b4332, #2d6a4f); color: white;">
                <h5 class="modal-title"><i class="fas fa-user-plus"></i> Add New Technician</h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <form method="POST" id="addTechnicianForm">
                <div class="modal-body">
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">First Name <span class="text-danger">*</span></label>
                            <input type="text" name="first_name" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Middle Name</label>
                            <input type="text" name="middle_name" class="form-control">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-bold">Last Name <span class="text-danger">*</span></label>
                            <input type="text" name="last_name" class="form-control" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Suffix</label>
                            <select name="suffix" class="form-select">
                                <option value="">None</option>
                                <option value="Jr.">Jr.</option>
                                <option value="Sr.">Sr.</option>
                                <option value="II">II</option>
                                <option value="III">III</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Gender <span class="text-danger">*</span></label>
                            <select name="gender" class="form-select" required>
                                <option value="">Select</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Birth Date <span class="text-danger">*</span></label>
                            <input type="date" name="birthdate" class="form-control" required max="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Place of Birth <span class="text-danger">*</span></label>
                            <input type="text" name="place_of_birth" class="form-control" placeholder="e.g., Iloilo City" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Marital Status <span class="text-danger">*</span></label>
                            <select name="marital_status" class="form-select" required>
                                <option value="">Select</option>
                                <option value="Single">Single</option>
                                <option value="Married">Married</option>
                                <option value="Widowed">Widowed</option>
                                <option value="Separated">Separated</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Contact Number <span class="text-danger">*</span></label>
                            <input type="text" name="contact_number" class="form-control" placeholder="09xxxxxxxxx" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Region <span class="text-danger">*</span></label>
                            <select id="region" name="region" class="form-select" required onchange="loadProvinces()">
                                <option value="">-- Select Region --</option>
                            </select>
                            <div class="form-text" id="region_help_add">Loading regions&hellip;</div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Province <span class="text-danger">*</span></label>
                            <select id="province" name="province" class="form-select" required onchange="loadMunicipalities()">
                                <option value="">-- Select Province --</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Municipality <span class="text-danger">*</span></label>
                            <select id="municipality" name="municipality" class="form-select" required onchange="loadBarangays()">
                                <option value="">-- Select Municipality --</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Barangay <span class="text-danger">*</span></label>
                            <select id="barangay" name="barangay" class="form-select" required>
                                <option value="">-- Select Barangay --</option>
                            </select>
                        </div>
                    </div>

                    <div class="section-divider">
                        <h6 class="text-success mb-2"><i class="fas fa-map-marked-alt"></i> Assigned Municipalities <span class="text-danger">*</span></h6>
                        <p class="text-muted small mb-3">Select every municipality this technician will handle within Region VI. Beneficiaries registered in these municipalities will be automatically assigned to this technician based on the beneficiary's address.</p>
                        <div class="assigned-muni-multiselect" id="assignedMuniWidget_add" data-prefix="add">
                            <div class="muni-chips" id="assignedMuniChips_add"></div>
                            <div class="muni-search-wrap">
                                <i class="fas fa-search"></i>
                                <input type="text" class="form-control muni-search-input" id="assignedMuniSearch_add"
                                       data-prefix="add" placeholder="Type a municipality name to search..." autocomplete="off">
                                <div class="muni-dropdown" id="assignedMuniDropdown_add"></div>
                            </div>
                            <div class="muni-filter-row">
                                <button type="button" class="muni-filter-btn" id="assignedMuniUnassigned_add"
                                        data-prefix="add" aria-pressed="false">
                                    <i class="fas fa-check"></i><i class="fas fa-filter"></i> Unassigned only
                                </button>
                                <span class="muni-filter-status" id="assignedMuniStatus_add">Showing all municipalities</span>
                            </div>
                            <div id="assignedMuniHiddenInputs_add"></div>
                        </div>
                        <div class="form-text mt-2">
                            <span class="fw-bold" id="assignedMuniCount_add">0</span> of 5 municipalities selected
                            <span class="text-danger fw-semibold ms-1 d-none" id="assignedMuniLimitNote_add">— maximum reached</span>
                        </div>
                    </div>

                    <div class="section-divider">
                        <h6 class="text-success mb-3"><i class="fas fa-user-circle"></i> Account Information</h6>
                        <div class="row g-4">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Username <span class="text-danger">*</span></label>
                                <input type="text" name="username" id="new_username" class="form-control" minlength="4" maxlength="50" required>
                                <div class="form-text">4-50 characters.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Password <span class="text-danger">*</span></label>
                                <input type="password" name="password" id="new_password" class="form-control" minlength="8" placeholder="Minimum 8 characters" required>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" name="add" class="add-btn" id="addTechnicianBtn">
                        <i class="fas fa-save"></i> Save Technician
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Technician Modal -->
<div class="modal fade" id="editTechnicianModal" tabindex="-1" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-edit"></i> Edit Technician</h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <form method="POST" id="editTechnicianForm">
                <div class="modal-body">
                    <input type="hidden" name="id" id="e_id">
                    <input type="hidden" name="current_password" id="e_current_password">
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">First Name <span class="text-danger">*</span></label>
                            <input type="text" name="first_name" id="e_first_name" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Middle Name</label>
                            <input type="text" name="middle_name" id="e_middle_name" class="form-control">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-bold">Last Name <span class="text-danger">*</span></label>
                            <input type="text" name="last_name" id="e_last_name" class="form-control" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Suffix</label>
                            <select name="suffix" id="e_suffix" class="form-select">
                                <option value="">None</option>
                                <option value="Jr.">Jr.</option>
                                <option value="Sr.">Sr.</option>
                                <option value="II">II</option>
                                <option value="III">III</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Gender <span class="text-danger">*</span></label>
                            <select name="gender" id="e_gender" class="form-select" required>
                                <option value="">Select</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
            
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Birth Date <span class="text-danger">*</span></label>
                            <input type="date" name="birthdate" id="e_birthdate" class="form-control" required max="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Place of Birth <span class="text-danger">*</span></label>
                            <input type="text" name="place_of_birth" id="e_place_of_birth" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Marital Status <span class="text-danger">*</span></label>
                            <select name="marital_status" id="e_marital_status" class="form-select" required>
                                <option value="">Select</option>
                                <option value="Single">Single</option>
                                <option value="Married">Married</option>
                                <option value="Widowed">Widowed</option>
                                <option value="Separated">Separated</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Contact Number <span class="text-danger">*</span></label>
                            <input type="text" name="contact_number" id="e_contact_number" class="form-control" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Region <span class="text-danger">*</span></label>
                            <select id="e_region" name="region" class="form-select" required onchange="loadProvincesEdit()">
                                <option value="">-- Select Region --</option>
                            </select>
                            <div class="form-text" id="region_help_e">Loading regions&hellip;</div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Province <span class="text-danger">*</span></label>
                            <select id="e_province" name="province" class="form-select" required onchange="loadMunicipalitiesEdit()">
                                <option value="">-- Select Province --</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Municipality <span class="text-danger">*</span></label>
                            <select id="e_municipality" name="municipality" class="form-select" required onchange="loadBarangaysEdit()">
                                <option value="">-- Select Municipality --</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Barangay <span class="text-danger">*</span></label>
                            <select id="e_barangay" name="barangay" class="form-select" required>
                                <option value="">-- Select Barangay --</option>
                            </select>
                        </div>
                    </div>

                    <div class="section-divider">
                        <h6 class="text-primary mb-2"><i class="fas fa-map-marked-alt"></i> Assigned Municipalities <span class="text-danger">*</span></h6>
                        <p class="text-muted small mb-3">Select every municipality this technician will handle within Region VI. Beneficiaries registered in these municipalities will be automatically assigned to this technician based on the beneficiary's address.</p>
                        <div class="assigned-muni-multiselect" id="assignedMuniWidget_e" data-prefix="e">
                            <div class="muni-chips" id="assignedMuniChips_e"></div>
                            <div class="muni-search-wrap">
                                <i class="fas fa-search"></i>
                                <input type="text" class="form-control muni-search-input" id="assignedMuniSearch_e"
                                       data-prefix="e" placeholder="Type a municipality name to search..." autocomplete="off">
                                <div class="muni-dropdown" id="assignedMuniDropdown_e"></div>
                            </div>
                            <div class="muni-filter-row">
                                <button type="button" class="muni-filter-btn" id="assignedMuniUnassigned_e"
                                        data-prefix="e" aria-pressed="false">
                                    <i class="fas fa-check"></i><i class="fas fa-filter"></i> Unassigned only
                                </button>
                                <span class="muni-filter-status" id="assignedMuniStatus_e">Showing all municipalities</span>
                            </div>
                            <div id="assignedMuniHiddenInputs_e"></div>
                        </div>
                        <div class="form-text mt-2">
                            <span class="fw-bold" id="assignedMuniCount_e">0</span> of 5 municipalities selected
                            <span class="text-danger fw-semibold ms-1 d-none" id="assignedMuniLimitNote_e">— maximum reached</span>
                        </div>
                    </div>

                    <div class="section-divider">
                        <h6 class="text-primary mb-3"><i class="fas fa-user-circle"></i> Account Information</h6>
                        <div class="row g-4">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Username <span class="text-danger">*</span></label>
                                <input type="text" name="username" id="e_username" class="form-control" minlength="4" maxlength="50" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">New Password</label>
                                <input type="password" name="password" id="e_password" class="form-control" placeholder="Leave blank to keep current" minlength="8">
                                <div class="form-text">Minimum 8 characters (leave blank to keep existing)</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" name="update" class="btn btn-primary"><i class="fas fa-save me-2"></i> Update</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Profile Modal -->
<div class="modal fade" id="profileModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-circle me-2"></i>Technician Profile</h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-4 text-center mb-3">
                        <div id="profilePicContainer" class="mb-3"></div>
                        <h4 id="profileName" class="mt-3 mb-1"></h4>
                        <p id="profileUsername" class="text-muted mb-2"></p>
                    </div>
                    <div class="col-md-8">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="fw-bold">Contact:</label>
                                <div id="profileContact" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Username:</label>
                                <div id="profileUsernameField" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Password:</label>
                                <div id="profilePassword" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Gender:</label>
                                <div id="profileGender" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Marital Status:</label>
                                <div id="profileMaritalStatus" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Birth Date:</label>
                                <div id="profileBirthdate" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Place of Birth:</label>
                                <div id="profilePlaceOfBirth" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-12">
                                <label class="fw-bold">Date Added:</label>
                                <div id="profileAdded" class="form-control bg-light"></div>
                            </div>
                            <div class="col-12">
                                <label class="fw-bold">Address:</label>
                                <div id="profileAddress" class="form-control bg-light"></div>
                            </div>
                            <div class="col-12">
                                <label class="fw-bold">Assigned Municipalities (Coverage Area):</label>
                                <div id="profileAssignedMunicipalities" class="form-control bg-light" style="height:auto; min-height: calc(1.5em + 1.5rem + 4px);"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <form method="POST" id="profileDeleteForm" style="display:inline;">
                    <input type="hidden" name="id" id="profileDeleteId">
                    <input type="hidden" name="delete" value="1">
                    <button type="button" class="btn btn-danger" onclick="openDeleteConfirmation()"><i class="fas fa-trash"></i> Delete</button>
                </form>
                <button type="button" class="btn btn-success" id="viewBeneficiariesBtn" onclick="viewBeneficiariesFromProfile()"><i class="fas fa-users me-1"></i> View Beneficiaries</button>
                <button type="button" class="btn btn-primary" onclick="editFromProfile()"><i class="fas fa-edit"></i> Edit</button>
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteConfirmationModal" tabindex="-1" aria-labelledby="deleteConfirmationTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-body text-center p-4">
                <div class="delete-confirm-icon"><i class="fas fa-trash-can"></i></div>
                <h5 class="mb-2" id="deleteConfirmationTitle">Delete technician?</h5>
                <p class="text-muted mb-4">Are you sure you want to delete <span class="delete-confirm-name" id="deleteTechnicianName"></span>? This action cannot be undone.</p>
                <div class="d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-light border" data-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDeleteButton"><i class="fas fa-trash me-1"></i> Delete</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
/* Small built-in modal / collapse controller (no framework needed). */
(function () {
    const instances = new WeakMap();

    class AppModal {
        constructor(el, opts) {
            if (instances.has(el)) {
                const existing = instances.get(el);
                if (opts) Object.assign(existing.opts, opts);
                return existing;
            }
            this.el = el;
            this.shown = false;
            this.opts = Object.assign({
                backdrop: el.dataset.backdrop === 'static' ? 'static' : true,
                keyboard: el.dataset.keyboard !== 'false'
            }, opts || {});
            instances.set(el, this);

            // Click on the dark area outside the dialog closes it (unless static)
            el.addEventListener('mousedown', e => {
                if (e.target === el && this.opts.backdrop !== 'static') this.hide();
            });
            document.addEventListener('keydown', e => {
                if (e.key === 'Escape' && this.shown && this.opts.keyboard) this.hide();
            });
        }
        static getInstance(el) { return instances.get(el) || null; }
        static getOrCreateInstance(el, opts) { return instances.get(el) || new AppModal(el, opts); }

        show() {
            if (this.shown) return;
            this.shown = true;
            this.el.dispatchEvent(new Event('modal:show'));
            this.el.classList.add('open');
            this.el.setAttribute('aria-hidden', 'false');
            document.body.classList.add('modal-open');
        }
        hide() {
            if (!this.shown) return;
            this.shown = false;
            this.el.classList.remove('open');
            this.el.setAttribute('aria-hidden', 'true');
            if (!document.querySelector('.modal.open')) document.body.classList.remove('modal-open');
            this.el.dispatchEvent(new Event('modal:hidden'));
        }
    }
    window.AppModal = AppModal;

    document.addEventListener('click', function (e) {
        const closer = e.target.closest('[data-dismiss="modal"]');
        if (closer) {
            const modalEl = closer.closest('.modal');
            const inst = modalEl && AppModal.getInstance(modalEl);
            if (inst) inst.hide();
            return;
        }
        const trigger = e.target.closest('[data-toggle]');
        if (!trigger) return;
        const target = document.querySelector(trigger.dataset.target);
        if (!target) return;
        if (trigger.dataset.toggle === 'modal') {
            AppModal.getOrCreateInstance(target).show();
        } else if (trigger.dataset.toggle === 'collapse') {
            const open = target.classList.toggle('show');
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            target.dispatchEvent(new Event(open ? 'collapse:show' : 'collapse:hide'));
        }
    });
})();
</script>
<script src="philippine_locations.js"></script>
<script>
const MAX_ASSIGNED_MUNICIPALITIES = 5;
const REGION_VI_PROVINCES = new Set(<?= json_encode($regionVIProvinces) ?>);
const ASSIGNED_MUNI_TAKEN = <?= json_encode($takenMunicipalities) ?>;

function getCurrentPickerTechnicianId(prefix) {
    if (prefix === 'e') {
        const idField = document.getElementById('e_id');
        return idField && idField.value ? parseInt(idField.value, 10) : null;
    }
    return null;
}

function isMuniTakenByAnother(prefix, value) {
    const taken = ASSIGNED_MUNI_TAKEN[value];
    if (!taken) return false;
    return taken.technician_id !== getCurrentPickerTechnicianId(prefix);
}

const assignedMuniSelections = { add: new Map(), e: new Map() };
const assignedMuniUnassignedOnly = { add: false, e: false };

function updateAssignedMuniFilterButton(prefix) {
    const button = document.getElementById('assignedMuniUnassigned_' + prefix);
    const status = document.getElementById('assignedMuniStatus_' + prefix);
    const active = assignedMuniUnassignedOnly[prefix];
    if (button) {
        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
    }
    if (status) status.textContent = active ? 'Showing unassigned municipalities only' : 'Showing all municipalities';
}

function toggleAssignedMuniAvailabilityFilter(prefix) {
    assignedMuniUnassignedOnly[prefix] = !assignedMuniUnassignedOnly[prefix];
    updateAssignedMuniFilterButton(prefix);
    const searchInput = document.getElementById('assignedMuniSearch_' + prefix);
    renderAssignedMuniDropdown(prefix, searchInput ? searchInput.value : '');
}

function renderAssignedMuniChips(prefix) {
    const chipsEl  = document.getElementById('assignedMuniChips_' + prefix);
    const countEl  = document.getElementById('assignedMuniCount_' + prefix);
    const hiddenEl = document.getElementById('assignedMuniHiddenInputs_' + prefix);
    const limitEl  = document.getElementById('assignedMuniLimitNote_' + prefix);
    const searchInput = document.getElementById('assignedMuniSearch_' + prefix);
    if (!chipsEl || !hiddenEl) return;

    clearMuniRequiredError(prefix);

    const selections = assignedMuniSelections[prefix];
    chipsEl.innerHTML = '';
    hiddenEl.innerHTML = '';

    selections.forEach((item, value) => {
        const chip = document.createElement('span');
        chip.className = 'muni-chip';
        chip.innerHTML =
            escapeHtml(item.municipality) +
            '<span class="muni-chip-province">(' + escapeHtml(item.province) + ')</span>' +
            '<span class="muni-chip-remove" data-value="' + escapeHtml(value) + '" data-prefix="' + prefix + '">&times;</span>';
        chipsEl.appendChild(chip);

        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'assigned_municipalities[]';
        hidden.value = value;
        hiddenEl.appendChild(hidden);
    });

    if (countEl) countEl.textContent = selections.size;

    const atLimit = selections.size >= MAX_ASSIGNED_MUNICIPALITIES;
    if (limitEl) limitEl.classList.toggle('d-none', !atLimit);
    if (searchInput) {
        searchInput.disabled = atLimit;
        searchInput.placeholder = atLimit
            ? 'Maximum of ' + MAX_ASSIGNED_MUNICIPALITIES + ' municipalities selected'
            : 'Type a municipality name to search, or click to browse by province...';
        if (atLimit) {
            searchInput.value = '';
            const dropdown = document.getElementById('assignedMuniDropdown_' + prefix);
            if (dropdown) { dropdown.classList.remove('show'); dropdown.innerHTML = ''; }
        }
    }
}

function showMuniRequiredError(prefix) {
    const widget = document.getElementById('assignedMuniWidget_' + prefix);
    if (!widget) return;

    widget.classList.remove('has-error');
    void widget.offsetWidth; // restart the shake animation
    widget.classList.add('has-error');

    let note = document.getElementById('assignedMuniError_' + prefix);
    if (!note) {
        note = document.createElement('div');
        note.id = 'assignedMuniError_' + prefix;
        note.className = 'muni-error-note';
        note.setAttribute('role', 'alert');
        note.innerHTML = '<i class="fas fa-circle-exclamation"></i><span>Select at least one municipality for this technician.</span>';
        widget.appendChild(note);
    }

    widget.scrollIntoView({ behavior: 'smooth', block: 'center' });
    const input = document.getElementById('assignedMuniSearch_' + prefix);
    if (input && !input.disabled) {
        setTimeout(() => input.focus({ preventScroll: true }), 400);
    }
}

function clearMuniRequiredError(prefix) {
    const widget = document.getElementById('assignedMuniWidget_' + prefix);
    if (widget) widget.classList.remove('has-error');
    const note = document.getElementById('assignedMuniError_' + prefix);
    if (note) note.remove();
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

function formatFriendlyDateTime(value) {
    if (!value) return 'N/A';
    const date = new Date(value);
    if (isNaN(date.getTime())) return 'N/A';
    const datePart = date.toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' });
    const timePart = date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', hour12: true });
    return datePart + ', ' + timePart;
}

function buildAssignedMuniGroups(prefix, query) {
    const selections = assignedMuniSelections[prefix];
    const q = query.trim().toLowerCase();
    const unassignedOnly = assignedMuniUnassignedOnly[prefix];
    const groups = [];

    Object.keys(PHILIPPINE_LOCATIONS).forEach(regionName => {
        if (!/region\s*vi/i.test(regionName)) {
            return;
        }

        const regionData = PHILIPPINE_LOCATIONS[regionName];
        Object.keys(regionData).forEach(prov => {
            if (!REGION_VI_PROVINCES.has(prov)) {
                return;
            }

            const provinceMatches = q === '' || prov.toLowerCase().includes(q);
            const municipalities = [];
            Object.keys(regionData[prov]).forEach(mun => {
                const value = prov + '||' + mun;
                if (selections.has(value)) return;
                const disabled = isMuniTakenByAnother(prefix, value);
                if (unassignedOnly && disabled) return;
                if (q !== '' && !provinceMatches && !mun.toLowerCase().includes(q)) return;
                municipalities.push({ name: mun, disabled: disabled });
            });
            if (municipalities.length > 0) {
                groups.push({ region: regionName, province: prov, municipalities });
            }
        });
    });

    return groups;
}

function renderAssignedMuniDropdown(prefix, query) {
    const dropdown = document.getElementById('assignedMuniDropdown_' + prefix);
    if (!dropdown) return;

    if (assignedMuniSelections[prefix].size >= MAX_ASSIGNED_MUNICIPALITIES) {
        dropdown.classList.remove('show');
        dropdown.innerHTML = '';
        return;
    }

    const groups = buildAssignedMuniGroups(prefix, query);

    if (groups.length === 0) {
        dropdown.innerHTML = '<div class="muni-dropdown-empty">No matching municipality found</div>';
    } else {
        let html = '';
        groups.forEach(group => {
            html += '<div class="muni-dropdown-group-label">' + escapeHtml(group.region) + ' &mdash; ' + escapeHtml(group.province) + '</div>';
            group.municipalities.forEach(mun => {
                const value = group.province + '||' + mun.name;
                const takenInfo = ASSIGNED_MUNI_TAKEN[value];
                html +=
                    '<div class="muni-dropdown-item' + (mun.disabled ? ' disabled' : '') + '" data-value="' + value + '" data-prefix="' + prefix + '"' +
                        (mun.disabled ? ' aria-disabled="true"' : '') + '>' +
                        '<span>' + escapeHtml(mun.name) + '</span>' +
                        (mun.disabled ? '<span class="muni-item-taken">Assigned to ' + escapeHtml(takenInfo.technician_name) + '</span>' : '') +
                    '</div>';
            });
        });
        dropdown.innerHTML = html;
    }
    dropdown.classList.add('show');
}

function selectAssignedMuni(prefix, value) {
    if (assignedMuniSelections[prefix].size >= MAX_ASSIGNED_MUNICIPALITIES) return;
    if (isMuniTakenByAnother(prefix, value)) return;

    const [prov, mun] = value.split('||');
    if (!prov || !mun) return;

    assignedMuniSelections[prefix].set(value, { province: prov, municipality: mun });
    renderAssignedMuniChips(prefix);

    const searchInput = document.getElementById('assignedMuniSearch_' + prefix);
    const dropdown = document.getElementById('assignedMuniDropdown_' + prefix);

    if (assignedMuniSelections[prefix].size >= MAX_ASSIGNED_MUNICIPALITIES) {
        if (dropdown) { dropdown.classList.remove('show'); dropdown.innerHTML = ''; }
        return;
    }

    if (searchInput) {
        searchInput.value = '';
        searchInput.focus();
    }
    renderAssignedMuniDropdown(prefix, '');
}

function removeAssignedMuni(prefix, value) {
    assignedMuniSelections[prefix].delete(value);
    renderAssignedMuniChips(prefix);
}

function resetAssignedMuniPicker(prefix) {
    assignedMuniSelections[prefix].clear();
    assignedMuniUnassignedOnly[prefix] = false;
    updateAssignedMuniFilterButton(prefix);
    renderAssignedMuniChips(prefix);
    const searchInput = document.getElementById('assignedMuniSearch_' + prefix);
    if (searchInput) searchInput.value = '';
    const dropdown = document.getElementById('assignedMuniDropdown_' + prefix);
    if (dropdown) { dropdown.classList.remove('show'); dropdown.innerHTML = ''; }
}

function setAssignedMuniSelections(prefix, pairs) {
    assignedMuniSelections[prefix].clear();
    assignedMuniUnassignedOnly[prefix] = false;
    updateAssignedMuniFilterButton(prefix);
    (pairs || []).slice(0, MAX_ASSIGNED_MUNICIPALITIES).forEach(p => {
        const value = p.province + '||' + p.municipality;
        assignedMuniSelections[prefix].set(value, { province: p.province, municipality: p.municipality });
    });
    renderAssignedMuniChips(prefix);
}

document.addEventListener('input', function(e) {
    if (e.target.classList && e.target.classList.contains('muni-search-input')) {
        renderAssignedMuniDropdown(e.target.dataset.prefix, e.target.value);
    }
});

document.addEventListener('focus', function(e) {
    if (e.target.classList && e.target.classList.contains('muni-search-input') && !e.target.disabled) {
        renderAssignedMuniDropdown(e.target.dataset.prefix, e.target.value);
    }
}, true);

document.addEventListener('keydown', function(e) {
    if (e.target.classList && e.target.classList.contains('muni-search-input') && e.key === 'Enter') {
        e.preventDefault();
        const prefix = e.target.dataset.prefix;
        const dropdown = document.getElementById('assignedMuniDropdown_' + prefix);
        const firstItem = dropdown ? dropdown.querySelector('.muni-dropdown-item:not(.disabled)') : null;
        if (firstItem) {
            selectAssignedMuni(prefix, firstItem.dataset.value);
        }
    }
});

document.addEventListener('click', function(e) {
    const availabilityButton = e.target.closest('.muni-filter-btn');
    if (availabilityButton) {
        toggleAssignedMuniAvailabilityFilter(availabilityButton.dataset.prefix);
        return;
    }
    const dropdownItem = e.target.closest('.muni-dropdown-item');
    if (dropdownItem) {
        if (dropdownItem.classList.contains('disabled')) return;
        selectAssignedMuni(dropdownItem.dataset.prefix, dropdownItem.dataset.value);
        return;
    }
    const removeBtn = e.target.closest('.muni-chip-remove');
    if (removeBtn) {
        removeAssignedMuni(removeBtn.dataset.prefix, removeBtn.dataset.value);
        return;
    }
    if (!e.target.closest('.assigned-muni-multiselect')) {
        document.querySelectorAll('.muni-dropdown.show').forEach(d => {
            d.classList.remove('show');
            d.innerHTML = '';
        });
    }
});

document.addEventListener('DOMContentLoaded', function() {
    // Local location data is already available; no API request is needed.

    renderAssignedMuniChips('add');
    renderAssignedMuniChips('e');

    const addModalEl = document.getElementById('addTechnicianModal');
    if (addModalEl) {
        addModalEl.addEventListener('modal:show', function() {
            resetAssignedMuniPicker('add');
            document.getElementById('province').innerHTML = '<option value="">-- Select Province --</option>';
            document.getElementById('municipality').innerHTML = '<option value="">-- Select Municipality --</option>';
            document.getElementById('barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
            populateAddressRegionSelect(document.getElementById('region'), undefined, 'region_help_add');
        });
    }
});

/* ---------- Local Philippine location cascade ---------- */
function selectWithFallback(selectEl, keepValue) {
    if (!keepValue) return;
    selectEl.value = keepValue;
    if (selectEl.value !== keepValue) {
        const opt = document.createElement('option');
        opt.value = keepValue;
        opt.textContent = keepValue + ' (existing value)';
        selectEl.insertBefore(opt, selectEl.children[1] || null);
        selectEl.value = keepValue;
    }
}

function getAllRegions() {
    return Object.keys(PHILIPPINE_LOCATIONS)
        .map(name => ({ name }))
        .sort((a, b) => a.name.localeCompare(b.name));
}

function isNcrRegion(regionName) {
    return typeof regionName === 'string' && /national capital region/i.test(regionName);
}

function syncProvinceFieldVisibility(regionName, provinceSelectEl) {
    if (!provinceSelectEl) return;

    const isNcr = isNcrRegion(regionName);
    const wrapper = provinceSelectEl.closest('.col-md-3');

    provinceSelectEl.disabled = isNcr;
    provinceSelectEl.required = !isNcr;
    provinceSelectEl.style.display = isNcr ? 'none' : '';
    if (wrapper) wrapper.style.display = isNcr ? 'none' : '';

    if (isNcr) {
        provinceSelectEl.value = '';
    }
}

function getProvincesForRegion(regionName) {
    const regionData = PHILIPPINE_LOCATIONS[regionName] || {};

    if (isNcrRegion(regionName)) {
        return [];
    }

    return Object.keys(regionData)
        .map(name => ({ name }))
        .sort((a, b) => a.name.localeCompare(b.name));
}

function getMunicipalitiesForProvince(regionName, provinceName) {
    const regionData = PHILIPPINE_LOCATIONS[regionName] || {};

    if (isNcrRegion(regionName)) {
        return Object.keys(regionData)
            .map(name => ({ name }))
            .sort((a, b) => a.name.localeCompare(b.name));
    }

    const provinceData = regionData[provinceName] || {};
    return Object.keys(provinceData)
        .map(name => ({ name }))
        .sort((a, b) => a.name.localeCompare(b.name));
}

function getBarangaysForMunicipality(regionName, provinceName, municipalityName) {
    const regionData = PHILIPPINE_LOCATIONS[regionName] || {};

    if (isNcrRegion(regionName)) {
        const barangays = regionData[municipalityName] || [];
        return [...barangays].sort((a, b) => a.localeCompare(b));
    }

    const provinceData = regionData[provinceName] || {};
    const barangays = provinceData[municipalityName] || [];
    return [...barangays].sort((a, b) => a.localeCompare(b));
}

function getSelectedRegionName(regionSelectEl) {
    return regionSelectEl?.value || '';
}

async function populateAddressRegionSelect(selectEl, keepValue, helpElId) {
    const helpEl = helpElId ? document.getElementById(helpElId) : null;
    const originalValue = keepValue !== undefined ? keepValue : selectEl.value;

    selectEl.disabled = true;
    if (helpEl) helpEl.textContent = 'Loading local location list…';

    try {
        const regions = getAllRegions();
        selectEl.innerHTML = '<option value="">-- Select Region --</option>';
        regions.forEach(r => {
            const opt = document.createElement('option');
            opt.value = r.name;
            opt.textContent = r.name;
            selectEl.appendChild(opt);
        });
        selectWithFallback(selectEl, originalValue);
        if (helpEl) helpEl.textContent = '';
    } catch (e) {
        console.error('Failed to load local regions', e);
        selectEl.innerHTML = '<option value="">-- Unable to load regions --</option>';
        if (helpEl) helpEl.textContent = 'Location list could not be loaded.';
    } finally {
        selectEl.disabled = false;
    }
}

async function populateAddressProvinceSelect(regionSelectEl, provinceSelectEl, keepValue) {
    const regionName = getSelectedRegionName(regionSelectEl);
    provinceSelectEl.innerHTML = '<option value="">-- Select Province --</option>';
    if (!regionName || !PHILIPPINE_LOCATIONS[regionName]) return;

    syncProvinceFieldVisibility(regionName, provinceSelectEl);

    if (isNcrRegion(regionName)) {
        return;
    }

    provinceSelectEl.disabled = true;
    try {
        const provinces = getProvincesForRegion(regionName);
        provinceSelectEl.innerHTML = '<option value="">-- Select Province --</option>';
        provinces.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.name;
            opt.textContent = p.name;
            provinceSelectEl.appendChild(opt);
        });
        selectWithFallback(provinceSelectEl, keepValue);
    } catch (e) {
        console.error('Failed to load local provinces', e);
        provinceSelectEl.innerHTML = '<option value="">-- Unable to load provinces --</option>';
    } finally {
        provinceSelectEl.disabled = false;
    }
}

async function populateAddressMunicipalitySelect(provinceSelectEl, municipalitySelectEl, keepValue) {
    const provinceName = provinceSelectEl?.value || '';
    const regionSelectEl = provinceSelectEl?.id === 'e_province'
        ? document.getElementById('e_region')
        : provinceSelectEl?.id === 'province_filter'
            ? document.getElementById('region_filter')
            : document.getElementById('region');
    const regionName = regionSelectEl?.value || '';

    municipalitySelectEl.innerHTML = '<option value="">-- Select Municipality --</option>';
    if (!regionName || !PHILIPPINE_LOCATIONS[regionName]) return;
    if (!isNcrRegion(regionName) && !provinceName) return;

    municipalitySelectEl.disabled = true;
    try {
        const municipalities = getMunicipalitiesForProvince(regionName, provinceName);
        municipalitySelectEl.innerHTML = '<option value="">-- Select Municipality --</option>';
        municipalities.forEach(m => {
            const opt = document.createElement('option');
            opt.value = m.name;
            opt.textContent = m.name;
            municipalitySelectEl.appendChild(opt);
        });
        if (isNcrRegion(regionName) && (!keepValue || !municipalities.some(item => item.name === keepValue))) {
            municipalitySelectEl.value = municipalities[0]?.name || '';
            return;
        }
        selectWithFallback(municipalitySelectEl, keepValue);
    } catch (e) {
        console.error('Failed to load local municipalities', e);
        municipalitySelectEl.innerHTML = '<option value="">-- Unable to load municipalities --</option>';
    } finally {
        municipalitySelectEl.disabled = false;
    }
}

async function populateAddressBarangaySelect(municipalitySelectEl, barangaySelectEl, keepValue) {
    const municipalityName = municipalitySelectEl?.value || '';
    const provinceSelectEl = municipalitySelectEl?.id === 'e_municipality'
        ? document.getElementById('e_province')
        : municipalitySelectEl?.id === 'municipality_filter'
            ? document.getElementById('province_filter')
            : document.getElementById('province');
    const regionSelectEl = municipalitySelectEl?.id === 'e_municipality'
        ? document.getElementById('e_region')
        : municipalitySelectEl?.id === 'municipality_filter'
            ? document.getElementById('region_filter')
            : document.getElementById('region');

    const regionName = regionSelectEl?.value || '';
    const provinceName = provinceSelectEl?.value || '';

    barangaySelectEl.innerHTML = '<option value="">-- Select Barangay --</option>';
    if (!regionName || !PHILIPPINE_LOCATIONS[regionName] || !municipalityName) return;
    if (!isNcrRegion(regionName) && (!provinceName || !PHILIPPINE_LOCATIONS[regionName][provinceName])) return;

    barangaySelectEl.disabled = true;
    try {
        const barangays = getBarangaysForMunicipality(regionName, isNcrRegion(regionName) ? undefined : provinceName, municipalityName);
        barangaySelectEl.innerHTML = '<option value="">-- Select Barangay --</option>';
        barangays.forEach(name => {
            const opt = document.createElement('option');
            opt.value = name;
            opt.textContent = name;
            barangaySelectEl.appendChild(opt);
        });
        selectWithFallback(barangaySelectEl, keepValue);
    } catch (e) {
        console.error('Failed to load local barangays', e);
        barangaySelectEl.innerHTML = '<option value="">-- Unable to load barangays --</option>';
    } finally {
        barangaySelectEl.disabled = false;
    }
}

/* Add modal */
function loadProvinces() {
    const regionSelect = document.getElementById('region');
    const provinceSelect = document.getElementById('province');
    populateAddressProvinceSelect(regionSelect, provinceSelect);
    document.getElementById('municipality').innerHTML = '<option value="">-- Select Municipality --</option>';
    document.getElementById('barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
    if (regionSelect && regionSelect.value) {
        populateAddressMunicipalitySelect(provinceSelect, document.getElementById('municipality'));
    }
}

function loadMunicipalities() {
    populateAddressMunicipalitySelect(document.getElementById('province'), document.getElementById('municipality'));
    document.getElementById('barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
}

function loadBarangays() {
    populateAddressBarangaySelect(document.getElementById('municipality'), document.getElementById('barangay'));
}

/* Edit modal */
function loadProvincesEdit() {
    const regionSelect = document.getElementById('e_region');
    const provinceSelect = document.getElementById('e_province');
    populateAddressProvinceSelect(regionSelect, provinceSelect);
    document.getElementById('e_municipality').innerHTML = '<option value="">-- Select Municipality --</option>';
    document.getElementById('e_barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
    if (regionSelect && regionSelect.value) {
        populateAddressMunicipalitySelect(provinceSelect, document.getElementById('e_municipality'));
    }
}

function loadMunicipalitiesEdit() {
    populateAddressMunicipalitySelect(document.getElementById('e_province'), document.getElementById('e_municipality'));
    document.getElementById('e_barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
}

function loadBarangaysEdit() {
    populateAddressBarangaySelect(document.getElementById('e_municipality'), document.getElementById('e_barangay'));
}

/* ---------- Filter bar cascading dropdowns (Region -> Province -> Municipality -> Barangay), nationwide via PSGC ---------- */

const FILTER_SELECTED_REGION       = <?= json_encode($selected_region) ?>;
const FILTER_SELECTED_PROVINCE     = <?= json_encode($selected_province) ?>;
const FILTER_SELECTED_MUNICIPALITY = <?= json_encode($selected_municipality) ?>;
const FILTER_SELECTED_BARANGAY     = <?= json_encode($selected_barangay) ?>;

function onRegionFilterChange() {
    const regionSelect = document.getElementById('region_filter');
    const provinceSelect = document.getElementById('province_filter');
    if (provinceSelect) {
        syncProvinceFieldVisibility(regionSelect?.value || '', provinceSelect);
        provinceSelect.value = isNcrRegion(regionSelect?.value || '') ? '' : provinceSelect.value;
    }
    document.getElementById('municipality_filter').innerHTML = '<option value="">-- Municipality --</option>';
    document.getElementById('barangay_filter').innerHTML = '<option value="">-- Barangay --</option>';
    regionSelect.form.submit();
}

function onProvinceFilterChange() {
    document.getElementById('municipality_filter').innerHTML = '<option value="">-- Municipality --</option>';
    document.getElementById('barangay_filter').innerHTML = '<option value="">-- Barangay --</option>';
    document.getElementById('province_filter').form.submit();
}

function onMunicipalityFilterChange() {
    document.getElementById('barangay_filter').innerHTML = '<option value="">-- Barangay --</option>';
    document.getElementById('municipality_filter').form.submit();
}

async function initLocationFilterCascade() {
    const regionSelect = document.getElementById('region_filter');
    if (!regionSelect) return;

    await populateAddressRegionSelect(regionSelect, FILTER_SELECTED_REGION);
    if (regionSelect.options.length && regionSelect.options[0].value === '') {
        regionSelect.options[0].textContent = '-- Region --';
    }

    if (!FILTER_SELECTED_REGION) return;
    const provinceSelect = document.getElementById('province_filter');
    await populateAddressProvinceSelect(regionSelect, provinceSelect, FILTER_SELECTED_PROVINCE);
    if (provinceSelect.options.length && provinceSelect.options[0].value === '') {
        provinceSelect.options[0].textContent = '-- Province --';
    }

    if (!FILTER_SELECTED_PROVINCE) return;
    const municipalitySelect = document.getElementById('municipality_filter');
    await populateAddressMunicipalitySelect(provinceSelect, municipalitySelect, FILTER_SELECTED_MUNICIPALITY);
    if (municipalitySelect.options.length && municipalitySelect.options[0].value === '') {
        municipalitySelect.options[0].textContent = '-- Municipality --';
    }

    if (!FILTER_SELECTED_MUNICIPALITY) return;
    const barangaySelect = document.getElementById('barangay_filter');
    await populateAddressBarangaySelect(municipalitySelect, barangaySelect, FILTER_SELECTED_BARANGAY);
    if (barangaySelect.options.length && barangaySelect.options[0].value === '') {
        barangaySelect.options[0].textContent = '-- Barangay --';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    initLocationFilterCascade().catch(err => console.error('Failed to initialize location filter', err));

    const filterCollapseEl = document.getElementById('locationFilterCollapse');
    const filterToggleBtn  = document.getElementById('filterToggleBtn');
    if (filterCollapseEl && filterToggleBtn) {
        filterCollapseEl.addEventListener('collapse:show', () => filterToggleBtn.setAttribute('aria-expanded', 'true'));
        filterCollapseEl.addEventListener('collapse:hide', () => filterToggleBtn.setAttribute('aria-expanded', 'false'));
    }
});

/* ---------- Session keep-alive while a modal with a long form is open ---------- */
let keepAliveTimer = null;
function startSessionKeepAlive() {
    if (keepAliveTimer) return;
    keepAliveTimer = setInterval(() => {
        fetch('session_keepalive.php', { credentials: 'same-origin' })
            .then(res => {
                if (res.status === 401) {
                    clearInterval(keepAliveTimer);
                    keepAliveTimer = null;
                    showToast('warning', 'Your session has expired. Please log in again to avoid losing this form.', 0, 'Session Expired');
                }
            })
            .catch(() => {});
    }, 5 * 60 * 1000); // ping every 5 minutes
}
function stopSessionKeepAlive() {
    if (keepAliveTimer) { clearInterval(keepAliveTimer); keepAliveTimer = null; }
}

document.addEventListener('DOMContentLoaded', function() {
    ['addTechnicianModal', 'editTechnicianModal'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('modal:show', startSessionKeepAlive);
        el.addEventListener('modal:hidden', stopSessionKeepAlive);
    });
});

async function openEdit(data) {
    try {
        document.getElementById("e_id").value = data.technician_id || '';
        document.getElementById("e_first_name").value = data.first_name || '';
        document.getElementById("e_middle_name").value = data.middle_name || '';
        document.getElementById("e_last_name").value = data.last_name || '';
        document.getElementById("e_suffix").value = data.suffix || '';
        document.getElementById("e_birthdate").value = data.birthdate || '';
        document.getElementById("e_place_of_birth").value = data.place_of_birth || '';
        document.getElementById("e_contact_number").value = data.contact_number || '';
        document.getElementById("e_gender").value = data.gender || '';
        document.getElementById("e_marital_status").value = data.marital_status || '';
        document.getElementById("e_username").value = data.username || '';
        document.getElementById("e_password").value = '';
        document.getElementById("e_current_password").value = data.password || '';

        setAssignedMuniSelections('e', data.assigned_municipalities || []);

        const regionSelect = document.getElementById('e_region');
        const provinceSelect = document.getElementById('e_province');
        const municipalitySelect = document.getElementById('e_municipality');
        const barangaySelect = document.getElementById('e_barangay');
        const editModal = new AppModal(document.getElementById('editTechnicianModal'), { backdrop: 'static', keyboard: false });
        editModal.show();

        await populateAddressRegionSelect(regionSelect, data.region || '', 'region_help_e');
        await populateAddressProvinceSelect(regionSelect, provinceSelect, data.province || '');
        await populateAddressMunicipalitySelect(provinceSelect, municipalitySelect, data.municipality || '');
        await populateAddressBarangaySelect(municipalitySelect, barangaySelect, data.barangay || '');
    } catch (error) {
        console.error('Error opening edit modal:', error);
        showToast('error', 'Could not load the technician data. Please try again.', 7000, 'Loading Failed');
    }
}

let currentTechnicianData = null;

function showProfile(data) {
    currentTechnicianData = data;

    const name = data.full_name || '';
    const username = data.username || '';
    const contact = data.contact_number || '';
    const gender = data.gender || '';
    const marital = data.marital_status || '';
    const birthdate = data.birthdate || '';
    const placeOfBirth = data.place_of_birth || '';
    const region = data.region || '';
    const brgy = data.barangay || '';
    const mun = data.municipality || '';
    const prov = data.province || '';
    const added = data.created_at || '';

    document.getElementById('profileDeleteId').value = data.technician_id || '';

    const pfpUrl = data.pfp_url || '';
    if (pfpUrl) {
        document.getElementById('profilePicContainer').innerHTML =
            '<img src="' + escapeHtml(pfpUrl) + '" class="profile-pic-large mx-auto d-block" alt="Profile picture">';
    } else {
        const parts = name.trim().split(/\s+/);
        const initials = ((parts[0] ? parts[0].charAt(0) : '') + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase();
        document.getElementById('profilePicContainer').innerHTML = '<div class="profile-pic-placeholder-large mx-auto">' + (initials || '?') + '</div>';
    }

    document.getElementById('profileName').textContent = name;
    document.getElementById('profileUsername').textContent = username ? ('@' + username) : '';
    document.getElementById('profileContact').textContent = contact || 'N/A';
    document.getElementById('profileGender').textContent = gender || 'N/A';
    document.getElementById('profileMaritalStatus').textContent = marital || 'N/A';
    document.getElementById('profileBirthdate').textContent = birthdate ? new Date(birthdate).toLocaleDateString() : 'N/A';
    document.getElementById('profilePlaceOfBirth').textContent = placeOfBirth || 'N/A';
    document.getElementById('profileUsernameField').textContent = username || 'N/A';
    document.getElementById('profileAdded').textContent = formatFriendlyDateTime(added);
    document.getElementById('profileAddress').textContent = brgy + ', ' + mun + ', ' + prov + (region ? ' (' + region + ')' : '');

    const plainPass = data.plain_password || '';
    const profilePasswordEl = document.getElementById('profilePassword');
    if (plainPass) {
        profilePasswordEl.innerHTML =
            '<code class="pw-cell" data-pw="' + escapeHtml(plainPass) + '">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code> ' +
            '<button type="button" class="btn btn-sm btn-outline-secondary pw-toggle" title="Show password"><i class="fas fa-eye"></i></button> ' +
            '<button type="button" class="btn btn-sm btn-outline-secondary pw-copy" data-pw="' + escapeHtml(plainPass) + '" title="Copy password"><i class="fas fa-copy"></i></button>';
    } else {
        profilePasswordEl.innerHTML = '<span class="text-muted small"><i class="fas fa-lock"></i> Legacy &mdash; not retrievable</span>';
    }

    const assigned = data.assigned_municipalities || [];
    const assignedEl = document.getElementById('profileAssignedMunicipalities');
    if (assigned.length) {
        assignedEl.innerHTML = assigned.map(a =>
            '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle me-1 mb-1">' + escapeHtml(a.municipality) + ' (' + escapeHtml(a.province) + ')</span>'
        ).join('');
    } else {
        assignedEl.innerHTML = '<span class="text-muted"><i class="fas fa-triangle-exclamation text-warning"></i> No municipalities assigned yet</span>';
    }

    new AppModal(document.getElementById('profileModal')).show();
}

function openDeleteConfirmation() {
    const profileModalEl = document.getElementById('profileModal');
    const deleteModalEl = document.getElementById('deleteConfirmationModal');
    const nameEl = document.getElementById('deleteTechnicianName');
    const confirmButton = document.getElementById('confirmDeleteButton');
    const deleteForm = document.getElementById('profileDeleteForm');

    if (!profileModalEl || !deleteModalEl || !deleteForm) return;

    nameEl.textContent = currentTechnicianData?.full_name || 'this technician';
    confirmButton.onclick = () => deleteForm.submit();

    const profileModal = AppModal.getInstance(profileModalEl);
    if (profileModal) {
        profileModalEl.addEventListener('modal:hidden', function showDeleteModal() {
            profileModalEl.removeEventListener('modal:hidden', showDeleteModal);
            AppModal.getOrCreateInstance(deleteModalEl).show();
        });
        profileModal.hide();
    } else {
        AppModal.getOrCreateInstance(deleteModalEl).show();
    }
}

function editFromProfile() {
    if (!currentTechnicianData) return;
    const dataForEdit = currentTechnicianData;
    const profileModalEl = document.getElementById('profileModal');
    const profileModal = AppModal.getInstance(profileModalEl);

    if (profileModal) {
        profileModalEl.addEventListener('modal:hidden', function handler() {
            profileModalEl.removeEventListener('modal:hidden', handler);
            openEdit(dataForEdit);
        });
        profileModal.hide();
    } else {
        openEdit(dataForEdit);
    }
}

function viewBeneficiariesFromProfile() {
    if (!currentTechnicianData || !currentTechnicianData.technician_id) return;
    window.location.href = 'farmers.php?technician_id=' + encodeURIComponent(currentTechnicianData.technician_id);
}

document.addEventListener('input', function(e) {
    if (e.target.name === 'contact_number' || e.target.id === 'e_contact_number') {
        e.target.value = e.target.value.replace(/[^0-9]/g, '');
        if (e.target.value.length > 11) e.target.value = e.target.value.slice(0, 11);
    }
    if (e.target.id === 'new_username' || e.target.id === 'e_username') {
        e.target.value = e.target.value.replace(/[^a-zA-Z0-9\.\@\+\-_]/g, '');
        e.target.classList.remove('is-invalid');
    }
});

document.addEventListener('click', function(e) {
    const toggle = e.target.closest('.pw-toggle');
    if (toggle) {
        e.stopPropagation();
        const scope = toggle.closest('.row, .d-flex, .form-control, .pw-block') || toggle.parentElement;
        const cell = scope ? scope.querySelector('.pw-cell') : null;
        if (!cell) return;
        const icon = toggle.querySelector('i');
        const hidden = cell.textContent === '••••••••';
        cell.textContent = hidden ? cell.dataset.pw : '••••••••';
        icon.className = hidden ? 'fas fa-eye-slash' : 'fas fa-eye';
        toggle.title = hidden ? 'Hide password' : 'Show password';
        return;
    }

    const copyBtn = e.target.closest('.pw-copy');
    if (copyBtn) {
        e.stopPropagation();
        const pw = copyBtn.dataset.pw;
        const done = () => showToast('success', 'Password copied to clipboard.');
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(pw).then(done).catch(() => fallbackCopy(pw, done));
        } else {
            fallbackCopy(pw, done);
        }
    }
});

function fallbackCopy(text, cb) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); cb(); }
    catch (err) { showToast('error', 'Could not copy automatically.'); }
    document.body.removeChild(ta);
}

document.addEventListener('submit', function(e) {
    const form = e.target;

    if (form.id === 'addTechnicianForm' || form.id === 'editTechnicianForm') {
        let phoneField = form.querySelector('input[name="contact_number"]');
        let phone = phoneField.value.replace(/[^0-9]/g, '');
        if (phone && !/^09\d{9}$/.test(phone)) {
            showToast('warning', 'Please enter a valid Philippine mobile number.', 7000, 'Invalid Contact Number', 'Format: 09xxxxxxxxx (11 digits).');
            phoneField.classList.add('is-invalid');
            e.preventDefault(); return false;
        }

        const checkedMuni = form.querySelectorAll('input[name="assigned_municipalities[]"]');
        if (checkedMuni.length === 0) {
            showToast('warning', 'Please assign at least one municipality (coverage area) to this technician.', 7000, 'Assigned Municipality Required',
                      'Pick from the list below, up to ' + MAX_ASSIGNED_MUNICIPALITIES + ' municipalities.');
            showMuniRequiredError(form.id === 'addTechnicianForm' ? 'add' : 'e');
            e.preventDefault(); return false;
        }
        if (checkedMuni.length > MAX_ASSIGNED_MUNICIPALITIES) {
            showToast('warning', 'A technician can be assigned to a maximum of ' + MAX_ASSIGNED_MUNICIPALITIES + ' municipalities.', 7000, 'Too Many Municipalities');
            e.preventDefault(); return false;
        }
    }
});


function showToast(type, message, autoHideMs, customTitle, hint) {
    const container = document.getElementById('toastContainer');
    if (!container) return;

    const variants = {
        success: { cls: 'toast-success', icon: 'fa-circle-check',          title: 'Success' },
        error:   { cls: 'toast-error',   icon: 'fa-circle-exclamation',    title: 'Error' },
        warning: { cls: 'toast-warning', icon: 'fa-triangle-exclamation',  title: 'Missing Information' }
    };
    const v = variants[type] || variants.error;

    const toast = document.createElement('div');
    toast.className = 'toast-notification ' + v.cls;
    toast.setAttribute('role', type === 'error' || type === 'warning' ? 'alert' : 'status');

    toast.innerHTML =
        '<i class="fas ' + v.icon + ' toast-icon"></i>' +
        '<div class="toast-body"><span class="toast-title">' + (customTitle || v.title) + '</span>' + message +
        (hint ? '<span class="toast-hint">' + hint + '</span>' : '') + '</div>' +
        '<button type="button" class="toast-close" aria-label="Close">&times;</button>';

    container.appendChild(toast);

    const removeToast = () => {
        toast.classList.add('toast-hide');
        setTimeout(() => toast.remove(), 300);
    };

    toast.querySelector('.toast-close').addEventListener('click', removeToast);

    if (autoHideMs !== 0) {
        setTimeout(removeToast, autoHideMs || 6000);
    }
}

document.addEventListener('DOMContentLoaded', function() {
    <?php if ($success_message): ?>
        showToast('success', <?= json_encode($success_message) ?>);
    <?php endif; ?>

    <?php if ($error_message): ?>
        showToast(<?= json_encode($error_type === 'warning' ? 'warning' : 'error') ?>, <?= json_encode($error_message) ?>, 7000<?= $error_type === 'warning' ? ", 'Assigned Municipality Required'" : '' ?>);
    <?php endif; ?>
});
</script>

</body>
</html>
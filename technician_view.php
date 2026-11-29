<?php
session_start();
require_once './database/db_connect.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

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
        if ($prov === '' || $muni === '') {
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

if (isset($_POST['add'])) {
    $first_name      = mb_substr(trim($_POST['first_name'] ?? ''), 0, 100);
    $middle_name     = mb_substr(trim($_POST['middle_name'] ?? ''), 0, 100);
    $last_name       = mb_substr(trim($_POST['last_name'] ?? ''), 0, 100);
    $suffix          = mb_substr(trim($_POST['suffix'] ?? ''), 0, 20);
    $birthdate       = trim($_POST['birthdate'] ?? '');
    $place_of_birth  = mb_substr(trim($_POST['place_of_birth'] ?? ''), 0, 150);
    $pwd             = trim($_POST['pwd'] ?? 'No');
    $indigenous      = trim($_POST['indigenous'] ?? 'No');
    $username        = trim($_POST['username'] ?? '');
    $raw_password    = $_POST['password'] ?? '';
    $contact_number  = trim($_POST['contact_number'] ?? '');
    $gender          = trim($_POST['gender'] ?? '');
    $marital_status  = trim($_POST['marital_status'] ?? '');
    $region          = mb_substr(trim($_POST['region'] ?? ''), 0, 100);
    $province        = mb_substr(trim($_POST['province'] ?? ''), 0, 100);
    $municipality    = mb_substr(trim($_POST['municipality'] ?? ''), 0, 100);
    $barangay        = mb_substr(trim($_POST['barangay'] ?? ''), 0, 100);

    if (!in_array($pwd, ['Yes', 'No'], true)) {
        $pwd = 'No';
    }
    if (!in_array($indigenous, ['Yes', 'No'], true)) {
        $indigenous = 'No';
    }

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
        $_SESSION['error_message'] = "Please select at least one assigned municipality.";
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
            (full_name, first_name, middle_name, last_name, suffix, birthdate, place_of_birth, pwd, indigenous,
             username, password, plain_password, contact_number, gender, marital_status, region, province, municipality, barangay, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            $full_name_tech, $first_name, $middle_name, $last_name, $suffix, $birthdate, $place_of_birth, $pwd, $indigenous,
            $username, $password, $raw_password, $contact_number, $gender, $marital_status, $region, $province, $municipality, $barangay
        ]);

        $new_technician_id = (int)$pdo->lastInsertId();
        saveAssignedMunicipalities($pdo, $new_technician_id, $assigned_pairs);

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
    $pwd               = trim($_POST['pwd'] ?? '');
    $indigenous        = trim($_POST['indigenous'] ?? '');
    $username          = trim($_POST['username'] ?? '');
    $new_password      = $_POST['password'] ?? '';
    $current_password = $_POST['current_password'] ?? '';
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
    if (empty($assigned_pairs)) {
        $_SESSION['error_message'] = "Please select at least one assigned municipality.";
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
        if ($new_password !== '') {
            $new_plain_password = $new_password;
        } else {
            $cur_plain = $pdo->prepare("SELECT plain_password FROM technicians WHERE technician_id = ?");
            $cur_plain->execute([$id]);
            $new_plain_password = $cur_plain->fetchColumn() ?: null;
        }
        $stmt = $pdo->prepare("UPDATE technicians 
            SET full_name=?, first_name=?, middle_name=?, last_name=?, suffix=?, birthdate=?, place_of_birth=?, pwd=?, indigenous=?,
                username=?, password=?, plain_password=?, contact_number=?, gender=?, marital_status=?, region=?, province=?, municipality=?, barangay=? 
            WHERE technician_id=?");
        $stmt->execute([
            $full_name_tech, $first_name, $middle_name, $last_name, $suffix, $birthdate, $place_of_birth, $pwd, $indigenous,
            $username, $password, $new_plain_password, $contact_number, $gender, $marital_status, $region, $province, $municipality, $barangay, $id
        ]);

        saveAssignedMunicipalities($pdo, $id, $assigned_pairs);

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

                $pdo->beginTransaction();

                try {
    $unassign = $pdo->prepare("UPDATE farmers SET technician_id = NULL WHERE technician_id = ?");
    $unassign->execute([$id]);
} catch (PDOException $e) {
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
unset($_SESSION['success_message'], $_SESSION['error_message']);

$selected_region        = trim($_GET['region'] ?? '');
$selected_province     = trim($_GET['province'] ?? '');
$selected_municipality = trim($_GET['municipality'] ?? '');
$selected_barangay      = trim($_GET['barangay'] ?? '');
$search_query           = trim($_GET['search'] ?? '');

$provinceList = ['Aklan', 'Antique', 'Capiz', 'Guimaras', 'Iloilo', 'Negros Occidental'];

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
    <link rel="preconnect" href="https://psgc.gitlab.io" crossorigin>
    <link rel="dns-prefetch" href="https://psgc.gitlab.io">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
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
            <button class="add-btn" data-bs-toggle="modal" data-bs-target="#addTechnicianModal">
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
            <button class="filter-toggle-btn" type="button" data-bs-toggle="collapse" data-bs-target="#locationFilterCollapse"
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
                        <th width="28%"><i class="fas fa-user me-1"></i> Technician Name</th>
                        <th width="24%"><i class="fas fa-map-marker-alt me-1"></i> Address</th>
                        <th width="28%"><i class="fas fa-diagram-project me-1"></i> Assigned Municipalities</th>
                        <th width="20%"><i class="fas fa-phone me-1"></i> Contact</th>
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
        <?= htmlspecialchars($row['full_name']) ?>
    </span>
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
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="4" class="text-center py-5">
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
<div class="modal fade" id="addTechnicianModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background: linear-gradient(135deg, #1b4332, #2d6a4f); color: white;">
                <h5 class="modal-title"><i class="fas fa-user-plus"></i> Add New Technician</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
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
                                <option value="Other">Other</option>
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
                        <div class="col-md-6">
                            <label class="form-label">PWD</label>
                            <select name="pwd" class="form-select">
                                <option value="No">No</option>
                                <option value="Yes">Yes</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Indigenous Peoples</label>
                            <select name="indigenous" class="form-select">
                                <option value="No">No</option>
                                <option value="Yes">Yes</option>
                            </select>
                        </div>
                    </div>

                    <div class="section-divider">
                        <h6 class="text-success mb-2"><i class="fas fa-map-marked-alt"></i> Assigned Municipalities <span class="text-danger">*</span></h6>
                        <p class="text-muted small mb-3">Select every municipality this technician will handle. Beneficiaries registered in these municipalities will be automatically assigned to this technician, regardless of the technician's own address above.</p>
                        <div class="assigned-muni-multiselect" id="assignedMuniWidget_add" data-prefix="add">
                            <div class="muni-chips" id="assignedMuniChips_add"></div>
                            <div class="muni-search-wrap">
                                <i class="fas fa-search"></i>
                                <input type="text" class="form-control muni-search-input" id="assignedMuniSearch_add"
                                       data-prefix="add" placeholder="Type a municipality name to search..." autocomplete="off">
                                <div class="muni-dropdown" id="assignedMuniDropdown_add"></div>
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
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="add" class="add-btn" id="addTechnicianBtn">
                        <i class="fas fa-save"></i> Save Technician
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Technician Modal -->
<div class="modal fade" id="editTechnicianModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-edit"></i> Edit Technician</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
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
                                <option value="Other">Other</option>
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
                        <div class="col-md-6">
                            <label class="form-label">PWD</label>
                            <select name="pwd" id="e_pwd" class="form-select">
                                <option value="No">No</option>
                                <option value="Yes">Yes</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Indigenous Peoples</label>
                            <select name="indigenous" id="e_indigenous" class="form-select">
                                <option value="No">No</option>
                                <option value="Yes">Yes</option>
                            </select>
                        </div>
                    </div>

                    <div class="section-divider">
                        <h6 class="text-primary mb-2"><i class="fas fa-map-marked-alt"></i> Assigned Municipalities <span class="text-danger">*</span></h6>
                        <p class="text-muted small mb-3">Select every municipality this technician will handle. Beneficiaries registered in these municipalities will be automatically assigned to this technician, regardless of the technician's own address above.</p>
                        <div class="assigned-muni-multiselect" id="assignedMuniWidget_e" data-prefix="e">
                            <div class="muni-chips" id="assignedMuniChips_e"></div>
                            <div class="muni-search-wrap">
                                <i class="fas fa-search"></i>
                                <input type="text" class="form-control muni-search-input" id="assignedMuniSearch_e"
                                       data-prefix="e" placeholder="Type a municipality name to search..." autocomplete="off">
                                <div class="muni-dropdown" id="assignedMuniDropdown_e"></div>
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
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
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
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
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
                                <label class="fw-bold">Email:</label>
                                <div id="profileEmail" class="form-control bg-light"></div>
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
                            <div class="col-md-4">
                                <label class="fw-bold">Date Added:</label>
                                <div id="profileAdded" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="fw-bold">PWD:</label>
                                <div id="profilePWD" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="fw-bold">Indigenous:</label>
                                <div id="profileIndigenous" class="form-control bg-light"></div>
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
                <form method="POST" id="profileDeleteForm" style="display:inline;" onsubmit="return confirm('Delete this technician? This cannot be undone.');">
                    <input type="hidden" name="id" id="profileDeleteId">
                    <button type="submit" name="delete" class="btn btn-danger"><i class="fas fa-trash"></i> Delete</button>
                </form>
                <button type="button" class="btn btn-primary" onclick="editFromProfile()"><i class="fas fa-edit"></i> Edit</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
const region6Data = {
    "Aklan": {
        "Altavas": ["Buenavista", "Linayuan", "Malabor", "Poblacion", "Rumantiao"],
        "Banga": ["Antique", "Banga", "Jambu-an", "Linabuan Norte", "Lubigan", "Poblacion"],
        "Bora": ["Aranas", "Bora", "Tulingon"],
        "Buruanga": ["Hadji Butag", "Igbobong", "Poblacion", "Tinonglet", "Tugbong"],
        "Kalibo": ["Andagao", "Estancia", "Faraon", "Mabilog", "Maloctoc", "Nalamsan", "Poblacion"],
        "Lezo": ["Bagauan", "Bongbong", "Rizal"],
        "Libacao": ["Bulan-Bulan", "Guinbaliw", "Lantigi", "Poblacion"],
        "Madalag": ["Alimodian", "Bita", "Cutcut", "Poblacion"],
        "Makato": ["Aliporan", "Caticlan", "Poblacion"],
        "Malinao": ["Alimbo", "Dampulan", "Poblacion"],
        "Nabas": ["Agbading", "Buenavista", "Caticlan", "Poblacion"],
        "New Washington": ["Claveria", "Poblacion", "Timpias"],
        "Numancia": ["Alimodian", "Poblacion"],
        "Tangalan": ["Bola", "Poblacion"]
    },
    "Antique": {
        "Anini-y": ["Anini-y", "Basay", "Sampalan"],
        "Barbaza": ["Bato-bato", "Concepcion", "Poblacion"],
        "Belison": ["Belison", "Poblacion"],
        "Caluya": ["Balogo", "Guinaad", "Poblacion"],
        "Culasi": ["Agutay", "Malacañang", "Manlabo", "Poblacion"],
        "Hamtic": ["Bulan-bulan", "Guinlapao", "Poblacion"],
        "Laua-an": ["Buenavista", "Laua-an"],
        "Libertad": ["Banga", "Poblacion"],
        "Pandora": ["Pandora", "Poblacion"],
        "Patnongon": ["Guban", "Patnongon"],
        "San Jose": ["Agdahon", "Barangay 1", "Barangay 2", "Poblacion", "Tiglawigan"],
        "San Remigio": ["Barangay 1", "Barrio Bato", "Poblacion"],
        "Sebaste": ["Abong", "Sebaste"],
        "Sibalom": ["Ago", "Egaña", "Poblacion"],
        "Tibiao": ["Catmon", "Tibiao"],
        "Valderrama": ["Valderrama", "Poblacion"]
    },
    "Capiz": {
        "Cuartero": ["Agdahon", "Cuartero"],
        "Dao": ["Agdahan", "Dao"],
        "Dumalag": ["Dumalag", "Poblacion"],
        "Dumarao": ["Dumarao", "Poblacion"],
        "Ivisan": ["Ivisan", "Poblacion"],
        "Jamindan": ["Agdahan", "Jamindan"],
        "Maayon": ["Maayon", "Poblacion"],
        "Mambusao": ["Mambusao", "Poblacion"],
        "Panay": ["Panay", "Poblacion"],
        "Panitan": ["Panitan", "Poblacion"],
        "Pilar": ["Pilar", "Poblacion"],
        "Pontevedra": ["Pontevedra", "Poblacion"],
        "President Roxas": ["President Roxas", "Poblacion"],
        "Roxas City": ["Barangay 1", "Barangay 2", "Barangay 3", "Lanot", "Poblacion"],
        "Sapi-an": ["Sapi-an", "Poblacion"],
        "Sigma": ["Mangoso", "Sigma", "Poblacion"],
        "Tapaz": ["Tapaz", "Poblacion"]
    },
    "Guimaras": {
        "Buenavista": ["Alaguisoc", "Buenavista", "Cabugan"],
        "Jordan": ["Alaguisoc", "Jordan", "Poblacion"],
        "Nueva Valencia": ["Alaguisoc", "Nueva Valencia"],
        "San Lorenzo": ["San Lorenzo", "Poblacion"],
        "Sibunag": ["Sibunag", "Poblacion"]
    },
    "Iloilo": {
        "Iloilo City": ["Barangay 1", "Barangay 2", "Barangay 3", "Jaro", "Mandurriao", "Molo"],
        "Ajuy": ["Ajuy", "Barangay 1", "Barangay 2"],
        "Alimodian": ["Alimodian", "Barangay 1"],
        "Barotac Nuevo": ["Barotac Nuevo", "Poblacion"],
        "Barotac Viejo": ["Barotac Viejo", "Bugnay", "Poblacion"],
        "Batad": ["Batad", "Poblacion"],
        "Bingawan": ["Bingawan", "Poblacion"],
        "Cabatuan": ["Cabatuan", "Poblacion"],
        "Calinog": ["Calinog", "Poblacion"],
        "Dueñas": ["Dueñas", "Poblacion"],
        "Dumangas": ["Dumangas", "Poblacion"],
        "Estancia": ["Estancia", "Poblacion"],
        "Guimbal": ["Guimbal", "Poblacion"],
        "Janiuay": ["Janiuay", "Poblacion"],
        "Lambunao": ["Lambunao", "Poblacion", "Poblacion Ilawod"],
        "Leganes": ["Leganes", "Poblacion"],
        "Leon": ["Bucari", "Leon", "Poblacion"],
        "Miagao": ["Miagao", "Barangay 1", "Barangay 2"],
        "New Lucena": ["New Lucena", "Poblacion"],
        "Oton": ["Oton", "Poblacion"],
        "Passi City": ["Aglalana", "Poblacion"],
        "Pavia": ["Pavia", "Poblacion"],
        "Pototan": ["Pototan", "Poblacion"],
        "San Enrique": ["San Enrique", "Poblacion"],
        "San Joaquin": ["San Joaquin", "Poblacion"],
        "San Miguel": ["San Miguel", "Poblacion"],
        "Santa Barbara": ["Santa Barbara", "Poblacion"],
        "Tigbauan": ["Tigbauan", "Poblacion"],
        "Tubungan": ["Tubungan", "Poblacion"],
        "Zarraga": ["Zarraga", "Poblacion"]
    },
    "Negros Occidental": {
        "Bacolod City": ["Barangay 1", "Barangay 2", "Barangay 3", "Mansilingan", "Sum-ag", "Villamonte"],
        "Binalbagan": ["Binalbagan", "Poblacion"],
        "Cadiz": ["Cadiz", "Poblacion"],
        "Calatrava": ["Calatrava", "Poblacion"],
        "Candoni": ["Candoni", "Poblacion"],
        "Cauayan": ["Cauayan", "Poblacion"],
        "Enrique B. Magalona": ["Enrique B. Magalona", "Poblacion"],
        "Escalante": ["Escalante", "Poblacion"],
        "Himamaylan": ["Aguisan", "Poblacion"],
        "Hinigaran": ["Hinigaran", "Poblacion"],
        "Hinoba-an": ["Hinoba-an", "Poblacion"],
        "Ilog": ["Ilog", "Poblacion"],
        "Isabel": ["Isabel", "Poblacion"],
        "Kabankalan": ["Barangay 1", "Barangay 2", "Kabankalan Poblacion"],
        "La Carlota": ["La Carlota", "Poblacion"],
        "La Castellana": ["La Castellana", "Poblacion"],
        "Manapla": ["Manapla", "Poblacion"],
        "Moises Padilla": ["Moises Padilla", "Poblacion"],
        "Murcia": ["Murcia", "Poblacion"],
        "Pulupandan": ["Pulupandan", "Poblacion"],
        "Sagay": ["Sagay", "Poblacion"],
        "Salvadore Benedicto": ["Salvadore Benedicto", "Poblacion"],
        "San Carlos": ["San Carlos", "Poblacion"],
        "San Enrique": ["San Enrique", "Poblacion"],
        "Silay City": ["Eustaquio Lopez", "Silay", "Poblacion"],
        "Sipalay": ["Sipalay", "Poblacion"],
        "Talisay": ["Talisay", "Poblacion"],
        "Toboso": ["General Luna", "Toboso", "Poblacion"],
        "Valladolid": ["Valladolid", "Poblacion"],
        "Victorias": ["Victorias", "Poblacion"]
    }
};

const MAX_ASSIGNED_MUNICIPALITIES = 5;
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

function renderAssignedMuniChips(prefix) {
    const chipsEl  = document.getElementById('assignedMuniChips_' + prefix);
    const countEl  = document.getElementById('assignedMuniCount_' + prefix);
    const hiddenEl = document.getElementById('assignedMuniHiddenInputs_' + prefix);
    const limitEl  = document.getElementById('assignedMuniLimitNote_' + prefix);
    const searchInput = document.getElementById('assignedMuniSearch_' + prefix);
    if (!chipsEl || !hiddenEl) return;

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
    const groups = [];

    Object.keys(region6Data).forEach(prov => {
        const provinceMatches = q === '' || prov.toLowerCase().includes(q);
        const municipalities = Object.keys(region6Data[prov]).filter(mun => {
            const value = prov + '||' + mun;
            if (selections.has(value)) return false;
            if (q === '') return true;
            return provinceMatches || mun.toLowerCase().includes(q);
        });
        if (municipalities.length > 0) {
            groups.push({ province: prov, municipalities });
        }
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
            html += '<div class="muni-dropdown-group-label">' + escapeHtml(group.province) + '</div>';
            group.municipalities.forEach(mun => {
                const value = group.province + '||' + mun;
                const disabled = isMuniTakenByAnother(prefix, value);
                const takenInfo = ASSIGNED_MUNI_TAKEN[value];
                html +=
                    '<div class="muni-dropdown-item' + (disabled ? ' disabled' : '') + '" data-value="' + value + '" data-prefix="' + prefix + '"' +
                        (disabled ? ' aria-disabled="true"' : '') + '>' +
                        '<span>' + escapeHtml(mun) + '</span>' +
                        (disabled ? '<span class="muni-item-taken">Assigned to ' + escapeHtml(takenInfo.technician_name) + '</span>' : '') +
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
    renderAssignedMuniChips(prefix);
    const searchInput = document.getElementById('assignedMuniSearch_' + prefix);
    if (searchInput) searchInput.value = '';
    const dropdown = document.getElementById('assignedMuniDropdown_' + prefix);
    if (dropdown) { dropdown.classList.remove('show'); dropdown.innerHTML = ''; }
}

function setAssignedMuniSelections(prefix, pairs) {
    assignedMuniSelections[prefix].clear();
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
    getAllRegions().catch(() => {});

    renderAssignedMuniChips('add');
    renderAssignedMuniChips('e');

    const addModalEl = document.getElementById('addTechnicianModal');
    if (addModalEl) {
        addModalEl.addEventListener('show.bs.modal', function() {
            resetAssignedMuniPicker('add');
            document.getElementById('province').innerHTML = '<option value="">-- Select Province --</option>';
            document.getElementById('municipality').innerHTML = '<option value="">-- Select Municipality --</option>';
            document.getElementById('barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
            populateAddressRegionSelect(document.getElementById('region'), undefined, 'region_help_add');
        });
    }
});

const PSGC_API_BASE = 'https://psgc.gitlab.io/api/';

const psgcCache = {
    regions: null,          
    provincesByRegion: {},  
    municipalities: {},     
    barangays: {}           
};

const PSGC_STORAGE_PREFIX = 'psgc_cache_v1_';
const PSGC_STORAGE_TTL_MS = 30 * 24 * 60 * 60 * 1000;

function psgcStorageGet(key) {
    try {
        const raw = localStorage.getItem(PSGC_STORAGE_PREFIX + key);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed.ts !== 'number' || (Date.now() - parsed.ts) > PSGC_STORAGE_TTL_MS) return null;
        return parsed.data;
    } catch (e) {
        return null; 
    }
}

function psgcStorageSet(key, data) {
    try {
        localStorage.setItem(PSGC_STORAGE_PREFIX + key, JSON.stringify({ ts: Date.now(), data }));
    } catch (e) {
        
    }
}

async function psgcFetch(path) {
    const res = await fetch(PSGC_API_BASE + path);
    if (!res.ok) throw new Error('PSGC API request failed: ' + path);
    return res.json();
}

async function getAllRegions() {
    if (psgcCache.regions) return psgcCache.regions;

    const cached = psgcStorageGet('regions');
    if (cached) {
        psgcCache.regions = cached;
        return cached;
    }

    const regions = await psgcFetch('regions/');
    const list = regions.map(r => ({ name: r.name, code: r.code })).sort((a, b) => a.name.localeCompare(b.name));
    psgcCache.regions = list;
    psgcStorageSet('regions', list);
    return list;
}

async function getProvincesForRegion(regionCode, regionName) {
    if (psgcCache.provincesByRegion[regionCode]) return psgcCache.provincesByRegion[regionCode];

    const cached = psgcStorageGet('provinces_' + regionCode);
    if (cached) {
        psgcCache.provincesByRegion[regionCode] = cached;
        return cached;
    }

    const data = await psgcFetch(`regions/${regionCode}/provinces/`);
    let list;
    if (Array.isArray(data) && data.length > 0) {
        list = data.map(p => ({ name: p.name, code: p.code, isRegion: false })).sort((a, b) => a.name.localeCompare(b.name));
    } else {
        list = [{ name: regionName, code: regionCode, isRegion: true }];
    }
    psgcCache.provincesByRegion[regionCode] = list;
    psgcStorageSet('provinces_' + regionCode, list);
    return list;
}

async function getMunicipalitiesForProvince(code, isRegion) {
    if (psgcCache.municipalities[code]) return psgcCache.municipalities[code];

    const cached = psgcStorageGet('muni_' + code);
    if (cached) {
        psgcCache.municipalities[code] = cached;
        return cached;
    }

    const path = isRegion
        ? `regions/${code}/cities-municipalities/`
        : `provinces/${code}/cities-municipalities/`;
    const data = await psgcFetch(path);
    const list = data.map(m => ({ name: m.name, code: m.code })).sort((a, b) => a.name.localeCompare(b.name));
    psgcCache.municipalities[code] = list;
    psgcStorageSet('muni_' + code, list);
    return list;
}

async function getBarangaysForMunicipality(code) {
    if (psgcCache.barangays[code]) return psgcCache.barangays[code];

    const cached = psgcStorageGet('brgy_' + code);
    if (cached) {
        psgcCache.barangays[code] = cached;
        return cached;
    }

    const data = await psgcFetch(`cities-municipalities/${code}/barangays/`);
    const list = data.map(b => b.name).sort((a, b) => a.localeCompare(b));
    psgcCache.barangays[code] = list;
    psgcStorageSet('brgy_' + code, list);
    return list;
}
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

async function populateAddressRegionSelect(selectEl, keepValue, helpElId) {
    const helpEl = helpElId ? document.getElementById(helpElId) : null;
    const originalValue = keepValue !== undefined ? keepValue : selectEl.value;

    selectEl.disabled = true;
    if (helpEl) helpEl.textContent = 'Loading regions\u2026';

    try {
        const regions = await getAllRegions();
        selectEl.innerHTML = '<option value="">-- Select Region --</option>';
        regions.forEach(r => {
            const opt = document.createElement('option');
            opt.value = r.name;
            opt.dataset.code = r.code;
            opt.textContent = r.name;
            selectEl.appendChild(opt);
        });
        selectWithFallback(selectEl, originalValue);
        if (helpEl) helpEl.textContent = '';
    } catch (e) {
        console.error('Failed to load regions from PSGC API', e);
        if (helpEl) helpEl.textContent = 'Could not load the region list. Please check your internet connection and try again.';
    } finally {
        selectEl.disabled = false;
    }
}

async function populateAddressProvinceSelect(regionSelectEl, provinceSelectEl, keepValue) {
    const regionOpt = regionSelectEl.selectedOptions[0];
    provinceSelectEl.innerHTML = '<option value="">-- Select Province --</option>';
    if (!regionOpt || !regionOpt.dataset.code) return;

    provinceSelectEl.disabled = true;
    provinceSelectEl.innerHTML = '<option value="">Loading\u2026</option>';
    try {
        const provinces = await getProvincesForRegion(regionOpt.dataset.code, regionOpt.value);
        provinceSelectEl.innerHTML = '<option value="">-- Select Province --</option>';
        provinces.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.name;
            opt.dataset.code = p.code;
            opt.dataset.isregion = p.isRegion ? 'true' : 'false';
            opt.textContent = p.name;
            provinceSelectEl.appendChild(opt);
        });
        selectWithFallback(provinceSelectEl, keepValue);
    } catch (e) {
        console.error('Failed to load provinces from PSGC API', e);
        provinceSelectEl.innerHTML = '<option value="">-- Unable to load provinces --</option>';
    } finally {
        provinceSelectEl.disabled = false;
    }
}

async function populateAddressMunicipalitySelect(provinceSelectEl, municipalitySelectEl, keepValue) {
    const provinceOpt = provinceSelectEl.selectedOptions[0];
    municipalitySelectEl.innerHTML = '<option value="">-- Select Municipality --</option>';
    if (!provinceOpt || !provinceOpt.dataset.code) return;

    municipalitySelectEl.disabled = true;
    municipalitySelectEl.innerHTML = '<option value="">Loading\u2026</option>';
    try {
        const municipalities = await getMunicipalitiesForProvince(provinceOpt.dataset.code, provinceOpt.dataset.isregion === 'true');
        municipalitySelectEl.innerHTML = '<option value="">-- Select Municipality --</option>';
        municipalities.forEach(m => {
            const opt = document.createElement('option');
            opt.value = m.name;
            opt.dataset.code = m.code;
            opt.textContent = m.name;
            municipalitySelectEl.appendChild(opt);
        });
        selectWithFallback(municipalitySelectEl, keepValue);
    } catch (e) {
        console.error('Failed to load cities/municipalities from PSGC API', e);
        municipalitySelectEl.innerHTML = '<option value="">-- Unable to load municipalities --</option>';
    } finally {
        municipalitySelectEl.disabled = false;
    }
}

async function populateAddressBarangaySelect(municipalitySelectEl, barangaySelectEl, keepValue) {
    const muniOpt = municipalitySelectEl.selectedOptions[0];
    barangaySelectEl.innerHTML = '<option value="">-- Select Barangay --</option>';
    if (!muniOpt || !muniOpt.dataset.code) return;

    barangaySelectEl.disabled = true;
    barangaySelectEl.innerHTML = '<option value="">Loading\u2026</option>';
    try {
        const barangays = await getBarangaysForMunicipality(muniOpt.dataset.code);
        barangaySelectEl.innerHTML = '<option value="">-- Select Barangay --</option>';
        barangays.forEach(name => {
            const opt = document.createElement('option');
            opt.value = name;
            opt.textContent = name;
            barangaySelectEl.appendChild(opt);
        });
        selectWithFallback(barangaySelectEl, keepValue);
    } catch (e) {
        console.error('Failed to load barangays from PSGC API', e);
        barangaySelectEl.innerHTML = '<option value="">-- Unable to load barangays --</option>';
    } finally {
        barangaySelectEl.disabled = false;
    }
}

/* Add modal */
function loadProvinces() {
    populateAddressProvinceSelect(document.getElementById('region'), document.getElementById('province'));
    document.getElementById('municipality').innerHTML = '<option value="">-- Select Municipality --</option>';
    document.getElementById('barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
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
    populateAddressProvinceSelect(document.getElementById('e_region'), document.getElementById('e_province'));
    document.getElementById('e_municipality').innerHTML = '<option value="">-- Select Municipality --</option>';
    document.getElementById('e_barangay').innerHTML = '<option value="">-- Select Barangay --</option>';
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
    document.getElementById('province_filter').innerHTML = '<option value="">-- Province --</option>';
    document.getElementById('municipality_filter').innerHTML = '<option value="">-- Municipality --</option>';
    document.getElementById('barangay_filter').innerHTML = '<option value="">-- Barangay --</option>';
    document.getElementById('region_filter').form.submit();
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
        filterCollapseEl.addEventListener('show.bs.collapse', () => filterToggleBtn.setAttribute('aria-expanded', 'true'));
        filterCollapseEl.addEventListener('hide.bs.collapse', () => filterToggleBtn.setAttribute('aria-expanded', 'false'));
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
                    alert('Your session has expired. Please log in again to avoid losing this form.');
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
        el.addEventListener('show.bs.modal', startSessionKeepAlive);
        el.addEventListener('hidden.bs.modal', stopSessionKeepAlive);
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
        document.getElementById("e_pwd").value = data.pwd || 'No';
        document.getElementById("e_indigenous").value = data.indigenous || 'No';
        document.getElementById("e_contact_number").value = data.contact_number || '';
        document.getElementById("e_email").value = data.email || '';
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
        const editModal = new bootstrap.Modal(document.getElementById('editTechnicianModal'), { backdrop: 'static', keyboard: false });
        editModal.show();

        await populateAddressRegionSelect(regionSelect, data.region || '', 'region_help_e');
        await populateAddressProvinceSelect(regionSelect, provinceSelect, data.province || '');
        await populateAddressMunicipalitySelect(provinceSelect, municipalitySelect, data.municipality || '');
        await populateAddressBarangaySelect(municipalitySelect, barangaySelect, data.barangay || '');
    } catch (error) {
        console.error('Error opening edit modal:', error);
        alert('Error loading technician data');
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
    const pwd = data.pwd || '';
    const indigenous = data.indigenous || '';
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
    document.getElementById('profileEmail').textContent = data.email || 'N/A';
    document.getElementById('profilePWD').textContent = pwd === 'Yes' ? 'Yes' : 'No';
    document.getElementById('profileIndigenous').textContent = indigenous === 'Yes' ? 'Yes' : 'No';
    document.getElementById('profileAdded').textContent = formatFriendlyDateTime(added);
    document.getElementById('profileAddress').textContent = brgy + ', ' + mun + ', ' + prov + (region ? ' (' + region + ')' : '');

    const assigned = data.assigned_municipalities || [];
    const assignedEl = document.getElementById('profileAssignedMunicipalities');
    if (assigned.length) {
        assignedEl.innerHTML = assigned.map(a =>
            '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle me-1 mb-1">' + a.municipality + ' (' + a.province + ')</span>'
        ).join('');
    } else {
        assignedEl.innerHTML = '<span class="text-muted"><i class="fas fa-triangle-exclamation text-warning"></i> No municipalities assigned yet</span>';
    }

    new bootstrap.Modal(document.getElementById('profileModal')).show();
}

function editFromProfile() {
    if (!currentTechnicianData) return;
    const dataForEdit = currentTechnicianData;
    const profileModalEl = document.getElementById('profileModal');
    const profileModal = bootstrap.Modal.getInstance(profileModalEl);

    if (profileModal) {
        profileModalEl.addEventListener('hidden.bs.modal', function handler() {
            profileModalEl.removeEventListener('hidden.bs.modal', handler);
            openEdit(dataForEdit);
        });
        profileModal.hide();
    } else {
        openEdit(dataForEdit);
    }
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

document.addEventListener('submit', function(e) {
    const form = e.target;

    if (form.id === 'addTechnicianForm' || form.id === 'editTechnicianForm') {
        let phoneField = form.querySelector('input[name="contact_number"]');
        let phone = phoneField.value.replace(/[^0-9]/g, '');
        if (phone && !/^09\d{9}$/.test(phone)) {
            alert('Please enter a valid Philippine mobile number (09xxxxxxxxx)');
            phoneField.classList.add('is-invalid');
            e.preventDefault(); return false;
        }

        const checkedMuni = form.querySelectorAll('input[name="assigned_municipalities[]"]');
        if (checkedMuni.length === 0) {
            alert('Please select at least one assigned municipality (coverage area) for this technician.');
            e.preventDefault(); return false;
        }
        if (checkedMuni.length > MAX_ASSIGNED_MUNICIPALITIES) {
            alert('A technician can be assigned to a maximum of ' + MAX_ASSIGNED_MUNICIPALITIES + ' municipalities.');
            e.preventDefault(); return false;
        }
    }
});


function showToast(type, message, autoHideMs) {
    const container = document.getElementById('toastContainer');
    if (!container) return;

    const toast = document.createElement('div');
    toast.className = 'toast-notification ' + (type === 'success' ? 'toast-success' : 'toast-error');

    const icon = type === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation';
    const title = type === 'success' ? 'Success' : 'Error';

    toast.innerHTML =
        '<i class="fas ' + icon + ' toast-icon"></i>' +
        '<div class="toast-body"><span class="toast-title">' + title + '</span>' + message + '</div>' +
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
        showToast('error', <?= json_encode($error_message) ?>);
    <?php endif; ?>
});
</script>

</body>
</html>
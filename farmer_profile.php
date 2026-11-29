<?php
session_start();
require_once '../database/db_connect.php';
require_once '../database/farm_validation.php';

if (!isset($_SESSION['farmer_id'])) {
    header("Location: farmer_login.php");
    exit();
}

$current_farmer_id = (int)$_SESSION['farmer_id'];
function normalizeProfilePicPath($rawPath) {
    if (empty($rawPath)) {
        return '';
    }
    $path = $rawPath;
    $path = preg_replace('#^(\.\./)+#', '', $path);
    $path = ltrim($path, '/');
    return $path;
}
$profile_update_message = $_SESSION['profile_update_message'] ?? '';
unset($_SESSION['profile_update_message']);
$profile_update_detail = $_SESSION['profile_update_detail'] ?? '';
unset($_SESSION['profile_update_detail']);

$upload_message = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_FILES['profile_picture'])) {
    $upload_dir_fs = __DIR__ . '/../images/farmer_profiles/';

    if (!is_dir($upload_dir_fs)) {
        mkdir($upload_dir_fs, 0777, true);
    }

    $file = $_FILES['profile_picture'];
    $file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];

    if (in_array($file_extension, $allowed_extensions) && $file['error'] == 0 && $file['size'] <= 5 * 1024 * 1024) {
        $new_filename = 'farmer_' . $current_farmer_id . '_' . time() . '.' . $file_extension;
        $upload_path_fs = $upload_dir_fs . $new_filename;

        if (move_uploaded_file($file['tmp_name'], $upload_path_fs)) {
            $bare_path = 'images/farmer_profiles/' . $new_filename;

            $stmt = $pdo->prepare("UPDATE farmers SET profile_picture = ? WHERE farmer_id = ?");
            $stmt->execute([$bare_path, $current_farmer_id]);
            $upload_message = 'success';
        } else {
            $upload_message = 'error';
        }
    } else {
        $upload_message = 'invalid';
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_profile'])) {
    $redirect_message = '';
    try {
        $new_contact = trim($_POST['contact_number'] ?? '');
        $new_civil_status = $_POST['civil_status'] ?? '';
        $new_username = trim($_POST['username'] ?? '');
        $new_password = $_POST['new_password'] ?? '';

        $new_birthdate  = !empty($_POST['birthdate']) ? $_POST['birthdate'] : null;
        $new_pwd        = in_array($_POST['pwd'] ?? '', ['Yes', 'No'], true) ? $_POST['pwd'] : 'No';
        $new_indigenous = in_array($_POST['indigenous'] ?? '', ['Yes', 'No'], true) ? $_POST['indigenous'] : 'No';

        $new_ncfrs_reg_no  = trim($_POST['ncfrs_reg_no'] ?? '');
        $new_ncfrs_reg_no  = $new_ncfrs_reg_no !== '' ? $new_ncfrs_reg_no : null;

        $stmt = $pdo->prepare("SELECT hectares, num_trees FROM farmers WHERE farmer_id = ?");
        $stmt->execute([$current_farmer_id]);
        $cur_farm = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['hectares' => null, 'num_trees' => null];

        if (farmDetailsChanged($_POST['hectares'] ?? '', $_POST['num_trees'] ?? '', $cur_farm['hectares'], $cur_farm['num_trees'])) {
            $farm = validateFarmDetails($_POST['hectares'] ?? '', $_POST['num_trees'] ?? '');
        } else {
            $farm = [
                'ok' => true, 'error' => '', 'max' => null,
                'hectares' => $cur_farm['hectares'] !== null ? (float)$cur_farm['hectares'] : null,
                'trees'    => $cur_farm['num_trees'] !== null ? (int)$cur_farm['num_trees'] : null,
            ];
        }
        $new_hectares = $farm['hectares'];
        $new_trees    = $farm['trees'];

        $contact_clean = preg_replace('/[^0-9]/', '', $new_contact);
        if (!empty($contact_clean) && strlen($contact_clean) != 11) {
            $redirect_message = 'error:invalid_phone';
        } else if (!empty($new_birthdate) && strtotime($new_birthdate) > time()) {
            $redirect_message = 'error:invalid_birthdate';
        } else if (!$farm['ok']) {
            $redirect_message = 'error:farm_details';
            $_SESSION['profile_update_detail'] = $farm['error'];
        } else if (!empty($new_username)) {
            $stmt = $pdo->prepare("SELECT fa.farmer_id FROM farmer_accounts fa 
                WHERE fa.username = ? AND fa.farmer_id != ?");
            $stmt->execute([$new_username, $current_farmer_id]);
            if ($stmt->fetch()) {
                $redirect_message = 'error:username_exists';
            } else {
                $stmt = $pdo->prepare("UPDATE farmers SET 
                    contact_number = ?, civil_status = ?,
                    birthdate = ?, pwd = ?, indigenous = ?,
                    ncfrs_reg_no = ?, hectares = ?, num_trees = ?
                    WHERE farmer_id = ?");
                $stmt->execute([
                    $new_contact, $new_civil_status,
                    $new_birthdate, $new_pwd, $new_indigenous,
                    $new_ncfrs_reg_no, $new_hectares, $new_trees,
                    $current_farmer_id
                ]);
                $stmt = $pdo->prepare("SELECT id FROM farmer_accounts WHERE farmer_id = ?");
                $stmt->execute([$current_farmer_id]);
                $account_exists = $stmt->fetch();

                if ($account_exists) {
                    if (!empty($new_password)) {
                        $hashed = password_hash($new_password, PASSWORD_DEFAULT);
                        $stmt = $pdo->prepare("UPDATE farmer_accounts 
                            SET username = ?, password = ?, plain_password = ? WHERE farmer_id = ?");
                        $stmt->execute([$new_username, $hashed, $new_password, $current_farmer_id]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE farmer_accounts 
                            SET username = ? WHERE farmer_id = ?");
                        $stmt->execute([$new_username, $current_farmer_id]);
                    }
                } else {
                    if (!empty($new_password)) {
                        $hashed = password_hash($new_password, PASSWORD_DEFAULT);
                        $stmt = $pdo->prepare("INSERT INTO farmer_accounts 
                            (farmer_id, username, password, plain_password) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$current_farmer_id, $new_username, $hashed, $new_password]);
                    }
                }

                $redirect_message = 'success';
            }
        } else {
            $stmt = $pdo->prepare("UPDATE farmers SET 
                contact_number = ?, civil_status = ?,
                birthdate = ?, pwd = ?, indigenous = ?,
                ncfrs_reg_no = ?, hectares = ?, num_trees = ?
                WHERE farmer_id = ?");
            $stmt->execute([
                $new_contact, $new_civil_status,
                $new_birthdate, $new_pwd, $new_indigenous,
                $new_ncfrs_reg_no, $new_hectares, $new_trees,
                $current_farmer_id
            ]);

            $redirect_message = 'success';
        }
    } catch (PDOException $e) {
        error_log("Profile update error: " . $e->getMessage());
        $redirect_message = 'error:general';
    }

    $_SESSION['profile_update_message'] = $redirect_message;
    header("Location: farmer_profile.php");
    exit();
}

try {
    $stmt = $pdo->prepare("
        SELECT f.*, fa.username,
            (SELECT MIN(fal.date_distributed) 
             FROM farmer_allocations fal 
             WHERE fal.farmer_id = f.farmer_id) AS auto_date_received
        FROM farmers f 
        LEFT JOIN farmer_accounts fa ON f.farmer_id = fa.farmer_id 
        WHERE f.farmer_id = ?
    ");
    $stmt->execute([$current_farmer_id]);
    $farmer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$farmer) {
        session_destroy();
        header('Location: farmer_login.php');
        exit();
    }

    try {
        $stmt = $pdo->prepare("
            SELECT 
                fa.allocation_id,
                fa.quantity_given,
                fa.date_distributed,
                cs.seedling_name,
                cs.type,
                cs.variety,
                t.full_name as technician_name,
                t.technician_id
            FROM farmer_allocations fa
            JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
            LEFT JOIN technicians t ON fa.technician_id = t.technician_id
            WHERE fa.farmer_id = ?
            ORDER BY fa.date_distributed DESC
            LIMIT 10
        ");
        $stmt->execute([$current_farmer_id]);
        $allocations = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Profile allocations error: " . $e->getMessage());
        $allocations = [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT 
                mr.record_id,
                mr.surviving_seedlings,
                mr.dead_seedlings,
                mr.survival_rate,
                mr.seedling_condition,
                mr.field_notes,
                mr.visit_date,
                mr.uploaded_at,
                cs.seedling_name,
                fa.quantity_given as original_quantity
            FROM monitoring_records mr
            JOIN farmer_allocations fa ON mr.allocation_id = fa.allocation_id
            JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
            WHERE mr.farmer_id = ?
            ORDER BY mr.uploaded_at DESC
            LIMIT 5
        ");
        $stmt->execute([$current_farmer_id]);
        $monitoring_records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Profile monitoring records error: " . $e->getMessage());
        $monitoring_records = [];
    }

} catch (PDOException $e) {
    error_log("Profile error: " . $e->getMessage());
    session_destroy();
    header('Location: farmer_login.php');
    exit();
}

$profile_pic_bare   = normalizeProfilePicPath($farmer['profile_picture'] ?? '');
$profile_pic_web    = $profile_pic_bare !== '' ? '../' . $profile_pic_bare : '';
$profile_pic_exists = $profile_pic_bare !== '' && file_exists(__DIR__ . '/../' . $profile_pic_bare);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile | PCA Coconut Seedlings</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style id="base-styles">
*, *::before, *::after { box-sizing: border-box; }
html { -webkit-text-size-adjust: 100%; }
body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 1rem; font-weight: 400; line-height: 1.5; color: #212529; background-color: #fff; -webkit-tap-highlight-color: transparent; }
[hidden] { display: none !important; }
h1, h2, h3, h4, h5, h6, .h2, .h4 { margin-top: 0; margin-bottom: .5rem; font-weight: 500; line-height: 1.2; }
h1.h2, h2.h2, .h2 { font-size: calc(1.325rem + .9vw); }
h4, .h4 { font-size: calc(1.275rem + .3vw); }
h5 { font-size: 1.25rem; }
h6 { font-size: 1rem; }
@media (min-width: 1200px) { h1.h2, h2.h2, .h2 { font-size: 2rem; } h4, .h4 { font-size: 1.5rem; } }
p { margin-top: 0; margin-bottom: 1rem; }
ul { padding-left: 2rem; margin-top: 0; margin-bottom: 1rem; }
b, strong { font-weight: bolder; }
small, .small { font-size: .875em; }
a { color: #0d6efd; text-decoration: underline; }
a:hover { color: #0a58ca; }
img, svg { vertical-align: middle; }
label { display: inline-block; }
button, input, select, textarea { margin: 0; font-family: inherit; font-size: inherit; line-height: inherit; }
button { border-radius: 0; }
button:focus:not(:focus-visible) { outline: 0; }
button:not(:disabled) { cursor: pointer; }
table { caption-side: bottom; border-collapse: collapse; }
th { text-align: inherit; }
thead, tbody, tr, td, th { border-color: inherit; border-style: solid; border-width: 0; }
.bi { display: inline-block; width: 1em; height: 1em; vertical-align: -.125em; background-color: currentColor; -webkit-mask-repeat: no-repeat; mask-repeat: no-repeat; -webkit-mask-position: center; mask-position: center; -webkit-mask-size: contain; mask-size: contain; -webkit-mask-image: var(--bi); mask-image: var(--bi); }
.bi-list { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M2.5%204h11M2.5%208h11M2.5%2012h11%22/%3E%3C/svg%3E"); }
.bi-x-lg { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M3%203l10%2010M13%203L3%2013%22/%3E%3C/svg%3E"); }
.bi-house-door { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M2%207.5L8%202l6%205.5M3.5%206.5V14h3.5V10h2v4h3.5V6.5%22/%3E%3C/svg%3E"); }
.bi-person-circle { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%228%22%20cy=%228%22%20r=%226.5%22/%3E%3Ccircle%20cx=%228%22%20cy=%226.5%22%20r=%222.2%22/%3E%3Cpath%20d=%22M3.8%2012.6c1-1.7%202.4-2.4%204.2-2.4s3.2.7%204.2%202.4%22/%3E%3C/svg%3E"); }
.bi-box-arrow-right { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M9.5%203H3v10h6.5M7%208h7M11.5%205.5L14%208l-2.5%202.5%22/%3E%3C/svg%3E"); }
.bi-camera { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M1.5%205h3l1-1.8h5L11.5%205h3v8h-13z%22/%3E%3Ccircle%20cx=%228%22%20cy=%228.7%22%20r=%222.4%22/%3E%3C/svg%3E"); }
.bi-camera-video { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%221.5%22%20y=%224.5%22%20width=%229%22%20height=%227%22%20rx=%221.2%22/%3E%3Cpath%20d=%22M10.5%207l4-2v6l-4-2%22/%3E%3C/svg%3E"); }
.bi-cloud-upload { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M4.5%2011.5A3%203%200%200%201%204.3%205.6%204%204%200%200%201%2012%206.2a2.7%202.7%200%200%201%20.3%205.3M8%2014V7.5M5.8%209.5L8%207.3l2.2%202.2%22/%3E%3C/svg%3E"); }
.bi-check-circle { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%228%22%20cy=%228%22%20r=%226.5%22/%3E%3Cpath%20d=%22M5%208.2l2%202L11%206%22/%3E%3C/svg%3E"); }
.bi-exclamation-triangle { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M8%202L14.5%2013.5h-13z%22/%3E%3Cpath%20d=%22M8%206.5v3.2M8%2011.6v.2%22/%3E%3C/svg%3E"); }
.bi-info-circle { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%228%22%20cy=%228%22%20r=%226.5%22/%3E%3Cpath%20d=%22M8%207.2v4M8%204.9v.2%22/%3E%3C/svg%3E"); }
.bi-x-circle { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%228%22%20cy=%228%22%20r=%226.5%22/%3E%3Cpath%20d=%22M5.5%205.5l5%205M10.5%205.5l-5%205%22/%3E%3C/svg%3E"); }
.bi-circle { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%228%22%20cy=%228%22%20r=%226.5%22/%3E%3C/svg%3E"); }
.bi-arrow-repeat { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M13%208a5%205%200%200%200-8.7-3.3L3%206M3%202.5V6h3.5M3%208a5%205%200%200%200%208.7%203.3L13%2010M13%2013.5V10H9.5%22/%3E%3C/svg%3E"); }
.bi-calendar-check { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%222%22%20y=%223%22%20width=%2212%22%20height=%2211%22%20rx=%221.2%22/%3E%3Cpath%20d=%22M2%206.5h12M5%201.5v3M11%201.5v3M5.7%2010.2l1.7%201.6%203-3%22/%3E%3C/svg%3E"); }
.bi-calendar3 { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%222%22%20y=%223%22%20width=%2212%22%20height=%2211%22%20rx=%221.2%22/%3E%3Cpath%20d=%22M2%206.5h12M5%201.5v3M11%201.5v3%22/%3E%3C/svg%3E"); }
.bi-card-checklist { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%221.5%22%20y=%222.5%22%20width=%2213%22%20height=%2211%22%20rx=%221.2%22/%3E%3Cpath%20d=%22M8.5%206h4M8.5%2010h4M3.5%206l.8.8%201.4-1.6M3.5%2010l.8.8%201.4-1.6%22/%3E%3C/svg%3E"); }
.bi-clipboard-data { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%223%22%20y=%222.5%22%20width=%2210%22%20height=%2212%22%20rx=%221.2%22/%3E%3Cpath%20d=%22M6%202.5h4v1.5H6zM6%2012V9M8%2012V7M10%2012v-2%22/%3E%3C/svg%3E"); }
.bi-file-bar-graph { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M4%201.5h5.5L13%205v9.5H4z%22/%3E%3Cpath%20d=%22M9.5%201.5V5H13M6.5%2012v-2M8.5%2012V8M10.5%2012v-1.5%22/%3E%3C/svg%3E"); }
.bi-flower3 { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%228%22%20cy=%228%22%20r=%221.8%22/%3E%3Ccircle%20cx=%228%22%20cy=%224%22%20r=%222%22/%3E%3Ccircle%20cx=%2212%22%20cy=%228%22%20r=%222%22/%3E%3Ccircle%20cx=%228%22%20cy=%2212%22%20r=%222%22/%3E%3Ccircle%20cx=%224%22%20cy=%228%22%20r=%222%22/%3E%3C/svg%3E"); }
.bi-gender-ambiguous { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%227%22%20cy=%229%22%20r=%223.5%22/%3E%3Cpath%20d=%22M9.5%206.5L14%202M10.5%202H14v3.5%22/%3E%3C/svg%3E"); }
.bi-geo-alt { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M8%2014.5S3%209.5%203%206.3a5%205%200%200%201%2010%200C13%209.5%208%2014.5%208%2014.5z%22/%3E%3Ccircle%20cx=%228%22%20cy=%226.3%22%20r=%221.7%22/%3E%3C/svg%3E"); }
.bi-heart { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M8%2013.5S1.8%209.8%201.8%205.8A3.2%203.2%200%200%201%208%204.6a3.2%203.2%200%200%201%206.2%201.2C14.2%209.8%208%2013.5%208%2013.5z%22/%3E%3C/svg%3E"); }
.bi-pencil-square { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M11.5%202.2l2.3%202.3L7%2011.3%204%2012l.7-3zM12%209v4.5H2.5V4H7%22/%3E%3C/svg%3E"); }
.bi-person-badge { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%223%22%20y=%221.5%22%20width=%2210%22%20height=%2213%22%20rx=%221.2%22/%3E%3Ccircle%20cx=%228%22%20cy=%226.3%22%20r=%221.7%22/%3E%3Cpath%20d=%22M5.3%2011.3c.6-1.3%201.5-1.8%202.7-1.8s2.1.5%202.7%201.8M6.5%203.5h3%22/%3E%3C/svg%3E"); }
.bi-person-lines-fill { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%225%22%20cy=%225.5%22%20r=%222%22/%3E%3Cpath%20d=%22M1.5%2012.5c.6-1.8%201.8-2.6%203.5-2.6s2.9.8%203.5%202.6M10%205.5h4.5M10%208.5h4.5M10%2011.5h3%22/%3E%3C/svg%3E"); }
.bi-person-wheelchair { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Ccircle%20cx=%227%22%20cy=%222.8%22%20r=%221.2%22/%3E%3Cpath%20d=%22M7%205v4.5h3.5l1.5%203M7%207h3.5%22/%3E%3Cpath%20d=%22M5.2%208.2A3.8%203.8%200%201%200%209.8%2012.8%22/%3E%3C/svg%3E"); }
.bi-receipt { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M3.5%201.5h9v13l-1.5-1-1.5%201-1.5-1-1.5%201-1.5-1-1.5%201z%22/%3E%3Cpath%20d=%22M5.5%205h5M5.5%208h5%22/%3E%3C/svg%3E"); }
.bi-rulers { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Crect%20x=%221.5%22%20y=%225%22%20width=%2213%22%20height=%226%22%20rx=%221%22/%3E%3Cpath%20d=%22M4%205v2.5M6.5%205v1.7M9%205v2.5M11.5%205v1.7%22/%3E%3C/svg%3E"); }
.bi-seedling { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M8%2014V8M8%208C8%205%206%203.5%203%203.5%203%206.5%205%208%208%208zM8%2010c0-2.5%201.7-4%205-4%200%202.8-2%204-5%204z%22/%3E%3C/svg%3E"); }
.bi-telephone { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M3.5%201.8h2.6l1.2%203-1.6%201.1a8.6%208.6%200%200%200%204.4%204.4l1.1-1.6%203%201.2v2.6c0%20.9-.8%201.6-1.7%201.6A11.2%2011.2%200%200%201%201.9%203.5c0-1%20.8-1.7%201.6-1.7z%22/%3E%3C/svg%3E"); }
.bi-tree { --bi: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22none%22%20stroke=%22%23000%22%20stroke-width=%221.3%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22%3E%3Cpath%20d=%22M8%201.5l4%205H9.8l3%204H3.2l3-4H4zM8%2010.5v4%22/%3E%3C/svg%3E"); }

.container-fluid { width: 100%; padding-right: .75rem; padding-left: .75rem; margin-right: auto; margin-left: auto; }
.row { --gx: 1.5rem; --gy: 0; display: flex; flex-wrap: wrap; margin-top: calc(-1 * var(--gy)); margin-right: calc(-.5 * var(--gx)); margin-left: calc(-.5 * var(--gx)); }
.row > * { flex-shrink: 0; width: 100%; max-width: 100%; padding-right: calc(var(--gx) * .5); padding-left: calc(var(--gx) * .5); margin-top: var(--gy); }
.g-3 { --gx: 1rem; --gy: 1rem; }
.g-4 { --gx: 1.5rem; --gy: 1.5rem; }
.col-12 { flex: 0 0 auto; width: 100%; }
@media (min-width: 768px) {
    .col-md-3 { flex: 0 0 auto; width: 25%; }
    .col-md-6 { flex: 0 0 auto; width: 50%; }
    .col-md-8 { flex: 0 0 auto; width: 66.66666667%; }
    .col-md-9 { flex: 0 0 auto; width: 75%; }
    .text-md-start { text-align: left !important; }
}

.nav { display: flex; flex-wrap: wrap; padding-left: 0; margin-bottom: 0; list-style: none; }
.nav-link { display: block; padding: .5rem 1rem; color: #0d6efd; text-decoration: none; }
.flex-column { flex-direction: column !important; }

.d-block { display: block !important; }
.d-flex { display: flex !important; }
@media (min-width: 992px) {
    .d-lg-none { display: none !important; }
    .d-lg-block { display: block !important; }
}
.position-fixed { position: fixed !important; }
.position-absolute { position: absolute !important; }
.position-sticky { position: sticky !important; top: 0; z-index: 1020; }
.align-items-center { align-items: center !important; }
.flex-grow-1 { flex-grow: 1 !important; }
.h-100 { height: 100% !important; }
.mx-auto { margin-right: auto !important; margin-left: auto !important; }
.mt-auto { margin-top: auto !important; }
.mt-4 { margin-top: 1.5rem !important; }
.mb-0 { margin-bottom: 0 !important; }
.mb-1 { margin-bottom: .25rem !important; }
.mb-3 { margin-bottom: 1rem !important; }
.mb-5 { margin-bottom: 3rem !important; }
.me-1 { margin-right: .25rem !important; }
.me-2 { margin-right: .5rem !important; }
.me-3 { margin-right: 1rem !important; }
.px-0 { padding-right: 0 !important; padding-left: 0 !important; }
.px-4 { padding-right: 1.5rem !important; padding-left: 1.5rem !important; }
.pt-5 { padding-top: 3rem !important; }
.pb-4 { padding-bottom: 1.5rem !important; }
.lh-1 { line-height: 1 !important; }
.fw-semibold { font-weight: 600 !important; }
.fw-bold { font-weight: 700 !important; }
.text-center { text-align: center !important; }
.text-white { color: #fff !important; }
.text-white-50 { color: rgba(255, 255, 255, .5) !important; }
.text-muted { color: #6c757d !important; }
.text-success { color: #198754 !important; }
.text-danger { color: #dc3545 !important; }
.border-bottom { border-bottom: 1px solid #dee2e6 !important; }
.border-dark-subtle { border-color: #adb5bd !important; }
.img-fluid { max-width: 100%; height: auto; }

.form-text { margin-top: .25rem; font-size: .875em; color: #6c757d; }
.invalid-feedback { display: none; width: 100%; margin-top: .25rem; font-size: .875em; color: #dc3545; }
.is-invalid ~ .invalid-feedback { display: block; }
.alert-dismissible { padding-right: 3rem; }
.alert-dismissible .btn-close { position: absolute; top: 0; right: 0; z-index: 2; padding: 1.25rem 1rem; }

.alert { position: relative; padding: 1rem; margin-bottom: 1rem; border: 1px solid transparent; border-radius: .375rem; }
.alert-success { color: #0f5132; background-color: #d1e7dd; border-color: #badbcc; }
.alert-danger { color: #58151c; background-color: #f8d7da; border-color: #f1aeb5; }
.alert-warning { color: #664d03; background-color: #fff3cd; border-color: #ffecb5; }
.alert-info { color: #055160; background-color: #cff4fc; border-color: #b6effb; }
.alert-secondary { color: #41464b; background-color: #e2e3e5; border-color: #d3d6d8; }

.form-label { margin-bottom: .5rem; }
.form-control, .form-select {
    display: block; width: 100%; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5;
    color: #212529; background-color: #fff; background-clip: padding-box; border: 1px solid #dee2e6; border-radius: .375rem;
    appearance: none; transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
}
.form-control:focus, .form-select:focus { color: #212529; background-color: #fff; border-color: #86b7fe; outline: 0; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25); }
.form-control::placeholder { color: rgba(33, 37, 41, .75); opacity: 1; }
.form-control:disabled, .form-select:disabled { background-color: #e9ecef; }
.form-control-sm { min-height: calc(1.5em + .5rem + 2px); padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.form-select {
    padding-right: 2.25rem;
    background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
    background-repeat: no-repeat; background-position: right .75rem center; background-size: 16px 12px;
}
.form-select-lg { padding-top: .5rem; padding-bottom: .5rem; padding-left: 1rem; font-size: 1.25rem; border-radius: .5rem; }
.form-control.is-invalid, .form-select.is-invalid { border-color: #dc3545; }
.form-control.is-invalid:focus, .form-select.is-invalid:focus { border-color: #dc3545; box-shadow: 0 0 0 .25rem rgba(220, 53, 69, .25); }

.btn {
    --btn-color: #212529; --btn-bg: transparent; --btn-border: transparent;
    --btn-hover-color: var(--btn-color); --btn-hover-bg: var(--btn-bg); --btn-hover-border: var(--btn-border);
    --btn-active-bg: var(--btn-hover-bg); --btn-active-border: var(--btn-hover-border); --btn-focus: rgba(0, 0, 0, .25);
    display: inline-block; padding: .375rem .75rem; font-size: 1rem; font-weight: 400; line-height: 1.5;
    color: var(--btn-color); text-align: center; text-decoration: none; vertical-align: middle; user-select: none;
    background-color: var(--btn-bg); border: 1px solid var(--btn-border); border-radius: .375rem;
    transition: color .15s ease-in-out, background-color .15s ease-in-out, border-color .15s ease-in-out, box-shadow .15s ease-in-out;
}
.btn:hover { color: var(--btn-hover-color); background-color: var(--btn-hover-bg); border-color: var(--btn-hover-border); }
.btn:focus-visible { outline: 0; box-shadow: 0 0 0 .25rem var(--btn-focus); }
.btn:active { color: var(--btn-hover-color); background-color: var(--btn-active-bg); border-color: var(--btn-active-border); }
.btn:disabled { pointer-events: none; opacity: .65; }
.btn-sm { padding: .25rem .5rem; font-size: .875rem; border-radius: .25rem; }
.btn-lg { padding: .5rem 1rem; font-size: 1.25rem; border-radius: .5rem; }
.btn-success { --btn-color: #fff; --btn-bg: #198754; --btn-border: #198754; --btn-hover-bg: #157347; --btn-hover-border: #146c43; --btn-active-bg: #146c43; --btn-active-border: #13653f; --btn-focus: rgba(60, 153, 110, .5); }
.btn-secondary { --btn-color: #fff; --btn-bg: #6c757d; --btn-border: #6c757d; --btn-hover-bg: #5c636a; --btn-hover-border: #565e64; --btn-active-bg: #565e64; --btn-active-border: #51585e; --btn-focus: rgba(130, 138, 145, .5); }
.btn-outline-success { --btn-color: #198754; --btn-border: #198754; --btn-hover-color: #fff; --btn-hover-bg: #198754; --btn-hover-border: #198754; --btn-focus: rgba(25, 135, 84, .5); }
.btn-outline-secondary { --btn-color: #6c757d; --btn-border: #6c757d; --btn-hover-color: #fff; --btn-hover-bg: #6c757d; --btn-hover-border: #6c757d; --btn-focus: rgba(108, 117, 125, .5); }
.btn-outline-danger { --btn-color: #dc3545; --btn-border: #dc3545; --btn-hover-color: #fff; --btn-hover-bg: #dc3545; --btn-hover-border: #dc3545; --btn-focus: rgba(220, 53, 69, .5); }
.btn-link { --btn-color: #0d6efd; --btn-hover-color: #0a58ca; --btn-focus: rgba(49, 132, 253, .5); text-decoration: underline; }
.btn-primary { --btn-color: #fff; --btn-bg: #0d6efd; --btn-border: #0d6efd; --btn-hover-bg: #0b5ed7; --btn-hover-border: #0a58ca; --btn-active-bg: #0a58ca; --btn-active-border: #0a53be; --btn-focus: rgba(49, 132, 253, .5); }
.btn-outline-light { --btn-color: #f8f9fa; --btn-border: #f8f9fa; --btn-hover-color: #000; --btn-hover-bg: #f8f9fa; --btn-hover-border: #f8f9fa; --btn-focus: rgba(248, 249, 250, .5); }
.btn-close {
    box-sizing: content-box; width: 1em; height: 1em; padding: .25em; color: #000; border: 0; border-radius: .375rem; opacity: .5;
    background: transparent url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23000'%3e%3cpath d='M.293.293a1 1 0 0 1 1.414 0L8 6.586 14.293.293a1 1 0 1 1 1.414 1.414L9.414 8l6.293 6.293a1 1 0 0 1-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 0 1-1.414-1.414L6.586 8 .293 1.707a1 1 0 0 1 0-1.414z'/%3e%3c/svg%3e") center / 1em auto no-repeat;
}
.btn-close:hover { opacity: .75; }
.btn-close:focus-visible { outline: 0; opacity: 1; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25); }
.btn-close-white { filter: invert(1) grayscale(100%) brightness(200%); }

/* Tables */
.table { width: 100%; margin-bottom: 1rem; vertical-align: top; border-color: #dee2e6; }
.table > :not(caption) > * > * { padding: .5rem; background-color: transparent; border-bottom-width: 1px; }
.table > tbody { vertical-align: inherit; }
.table > thead { vertical-align: bottom; }
.table-sm > :not(caption) > * > * { padding: .25rem; }
.table-light > :not(caption) > * > * { color: #000; background-color: #f8f9fa; border-color: #dfe0e1; }
.table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }

/* Modal */
.fade { transition: opacity .15s linear; }
.fade:not(.show) { opacity: 0; }
body.modal-open { overflow: hidden; }
.modal { position: fixed; top: 0; left: 0; z-index: 1055; display: none; width: 100%; height: 100%; overflow-x: hidden; overflow-y: auto; outline: 0; }
.modal-dialog { position: relative; width: auto; margin: .5rem; pointer-events: none; }
.modal.fade .modal-dialog { transition: transform .3s ease-out; transform: translate(0, -50px); }
.modal.show .modal-dialog { transform: none; }
.modal-dialog-scrollable { height: calc(100% - 1rem); }
.modal-dialog-scrollable .modal-content { max-height: 100%; overflow: hidden; }
.modal-dialog-scrollable .modal-body { overflow-y: auto; }
.modal-dialog-centered { display: flex; align-items: center; min-height: calc(100% - 1rem); }
.modal-content { position: relative; display: flex; flex-direction: column; width: 100%; pointer-events: auto; background-color: #fff; background-clip: padding-box; border: 1px solid rgba(0, 0, 0, .175); border-radius: .5rem; outline: 0; }
.modal-backdrop { position: fixed; top: 0; left: 0; z-index: 1050; width: 100vw; height: 100vh; background-color: #000; }
.modal-backdrop.fade { opacity: 0; }
.modal-backdrop.show { opacity: .5; }
.modal-header { display: flex; flex-shrink: 0; align-items: center; padding: 1rem; border-bottom: 1px solid #dee2e6; border-top-left-radius: calc(.5rem - 1px); border-top-right-radius: calc(.5rem - 1px); }
.modal-header .btn-close { padding: .5rem; margin: -.5rem -.5rem -.5rem auto; }
.modal-title { margin-bottom: 0; line-height: 1.5; }
.modal-body { position: relative; flex: 1 1 auto; padding: 1rem; }
.modal-footer { display: flex; flex-shrink: 0; flex-wrap: wrap; align-items: center; justify-content: flex-end; padding: .75rem; border-top: 1px solid #dee2e6; border-bottom-right-radius: calc(.5rem - 1px); border-bottom-left-radius: calc(.5rem - 1px); }
.modal-footer > * { margin: .25rem; }
@media (min-width: 576px) {
    .modal-dialog { max-width: 500px; margin: 1.75rem auto; }
    .modal-dialog-scrollable { height: calc(100% - 3.5rem); }
    .modal-dialog-centered { min-height: calc(100% - 3.5rem); }
}
@media (min-width: 992px) { .modal-lg { max-width: 800px; } }
    </style>
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --secondary-gradient: linear-gradient(135deg, #10b981 0%, #34d399 100%);
            --card-shadow: 0 10px 30px rgba(0,0,0,0.08);
            --card-shadow-hover: 0 20px 40px rgba(0,0,0,0.12);
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
            min-height: 100vh;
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
        }

        .nav-link:hover, .nav-link.active {
            background: rgba(255,255,255,0.15);
            color: white !important;
            transform: translateX(8px);
        }

        .main-content {
            margin-left: 280px;
            padding: 2.5rem;
        }

        .profile-header {
            background:linear-gradient(180deg, #266f51 0%, #2d6a4f 100%);
            color: white;
            border-radius: 24px;
            padding: 3rem 2.5rem;
            margin-bottom: 3rem;
            position: relative;
            overflow: hidden;
        }

        .profile-header::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><defs><pattern id="grain" width="100" height="100" patternUnits="userSpaceOnUse"><circle cx="25" cy="25" r="1" fill="rgba(255,255,255,0.1)"/><circle cx="75" cy="75" r="1" fill="rgba(255,255,255,0.05)"/></pattern></defs><rect width="100" height="100" fill="url(%23grain)"/></svg>');
            opacity: 0.3;
        }

        .profile-avatar-container {
            position: relative;
            display: inline-block;
        }

        .profile-avatar {
            width: 140px;
            height: 140px;
            border-radius: 50%;
            border: 5px solid rgba(255,255,255,0.3);
            box-shadow: 0 20px 40px rgba(0,0,0,0.3);
            object-fit: cover;
            cursor: pointer;
            transition: all 0.3s ease;
            position: relative;
            z-index: 2;
        }

        .profile-avatar:hover {
            transform: scale(1.05);
            box-shadow: 0 25px 50px rgba(0,0,0,0.4);
        }

        .avatar-placeholder {
            width: 140px;
            height: 140px;
            border-radius: 50%;
            background: rgba(255,255,255,0.2);
            backdrop-filter: blur(10px);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 3.5rem;
            color: white;
            border: 5px solid rgba(255,255,255,0.3);
            box-shadow: 0 20px 40px rgba(0,0,0,0.3);
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .avatar-placeholder:hover {
            transform: scale(1.05);
            box-shadow: 0 25px 50px rgba(0,0,0,0.4);
        }

        .camera-icon {
            position: absolute;
            bottom: 10px;
            right: 10px;
            background: rgba(0,0,0,0.6);
            border-radius: 50%;
            width: 36px;
            height: 36px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.2rem;
            border: 3px solid rgba(255,255,255,0.8);
            transition: all 0.3s ease;
        }

        .camera-icon:hover {
            background: rgba(0,0,0,0.8);
            transform: scale(1.1);
        }

        .profile-modal .modal-content {
            border-radius: 24px;
            border: none;
            box-shadow: 0 25px 50px rgba(0,0,0,0.25);
        }

        .profile-modal .modal-header {
            border-bottom: none;
            padding: 2rem 2.5rem;
        }

        .profile-modal .modal-body {
            padding: 0 2.5rem 2.5rem;
        }

        .upload-option {
            border: 2px dashed #e2e8f0;
            border-radius: 20px;
            padding: 2.5rem 2rem;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
            background: #f8fafc;
            margin-bottom: 1.5rem;
        }

        .upload-option:hover {
            border-color: #667eea;
            background: white;
            transform: translateY(-4px);
            box-shadow: 0 15px 35px rgba(102, 126, 234, 0.15);
        }

        .upload-option i {
            font-size: 3.5rem;
            color: #667eea;
            margin-bottom: 1rem;
            display: block;
        }

        .upload-option.camera i {
            color: #10b981;
        }

        .upload-option h5 {
            color: #1e293b;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }

        .upload-option p {
            color: #64748b;
            margin: 0;
        }

        .camera-preview {
            width: 100%;
            max-width: 400px;
            height: 300px;
            border-radius: 16px;
            object-fit: cover;
            display: none;
            margin: 1rem auto;
            border: 3px solid #e2e8f0;
        }

        .capture-controls {
            display: none;
            gap: 1rem;
            justify-content: center;
            align-items: center;
            margin-top: 1rem;
        }

        .btn-capture {
            width: 70px;
            height: 70px;
            border-radius: 50%;
            border: none;
            background: radial-gradient(circle, #10b981 0%, #059669 70%, transparent 70%);
            box-shadow: 0 4px 20px rgba(16, 185, 129, 0.4);
            transition: all 0.2s ease;
        }

        .btn-capture:active {
            transform: scale(0.95);
            box-shadow: 0 2px 10px rgba(16, 185, 129, 0.3);
        }

        .btn-flip {
            background: rgba(102, 126, 234, 0.1);
            color: #667eea;
            border: 2px solid #667eea;
        }

        .confirm-modal .modal-content {
            border-radius: 20px;
            border: none;
            max-width: 450px;
        }

        .confirm-preview {
            width: 200px;
            height: 200px;
            border-radius: 16px;
            object-fit: cover;
            border: 4px solid #e2e8f0;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
            margin: 0 auto 1.5rem;
            display: block;
        }

        .confirm-modal .modal-body {
            text-align: center;
            padding: 2.5rem;
        }

        .confirm-modal .modal-title {
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 1rem;
        }

        .confirm-modal .modal-body p {
            color: #64748b;
            font-size: 1.1rem;
            margin-bottom: 2rem;
        }

        .edit-profile-modal .modal-content {
            border-radius: 20px;
            border: none;
        }

        .edit-profile-modal .modal-header {
            border-bottom: 1px solid #e2e8f0;
            padding: 1.5rem 2rem;
        }

        .edit-profile-modal .modal-header .modal-title {
            font-weight: 700;
            color: #1e293b;
        }

        .edit-profile-modal .modal-body {
            padding: 2rem;
        }

        .edit-profile-modal .modal-footer {
            border-top: 1px solid #e2e8f0;
            padding: 1.5rem 2rem;
        }

        .btn-edit-profile {
            background:linear-gradient(180deg, #1b4332 0%, #2d6a4f 100%);
            color: white;
            border: none;
            padding: 0.5rem 1.25rem;
            border-radius: 10px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .btn-edit-profile:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(102, 126, 234, 0.4);
            color: white;
        }

        .form-label {
            font-weight: 600;
            color: #374151;
            margin-bottom: 0.5rem;
        }

        .form-control, .form-select {
            border-radius: 10px;
            border: 2px solid #e2e8f0;
            padding: 0.75rem 1rem;
            transition: all 0.3s ease;
        }

        .form-control:focus, .form-select:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
        }

        .form-control[readonly], .form-control:disabled {
            background-color: #f1f5f9;
            color: #64748b;
            cursor: not-allowed;
        }

        .form-section-title {
            font-weight: 700;
            color: #374151;
            font-size: 0.95rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin: 1.75rem 0 1rem;
            padding-top: 1.25rem;
            border-top: 1px solid #e2e8f0;
        }

        .form-section-title:first-of-type {
            margin-top: 0;
            padding-top: 0;
            border-top: none;
        }

        .content-card {
            background: white;
            border-radius: 20px;
            box-shadow: var(--card-shadow);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .card-header {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
            padding: 1.75rem 2rem;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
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

        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 1.5rem;
            padding: 2rem;
        }

        .info-item {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 1.75rem;
            transition: all 0.3s ease;
        }

        .info-item:hover {
            background: white;
            box-shadow: 0 8px 25px rgba(0,0,0,0.08);
            transform: translateY(-2px);
        }

        .info-label {
            font-size: 0.8rem;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 0.5rem;
        }

        .info-value {
            font-size: 1.1rem;
            font-weight: 700;
            color: #1e293b;
            word-break: break-word;
        }

        .table-responsive {
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 8px 25px rgba(0,0,0,0.08);
        }

        .table {
            margin: 0;
            font-size: 0.95rem;
        }

        .table thead th {
            background:linear-gradient(180deg, #1b4332 0%, #2d6a4f 100%);
            color: white;
            border: none;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 1.25rem 1rem;
        }

        .table tbody tr {
            transition: all 0.3s ease;
        }

        .table tbody tr:hover {
            background: #f8fafc;
            transform: scale(1.01);
        }

        .status-badge {
            padding: 0.5rem 1rem;
            border-radius: 50px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: capitalize;
        }

        .status-pending { background: #fef3c7; color: #d97706; }
        .status-reviewed { background: #dbeafe; color: #1e40af; }
        .status-approved { background: #d1fae5; color: #047857; }
        .status-rejected { background: #fee2e2; color: #dc2626; }

        .alert {
            border-radius: 12px;
            border: none;
            font-weight: 500;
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
        .sidebar-backdrop.show { opacity: 1; visibility: visible; }
        .sidebar-close { display: none; }

        @media (max-width: 991.98px) {
            body.sidebar-open { overflow: hidden; }
        }

        @media (max-width: 992px) {
            .main-content { margin-left: 0; padding: 1.5rem; }
            .sidebar {
                transform: translateX(-100%);
                transition: transform 0.3s ease;
                width: min(280px, 82vw);
                height: 100vh;
                height: 100dvh;
                overflow-y: auto;
                overscroll-behavior: contain;
                z-index: 1050;
            }
            .sidebar.show { transform: translateX(0); }
            .sidebar-close { display: inline-flex; }
            .info-grid { grid-template-columns: 1fr; }
            .card-header {
                flex-direction: column;
                gap: 1rem;
                align-items: flex-start;
            }
        }

        @media (max-width: 576px) {
            .main-content { padding: 0.75rem 0.5rem; }
            .camera-preview { max-width: 100%; height: 240px; }
            .confirm-preview { width: 140px; height: 140px; }
            .profile-avatar { width: 110px; height: 110px; }
        }
    </style>
    </head>
    <body>
    <button class="btn btn-primary position-fixed mobile-menu-toggle d-lg-none"
            id="mobileMenuToggle" type="button"
            style="top: 1rem; left: 1rem; z-index: 1030;"
            aria-label="Open navigation menu" aria-expanded="false" aria-controls="sidebarMenu"
            onclick="toggleSidebar()">
        <i class="bi bi-list"></i>
    </button>

    <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true" onclick="toggleSidebar(false)"></div>

    <nav id="sidebarMenu" class="sidebar d-lg-block" aria-label="Main navigation">
        <button type="button" class="btn btn-outline-light sidebar-close position-absolute"
                style="top: .75rem; right: .75rem; z-index: 1051; line-height: 1;"
                aria-label="Close navigation menu" onclick="toggleSidebar(false)">
            <i class="bi bi-x-lg"></i>
        </button>
        <div class="position-sticky pt-5 px-4 pb-4 h-100 d-flex flex-column">
            <div class="text-center mb-5 pb-4 border-bottom border-dark-subtle">
                <img src="../logopca.png" alt="PCA Logo" class="img-fluid sidebar-logo mb-3 mx-auto">
                <h5 class="text-white fw-bold mb-1">Beneficiary Portal</h5>
                <p class="text-white-50 small mb-0">Coconut Seedlings</p>
            </div>
            
            <ul class="nav flex-column flex-grow-1 mt-4">
                <li class="nav-item">
                    <a class="nav-link" href="farmer_dashboard.php">
                        <i class="bi bi-house-door me-3"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="farmer_profile.php">
                        <i class="bi bi-person-circle me-3"></i> Profile
                    </a>
                </li>
                <li class="nav-item mt-auto">
                    <a class="nav-link" href="farmer_logout.php">
                        <i class="bi bi-box-arrow-right me-3"></i> Log Out
                    </a>
                </li>
            </ul>
        </div>
    </nav>

    <main class="main-content">
        <div class="container-fluid px-0">
            <div class="profile-header">
                <div class="row align-items-center g-4">
                    <div class="col-md-3 text-center text-md-start">
                        <div class="profile-avatar-container" onclick="openProfileModal()">
                            <?php if ($profile_pic_exists): ?>
                                <img src="<?= htmlspecialchars($profile_pic_web); ?>" 
                                     alt="Profile Picture" class="profile-avatar img-fluid mx-auto d-block">
                            <?php else: ?>
                                <div class="avatar-placeholder mx-auto d-block">
                                    <i class="bi bi-person-circle"></i>
                                </div>
                            <?php endif; ?>
                            <div class="camera-icon">
                                <i class="bi bi-camera"></i>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-9">
                        <div class="row g-3">
                            <div class="col-md-8">
                                <h1 class="h2 fw-bold mb-1 lh-1"><?= htmlspecialchars($farmer['last_name'] . ', ' . $farmer['first_name'] . 
                                    ($farmer['middle_name'] ? ' ' . substr($farmer['middle_name'], 0, 1) . '.' : '')); ?></h1>
                                <div class="text-white-50">
                                    <div>Member since</div>
                                    <div class="h4 fw-bold mb-0"><?= date('M Y', strtotime($farmer['created_at'])); ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($upload_message === 'success'): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle me-2"></i>
                    Profile picture updated successfully!
                    <button type="button" class="btn-close" data-dismiss-alert></button>
                </div>
            <?php elseif ($upload_message === 'error'): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    Failed to upload profile picture. Please try again.
                    <button type="button" class="btn-close" data-dismiss-alert></button>
                </div>
            <?php elseif ($upload_message === 'invalid'): ?>
                <div class="alert alert-warning alert-dismissible fade show" role="alert">
                    <i class="bi bi-info-circle me-2"></i>
                    Please upload a valid image file (JPG, PNG, WebP - max 5MB).
                    <button type="button" class="btn-close" data-dismiss-alert></button>
                </div>
            <?php endif; ?>

            <?php if ($profile_update_message === 'success'): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle me-2"></i>
                    Profile information updated successfully!
                    <button type="button" class="btn-close" data-dismiss-alert></button>
                </div>
            <?php elseif (strpos($profile_update_message, 'error:') === 0): ?>
                <?php 
                    $error_type = str_replace('error:', '', $profile_update_message);
                    $error_msg = '';
                    if ($error_type === 'invalid_phone') {
                        $error_msg = 'Please enter a valid 11-digit mobile number (e.g., 09123456789).';
                    } elseif ($error_type === 'username_exists') {
                        $error_msg = 'This username/email is already in use by another account.';
                    } elseif ($error_type === 'farm_details') {
                        $error_msg = $profile_update_detail !== '' ? $profile_update_detail : 'Invalid hectares or number of trees.';
                    } elseif ($error_type === 'invalid_birthdate') {
                        $error_msg = 'Date of Birth cannot be in the future.';
                    } else {
                        $error_msg = 'An error occurred. Please try again.';
                    }
                ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <?= htmlspecialchars($error_msg); ?>
                    <button type="button" class="btn-close" data-dismiss-alert></button>
                </div>
            <?php endif; ?>

            <!-- Profile Picture Modal -->
            <div class="modal fade profile-modal" id="profileModal" tabindex="-1">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">Update Profile Picture</h5>
                            <button type="button" class="btn-close" data-dismiss-modal></button>
                        </div>
                        <div class="modal-body">
                            <div class="upload-option" onclick="selectFileUpload()">
                                <i class="bi bi-cloud-upload"></i>
                                <h5>Upload from Gallery</h5>
                                <p>Choose a photo from your device</p>
                            </div>
                            <div class="upload-option camera" onclick="startCamera()">
                                <i class="bi bi-camera-video"></i>
                                <h5>Take Selfie</h5>
                                <p>Use your camera to take a new photo</p>
                            </div>
                            
                            <video id="cameraPreview" class="camera-preview" autoplay playsinline></video>
                            <div class="capture-controls" id="captureControls">
                                <button class="btn btn-outline-secondary btn-flip" onclick="flipCamera()">
                                    <i class="bi bi-arrow-repeat"></i>
                                </button>
                                <button class="btn btn-capture" id="captureBtn" onclick="capturePhoto()">
                                    <i class="bi bi-circle"></i>
                                </button>
                                <button class="btn btn-outline-danger" onclick="stopCamera()">
                                    <i class="bi bi-x-circle"></i>
                                </button>
                            </div>

                            <input type="file" id="profileUpload" name="profile_picture" 
                                   accept="image/*" style="display: none;" 
                                   onchange="showConfirmDialog(this.files[0])">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Confirm Photo Modal -->
            <div class="modal fade confirm-modal" id="confirmModal" tabindex="-1">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header border-bottom">
                            <h5 class="modal-title">Set as Profile Picture?</h5>
                            <button type="button" class="btn-close" data-dismiss-modal></button>
                        </div>
                        <div class="modal-body">
                            <img id="confirmPreview" class="confirm-preview" alt="Preview">
                            <h6 class="modal-title">Are you sure you want to set this as your profile picture?</h6>
                            <p>This will replace your current profile picture.</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-dismiss-modal>Cancel</button>
                            <button type="button" class="btn btn-primary px-4" id="confirmUploadBtn">
                                <i class="bi bi-check-circle me-2"></i>Yes, Set Profile Picture
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Edit Profile Modal -->
            <div class="modal fade edit-profile-modal" id="editProfileModal" tabindex="-1" data-modal-static="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit Profile Information</h5>
                            <button type="button" class="btn-close" data-dismiss-modal></button>
                        </div>
                        <form method="POST" id="editProfileForm">
                            <div class="modal-body">
                                <div class="form-section-title">Contact & Status</div>

                                <div class="mb-3">
                                    <label class="form-label">Contact Number <span class="text-danger">*</span></label>
                                    <input type="tel" class="form-control" name="contact_number" 
                                           id="edit_contact_number" placeholder="e.g., 09123456789" 
                                           maxlength="11" value="<?= htmlspecialchars($farmer['contact_number'] ?? ''); ?>">
                                    <div class="form-text">Enter 11-digit mobile number (e.g., 09123456789)</div>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">Civil Status <span class="text-danger">*</span></label>
                                    <select class="form-select" name="civil_status" id="edit_civil_status">
                                        <option value="">Select Status</option>
                                        <option value="Single" <?= ($farmer['civil_status'] ?? '') === 'Single' ? 'selected' : ''; ?>>Single</option>
                                        <option value="Married" <?= ($farmer['civil_status'] ?? '') === 'Married' ? 'selected' : ''; ?>>Married</option>
                                        <option value="Widowed" <?= ($farmer['civil_status'] ?? '') === 'Widowed' ? 'selected' : ''; ?>>Widowed</option>
                                        <option value="Separated" <?= ($farmer['civil_status'] ?? '') === 'Separated' ? 'selected' : ''; ?>>Separated</option>
                                    </select>
                                </div>

                                <div class="form-section-title">Personal Details</div>

                                <div class="mb-3">
                                    <label class="form-label">Date of Birth <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" name="birthdate" id="edit_birthdate"
                                           max="<?= date('Y-m-d'); ?>"
                                           value="<?= htmlspecialchars($farmer['birthdate'] ?? ''); ?>">
                                </div>

                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">PWD Status</label>
                                        <select class="form-select" name="pwd" id="edit_pwd">
                                            <option value="No" <?= ($farmer['pwd'] ?? 'No') === 'No' ? 'selected' : ''; ?>>No</option>
                                            <option value="Yes" <?= ($farmer['pwd'] ?? '') === 'Yes' ? 'selected' : ''; ?>>Yes</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">Indigenous Status</label>
                                        <select class="form-select" name="indigenous" id="edit_indigenous">
                                            <option value="No" <?= ($farmer['indigenous'] ?? 'No') === 'No' ? 'selected' : ''; ?>>No</option>
                                            <option value="Yes" <?= ($farmer['indigenous'] ?? '') === 'Yes' ? 'selected' : ''; ?>>Yes</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="form-section-title">Registration Details</div>

                                <div class="mb-3">
                                    <label class="form-label">NCFRS Registration No.</label>
                                    <input type="text" class="form-control" name="ncfrs_reg_no" id="edit_ncfrs_reg_no"
                                           placeholder="e.g., 06-ILO-01-0004567"
                                           value="<?= htmlspecialchars($farmer['ncfrs_reg_no'] ?? ''); ?>">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Hectares</label>
                                    <input type="number" class="form-control" name="hectares" id="edit_hectares"
                                           min="0.01" max="999.99" step="0.01" placeholder="e.g., 1.43"
                                           value="<?= isset($farmer['hectares']) ? htmlspecialchars(rtrim(rtrim(number_format((float)$farmer['hectares'], 2, '.', ''), '0'), '.')) : ''; ?>">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Number of Trees</label>
                                    <input type="number" class="form-control" name="num_trees" id="edit_num_trees"
                                           min="0" step="1" placeholder="e.g., 100"
                                           value="<?= htmlspecialchars($farmer['num_trees'] ?? ''); ?>">
                                    <div class="form-text" id="treesHint">Maximum depends on hectares (about <?= TREES_PER_HECTARE; ?> trees per hectare).</div>
                                    <div class="invalid-feedback" id="treesError"></div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Date Received</label>
                                    <input type="text" class="form-control"
                                           id="edit_date_received"
                                           value="<?= !empty($farmer['auto_date_received']) ? date('F d, Y', strtotime($farmer['auto_date_received'])) : 'Not yet received'; ?>"
                                           readonly disabled>
                                    <div class="form-text">Automatically set from your technician's seedling distribution record.</div>
                                </div>

                                <div class="form-section-title">Account</div>
                                
                                <div class="mb-3">
                                    <label class="form-label">Account Email</label>

                                    <input 
                                        type="email"
                                        class="form-control"
                                        name="username"
                                        id="edit_username"
                                        placeholder="example@gmail.com"
                                        value="<?= htmlspecialchars($farmer['username'] ?? ''); ?>"
                                        autocomplete="email">

                                    <div class="form-text">
                                        Enter a valid email address (example@gmail.com)
                                    </div>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">New Password</label>
                                    <input type="password" class="form-control" name="new_password" 
                                           id="edit_password" placeholder="Enter new password (min 8 characters)">
                                    <div class="form-text">Leave blank to keep current password. Minimum 8 characters.</div>
                                </div>
                            </div>
                            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss-modal>Cancel</button>
                                <button type="submit" name="update_profile" class="btn btn-primary">
                                    <i class="bi bi-check-circle me-2"></i>Save Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <div class="col-12">
                    <div class="content-card h-100">
                        <div class="card-header">
                            <h3 class="card-title">
                                <i class="bi bi-person-lines-fill"></i>
                                Personal Information
                            </h3>
                            <button class="btn btn-edit-profile" onclick="openEditProfileModal()">
                                <i class="bi bi-pencil-square me-1"></i>Edit
                            </button>
                        </div>
                        <div class="info-grid">
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-telephone me-2"></i>Contact Number</div>
                                <div class="info-value"><?= htmlspecialchars($farmer['contact_number'] ?? 'Not provided'); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-geo-alt me-2"></i>Address</div>
                                <div class="info-value">
                                    <?= htmlspecialchars(($farmer['house_no'] ? $farmer['house_no'] . ', ' : '') . 
                                        $farmer['barangay'] . ', ' . $farmer['municipality'] . ', ' . 
                                        $farmer['province']); ?>
                                </div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-calendar3 me-2"></i>Date of Birth</div>
                                <div class="info-value"><?= date('F d, Y', strtotime($farmer['birthdate'])); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-gender-ambiguous me-2"></i>Sex</div>
                                <div class="info-value"><?= $farmer['sex'] == 'M' ? 'Male' : 'Female'; ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-heart me-2"></i>Civil Status</div>
                                <div class="info-value"><?= ucfirst($farmer['civil_status'] ?? 'N/A'); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-person-wheelchair me-2"></i>PWD</div>
                                <div class="info-value"><?= ucfirst($farmer['pwd'] ?? 'No'); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-house-door me-2"></i>Indigenous</div>
                                <div class="info-value"><?= ucfirst($farmer['indigenous'] ?? 'No'); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-person-badge me-2"></i>Account Email</div>
                                <div class="info-value"><?= htmlspecialchars($farmer['username'] ?? 'Not set'); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-card-checklist me-2"></i>NCFRS Registration No.</div>
                                <div class="info-value"><?= htmlspecialchars($farmer['ncfrs_reg_no'] ?? 'Not provided'); ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-rulers me-2"></i>Hectares</div>
                                <div class="info-value"><?= isset($farmer['hectares']) ? htmlspecialchars(rtrim(rtrim(number_format((float)$farmer['hectares'], 2, '.', ''), '0'), '.')) : 'Not provided'; ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-tree me-2"></i>Number of Trees</div>
                                <div class="info-value"><?= isset($farmer['num_trees']) ? (int)$farmer['num_trees'] : 'Not provided'; ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label"><i class="bi bi-calendar-check me-2"></i>Date Received</div>
                                <div class="info-value"><?= !empty($farmer['auto_date_received']) ? date('F d, Y', strtotime($farmer['auto_date_received'])) : 'Not yet received'; ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if (!empty($allocations)): ?>
            <div class="row">
                <div class="col-12">
                    <div class="content-card">
                        <div class="card-header">
                            <h3 class="card-title">
                                <i class="bi bi-receipt"></i>
                                Recent Seedling Allocations
                            </h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table mb-0">
                                <thead>
                                    <tr>
                                        <th>Seedling Variety</th>
                                        <th>Technician</th>
                                        <th>Quantity</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($allocations as $allocation): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold"><?= htmlspecialchars($allocation['seedling_name']); ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($allocation['type'] . ' - ' . $allocation['variety']); ?></small>
                                        </td>
                                        <td><?= htmlspecialchars($allocation['technician_name'] ?? 'PCA Staff'); ?></td>
                                        <td><span class="fw-bold text-success"><?= $allocation['quantity_given']; ?></span></td>
                                        <td><?= date('M j, Y', strtotime($allocation['date_distributed'])); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($monitoring_records)): ?>
            <div class="row">
                <div class="col-12">
                    <div class="content-card">
                        <div class="card-header">
                            <h3 class="card-title">
                                <i class="bi bi-clipboard-data"></i>
                                Recent Monitoring Reports
                            </h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table mb-0">
                                <thead>
                                    <tr>
                                        <th>Seedling</th>
                                        <th>Survival</th>
                                        <th>Rate</th>
                                        <th>Condition</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($monitoring_records as $record): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($record['seedling_name']); ?></td>
                                        <td>
                                            <div><?= (int) $record['surviving_seedlings']; ?> / <?= (int) $record['original_quantity']; ?></div>
                                            <small class="text-muted"><?= (int) $record['dead_seedlings']; ?> dead</small>
                                        </td>
                                        <td><span class="fw-bold"><?= (float) $record['survival_rate']; ?>%</span></td>
                                        <td>
                                            <span class="status-badge condition-<?= strtolower(str_replace(' ', '-', $record['seedling_condition'])); ?>">
                                                <?= ucwords(str_replace('_', ' ', $record['seedling_condition'])); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars(date('M j', strtotime($record['visit_date'] ?: $record['uploaded_at']))); ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <script>
/* Built-in modal + alert-dismiss behaviour (replaces the Bootstrap JS bundle). */
(function () {
    'use strict';
    var instances = new WeakMap();

    function AppModal(el) {
        if (instances.has(el)) return instances.get(el);
        instances.set(el, this);
        var self = this;
        this.el = el;
        this.shown = false;
        this.busy = false;
        this.backdrop = null;
        this.onKey = function (e) {
            if (e.key === 'Escape' && el.getAttribute('data-modal-keyboard') !== 'false') self.hide();
        };
        el.addEventListener('click', function (e) {
            var closer = e.target.closest('[data-dismiss-modal]');
            if (closer && el.contains(closer)) { self.hide(); return; }
            if (e.target === el && el.getAttribute('data-modal-static') !== 'true') self.hide();
        });
    }

    AppModal.prototype.show = function () {
        if (this.shown || this.busy) return;
        var el = this.el;
        this.shown = true;
        this.backdrop = document.createElement('div');
        this.backdrop.className = 'modal-backdrop fade';
        document.body.appendChild(this.backdrop);
        document.body.classList.add('modal-open');
        el.style.display = 'block';
        el.removeAttribute('aria-hidden');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('role', 'dialog');
        el.scrollTop = 0;
        void el.offsetWidth;
        el.classList.add('show');
        this.backdrop.classList.add('show');
        document.addEventListener('keydown', this.onKey);
        el.focus();
        el.dispatchEvent(new Event('modal-shown', { bubbles: true }));
    };

    AppModal.prototype.hide = function () {
        if (!this.shown || this.busy) return;
        var self = this, el = this.el;
        this.shown = false;
        this.busy = true;
        document.removeEventListener('keydown', this.onKey);
        el.classList.remove('show');
        if (this.backdrop) this.backdrop.classList.remove('show');
        setTimeout(function () {
            el.style.display = 'none';
            el.setAttribute('aria-hidden', 'true');
            el.removeAttribute('aria-modal');
            el.removeAttribute('role');
            if (self.backdrop) { self.backdrop.remove(); self.backdrop = null; }
            if (!document.querySelector('.modal.show')) document.body.classList.remove('modal-open');
            self.busy = false;
            el.dispatchEvent(new Event('modal-hidden', { bubbles: true }));
        }, el.classList.contains('fade') ? 300 : 0);
    };

    AppModal.getInstance = function (el) { return instances.get(el) || null; };

    window.AppModal = AppModal;

    /* Dismissible alerts */
    document.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-dismiss-alert]');
        if (!closer) return;
        var alertEl = closer.closest('.alert');
        if (!alertEl) return;
        alertEl.classList.remove('show');
        setTimeout(function () { alertEl.remove(); }, 150);
    });
})();
</script>
    <script>
        let currentStream = null;
        let facingMode = 'user';
        let selectedFile = null;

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

        function openProfileModal() {
            const modal = new AppModal(document.getElementById('profileModal'));
            modal.show();
        }

        function openEditProfileModal() {
            const modal = new AppModal(document.getElementById('editProfileModal'));
            modal.show();
        }

        function selectFileUpload() {
            document.getElementById('profileUpload').click();
        }

        function showConfirmDialog(file) {
            if (!file) return;
            
            selectedFile = file;
            const confirmPreview = document.getElementById('confirmPreview');
            const confirmModal = new AppModal(document.getElementById('confirmModal'));
            
            const reader = new FileReader();
            reader.onload = function(e) {
                confirmPreview.src = e.target.result;
            };
            reader.readAsDataURL(file);
            
            confirmModal.show();
        }

        function confirmUpload() {
            if (!selectedFile) return;
            
            const formData = new FormData();
            formData.append('profile_picture', selectedFile);
            
            fetch('farmer_profile.php', {
                method: 'POST',
                body: formData
            }).then(response => {
                if (!response.ok) throw new Error('Upload request failed: ' + response.status);
                return response.text();
            }).then(() => {
                AppModal.getInstance(document.getElementById('confirmModal')).hide();
                AppModal.getInstance(document.getElementById('profileModal')).hide();
                location.reload();
            }).catch(error => {
                console.error('Upload error:', error);
                alert('Upload failed. Please try again.');
            });
        }

        document.getElementById('confirmUploadBtn').addEventListener('click', confirmUpload);

        async function startCamera() {
            try {
                const video = document.getElementById('cameraPreview');
                const captureControls = document.getElementById('captureControls');
                
                document.querySelectorAll('.upload-option').forEach(el => el.style.display = 'none');
                
                video.style.display = 'block';
                captureControls.style.display = 'flex';
                
                currentStream = await navigator.mediaDevices.getUserMedia({
                    video: { 
                        facingMode: facingMode,
                        width: { ideal: 1280 },
                        height: { ideal: 720 }
                    }
                });
                
                video.srcObject = currentStream;
                
            } catch (err) {
                console.error('Camera access error:', err);
                alert('Unable to access camera. Please check permissions and try again.');
                resetCameraUI();
            }
        }

        function flipCamera() {
            stopCamera();
            facingMode = facingMode === 'user' ? 'environment' : 'user';
            startCamera();
        }

        function capturePhoto() {
            const video = document.getElementById('cameraPreview');
            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');
            
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            ctx.drawImage(video, 0, 0);
            
            canvas.toBlob((blob) => {
                const file = new File([blob], 'selfie.jpg', { type: 'image/jpeg' });
                showConfirmDialog(file);
            }, 'image/jpeg', 0.9);
        }

        function stopCamera() {
            if (currentStream) {
                currentStream.getTracks().forEach(track => track.stop());
                currentStream = null;
            }
            resetCameraUI();
        }

        function resetCameraUI() {
            const video = document.getElementById('cameraPreview');
            const captureControls = document.getElementById('captureControls');
            
            video.style.display = 'none';
            video.srcObject = null;
            captureControls.style.display = 'none';
            document.querySelectorAll('.upload-option').forEach(el => el.style.display = 'block');
        }

        document.getElementById('profileModal').addEventListener('modal-hidden', function () {
            stopCamera();
            resetCameraUI();
        });

        document.getElementById('confirmModal').addEventListener('modal-hidden', function () {
            selectedFile = null;
        });

        // Contact number validation
        document.getElementById('edit_contact_number').addEventListener('input', function(e) {
            e.target.value = e.target.value.replace(/[^0-9]/g, '');
            if (e.target.value.length > 11) {
                e.target.value = e.target.value.slice(0, 11);
            }
        });

        // Email validation
document.getElementById('edit_username').addEventListener('input', function(e) {

    // Allow only valid email characters
    e.target.value = e.target.value.replace(/[^a-zA-Z0-9@._-]/g, '');

});


// Form validation
document.getElementById('editProfileForm').addEventListener('submit', function(e) {

    const contact = document.getElementById('edit_contact_number')
        .value.replace(/[^0-9]/g, '');

    const password = document.getElementById('edit_password').value;

    const civilStatus = document.getElementById('edit_civil_status').value;

    const email = document.getElementById('edit_username').value.trim();

    const birthdate = document.getElementById('edit_birthdate').value;

    let isValid = true;

    // Contact validation
    if (!contact || contact.length !== 11) {
        alert('Please enter a valid 11-digit mobile number (e.g., 09123456789)');
        isValid = false;
    }

    // Civil status validation
    if (!civilStatus) {
        alert('Please select your civil status');
        isValid = false;
    }

    // Birthdate validation
    const today = new Date().toISOString().split('T')[0];
    if (!birthdate) {
        alert('Please enter your date of birth');
        isValid = false;
    } else if (birthdate > today) {
        alert('Date of Birth cannot be in the future');
        isValid = false;
    }

    // Password validation
    if (password && password.length < 8) {
        alert('Password must be at least 8 characters long');
        isValid = false;
    }

    // Email validation
    if (email !== '') {

        const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

        if (!emailPattern.test(email)) {
            alert('Please enter a valid email address');
            isValid = false;
        }
    }

    if (!isValid) {
        e.preventDefault();
        return false;
    }

});

        // Hectares -> max trees validation (mirrors database/farm_validation.php)
        const TREES_PER_HECTARE = <?= (int) TREES_PER_HECTARE; ?>;
        const MAX_TREES_OVERRIDES = <?= json_encode(MAX_TREES_OVERRIDES, JSON_FORCE_OBJECT); ?>;

        const ORIG_H = <?= json_encode(isset($farmer['hectares']) ? number_format((float)$farmer['hectares'], 2, '.', '') : ''); ?>;
        const ORIG_T = <?= json_encode(isset($farmer['num_trees']) ? (string)(int)$farmer['num_trees'] : ''); ?>;

        function calcMaxTrees(h) {
            const key = h.toFixed(2);
            if (Object.prototype.hasOwnProperty.call(MAX_TREES_OVERRIDES, key)) return MAX_TREES_OVERRIDES[key];
            return Math.floor(Math.round(h * TREES_PER_HECTARE * 1e6) / 1e6);
        }

        function validateFarmFields() {
            const hEl = document.getElementById('edit_hectares');
            const tEl = document.getElementById('edit_num_trees');
            const hint = document.getElementById('treesHint');
            const err = document.getElementById('treesError');
            const h = hEl.value.trim(), t = tEl.value.trim();
            let msg = '';
            hEl.setCustomValidity('');
            tEl.setCustomValidity('');

            // Untouched existing values are never blocked (older records may already exceed the limit)
            const normH = h === '' ? '' : (isNaN(h) ? 'x' : parseFloat(h).toFixed(2));
            const normT = t === '' ? '' : (/^\d+$/.test(t) ? String(parseInt(t, 10)) : 'x');
            if (normH === ORIG_H && normT === ORIG_T) {
                hEl.classList.remove('is-invalid');
                tEl.classList.remove('is-invalid');
                if (h !== '' && t !== '' && parseInt(t, 10) > calcMaxTrees(parseFloat(h))) {
                    hint.textContent = 'Note: this existing record is above the ' + calcMaxTrees(parseFloat(h)) + '-tree limit. It must be lowered if you edit hectares or trees.';
                }
                return true;
            }

            if (h !== '' && (isNaN(h) || parseFloat(h) <= 0 || parseFloat(h) > 999.99)) {
                hEl.setCustomValidity('Hectares must be greater than 0.');
                hEl.classList.add('is-invalid');
            } else {
                hEl.classList.remove('is-invalid');
            }

            if (h !== '' && !hEl.validationMessage) {
                const max = calcMaxTrees(parseFloat(h));
                hint.textContent = 'Maximum allowed for ' + parseFloat(h) + ' hectare(s): ' + max + ' trees.';
                if (t !== '' && (!/^\d+$/.test(t) || parseInt(t, 10) > max)) {
                    msg = /^\d+$/.test(t)
                        ? 'Number of trees (' + t + ') exceeds the maximum of ' + max + ' trees for ' + parseFloat(h) + ' hectare(s).'
                        : 'Number of trees must be a whole number.';
                }
            } else if (t !== '' && h === '') {
                msg = 'Please enter the hectares first.';
            }

            if (msg) {
                tEl.setCustomValidity(msg);
                err.textContent = msg;
                tEl.classList.add('is-invalid');
            } else {
                tEl.classList.remove('is-invalid');
            }
            return !msg && !hEl.validationMessage;
        }

        document.getElementById('edit_hectares').addEventListener('input', validateFarmFields);
        document.getElementById('edit_num_trees').addEventListener('input', validateFarmFields);
        document.getElementById('editProfileForm').addEventListener('submit', function(e) {
            if (!validateFarmFields()) {
                e.preventDefault();
                document.getElementById('edit_num_trees').focus();
            }
        });
        validateFarmFields();

        document.querySelectorAll('.nav-link').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth < 992) {
                    document.getElementById('sidebarMenu').classList.remove('show');
                }
                document.querySelectorAll('.nav-link').forEach(l => l.classList.remove('active'));
                link.classList.add('active');
            });
        });
    </script>
</body>
</html>
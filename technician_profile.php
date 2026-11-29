<?php
session_start();
require_once '../database/db_connect.php';
require_once 'nav_badges.php';


if (!isset($_SESSION['technician_id'])) {
    header('Location: ../login.php');
    exit();
}

$current_tech_id = (int)$_SESSION['technician_id'];
$pendingScheduleCount = getPendingScheduleCount($pdo, $current_tech_id);
$success_message = '';
$error_message = '';

$allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];
$upload_dir = '../images/technician_profiles/';                       // path stored in the database (relative, as before)
$upload_abs = dirname(__DIR__) . '/images/technician_profiles/';      // real folder used for saving

if (!is_dir($upload_abs)) {
    @mkdir($upload_abs, 0777, true);
}

// If the photo is bigger than PHP's post_max_size, PHP drops the whole form silently. Say so instead.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error_message = 'The picture is too large for the server (limit: ' . ini_get('post_max_size') . '). Please choose a smaller image.';
}
        $technicianStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
        $technicianStmt->execute([$current_tech_id]);
        $full_name = $technicianStmt->fetchColumn() ?: 'Technician';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile'])) {
    $full_name = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $gender = trim($_POST['gender'] ?? '');
    $marital_status = trim($_POST['marital_status'] ?? '');
    $province = trim($_POST['province'] ?? '');
    $municipality = trim($_POST['municipality'] ?? '');
    $barangay = trim($_POST['barangay'] ?? '');
    $contact_number = trim($_POST['contact_number'] ?? '');

    if (
        $full_name === '' ||
        $username === '' ||
        $gender === '' ||
        $marital_status === '' ||
        $province === '' ||
        $municipality === '' ||
        $barangay === '' ||
        $contact_number === ''
    ) {
        $error_message = 'Please fill in all required profile fields.';
    } else {
        $stmt = $pdo->prepare('SELECT * FROM technicians WHERE technician_id = ?');
        $stmt->execute([$current_tech_id]);
        $current_profile = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$current_profile) {
            $error_message = 'Technician profile could not be found.';
        } else {
            $new_pfp = $current_profile['pfp'] ?? '';

            if (isset($_FILES['pfp']) && $_FILES['pfp']['error'] !== UPLOAD_ERR_NO_FILE) {
                $file = $_FILES['pfp'];
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                $upload_errors = [
                    UPLOAD_ERR_INI_SIZE   => 'The picture is bigger than the server limit (' . ini_get('upload_max_filesize') . '). Please choose a smaller image.',
                    UPLOAD_ERR_FORM_SIZE  => 'The picture is too large.',
                    UPLOAD_ERR_PARTIAL    => 'The picture was only partly uploaded. Please try again.',
                    UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary folder for uploads.',
                    UPLOAD_ERR_CANT_WRITE => 'The server could not write the picture to disk.',
                    UPLOAD_ERR_EXTENSION  => 'A server extension stopped the upload.',
                ];
                $image_info = ($file['error'] === UPLOAD_ERR_OK) ? @getimagesize($file['tmp_name']) : false;
                $type_to_ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

                if ($file['error'] !== UPLOAD_ERR_OK) {
                    $error_message = $upload_errors[$file['error']] ?? 'There was a problem uploading your profile picture.';
                } elseif (!in_array($ext, $allowed_extensions, true) || !$image_info || !isset($type_to_ext[$image_info[2]])) {
                    $error_message = 'Only JPG, JPEG, PNG, and WEBP images are allowed.';
                } elseif ($file['size'] > 5 * 1024 * 1024) {
                    $error_message = 'Profile picture must be 5MB or smaller.';
                } elseif (!is_dir($upload_abs) || !is_writable($upload_abs)) {
                    $error_message = 'The picture folder (images/technician_profiles) is missing or not writable.';
                } else {
                    $ext = $type_to_ext[$image_info[2]];   // trust the real image type, not the file name
                    $new_filename = 'tech_' . $current_tech_id . '_' . time() . '.' . $ext;

                    if (move_uploaded_file($file['tmp_name'], $upload_abs . $new_filename)) {
                        $old = str_replace('\\', '/', (string)($current_profile['pfp'] ?? ''));
                        if ($old !== '' && strpos($old, 'technician_profiles/') !== false && file_exists(__DIR__ . '/' . $old)) {
                            @unlink(__DIR__ . '/' . $old);
                        }
                        $new_pfp = $upload_dir . $new_filename;
                    } else {
                        $error_message = 'Profile picture could not be saved locally.';
                    }
                }
            }

            if ($error_message === '') {
                $hashed_password = $current_profile['password'];
                if ($password !== '') {
                    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                }

                $update_stmt = $pdo->prepare(
                    'UPDATE technicians SET
                        full_name = ?,
                        username = ?,
                        password = ?,
                        gender = ?,
                        marital_status = ?,
                        province = ?,
                        municipality = ?,
                        barangay = ?,
                        contact_number = ?,
                        pfp = ?,
                        updated_at = NOW()
                    WHERE technician_id = ?'
                );

                $update_stmt->execute([
                    $full_name,
                    $username,
                    $hashed_password,
                    $gender,
                    $marital_status,
                    $province,
                    $municipality,
                    $barangay,
                    $contact_number,
                    $new_pfp,
                    $current_tech_id
                ]);

                $_SESSION['full_name'] = $full_name;
                $success_message = 'Your profile has been updated successfully.';

                $stmt = $pdo->prepare('SELECT * FROM technicians WHERE technician_id = ?');
                $stmt->execute([$current_tech_id]);
                $current_profile = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }
    }
}

if (empty($current_profile)) {
    $stmt = $pdo->prepare('SELECT * FROM technicians WHERE technician_id = ?');
    $stmt->execute([$current_tech_id]);
    $current_profile = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$current_profile) {
    session_destroy();
    header('Location: ../login.php');
    exit();
}

$profile_name = htmlspecialchars($current_profile['full_name'] ?? 'Technician');
$profile_image = trim((string)($current_profile['pfp'] ?? ''));
$profile_image = str_replace('\\', '/', $profile_image);
if ($profile_image === '' || !file_exists(__DIR__ . '/' . $profile_image)) {
    $profile_image = '';
}
$profile_username = htmlspecialchars($current_profile['username'] ?? '');
$province = trim((string)($current_profile['province'] ?? ''));
$municipality = trim((string)($current_profile['municipality'] ?? ''));
$barangay = trim((string)($current_profile['barangay'] ?? ''));

$location_parts = [];
if ($province !== '') $location_parts[] = htmlspecialchars($province);
if ($municipality !== '') $location_parts[] = htmlspecialchars($municipality);
if ($barangay !== '') $location_parts[] = htmlspecialchars($barangay);

$profile_location = implode(' • ', $location_parts);
if ($profile_location === '') {
    $profile_location = 'Location not set';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Technician Profile | PCA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <style>
        :root {
            --pca-green-900: #163a2d;
            --pca-green-700: #214e3c;
            --pca-green-600: #2f6a4f;
            --pca-green-500: #4ea66b;
            --pca-gold: #d7b56d;
            --pca-cream: #f5f5ee;
            --pca-surface: #ffffff;
            --pca-text: #1f2937;
            --pca-muted: #64748b;
            --pca-border: rgba(22, 58, 45, 0.12);
            --shadow-soft: 0 18px 40px rgba(17, 24, 39, 0.08);
        }

        * { box-sizing: border-box; }

        body {
            font-family: 'Inter', sans-serif;
            background: linear-gradient(180deg, #f5f8f4 0%, #edf4ee 100%);
            color: var(--pca-text);
            min-height: 100vh;
        }

.sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: 270px;
            height: 100vh;
            background: linear-gradient(180deg, var(--pca-green-900) 0%, var(--pca-green-700) 100%);
            padding: 28px 18px;
            box-shadow: 6px 0 30px rgba(22, 58, 45, 0.15);
            z-index: 10;
        }

        .mobile-sidebar-toggle {
            position: fixed;
            top: 16px;
            left: 16px;
            z-index: 1200;
            display: none;
            width: 48px;
            height: 48px;
            border: none;
            border-radius: 14px;
            background: linear-gradient(135deg, var(--pca-green-900), var(--pca-green-700));
            color: white;
            box-shadow: 0 12px 24px rgba(22, 58, 45, 0.22);
            font-size: 1.4rem;
            align-items: center;
            justify-content: center;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 8px 10px 22px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
            margin-bottom: 20px;
        }

        .brand-logo {
            width: 54px;
            height: 54px;
            object-fit: contain;
            border-radius: 16px;
            background: rgba(255,255,255,0.08);
            padding: 8px;
        }

        .brand-name {
            color: #f8fafc;
            font-weight: 700;
            font-size: 0.9rem;
            line-height: 1.3;
            margin: 0;
        }

        .nav-menu {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .nav-menu li {
            margin-bottom: 10px;
        }

        .nav-menu a {
            display: flex;
            align-items: center;
            gap: 12px;
            color: rgba(255,255,255,0.82);
            text-decoration: none;
            padding: 12px 14px;
            border-radius: 12px;
            font-weight: 600;
            transition: 0.25s ease;
        }

        .nav-menu a:hover,
        .nav-menu a.active {
            background: rgba(255,255,255,0.12);
            color: #fff;
            transform: translateX(3px);
        }

        .main-content {
            margin-left: 270px;
            padding: 28px 32px 40px;
        }

        .page-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 28px;
        }

        .page-header h1 {
            margin: 0;
            font-weight: 800;
            color: var(--pca-green-900);
            font-size: clamp(1.8rem, 2vw, 2.5rem);
        }

        .page-badge {
            background: rgba(78, 166, 107, 0.1);
            border: 1px solid rgba(78, 166, 107, 0.2);
            color: var(--pca-green-700);
            font-weight: 700;
            border-radius: 999px;
            padding: 10px 16px;
        }

        .profile-hero {
            background: linear-gradient(135deg, var(--pca-green-700) 0%, var(--pca-green-500) 100%);
            border-radius: 26px;
            padding: 28px;
            box-shadow: var(--shadow-soft);
            color: white;
            margin-bottom: 28px;
            position: relative;
            overflow: hidden;
        }

        .profile-hero::before {
            content: '';
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at top right, rgba(255,255,255,0.15), transparent 40%);
        }

        .profile-hero-inner {
            position: relative;
            z-index: 1;
            display: flex;
            align-items: center;
            gap: 24px;
            flex-wrap: wrap;
        }

        .profile-picture-wrap {
            position: relative;
            width: 112px;
            height: 112px;
            border-radius: 50%;
            background: rgba(255,255,255,0.15);
            border: 4px solid rgba(255,255,255,0.3);
            overflow: hidden;
            flex-shrink: 0;
        }

        .profile-picture {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .profile-initials {
            width: 100%;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,255,255,0.12);
            font-size: 2.3rem;
            font-weight: 700;
            color: white;
        }

        .profile-copy h2 {
            margin: 0 0 8px;
            font-size: clamp(1.8rem, 2vw, 2.4rem);
            font-weight: 800;
        }
        
.nav-welcome {
    color: #f8fafc;
    font-weight: 700;
    padding: 0 14px 14px;
    margin: 0 0 10px;
}


        .profile-copy p {
            margin: 0;
            opacity: 0.92;
            font-weight: 500;
        }

        .card {
            border: 1px solid var(--pca-border);
            border-radius: 22px;
            background: var(--pca-surface);
            box-shadow: var(--shadow-soft);
            overflow: hidden;
        }

        .card-header {
            background: #f9fbf8;
            border-bottom: 1px solid var(--pca-border);
            padding: 1.1rem 1.4rem;
        }

        .card-header h3 {
            margin: 0;
            font-size: 1.15rem;
            font-weight: 800;
            color: var(--pca-green-900);
        }

        .card-body {
            padding: 1.5rem;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1.2rem;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            font-size: 0.86rem;
            font-weight: 700;
            color: var(--pca-green-700);
        }

        .form-control,
        .form-select {
            border-radius: 12px;
            border: 1px solid rgba(33, 78, 60, 0.18);
            background: #fff;
            min-height: 48px;
            padding: 0.8rem 0.9rem;
            color: var(--pca-text);
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: var(--pca-green-500);
            box-shadow: 0 0 0 0.2rem rgba(78, 166, 107, 0.15);
        }

        .upload-box {
            background: linear-gradient(135deg, rgba(78, 166, 107, 0.06), rgba(22, 58, 45, 0.02));
            border: 1.5px dashed rgba(33, 78, 60, 0.35);
            border-radius: 16px;
            padding: 18px;
        }

        .upload-box .input-file {
            display: block;
            width: 100%;
            padding: 12px;
            border: 1px solid rgba(33, 78, 60, 0.2);
            border-radius: 10px;
            background: white;
        }

        .btn-actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            margin-top: 22px;
            flex-wrap: wrap;
        }

        .btn-primary-pca {
            background: linear-gradient(135deg, var(--pca-green-600) 0%, var(--pca-green-500) 100%);
            border: none;
            color: white;
            font-weight: 700;
            padding: 11px 22px;
            border-radius: 12px;
            box-shadow: 0 12px 20px rgba(33, 78, 60, 0.18);
        }

        .btn-primary-pca:hover {
            background: linear-gradient(135deg, var(--pca-green-700) 0%, var(--pca-green-600) 100%);
            color: white;
        }

        .btn-outline-pca {
            border: 1px solid rgba(33, 78, 60, 0.2);
            color: var(--pca-green-700);
            background: white;
            font-weight: 700;
            padding: 11px 22px;
            border-radius: 12px;
        }

        .alert {
            border-radius: 14px;
            border: none;
            font-weight: 600;
            margin-bottom: 20px;
        }

        .alert-success {
            background: rgba(40, 167, 69, 0.12);
            color: #1e7e34;
        }

        .alert-danger {
            background: rgba(220, 53, 69, 0.10);
            color: #b02a37;
        }

        .sidebar-overlay { display: none; }

        @media (max-width: 991px) {
            .mobile-sidebar-toggle {
                display: inline-flex;
                cursor: pointer;
                -webkit-tap-highlight-color: transparent;
            }
            .mobile-sidebar-toggle:focus-visible { outline: 3px solid var(--pca-gold); outline-offset: 2px; }

            /* Sidebar becomes an off-canvas drawer */
            .sidebar {
                width: 280px;
                max-width: 85vw;
                height: 100%;
                overflow-y: auto;
                -webkit-overflow-scrolling: touch;
                z-index: 1100;
                transform: translateX(-100%);
                visibility: hidden;
                transition: transform .28s ease, visibility 0s linear .28s;
                box-shadow: none;
            }
            .sidebar.open {
                transform: translateX(0);
                visibility: visible;
                transition: transform .28s ease, visibility 0s;
                box-shadow: 6px 0 30px rgba(0, 0, 0, 0.35);
            }

            .sidebar-overlay {
                display: block;
                position: fixed;
                inset: 0;
                z-index: 1090;
                background: rgba(0, 0, 0, 0.5);
                opacity: 0;
                pointer-events: none;
                transition: opacity .28s ease;
            }
            .sidebar-overlay.show { opacity: 1; pointer-events: auto; }
            body.sidebar-open { overflow: hidden; }

            /* leave room for the fixed burger button */
            .main-content {
                margin-left: 0;
                padding: 76px 16px 28px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .sidebar, .sidebar-overlay { transition: none !important; }
        }

        @media (max-width: 640px) {
            .form-grid {
                grid-template-columns: 1fr;
            }

            .profile-hero {
                padding: 20px 18px;
            }

            .profile-hero-inner {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        /* Messenger-style notification badge for the Schedules menu */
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
    </style>
</head>
<body>
    <button class="mobile-sidebar-toggle" id="sidebarToggle" type="button" aria-label="Open navigation" aria-controls="appSidebar" aria-expanded="false" onclick="toggleSidebar()">
        <i class="bi bi-list" id="sidebarToggleIcon"></i>
    </button>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

    <aside class="sidebar" id="appSidebar">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="brand-logo">
            <p class="brand-name">Philippine Coconut Authority</p>
        </div>

        <ul class="nav-menu">
            <p class="nav-welcome">Welcome, <?php echo htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php">Dashboard</a></li>
            <li><a href="technician_farmers.php">Beneficiary List</a></li>
            <li><a href="allocate_resources.php">Allocate Seeds</a></li>
            <li><a href="technician_schedules.php">Schedules<?= scheduleNavBadge($pendingScheduleCount) ?></a></li>
            <li><a href="technician_reports.php">Reports</a></li>
            <li><a href="survival_rate.php">Survival Rate</a></li>
            <li><a href="technician_profile.php" class="active">Profile</a></li>
            <li><a href="technician_logout.php">Log Out</a></li>
        </ul>
    </aside>

    <main class="main-content">
        <div class="page-header">
            <h1>My Profile</h1>
            <span class="page-badge">Technician Account</span>
        </div>

        <?php if ($success_message !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($success_message); ?></div>
        <?php endif; ?>

        <?php if ($error_message !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <section class="profile-hero">
            <div class="profile-hero-inner">
                <div class="profile-picture-wrap">
                    <?php if (!empty($profile_image)): ?>
                        <img src="<?= htmlspecialchars($profile_image); ?>" alt="Profile picture" class="profile-picture">
                    <?php else: ?>
                        <div class="profile-initials"><?= htmlspecialchars(substr($profile_name, 0, 1) ?: 'T'); ?></div>
                    <?php endif; ?>
                </div>

                <div class="profile-copy">
                    <h2><?= $profile_name; ?></h2>
                    <p><?= $profile_username; ?></p>
                    <p class="mt-2"><i class="bi bi-geo-alt me-2"></i><?= $profile_location ?: 'Location not set'; ?></p>
                </div>
            </div>
        </section>

        <div class="card">
            <div class="card-header">
                <h3>Profile Details</h3>
            </div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data" action="technician_profile.php">
                    <div class="form-grid">
                        <div class="form-group full">
                            <label for="pfp">Profile Picture</label>
                            <div class="upload-box">
                                <input type="file" id="pfp" name="pfp" accept="image/*" class="input-file">
                                <small class="text-muted d-block mt-2" id="pfpNote">PNG, JPG, JPEG, WEBP only. Large photos are resized automatically.</small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="full_name">Full Name</label>
                            <input type="text" id="full_name" name="full_name" class="form-control" value="<?= htmlspecialchars($current_profile['full_name'] ?? ''); ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="username">Username</label>
                            <input type="text" id="username" name="username" class="form-control" value="<?= htmlspecialchars($current_profile['username'] ?? ''); ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="password">New Password</label>
                            <input type="password" id="password" name="password" class="form-control" placeholder="Leave blank to keep current password">
                        </div>

                        <div class="form-group">
                            <label for="gender">Gender</label>
                            <select id="gender" name="gender" class="form-select" required>
                                <option value="">Select gender</option>
                                <option value="Male" <?= (($current_profile['gender'] ?? '') === 'Male') ? 'selected' : ''; ?>>Male</option>
                                <option value="Female" <?= (($current_profile['gender'] ?? '') === 'Female') ? 'selected' : ''; ?>>Female</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="marital_status">Marital Status</label>
                            <select id="marital_status" name="marital_status" class="form-select" required>
                                <option value="">Select status</option>
                                <option value="Single" <?= (($current_profile['marital_status'] ?? '') === 'Single') ? 'selected' : ''; ?>>Single</option>
                                <option value="Married" <?= (($current_profile['marital_status'] ?? '') === 'Married') ? 'selected' : ''; ?>>Married</option>
                                <option value="Widowed" <?= (($current_profile['marital_status'] ?? '') === 'Widowed') ? 'selected' : ''; ?>>Widowed</option>
                                <option value="Separated" <?= (($current_profile['marital_status'] ?? '') === 'Separated') ? 'selected' : ''; ?>>Separated</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="province">Province</label>
                            <input type="text" id="province" name="province" class="form-control" value="<?= htmlspecialchars($current_profile['province'] ?? ''); ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="municipality">Municipality</label>
                            <input type="text" id="municipality" name="municipality" class="form-control" value="<?= htmlspecialchars($current_profile['municipality'] ?? ''); ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="barangay">Barangay</label>
                            <input type="text" id="barangay" name="barangay" class="form-control" value="<?= htmlspecialchars($current_profile['barangay'] ?? ''); ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="contact_number">Contact Number</label>
                            <input type="text" id="contact_number" name="contact_number" class="form-control" value="<?= htmlspecialchars($current_profile['contact_number'] ?? ''); ?>" required>
                        </div>
                    </div>

                    <div class="btn-actions">
                        <button type="reset" class="btn btn-outline-pca">Reset</button>
                        <button type="submit" name="save_profile" value="1" class="btn btn-primary-pca">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    // Shrink large photos in the browser so they fit the server's upload limit (XAMPP default is 2MB).
    (function () {
        var input = document.getElementById('pfp');
        var note  = document.getElementById('pfpNote');
        if (!input || !window.DataTransfer || !window.FileReader) return;
        var LIMIT = 1.5 * 1024 * 1024, MAX_SIDE = 1280;

        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) return;
            if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
                if (note) note.textContent = 'Please choose a JPG, PNG or WEBP image.';
                input.value = '';
                return;
            }
            if (file.size <= LIMIT) {
                if (note) note.textContent = 'Selected: ' + file.name + ' (' + (file.size / 1024).toFixed(0) + ' KB)';
                return;
            }
            if (note) note.textContent = 'Resizing photo...';
            var reader = new FileReader();
            reader.onload = function (e) {
                var img = new Image();
                img.onload = function () {
                    var scale = Math.min(1, MAX_SIDE / Math.max(img.width, img.height));
                    var canvas = document.createElement('canvas');
                    canvas.width = Math.round(img.width * scale);
                    canvas.height = Math.round(img.height * scale);
                    var ctx = canvas.getContext('2d');
                    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
                    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                    canvas.toBlob(function (blob) {
                        if (!blob) { if (note) note.textContent = 'Could not resize this photo. Please pick a smaller one.'; input.value = ''; return; }
                        var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                        var dt = new DataTransfer();
                        dt.items.add(new File([blob], name, { type: 'image/jpeg' }));
                        input.files = dt.files;
                        if (note) note.textContent = 'Selected: ' + name + ' (resized to ' + (blob.size / 1024).toFixed(0) + ' KB)';
                    }, 'image/jpeg', 0.85);
                };
                img.onerror = function () { if (note) note.textContent = 'Could not read this image. Please pick another one.'; input.value = ''; };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        });
    })();
    </script>
    <script>
    (function () {
        var MOBILE_MAX = 991; // keep in sync with the CSS media query
        function els() {
            return {
                sidebar: document.getElementById('appSidebar'),
                overlay: document.getElementById('sidebarOverlay'),
                btn: document.getElementById('sidebarToggle'),
                icon: document.getElementById('sidebarToggleIcon')
            };
        }
        function setSidebar(open) {
            var e = els();
            if (!e.sidebar) return;
            e.sidebar.classList.toggle('open', open);
            if (e.overlay) e.overlay.classList.toggle('show', open);
            document.body.classList.toggle('sidebar-open', open);
            if (e.btn) {
                e.btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                e.btn.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
            }
            if (e.icon) {
                e.icon.classList.toggle('bi-list', !open);
                e.icon.classList.toggle('bi-x-lg', open);
            }
        }
        window.openSidebar = function () { setSidebar(true); };
        window.closeSidebar = function () { setSidebar(false); };
        window.toggleSidebar = function () {
            var e = els();
            setSidebar(!(e.sidebar && e.sidebar.classList.contains('open')));
        };

        var sb = document.getElementById('appSidebar');
        if (sb) {
            sb.addEventListener('click', function (ev) {
                if (ev.target.closest('a')) setSidebar(false);
            });
        }
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') setSidebar(false);
        });
        window.addEventListener('resize', function () {
            if (window.innerWidth > MOBILE_MAX) setSidebar(false);
        });
        window.addEventListener('pageshow', function () { setSidebar(false); });
    })();
    </script>
</body>
</html>
<?php
session_start();
require_once './database/db_connect.php';

/* ---------------------------------------------------------------
 * ACCESS: ADMIN (all beneficiaries) or TECHNICIAN (own beneficiaries)
 * ---------------------------------------------------------------
 * ADJUST these if your technician login uses different names.
 * ------------------------------------------------------------- */
const TECH_HOME_URL   = 'technician_dashboard.php'; // technician's home page
const TECH_LOGOUT_URL = 'logout.php';

$is_admin        = isset($_SESSION['admin_id']);
$session_tech_id = (int)($_SESSION['technician_id'] ?? $_SESSION['tech_id'] ?? 0);
$is_technician   = !$is_admin && $session_tech_id > 0;

if (!$is_admin && !$is_technician) {
    header("Location: login.php");
    exit;
}

$full_name = $_SESSION['full_name'] ?? ($is_admin ? 'Admin' : 'Technician');

function normalizeProfilePicPath($rawPath) {
    if (empty($rawPath)) {
        return '';
    }
    $path = preg_replace('#^(\.\./)+#', '', $rawPath);
    return ltrim($path, '/');
}

/* ---------------------------------------------------------------
 * ADMIN: EDIT / DELETE BENEFICIARY  (added)
 * ------------------------------------------------------------- */
function benBackUrl(): string {
    global $is_technician;
    $tid = $is_technician ? 0 : (int)($_POST['return_technician_id'] ?? 0);
    $q   = trim($_POST['return_search'] ?? '');
    $params = [];
    if ($tid > 0)   $params['technician_id'] = $tid;
    if ($q !== '')  $params['search'] = $q;
    return 'farmers.php' . (empty($params) ? '' : '?' . http_build_query($params));
}

/* A technician may only touch beneficiaries assigned to them. Admin: no limit. */
function benCanManage($technicianIdOfRecord): bool {
    global $is_admin, $is_technician, $session_tech_id;
    if ($is_admin) return true;
    return $is_technician && $technicianIdOfRecord !== null && (int)$technicianIdOfRecord === $session_tech_id;
}

function benValidDate(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

/* UPDATE BENEFICIARY */
if (isset($_POST['ben_update'])) {
    $back = benBackUrl();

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
    $ncfrs_reg_no   = mb_substr(trim($_POST['ncfrs_reg_no'] ?? ''), 0, 50);
    $date_planted   = trim($_POST['date_planted'] ?? '');
    $num_trees      = trim($_POST['num_trees'] ?? '');
    $hectares       = trim($_POST['hectares'] ?? '');
    $username       = trim($_POST['username'] ?? '');
    $new_password   = $_POST['password'] ?? '';

    if ($id <= 0 || $first_name === '' || $last_name === '' || $barangay === '' || $municipality === '' || $province === '') {
        $_SESSION['error_message'] = "Please fill in first name, last name, barangay, municipality and province.";
        header("Location: $back"); exit;
    }
    if ($sex !== '' && !in_array($sex, ['M', 'F'], true)) {
        $_SESSION['error_message'] = "Please select a valid sex.";
        header("Location: $back"); exit;
    }
    if ($civil_status !== '' && !in_array($civil_status, ['Single', 'Married', 'Widowed', 'Separated'], true)) {
        $_SESSION['error_message'] = "Please select a valid civil status.";
        header("Location: $back"); exit;
    }
    if (($pwd !== '' && !in_array($pwd, ['Yes', 'No'], true)) || ($indigenous !== '' && !in_array($indigenous, ['Yes', 'No'], true))) {
        $_SESSION['error_message'] = "Invalid PWD / Indigenous value.";
        header("Location: $back"); exit;
    }
    if (($birthdate !== '' && !benValidDate($birthdate)) || ($date_planted !== '' && !benValidDate($date_planted))) {
        $_SESSION['error_message'] = "Please enter a valid date.";
        header("Location: $back"); exit;
    }
    if ($contact_number !== '' && !preg_match('/^09\d{9}$/', $contact_number)) {
        $_SESSION['error_message'] = "Please enter a valid Philippine mobile number (09xxxxxxxxx).";
        header("Location: $back"); exit;
    }
    if ($num_trees !== '' && !preg_match('/^\d+$/', $num_trees)) {
        $_SESSION['error_message'] = "Number of trees must be a whole number.";
        header("Location: $back"); exit;
    }
    if ($hectares !== '' && !is_numeric($hectares)) {
        $_SESSION['error_message'] = "Hectares must be a number.";
        header("Location: $back"); exit;
    }
    if ($username !== '' && (strlen($username) < 4 || strlen($username) > 50)) {
        $_SESSION['error_message'] = "Username must be between 4-50 characters!";
        header("Location: $back"); exit;
    }
    if ($new_password !== '' && strlen($new_password) < 8) {
        $_SESSION['error_message'] = "Password must be at least 8 characters!";
        header("Location: $back"); exit;
    }

    try {
        $cur = $pdo->prepare("SELECT technician_id, province, municipality FROM farmers WHERE farmer_id = ?");
        $cur->execute([$id]);
        $current = $cur->fetch();
        if (!$current) {
            $_SESSION['error_message'] = "Beneficiary not found!";
            header("Location: $back"); exit;
        }
        if (!benCanManage($current['technician_id'])) {
            $_SESSION['error_message'] = "You are not allowed to edit this beneficiary.";
            header("Location: $back"); exit;
        }

        $accStmt = $pdo->prepare("SELECT username FROM farmer_accounts WHERE farmer_id = ?");
        $accStmt->execute([$id]);
        $hasAccount = (bool)$accStmt->fetch();

        if ($hasAccount && $username === '') {
            $_SESSION['error_message'] = "Username cannot be empty for a beneficiary that already has an account.";
            header("Location: $back"); exit;
        }
        if (!$hasAccount && $username !== '' && $new_password === '') {
            $_SESSION['error_message'] = "Enter a password (min. 8 characters) to create the login account.";
            header("Location: $back"); exit;
        }
        if (!$hasAccount && $username === '' && $new_password !== '') {
            $_SESSION['error_message'] = "Enter a username to create the login account.";
            header("Location: $back"); exit;
        }

        if ($username !== '') {
            $dup = $pdo->prepare("SELECT farmer_id FROM farmer_accounts WHERE username = ? AND farmer_id != ?");
            $dup->execute([$username, $id]);
            if ($dup->fetch()) {
                $_SESSION['error_message'] = "Username \"" . htmlspecialchars($username) . "\" already exists for another beneficiary!";
                header("Location: $back"); exit;
            }
        }

        // If the address moved to another covered municipality, follow the coverage rule.
        // If nobody covers it, keep the current technician rather than orphaning the record.
        $technician_id = $current['technician_id'] !== null ? (int)$current['technician_id'] : null;
        // Technicians never re-assign a beneficiary; only admins trigger the coverage rule.
        if ($is_admin && ($province !== $current['province'] || $municipality !== $current['municipality'])) {
            $tStmt = $pdo->prepare("SELECT technician_id FROM technician_municipalities WHERE province = ? AND municipality = ? LIMIT 1");
            $tStmt->execute([$province, $municipality]);
            $tRow = $tStmt->fetch();
            if ($tRow) $technician_id = (int)$tRow['technician_id'];
        }

        $pdo->beginTransaction();

        $upd = $pdo->prepare("UPDATE farmers SET
                last_name=?, first_name=?, middle_name=?, suffix=?, sex=?, birthdate=?, place_of_birth=?,
                civil_status=?, contact_number=?, house_no=?, region=?, province=?, municipality=?, barangay=?,
                pwd=?, indigenous=?, ncfrs_reg_no=?, date_planted=?, num_trees=?, hectares=?, technician_id=?
                WHERE farmer_id=?");
        $upd->execute([
            $last_name, $first_name, $middle_name !== '' ? $middle_name : null, $suffix !== '' ? $suffix : null,
            $sex !== '' ? $sex : null, $birthdate !== '' ? $birthdate : null, $place_of_birth !== '' ? $place_of_birth : null,
            $civil_status !== '' ? $civil_status : null, $contact_number !== '' ? $contact_number : null,
            $house_no !== '' ? $house_no : null, $region !== '' ? $region : null, $province, $municipality, $barangay,
            $pwd !== '' ? $pwd : null, $indigenous !== '' ? $indigenous : null,
            $ncfrs_reg_no !== '' ? $ncfrs_reg_no : null, $date_planted !== '' ? $date_planted : null,
            $num_trees !== '' ? (int)$num_trees : null, $hectares !== '' ? $hectares : null,
            $technician_id, $id
        ]);

        if ($username !== '') {
            if ($hasAccount) {
                if ($new_password !== '') {
                    $pdo->prepare("UPDATE farmer_accounts SET username=?, password=?, plain_password=? WHERE farmer_id=?")
                        ->execute([$username, password_hash($new_password, PASSWORD_DEFAULT), $new_password, $id]);
                } else {
                    $pdo->prepare("UPDATE farmer_accounts SET username=? WHERE farmer_id=?")
                        ->execute([$username, $id]);
                }
            } else {
                $pdo->prepare("INSERT INTO farmer_accounts (farmer_id, username, password, plain_password) VALUES (?, ?, ?, ?)")
                    ->execute([$id, $username, password_hash($new_password, PASSWORD_DEFAULT), $new_password]);
            }
        }

        $pdo->commit();
        $_SESSION['success_message'] = "Beneficiary updated successfully!";
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_message'] = "Database Error: " . htmlspecialchars($e->getMessage());
    }
    header("Location: $back"); exit;
}

/* DELETE BENEFICIARY */
if (isset($_POST['ben_delete'])) {
    $back = benBackUrl();
    $id   = (int)($_POST['ben_id'] ?? 0);

    if ($id > 0) {
        try {
            $stmt = $pdo->prepare("SELECT first_name, last_name, technician_id FROM farmers WHERE farmer_id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();

            if ($row && !benCanManage($row['technician_id'])) {
                $_SESSION['error_message'] = "You are not allowed to delete this beneficiary.";
            } elseif ($row) {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM farmer_accounts WHERE farmer_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM farmers WHERE farmer_id = ?")->execute([$id]);
                $pdo->commit();
                $_SESSION['success_message'] = "Beneficiary <strong>" . htmlspecialchars(trim($row['first_name'] . ' ' . $row['last_name'])) . "</strong> deleted successfully!";
            } else {
                $_SESSION['error_message'] = "Beneficiary not found!";
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // Usually a foreign key from allocations / scholarships / monitoring records
            $_SESSION['error_message'] = "Could not delete this beneficiary because other records (e.g. allocations, scholarships) still reference it. Details: " . htmlspecialchars($e->getMessage());
        }
    } else {
        $_SESSION['error_message'] = "Invalid beneficiary ID.";
    }
    header("Location: $back"); exit;
}

$selected_technician_id = $is_technician ? $session_tech_id : (int)($_GET['technician_id'] ?? 0);
$selected_search         = trim($_GET['search'] ?? '');

try {
    $technicianStmt = $pdo->prepare("
        SELECT t.technician_id,
               t.full_name,
               GROUP_CONCAT(DISTINCT tm2.municipality ORDER BY tm2.municipality ASC SEPARATOR ', ') AS municipalities,
               (SELECT COUNT(*) FROM farmers f2 WHERE f2.technician_id = t.technician_id) AS beneficiary_count
        FROM technicians t
        LEFT JOIN technician_municipalities tm2 ON tm2.technician_id = t.technician_id
        " . ($is_technician ? "WHERE t.technician_id = :own_tid" : "") . "
        GROUP BY t.technician_id, t.full_name
        ORDER BY t.full_name ASC
    ");
    $technicianStmt->execute($is_technician ? [':own_tid' => $session_tech_id] : []);
    $technicians = $technicianStmt->fetchAll();
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

$selected_technician = null;
foreach ($technicians as $tech) {
    if ((int)$tech['technician_id'] === $selected_technician_id) {
        $selected_technician = $tech;
        break;
    }
}

// An unknown/removed technician must not silently fall back to showing everyone.
if ($selected_technician_id > 0 && $selected_technician === null) {
    if ($is_technician) { header("Location: " . TECH_HOME_URL); exit; }
    header("Location: farmers.php");
    exit;
}

/* ---------------------------------------------------------------
 * PRINT MASTER LIST OF BENEFICIARIES
 *   ?print=all  -> every beneficiary the user may see
 *                  (admin: all technicians, technician: own only)
 *   ?print=tech -> only the selected technician's list (honours ?search=)
 * Login usernames/passwords are intentionally NOT printed.
 * ------------------------------------------------------------- */
if (isset($_GET['print'])) {
    date_default_timezone_set('Asia/Manila');
    $print_mode = ($_GET['print'] === 'tech' && $selected_technician_id > 0) ? 'tech' : 'all';

    $p_where  = [];
    $p_params = [];
    if ($is_technician) {
        $p_where[]  = "f.technician_id = ?";
        $p_params[] = $session_tech_id;
    } elseif ($print_mode === 'tech') {
        $p_where[]  = "f.technician_id = ?";
        $p_params[] = $selected_technician_id;
    }
    if ($print_mode === 'tech' && $selected_search !== '') {
        $p_where[] = "(f.first_name LIKE ? OR f.middle_name LIKE ? OR f.last_name LIKE ? OR f.contact_number LIKE ? OR CONCAT(f.first_name, ' ', f.last_name) LIKE ?)";
        $like = '%' . $selected_search . '%';
        array_push($p_params, $like, $like, $like, $like, $like);
    }

    try {
        $p_stmt = $pdo->prepare("SELECT f.*, COALESCE(t.full_name, 'Not Assigned') AS technician_name
                                 FROM farmers f
                                 LEFT JOIN technicians t ON f.technician_id = t.technician_id"
                                 . ($p_where ? " WHERE " . implode(" AND ", $p_where) : "") . "
                                 ORDER BY f.last_name ASC, f.first_name ASC, f.middle_name ASC");
        $p_stmt->execute($p_params);
        $print_rows = $p_stmt->fetchAll();
    } catch (PDOException $e) {
        die("Database Error: " . htmlspecialchars($e->getMessage()));
    }


    /* Logos for the printed header. Set a path below to force a specific file
     * (relative to this page), otherwise common folders are searched. */
    $logo_pca_path = '';   // e.g. 'assets/images/pca_logo.png'
    $logo_da_path  = '';   // e.g. 'assets/images/da_logo.png'

    $find_logo = function (string $forced, string $regex): string {
        if ($forced !== '' && file_exists(__DIR__ . '/' . $forced)) return $forced;
        foreach (['.', 'assets', 'assets/images', 'assets/img', 'images', 'img', 'image', 'uploads', 'logos', 'assets/logos'] as $dir) {
            $full = __DIR__ . '/' . $dir;
            if (!is_dir($full)) continue;
            foreach (scandir($full) as $f) {
                if (!preg_match('/\.(png|jpe?g|webp|svg|gif)$/i', $f)) continue;
                if (preg_match('/pfp|profile|avatar|user/i', $f)) continue;
                if (preg_match($regex, $f)) return ($dir === '.' ? '' : $dir . '/') . $f;
            }
        }
        return '';
    };
    $logo_pca = $find_logo($logo_pca_path, '/pca|coconut/i');
    $logo_da  = $find_logo($logo_da_path,  '/(^|[^a-z])da([^a-z]|$)|dept|department|agri/i');

    $print_title = 'Master List of Beneficiaries';
    if ($print_mode === 'tech' && $selected_technician) {
        $print_subtitle = 'Technician: ' . $selected_technician['full_name'];
    } elseif ($is_technician) {
        $print_subtitle = 'Technician: ' . ($selected_technician['full_name'] ?? $full_name);
    } else {
        $print_subtitle = 'All Technicians';
    }
    if ($print_mode === 'tech' && $selected_search !== '') {
        $print_subtitle .= ' | Search: "' . $selected_search . '"';
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($print_title) ?> - PCA</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; margin: 0; padding: 16px; }
        .toolbar { margin-bottom: 14px; }
        .toolbar button { padding: 7px 16px; font-size: 13px; cursor: pointer; margin-right: 6px; }
        .report-head { display: flex; align-items: center; justify-content: center; gap: 14px; margin-bottom: 12px; border-bottom: 2px solid #000; padding-bottom: 8px; }
        .report-head .logo { width: 80px; height: 80px; flex: 0 0 80px; display: flex; align-items: center; justify-content: center; }
        .report-head .logo img { max-width: 100%; max-height: 100%; object-fit: contain; }
        .report-head .center { flex: 0 1 auto; text-align: center; }
        .report-head .gov { font-size: 11px; }
        .report-head .org { font-size: 14px; font-weight: bold; letter-spacing: .5px; }
        .report-head h1 { font-size: 18px; margin: 6px 0 2px; }
        .report-head .sub { font-size: 12px; }
        .meta { display: flex; justify-content: space-between; margin: 8px 0; font-size: 11px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #444; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        td.num, th.num { text-align: center; width: 32px; }
        .empty { text-align: center; padding: 24px; }
        .foot { margin-top: 10px; font-size: 10px; color: #333; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print</button>
        <button type="button" onclick="window.close()">Close</button>
    </div>

    <div class="report-head">
        <?php if ($logo_pca): ?><div class="logo"><img src="<?= htmlspecialchars($logo_pca) ?>" alt="PCA logo"></div><?php endif; ?>
        <div class="center">
            <div class="gov">Republic of the Philippines</div>
            <div class="gov">Department of Agriculture</div>
            <div class="org">PHILIPPINE COCONUT AUTHORITY</div>
            <h1><?= htmlspecialchars($print_title) ?></h1>
            <div class="sub"><?= htmlspecialchars($print_subtitle) ?></div>
        </div>
        <?php if ($logo_da): ?><div class="logo"><img src="<?= htmlspecialchars($logo_da) ?>" alt="DA logo"></div><?php endif; ?>
    </div>

    <div class="meta">
        <div>Total beneficiaries: <strong><?= count($print_rows) ?></strong></div>
        <div>Date printed: <?= date('F d, Y h:i A') ?></div>
    </div>

    <table>
        <thead>
            <tr>
                <th class="num">No.</th>
                <th>Last Name</th>
                <th>First Name</th>
                <th>Middle Name</th>
                <th style="width:6%;">Sex</th>
                <th>Address</th>
                <th style="width:12%;">Contact No.</th>
                <th style="width:18%;">Assigned Technician</th>
            </tr>
        </thead>
        <tbody>
        <?php if ($print_rows): $n = 0; foreach ($print_rows as $r):
            $n++;
            $addr = implode(', ', array_filter([trim($r['house_no'] ?? ''), trim($r['barangay'] ?? ''), trim($r['municipality'] ?? ''), trim($r['province'] ?? '')]));
            $sexLabel = ($r['sex'] ?? '') === 'M' ? 'Male' : (($r['sex'] ?? '') === 'F' ? 'Female' : '');
        ?>
            <tr>
                <td class="num"><?= $n ?></td>
                <td><?= htmlspecialchars($r['last_name'] ?? '') ?></td>
                <td><?= htmlspecialchars($r['first_name'] ?? '') ?></td>
                <td><?= htmlspecialchars($r['middle_name'] ?? '') ?></td>
                <td><?= htmlspecialchars($sexLabel) ?></td>
                <td><?= htmlspecialchars($addr) ?></td>
                <td><?= htmlspecialchars($r['contact_number'] ?: 'N/A') ?></td>
                <td><?= htmlspecialchars($r['technician_name']) ?></td>
            </tr>
        <?php endforeach; else: ?>
            <tr><td colspan="8" class="empty">No beneficiaries found.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>
</body>
</html>
<?php
    exit;
}

$farmers      = [];
$total_farmers = 0;

if ($selected_technician_id > 0) {
    try {
        $where  = ["f.technician_id = ?"];
        $params = [$selected_technician_id];

        if ($selected_search !== '') {
            $where[] = "(f.first_name LIKE ? OR f.middle_name LIKE ? OR f.last_name LIKE ? OR f.contact_number LIKE ? OR CONCAT(f.first_name, ' ', f.last_name) LIKE ?)";
            $searchTerm = '%' . $selected_search . '%';
            array_push($params, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
        }

        $sql = "SELECT f.*,
                COALESCE(t.full_name, 'Not Assigned') as technician_name,
                t.contact_number as technician_contact,
                fa.username,
                fa.plain_password,
                (SELECT MIN(fal.date_distributed)
                 FROM farmer_allocations fal
                 WHERE fal.farmer_id = f.farmer_id) AS auto_date_received
                FROM farmers f
                LEFT JOIN technicians t ON f.technician_id = t.technician_id
                LEFT JOIN farmer_accounts fa ON f.farmer_id = fa.farmer_id
                WHERE " . implode(" AND ", $where) . "
                ORDER BY f.last_name ASC, f.first_name ASC, f.middle_name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $farmers = $stmt->fetchAll();

        foreach ($farmers as &$farmer_row) {
            $bare = normalizeProfilePicPath($farmer_row['profile_picture'] ?? '');
            $farmer_row['profile_picture_web']    = $bare;
            $farmer_row['profile_picture_exists'] = $bare !== '' && file_exists(__DIR__ . '/' . $bare);
        }
        unset($farmer_row);

        $total_stmt = $pdo->prepare("SELECT COUNT(*) as total FROM farmers WHERE technician_id = ?");
        $total_stmt->execute([$selected_technician_id]);
        $total_farmers = (int)($total_stmt->fetch()['total'] ?? 0);
    } catch (PDOException $e) {
        die("Database Error: " . htmlspecialchars($e->getMessage()));
    }
}

$success_message = $_SESSION['success_message'] ?? '';
$error_message   = $_SESSION['error_message'] ?? '';
unset($_SESSION['success_message'], $_SESSION['error_message']);

$self_url = 'farmers.php';
if ($is_admin && $selected_technician_id > 0) {
    $self_url .= '?technician_id=' . $selected_technician_id;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assigned Beneficiaries - PCA</title>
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
            background: white; padding: 16px 22px; border-radius: 14px; margin-bottom: 18px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.06); display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
        }
        .search-bar .input-group { flex: 1; min-width: 260px; }
        .search-bar .input-group-text { background: #2d6a4f; color: white; border: none; }
        .search-bar input[type="text"] { border: 2px solid #e9ecef; }
        .search-bar input[type="text"]:focus { border-color: #2d6a4f; box-shadow: 0 0 0 0.2rem rgba(45,106,79,0.25); }
        .search-bar .form-select { min-width: 280px; border-radius: 10px; }

        .readonly-note {
            background: #eaf4ee; border: 1px solid #b7e4c7; color: #1b4332;
            border-radius: 12px; padding: 12px 18px; margin-bottom: 20px; font-size: 0.95rem;
        }

        .tech-pick-card {
            background: #f8f9fa; border: 2px solid #e9ecef; border-radius: 14px;
            padding: 18px 20px; height: 100%; transition: all 0.25s;
        }
        .tech-pick-card:hover {
            border-color: #2d6a4f; background: #e8f5e8;
            transform: translateY(-3px); box-shadow: 0 8px 20px rgba(45,106,79,0.15);
        }

        table th { background: linear-gradient(135deg, #2d6a4f, #40916c); color: white; padding: 15px; }
        table td { padding: 15px; background: #f8f9fa; }
        tr.farmer-row { cursor: pointer; }
        tr.farmer-row:hover td { background: #e8f5e8; }

        .farmer-name {
            font-size: 1.2rem; font-weight: 700; color: #2d6a4f !important;
            display: block; text-decoration: none;
            transition: all 0.3s ease; padding: 5px 0;
        }
        tr.farmer-row:hover .farmer-name { color: #40916c !important; transform: translateX(8px); }
        .farmer-name i { color: #007bff; margin-right: 8px; }

        .list-avatar {
            width: 44px; height: 44px; border-radius: 50%; object-fit: cover;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        .list-avatar-placeholder {
            width: 44px; height: 44px; border-radius: 50%;
            background: linear-gradient(135deg, #2d6a4f, #40916c);
            display: flex; align-items: center; justify-content: center;
            color: white; font-weight: 700; font-size: 0.95rem;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }

        .profile-pic-large { width: 150px; height: 150px; border-radius: 50%; object-fit: cover; border: 5px solid rgba(255,255,255,0.3); box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .profile-pic-placeholder-large {
            width: 150px; height: 150px; border-radius: 50%;
            background: linear-gradient(135deg, #2d6a4f, #40916c);
            display: flex; align-items: center; justify-content: center;
            font-size: 4rem; color: white; border: 5px solid rgba(255,255,255,0.3); box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }
        .last-updated-badge { font-size: 0.75rem; padding: 4px 10px; border-radius: 20px; background: rgba(45, 106, 79, 0.1); color: #2d6a4f; font-weight: 600; }

        .form-control, .form-select { border-radius: 10px; }

        /* Scrollable modals whose body sits inside a <form> (edit / certificate).
           Bootstrap only scrolls .modal-body when it is a direct child of .modal-content. */
        .modal-dialog-scrollable .modal-content > form {
            display: flex; flex-direction: column;
            flex: 1 1 auto; min-height: 0; max-height: 100%; overflow: hidden;
        }
        .modal-dialog-scrollable .modal-content > form > .modal-body {
            flex: 1 1 auto; overflow-y: auto;
        }
        .section-divider { border-top: 2px solid #e9ecef; margin: 30px 0 0; padding-top: 20px; }
        .delete-confirm-icon {
            width: 72px; height: 72px; margin: 4px auto 18px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            background: #fff3cd; color: #dc3545; font-size: 2rem;
        }
        .delete-confirm-name { color: #dc3545; font-weight: 700; }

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
            background: linear-gradient(90deg, #2d6a4f, #40916c);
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
            .search-bar .form-select { min-width: 100%; }
            .toast-notification-container { left: 12px; right: 12px; max-width: none; }
        }
    </style>
</head>
<body>

<div class="toast-notification-container" id="toastContainer"></div>

<div class="sidebar">
    <div class="profile">Welcome,<br><strong><?= $is_admin ? 'ADMIN' : htmlspecialchars(strtoupper($full_name)) ?></strong></div>
    <div class="nav">
    <?php if ($is_technician): ?>
        <a href="<?= htmlspecialchars(TECH_HOME_URL) ?>">Dashboard</a>
        <a href="farmers.php">My Beneficiaries</a>
        <a href="<?= htmlspecialchars(TECH_LOGOUT_URL) ?>">Logout</a>
    <?php else: ?>
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php">Seedling Information</a>
        <a href="technicians.php">Technicians</a>
        <a href="admin_schedule.php">Schedule Management</a>
        <a href="distribution.php">Distribution</a>
        <a href="seedling_distribution_report.php">Variety Distribution Report</a>
        <a href="monitoring.php">Monitoring</a>
        <a href="user_activity.php">Active Users</a>
        <a href="survival_rate.php">Survival Rate Report</a>
        <a href="logout.php">Logout</a>
    <?php endif; ?>
    </div>
</div>

<div class="main">

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3 class="mb-1">
                    <?php if ($selected_technician): ?>
                        <i class="fas fa-users"></i> Beneficiaries &mdash; <?= htmlspecialchars($selected_technician['full_name']) ?>
                    <?php else: ?>
                        <i class="fas fa-users"></i> Assigned Beneficiaries
                    <?php endif; ?>
                </h3>
                <small>
                    <?php if ($selected_technician): ?>
                        <strong><?= count($farmers) ?></strong> of <strong><?= $total_farmers ?></strong> shown
                        <?php if ($selected_search !== ''): ?>
                            &middot; matching &ldquo;<?= htmlspecialchars($selected_search) ?>&rdquo;
                        <?php endif; ?>
                        <br>
                        <span class="text-white-50">Coverage: <?= htmlspecialchars($selected_technician['municipalities'] ?: 'No municipality assigned') ?></span>
                    <?php else: ?>
                        Select a technician to see the beneficiaries assigned to them.
                    <?php endif; ?>
                </small>
            </div>

            <div class="d-flex gap-2 flex-wrap">
                <?php if ($is_admin): ?>
                <a href="technicians.php" class="add-btn text-decoration-none" style="display:inline-flex;align-items:center;gap:6px;">
                    <i class="fas fa-arrow-left"></i> Back to Technicians
                </a>
                <?php endif; ?>
                <a href="farmers.php?print=all" target="_blank" rel="noopener" class="add-btn text-decoration-none" style="display:inline-flex;align-items:center;gap:6px;" title="Print the master list of all beneficiaries<?= $is_technician ? ' assigned to you' : '' ?>">
                    <i class="fas fa-print"></i> Print Master List
                </a>
                <?php if ($is_admin && $selected_technician): ?>
                <a href="farmers.php?<?= htmlspecialchars(http_build_query(array_filter(['print' => 'tech', 'technician_id' => $selected_technician_id, 'search' => $selected_search]))) ?>" target="_blank" rel="noopener" class="add-btn text-decoration-none" style="display:inline-flex;align-items:center;gap:6px;" title="Print only this technician's beneficiaries (honours the current search)">
                    <i class="fas fa-print"></i> Print This List
                </a>
                <?php endif; ?>
                <?php if ($is_admin && $selected_technician): ?>
                    <button type="button" class="add-btn" data-bs-toggle="modal" data-bs-target="#switchTechnicianModal">
                        <i class="fas fa-user-tie"></i> Switch Technician
                    </button>
                <?php endif; ?>
            </div>
        </div>

<?php if (!$selected_technician): ?>

        <div class="readonly-note">
            <i class="fas fa-info-circle me-1"></i>
            Beneficiaries are added by the assigned technician from their
            &ldquo;Beneficiary List&rdquo; page. Pick a technician below to see who they are responsible for.
            Admins can open a beneficiary to edit or delete their record and change their login.
        </div>

        <div class="row g-3">
            <?php foreach ($technicians as $tech): ?>
                <div class="col-md-6 col-lg-4">
                    <a href="farmers.php?technician_id=<?= (int)$tech['technician_id'] ?>"
                       class="text-decoration-none">
                        <div class="tech-pick-card">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($tech['full_name']) ?></div>
                                    <small class="text-muted d-block mt-1">
                                        <i class="fas fa-map-marker-alt me-1"></i>
                                        <?= htmlspecialchars($tech['municipalities'] ?: 'No municipality assigned') ?>
                                    </small>
                                </div>
                                <span class="badge bg-success rounded-pill flex-shrink-0">
                                    <?= (int)$tech['beneficiary_count'] ?>
                                </span>
                            </div>
                            <div class="text-success-emphasis small fw-semibold mt-3">
                                View beneficiaries <i class="fas fa-arrow-right ms-1"></i>
                            </div>
                        </div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>

<?php else: ?>

        <div class="readonly-note">
            <i class="fas fa-info-circle me-1"></i>
            Adding beneficiaries is handled by the assigned technician from their
            &ldquo;Beneficiary List&rdquo; page. This list shows beneficiaries assigned to
            <strong><?= htmlspecialchars($selected_technician['full_name']) ?></strong>.
            Click a beneficiary to view, edit, or delete their record and change their username or password.
            <?php if ($is_technician): ?>You can only manage beneficiaries assigned to you.<?php endif; ?>
        </div>

        <form method="GET" class="search-bar" id="beneficiarySearchForm">
            <?php if ($is_admin): ?>
            <input type="hidden" name="technician_id" value="<?= $selected_technician_id ?>">
            <?php endif; ?>

            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-search"></i></span>
                <input type="text" name="search" id="beneficiary_search" class="form-control"
                       placeholder="Search this technician's beneficiaries by name or contact number..."
                       value="<?= htmlspecialchars($selected_search) ?>">
            </div>

            <button type="submit" class="add-btn"><i class="fas fa-search"></i> Search</button>

            <?php if ($selected_search !== ''): ?>
                <a href="farmers.php<?= $is_admin ? '?technician_id=' . $selected_technician_id : '' ?>" class="btn btn-outline-secondary">
                    <i class="fas fa-times"></i> Clear Search
                </a>
            <?php endif; ?>
        </form>

        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th width="9%"><i class="fas fa-image me-1"></i> Photo</th>
                        <th width="26%"><i class="fas fa-user me-1"></i> Beneficiary Name</th>
                        <th width="24%"><i class="fas fa-map-marker-alt me-1"></i> Address</th>
                        <th width="12%"><i class="fas fa-phone me-1"></i> Contact</th>
                        <th width="29%"><i class="fas fa-id-badge me-1"></i> Login Account</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!empty($farmers)): ?>
                    <?php foreach ($farmers as $row):
                        $first_name  = htmlspecialchars($row['first_name']);
                        $middle_name = htmlspecialchars($row['middle_name'] ?? '');
                        $last_name   = htmlspecialchars($row['last_name']);
                        $full_name_display = "$first_name $last_name";
                        if ($middle_name) $full_name_display .= " <small>($middle_name)</small>";
                        $row_initials = strtoupper(substr($row['first_name'] ?? '', 0, 1) . substr($row['last_name'] ?? '', 0, 1));
                        $hasAccount   = !empty($row['username']);
                        $plainPass    = $row['plain_password'] ?? '';
                    ?>
                    <tr class="farmer-row" onclick="showProfile(<?= htmlspecialchars(json_encode($row), ENT_QUOTES) ?>)">
                        <td>
                            <?php if ($row['profile_picture_exists']): ?>
                                <img src="<?= htmlspecialchars($row['profile_picture_web']) ?>"
                                     alt="" class="list-avatar">
                            <?php else: ?>
                                <div class="list-avatar-placeholder"><?= $row_initials ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="farmer-name">
                                <i class="fas fa-user-circle"></i> <?= $full_name_display ?>
                            </span>
                        </td>
                        <td>
                            <strong><?= htmlspecialchars($row['barangay']) ?></strong><br>
                            <small><?= htmlspecialchars($row['municipality']) ?>, <?= htmlspecialchars($row['province']) ?></small>
                        </td>
                        <td><?= htmlspecialchars($row['contact_number'] ?: 'N/A') ?></td>
                        <td>
                            <?php if ($hasAccount): ?>
                                <div class="small">
                                    <div class="fw-semibold text-truncate" style="max-width:210px;" title="<?= htmlspecialchars($row['username']) ?>">
                                        <?= htmlspecialchars($row['username']) ?>
                                    </div>
                                    <?php if ($plainPass !== ''): ?>
                                        <div class="d-flex align-items-center gap-1 mt-1">
                                            <code class="pw-cell" data-pw="<?= htmlspecialchars($plainPass) ?>">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code>
                                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 pw-toggle" title="Show password">
                                                <i class="fas fa-eye"></i>
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 pw-copy" data-pw="<?= htmlspecialchars($plainPass) ?>" title="Copy password">
                                                <i class="fas fa-copy"></i>
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small"><i class="fas fa-lock"></i> Legacy &mdash; not retrievable</span>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <span class="badge bg-secondary">No Account</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center py-5">
                            <i class="fas fa-user-friends fa-3x text-muted mb-3"></i>
                            <h5 class="text-muted">
                                <?= $selected_search !== '' ? 'No beneficiaries matching &ldquo;' . htmlspecialchars($selected_search) . '&rdquo;' : 'No beneficiaries assigned yet' ?>
                            </h5>
                            <p class="text-muted mb-0">
                                <?= $selected_search !== ''
                                    ? 'Try a different search term.'
                                    : 'This technician has not added any beneficiaries yet.' ?>
                            </p>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

<?php endif; ?>
    </div>
</div>

<?php if ($is_admin): ?>
<!-- Switch Technician Modal -->
<div class="modal fade" id="switchTechnicianModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="fas fa-user-tie me-1"></i> Switch Technician</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3">
                    Currently viewing: <strong><?= htmlspecialchars($selected_technician['full_name'] ?? 'none') ?></strong>.
                    Choose another technician to go back.
                </p>
                <div class="list-group" id="switchTechList">
                    <?php foreach ($technicians as $tech): ?>
                        <a href="farmers.php?technician_id=<?= (int)$tech['technician_id'] ?>"
                           class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= (int)$tech['technician_id'] === $selected_technician_id ? 'active' : '' ?>">
                            <span>
                                <?= htmlspecialchars($tech['full_name']) ?>
                                <small class="d-block <?= (int)$tech['technician_id'] === $selected_technician_id ? '' : 'text-muted' ?>">
                                    <?= htmlspecialchars($tech['municipalities'] ?: 'No municipality assigned') ?>
                                </small>
                            </span>
                            <span class="badge <?= (int)$tech['technician_id'] === $selected_technician_id ? 'bg-light text-dark' : 'bg-success' ?>">
                                <?= (int)$tech['beneficiary_count'] ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <a href="technicians.php" class="btn btn-outline-secondary">
                    <i class="fas fa-arrow-left me-1"></i> Back to Technicians
                </a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>

<!-- Profile Modal -->
<div class="modal fade" id="profileModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-circle me-2"></i>Beneficiary Profile</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-4 text-center mb-3">
                        <div id="profilePicContainer" class="mb-3"></div>
                        <h4 id="profileName" class="mt-3 mb-1"></h4>
                        <p id="profileAddress" class="text-muted mb-2"></p>
                        <span id="lastUpdatedBadge" class="last-updated-badge" style="display: none;">
                            <i class="fas fa-clock me-1"></i>Recently Updated
                        </span>
                    </div>
                    <div class="col-md-8">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="fw-bold">Contact:</label>
                                <div id="profileContact" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Sex:</label>
                                <div id="profileSex" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Birthdate:</label>
                                <div id="profileBirthdate" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="fw-bold">Civil Status:</label>
                                <div id="profileCivilStatus" class="form-control bg-light"></div>
                            </div>
                            <div class="col-md-12">
                                <label class="fw-bold">Address:</label>
                                <div id="profileHouseNo" class="form-control bg-light"></div>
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
                                <label class="fw-bold"><i class="fas fa-user-tie me-1"></i>Assigned Technician:</label>
                                <div id="profileTechnician" class="form-control bg-light"></div>
                            </div>
                            <div class="col-12">
                                <label class="fw-bold">Account:</label>
                                <div id="profileAccount" class="form-control bg-light"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <hr class="my-3">

                <h6 class="text-success mb-3"><i class="fas fa-seedling me-1"></i>Registration &amp; Planting Details</h6>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="fw-bold form-label">NCFRS Reg. No.</label>
                        <div id="profileNcfrsRegNo" class="form-control bg-light"></div>
                    </div>
                    <div class="col-md-6">
                        <label class="fw-bold form-label">Number of Trees</label>
                        <div id="profileNumTrees" class="form-control bg-light"></div>
                    </div>
                    <div class="col-md-6">
                        <label class="fw-bold form-label">Hectares</label>
                        <div id="profileHectares" class="form-control bg-light"></div>
                    </div>
                    <div class="col-md-6">
                        <label class="fw-bold form-label">Date Received</label>
                        <div id="profileDateReceived" class="form-control bg-light"></div>
                    </div>
                    <div class="col-md-6">
                        <label class="fw-bold form-label">Date Planted</label>
                        <div id="profileDatePlanted" class="form-control bg-light"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger me-auto" onclick="openBeneficiaryDelete()"><i class="fas fa-trash"></i> Delete</button>
                <button type="button" class="btn btn-primary" onclick="editFromProfile()"><i class="fas fa-edit"></i> Edit</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Edit Beneficiary Modal -->
<div class="modal fade" id="editBeneficiaryModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-edit"></i> Edit Beneficiary</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="<?= htmlspecialchars($self_url) ?>" id="editBeneficiaryForm">
                <div class="modal-body">
                    <input type="hidden" name="ben_id" id="b_id">
                    <input type="hidden" name="return_technician_id" value="<?= $selected_technician_id ?>">
                    <input type="hidden" name="return_search" value="<?= htmlspecialchars($selected_search) ?>">

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">First Name <span class="text-danger">*</span></label>
                            <input type="text" name="first_name" id="b_first_name" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Middle Name</label>
                            <input type="text" name="middle_name" id="b_middle_name" class="form-control">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-bold">Last Name <span class="text-danger">*</span></label>
                            <input type="text" name="last_name" id="b_last_name" class="form-control" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Suffix</label>
                            <input type="text" name="suffix" id="b_suffix" class="form-control" maxlength="20">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Sex</label>
                            <select name="sex" id="b_sex" class="form-select">
                                <option value="">Select</option>
                                <option value="M">Male</option>
                                <option value="F">Female</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Birth Date</label>
                            <input type="date" name="birthdate" id="b_birthdate" class="form-control" max="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Place of Birth</label>
                            <input type="text" name="place_of_birth" id="b_place_of_birth" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Civil Status</label>
                            <select name="civil_status" id="b_civil_status" class="form-select">
                                <option value="">Select</option>
                                <option value="Single">Single</option>
                                <option value="Married">Married</option>
                                <option value="Widowed">Widowed</option>
                                <option value="Separated">Separated</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Contact Number</label>
                            <input type="text" name="contact_number" id="b_contact_number" class="form-control" placeholder="09xxxxxxxxx">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">PWD</label>
                            <select name="pwd" id="b_pwd" class="form-select">
                                <option value="">Select</option>
                                <option value="Yes">Yes</option>
                                <option value="No">No</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Indigenous</label>
                            <select name="indigenous" id="b_indigenous" class="form-select">
                                <option value="">Select</option>
                                <option value="Yes">Yes</option>
                                <option value="No">No</option>
                            </select>
                        </div>
                    </div>

                    <div class="section-divider mt-4">
                        <h6 class="text-primary mb-3"><i class="fas fa-map-marker-alt"></i> Address</h6>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">House No. / Street</label>
                                <input type="text" name="house_no" id="b_house_no" class="form-control">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Region</label>
                                <input type="text" name="region" id="b_region" class="form-control bg-light" readonly>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold">Province <span class="text-danger">*</span></label>
                                <select name="province" id="b_province" class="form-select" required>
                                    <option value="">Select province</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold">Municipality / City <span class="text-danger">*</span></label>
                                <select name="municipality" id="b_municipality" class="form-select" required disabled>
                                    <option value="">Select province first</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold">Barangay <span class="text-danger">*</span></label>
                                <select name="barangay" id="b_barangay" class="form-select" required disabled>
                                    <option value="">Select municipality first</option>
                                </select>
                            </div>
                        </div>
                        <div id="addrWarn" class="form-text text-danger d-none">
                            <i class="fas fa-triangle-exclamation"></i> Could not load the full address list (check the internet connection). The current address is kept.
                        </div>
                        <div class="form-text mt-2">
                            <i class="fas fa-info-circle"></i> If the municipality changes to one covered by another technician, the beneficiary is reassigned to that technician automatically.
                        </div>
                    </div>

                    <div class="section-divider mt-4">
                        <h6 class="text-primary mb-3"><i class="fas fa-seedling"></i> Registration &amp; Planting</h6>
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">NCFRS Reg. No.</label>
                                <input type="text" name="ncfrs_reg_no" id="b_ncfrs_reg_no" class="form-control" maxlength="50">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Number of Trees</label>
                                <input type="number" name="num_trees" id="b_num_trees" class="form-control" min="0" step="1">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Hectares</label>
                                <input type="number" name="hectares" id="b_hectares" class="form-control" min="0" step="0.01">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Date Planted</label>
                                <input type="date" name="date_planted" id="b_date_planted" class="form-control">
                            </div>
                        </div>
                    </div>

                    <div class="section-divider mt-4">
                        <h6 class="text-primary mb-3"><i class="fas fa-user-circle"></i> Account Information</h6>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Username</label>
                                <input type="text" name="username" id="b_username" class="form-control" minlength="4" maxlength="50" autocomplete="off">
                                <div class="form-text" id="b_account_hint">4-50 characters.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">New Password</label>
                                <input type="password" name="password" id="b_password" class="form-control" minlength="8" placeholder="Leave blank to keep current" autocomplete="new-password">
                                <div class="form-text">Minimum 8 characters (leave blank to keep existing)</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="ben_update" class="btn btn-primary"><i class="fas fa-save me-2"></i> Update</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Delete Beneficiary Confirmation Modal -->
<div class="modal fade" id="deleteBeneficiaryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow-lg">
            <form method="POST" action="<?= htmlspecialchars($self_url) ?>" id="deleteBeneficiaryForm">
                <input type="hidden" name="ben_id" id="b_delete_id">
                <input type="hidden" name="ben_delete" value="1">
                <input type="hidden" name="return_technician_id" value="<?= $selected_technician_id ?>">
                <input type="hidden" name="return_search" value="<?= htmlspecialchars($selected_search) ?>">
                <div class="modal-body text-center p-4">
                    <div class="delete-confirm-icon"><i class="fas fa-trash-can"></i></div>
                    <h5 class="mb-2">Delete beneficiary?</h5>
                    <p class="text-muted mb-4">Are you sure you want to delete <span class="delete-confirm-name" id="deleteBeneficiaryName"></span>? Their login account will be removed too. This action cannot be undone.</p>
                    <div class="d-flex justify-content-center gap-2">
                        <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger"><i class="fas fa-trash me-1"></i> Delete</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
let currentFarmerData = null;

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = value == null ? '' : String(value);
    return div.innerHTML;
}

function formatDisplayDate(dateString) {
    if (!dateString) return null;
    const d = new Date(dateString);
    if (isNaN(d.getTime())) return null;
    return d.toLocaleDateString('en-US', { month: 'long', day: '2-digit', year: 'numeric' });
}

function showProfile(data) {
    currentFarmerData = data;

    const first      = data.first_name || '';
    const middle     = data.middle_name || '';
    const last       = data.last_name || '';
    const sex        = data.sex || '';
    const birthdate  = data.birthdate || '';
    const civil      = data.civil_status || '';
    const house      = data.house_no || '';
    const brgy       = data.barangay || '';
    const mun        = data.municipality || '';
    const prov       = data.province || '';
    const contact    = data.contact_number || '';
    const pwd        = data.pwd || '';
    const indigenous = data.indigenous || '';
    const tech       = data.technician_name || '';
    const techContact = data.technician_contact || '';
    const account    = data.username || '';

    const initials = (first.charAt(0) + last.charAt(0)).toUpperCase();
    const profilePicContainer = document.getElementById('profilePicContainer');
    const lastUpdatedBadge = document.getElementById('lastUpdatedBadge');

    if (data.profile_picture_exists) {
        profilePicContainer.innerHTML = '<img src="' + escapeHtml(data.profile_picture_web) + '" alt="Profile Picture" class="profile-pic-large img-fluid">';
        lastUpdatedBadge.style.display = 'inline-flex';
    } else {
        profilePicContainer.innerHTML = '<div class="profile-pic-placeholder-large mx-auto">' + escapeHtml(initials) + '</div>';
        lastUpdatedBadge.style.display = 'none';
    }

    document.getElementById('profileName').textContent = first + ' ' + (middle ? middle + ' ' : '') + last;
    document.getElementById('profileAddress').textContent = brgy + ', ' + mun + ', ' + prov;
    document.getElementById('profileContact').textContent = contact || 'N/A';
    document.getElementById('profileSex').textContent = sex === 'M' ? 'Male' : sex === 'F' ? 'Female' : 'N/A';
    document.getElementById('profileBirthdate').textContent = birthdate ? new Date(birthdate).toLocaleDateString() : 'N/A';
    document.getElementById('profileCivilStatus').textContent = civil || 'N/A';
    document.getElementById('profileHouseNo').textContent = (house ? house + ', ' : '') + brgy + ', ' + mun + ', ' + prov;
    document.getElementById('profilePWD').textContent = pwd === 'Yes' ? 'Yes' : 'No';
    document.getElementById('profileIndigenous').textContent = indigenous === 'Yes' ? 'Yes' : 'No';

    document.getElementById('profileNcfrsRegNo').textContent = data.ncfrs_reg_no || 'Not provided';
    document.getElementById('profileNumTrees').textContent =
        (data.num_trees !== null && data.num_trees !== undefined && data.num_trees !== '') ? data.num_trees : 'Not provided';
    document.getElementById('profileHectares').textContent =
        (data.hectares !== null && data.hectares !== undefined && data.hectares !== '')
            ? (parseFloat(data.hectares).toFixed(2).replace(/\.?0+$/, '') + ' ha')
            : 'Not provided';
    document.getElementById('profileDateReceived').textContent = formatDisplayDate(data.auto_date_received) || 'Not yet received';
    document.getElementById('profileDatePlanted').textContent = formatDisplayDate(data.date_planted) || 'Not provided';

    const profileTechnicianEl = document.getElementById('profileTechnician');
    if (tech && tech !== 'Not Assigned') {
        profileTechnicianEl.innerHTML =
            '<span class="badge bg-success me-2">Assigned</span>' + escapeHtml(tech) +
            (techContact ? ' <span class="text-muted">(' + escapeHtml(techContact) + ')</span>' : '');
    } else {
        profileTechnicianEl.innerHTML =
            '<span class="badge bg-warning">Not Assigned</span> <span class="text-muted small">No technician currently covers this municipality</span>';
    }

    const profileAccountEl = document.getElementById('profileAccount');
    const plainPassword = data.plain_password || '';
    if (account && plainPassword) {
        profileAccountEl.innerHTML =
            '<div class="row g-2 align-items-center">'
            + '<div class="col-auto"><span class="text-muted small">Username</span><br><code>' + escapeHtml(account) + '</code></div>'
            + '<div class="col-auto"><span class="text-muted small">Password</span><br>'
            + '<code class="pw-cell" data-pw="' + escapeHtml(plainPassword) + '">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code></div>'
            + '<div class="col-auto">'
            + '<button type="button" class="btn btn-sm btn-outline-secondary pw-toggle" title="Show password"><i class="fas fa-eye"></i></button> '
            + '<button type="button" class="btn btn-sm btn-outline-secondary pw-copy" data-pw="' + escapeHtml(plainPassword) + '" title="Copy password"><i class="fas fa-copy"></i></button>'
            + '</div></div>';
    } else if (account) {
        profileAccountEl.innerHTML =
            '<span class="badge bg-success me-2">Active</span>Username: <strong>' + escapeHtml(account) + '</strong><br>'
            + '<span class="badge bg-warning text-dark mt-1"><i class="fas fa-lock"></i> Legacy account</span>'
            + ' <small class="text-muted">Password was stored hashed, so it cannot be displayed.</small>';
    } else {
        profileAccountEl.innerHTML = '<span class="badge bg-warning">No Account</span>';
    }

    new bootstrap.Modal(document.getElementById('profileModal')).show();
}

/* ---------- Address dropdowns: Province > Municipality > Barangay ----------
 * Data source (in order):
 *   1. window.region6Data  -> { "Iloilo": { "Oton": ["Alegre", ...], ... }, ... }  (if your page defines it)
 *   2. PSGC public API (psgc.gitlab.io) for Region VI provinces
 * Values saved are the visible names, exactly like the old text boxes.
 */
const REGION_VI_PROVINCES = ['Aklan', 'Antique', 'Capiz', 'Guimaras', 'Iloilo', 'Negros Occidental'];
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
    if (window.region6Data) {
        return Object.keys(region6Data).map(n => ({ name: n })).sort(byName);
    }
    let all = [];
    try { all = await psgcFetch('/provinces'); } catch (e) { $addr.warn().classList.remove('d-none'); }
    return REGION_VI_PROVINCES.map(n => {
        const hit = all.find(p => normName(p.name) === normName(n));
        return { name: n, code: hit ? hit.code : '' };
    });
}

async function getMunicipalities(provName, provCode) {
    if (window.region6Data) {
        const node = region6Data[provName] || {};
        const names = Array.isArray(node) ? node : Object.keys(node);
        return names.map(n => ({ name: (n && n.name) || n })).sort(byName);
    }
    if (!provCode) return [];
    const list = await psgcFetch('/provinces/' + provCode + '/cities-municipalities');
    return list.map(m => ({ name: m.name.replace(/^City of\s+/i, '') + (/^City of\s+/i.test(m.name) ? ' City' : ''), code: m.code }))
               .sort(byName);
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

/* ---------- Admin: edit / delete beneficiary ---------- */
function openBeneficiaryEdit(data) {
    const set = (id, v) => { document.getElementById(id).value = (v === null || v === undefined) ? '' : v; };
    set('b_id',             data.farmer_id);
    set('b_first_name',     data.first_name);
    set('b_middle_name',    data.middle_name);
    set('b_last_name',      data.last_name);
    set('b_suffix',         data.suffix);
    set('b_sex',            data.sex);
    set('b_birthdate',      data.birthdate);
    set('b_place_of_birth', data.place_of_birth);
    set('b_civil_status',   data.civil_status);
    set('b_contact_number', data.contact_number);
    set('b_pwd',            data.pwd);
    set('b_indigenous',     data.indigenous);
    set('b_house_no',       data.house_no);
    set('b_region',         data.region || 'Region VI (Western Visayas)');
    set('b_ncfrs_reg_no',   data.ncfrs_reg_no);
    set('b_num_trees',      data.num_trees);
    set('b_hectares',       data.hectares);
    set('b_date_planted',   data.date_planted);
    set('b_username',       data.username);
    set('b_password',       '');
    loadAddress(data);

    document.getElementById('b_account_hint').textContent = data.username
        ? '4-50 characters.'
        : 'No login account yet. Enter a username AND a password to create one.';

    bootstrap.Modal.getOrCreateInstance(document.getElementById('editBeneficiaryModal')).show();
}

function editFromProfile() {
    if (!currentFarmerData) return;
    const data = currentFarmerData;
    const profileModalEl = document.getElementById('profileModal');
    const profileModal = bootstrap.Modal.getInstance(profileModalEl);

    if (profileModal) {
        profileModalEl.addEventListener('hidden.bs.modal', function handler() {
            profileModalEl.removeEventListener('hidden.bs.modal', handler);
            openBeneficiaryEdit(data);
        });
        profileModal.hide();
    } else {
        openBeneficiaryEdit(data);
    }
}

function openBeneficiaryDelete() {
    if (!currentFarmerData) return;
    const data = currentFarmerData;
    document.getElementById('b_delete_id').value = data.farmer_id || '';
    document.getElementById('deleteBeneficiaryName').textContent =
        ((data.first_name || '') + ' ' + (data.last_name || '')).trim() || 'this beneficiary';

    const profileModalEl = document.getElementById('profileModal');
    const deleteModalEl = document.getElementById('deleteBeneficiaryModal');
    const profileModal = bootstrap.Modal.getInstance(profileModalEl);

    if (profileModal) {
        profileModalEl.addEventListener('hidden.bs.modal', function handler() {
            profileModalEl.removeEventListener('hidden.bs.modal', handler);
            bootstrap.Modal.getOrCreateInstance(deleteModalEl).show();
        });
        profileModal.hide();
    } else {
        bootstrap.Modal.getOrCreateInstance(deleteModalEl).show();
    }
}

document.addEventListener('input', function(e) {
    if (e.target.id === 'b_contact_number') {
        e.target.value = e.target.value.replace(/[^0-9]/g, '').slice(0, 11);
    }
    if (e.target.id === 'b_username') {
        e.target.value = e.target.value.replace(/[^a-zA-Z0-9\.\@\+\-_]/g, '');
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
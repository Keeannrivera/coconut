<?php
session_start();
require_once './database/db_connect.php';

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

$full_name = $_SESSION['full_name'] ?? 'Admin';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
require_once './database/inventory_batches.php';
$inventoryBatchesReady = ensureInventoryBatchSchema($pdo);

function cascadeDeleteRows(PDO $pdo, string $table, string $where, array $params, array &$counts, int $depth = 0): void
{
    if ($depth > 8) {
        throw new RuntimeException("Related records are nested too deeply to delete safely.");
    }

    $fkStmt = $pdo->prepare("SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND REFERENCED_TABLE_SCHEMA = DATABASE()
          AND REFERENCED_TABLE_NAME = ?");
    $fkStmt->execute([$table]);

    foreach ($fkStmt->fetchAll() as $fk) {
        if ($fk['TABLE_NAME'] === $table) { continue; } 
        cascadeDeleteRows(
            $pdo,
            $fk['TABLE_NAME'],
            "`{$fk['COLUMN_NAME']}` IN (SELECT `{$fk['REFERENCED_COLUMN_NAME']}` FROM `{$table}` WHERE {$where})",
            $params,
            $counts,
            $depth + 1
        );
    }

    $del = $pdo->prepare("DELETE FROM `{$table}` WHERE {$where}");
    $del->execute($params);
    if ($del->rowCount() > 0) {
        $counts[$table] = ($counts[$table] ?? 0) + $del->rowCount();
    }
}

function deleteSeedlingCascade(PDO $pdo, int $seedlingId, string $seedlingName): array
{
    $counts = [];

    $colStmt = $pdo->query("SELECT c.TABLE_NAME, c.COLUMN_NAME
        FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t
          ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
        WHERE c.TABLE_SCHEMA = DATABASE()
          AND t.TABLE_TYPE = 'BASE TABLE'
          AND c.TABLE_NAME <> 'coconut_seedlings'
          AND c.COLUMN_NAME IN ('seedling_id', 'seedling_name')");
    $linked = $colStmt->fetchAll();

    $pdo->beginTransaction();
    try {
        foreach ($linked as $col) {
            $value = ($col['COLUMN_NAME'] === 'seedling_id') ? $seedlingId : $seedlingName;
            cascadeDeleteRows($pdo, $col['TABLE_NAME'], "`{$col['COLUMN_NAME']}` = ?", [$value], $counts);
        }
        cascadeDeleteRows($pdo, 'coconut_seedlings', "`seedling_id` = ?", [$seedlingId], $counts);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    return $counts;
}

$message = '';
$stock_update_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'add_stock') {
        $seedling_id = (int)($_POST['seedling_id'] ?? 0);
        $quantity    = (int)($_POST['quantity'] ?? 0);
        $category    = 'seedling';
        $label       = 'Seedling';
        $batchChoice = trim((string)($_POST['inventory_batch_id'] ?? ''));
        $date_recv   = trim((string)($_POST['date_received'] ?? ''));
        $remarks     = trim((string)($_POST['batch_remarks'] ?? ''));

        if ($seedling_id <= 0 || $quantity <= 0) {
            $message = "❌ Please select an inventory item and a quantity greater than zero.";
        } else {
            try {
                $nameStmt = $pdo->prepare("SELECT seedling_name FROM coconut_seedlings WHERE seedling_id = ?");
                $nameStmt->execute([$seedling_id]);
                $seedling_name = (string)($nameStmt->fetchColumn() ?: '');

                $batchId = ($batchChoice === '' || $batchChoice === '0' || $batchChoice === 'new')
                    ? 0
                    : (int)$batchChoice;

                $receipt = recordInventoryReceipt($pdo, [
                    'inventory_batch_id' => $batchId,
                    'date_received'      => $date_recv,
                    'remarks'            => $remarks,
                    'seedling_id'        => $seedling_id,
                    'item_type'          => $category,
                    'quantity'           => $quantity,
                ]);

                $message = "✅ " . number_format($quantity) . " {$label}(s) received and recorded under "
                         . $receipt['batch_label'] . " — {$seedling_name}";

                $stockStmt = $pdo->prepare("SELECT available_stock FROM coconut_seedlings WHERE seedling_id = ?");
                $stockStmt->execute([$seedling_id]);
                $stock_update_message = $receipt['batch_label'] . " — " . $seedling_name . ": "
                    . number_format($quantity) . " {$label}(s) received | Stock on hand: "
                    . number_format((int)$stockStmt->fetchColumn());
            } catch (Throwable $e) {
                $message = "❌ " . $e->getMessage();
            }
        }

        header("Location: " . $_SERVER['PHP_SELF'] . "?msg=" . urlencode($message) . "&stock_update=" . urlencode($stock_update_message));
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete_seedling') {
        $seedling_id = (int)($_POST['seedling_id'] ?? 0);
        $token       = (string)($_POST['csrf_token'] ?? '');

        if (!hash_equals($_SESSION['csrf_token'], $token)) {
            $message = "❌ Your session expired. Please reload the page and try again.";
        } elseif ($seedling_id <= 0) {
            $message = "❌ Invalid seedling selected.";
        } else {
            try {
                $selStmt = $pdo->prepare("SELECT seedling_id, seedling_name, image_path
                                          FROM coconut_seedlings WHERE seedling_id = ?");
                $selStmt->execute([$seedling_id]);
                $target = $selStmt->fetch();

                if (!$target) {
                    $message = "❌ That seedling no longer exists.";
                } else {
                    $tName = (string)$target['seedling_name'];
                    $deleted = deleteSeedlingCascade($pdo, $seedling_id, $tName);

                    $img = (string)($target['image_path'] ?? '');
                    if ($img !== '' && strpos($img, 'images/seedlings/') === 0 && strpos($img, '..') === false
                        && preg_match('/-[0-9a-f]{8}\.(jpg|png|webp|gif)$/', $img)) {
                        $inUse = $pdo->prepare("SELECT COUNT(*) FROM coconut_seedlings WHERE image_path = ?");
                        $inUse->execute([$img]);
                        $file = __DIR__ . '/' . $img;
                        if ((int)$inUse->fetchColumn() === 0 && is_file($file)) {
                            @unlink($file);
                        }
                    }

                    $related = [];
                    foreach ($deleted as $tbl => $n) {
                        if ($tbl === 'coconut_seedlings') { continue; }
                        $related[] = str_replace('_', ' ', $tbl) . " ({$n})";
                    }
                    $message = "\"{$tName}\" was deleted"
                             . (empty($related)
                                 ? "."
                                 : " along with its related records: " . implode(', ', $related) . ".");
                }
            } catch (Throwable $e) {
                $message = "❌ Could not delete the seedling; no changes were made. " . $e->getMessage();
            }
        }

        header("Location: " . $_SERVER['PHP_SELF'] . "?msg=" . urlencode($message));
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'add_seedling') {
        $allowedTypes  = ['Hybrid', 'Dwarf', 'Tall'];
        $allowedMonths = ['January', 'February', 'March', 'April', 'May', 'June',
                          'July', 'August', 'September', 'October', 'November', 'December'];

        $new_type        = trim((string)($_POST['type'] ?? ''));
        $new_variety     = trim((string)($_POST['variety'] ?? ''));
        $new_location    = trim((string)($_POST['suitable_location'] ?? ''));
        $new_month_start = trim((string)($_POST['planting_month_start'] ?? ''));
        $new_month_end   = trim((string)($_POST['planting_month_end'] ?? ''));
        $new_description = trim((string)($_POST['description'] ?? ''));

        if (!in_array($new_type, $allowedTypes, true)
            || $new_variety === '' || $new_location === '' || $new_description === ''
            || !in_array($new_month_start, $allowedMonths, true)
            || !in_array($new_month_end, $allowedMonths, true)) {
            $message = "❌ Please complete all fields to add a new seedling.";
        } elseif (mb_strlen($new_variety) > 100) {
            $message = "❌ Variety must be 100 characters or fewer.";
        } else {
            try {
                $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM coconut_seedlings WHERE LOWER(seedling_name) = LOWER(?)");
                $dupStmt->execute([$new_variety]);

                if ((int)$dupStmt->fetchColumn() > 0) {
                    $message = "❌ A seedling named \"{$new_variety}\" already exists.";
                } else {
                    $imagePath   = null;
                    $savedFile   = null;
                    $uploadError = '';
                    $upload      = $_FILES['seedling_image'] ?? null;

                    if ($upload && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        $allowedImages = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

                        if ((int)$upload['error'] !== UPLOAD_ERR_OK) {
                            $uploadError = "Image upload failed. Please try again with a smaller file.";
                        } elseif ($upload['size'] > 5 * 1024 * 1024) {
                            $uploadError = "Image must be 5 MB or smaller.";
                        } else {
                            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
                            if (!isset($allowedImages[$mime]) || @getimagesize($upload['tmp_name']) === false) {
                                $uploadError = "Image must be a JPG, PNG, WEBP or GIF file.";
                            } else {
                                $uploadDir = __DIR__ . '/images/seedlings/';
                                if (!is_dir($uploadDir)) { @mkdir($uploadDir, 0755, true); }

                                $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $new_variety), '-'));
                                $slug = substr($slug !== '' ? $slug : 'seedling', 0, 40);
                                $fileName = $slug . '-' . bin2hex(random_bytes(4)) . '.' . $allowedImages[$mime];

                                if (move_uploaded_file($upload['tmp_name'], $uploadDir . $fileName)) {
                                    $savedFile = $uploadDir . $fileName;
                                    $imagePath = 'images/seedlings/' . $fileName;
                                } else {
                                    $uploadError = "Could not save the image. Check that images/seedlings is writable.";
                                }
                            }
                        }
                    }

                    if ($uploadError !== '') {
                        $message = "❌ " . $uploadError;
                    } else {
                        try {
                            $insStmt = $pdo->prepare("INSERT INTO coconut_seedlings
                                (seedling_name, type, variety, suitable_location, planting_month_start, planting_month_end, description, image_path, available_stock)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)");
                            $insStmt->execute([
                                $new_variety, $new_type, $new_variety, $new_location,
                                $new_month_start, $new_month_end, $new_description, $imagePath,
                            ]);
                            $message = "✅ New seedling added: {$new_variety} ({$new_type}). Use Add Inventory to record its stock.";
                        } catch (PDOException $e) {
                            // Don't leave an orphaned file behind if the insert failed.
                            if ($savedFile !== null && is_file($savedFile)) { @unlink($savedFile); }
                            throw $e;
                        }
                    }
                }
            } catch (PDOException $e) {
                $message = "❌ Database Error: " . $e->getMessage();
            }
        }

        header("Location: " . $_SERVER['PHP_SELF'] . "?msg=" . urlencode($message));
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'distribute_stock') {
        $seedling_name = trim($_POST['seedling_name'] ?? '');
        $quantity = (int)($_POST['quantity'] ?? 0);

        if (!empty($seedling_name) && $quantity > 0) {
            try {
                $stmt = $pdo->prepare("SELECT available_stock FROM coconut_seedlings WHERE seedling_name = ?");
                $stmt->execute([$seedling_name]);
                $row = $stmt->fetch();

                if ($row) {
                    if ($row['available_stock'] >= $quantity) {
                        $new_stock = (int)$row['available_stock'] - $quantity;

                        $stmt = $pdo->prepare("UPDATE coconut_seedlings SET available_stock = ? WHERE seedling_name = ?");
                        $stmt->execute([$new_stock, $seedling_name]);

                        $stmt = $pdo->prepare("INSERT IGNORE INTO technician_distributions (technician_id, seedling_name, quantity_distributed, date_distributed) VALUES (?, ?, ?, NOW())");
                        $stmt->execute(['TECH001', $seedling_name, $quantity]);

                        $message = "✅ Stock distributed! -{$quantity} from {$seedling_name}";
                        $stock_update_message = "New stock for {$seedling_name}: " . number_format($new_stock);
                    } else {
                        $message = "❌ Insufficient stock! Available: " . $row['available_stock'];
                    }
                }
            } catch (PDOException $e) {
                $message = "❌ Database Error: " . htmlspecialchars($e->getMessage());
            }
        }

        header("Location: " . $_SERVER['PHP_SELF'] . "?msg=" . urlencode($message) . "&stock_update=" . urlencode($stock_update_message));
        exit;
    }
}

if (isset($_GET['msg'])) {
    $message = urldecode($_GET['msg']);
}
if (isset($_GET['stock_update'])) {
    $stock_update_message = urldecode($_GET['stock_update']);
}

$categoryLabels = [
    'Hybrid' => 'PCA Coconut Hybrids',
    'Dwarf'  => 'Open Pollinated Coconut Varieties (Dwarf)',
    'Tall'   => 'Open Pollinated Coconut Varieties (Tall)',
];

try {
    $stmt = $pdo->query("SELECT * FROM coconut_seedlings
        WHERE type != 'Seednut'
        ORDER BY FIELD(type, 'Hybrid', 'Dwarf', 'Tall'), seedling_name ASC");
    $seedlings_data = $stmt->fetchAll();
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

$inventoryBatches    = $inventoryBatchesReady ? inventoryBatchList($pdo) : [];
$nextInventoryBatch  = $inventoryBatchesReady ? nextInventoryBatchNumber($pdo) : 1;
$inventoryBatchTotal = 0;
foreach ($inventoryBatches as $batchRow) {
    $inventoryBatchTotal += (int)$batchRow['received'];
}
$traceByItem = [];
if ($inventoryBatchesReady) {
    try {
        $trace = buildInventoryBatchTrace($pdo);
        foreach ($trace['batches'] as $traceLine) {
            $traceByItem[(int)$traceLine['inventory_batch_item_id']] = $traceLine;
        }
    } catch (Throwable $e) {
        $traceByItem = [];
    }
}

$batchDetails = [];
foreach ($inventoryBatches as $batchRow) {
    $lines  = [];
    $sum    = ['received' => 0, 'remaining' => 0, 'technicians' => 0, 'beneficiaries' => 0, 'died' => 0, 'live' => 0];
    foreach ($batchRow['varieties'] as $varietyRow) {
        $t        = $traceByItem[(int)$varietyRow['inventory_batch_item_id']] ?? null;
        $received = (int)$varietyRow['received'];
        $line = [
            'name'          => (string)($varietyRow['seedling_name'] ?: 'Unknown'),
            'variety'       => (string)($varietyRow['variety'] ?? ''),
            'received'      => $received,
            'remaining'     => $t ? (int)$t['remaining']   : $received,
            'technicians'   => $t ? (int)$t['distributed'] : 0,
            'beneficiaries' => $t ? (int)$t['planted']     : 0,
            'died'          => $t ? (int)$t['dead']        : 0,
            'live'          => $t ? (int)$t['alive']       : 0,
        ];
        foreach ($sum as $k => $_) { $sum[$k] += $line[$k]; }
        $lines[] = $line;
    }
    $batchDetails[(int)$batchRow['inventory_batch_id']] = [
        'label'     => (string)$batchRow['batch_label'],
        'date'      => $batchRow['date_received'] !== '' ? date('F d, Y', strtotime($batchRow['date_received'])) : '—',
        'remarks'   => (string)$batchRow['remarks'],
        'totals'    => $sum,
        'varieties' => $lines,
    ];
}

$today = date("F d, Y");
$time_now = date("h:i A");
$seedling_images = [
    "PCA 15-1 (CATD x LAGT)"        => "images/seedlings/PCA 15-1.png",
    "PCA 15-2 (MRD x TAGT)"         => "images/seedlings/PCA 15-2.png",
    "PCA 15-3 (MRD x BAYT)"         => "images/seedlings/PCA 15-3.jpg",
    "PCA 15-4 (CATD x TAGT)"        => "images/seedlings/PCA 15-4.jpg",
    "PCA 15-8 (TACD x BAOT)"        => "images/seedlings/PCA 15-5.jpg",
    "PCA 15-9 (TACD x TAGT)"        => "images/seedlings/PCA 15-6.jpg",
    "Aromatic Green Dwarf (AROD)"   => "images/seedlings/Aromatic Green Dwarf.jpg",
    "Galas Green Dwarf (GALD)"      => "images/seedlings/galas green Dwarf.jpg",
    "Tacunan Green Dwarf (TACD)"    => "images/seedlings/tacunan.jpg",
    "La Victoria Brown Dwarf (VIBD)"=> "images/seedlings/la victoria.jpg",
    "Baguer Green Dwarf (BAGD)"     => "images/seedlings/Baguer Green Dwarf.jpg",
    "Catigan Green Dwarf (CATD)"    => "images/seedlings/Catigan Green Dwarf.jpg",
    "Banga Green Dwarf (BAND)"      => "images/seedlings/Banga Green Dwarf.jpg",
    "Kapatagan Green Dwarf (KAPD)"  => "images/seedlings/kapatagan.jpg",
    "San Isidro Green Dwarf (SNID)" => "images/seedlings/san_isidro dwarf.png",
    "Makilala Green Dwarf (MAKD)"   => "images/seedlings/makilala_dwarf.png",
    "Kinabalan Green Dwarf (KIND)"  => "images/seedlings/kinabalan green dwarf.jpg",
    "Magtuod Green Dwarf (MAGD)"    => "images/seedlings/magtuod.jpg",
    "Aguinaldo Tall (AGDT)"         => "images/seedlings/Aguinaldo Tall.png",
    "Rennell Island Tall (RIT)"     => "images/seedlings/rennel island tall.png",
    "San Ramon Tall (SNRT)"         => "images/seedlings/san ramon tall.jpg",
    "Tagnanan Tall (TAGT)"          => "images/seedlings/tagnanan tall.png",
    "Laguna Tall (LAGT)"            => "images/seedlings/laguna tall.jpg",
    "Tampakan Tall (TPKT)"          => "images/seedlings/tampakan tall.png",
    "Baybay Tall (BAYT)"            => "images/seedlings/BAYBAY tall.jpg",
    "Venus Tall (VENT)"             => "images/seedlings/venus tall.png",
    "Gatusan Tall (GATT)"           => "images/seedlings/gatusan tall.png",
    "Zamboanga Tall (ZAMT)"         => "images/seedlings/zamboanga tall.png",
    "Salambuyan Tall (SALT)"        => "images/seedlings/salambuyan tall.png",
    "Bago Oshiro Tall (BAOT)"       => "images/seedlings/bago oshiro tall.png",
];

function get_seedling_image($seedling_name, $seedling_images, $db_image_path = null) {
    $image_path = $seedling_images[$seedling_name] ?? ($db_image_path ?: "images/seedlings/default.jpg");
    return file_exists($image_path) ? $image_path : "images/seedlings/default.jpg";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Coconut Seedling Information</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">

<style>
* { margin: 0; padding: 0; box-sizing: border-box; font-family: "Segoe UI", Arial, sans-serif; }
body { display: flex; background: #f1f5f3; color: #212529; font-size: 16px; line-height: 1.5; }
body.modal-open { overflow: hidden; }
h1, h4, h5, h6 { line-height: 1.25; }
button { font: inherit; cursor: pointer; }
strong { font-weight: 700; }

.ico { margin-right: 8px; }
.ico-sm { margin-right: 4px; }
.text-green { color: #2e7d32; }
.muted { color: #6c757d; }
.center { text-align: center; }

.sidebar {
    width: 250px; height: 100vh; background: linear-gradient(180deg, #1b4332, #2d6a4f);
    color: white; padding: 20px; position: fixed; overflow-y: auto;
}
.profile {
    text-align: center; font-size: 25px; margin-bottom: 25px; padding-bottom: 20px;
    border-bottom: 1px solid rgba(255,255,255,0.1);
}
.profile .welcome { font-size: 25px; opacity: 0.9; }
.profile strong { display: block; font-size: 27px; margin-top: 4px; letter-spacing: 0.5px; }

.nav a {
    display: block; width: 100%; text-align: left; padding: 12px; margin-bottom: 8px;
    color: white; text-decoration: none; border-radius: 8px; transition: 0.3s;
}
.nav a:hover { background: rgba(255,255,255,0.15); padding-left: 20px; }
.nav a.active { background: rgba(255,255,255,0.2); }

.main { margin-left: 250px; padding: 30px; width: 100%; min-width: 0; }
.header h1 { font-size: 22px; color: #1b4332; }

.toolbar {
    display: flex; justify-content: space-between; align-items: center;
    flex-wrap: wrap; gap: 8px; margin-bottom: 24px;
}
.filter-bar { display: flex; flex-wrap: wrap; gap: 8px; }

.btn {
    display: inline-block; padding: 6px 14px; border: 1px solid transparent; border-radius: 6px;
    font-size: 16px; line-height: 1.5; text-align: center; text-decoration: none;
    transition: background 0.2s, color 0.2s, border-color 0.2s;
}
.btn-success { background: #198754; border-color: #198754; color: #fff; }
.btn-success:hover { background: #157347; border-color: #146c43; }
.btn-outline-success { background: transparent; border-color: #198754; color: #198754; }
.btn-outline-success:hover { background: #198754; color: #fff; }
.btn-secondary { background: #6c757d; border-color: #6c757d; color: #fff; }
.btn-secondary:hover { background: #5c636a; }
.btn-danger { background: #c0392b; border-color: #c0392b; color: #fff; }
.btn-danger:hover { background: #a93226; border-color: #922b21; }
.btn-danger:disabled { opacity: .6; cursor: not-allowed; }
.btn-delete-seedling { margin-right: auto; }
.filter-btn { border-radius: 20px; }
.btn-view-batch { border-radius: 20px; font-size: 13px; padding: 3px 14px; white-space: nowrap; }

.add-stock-btn {
    background: linear-gradient(45deg, #2e7d32, #4caf50); border: none; padding: 12px 25px;
    border-radius: 25px; color: white; font-weight: 600; transition: all 0.3s;
    box-shadow: 0 4px 15px rgba(46,125,50,0.3);
}
.add-stock-btn:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(46,125,50,0.4); }

:focus-visible { outline: 3px solid rgba(46,125,50,0.5); outline-offset: 2px; }

.toolbar-actions { display: flex; flex-wrap: wrap; gap: 10px; }
.add-seedling-btn {
    background: #fff; border: 2px solid #2e7d32; padding: 10px 23px; border-radius: 25px;
    color: #2e7d32; font-weight: 600; transition: all 0.3s;
}
.add-seedling-btn:hover { background: #2e7d32; color: #fff; transform: translateY(-2px); }

.alert {
    position: relative; margin-top: 16px; padding: 14px 44px 14px 16px;
    border: 1px solid transparent; border-radius: 8px; transition: opacity 0.3s;
}
.alert.hiding { opacity: 0; }
.alert-info    { background: #cff4fc; border-color: #b6effb; color: #055160; }
.alert-warning { background: #fff3cd; border-color: #ffecb5; color: #664d03; text-align: center; }
.alert-light   { background: #fefefe; border-color: #dee2e6; color: #495057; }
.alert-close {
    position: absolute; top: 10px; right: 12px; width: 28px; height: 28px;
    background: none; border: none; font-size: 22px; line-height: 1; color: inherit; opacity: 0.6;
}
.alert-close:hover { opacity: 1; }

.stock-updated {
    background: linear-gradient(135deg, #d4edda, #c3e6cb); border: 2px solid #28a745;
    border-radius: 15px; padding: 20px 44px 20px 20px; margin-bottom: 25px; color: #155724;
    animation: pulse 2s infinite;
}
.stock-updated .row { display: flex; align-items: center; gap: 16px; }
.stock-updated .big-ico { font-size: 32px; color: #28a745; }
.stock-updated h5 { font-size: 20px; margin-bottom: 4px; }
@keyframes pulse { 0% { transform: scale(1); } 50% { transform: scale(1.02); } 100% { transform: scale(1); } }
@media (prefers-reduced-motion: reduce) { .stock-updated { animation: none; } }

.stock-badge { display: inline-block; font-size: 12px; padding: 6px 12px; border-radius: 20px; font-weight: 600; }
.stock-high   { background: #d4edda; color: #155724; }
.stock-medium { background: #fff3cd; color: #856404; }
.stock-low    { background: #f8d7da; color: #721c24; }
.stock-zero   { background: #f8f9fa; color: #6c757d; }

.panel {
    background: #fff; border-radius: 15px; padding: 20px 22px; margin-bottom: 25px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08); border-left: 4px solid #2e7d32;
}
.panel-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.panel-head h5 { font-size: 20px; color: #1b4332; }
.panel-note { color: #6c757d; font-size: 13px; margin-bottom: 16px; }

.table-wrap { width: 100%; overflow-x: auto; }
.data-table { width: 100%; border-collapse: collapse; }
.data-table th, .data-table td { padding: 6px 8px; text-align: left; vertical-align: middle; border-bottom: 1px solid #dee2e6; }
.data-table th.center, .data-table td.center { text-align: center; }
.batch-ledger-table thead th {
    font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #1b4332;
    background: #eef4f0; border-bottom: 2px solid #2e7d32; white-space: nowrap;
}
.batch-ledger-table tbody td { font-size: 14px; }
.batch-ledger-table .remarks { color: #6c757d; font-size: 12px; }

.batch-stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; }
.batch-stat { background: #f8f9fa; border-left: 4px solid #2e7d32; border-radius: 12px; padding: 14px 16px; }
.batch-stat .lbl { font-size: 12px; font-weight: 600; color: #1b4332; text-transform: uppercase; letter-spacing: .3px; }
.batch-stat .val { font-size: 1.6rem; font-weight: 700; color: #212529; line-height: 1.2; }
.batch-stat.stat-dead { border-left-color: #c0392b; }
.batch-stat.stat-dead .val { color: #c0392b; }
.batch-stat.stat-live { border-left-color: #1e8449; }
.batch-stat.stat-live .val { color: #1e8449; }
.batch-stat.stat-survival { border-left-color: #1565c0; }
.batch-stat.stat-survival .val { color: #1565c0; }
.batch-total-row td { background: #eef4f0; font-weight: 700; border-top: 2px solid #2e7d32; }

.category-header {
    width: 100%; margin: 30px 0 12px; padding-bottom: 8px; border-bottom: 3px solid #2e7d32;
    color: #1b4332; font-size: 1.15rem; font-weight: 700;
}
.category-header:first-of-type { margin-top: 0; }
.category-header i { color: #2e7d32; margin-right: 8px; }

.seed-group-row { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
.seed-card {
    position: relative; border: none; border-radius: 15px; overflow: hidden; cursor: pointer;
    transition: 0.3s; background: white; box-shadow: 0 4px 12px rgba(0,0,0,0.08); height: 100%;
}
.seed-card:hover { transform: translateY(-6px); }
.seed-img { display: block; width: 100%; height: 180px; object-fit: contain; background: #e6ece8; }
.stock-display { position: absolute; top: 10px; right: 10px; z-index: 10; }
.card-body { padding: 16px; text-align: center; }
.card-title { font-size: 20px; margin-bottom: 8px; }
.badge-type {
    display: inline-block; background: #2e7d32; color: #fff; padding: 6px 10px;
    border-radius: 20px; font-size: 12px; font-weight: 700; line-height: 1;
}

.modal {
    position: fixed; inset: 0; z-index: 1050; display: none; overflow-y: auto;
    background: rgba(0,0,0,0.5); padding: 28px 16px;
}
.modal.open { display: block; animation: fadeIn 0.2s; }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
.modal-dialog { width: 100%; max-width: 500px; margin: 0 auto; }
.modal-dialog.xl { max-width: 1140px; }
.modal-content {
    display: flex; flex-direction: column; background: #fff; border-radius: 20px;
    box-shadow: 0 20px 60px rgba(0,0,0,0.3); overflow: hidden;
}
.modal-header {
    display: flex; justify-content: space-between; align-items: center; gap: 12px;
    padding: 16px 20px; color: #fff; background: linear-gradient(135deg, #1b4332, #2d6a4f);
}
.modal-header.green { background: #198754; }
.modal-header.danger { background: #c0392b; }
#deleteSeedlingModal { z-index: 1060; }
.delete-warn.danger-note { background: #f8d7da; color: #842029; }
.delete-warn { background: #fff3cd; color: #664d03; border-radius: 8px; padding: 8px 12px; margin-top: 10px; font-size: 14px; }
.modal-title { font-size: 20px; font-weight: 500; }
.modal-close {
    flex: none; width: 32px; height: 32px; border: none; border-radius: 50%;
    background: rgba(255,255,255,0.15); color: #fff; font-size: 22px; line-height: 1;
}
.modal-close:hover { background: rgba(255,255,255,0.3); }
.modal-body { padding: 24px 28px; }
.modal-footer { display: flex; justify-content: flex-end; gap: 8px; padding: 12px 28px 24px; }
#addStockModal .modal-body { padding: 20px; }
#addStockModal .modal-footer { padding: 12px 20px 20px; }

.seedling-img-large {
    display: block; width: 100%; height: 300px; object-fit: contain; background: #e6ece8;
    border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); margin-bottom: 24px;
}
.info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; }
.info-item { background: #f8f9fa; padding: 20px; border-radius: 12px; border-left: 4px solid #2e7d32; }
.info-item.wide { margin-top: 24px; padding: 24px; }
.info-label { font-weight: 600; color: #1b4332; font-size: 0.95rem; margin-bottom: 8px; }
.info-value { color: #333; font-size: 1.1rem; line-height: 1.4; }

.modal-meta { color: #6c757d; font-size: 13px; margin-bottom: 16px; }
.modal-meta #b_remarks_wrap { margin-left: 16px; }
.modal-subhead { margin: 24px 0 8px; font-size: 16px; color: #1b4332; }
.modal-foot-note { color: #6c757d; font-size: 12px; margin-top: 16px; }

.form-group { margin-bottom: 16px; }
.form-group.tight { margin-bottom: 4px; }
.form-label { display: block; margin-bottom: 6px; font-weight: 700; }
.form-label small { font-weight: 400; font-size: 12px; color: #6c757d; }
.form-control {
    display: block; width: 100%; padding: 6px 12px; font-size: 16px; line-height: 1.5;
    color: #212529; background: #fff; border: 1px solid #ced4da; border-radius: 6px;
}
.form-control:focus { border-color: #4caf50; outline: 0; box-shadow: 0 0 0 3px rgba(46,125,50,0.2); }
.form-control:disabled { background: #e9ecef; }
.form-hint { margin-top: 4px; font-size: 14px; color: #6c757d; }
#addStockModal .alert-light { margin-top: 0; margin-bottom: 16px; padding: 12px 16px; font-size: 13px; }

textarea.form-control { resize: vertical; min-height: 110px; }
.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.req { color: #c0392b; }
.img-preview { display: none; width: 100%; height: 160px; margin-top: 10px; object-fit: contain; background: #e6ece8; border-radius: 10px; }
.img-preview.show { display: block; }
#addSeedlingModal input[type="file"] { padding: 5px 8px; }
#addSeedlingModal .modal-body { padding: 20px; }
#addSeedlingModal .modal-footer { padding: 12px 20px 20px; }
@media (max-width: 992px) {
    .seed-group-row { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 768px) {
    body { display: block; }
    .sidebar { width: 100%; height: auto; position: relative; }
    .main { margin-left: 0; padding: 20px 16px; }
    .seed-group-row { grid-template-columns: 1fr; }
    .info-grid { grid-template-columns: 1fr; }
    .form-row { grid-template-columns: 1fr; }
    .modal-body { padding: 20px; }
}
</style>
</head>

<body>
<div class="sidebar">
    <div class="profile">
        <div class="welcome">Welcome,</div>
        <strong>ADMIN</strong>
    </div>
    <div class="nav">
        <a href="dashboard_pca.php">Dashboard</a>
        <a href="seedling_information.php" class="active">Seedling Information</a>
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
    <div class="header">
        <h1>Coconut Seedling Information</h1>

        <?php if (!empty($stock_update_message)): ?>
            <div class="stock-updated alert" role="alert" id="stockAlert">
                <div class="row">
                    <i class="fas fa-seedling big-ico"></i>
                    <div>
                        <h5>Inventory Updated!</h5>
                        <p><?= htmlspecialchars($stock_update_message) ?></p>
                    </div>
                </div>
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Dismiss">&times;</button>
            </div>
        <?php elseif (!empty($message)): ?>
            <div class="alert alert-info" role="alert">
                <?= htmlspecialchars($message) ?>
                <button type="button" class="alert-close" data-dismiss-alert aria-label="Dismiss">&times;</button>
            </div>
        <?php endif; ?>
    </div>

    <div class="toolbar">
        <div class="filter-bar">
            <button class="btn btn-success filter-btn" onclick="filterType('All', this)">All</button>
            <button class="btn btn-outline-success filter-btn" onclick="filterType('Hybrid', this)">PCA Coconut Hybrids</button>
            <button class="btn btn-outline-success filter-btn" onclick="filterType('Dwarf', this)">Open Pollinated (Dwarf)</button>
            <button class="btn btn-outline-success filter-btn" onclick="filterType('Tall', this)">Open Pollinated (Tall)</button>
        </div>
        <div class="toolbar-actions">
            <button type="button" class="add-seedling-btn" onclick="showModal('addSeedlingModal')">
                <i class="fas fa-seedling ico"></i>Add New Seedlings
            </button>
            <button class="add-stock-btn" onclick="showModal('addStockModal')">
                <i class="fas fa-plus ico"></i>Add Inventory
            </button>
        </div>
    </div>

    <?php if (count($inventoryBatches) > 0): ?>
    <div class="panel">
        <div class="panel-head">
            <h5><i class="fas fa-boxes-stacked ico"></i>Inventory Batches Received</h5>
            <span class="stock-badge stock-high">
                <i class="fas fa-seedling ico-sm"></i><?= number_format($inventoryBatchTotal) ?> received in total
            </span>
        </div>
        <p class="panel-note">
            Each delivery is recorded as one batch. Click <strong>View</strong> to see the full details of a
            batch: what was received, distributed, lost and still alive, per seedling variety.
        </p>
        <div class="table-wrap">
            <table class="data-table batch-ledger-table">
                <thead>
                    <tr>
                        <th>Batch</th>
                        <th>Date Received</th>
                        <th class="center">Total Quantity Received</th>
                        <th>Remarks</th>
                        <th class="center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inventoryBatches as $batchRow): ?>
                        <?php
                        $batchDate = $batchRow['date_received'] !== ''
                            ? date('M d, Y', strtotime($batchRow['date_received']))
                            : '—';
                        ?>
                        <tr>
                            <td>
                                <i class="fas fa-box ico text-green"></i>
                                <strong><?= htmlspecialchars($batchRow['batch_label']) ?></strong>
                            </td>
                            <td><?= htmlspecialchars($batchDate) ?></td>
                            <td class="center"><strong><?= number_format((int)$batchRow['received']) ?></strong></td>
                            <td class="remarks"><?= htmlspecialchars($batchRow['remarks']) ?></td>
                            <td class="center">
                                <button type="button" class="btn btn-outline-success btn-view-batch"
                                        onclick="viewBatch(<?= (int)$batchRow['inventory_batch_id'] ?>)">
                                    <i class="fas fa-eye ico-sm"></i>View
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($seedlings_data)):
        $shown_seedlings   = [];
        $current_group     = null;
        foreach ($seedlings_data as $row):
            $seedling_name = trim($row['seedling_name']);
            $seedling_key  = strtolower($seedling_name);
            if (isset($shown_seedlings[$seedling_key])) continue;
            $shown_seedlings[$seedling_key] = true;

            $type   = trim($row['type']);
            $stock  = (int)($row['available_stock'] ?? 0);
            $image  = get_seedling_image($seedling_name, $seedling_images, $row['image_path'] ?? null);
            $stock_class = $stock >= 100 ? 'stock-high' : ($stock >= 20 ? 'stock-medium' : ($stock > 0 ? 'stock-low' : 'stock-zero'));

            if ($type !== $current_group):
                if ($current_group !== null): 
                    echo '</div>';
                endif;
                $current_group = $type;
                $group_label = $categoryLabels[$type] ?? $type;
                ?>
                <h4 class="category-header seed-group-header" data-type="<?= htmlspecialchars($type) ?>">
                    <i class="fas fa-layer-group"></i><?= htmlspecialchars($group_label) ?>
                </h4>
                <div class="seed-group-row" data-type="<?= htmlspecialchars($type) ?>">
                <?php
            endif;
        ?>
        <div class="seed-item" data-type="<?= htmlspecialchars($type) ?>">
            <div class="seed-card"
                 onclick="openModal(
                     '<?= addslashes($seedling_name) ?>',
                     '<?= addslashes($row['type']) ?>',
                     '<?= addslashes($row['variety']) ?>',
                     '<?= addslashes($row['suitable_location']) ?>',
                     '<?= addslashes($row['planting_month_start'] . ' - ' . $row['planting_month_end']) ?>',
                     '<?= addslashes($row['description']) ?>',
                     '<?= addslashes($image) ?>',
<?= $stock ?>,
                     <?= (int)$row['seedling_id'] ?>
                  )">
                <img src="<?= htmlspecialchars($image) ?>" class="seed-img" alt="<?= htmlspecialchars($seedling_name) ?>">
                <div class="stock-display">
                    <span class="stock-badge <?= $stock_class ?>">
                        <i class="fas fa-seedling ico-sm"></i><?= number_format($stock) ?>
                    </span>
                </div>
                <div class="card-body">
                    <h5 class="card-title"><?= htmlspecialchars($seedling_name) ?></h5>
                    <span class="badge-type"><?= htmlspecialchars($type) ?></span>
                </div>
            </div>
        </div>
        <?php
        endforeach;
if ($current_group !== null): echo '</div>'; endif; 
else: ?>
        <div class="alert alert-warning">
            <i class="fas fa-info-circle ico"></i>No seedlings found in database.
        </div>
    <?php endif; ?>
</div>

<div class="modal" id="batchModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-box ico"></i><span id="b_title">Batch Details</span></h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <div class="modal-meta">
                    <i class="fas fa-calendar-alt ico-sm"></i>Received <strong id="b_date">-</strong>
                    <span id="b_remarks_wrap"><i class="fas fa-comment-dots ico-sm"></i><span id="b_remarks"></span></span>
                </div>

                <div class="batch-stat-grid" id="b_stats"></div>

                <h6 class="modal-subhead"><i class="fas fa-list ico"></i>Details per Seedling Variety</h6>
                <div class="table-wrap">
                    <table class="data-table batch-ledger-table">
                        <thead>
                            <tr>
                                <th>Seedling Variety</th>
                                <th class="center">Received</th>
                                <th class="center">Remaining in Batch</th>
                                <th class="center">To Technicians</th>
                                <th class="center">To Beneficiaries</th>
                                <th class="center">Died</th>
                                <th class="center">Alive</th>
                            </tr>
                        </thead>
                        <tbody id="b_varieties"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-success" data-close><i class="fas fa-check ico"></i>Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal" id="addSeedlingModal" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header green">
                <h5 class="modal-title"><i class="fas fa-seedling ico"></i>Add New Seedlings</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <form method="POST" id="addSeedlingForm" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="action" value="add_seedling">

                    <div class="form-group">
                        <label class="form-label" for="newSeedlingType">
                            <i class="fas fa-tag ico-sm text-green"></i>Type of Seedling <span class="req">*</span>
                        </label>
                        <select name="type" id="newSeedlingType" class="form-control" required>
                            <option value="">Choose type...</option>
                            <option value="Hybrid">PCA Coconut Hybrid</option>
                            <option value="Dwarf">Open Pollinated (Dwarf)</option>
                            <option value="Tall">Open Pollinated (Tall)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="newSeedlingVariety">
                            <i class="fas fa-seedling ico-sm text-green"></i>Variety <span class="req">*</span>
                        </label>
                        <input type="text" name="variety" id="newSeedlingVariety" class="form-control"
                               maxlength="100" required placeholder="e.g. Malayan Yellow Dwarf (MYD)">
                        <div class="form-hint">Also used as the seedling's name on the cards.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="newSeedlingLocation">
                            <i class="fas fa-map-marker-alt ico-sm text-green"></i>Suitable Location <span class="req">*</span>
                        </label>
                        <input type="text" name="suitable_location" id="newSeedlingLocation" class="form-control"
                               required placeholder="e.g. Lowland areas with full sun exposure">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="newSeedlingMonthStart">
                            <i class="fas fa-calendar-alt ico-sm text-green"></i>Planting Season <span class="req">*</span>
                        </label>
                        <div class="form-row">
                            <select name="planting_month_start" id="newSeedlingMonthStart" class="form-control" required aria-label="Planting season starts">
                                <option value="">From...</option>
                                <option value="January">January</option>
                                <option value="February">February</option>
                                <option value="March">March</option>
                                <option value="April">April</option>
                                <option value="May">May</option>
                                <option value="June">June</option>
                                <option value="July">July</option>
                                <option value="August">August</option>
                                <option value="September">September</option>
                                <option value="October">October</option>
                                <option value="November">November</option>
                                <option value="December">December</option>
                            </select>
                            <select name="planting_month_end" id="newSeedlingMonthEnd" class="form-control" required aria-label="Planting season ends">
                                <option value="">To...</option>
                                <option value="January">January</option>
                                <option value="February">February</option>
                                <option value="March">March</option>
                                <option value="April">April</option>
                                <option value="May">May</option>
                                <option value="June">June</option>
                                <option value="July">July</option>
                                <option value="August">August</option>
                                <option value="September">September</option>
                                <option value="October">October</option>
                                <option value="November">November</option>
                                <option value="December">December</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="newSeedlingDescription">
                            <i class="fas fa-info-circle ico-sm text-green"></i>Description <span class="req">*</span>
                        </label>
                        <textarea name="description" id="newSeedlingDescription" class="form-control"
                                  rows="4" required placeholder="Describe the seedling's characteristics and uses"></textarea>
                    </div>

                    <div class="form-group tight">
                        <label class="form-label" for="newSeedlingImage">
                            <i class="fas fa-image ico-sm text-green"></i>Seedling Image <small>(optional)</small>
                        </label>
                        <input type="file" name="seedling_image" id="newSeedlingImage" class="form-control"
                               accept="image/jpeg,image/png,image/webp,image/gif">
                        <div class="form-hint" id="newSeedlingImageHint">JPG, PNG, WEBP or GIF, up to 5 MB.</div>
                        <img id="newSeedlingPreview" class="img-preview" alt="Selected image preview">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-plus ico"></i>Add Seedling</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Stock Modal -->
<div class="modal" id="addStockModal" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header green">
                <h5 class="modal-title"><i class="fas fa-plus ico"></i>Add Inventory</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <form method="POST" id="addStockForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="add_stock">
                    <input type="hidden" name="category" id="stockCategoryInput" value="seedling">

                    <div class="alert alert-light">
                        <i class="fas fa-boxes-stacked ico-sm text-green"></i>
                        Every delivery is recorded as an <strong>inventory batch</strong>: the batch, the
                        seedling variety and the total quantity received. Distributions to technicians,
                        planting locations and survival are all traced back through this batch.
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="stockBatchSelect">
                            <i class="fas fa-box ico-sm text-green"></i>Inventory Batch
                        </label>
                        <select name="inventory_batch_id" id="stockBatchSelect" class="form-control" required>
                            <option value="0" data-is-new="1" selected>+ Start New Batch (Batch <?= (int)$nextInventoryBatch ?>)</option>
                            <?php foreach ($inventoryBatches as $batchRow): ?>
                                <?php
                                $batchVarietyCount = count($batchRow['varieties']);
                                $batchDate = $batchRow['date_received'] !== ''
                                    ? date('M d, Y', strtotime($batchRow['date_received']))
                                    : 'no date';
                                ?>
                                <option value="<?= (int)$batchRow['inventory_batch_id'] ?>" data-is-new="0">
                                    <?= htmlspecialchars($batchRow['batch_label']) ?>
                                    — received <?= htmlspecialchars($batchDate) ?>
                                    (<?= (int)$batchRow['received'] ?> in <?= (int)$batchVarietyCount ?> variet<?= $batchVarietyCount === 1 ? 'y' : 'ies' ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-hint" id="stockBatchHint">
                            <i class="fas fa-info-circle ico-sm"></i>A new batch will be opened for this delivery.
                        </div>
                    </div>

                    <div class="form-group" id="stockDateReceivedWrap">
                        <label class="form-label" for="stockDateReceived">
                            <i class="fas fa-calendar-alt ico-sm text-green"></i>Date Received
                        </label>
                        <input type="date" name="date_received" id="stockDateReceived" class="form-control"
                               value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="stockNameSelect">Select Inventory Item</label>
                        <select name="seedling_id" id="stockNameSelect" class="form-control" required>
                            <option value="">Choose item...</option>
                            <?php
                            try {
                                $stmt = $pdo->query("SELECT DISTINCT seedling_id, seedling_name, available_stock FROM coconut_seedlings WHERE type != 'Seednut' ORDER BY seedling_name");
                                $dropdown_seedlings = $stmt->fetchAll();
                            } catch (PDOException $e) {
                                $dropdown_seedlings = [];
                            }
                            foreach ($dropdown_seedlings as $s):
                            ?>
                            <option value="<?= (int)$s['seedling_id'] ?>"
                                    data-seedling-stock="<?= (int)$s['available_stock'] ?>">
                                <?= htmlspecialchars($s['seedling_name']) ?> (<?= number_format($s['available_stock']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="stockQuantityInput">Quantity Received</label>
                        <input type="number" name="quantity" id="stockQuantityInput" class="form-control" min="1" max="1000000" required placeholder="Enter quantity">
                    </div>
                    <div class="form-group tight" id="stockRemarksWrap">
                        <label class="form-label" for="stockBatchRemarks">Batch Remarks <small>(optional)</small></label>
                        <input type="text" name="batch_remarks" id="stockBatchRemarks" class="form-control" maxlength="255"
                               placeholder="e.g. Delivered by PCA Nursery, Zamboanga">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-plus ico"></i>Add Inventory</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal" id="seedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="m_title">Seedling Details</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <img id="m_img" src="" alt="Seedling" class="seedling-img-large">

                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-tag ico"></i>Type</div>
                        <div class="info-value" id="m_type">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-seedling ico"></i>Variety</div>
                        <div class="info-value" id="m_variety">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-map-marker-alt ico"></i>Suitable Location</div>
                        <div class="info-value" id="m_location">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-calendar-alt ico"></i>Planting Season</div>
                        <div class="info-value" id="m_month">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-warehouse ico"></i>Available Stock</div>
                        <div class="info-value" id="m_stock">-</div>
                    </div>
                </div>

                <div class="info-item wide">
                    <div class="info-label"><i class="fas fa-info-circle ico"></i>Description</div>
                    <div class="info-value" id="m_desc">-</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger btn-delete-seedling" onclick="showModal('deleteSeedlingModal')">
                    <i class="fas fa-trash ico"></i>Delete
                </button>
                <button type="button" class="btn btn-success" data-close>
                    <i class="fas fa-check ico"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Seedling Confirmation Modal -->
<div class="modal" id="deleteSeedlingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header danger">
                <h5 class="modal-title"><i class="fas fa-triangle-exclamation ico"></i>Delete Seedling</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <form method="POST" id="deleteSeedlingForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="delete_seedling">
                    <input type="hidden" name="seedling_id" id="del_seedling_id" value="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                    <p>Are you sure you want to delete <strong id="del_name"></strong> from the seedling catalogue?</p>
                    <p class="delete-warn" id="del_stock_warn">
                        <i class="fas fa-warehouse ico-sm"></i>It currently shows <strong id="del_stock">0</strong> seedlings in stock; that stock record will be removed too.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-trash ico"></i>Delete</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Stock Modal -->
<div class="modal" id="addStockModal" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header green">
                <h5 class="modal-title"><i class="fas fa-plus ico"></i>Add Inventory</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <form method="POST" id="addStockForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="add_stock">
                    <input type="hidden" name="category" id="stockCategoryInput" value="seedling">

                    <div class="alert alert-light">
                        <i class="fas fa-boxes-stacked ico-sm text-green"></i>
                        Every delivery is recorded as an <strong>inventory batch</strong>: the batch, the
                        seedling variety and the total quantity received. Distributions to technicians,
                        planting locations and survival are all traced back through this batch.
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="stockBatchSelect">
                            <i class="fas fa-box ico-sm text-green"></i>Inventory Batch
                        </label>
                        <select name="inventory_batch_id" id="stockBatchSelect" class="form-control" required>
                            <option value="0" data-is-new="1" selected>+ Start New Batch (Batch <?= (int)$nextInventoryBatch ?>)</option>
                            <?php foreach ($inventoryBatches as $batchRow): ?>
                                <?php
                                $batchVarietyCount = count($batchRow['varieties']);
                                $batchDate = $batchRow['date_received'] !== ''
                                    ? date('M d, Y', strtotime($batchRow['date_received']))
                                    : 'no date';
                                ?>
                                <option value="<?= (int)$batchRow['inventory_batch_id'] ?>" data-is-new="0">
                                    <?= htmlspecialchars($batchRow['batch_label']) ?>
                                    — received <?= htmlspecialchars($batchDate) ?>
                                    (<?= (int)$batchRow['received'] ?> in <?= (int)$batchVarietyCount ?> variet<?= $batchVarietyCount === 1 ? 'y' : 'ies' ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-hint" id="stockBatchHint">
                            <i class="fas fa-info-circle ico-sm"></i>A new batch will be opened for this delivery.
                        </div>
                    </div>

                    <div class="form-group" id="stockDateReceivedWrap">
                        <label class="form-label" for="stockDateReceived">
                            <i class="fas fa-calendar-alt ico-sm text-green"></i>Date Received
                        </label>
                        <input type="date" name="date_received" id="stockDateReceived" class="form-control"
                               value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="stockNameSelect">Select Inventory Item</label>
                        <select name="seedling_id" id="stockNameSelect" class="form-control" required>
                            <option value="">Choose item...</option>
                            <?php
                            try {
                                $stmt = $pdo->query("SELECT DISTINCT seedling_id, seedling_name, available_stock FROM coconut_seedlings WHERE type != 'Seednut' ORDER BY seedling_name");
                                $dropdown_seedlings = $stmt->fetchAll();
                            } catch (PDOException $e) {
                                $dropdown_seedlings = [];
                            }
                            foreach ($dropdown_seedlings as $s):
                            ?>
                            <option value="<?= (int)$s['seedling_id'] ?>"
                                    data-seedling-stock="<?= (int)$s['available_stock'] ?>">
                                <?= htmlspecialchars($s['seedling_name']) ?> (<?= number_format($s['available_stock']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="stockQuantityInput">Quantity Received</label>
                        <input type="number" name="quantity" id="stockQuantityInput" class="form-control" min="1" max="1000000" required placeholder="Enter quantity">
                    </div>
                    <div class="form-group tight" id="stockRemarksWrap">
                        <label class="form-label" for="stockBatchRemarks">Batch Remarks <small>(optional)</small></label>
                        <input type="text" name="batch_remarks" id="stockBatchRemarks" class="form-control" maxlength="255"
                               placeholder="e.g. Delivered by PCA Nursery, Zamboanga">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-plus ico"></i>Add Inventory</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Seedling Detail Modal -->
<div class="modal" id="seedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="m_title">Seedling Details</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <img id="m_img" src="" alt="Seedling" class="seedling-img-large">

                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-tag ico"></i>Type</div>
                        <div class="info-value" id="m_type">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-seedling ico"></i>Variety</div>
                        <div class="info-value" id="m_variety">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-map-marker-alt ico"></i>Suitable Location</div>
                        <div class="info-value" id="m_location">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-calendar-alt ico"></i>Planting Season</div>
                        <div class="info-value" id="m_month">-</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="fas fa-warehouse ico"></i>Available Stock</div>
                        <div class="info-value" id="m_stock">-</div>
                    </div>
                </div>

                <div class="info-item wide">
                    <div class="info-label"><i class="fas fa-info-circle ico"></i>Description</div>
                    <div class="info-value" id="m_desc">-</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger btn-delete-seedling" onclick="showModal('deleteSeedlingModal')">
                    <i class="fas fa-trash ico"></i>Delete
                </button>
                <button type="button" class="btn btn-success" data-close>
                    <i class="fas fa-check ico"></i>Close
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Seedling Confirmation Modal -->
<div class="modal" id="deleteSeedlingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header danger">
                <h5 class="modal-title"><i class="fas fa-triangle-exclamation ico"></i>Delete Seedling</h5>
                <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
            </div>
            <form method="POST" id="deleteSeedlingForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="delete_seedling">
                    <input type="hidden" name="seedling_id" id="del_seedling_id" value="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                    <p>Are you sure you want to delete <strong id="del_name"></strong> from the seedling catalogue?</p>
                    <p class="delete-warn" id="del_stock_warn">
                        <i class="fas fa-warehouse ico-sm"></i>It currently shows <strong id="del_stock">0</strong> seedlings in stock; that stock record will be removed too.
                    </p>
                    <p class="modal-foot-note">
                        This cannot be undone. Seedlings that already appear in inventory batches, distributions or
                        monitoring records can't be deleted, so those records stay accurate.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                    <button type="submit" class="btn btn-danger" id="del_confirm_btn">
                        <i class="fas fa-trash ico"></i>Yes, Delete
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
/* ---------- Tiny modal helper (replaces Bootstrap's JS) ---------- */
function showModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('open');
    el.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
    el.dispatchEvent(new Event('modal:show'));
}
function hideModal(el) {
    el.classList.remove('open');
    el.setAttribute('aria-hidden', 'true');
    if (!document.querySelector('.modal.open')) document.body.classList.remove('modal-open');
}

document.querySelectorAll('.modal').forEach(m => {
    // Close button / Cancel button
    m.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', () => hideModal(m)));
    // Click on the dark backdrop (but not inside the dialog)
    m.addEventListener('mousedown', e => { if (e.target === m) hideModal(m); });
});
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') document.querySelectorAll('.modal.open').forEach(hideModal);
});

/* ---------- Delete seedling: block double submits ---------- */
document.getElementById('deleteSeedlingForm').addEventListener('submit', e => {
    const id = document.getElementById('del_seedling_id').value;
    if (!id) { e.preventDefault(); return; }
    const btn = document.getElementById('del_confirm_btn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin ico"></i>Deleting...';
});

/* ---------- Alerts ---------- */
function dismissAlert(el) {
    if (!el) return;
    el.classList.add('hiding');
    setTimeout(() => el.remove(), 300);
}
document.querySelectorAll('[data-dismiss-alert]').forEach(b =>
    b.addEventListener('click', () => dismissAlert(b.closest('.alert')))
);

/* ---------- Seedling detail ---------- */
function openModal(name, type, variety, location, month, desc, img, stock, id) {
    document.getElementById("m_title").innerText    = name;
    document.getElementById("m_type").innerText     = type;
    document.getElementById("m_variety").innerText  = variety;
    document.getElementById("m_location").innerText = location;
    document.getElementById("m_month").innerText    = month;
    document.getElementById("m_desc").innerText     = desc;
    document.getElementById("m_img").src            = img;
    document.getElementById("m_stock").innerText    = stock.toLocaleString();
    document.getElementById('del_seedling_id').value = id;
    document.getElementById('del_name').textContent  = name;
    document.getElementById('del_stock_warn').style.display = stock > 0 ? '' : 'none';
    document.getElementById('del_stock').textContent = stock.toLocaleString();
    showModal('seedModal');
}

const batchDetails = <?= json_encode($batchDetails, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
const fmt = n => Number(n).toLocaleString();

function survivalRate(t) {
    const monitored = Number(t.live) + Number(t.died);
    if (monitored <= 0) return 'N/A';
    return (Number(t.live) / monitored * 100).toFixed(1) + '%';
}

function viewBatch(id) {
    const b = batchDetails[id];
    if (!b) return;

    document.getElementById('b_title').textContent = b.label;
    document.getElementById('b_date').textContent  = b.date;
    document.getElementById('b_remarks').textContent = b.remarks;
    document.getElementById('b_remarks_wrap').style.display = b.remarks ? '' : 'none';

    const stats = [
        ['Original Batch Quantity',               b.totals.received,      ''],
        ['Remaining Quantity in Batch',           b.totals.remaining,     ''],
        ['Distributed to Technicians',            b.totals.technicians,   ''],
        ['Distributed to Beneficiaries/Farmers',  b.totals.beneficiaries, ''],
        ['Seedlings that Died',                   b.totals.died,          'stat-dead'],
        ['Remaining Alive Seedlings',              b.totals.live,          'stat-live'],
        ['Survival Rate',                         survivalRate(b.totals), 'stat-survival'],
    ];
    const grid = document.getElementById('b_stats');
    grid.innerHTML = '';
    stats.forEach(([label, value, cls]) => {
        const box = document.createElement('div');
        box.className = 'batch-stat ' + cls;
        const l = document.createElement('div'); l.className = 'lbl'; l.textContent = label;
        const v = document.createElement('div'); v.className = 'val'; v.textContent = (typeof value === 'string') ? value : fmt(value);
        box.appendChild(l); box.appendChild(v);
        grid.appendChild(box);
    });

    // Per-variety figures
    const body = document.getElementById('b_varieties');
    body.innerHTML = '';
    const keys = ['received', 'remaining', 'technicians', 'beneficiaries', 'died', 'live'];

    if (!b.varieties.length) {
        body.innerHTML = '<tr><td colspan="7" class="center muted">No varieties recorded for this batch.</td></tr>';
    }
    b.varieties.forEach(v => {
        const tr = document.createElement('tr');
        const name = document.createElement('td');
        const strong = document.createElement('strong');
        strong.textContent = v.name;
        name.appendChild(strong);
        if (v.variety) name.appendChild(document.createTextNode(' • ' + v.variety));
        tr.appendChild(name);
        keys.forEach(k => {
            const td = document.createElement('td');
            td.className = 'center';
            td.textContent = fmt(v[k]);
            if (k === 'died' && v[k] > 0) td.style.color = '#c0392b';
            if (k === 'live' && v[k] > 0) td.style.color = '#1e8449';
            tr.appendChild(td);
        });
        body.appendChild(tr);
    });

    if (b.varieties.length > 1) {
        const tr = document.createElement('tr');
        tr.className = 'batch-total-row';
        const label = document.createElement('td');
        label.textContent = 'Batch Total';
        tr.appendChild(label);
        keys.forEach(k => {
            const td = document.createElement('td');
            td.className = 'center';
            td.textContent = fmt(b.totals[k]);
            tr.appendChild(td);
        });
        body.appendChild(tr);
    }

    showModal('batchModal');
}

/* ---------- Category filter ---------- */
function filterType(type, btn) {
    const filter = type.toLowerCase();

    document.querySelectorAll(".seed-item").forEach(item => {
        const itemType = item.dataset.type.toLowerCase().trim();
        item.style.display = (filter === "all" || itemType === filter) ? "block" : "none";
    });

    // Show/hide the category headers and their row wrappers together
    document.querySelectorAll(".seed-group-header, .seed-group-row").forEach(el => {
        const groupType = el.dataset.type.toLowerCase().trim();
        el.style.display = (filter === "all" || groupType === filter) ? "" : "none";
    });

    document.querySelectorAll(".filter-btn").forEach(b => {
        b.classList.remove("btn-success");
        b.classList.add("btn-outline-success");
    });
    btn.classList.remove("btn-outline-success");
    btn.classList.add("btn-success");
}

/* ---------- Add New Seedlings form ---------- */
function resetSeedlingPreview() {
    const preview = document.getElementById('newSeedlingPreview');
    const hint = document.getElementById('newSeedlingImageHint');
    if (preview) {
        if (preview.src.startsWith('blob:')) URL.revokeObjectURL(preview.src);
        preview.removeAttribute('src');
        preview.classList.remove('show');
    }
    if (hint) hint.textContent = 'JPG, PNG, WEBP or GIF, up to 5 MB.';
}

/* ---------- Add Inventory form ---------- */
// The date a batch was received and its remarks only make sense when a NEW
// batch is being opened; an existing batch already carries them.
function syncBatchFields() {
    const batchSelect = document.getElementById('stockBatchSelect');
    if (!batchSelect) return;
    const option = batchSelect.selectedOptions[0];
    const isNew = !option || option.getAttribute('data-is-new') === '1';

    const dateWrap = document.getElementById('stockDateReceivedWrap');
    const dateInput = document.getElementById('stockDateReceived');
    const remarksWrap = document.getElementById('stockRemarksWrap');
    const remarksInput = document.getElementById('stockBatchRemarks');
    const hint = document.getElementById('stockBatchHint');

    if (dateWrap) dateWrap.style.display = isNew ? '' : 'none';
    if (remarksWrap) remarksWrap.style.display = isNew ? '' : 'none';
    if (dateInput) dateInput.disabled = !isNew;
    if (remarksInput) remarksInput.disabled = !isNew;
    if (hint) {
        hint.innerHTML = isNew
            ? '<i class="fas fa-info-circle ico-sm"></i>A new batch will be opened for this delivery.'
            : '<i class="fas fa-info-circle ico-sm"></i>Added to the selected batch, which keeps its original date received.';
    }
}

document.addEventListener('DOMContentLoaded', function () {
    // Clean msg/stock_update out of the URL so a manual page refresh
    // re-requests a clean URL and doesn't re-trigger the notification.
    if (window.location.search) {
        const cleanUrl = window.location.pathname + window.location.hash;
        window.history.replaceState(null, '', cleanUrl);
    }

    const stockAlert = document.querySelector('.stock-updated');
    if (stockAlert) setTimeout(() => dismissAlert(stockAlert), 8000);

    const batchSelect = document.getElementById('stockBatchSelect');
    if (batchSelect) batchSelect.addEventListener('change', syncBatchFields);

    // Start a fresh batch each time the Add Inventory modal is opened.
    const addStockModalEl = document.getElementById('addStockModal');
    if (addStockModalEl) {
        addStockModalEl.addEventListener('modal:show', function () {
            const qtyInput = document.getElementById('stockQuantityInput');
            if (qtyInput) qtyInput.placeholder = 'Enter number of seedlings received';
            if (batchSelect) batchSelect.value = '0';
            syncBatchFields();
        });
    }

    // Always open the Add New Seedlings form empty.
    const addSeedlingModalEl = document.getElementById('addSeedlingModal');
    if (addSeedlingModalEl) {
        addSeedlingModalEl.addEventListener('modal:show', function () {
            document.getElementById('addSeedlingForm').reset();
            resetSeedlingPreview();
        });
    }

    const imageInput = document.getElementById('newSeedlingImage');
    if (imageInput) imageInput.addEventListener('change', function () {
        const file = this.files[0];
        const hint = document.getElementById('newSeedlingImageHint');
        const okTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        resetSeedlingPreview();
        if (!file) return;
        if (!okTypes.includes(file.type)) {
            hint.textContent = 'Please choose a JPG, PNG, WEBP or GIF image.';
            this.value = '';
        } else if (file.size > 5 * 1024 * 1024) {
            hint.textContent = 'That image is over 5 MB. Please choose a smaller one.';
            this.value = '';
        } else {
            const preview = document.getElementById('newSeedlingPreview');
            preview.src = URL.createObjectURL(file);
            preview.classList.add('show');
        }
    });

    syncBatchFields();
});
</script>
</body>
</html>
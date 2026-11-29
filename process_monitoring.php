<?php
session_start();
date_default_timezone_set('Asia/Manila');
if (!isset($_SESSION['technician_id'])) {
    if (!empty($_POST['_offline_sync_id'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Sign in online to synchronize saved reports.']);
        exit();
    }
    header('Location: technician_login.php');
    exit();
}
require_once '../database/db_connect.php';
require_once '../database/monitoring_visits.php';

/* ------------------------------------------------------------------
 * GET ?action=previous_groups&farmer_id=..&batch_id=..[&before_record_id=..]
 * Returns the groups from this beneficiary's latest earlier visit so the
 * form can show Previous / Change fields on 2nd and later visits.
 * ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'previous_groups') {
    header('Content-Type: application/json');
    $farmerId = (int)($_GET['farmer_id'] ?? 0);
    $batchId  = (int)($_GET['batch_id'] ?? 0);
    $beforeId = (int)($_GET['before_record_id'] ?? 0); // only when editing a record

    $own = $pdo->prepare('SELECT 1 FROM farmer_allocations
        WHERE farmer_id = ? AND technician_id = ? AND COALESCE(batch_id, 0) = ? LIMIT 1');
    $own->execute([$farmerId, $_SESSION['technician_id'], $batchId]);
    if (!$own->fetchColumn()) {
        echo json_encode(['has_previous' => false, 'groups' => []]);
        exit();
    }

    $sql = 'SELECT record_id, visit_date, surviving_seedlings, height, leaf_count,
                   leaf_color, pests, height_breakdown
            FROM monitoring_records
            WHERE farmer_id = ? AND COALESCE(batch_id, 0) = ?';
    $args = [$farmerId, $batchId];
    if ($beforeId > 0) {
        $sql .= ' AND record_id < ?';
        $args[] = $beforeId;
    }
    $sql .= ' ORDER BY visit_date DESC, record_id DESC LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    $prev = $stmt->fetch();

    if (!$prev) {
        echo json_encode(['has_previous' => false, 'groups' => []]);
        exit();
    }

    $groups = json_decode((string)$prev['height_breakdown'], true);
    if (!is_array($groups) || !$groups) {
        // Older records saved without groups: treat as a single group.
        $groups = [[
            'group_name' => 'Group 1',
            'quantity'   => (int)$prev['surviving_seedlings'],
            'height'     => $prev['height'],
            'leaf_count' => $prev['leaf_count'],
            'leaf_color' => $prev['leaf_color'],
            'pests'      => $prev['pests'],
        ]];
    }

    echo json_encode([
        'has_previous' => true,
        'visit_date'   => $prev['visit_date'],
        'groups'       => array_values($groups),
    ], JSON_UNESCAPED_UNICODE);
    exit();
}


function scoreGroupCondition(array $g): string
{
    $height    = $g['height']     ?? '';
    $leafCount = $g['leaf_count'] ?? '';

    $meetsGoodBasis =
        $height !== '' && is_numeric($height) && (float)$height >= 39.9 &&
        $leafCount !== '' && is_numeric($leafCount) && (int)$leafCount >= 3 &&
        ($g['leaf_color'] ?? '') === 'Green' &&
        ($g['pests'] ?? '') === 'No';

    if ($meetsGoodBasis) {
        return 'Good';
    }

    $fallback = monitoringGroupCondition($g);
    return $fallback === 'Good' ? 'At Risk' : $fallback;
}

function normalizeMonitoringBreakdown(array $rows): array
{
    $allowedColors = ['Green', 'Yellow', 'Brown'];
    $allowedPests  = ['Yes', 'No'];
    $asText = static function ($value): string {
        return is_scalar($value) ? trim((string)$value) : '';
    };

    $normalized = [];
    $usedNames = [];
    $position = -1;
    foreach ($rows as $raw) {
        $position++;
        if (!is_array($raw)) continue;
        $row = $raw;

        $quantity  = max(0, (int)$asText($raw['quantity'] ?? 0));
        $heightRaw = $asText($raw['height'] ?? '');
        $leafRaw   = $asText($raw['leaf_count'] ?? '');
        $color     = $asText($raw['leaf_color'] ?? '');
        $pest      = $asText($raw['pests'] ?? ($raw['pest'] ?? ''));

        $row['quantity']   = $quantity;
        $row['height']     = is_numeric($heightRaw) ? max(0.0, (float)$heightRaw) : '';
        $row['leaf_count'] = is_numeric($leafRaw) ? max(0, (int)$leafRaw) : '';
        $row['leaf_color'] = in_array($color, $allowedColors, true) ? $color : '';
        $row['pests']      = in_array($pest, $allowedPests, true) ? $pest : '';

        $groupName = trim($asText($raw['group_name'] ?? ($raw['label'] ?? '')));
        if ($groupName === '') {
            $groupName = 'Group ' . ($position + 1);
        } else {
            $candidate = $groupName;
            $suffix = 2;
            while (isset($usedNames[mb_strtolower($candidate)])) {
                $candidate = $groupName . ' ' . $suffix;
                $suffix++;
            }
            $groupName = $candidate;
        }
        $usedNames[mb_strtolower($groupName)] = true;
        $row['group_name'] = $groupName;

        /* The condition is scored here, from this group's own figures, and stored
         * alongside them. Reports read it back rather than each re-deriving it,
         * so what a group is shown to be cannot drift from what it was filed as. */
        $row['condition'] = scoreGroupCondition([
            'quantity'   => $row['quantity'],
            'height'     => $row['height'],
            'leaf_count' => $row['leaf_count'],
            'leaf_color' => $row['leaf_color'],
            'pests'      => $row['pests'],
        ]);

        $hasAnything = $row['quantity'] > 0
            || $row['height'] !== '' || $row['leaf_count'] !== ''
            || $row['leaf_color'] !== '' || $row['pests'] !== '';
        if ($hasAnything) {
            $normalized[] = $row;
        }
    }
    return $normalized;
}

/**
 * Reads the technician's per-group entries from the POST data.
 * Uses the JSON payload when present and valid; otherwise the array fields.
 */
function readMonitoringBreakdownFromPost(): array
{
    $rows = [];

    if (isset($_POST['height_breakdown_data']) && $_POST['height_breakdown_data'] !== '') {
        $decoded = json_decode($_POST['height_breakdown_data'], true);
        if (!is_array($decoded)) {
            // Legacy fallback for payloads that arrive with added slashes.
            $decoded = json_decode(stripslashes($_POST['height_breakdown_data']), true);
        }
        if (is_array($decoded)) {
            $rows = $decoded;
        }
    }

    if (empty($rows) && isset($_POST['height_group_quantity']) && is_array($_POST['height_group_quantity'])) {
        foreach ($_POST['height_group_quantity'] as $index => $qty) {
            $row = [
                'quantity'   => (int)($qty ?? 0),
                'height'     => $_POST['height_group_height'][$index] ?? '',
                'leaf_count' => $_POST['height_group_leaf_count'][$index] ?? '',
                'leaf_color' => $_POST['height_group_leaf_color'][$index] ?? '',
                'pests'      => $_POST['height_group_pests'][$index] ?? ''
            ];
            if (isset($_POST['height_group_name'][$index])) {
                $row['group_name'] = trim((string)$_POST['height_group_name'][$index]);
            }
            $rows[] = $row;
        }
    }

    return normalizeMonitoringBreakdown($rows);
}

/** Total quantity and quantity-weighted average height across the groups. */
function summarizeBreakdownTotals(array $rows): array
{
    $totalQuantity = 0;
    $heightQuantity = 0;
    $weightedHeight = 0.0;

    foreach ($rows as $row) {
        $quantity = (int)($row['quantity'] ?? 0);
        if ($quantity <= 0) continue;
        $totalQuantity += $quantity;
        if (($row['height'] ?? '') !== '') {
            $weightedHeight += $quantity * (float)$row['height'];
            $heightQuantity += $quantity;
        }
    }

    return [
        'quantity' => $totalQuantity,
        'height'   => $heightQuantity > 0 ? round($weightedHeight / $heightQuantity, 2) : null,
    ];
}

function summarizeMonitoringBreakdown(array $breakdown): array
{
    $totalQuantity = 0;
    $weightedLeafCount = 0;
    $leafColors = [];
    $pests = [];
    $criticalCount = 0;
    $atRiskCount = 0;
    $goodCount = 0;

    foreach ($breakdown as $row) {
        $quantity = max(0, (int)($row['quantity'] ?? 0));
        if ($quantity <= 0) continue;

        $totalQuantity += $quantity;
        if (($row['leaf_count'] ?? '') !== '') {
            $weightedLeafCount += $quantity * (int)$row['leaf_count'];
        }
        $leafColor = trim((string)($row['leaf_color'] ?? ''));
        if ($leafColor !== '') $leafColors[$leafColor] = true;
        $pest = trim((string)($row['pests'] ?? ''));
        if ($pest !== '') $pests[$pest] = true;

        /* Reuse the group condition already stored on each row, so the visit
         * summary and the per-group figures cannot disagree. */
        $condition = !empty($row['condition'])
            ? (string)$row['condition']
            : scoreGroupCondition($row);
        if ($condition === 'Critical') $criticalCount += $quantity;
        elseif ($condition === 'At Risk') $atRiskCount += $quantity;
        else $goodCount += $quantity;
    }

    $condition = 'Good';
    if ($totalQuantity > 0) {
        if ($criticalCount > 0 && $criticalCount >= $totalQuantity * 0.5) {
            $condition = 'Critical';
        } elseif ($atRiskCount > 0 && ($atRiskCount + $criticalCount) >= $totalQuantity * 0.3) {
            $condition = 'At Risk';
        } elseif ($criticalCount > 0) {
            $condition = 'Critical';
        } elseif ($atRiskCount > 0) {
            $condition = 'At Risk';
        }
    }

    return [
        'leaf_count' => $totalQuantity > 0 ? (int)round($weightedLeafCount / $totalQuantity) : null,
        'leaf_color' => count($leafColors) === 1 ? array_key_first($leafColors) : null,
        'pests' => count($pests) === 1 ? array_key_first($pests) : null,
        'critical_count' => $criticalCount,
        'at_risk_count' => $atRiskCount,
        'condition' => $condition,
    ];
}

function labelMonitoringGroups(array $rows): array
{
    $labeled = [];
    foreach (array_values($rows) as $position => $row) {
        $name = trim((string)($row['group_name'] ?? ''));
        $row['group_name'] = $name !== '' ? $name : 'Group ' . ($position + 1);
        $labeled[] = $row;
    }
    return $labeled;
}

/** Everything measured in the field, derived once from the POST data. */
function collectMonitoringMeasurements(): array
{
    $rows   = labelMonitoringGroups(readMonitoringBreakdownFromPost());
    $totals = summarizeBreakdownTotals($rows);

    $height = $totals['height'];
    if ($height === null && isset($_POST['height']) && $_POST['height'] !== '' && is_numeric($_POST['height'])) {
        $height = (float)$_POST['height'];
    }

    $json = null;
    if (!empty($rows)) {
        $encoded = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $json = $encoded !== false ? $encoded : null;
    }

    return [
        'rows'                 => $rows,
        'summary'              => summarizeMonitoringBreakdown($rows),
        'json'                 => $json,
        'group_quantity_total' => $totals['quantity'],
        'height'               => $height,
    ];
}
function collectDeathReasons(): array
{
    $allowed = deathReasonOptions();

    $reasons = isset($_POST['death_group_reason']) && is_array($_POST['death_group_reason'])
        ? $_POST['death_group_reason']
        : [];
    $quantities = isset($_POST['death_group_qty']) && is_array($_POST['death_group_qty'])
        ? $_POST['death_group_qty']
        : [];

    $groups = [];
    $errors = [];
    $quantityList = array_values($quantities);

    foreach (array_values($reasons) as $index => $candidate) {
        $reason = is_scalar($candidate) ? trim((string)$candidate) : '';
        $qty = isset($quantityList[$index]) ? $quantityList[$index] : 0;
        $qty = is_numeric($qty) ? (int)$qty : 0;

        if ($reason === '') {
            if ($qty > 0) {
                $errors[] = 'One of the cause lines is missing its cause.';
            }
            continue;
        }
        if (!in_array($reason, $allowed, true)) {
            continue;
        }
        if ($qty <= 0) {
            continue;
        }

        // One row per reason.
        if (isset($groups[$reason])) {
            $groups[$reason] += $qty;
            continue;
        }
        $groups[$reason] = $qty;
    }

    if (empty($groups)) {
        // Free text with no "Other" line has no quantity to belong to, so it
        // is dropped rather than stored unattributed.
        return ['json' => null, 'sum' => 0, 'errors' => $errors];
    }

    $other = isset($_POST['death_reason_other'])
        ? trim((string)$_POST['death_reason_other'])
        : '';
    if (mb_strlen($other) > 255) {
        $other = mb_substr($other, 0, 255);
    }
    if (!isset($groups['Other'])) {
        $other = '';
    }

    $groupList = [];
    $sum = 0;
    foreach ($groups as $reason => $quantity) {
        $groupList[] = ['reason' => $reason, 'quantity' => $quantity];
        $sum += $quantity;
    }

    $json = json_encode(
        ['causes' => array_keys($groups), 'other' => $other, 'groups' => $groupList],
        JSON_UNESCAPED_UNICODE
    );

    return ['json' => $json === false ? null : $json, 'sum' => $sum, 'errors' => $errors];
}

/** Returns a MySQL datetime string for a posted date, or null if missing/invalid. */
function parsePostedVisitDate(): ?string
{
    if (!isset($_POST['visit_date']) || trim((string)$_POST['visit_date']) === '') {
        return null;
    }
    $timestamp = strtotime((string)$_POST['visit_date']);
    return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
}

/**
 * Makes sure record_photos can say which seedling condition a photo belongs to.
 * Must run BEFORE any transaction is opened (ALTER TABLE commits implicitly).
 * Photos saved before this change keep NULL (condition not recorded).
 */
function ensureRecordPhotoConditionColumn(PDO $pdo): void
{
    $col = $pdo->query("SHOW COLUMNS FROM record_photos LIKE 'photo_condition'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE record_photos ADD COLUMN photo_condition VARCHAR(10) NULL DEFAULT NULL");
    }
}

/**
 * Saves the photos posted for a monitoring record and links each one to its
 * seedling condition in record_photos.photo_condition:
 *   alive_seedling_images[] -> 'alive'
 *   dead_seedling_images[]  -> 'dead'  (only kept when the record has dead seedlings)
 *   monitoring_images[]     -> NULL    (legacy single upload box, still accepted)
 * Works whether a box posts one file or many.
 */
function saveMonitoringPhotos(PDO $pdo, $record_id, int $dead_seedlings = 0): int
{
    // Number of chosen photos that could NOT be saved (too big for the server,
    // wrong type, upload error). Returned so the technician is told, not left
    // to assume every photo went through.
    $failed = 0;
    $upload_dir = '../images/monitoring_records/';
    $allowed_types = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];
    $max_files = 10;                 // per upload box, per report
    $max_size  = 10 * 1024 * 1024;   // 10 MB per photo

    $photoStmt = $pdo->prepare("INSERT INTO record_photos (record_id, photo_path, photo_condition) VALUES (?, ?, ?)");

    $boxes = [
        'alive_seedling_images' => 'alive',
        'dead_seedling_images'  => 'dead',
        'monitoring_images'     => null,
    ];

    foreach ($boxes as $field => $condition) {
        if (empty($_FILES[$field])) {
            continue;
        }
        // Dead-seedling photos only make sense when the record has dead seedlings.
        if ($condition === 'dead' && $dead_seedlings <= 0) {
            continue;
        }

        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        // Normalise to arrays so a single file and multiple files are handled the same way.
        $files = $_FILES[$field];
        $names = (array)$files['name'];
        $tmps  = (array)$files['tmp_name'];
        $errs  = (array)$files['error'];
        $sizes = (array)$files['size'];
        $saved = 0;

        foreach ($names as $i => $original_name) {
            $err = $errs[$i] ?? UPLOAD_ERR_NO_FILE;
            if ($err === UPLOAD_ERR_NO_FILE) continue;          // nothing chosen in this box
            if ($saved >= $max_files) { $failed++; continue; }
            if ($err !== UPLOAD_ERR_OK) { $failed++; continue; } // e.g. bigger than upload_max_filesize
            if (($sizes[$i] ?? 0) > $max_size) { $failed++; continue; }

            $tmp_name = $tmps[$i];
            if (!is_uploaded_file($tmp_name)) { $failed++; continue; }

            $mime = mime_content_type($tmp_name);
            if (!isset($allowed_types[$mime])) { $failed++; continue; }

            // Server-generated name (extension taken from the real MIME type, not the user's filename).
            $unique_name = date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $allowed_types[$mime];
            if (move_uploaded_file($tmp_name, $upload_dir . $unique_name)) {
                $photoStmt->execute([$record_id, $unique_name, $condition]);
                $saved++;
            } else {
                $failed++;
            }
        }
    }
    return $failed;
}

/** Returns the photo file names saved for a monitoring record (all conditions, for existing report code). */
function getMonitoringPhotos(PDO $pdo, $record_id): array
{
    $stmt = $pdo->prepare("SELECT photo_path FROM record_photos WHERE record_id = ? ORDER BY 1");
    $stmt->execute([$record_id]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Returns a record's photos split by seedling condition:
 * ['alive' => [...], 'dead' => [...], 'other' => [...]]  ('other' = saved before the split).
 */
function getMonitoringPhotosByCondition(PDO $pdo, $record_id): array
{
    $stmt = $pdo->prepare("SELECT photo_path, photo_condition FROM record_photos WHERE record_id = ? ORDER BY 1");
    $stmt->execute([$record_id]);
    $out = ['alive' => [], 'dead' => [], 'other' => []];
    foreach ($stmt->fetchAll() as $row) {
        $key = in_array($row['photo_condition'], ['alive', 'dead'], true) ? $row['photo_condition'] : 'other';
        $out[$key][] = $row['photo_path'];
    }
    return $out;
}


/* When the photos make the request bigger than PHP's post_max_size, PHP drops
 * ALL of $_POST and $_FILES, so nothing can be saved. Say so plainly. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    header('Location: technician_schedules.php?photos_failed=too_large');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action             = isset($_POST['action']) && $_POST['action'] === 'update' ? 'update' : 'create';
    $technician_id      = $_SESSION['technician_id'];
    $offlineSyncId      = trim((string)($_POST['_offline_sync_id'] ?? ''));

    try {
    ensureRecordPhotoConditionColumn($pdo);
    if ($offlineSyncId !== '') {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $offlineSyncId) || $action !== 'create') {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Invalid offline report identifier.']);
            exit();
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS technician_offline_sync (
            sync_id CHAR(36) NOT NULL PRIMARY KEY,
            technician_id INT NOT NULL,
            record_id INT NOT NULL,
            synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $syncedReport = $pdo->prepare('SELECT technician_id, record_id FROM technician_offline_sync WHERE sync_id = ?');
        $syncedReport->execute([$offlineSyncId]);
        $syncedRow = $syncedReport->fetch();
        if ($syncedRow && (string)$syncedRow['technician_id'] !== (string)$technician_id) {
            http_response_code(409);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'This offline report identifier belongs to another technician.']);
            exit();
        }
        if ($syncedRow) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'record_id' => (int)$syncedRow['record_id'], 'duplicate' => true]);
            exit();
        }
    }

        // Exact-name column check (the old LIKE '%name%' check could match a different column).
        $ensureMonitoringColumn = function ($pdo, $columnName, $definition) {
            try {
                $checkStmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'monitoring_records' AND COLUMN_NAME = ? LIMIT 1");
                $checkStmt->execute([$columnName]);
                if ($checkStmt->fetchColumn()) {
                    return;
                }
                $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN {$columnName} {$definition}");
            } catch (PDOException $e) {
                if (strpos($e->getMessage(), 'Duplicate column name') === false && strpos($e->getMessage(), 'already exists') === false) {
                    throw $e;
                }
            }
        };

        $ensureMonitoringColumn($pdo, 'leaf_color', "ENUM('Green', 'Yellow', 'Brown') NULL");
        $ensureMonitoringColumn($pdo, 'pests', "ENUM('Yes', 'No') NULL");
        $ensureMonitoringColumn($pdo, 'batch_id', "INT NULL");
        $ensureMonitoringColumn($pdo, 'monitored_quantity', "INT NULL");
        $ensureMonitoringColumn($pdo, 'height_breakdown', "TEXT NULL");
        $ensureMonitoringColumn($pdo, 'death_reason', "TEXT NULL");
        try {
            $pdo->exec("ALTER TABLE monitoring_records MODIFY COLUMN height DECIMAL(10,2) NULL");
        } catch (PDOException $e) {
            // Preserve compatibility with installations that restrict schema changes.
        }
        try {
            $pdo->exec("UPDATE monitoring_records mr
                INNER JOIN farmer_allocations fa ON fa.allocation_id = mr.allocation_id
                SET mr.batch_id = fa.batch_id
                WHERE mr.batch_id IS NULL AND fa.batch_id IS NOT NULL");
        } catch (PDOException $e) {
            // Ignore backfill failures; monitoring can still proceed.
        }

        $batchIsMonitorable = function (?string $firstMonitored, ?string $distributed): bool {
            $start = $firstMonitored ?: $distributed;
            if (!$start) {
                return true;
            }
            try {
                $end = (new DateTime($start))->modify('+3 years');
                return $end > new DateTime('today');
            } catch (Exception $e) {
                return true;
            }
        };

        /* Deaths already recorded against this farmer + batch, excluding the
         * record being saved so a re-save cannot count its own deaths twice. */
        $cumulativeDeaths = function (int $farmerId, ?int $batchId, int $excludeRecordId = 0) use ($pdo): int {
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(COALESCE(dead_seedlings, 0)), 0) AS dead_so_far
                FROM monitoring_records
                WHERE farmer_id = ? AND COALESCE(batch_id, 0) = ? AND record_id <> ?');
            $stmt->execute([$farmerId, (int)($batchId ?? 0), $excludeRecordId]);
            return (int)($stmt->fetchColumn() ?: 0);
        };
        $resolveMonitoringFigures = function (int $allocated, int $deadSoFar, $postedSurviving, $postedDead, int $groupQuantityTotal): ?array {
            $allocated = max(0, $allocated);
            $deadSoFar = max(0, min($deadSoFar, $allocated));
            $standingBeforeThisVisit = max(0, $allocated - $deadSoFar);

            $hasPostedDead = $postedDead !== null && $postedDead !== '';
            if (!$hasPostedDead) {
                $surviving = max(0, min((int)$postedSurviving, $standingBeforeThisVisit));
                $dead = $standingBeforeThisVisit - $surviving;
            } else {
                if (!is_numeric($postedDead)) {
                    return null;
                }
                $dead = (int)$postedDead;
                if ($dead < 0 || $dead > $standingBeforeThisVisit) {
                    return null;
                }
                $surviving = $standingBeforeThisVisit - $dead;
            }

            $monitored = $surviving + $dead;
            if ($groupQuantityTotal > $surviving) {
                return null;
            }

            return [
                'surviving' => $surviving,
                'dead' => $dead,
                'available' => $surviving,
                'monitored_quantity' => $monitored,
                'survival_rate' => $monitored > 0 ? round(($surviving / $monitored) * 100, 2) : 0.0,
            ];
        };

        /* ------------------------------------------------------------------
         * UPDATE an existing monitoring record
         * ------------------------------------------------------------------ */
        if ($action === 'update') {
            $record_id = isset($_POST['record_id']) ? (int)$_POST['record_id'] : 0;
            $surviving = isset($_POST['surviving']) ? (int)$_POST['surviving'] : 0;
            $posted_dead = array_key_exists('dead', $_POST) ? $_POST['dead'] : null;
            $notes     = isset($_POST['notes']) ? $_POST['notes'] : '';
            $lat       = isset($_POST['lat']) && $_POST['lat'] !== '' ? $_POST['lat'] : null;
            $lng       = isset($_POST['lng']) && $_POST['lng'] !== '' ? $_POST['lng'] : null;
            $deathReasons = collectDeathReasons();
            $death_reason = $deathReasons['json'];

            $edit_batch_id     = isset($_POST['batch_id']) && $_POST['batch_id'] !== '' ? (int)$_POST['batch_id'] : null;
            $edit_schedule_id  = isset($_POST['schedule_id']) && $_POST['schedule_id'] !== '' ? (int)$_POST['schedule_id'] : null;
            $edit_allocation_id = isset($_POST['allocation_id']) && $_POST['allocation_id'] !== '' ? (int)$_POST['allocation_id'] : null;

            $measure               = collectMonitoringMeasurements();
            $breakdownSummary      = $measure['summary'];
            $breakdownJson         = $measure['json'];
            $group_quantity_total  = $measure['group_quantity_total'];
            $height                = $measure['height'];

            $leaf_count = $breakdownSummary['leaf_count'];
            $leaf_color = $breakdownSummary['leaf_color'];
            $pests = $breakdownSummary['pests'];
            $condition = $breakdownSummary['condition'] ?? 'Good';
            $visit_date = parsePostedVisitDate();

            $checkStmt = $pdo->prepare("SELECT surviving_seedlings, dead_seedlings, farmer_id, technician_id, batch_id, visit_date FROM monitoring_records WHERE record_id = ? LIMIT 1");
            $checkStmt->execute([$record_id]);
            $existing = $checkStmt->fetch();

            // Compare as strings: the session value may be a string while the DB value is an int.
            if (!$existing || (string)$existing['technician_id'] !== (string)$technician_id) {
                header('Location: technician_reports.php?status_update=monitoring_update_failed');
                exit();
            }

            $existing_batch_id = ($existing['batch_id'] === null) ? null : (int)$existing['batch_id'];
            $prior_deaths = $cumulativeDeaths(
                (int)$existing['farmer_id'],
                $existing_batch_id,
                $record_id
            );
            // Reconstruct the allocation this visit was measured against:
            // what is standing now plus the losses booked on earlier visits.
            $current_total_allocated = (int)$existing['surviving_seedlings'] + (int)$existing['dead_seedlings'] + $prior_deaths;

            $figures = $resolveMonitoringFigures(
                $current_total_allocated,
                $prior_deaths,
                $surviving,
                $posted_dead,
                $group_quantity_total
            );

            if ($figures === null) {
                $deadWasPosted = $posted_dead !== null && $posted_dead !== '';
                header('Location: technician_reports.php?status_update=' . ($deadWasPosted ? 'invalid_died' : 'group_limit_exceeded'));
                exit();
            }

            $surviving          = $figures['surviving'];
            $dead_seedlings     = $figures['dead'];
            $monitored_quantity = $figures['monitored_quantity'];
            $survival_rate      = $figures['survival_rate'];

            // The cause breakdown must account for exactly the seedlings booked
            // as dead on this visit: every death attributed, none invented.
            if ($deathReasons['errors']) {
                header('Location: technician_reports.php?status_update=death_breakdown_invalid');
                exit();
            }
            if ($dead_seedlings > 0 && $deathReasons['sum'] !== $dead_seedlings) {
                header('Location: technician_reports.php?status_update=death_breakdown_mismatch');
                exit();
            }
            if ($dead_seedlings === 0) {
                // Nothing died, so a cause line cannot be attributed to anything.
                if ($deathReasons['sum'] > 0) {
                    header('Location: technician_reports.php?status_update=death_breakdown_invalid');
                    exit();
                }
                $death_reason = null;
            }

            $updateStmt = $pdo->prepare("UPDATE monitoring_records SET monitored_quantity = ?, surviving_seedlings = ?, dead_seedlings = ?, survival_rate = ?, seedling_condition = ?, height = ?, leaf_count = ?, leaf_color = ?, pests = ?, height_breakdown = COALESCE(?, height_breakdown), longitude = ?, latitude = ?, field_notes = ?, death_reason = ?, visit_date = COALESCE(?, visit_date), batch_id = COALESCE(?, batch_id), schedule_id = COALESCE(?, schedule_id), allocation_id = COALESCE(?, allocation_id) WHERE record_id = ? AND technician_id = ?");
            $updateStmt->execute([$monitored_quantity, $surviving, $dead_seedlings, $survival_rate, $condition, $height, $leaf_count, $leaf_color, $pests, $breakdownJson, $lng, $lat, $notes, $death_reason, $visit_date, $edit_batch_id, $edit_schedule_id, $edit_allocation_id, $record_id, $technician_id]);

            $photosFailed = saveMonitoringPhotos($pdo, $record_id, (int)$dead_seedlings);

            header('Location: technician_reports.php?status_update=monitoring_updated' . ($photosFailed > 0 ? '&photos_failed=' . $photosFailed : ''));
            exit();
        }

        /* ------------------------------------------------------------------
         * CREATE a new monitoring record
         * ------------------------------------------------------------------ */
        $schedule_id        = (int)($_POST['schedule_id'] ?? 0);
        $farmer_id          = (int)($_POST['farmer_id'] ?? 0);
        $scheduleCheck = $pdo->prepare("SELECT schedule_id FROM monitoring_schedules WHERE schedule_id = ? AND farmer_id = ? AND technician_id = ? LIMIT 1");
        $scheduleCheck->execute([$schedule_id, $farmer_id, $technician_id]);
        if (!$scheduleCheck->fetchColumn()) {
            header("Location: technician_schedules.php?status_update=invalid_schedule");
            exit();
        }

        // One report per visit. A second one for the same schedule would be counted
        // as a new visit and its deaths booked again. A retry of a report that was
        // already saved never gets here: its sync id is recognised above.
        $alreadyReported = $pdo->prepare("SELECT 1 FROM monitoring_records WHERE schedule_id = ? LIMIT 1");
        $alreadyReported->execute([$schedule_id]);
        if ($alreadyReported->fetchColumn()) {
            if ($offlineSyncId !== '') {
                http_response_code(409);
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'permanent' => true, 'code' => 'already_reported', 'message' => 'A report was already submitted for this visit.']);
                exit();
            }
            header("Location: technician_schedules.php?status_update=already_reported");
            exit();
        }
        if (!isset($_POST['batch_id']) || $_POST['batch_id'] === '') {
            header("Location: technician_schedules.php?status_update=invalid_batch");
            exit();
        }
        $posted_batch_id    = (int)$_POST['batch_id'];
        $surviving          = (int)($_POST['surviving'] ?? 0);
        $posted_dead        = array_key_exists('dead', $_POST) ? $_POST['dead'] : null;
        $total_allocated    = isset($_POST['total_allocated']) ? (int)$_POST['total_allocated'] : 0;
        $notes              = $_POST['notes'] ?? '';
        $lat                = isset($_POST['lat']) && $_POST['lat'] !== '' ? $_POST['lat'] : null;
        $lng                = isset($_POST['lng']) && $_POST['lng'] !== '' ? $_POST['lng'] : null;
        $deathReasons       = collectDeathReasons();
        $death_reason       = $deathReasons['json'];

        $measure               = collectMonitoringMeasurements();
        $breakdownSummary      = $measure['summary'];
        $breakdownJson         = $measure['json'];
        $group_quantity_total  = $measure['group_quantity_total'];
        $height                = $measure['height'];

        if ($surviving < 0) {
            header("Location: technician_schedules.php?status_update=batch_limit_exceeded");
            exit();
        }

        $batchLookup = $pdo->prepare("
            SELECT
                COALESCE(fa.batch_id, 0) AS batch_id,
                MIN(fa.allocation_id) AS first_allocation_id,
                MIN(COALESCE(fb.date_opened, fa.date_distributed)) AS date_opened,
                SUM(COALESCE(fa.quantity_given, 0)) AS total
            FROM farmer_allocations fa
            LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
            WHERE fa.farmer_id = ?
              AND fa.technician_id = ?
              AND COALESCE(fa.batch_id, 0) = ?
            GROUP BY COALESCE(fa.batch_id, 0)
        ");
        $batchLookup->execute([$farmer_id, $technician_id, $posted_batch_id]);
        $selectedBatch = $batchLookup->fetch();

        if (!$selectedBatch) {
            header("Location: technician_schedules.php?status_update=invalid_batch");
            exit();
        }

        $firstVisitStmt = $pdo->prepare("
            SELECT MIN(visit_date)
            FROM monitoring_records
            WHERE farmer_id = ?
              AND COALESCE(batch_id, 0) = ?
        ");
        $firstVisitStmt->execute([$farmer_id, $posted_batch_id]);
        $firstVisit = $firstVisitStmt->fetchColumn() ?: null;

        if (!$batchIsMonitorable($firstVisit ?: null, $selectedBatch['date_opened'] ?? null)) {
            header("Location: technician_schedules.php?status_update=batch_expired");
            exit();
        }

        $allocation_ids_raw = (int)$selectedBatch['first_allocation_id'];
        $total_allocated = (int)$selectedBatch['total'];
        $saved_batch_id = $posted_batch_id > 0 ? $posted_batch_id : null;

        $leaf_count         = $breakdownSummary['leaf_count'];
        $leaf_color         = $breakdownSummary['leaf_color'];
        $pests              = $breakdownSummary['pests'];
        $condition          = $breakdownSummary['condition'] ?? 'Good';
        $visit_date         = parsePostedVisitDate();

        $prior_deaths = $cumulativeDeaths($farmer_id, $saved_batch_id, 0);

        $figures = $resolveMonitoringFigures(
            $total_allocated,
            $prior_deaths,
            $surviving,
            $posted_dead,
            $group_quantity_total
        );

        if ($figures === null) {
            $deadWasPosted = $posted_dead !== null && $posted_dead !== '';
            header("Location: technician_schedules.php?status_update=" . ($deadWasPosted ? 'invalid_died' : 'group_limit_exceeded'));
            exit();
        }

        $surviving          = $figures['surviving'];
        $dead_seedlings     = $figures['dead'];
        $monitored_quantity = $figures['monitored_quantity'];
        $survival_rate      = $figures['survival_rate'];

if ($deathReasons['errors']) {
                header("Location: technician_schedules.php?status_update=death_breakdown_invalid");
                exit();
            }
            if ($dead_seedlings > 0 && $deathReasons['sum'] !== $dead_seedlings) {
                header("Location: technician_schedules.php?status_update=death_breakdown_mismatch");
                exit();
            }
            if ($dead_seedlings === 0) {
                if ($deathReasons['sum'] > 0) {
                    header("Location: technician_schedules.php?status_update=death_breakdown_invalid");
                    exit();
                }
                $death_reason = null;
            }

        $pdo->beginTransaction();
        $submitted_at = date('Y-m-d H:i:s');

        $sql = "INSERT INTO monitoring_records 
                (schedule_id, allocation_id, batch_id, monitored_quantity, farmer_id, technician_id, 
                 surviving_seedlings, dead_seedlings, survival_rate, 
                 seedling_condition, height, leaf_count, leaf_color, pests, height_breakdown, longitude, latitude, field_notes, death_reason, visit_date, uploaded_at) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), ?)";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $schedule_id, 
            $allocation_ids_raw,
            $saved_batch_id,
            $monitored_quantity,
            $farmer_id, 
            $technician_id, 
            $surviving, 
            $dead_seedlings, 
            round($survival_rate, 2),
            $condition,
            $height,
            $leaf_count,
            $leaf_color,
            $pests,
            $breakdownJson,
            $lng, 
            $lat, 
            $notes,
            $death_reason,
            $visit_date,
            $submitted_at
        ]);

        $record_id = $pdo->lastInsertId();

        $photosFailed = saveMonitoringPhotos($pdo, $record_id, (int)$dead_seedlings);

        $updateStmt = $pdo->prepare("UPDATE monitoring_schedules SET status = 'Completed' WHERE schedule_id = ?");
        $updateStmt->execute([$schedule_id]);

        if ($offlineSyncId !== '') {
            $syncStmt = $pdo->prepare('INSERT INTO technician_offline_sync (sync_id, technician_id, record_id) VALUES (?, ?, ?)');
            $syncStmt->execute([$offlineSyncId, $technician_id, $record_id]);
        }

        $pdo->commit();
        if ($offlineSyncId !== '') {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'record_id' => (int)$record_id, 'photos_failed' => (int)$photosFailed]);
            exit();
        }
        header("Location: technician_schedules.php?status_update=success" . ($photosFailed > 0 ? '&photos_failed=' . $photosFailed : ''));
        exit();

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        die("Database Error: " . htmlspecialchars($e->getMessage()));
    }
}
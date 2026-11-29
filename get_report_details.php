<?php
session_start();
require_once '../database/db_connect.php';
require_once '../database/monitoring_visits.php';

try {
    $monitoringQuantityColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'monitored_quantity'");
    if (!$monitoringQuantityColumn || !$monitoringQuantityColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN monitored_quantity INT NULL");
    }
    $breakdownColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'height_breakdown'");
    if (!$breakdownColumn || !$breakdownColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN height_breakdown TEXT NULL");
    }
    $deathReasonColumn = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE 'death_reason'");
    if (!$deathReasonColumn || !$deathReasonColumn->fetch()) {
        $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN death_reason TEXT NULL");
    }
    $pdo->exec("ALTER TABLE monitoring_records MODIFY COLUMN height DECIMAL(10,2) NULL");
} catch (PDOException $e) {
    http_response_code(500);
    die('Database Error');
}

if (!isset($_SESSION['technician_id']) || !isset($_GET['record_id'])) {
    http_response_code(400);
    die('Invalid request');
}

$record_id = (int)$_GET['record_id'];
$technician_id = $_SESSION['technician_id'];

try {
    // Some deployments also save a farmer's location on the farmers table
    // itself (e.g. captured once when the farm profile was created), in
    // addition to whatever latitude/longitude a technician captures per
    // monitoring visit. Detect whether those columns exist so we can fall
    // back to them without breaking installs that don't have them.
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

    $stmt = $pdo->prepare("
        SELECT 
            r.record_id,
            r.schedule_id,
            r.allocation_id,
            r.farmer_id,
            r.batch_id,
            r.monitored_quantity,
            f.first_name, 
            f.last_name, 
            f.barangay,
            f.municipality,
            f.province,
            $farmerLatLngSelect
            r.surviving_seedlings,
            r.dead_seedlings,
            r.survival_rate,
            r.seedling_condition,
            r.height,
            r.leaf_count,
            r.leaf_color,
            COALESCE(r.pests, r.pest) AS pests,
            r.height_breakdown,
            r.field_notes,
            r.death_reason,
            r.latitude,
            r.longitude,
            r.visit_date,
            r.uploaded_at,
            cs.seedling_name,
            cs.variety,
            fa.item_type,
            fa.quantity_given,
            COALESCE(
                fb.batch_label,
                db.batch_label,
                (SELECT db2.batch_label FROM distribution_batches db2
                 WHERE db2.technician_id = fa.technician_id
                 ORDER BY db2.batch_number ASC, db2.batch_id ASC LIMIT 1),
                'Batch 1'
            ) AS batch_label,
            ms.scheduled_date,
            ms.task_description
        FROM monitoring_records r
        JOIN farmers f ON r.farmer_id = f.farmer_id
        LEFT JOIN farmer_allocations fa ON r.allocation_id = fa.allocation_id
        LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
        LEFT JOIN monitoring_schedules ms ON r.schedule_id = ms.schedule_id
        WHERE r.record_id = ? AND r.technician_id = ?
    ");
    $stmt->execute([$record_id, $technician_id]);
    $record = $stmt->fetch();

    if (!$record) {
        http_response_code(404);
        die('Report not found');
    }

    // Prefer the coordinates captured for this specific visit; if the
    // technician didn't capture GPS for this record, fall back to the
    // farmer's own saved location. Both are guaranteed to belong to the
    // same farmer/record because of the WHERE clause and JOIN above.
    $displayLatitude = ($record['latitude'] !== null && $record['latitude'] !== '')
        ? $record['latitude']
        : ($record['farmer_latitude'] ?? null);
    $displayLongitude = ($record['longitude'] !== null && $record['longitude'] !== '')
        ? $record['longitude']
        : ($record['farmer_longitude'] ?? null);

    // Photos in upload order, together with the condition (alive / dead) the
    // technician uploaded each one under. Older databases may lack either
    // column, so check what exists instead of assuming.
    $photoColumns = [];
    try {
        $photoColumns = $pdo->query("SHOW COLUMNS FROM record_photos")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        $photoColumns = [];
    }
    $conditionSelect = in_array('photo_condition', $photoColumns, true) ? 'photo_condition' : 'NULL AS photo_condition';
    $orderBy = in_array('uploaded_at', $photoColumns, true) ? ' ORDER BY uploaded_at ASC' : '';
    $imgStmt = $pdo->prepare("SELECT photo_path, $conditionSelect FROM record_photos WHERE record_id = ?$orderBy");
    $imgStmt->execute([$record_id]);
    $images = $imgStmt->fetchAll();

    // Split by what the technician submitted. Photos with no stored condition
    // (saved before the alive/dead split) stay under "Submitted Photos" rather
    // than being guessed into the wrong group.
    $photoGroups = ['alive' => [], 'dead' => [], 'other' => []];
    foreach ($images as $img) {
        $cond = strtolower(trim((string)($img['photo_condition'] ?? '')));
        $photoGroups[in_array($cond, ['alive', 'dead'], true) ? $cond : 'other'][] = $img;
    }
    $photoSections = [
        ['alive', 'Alive Seedlings Photos', 'Alive Seedling', '#198754'],
        ['dead',  'Dead Seedlings Photos',  'Dead Seedling',  '#dc3545'],
        ['other', '📸 Submitted Photos',       'Submitted Photo', '#6c757d'],
    ];
    $totalMonitored = $record['monitored_quantity'] !== null
        ? (int)$record['monitored_quantity']
        : (($record['surviving_seedlings'] !== null || $record['dead_seedlings'] !== null)
            ? (int)$record['surviving_seedlings'] + (int)$record['dead_seedlings']
            : null);
    $criticalSeedlings = $record['seedling_condition'] === 'Critical' ? $totalMonitored : 0;
    $atRiskSeedlings = $record['seedling_condition'] === 'At Risk' ? $totalMonitored : 0;
    $breakdown = json_decode((string)($record['height_breakdown'] ?? ''), true);
    $goodSeedlings = 0;
    if (is_array($breakdown)) {
        $criticalSeedlings = 0;
        $atRiskSeedlings = 0;
        foreach ($breakdown as $group) {
            if (!is_array($group)) continue;
            $quantity = max(0, (int)($group['quantity'] ?? 0));
            /* The condition stored with the visit, via the shared rule. */
            $groupCondition = !empty($group['condition'])
                ? (string)$group['condition']
                : monitoringGroupCondition($group);
            if ($groupCondition === 'Critical') $criticalSeedlings += $quantity;
            elseif ($groupCondition === 'At Risk') $atRiskSeedlings += $quantity;
            else $goodSeedlings += $quantity;
        }
    } elseif (($record['seedling_condition'] ?? '') === 'Good') {
        $goodSeedlings = $totalMonitored !== null ? $totalMonitored : 0;
    }

    /* Which visit this is, counted within its own batch and ordered the same way
     * the rest of the app orders visits (oldest first, same-day entries broken by
     * record id) so the label cannot disagree with the one in the report list. */
    $visitStmt = $pdo->prepare("
        SELECT record_id
        FROM monitoring_records
        WHERE farmer_id = ? AND COALESCE(batch_id, 0) = ?
        ORDER BY
            CASE WHEN visit_date IS NULL OR visit_date = '' OR visit_date LIKE '0000%'
                 THEN COALESCE(uploaded_at, '1970-01-01')
                 ELSE visit_date END ASC,
            record_id ASC
    ");
    $visitStmt->execute([(int)$record['farmer_id'], (int)($record['batch_id'] ?? 0)]);
    $siblingVisitIds = array_map('intval', $visitStmt->fetchAll(PDO::FETCH_COLUMN));
    $visitPosition = array_search((int)$record_id, $siblingVisitIds, true);
    $visitNumber = $visitPosition === false ? 0 : ($visitPosition + 1);
    $visitCount = count($siblingVisitIds);
    $visitLabel = $visitNumber > 0 ? "Visit $visitNumber of $visitCount" : null;

    /* Exact date and time the record was filed, so the technician can see when
     * a visit was submitted separately from when it was monitored. */
    $submittedLabel = '';
    if (!empty($record['uploaded_at']) && $record['uploaded_at'] !== '0000-00-00 00:00:00') {
        $submittedLabel = date('F d, Y h:i A', strtotime($record['uploaded_at']));
    }

?>

<style>
    .image-gallery-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 10px; }
    .image-gallery-grid .gallery-image { display: block; position: relative; aspect-ratio: 1 / 1; border-radius: 8px; overflow: hidden; border: 2px solid #dee2e6; background: #f1f3f5; transition: transform .15s, border-color .15s; }
    .image-gallery-grid .gallery-image:hover { transform: scale(1.03); border-color: #28a745; }
    .image-gallery-grid .gallery-image .photo-tag { position: absolute; left: 6px; bottom: 6px; z-index: 2; padding: 2px 8px; border-radius: 999px; color: #fff; font-size: 11px; font-weight: 600; line-height: 1.4; pointer-events: none; }
    .image-gallery-grid .gallery-image img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; display: block; }
</style>

<div style="background: #198754;  color: white; padding: 20px; border-radius: 8px; margin-bottom: 20px;">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <h5 class="mb-1 fw-bold" style="font-size: 1.3rem;">👨‍🌾 <?= htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?></h5>
        <?php if ($visitLabel !== null): ?>
            <span class="visit-badge" style="background: rgba(255,255,255,0.22); color: #fff;"><?= htmlspecialchars($visitLabel); ?></span>
        <?php endif; ?>
    </div>
    <p class="mb-0 opacity-90">📍 <?= htmlspecialchars(implode(', ', array_filter([$record['barangay'], $record['municipality'], $record['province']]))); ?> • 📅 <?= $record['visit_date'] ? date('F d, Y', strtotime($record['visit_date'])) : 'N/A'; ?><?= $submittedLabel !== '' ? ' • 🕐 Submitted ' . htmlspecialchars($submittedLabel) : ''; ?></p>
</div>

<div class="detail-section">
    <div class="section-title">📊 Seedling Health Status</div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 15px; margin-bottom: 10px;">
        <div style="background: white; padding: 15px; border-radius: 8px; border: 1px solid #dee2e6;">
            <small class="text-muted d-block mb-2">Surviving</small>
            <div class="stat-value text-success"><?= $record['surviving_seedlings'] !== null ? $record['surviving_seedlings'] : 'N/A'; ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 8px; border: 1px solid #dee2e6;">
            <small class="text-muted d-block mb-2">Died</small>
            <div class="stat-value text-danger"><?= $record['dead_seedlings'] !== null ? $record['dead_seedlings'] : 'N/A'; ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 8px; border: 1px solid #dee2e6;">
            <small class="text-muted d-block mb-2">Good</small>
            <div class="stat-value text-success"><?= $totalMonitored !== null ? $goodSeedlings : 'N/A'; ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 8px; border: 1px solid #dee2e6;">
            <small class="text-muted d-block mb-2">Critical</small>
            <div class="stat-value text-danger"><?= $totalMonitored !== null ? $criticalSeedlings : 'N/A'; ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 8px; border: 1px solid #dee2e6;">
            <small class="text-muted d-block mb-2">At Risk</small>
            <div class="stat-value text-warning"><?= $totalMonitored !== null ? $atRiskSeedlings : 'N/A'; ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 8px; border: 1px solid #dee2e6;">
            <small class="text-muted d-block mb-2">Survival Rate</small>
            <div class="stat-value" style="color: <?= $record['survival_rate'] !== null && $record['survival_rate'] < 70 ? '#dc3545' : '#28a745'; ?>">
                <?= $record['survival_rate'] !== null ? number_format((float)$record['survival_rate'], 1) . '%' : 'N/A'; ?>
            </div>
        </div>
    </div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Condition:</span>
        <span class="detail-value">
            <?php 
                $badge = 'bg-secondary';
                if ($record['seedling_condition'] == 'Good') $badge = 'bg-success';
                elseif ($record['seedling_condition'] == 'At Risk') $badge = 'bg-warning text-dark';
                elseif ($record['seedling_condition'] == 'Critical') $badge = 'bg-danger';
            ?>
            <span class="badge rounded-pill <?= $badge; ?>" style="padding: 6px 12px;">
                <?= htmlspecialchars($record['seedling_condition'] ?: 'N/A'); ?>
            </span>
        </span>
    </div>
    <?php if ($record['dead_seedlings'] !== null && (int)$record['dead_seedlings'] > 0): ?>
        <?php $deathReasons = decodeDeathReasons($record['death_reason'] ?? null); ?>
        <div class="detail-row" style="padding: 12px 0;">
            <span class="detail-label">Probable Cause(s) of Death:</span>
            <span class="detail-value">
                <?php if (empty($deathReasons['causes']) && $deathReasons['other'] === ''): ?>
                    <span class="text-muted">Not specified</span>
                <?php else: ?>
                    <?php
                        /* Quantities are keyed by cause so the badge can show how
                         * many of the dead seedlings came from it. A record saved
                         * before the breakdown existed has a quantity of 0,
                         * which is left off rather than shown as a count. */
                        $deathQuantities = [];
                        foreach ($deathReasons['groups'] as $deathGroup) {
                            $deathQuantities[$deathGroup['reason']] = (int)$deathGroup['quantity'];
                        }
                    ?>
                    <?php foreach ($deathReasons['causes'] as $deathCause): ?>
                        <?php
                            if ($deathCause === 'Other' && $deathReasons['other'] !== '') {
                                $deathBadge = 'bg-danger';
                                $deathText = 'Other: ' . $deathReasons['other'];
                            } else {
                                $deathBadge = 'bg-danger-subtle text-danger-emphasis border border-danger-subtle';
                                $deathText = $deathCause;
                            }
                            $deathQuantity = $deathQuantities[$deathCause] ?? 0;
                            if ($deathQuantity > 0) {
                                $deathText .= ' · ' . number_format($deathQuantity);
                            }
                        ?>
                        <span class="badge rounded-pill <?= $deathBadge; ?>" style="padding: 6px 12px;"><?= htmlspecialchars($deathText); ?></span>
                    <?php endforeach; ?>
                <?php endif; ?>
            </span>
        </div>
    <?php endif; ?>
</div>

<div class="detail-section">
    <div class="section-title">🌱 Seedling Information</div>
    <div class="detail-row" style="padding: 12px 0;"><span class="detail-label">Seedling Type:</span><span class="detail-value fw-bold"><?= htmlspecialchars($record['seedling_name'] ?? 'N/A'); ?></span></div>
    <div class="detail-row" style="padding: 12px 0;"><span class="detail-label">Variety:</span><span class="detail-value fw-bold"><?= htmlspecialchars($record['variety'] ?? 'N/A'); ?></span></div>
    <div class="detail-row" style="padding: 12px 0;"><span class="detail-label">Item Type:</span><span class="detail-value fw-bold"><?= htmlspecialchars($record['item_type'] ?? 'N/A'); ?></span></div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Quantity Monitored:</span><span class="detail-value fw-bold"><?= $record['monitored_quantity'] !== null ? (int)$record['monitored_quantity'] : ($totalMonitored !== null ? $totalMonitored : 'N/A'); ?></span>
    </div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Batch:</span><span class="detail-value fw-bold"><?= htmlspecialchars($record['batch_label'] ?? 'N/A'); ?></span>
    </div>
</div>

<div class="detail-section">
    <div class="section-title">📏 Physical Measurements</div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Height:</span>
        <span class="detail-value fw-bold"><?= $record['height'] !== null && $record['height'] !== '' ? number_format((float)$record['height'], 2) . ' cm' : '<span class="text-muted">N/A</span>'; ?></span>
    </div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Leaf Count:</span>
        <span class="detail-value fw-bold"><?= $record['leaf_count'] !== null && $record['leaf_count'] !== '' ? $record['leaf_count'] . ' leaves' : '<span class="text-muted">N/A</span>'; ?></span>
    </div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Leaf Color:</span>
        <span class="detail-value fw-bold"><?= !empty($record['leaf_color']) ? htmlspecialchars($record['leaf_color']) : '<span class="text-muted">N/A</span>'; ?></span>
    </div>
</div>

<?php if (is_array($breakdown) && !empty($breakdown)): ?>
<div class="detail-section">
    <div class="section-title">📋 Submitted Monitoring Groups</div>
    <?php foreach ($breakdown as $groupIndex => $group): ?>
        <?php
            $groupQuantity = max(0, (int)($group['quantity'] ?? 0));
            /* Each group keeps the condition it was scored with when the visit was
             * saved. Rows written before that was stored carry no verdict, so the
             * shared rule scores them from this group's own measurements. */
            $groupCondition = !empty($group['condition'])
                ? (string)$group['condition']
                : monitoringGroupCondition($group);
            $groupName = trim((string)($group['group_name'] ?? ($group['label'] ?? '')));
            if ($groupName === '') {
                $groupName = 'Group ' . ($groupIndex + 1);
            }
            $groupBadge = $groupCondition === 'Good' ? 'bg-success' : ($groupCondition === 'Critical' ? 'bg-danger' : ($groupCondition === 'At Risk' ? 'bg-warning text-dark' : 'bg-secondary'));
        ?>
        <div class="detail-row" style="padding: 8px 0;">
            <span class="detail-label"><?= htmlspecialchars($groupName); ?>:</span>
            <span class="detail-value">
                <?= $groupQuantity; ?> seedlings,
                <?= htmlspecialchars((string)($group['height'] ?? 'N/A')); ?> cm,
                <?= htmlspecialchars((string)($group['leaf_count'] ?? 'N/A')); ?> leaves,
                <?= htmlspecialchars((string)($group['leaf_color'] ?? 'N/A')); ?>,
                pests: <?= htmlspecialchars((string)($group['pests'] ?? 'N/A')); ?>
                <span class="badge <?= $groupBadge; ?>"><?= htmlspecialchars($groupCondition); ?></span>
            </span>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="detail-section">
    <div class="section-title">📍 Location Information</div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Latitude:</span>
        <span class="detail-value font-monospace"><?= $displayLatitude !== null && $displayLatitude !== '' ? number_format((float)$displayLatitude, 6) : '<span class="text-muted">N/A</span>'; ?></span>
    </div>
    <div class="detail-row" style="padding: 12px 0;">
        <span class="detail-label">Longitude:</span>
        <span class="detail-value font-monospace"><?= $displayLongitude !== null && $displayLongitude !== '' ? number_format((float)$displayLongitude, 6) : '<span class="text-muted">N/A</span>'; ?></span>
    </div>
</div>

<div class="detail-section">
    <div class="section-title">📝 Field Notes</div>
    <div style="background: white; padding: 12px; border-radius: 6px; border-left: 3px solid #28a745; line-height: 1.6; color: #444;">
        <?= nl2br(htmlspecialchars(trim((string)($record['field_notes'] ?? '')) !== '' ? $record['field_notes'] : 'N/A')); ?>
    </div>
</div>

<?php if (!empty($images)): ?>
<div class="detail-section">
    <div class="section-title">📸 Monitoring Photos (<?= count($images); ?> image<?= count($images) !== 1 ? 's' : ''; ?>)</div>
    <?php foreach ($photoSections as [$groupKey, $groupTitle, $groupLabel, $groupColor]): ?>
        <?php if (empty($photoGroups[$groupKey])) continue; ?>
        <div class="fw-bold mt-3 mb-2" style="color: <?= $groupColor; ?>;"><?= $groupTitle; ?> (<?= count($photoGroups[$groupKey]); ?>)</div>
        <div class="image-gallery-grid">
            <?php foreach ($photoGroups[$groupKey] as $img): ?>
            <?php $photoUrl = '../images/monitoring_records/' . rawurlencode($img['photo_path']); ?>
            <a class="gallery-image" href="<?= htmlspecialchars($photoUrl); ?>" target="_blank" rel="noopener"
               data-photo-label="<?= htmlspecialchars($groupLabel); ?>"
               onclick="if (window.openMonitoringPhoto) { openMonitoringPhoto(this.getAttribute('href'), this.dataset.photoLabel); return false; }">
                <img src="<?= htmlspecialchars($photoUrl); ?>" alt="<?= htmlspecialchars($groupLabel); ?>" loading="lazy">
                <span class="photo-tag" style="background: <?= $groupColor; ?>;"><?= htmlspecialchars($groupLabel); ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <small class="text-muted d-block mt-3">💡 Click any image to view in full size</small>
</div>
<?php else: ?>
<div class="detail-section" style="text-align: center;">
    <p class="text-muted mb-0">📸 No photos uploaded for this report</p>
</div>
<?php endif; ?>

<?php
} catch (PDOException $e) {
    http_response_code(500);
    echo '<div class="alert alert-danger" role="alert"><strong>Error:</strong> ' . htmlspecialchars($e->getMessage()) . '</div>';
}
?>
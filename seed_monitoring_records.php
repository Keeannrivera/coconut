<?php
/**
 * Sample monitoring records for survival-rate report testing.
 *
 * Run once from the project root:
 *     php database/seed_monitoring_records.php
 *
 * Every row is written to monitoring_records only -- nothing here is hardcoded
 * into the admin or technician interfaces. Both reports already read
 * monitoring_records, so these rows populate the province / municipality /
 * barangay rollups on both sides automatically.
 *
 * Each sample is tied to a REAL farmer_allocations row, so the record inherits
 * that allocation's farmer, technician, batch, seedling variety and location,
 * and the seedling counts match what that farmer was actually given:
 *
 *   monitored_quantity = surviving_seedlings + dead_seedlings
 *   alive + dead       <= farmer_allocations.quantity_given
 *   survival_rate      = surviving_seedlings / monitored_quantity * 100
 *
 * The script is idempotent: a sample is skipped when the allocation already has
 * a monitoring record on or after its sample visit date, so re-running it never
 * duplicates data.
 */

require_once __DIR__ . '/db_connect.php';

/* The 10 samples. Each row picks an existing allocation and the figures to
 * record against it.
 *
 *   allocation_id  existing farmer_allocations row (NOT NULL + FK, so it must be real)
 *   alive          seedlings still standing on this visit
 *   dead           seedlings lost on this visit
 *   condition/height/leaf_count/leaf_color/pests  the field measurements the
 *                 technician panel stores alongside the counts
 *   deaths         array of ['reason' => label, 'quantity' => n]; quantities must
 *                 add up to `dead`, because process_monitoring.php rejects a
 *                 breakdown that does not match
 *   visit_date     monitoring date, deliberately later than the visit already on
 *                 file so it becomes the latest snapshot for that allocation
 */
$seedSamples = [
    // --- Negros Occidental (Region VI report excludes this province from its
    //     area base list, but recorded data is still shown, so it is a good check)
    ['allocation_id' => 171, 'alive' => 1350, 'dead' => 150, 'visit_date' => '2026-10-05',
     'condition' => 'Good', 'height' => 40.00, 'leaf_count' => 4, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Drought / lack of water', 'quantity' => 150]]],
    ['allocation_id' => 172, 'alive' => 500, 'dead' => 0, 'visit_date' => '2026-10-05',
     'condition' => 'Good', 'height' => 41.00, 'leaf_count' => 5, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => []],

    // --- Aklan
    ['allocation_id' => 137, 'alive' => 180, 'dead' => 20, 'visit_date' => '2026-10-06',
     'condition' => 'Good', 'height' => 42.00, 'leaf_count' => 4, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Pest infestation', 'quantity' => 20]]],
    ['allocation_id' => 138, 'alive' => 100, 'dead' => 0, 'visit_date' => '2026-10-06',
     'condition' => 'Good', 'height' => 40.50, 'leaf_count' => 4, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => []],

    // --- Antique
    ['allocation_id' => 147, 'alive' => 95, 'dead' => 5, 'visit_date' => '2026-10-07',
     'condition' => 'Good', 'height' => 41.00, 'leaf_count' => 4, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Physical damage', 'quantity' => 5]]],
    ['allocation_id' => 149, 'alive' => 270, 'dead' => 30, 'visit_date' => '2026-10-07',
     'condition' => 'Good', 'height' => 43.00, 'leaf_count' => 4, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Drought / lack of water', 'quantity' => 30]]],
    ['allocation_id' => 152, 'alive' => 360, 'dead' => 40, 'visit_date' => '2026-10-08',
     'condition' => 'Good', 'height' => 42.00, 'leaf_count' => 5, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Eaten or damaged by cattle', 'quantity' => 40]]],

    // --- Capiz
    ['allocation_id' => 148, 'alive' => 100, 'dead' => 0, 'visit_date' => '2026-10-07',
     'condition' => 'Good', 'height' => 40.00, 'leaf_count' => 5, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => []],

    // --- Iloilo
    ['allocation_id' => 157, 'alive' => 460, 'dead' => 40, 'visit_date' => '2026-10-09',
     'condition' => 'Good', 'height' => 41.00, 'leaf_count' => 4, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Pest infestation', 'quantity' => 40]]],

    // --- Guimaras
    ['allocation_id' => 173, 'alive' => 1150, 'dead' => 100, 'visit_date' => '2026-10-09',
     'condition' => 'Good', 'height' => 45.00, 'leaf_count' => 6, 'leaf_color' => 'Green', 'pests' => 'No',
     'deaths' => [['reason' => 'Drought / lack of water', 'quantity' => 100]]],
];

/* Same self-healing columns the reports rely on, so this script is safe to run
 * against a database that has not opened a report page yet. */
try {
    foreach ([
        'batch_id'            => 'INT NULL',
        'monitored_quantity'  => 'INT NULL',
        'height_breakdown'    => 'TEXT NULL',
        'death_reason'        => 'TEXT NULL',
    ] as $seedCol => $seedColDef) {
        $seedCheck = $pdo->query("SHOW COLUMNS FROM monitoring_records LIKE '{$seedCol}'");
        if (!$seedCheck || !$seedCheck->fetch()) {
            $pdo->exec("ALTER TABLE monitoring_records ADD COLUMN `{$seedCol}` {$seedColDef}");
        }
    }
    $pdo->exec('ALTER TABLE monitoring_records MODIFY height DECIMAL(10,2) NULL');
} catch (PDOException $e) {
    fwrite(STDERR, 'Schema check failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$seedAllocStmt = $pdo->prepare("
    SELECT fa.allocation_id, fa.farmer_id, fa.technician_id, fa.batch_id, fa.quantity_given,
           cs.seedling_name,
           TRIM(f.province) AS province, TRIM(f.municipality) AS municipality,
           TRIM(f.barangay) AS barangay, t.full_name AS technician_name,
           f.first_name, f.last_name,
           (SELECT MAX(mr.visit_date) FROM monitoring_records mr
             WHERE mr.allocation_id = fa.allocation_id) AS last_visit,
           (SELECT ms.schedule_id FROM monitoring_schedules ms
             WHERE ms.farmer_id = fa.farmer_id AND ms.technician_id = fa.technician_id
             ORDER BY ms.schedule_id DESC LIMIT 1) AS schedule_id
    FROM farmer_allocations fa
    JOIN farmers f ON f.farmer_id = fa.farmer_id
    JOIN technicians t ON t.technician_id = fa.technician_id
    LEFT JOIN coconut_seedlings cs ON cs.seedling_id = fa.seedling_id
    WHERE fa.allocation_id = ?
");

$seedInsert = $pdo->prepare("
    INSERT INTO monitoring_records
        (allocation_id, batch_id, monitored_quantity, farmer_id, technician_id,
         surviving_seedlings, dead_seedlings, survival_rate,
         seedling_condition, height, leaf_count, leaf_color, pests, height_breakdown,
         longitude, latitude, field_notes, death_reason, visit_date, uploaded_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', '', ?, ?, ?, NOW())
");

$added = 0;
$skipped = 0;
$failed = 0;

foreach ($seedSamples as $seedSample) {
    $seedAllocStmt->execute([$seedSample['allocation_id']]);
    $seedAlloc = $seedAllocStmt->fetch(PDO::FETCH_ASSOC);

    if (!$seedAlloc) {
        fwrite(STDERR, "SKIP  allocation {$seedSample['allocation_id']}: not found\n");
        $failed++;
        continue;
    }

    // Idempotency guard: this allocation already carries a visit dated on or
    // after the sample date, so the sample is already in place.
    if (!empty($seedAlloc['last_visit']) && $seedAlloc['last_visit'] >= $seedSample['visit_date']) {
        printf("SKIP  allocation %d (%s / %s): already has a visit on %s\n",
            $seedAlloc['allocation_id'], $seedAlloc['province'], $seedAlloc['municipality'],
            $seedAlloc['last_visit']);
        $skipped++;
        continue;
    }

    $seedAlive = (int)$seedSample['alive'];
    $seedDead  = (int)$seedSample['dead'];
    $seedGiven = (int)$seedAlloc['quantity_given'];
    $seedMonitored = $seedAlive + $seedDead;

    // Alive + dead must not exceed what the farmer was actually given.
    if ($seedMonitored > $seedGiven) {
        fwrite(STDERR, sprintf(
            "SKIP  allocation %d: monitored %d exceeds distributed %d\n",
            $seedAlloc['allocation_id'], $seedMonitored, $seedGiven));
        $failed++;
        continue;
    }

    // The death breakdown must add up to the dead count, the same rule
    // process_monitoring.php enforces on a technician submission.
    $seedBreakdownTotal = 0;
    foreach ($seedSample['deaths'] as $seedDeath) {
        $seedBreakdownTotal += (int)$seedDeath['quantity'];
    }
    if ($seedBreakdownTotal !== $seedDead) {
        fwrite(STDERR, sprintf(
            "SKIP  allocation %d: death breakdown totals %d, expected %d\n",
            $seedAlloc['allocation_id'], $seedBreakdownTotal, $seedDead));
        $failed++;
        continue;
    }

    $seedRate = $seedMonitored > 0 ? round(($seedAlive / $seedMonitored) * 100, 2) : 0.00;

    // One seedling group for the visit; the technician panel diffs group heights
    // between consecutive visits, so a valid single group is required.
    $seedHeightBreakdown = json_encode([[
        'group_name'  => 'Group 1',
        'quantity'    => $seedAlive,
        'height'      => $seedSample['height'],
        'leaf_count'  => $seedSample['leaf_count'],
        'leaf_color'  => $seedSample['leaf_color'],
        'pests'       => $seedSample['pests'],
        'condition'   => $seedSample['condition'],
    ]]);

    $seedDeathReason = $seedDead > 0 ? json_encode([
        'causes' => array_column($seedSample['deaths'], 'reason'),
        'other'  => '',
        'groups' => $seedSample['deaths'],
    ]) : null;

    $seedInsert->execute([
        (int)$seedAlloc['allocation_id'],
        $seedAlloc['batch_id'] !== null ? (int)$seedAlloc['batch_id'] : null,
        $seedMonitored,
        (int)$seedAlloc['farmer_id'],
        (int)$seedAlloc['technician_id'],
        $seedAlive,
        $seedDead,
        $seedRate,
        $seedSample['condition'],
        $seedSample['height'],
        $seedSample['leaf_count'],
        $seedSample['leaf_color'],
        $seedSample['pests'],
        $seedHeightBreakdown,
        $seedDeathReason,
        $seedAlloc['schedule_id'] !== null ? (int)$seedAlloc['schedule_id'] : null,
        $seedSample['visit_date'],
    ]);

    $added++;
    printf("ADDED record #%d | %s %s (%s) | %s / %s / %s | tech: %s | %s | batch %s | monitored %d = alive %d + dead %d | rate %.2f%%\n",
        $pdo->lastInsertId(),
        $seedAlloc['first_name'], $seedAlloc['last_name'],
        trim($seedAlloc['first_name'] . ' ' . $seedAlloc['last_name']),
        $seedAlloc['province'], $seedAlloc['municipality'], $seedAlloc['barangay'],
        $seedAlloc['technician_name'],
        $seedAlloc['seedling_name'],
        $seedAlloc['batch_id'] !== null ? $seedAlloc['batch_id'] : 'none',
        $seedMonitored, $seedAlive, $seedDead, $seedRate);
}

printf("\nDone. %d added, %d skipped (already present), %d failed.\n", $added, $skipped, $failed);
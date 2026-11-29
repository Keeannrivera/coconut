<?php
/**
 * Municipality and barangay survival figures: the single source of truth used
 * by BOTH sides of the app.
 *
 *   - Technician: technicians/survival_rate.php (municipality table, summary
 *     cards, detail modal, and the 9 monitoring report slots per barangay)
 *   - Admin:      survival_rate.php (Allocated Seedlings on the municipality
 *     and barangay tabs, plus the same 9 report slots per barangay)
 *
 * The two views must never disagree, so every figure here is computed once,
 * with the same counting rules, and only looked up by the pages.
 *
 * COUNTING RULES (identical to the batch report in survival_rate.php and to
 * database/batch_status.php):
 *
 *   - ONE row per allocation. Survival is a running snapshot, so summing
 *     repeat visits would count the same seedlings twice: after the filters
 *     below are applied, the LATEST monitoring record per allocation wins
 *     (visit_date, then record_id).
 *   - monitored = monitored_quantity when recorded, otherwise alive + dead.
 *   - alive = surviving_seedlings, dead = dead_seedlings.
 *   - rate = alive / monitored * 100, or null when nothing was monitored.
 *   - allocated = SUM(farmer_allocations.quantity_given) for item_type
 *     'seedling', i.e. the seedlings actually handed to beneficiaries in the
 *     area, whether or not they have been monitored yet.
 *   - beneficiaries = every registered beneficiary (farmers row) whose address
 *     is in the area. It is all-time: it does not move with the year or batch
 *     filters, because a beneficiary does not stop existing because no visit
 *     was filed in a given year.
 *   - monitored_farmers = beneficiaries with at least one monitoring record
 *     under the current filters, so it moves with the filters.
 *   - visits = monitoring records filed under the current filters (a repeat
 *     visit is still a visit; it is only the seedling counts that de-duplicate).
 *   - reports = every monitoring record filed in the barangay, oldest first,
 *     up to MUNICIPALITY_REPORT_SLOTS of them shown. A slot with no record
 *     reads "Not yet monitored" -- nothing is invented to fill a slot.
 *
 * Location is read from the beneficiary record (province > municipality >
 * barangay) and normalised exactly like the admin report normalises it, so an
 * empty address becomes "Not Specified" on both sides instead of appearing as
 * two different areas.
 *
 * Batch labels follow the technician panel's own rule (the farmer's batch,
 * then the allocation's batch, then the distribution batch, then the
 * technician's first batch), so the labels in the dropdowns and in these
 * figures are always the same strings.
 *
 * Nothing here invents a measurement: every number is either a recorded
 * monitoring figure or a stored allocation.
 */

if (!function_exists('survivalBatchLabel')) {

/**
 * The batch label a record belongs to, following the technician panel's rule:
 * the farmer's own batch first, then the allocation's batch, then the
 * distribution batch, and finally the technician's earliest batch so records
 * written before batches were stored still read "Batch 1" instead of blank.
 */
function survivalBatchLabel(?string $farmerBatch, ?string $allocationBatch, ?string $distBatch, array $techFirst, int $techId): string
{
    foreach ([$farmerBatch, $allocationBatch, $distBatch] as $candidate) {
        if (!empty($candidate)) return (string)$candidate;
    }
    return $techFirst[$techId] ?? 'Batch 1';
}

} // function_exists guard

if (!function_exists('batchSortKey')) {

/** Numeric sort key for batch labels, so "Batch 2" sorts before "Batch 10". */
function batchSortKey(string $label): int
{
    if (preg_match('/(\d+)/', $label, $matches)) {
        return (int)$matches[1];
    }
    return PHP_INT_MAX;
}

} // function_exists guard

if (!defined('MUNICIPALITY_REPORT_SLOTS')) {
    /** Monitoring report slots shown per barangay. */
    define('MUNICIPALITY_REPORT_SLOTS', 9);
}

if (!function_exists('municipalitySurvivalData')) {

/**
 * Builds the municipality / barangay survival figures for one report view.
 *
 * @param  PDO   $pdo
 * @param  array $opts
 *   scope_provinces       => ['Aklan', ...]   limit to these provinces (empty = everywhere)
 *   scope_municipalities  => ['Calinog' => 'Iloilo', ...]  limit to these municipalities
 *   province/municipality/barangay => single active filter ('' = none)
 *   year                  => int, monitoring year filter (0 = all years)
 *   batch_id              => int, farmer_batches id filter (admin, 0 = all)
 *   batch_label           => string, batch label filter (technician, '' = all)
 *   technician_id         => int, only this technician's records and allocations
 * @return array {
 *   @type array $municipalities  keyed "province\0municipality", name-sorted
 *   @type array $barangays       keyed "province\0municipality\0barangay"
 *   @type array $farmers         keyed by municipality key: modal beneficiary list
 *   @type array $years           monitoring years present (filter options)
 *   @type array $batch_labels    batch labels present (filter options)
 *   @type array $totals          whole-view totals
 *   @type int   $slots           report slots shown per barangay
 * }
 */
function municipalitySurvivalData(PDO $pdo, array $opts = []): array
{
    $norm = static function ($value): string {
        $value = trim((string)$value);
        return $value === '' ? 'Not Specified' : $value;
    };

    $scopeProvinces = [];
    foreach ((array)($opts['scope_provinces'] ?? []) as $scopeProvince) {
        $scopeProvince = trim((string)$scopeProvince);
        if ($scopeProvince !== '') $scopeProvinces[$scopeProvince] = true;
    }

    $scopeMunicipalities = [];
    foreach ((array)($opts['scope_municipalities'] ?? []) as $scopeKey => $scopeValue) {
        if (is_int($scopeKey)) {
            $scopeName = trim((string)$scopeValue);
            $scopeProvinceOf = '';
        } else {
            $scopeName = trim((string)$scopeKey);
            $scopeProvinceOf = trim((string)$scopeValue);
        }
        if ($scopeName !== '') $scopeMunicipalities[$scopeName] = $scopeProvinceOf;
    }

    $filterProvince     = trim((string)($opts['province'] ?? ''));
    $filterMunicipality = trim((string)($opts['municipality'] ?? ''));
    $filterBarangay     = trim((string)($opts['barangay'] ?? ''));
    $filterYear         = (int)($opts['year'] ?? 0);
    $filterBatchId      = (int)($opts['batch_id'] ?? 0);
    $filterBatchLabel   = trim((string)($opts['batch_label'] ?? ''));
    $technicianId       = (int)($opts['technician_id'] ?? 0);

    // Normalised address expressions, identical to the admin report's own
    // normalisation so both sides key the same area the same way.
    $provinceSql     = "COALESCE(NULLIF(TRIM(f.province), ''), 'Not Specified')";
    $municipalitySql = "COALESCE(NULLIF(TRIM(f.municipality), ''), 'Not Specified')";
    $barangaySql     = "COALESCE(NULLIF(TRIM(f.barangay), ''), 'Not Specified')";

    // Scope shared by every query below (province list, municipality list).
    $scopeWhere  = [];
    $scopeParams = [];
    if ($scopeProvinces !== []) {
        $scopeWhere[] = $provinceSql . ' IN (' . implode(',', array_fill(0, count($scopeProvinces), '?')) . ')';
        foreach (array_keys($scopeProvinces) as $scopeProvinceName) $scopeParams[] = $scopeProvinceName;
    }
    if ($scopeMunicipalities !== []) {
        $scopeWhere[] = $municipalitySql . ' IN (' . implode(',', array_fill(0, count($scopeMunicipalities), '?')) . ')';
        foreach (array_keys($scopeMunicipalities) as $scopeMuniName) $scopeParams[] = $scopeMuniName;
    }

    // Every technician numbers their own batches from 1, so the plain label
    // repeats across the system; legacy records fall back to their
    // technician's earliest batch (same fallback the technician panel uses).
    $firstBatchLabel = [];
    foreach ($pdo->query("SELECT b.technician_id, b.batch_label
                          FROM distribution_batches b
                          JOIN (SELECT technician_id, MIN(batch_number) AS min_num
                                FROM distribution_batches GROUP BY technician_id) m
                            ON m.technician_id = b.technician_id AND m.min_num = b.batch_number") as $fb) {
        $fbTechId = (int)$fb['technician_id'];
        if (!isset($firstBatchLabel[$fbTechId])) {
            $firstBatchLabel[$fbTechId] = (string)$fb['batch_label'];
        }
    }

    // ---- Accumulators -------------------------------------------------
    $municipalities = [];  // key => municipality row
    $barangays      = [];  // key => barangay row
    $farmerInfo     = [];  // farmer_id => name / barangay (for the modal list)
    $farmerStats    = [];  // municipality key => farmer_id => batch label => stats
    $yearSet        = [];
    $batchLabelSet  = [];

    $emptyRow = static function (string $province, string $municipality, ?string $barangay = null): array {
        return [
            'province'     => $province,
            'municipality' => $municipality,
            'barangay'     => $barangay,
            'allocated'    => 0,
            'alive'        => 0,
            'dead'         => 0,
            'monitored'    => 0,
            'beneficiaries'=> 0,
            'visits'       => 0,
            'latest_visit' => null,
            'mfarmers'     => [],   // set of beneficiary ids monitored
            'batches'      => [],   // set of batch labels seen
            'reports'      => [],   // filed monitoring reports, oldest first
            'report_count' => 0,
        ];
    };

    $ensureMunicipality = static function (string $province, string $municipality) use (&$municipalities, $emptyRow): string {
        $key = $province . "\0" . $municipality;
        if (!isset($municipalities[$key])) {
            $municipalities[$key] = $emptyRow($province, $municipality);
        }
        return $key;
    };

    $ensureBarangay = static function (string $province, string $municipality, string $barangay) use (
        &$barangays, $ensureMunicipality, $emptyRow
    ): string {
        $ensureMunicipality($province, $municipality);
        $key = $province . "\0" . $municipality . "\0" . $barangay;
        if (!isset($barangays[$key])) {
            $barangays[$key] = $emptyRow($province, $municipality, $barangay);
        }
        return $key;
    };

    $passesLocation = static function (string $province, string $municipality, string $barangay) use (
        $filterProvince, $filterMunicipality, $filterBarangay
    ): bool {
        if ($filterProvince !== '' && $province !== $filterProvince) return false;
        if ($filterMunicipality !== '' && $municipality !== $filterMunicipality) return false;
        if ($filterBarangay !== '' && $barangay !== $filterBarangay) return false;
        return true;
    };

    /** The beneficiary's address as a monitoring report should show it. */
    $farmerName = static function (array $row): string {
        return trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
    };

    $rememberFarmer = static function (int $farmerId, string $name, string $barangay, string $muniKey) use (
        &$farmerInfo, &$farmerStats
    ): void {
        if (!isset($farmerInfo[$farmerId]) || ($farmerInfo[$farmerId]['name'] ?? '') === '') {
            $farmerInfo[$farmerId] = ['name' => $name, 'barangay' => $barangay, 'muni_key' => $muniKey];
        }
        if (!isset($farmerStats[$muniKey][$farmerId])) {
            $farmerStats[$muniKey][$farmerId] = [];
        }
    };

    $rememberBatchChip = static function (string $muniKey, int $farmerId, string $label) use (&$farmerStats): void {
        if (!isset($farmerStats[$muniKey][$farmerId][$label])) {
            $farmerStats[$muniKey][$farmerId][$label] = ['monitored' => 0, 'alive' => 0];
        }
    };

    $rememberVisit = static function (array &$row, ?string $visitDate): void {
        if ($visitDate === null || $visitDate === '') return;
        if (strpos($visitDate, '0000-00-00') === 0) return;
        if ($row['latest_visit'] === null || $visitDate > $row['latest_visit']) {
            $row['latest_visit'] = $visitDate;
        }
    };

    // ---- 1. Beneficiary base: who lives where (all-time) ---------------
    // Only the scope runs in SQL: the active location filters are applied in
    // PHP below, exactly like the monitoring and allocation rows, so one
    // spelling of an area can never split a view in two.
    $baseSql = 'SELECT ' . $provinceSql . ' AS province, '
        . $municipalitySql . ' AS municipality, '
        . $barangaySql . ' AS barangay, COUNT(*) AS beneficiaries'
        . ' FROM farmers f'
        . ($scopeWhere !== [] ? ' WHERE ' . implode(' AND ', $scopeWhere) : '')
        . ' GROUP BY 1, 2, 3';

    $baseStmt = $pdo->prepare($baseSql);
    $baseStmt->execute($scopeParams);
    foreach ($baseStmt->fetchAll(PDO::FETCH_ASSOC) as $baseRow) {
        $province     = $norm($baseRow['province']);
        $municipality = $norm($baseRow['municipality']);
        $barangay     = $norm($baseRow['barangay']);
        if (!$passesLocation($province, $municipality, $barangay)) continue;
        $bKey = $ensureBarangay($province, $municipality, $barangay);
        $barangays[$bKey]['beneficiaries'] += (int)$baseRow['beneficiaries'];
    }

    // ---- 2. Seedling allocations (what was distributed) ----------------
    $allocSql = "SELECT fa.allocation_id, fa.farmer_id, fa.technician_id, fa.quantity_given,
                        fa.date_distributed, fa.batch_id AS allocation_batch_id,
                        " . $provinceSql . " AS province,
                        " . $municipalitySql . " AS municipality,
                        " . $barangaySql . " AS barangay,
                        f.first_name, f.last_name,
                        fb.batch_label AS farmer_batch_label,
                        db.batch_label AS distribution_batch_label
                 FROM farmer_allocations fa
                 JOIN farmers f ON f.farmer_id = fa.farmer_id
                 LEFT JOIN farmer_batches fb ON fb.batch_id = fa.batch_id
                 LEFT JOIN distribution_batches db ON db.batch_id = fa.distribution_batch_id
                 WHERE fa.item_type = 'seedling'"
        . ($technicianId > 0 ? ' AND fa.technician_id = ?' : '')
        . ($scopeWhere !== [] ? ' AND ' . implode(' AND ', $scopeWhere) : '')
        . ' ORDER BY fa.allocation_id';

    $allocStmt = $pdo->prepare($allocSql);
    $allocStmt->execute(array_merge($technicianId > 0 ? [$technicianId] : [], $scopeParams));

    foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $allocRow) {
        $label = survivalBatchLabel(
            $allocRow['farmer_batch_label'] ?? null,
            null,
            $allocRow['distribution_batch_label'] ?? null,
            $firstBatchLabel,
            (int)$allocRow['technician_id']
        );
        // Option sets are built from everything this view may show, before the
        // active filters narrow it, so a filter can always be changed again.
        $batchLabelSet[$label] = true;

        $province     = $norm($allocRow['province']);
        $municipality = $norm($allocRow['municipality']);
        $barangay     = $norm($allocRow['barangay']);
        if (!$passesLocation($province, $municipality, $barangay)) continue;

        if ($filterYear > 0) {
            $distributed = trim((string)($allocRow['date_distributed'] ?? ''));
            if ($distributed === '' || (int)substr($distributed, 0, 4) !== $filterYear) continue;
        }
        if ($filterBatchId > 0) {
            $allocationBatchId = $allocRow['allocation_batch_id'] === null ? 0 : (int)$allocRow['allocation_batch_id'];
            if ($allocationBatchId !== $filterBatchId) continue;
        }
        if ($filterBatchLabel !== '' && $label !== $filterBatchLabel) continue;

        $bKey = $ensureBarangay($province, $municipality, $barangay);
        $barangays[$bKey]['allocated'] += max(0, (int)$allocRow['quantity_given']);
        $barangays[$bKey]['batches'][$label] = true;

        $farmerId = (int)$allocRow['farmer_id'];
        $mKey = $province . "\0" . $municipality;
        $rememberFarmer($farmerId, $farmerName($allocRow), $barangay, $mKey);
        $rememberBatchChip($mKey, $farmerId, $label);
    }

    // ---- 3. Monitoring records (what was measured) ---------------------
    $monSql = "SELECT m.record_id, m.allocation_id, m.farmer_id, m.technician_id,
                      m.surviving_seedlings, m.dead_seedlings, m.monitored_quantity,
                      m.visit_date, m.batch_id,
                      " . $provinceSql . " AS province,
                      " . $municipalitySql . " AS municipality,
                      " . $barangaySql . " AS barangay,
                      f.first_name, f.last_name,
                      fb.batch_label AS farmer_batch_label,
                      fb_fa.batch_label AS allocation_batch_label,
                      db.batch_label AS distribution_batch_label,
                      t.full_name AS technician_name
               FROM monitoring_records m
               JOIN farmers f ON f.farmer_id = m.farmer_id
               LEFT JOIN farmer_allocations fa ON fa.allocation_id = m.allocation_id
               LEFT JOIN farmer_batches fb ON fb.batch_id = m.batch_id
               LEFT JOIN farmer_batches fb_fa ON fb_fa.batch_id = fa.batch_id
               LEFT JOIN distribution_batches db ON db.batch_id = fa.distribution_batch_id
               LEFT JOIN technicians t ON t.technician_id = m.technician_id
               WHERE 1 = 1"
        . ($technicianId > 0 ? ' AND m.technician_id = ?' : '')
        . ($scopeWhere !== [] ? ' AND ' . implode(' AND ', $scopeWhere) : '')
        . ' ORDER BY m.allocation_id, m.visit_date, m.record_id';

    $monStmt = $pdo->prepare($monSql);
    $monStmt->execute(array_merge($technicianId > 0 ? [$technicianId] : [], $scopeParams));

    $filteredRecords = [];
    foreach ($monStmt->fetchAll(PDO::FETCH_ASSOC) as $monRow) {
        $visitDate  = trim((string)($monRow['visit_date'] ?? ''));
        $visitStamp = ($visitDate === '' || strpos($visitDate, '0000-00-00') === 0) ? '' : substr($visitDate, 0, 10);
        $label = survivalBatchLabel(
            $monRow['farmer_batch_label'] ?? null,
            $monRow['allocation_batch_label'] ?? null,
            $monRow['distribution_batch_label'] ?? null,
            $firstBatchLabel,
            (int)$monRow['technician_id']
        );
        $batchLabelSet[$label] = true;
        if ($visitStamp !== '') $yearSet[(int)substr($visitStamp, 0, 4)] = true;

        $province     = $norm($monRow['province']);
        $municipality = $norm($monRow['municipality']);
        $barangay     = $norm($monRow['barangay']);
        if (!$passesLocation($province, $municipality, $barangay)) continue;
        if ($filterYear > 0 && (int)substr($visitStamp, 0, 4) !== $filterYear) continue;
        if ($filterBatchId > 0) {
            $recordBatchId = $monRow['batch_id'] === null ? 0 : (int)$monRow['batch_id'];
            if ($recordBatchId !== $filterBatchId) continue;
        }
        if ($filterBatchLabel !== '' && $label !== $filterBatchLabel) continue;

        $monRow['_label']     = $label;
        $monRow['_visit']     = $visitStamp;
        $monRow['_province']  = $province;
        $monRow['_municipality'] = $municipality;
        $monRow['_barangay']  = $barangay;
        $filteredRecords[] = $monRow;
    }

    // Every filtered record is a filed report, a visit, and a batch seen in
    // the area; the seedling counts further down de-duplicate to the latest
    // record per allocation.
    $latestByAllocation = [];
    foreach ($filteredRecords as $monRow) {
        $province     = $monRow['_province'];
        $municipality = $monRow['_municipality'];
        $barangay     = $monRow['_barangay'];
        $bKey = $ensureBarangay($province, $municipality, $barangay);

        $alive    = (int)($monRow['surviving_seedlings'] ?? 0);
        $dead     = (int)($monRow['dead_seedlings'] ?? 0);
        $monitoredQty = $monRow['monitored_quantity'];
        $monitored = ($monitoredQty === null || $monitoredQty === '')
            ? ($alive + $dead) : (int)$monitoredQty;

        $barangays[$bKey]['visits']++;
        $barangays[$bKey]['batches'][$monRow['_label']] = true;
        $rememberVisit($barangays[$bKey], $monRow['_visit']);
        $barangays[$bKey]['reports'][] = [
            'record_id'  => (int)$monRow['record_id'],
            'visit_date' => $monRow['_visit'],
            'farmer'     => $farmerName($monRow),
            'farmer_id'  => (int)$monRow['farmer_id'],
            'alive'      => $alive,
            'dead'       => $dead,
            'monitored'  => $monitored,
            'rate'       => $monitored > 0 ? (float)round($alive / $monitored * 100, 2) : null,
            'technician' => trim((string)($monRow['technician_name'] ?? '')),
        ];

        // Rows arrive ordered by allocation, so the last record kept here is
        // the latest one for that allocation.
        $latestByAllocation['a' . (int)$monRow['allocation_id']] = $monRow;
    }

    foreach ($latestByAllocation as $monRow) {
        $alive    = (int)($monRow['surviving_seedlings'] ?? 0);
        $dead     = (int)($monRow['dead_seedlings'] ?? 0);
        $monitoredQty = $monRow['monitored_quantity'];
        $monitored = ($monitoredQty === null || $monitoredQty === '')
            ? ($alive + $dead) : (int)$monitoredQty;

        $bKey = $ensureBarangay($monRow['_province'], $monRow['_municipality'], $monRow['_barangay']);
        $barangays[$bKey]['alive']     += $alive;
        $barangays[$bKey]['dead']      += $dead;
        $barangays[$bKey]['monitored'] += $monitored;
        $barangays[$bKey]['mfarmers'][(int)$monRow['farmer_id']] = true;

        $farmerId = (int)$monRow['farmer_id'];
        $mKey = $monRow['_province'] . "\0" . $monRow['_municipality'];
        $rememberFarmer($farmerId, $farmerName($monRow), $monRow['_barangay'], $mKey);
        if (!isset($farmerStats[$mKey][$farmerId][$monRow['_label']])) {
            $farmerStats[$mKey][$farmerId][$monRow['_label']] = ['monitored' => 0, 'alive' => 0];
        }
        $farmerStats[$mKey][$farmerId][$monRow['_label']]['monitored'] += $monitored;
        $farmerStats[$mKey][$farmerId][$monRow['_label']]['alive']      += $alive;
    }

    // ---- 4. Municipalities assigned to a technician with no beneficiaries yet
    $existingMunicipality = [];
    foreach ($municipalities as $muniRow) {
        $existingMunicipality[strtolower($muniRow['municipality'])] = true;
    }
    foreach ($scopeMunicipalities as $scopeMuniName => $scopeMuniProvince) {
        if ($filterBarangay !== '') continue;  // rows come from the barangay itself
        if ($filterMunicipality !== '' && $scopeMuniName !== $filterMunicipality) continue;
        if ($filterProvince !== '') {
            if ($scopeMuniProvince === '' || $scopeMuniProvince !== $filterProvince) continue;
        }
        if (isset($existingMunicipality[strtolower($scopeMuniName)])) continue;
        $ensureMunicipality(
            $scopeMuniProvince !== '' ? $scopeMuniProvince : 'Not Specified',
            $scopeMuniName
        );
        $existingMunicipality[strtolower($scopeMuniName)] = true;
    }

    // ---- 5. Roll the barangay rows up into their municipalities --------
    $totals = [
        'allocated' => 0, 'alive' => 0, 'dead' => 0, 'monitored' => 0,
        'beneficiaries' => 0, 'monitored_farmers' => 0, 'visits' => 0,
        'report_count' => 0, 'rate' => null,
    ];

    foreach ($barangays as $bKey => $barangayRow) {
        $barangays[$bKey]['rate'] = $barangayRow['monitored'] > 0
            ? (float)round($barangayRow['alive'] / $barangayRow['monitored'] * 100, 2)
            : null;
        $barangays[$bKey]['monitored_farmers'] = count($barangayRow['mfarmers']);
        $barangays[$bKey]['batch_count']       = count($barangayRow['batches']);
        $barangays[$bKey]['report_count']      = count($barangayRow['reports']);
        unset($barangays[$bKey]['mfarmers'], $barangays[$bKey]['batches']);

        $mKey = $barangayRow['province'] . "\0" . $barangayRow['municipality'];
        $municipalities[$mKey]['allocated']     += $barangayRow['allocated'];
        $municipalities[$mKey]['alive']         += $barangayRow['alive'];
        $municipalities[$mKey]['dead']          += $barangayRow['dead'];
        $municipalities[$mKey]['monitored']     += $barangayRow['monitored'];
        $municipalities[$mKey]['beneficiaries'] += $barangayRow['beneficiaries'];
        $municipalities[$mKey]['visits']        += $barangayRow['visits'];
        $municipalities[$mKey]['mfarmers']      += $barangayRow['mfarmers'];
        $municipalities[$mKey]['batches']       += $barangayRow['batches'];
        $municipalities[$mKey]['report_count']  += $barangays[$bKey]['report_count'];
        $rememberVisit($municipalities[$mKey], $barangayRow['latest_visit']);
    }

    foreach ($municipalities as $mKey => $muniRow) {
        $municipalities[$mKey]['rate'] = $muniRow['monitored'] > 0
            ? (float)round($muniRow['alive'] / $muniRow['monitored'] * 100, 2)
            : null;
        $municipalities[$mKey]['monitored_farmers'] = count($muniRow['mfarmers']);
        $municipalities[$mKey]['batch_count']       = count($muniRow['batches']);
        unset($municipalities[$mKey]['mfarmers'], $municipalities[$mKey]['batches'], $municipalities[$mKey]['reports']);

        $totals['allocated']     += $muniRow['allocated'];
        $totals['alive']         += $muniRow['alive'];
        $totals['dead']          += $muniRow['dead'];
        $totals['monitored']     += $muniRow['monitored'];
        $totals['beneficiaries'] += $muniRow['beneficiaries'];
        $totals['visits']        += $muniRow['visits'];
        $totals['monitored_farmers'] += $muniRow['monitored_farmers'];
        $totals['report_count']  += $muniRow['report_count'];
    }
    $totals['rate'] = $totals['monitored'] > 0
        ? (float)round($totals['alive'] / $totals['monitored'] * 100, 2)
        : null;
    $totals['municipalities'] = count($municipalities);
    $totals['barangays']      = count($barangays);

    // ---- 6. Beneficiary detail for the municipality modal --------------
    $farmers = [];
    foreach ($farmerStats as $mKey => $byFarmer) {
        if (!isset($municipalities[$mKey])) continue;
        $list = [];
        foreach ($byFarmer as $farmerId => $byLabel) {
            $labels = array_keys($byLabel);
            usort($labels, static function (string $a, string $b): int {
                return batchSortKey($a) <=> batchSortKey($b) ?: strcmp($a, $b);
            });
            $chips = [];
            foreach ($labels as $label) {
                $stats = $byLabel[$label];
                $chips[] = [
                    'label'     => $label,
                    'monitored' => (int)$stats['monitored'],
                    'alive'     => (int)$stats['alive'],
                    'rate'      => $stats['monitored'] > 0
                        ? (float)round($stats['alive'] / $stats['monitored'] * 100, 2)
                        : null,
                ];
            }
            $info = $farmerInfo[$farmerId] ?? [];
            $list[] = [
                'fid'      => $farmerId,
                'name'     => (string)($info['name'] ?? ''),
                'barangay' => (string)($info['barangay'] ?? ''),
                'batches'  => $chips,
            ];
        }
        usort($list, static function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']);
        });
        $farmers[$mKey] = $list;
    }

    // ---- 7. Sort for display ------------------------------------------
    uasort($municipalities, static function (array $a, array $b): int {
        $cmp = strcasecmp($a['municipality'], $b['municipality']);
        return $cmp !== 0 ? $cmp : strcasecmp($a['province'], $b['province']);
    });
    uasort($barangays, static function (array $a, array $b): int {
        $cmp = strcasecmp($a['municipality'], $b['municipality']);
        if ($cmp !== 0) return $cmp;
        $cmp = strcasecmp($a['barangay'], $b['barangay']);
        return $cmp !== 0 ? $cmp : strcasecmp($a['province'], $b['province']);
    });

    $years = array_keys($yearSet);
    rsort($years);

    $batchLabels = array_keys($batchLabelSet);
    usort($batchLabels, static function (string $a, string $b): int {
        return batchSortKey($a) <=> batchSortKey($b) ?: strcmp($a, $b);
    });

    return [
        'municipalities' => $municipalities,
        'barangays'      => $barangays,
        'farmers'        => $farmers,
        'years'          => $years,
        'batch_labels'   => $batchLabels,
        'totals'         => $totals,
        'slots'          => MUNICIPALITY_REPORT_SLOTS,
    ];
}

} // function_exists guard

<?php
/**
 * Shared per-batch seedling lifecycle figures.
 *
 * Single source of truth for the batch numbers shown on BOTH sides of the app:
 *   - Admin:   distribution.php -> Distribution -> Distribution Details
 *   - Tech:    allocate_resources.php -> Designate Farm Location (map popup)
 * so the two views can never disagree.
 *
 * The lifecycle of one batch, in reporting order:
 *
 *   received        what the Admin distributed to the technician for this batch
 *                   (seedling_distribution.original_qty)
 *   distFarmers     what the technician handed on to farmers
 *                   (farmer_allocations.quantity_given)
 *   pendingFarmers  received - distFarmers, i.e. not yet given to any farmer
 *   planted         what farmers actually put in the ground: the fullest
 *                   assessment per allocation (surviving + dead). Taken as a
 *                   max so a re-entered record never loses seedlings.
 *   alive / dead    surviving and dead from the LATEST monitoring record per
 *                   allocation, so the figures keep updating across years of
 *                   visits instead of accumulating into a meaningless sum.
 *   survival_rate   alive / (alive + dead) from that same latest record, so it
 *                   is always a true 0-100% of the current standing crop.
 *   last_visit      date of the most recent visit behind alive/dead
 *   visits          how many monitoring records back this batch
 *
 * Attribution rules (unchanged from the original inline implementation in
 * distribution.php, so existing report figures do not move):
 *   - Allocations carrying an explicit distribution_batch_id are attributed to
 *     that batch directly.
 *   - The remainder (legacy rows with no link, plus overflow past a batch cap)
 *     falls back to matching per (technician, seedling) pool rows FIFO, then to
 *     any leftover residue across the technician's batches.
 *   - Every take is capped by the batch's received/distributed stock so a batch
 *     can never show more alive than it was given.
 *   - Records created before batch tracking fold into the technician's earliest
 *     batch, so they display under a real label instead of a legacy row.
 */

if (!function_exists('buildBatchLifecycleReport')) {

/**
 * Builds the batch lifecycle report for every technician.
 *
 * @return array {
 *   @type array $report   [technician_id => technician row with 'batches' and 'totals']
 *   @type array $labels   [technician_id => earliest batch label]
 * }
 */
function buildBatchLifecycleReport(PDO $pdo): array
{
    $batchReportData = [];
    $techBatchOrder  = [];
    $seedlingSlots   = [];
    $slotDist        = [];
    $batchReportFirstReal = [];

    /* ---------------------------------------------------------------------
     * Earliest batch label per technician, so records created before batch
     * tracking display under the technician's first placed batch (or
     * "Batch 1" when the admin hasn't opened any batch yet).
     * ------------------------------------------------------------------ */
    $techFirstBatchLabel = [];
    foreach ($pdo->query("SELECT b.technician_id, b.batch_label
                          FROM distribution_batches b
                          JOIN (SELECT technician_id, MIN(batch_number) AS min_num
                                FROM distribution_batches GROUP BY technician_id) m
                            ON m.technician_id = b.technician_id AND m.min_num = b.batch_number") as $fb) {
        if (!isset($techFirstBatchLabel[(int)$fb['technician_id']])) {
            $techFirstBatchLabel[(int)$fb['technician_id']] = (string)$fb['batch_label'];
        }
    }

    /* ---------------------------------------------------------------------
     * Seedling pool per (technician, batch, seedling):
     *   received  = original quantities given to the technician
     *   remaining = current pool quantities still on hand
     * Rows are ordered purely by date received (oldest first) so legacy
     * records and batches line up in the same order the allocation flow
     * depletes the pool with.
     * ------------------------------------------------------------------ */
    $reportBatchStmt = $pdo->query("
        SELECT t.technician_id, t.full_name,
               db.batch_id, db.batch_label, db.batch_number, db.status AS batch_status,
               sd.seedling_id,
               COALESCE(SUM(sd.original_qty), 0)  AS received,
               COALESCE(SUM(sd.seedling_qty), 0)  AS remaining
        FROM technicians t
        LEFT JOIN seedling_distribution sd
               ON sd.technician_id = t.technician_id
              AND sd.farmer_id IS NULL
        LEFT JOIN distribution_batches db ON sd.distribution_batch_id = db.batch_id
        GROUP BY t.technician_id, t.full_name, sd.distribution_batch_id,
                 db.batch_id, db.batch_label, db.batch_number, db.status, sd.seedling_id
        ORDER BY t.technician_id, COALESCE(MIN(sd.date_received), '9999-12-31'),
                 db.batch_number, (db.batch_id IS NULL), sd.seedling_id
    ");
    foreach ($reportBatchStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tid = (int)$row['technician_id'];
        $sid = isset($row['seedling_id']) ? (int)$row['seedling_id'] : 0;
        if ($sid === 0) continue;

        $batchKey = ($row['batch_id'] === null) ? 'legacy' : 'batch_' . (int)$row['batch_id'];
        $received  = (int)$row['received'];
        $remaining = (int)$row['remaining'];

        if (!isset($batchReportData[$tid])) {
            $batchReportData[$tid] = [
                'tech_id' => $tid,
                'name'    => (string)$row['full_name'],
                'batches' => [],
                'totals'  => ['received' => 0, 'remaining' => 0, 'distFarmers' => 0, 'plantedFarmers' => 0,
                              'alive' => 0, 'dead' => 0, 'visits' => 0]
            ];
        }
        if (!isset($batchReportData[$tid]['batches'][$batchKey])) {
            $batchReportData[$tid]['batches'][$batchKey] = [
                'batch_id'       => $row['batch_id'] !== null ? (int)$row['batch_id'] : null,
                'label'          => (string)($row['batch_label'] ?: ($techFirstBatchLabel[$tid] ?? 'Batch 1')),
                'status'         => $row['batch_id'] !== null ? (string)$row['batch_status'] : 'Open',
                'received'       => 0,
                'remaining'      => 0,
                'distFarmers'    => 0,
                'plantedFarmers' => 0,
                'alive'          => 0,
                'dead'           => 0,
                'visits'         => 0,
                'last_visit'     => null,
                'survival_rate'  => null,
            ];
        }
        $batchReportData[$tid]['batches'][$batchKey]['received']  += $received;
        $batchReportData[$tid]['batches'][$batchKey]['remaining'] += $remaining;
        $batchReportData[$tid]['totals']['received']              += $received;
        $batchReportData[$tid]['totals']['remaining']             += $remaining;

        $seedlingSlots[$tid][$sid][] = ['batchKey' => $batchKey, 'cap' => $received];
        $slotDist[$tid][$sid][$batchKey] = 0;

        if ($row['batch_id'] !== null && !isset($batchReportFirstReal[$tid])) {
            $batchReportFirstReal[$tid] = $batchKey;
        }
    }
    foreach ($batchReportData as $tid => $td) {
        $techBatchOrder[$tid] = array_keys($td['batches']);
    }

    /* ---------------------------------------------------------------------
     * Distributed to farmers = actual farmer allocation records.
     *
     * Attribution runs one allocation at a time so the result can also be
     * exposed as a per-allocation map (see $allocationBatch below). The
     * technician-side Designate Farm Location popup needs that map to work out
     * which received batch a farmer's seedlings actually came from, and the
     * technician-side report must not independently re-derive that, or the two
     * screens would eventually disagree.
     * ------------------------------------------------------------------ */
    $allocationBatch = [];
    $mapTech = [];
    $farmerAlloStmt = $pdo->query("
        SELECT allocation_id, technician_id, seedling_id, distribution_batch_id,
               quantity_given
        FROM farmer_allocations
        WHERE item_type = 'seedling'
        ORDER BY technician_id, seedling_id, date_distributed, allocation_id
    ");
    foreach ($farmerAlloStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tid = (int)$row['technician_id'];
        $sid = (int)$row['seedling_id'];
        $aid = (int)$row['allocation_id'];
        if (!isset($techBatchOrder[$tid])) continue;
        $left   = (int)$row['quantity_given'];
        $myBatch = [];

        if ($row['distribution_batch_id'] !== null) {
            $bk = 'batch_' . (int)$row['distribution_batch_id'];
            if (isset($batchReportData[$tid]['batches'][$bk])) {
                $b     = $batchReportData[$tid]['batches'][$bk];
                $avail = $b['received'] - $b['distFarmers'];
                $take  = min($left, $avail);
                if ($take > 0) {
                    $batchReportData[$tid]['batches'][$bk]['distFarmers'] += $take;
                    $batchReportData[$tid]['totals']['distFarmers']       += $take;
                    $slotDist[$tid][$sid][$bk] = ($slotDist[$tid][$sid][$bk] ?? 0) + $take;
                    $myBatch[$bk] = $take;
                    $left -= $take;
                }
            }
        }

        if (isset($seedlingSlots[$tid][$sid])) {
            foreach ($seedlingSlots[$tid][$sid] as $slot) {
                if ($left <= 0) break;
                $bk    = $slot['batchKey'];
                $b     = $batchReportData[$tid]['batches'][$bk];
                $avail = min($slot['cap'] - $slotDist[$tid][$sid][$bk], $b['received'] - $b['distFarmers']);
                $take  = min($left, $avail);
                if ($take <= 0) continue;
                $slotDist[$tid][$sid][$bk] += $take;
                $batchReportData[$tid]['batches'][$bk]['distFarmers'] += $take;
                $batchReportData[$tid]['totals']['distFarmers']       += $take;
                $myBatch[$bk] = ($myBatch[$bk] ?? 0) + $take;
                $left -= $take;
            }
        }

        if ($left > 0) {
            foreach ($techBatchOrder[$tid] as $bk) {
                if ($left <= 0) break;
                $b     = $batchReportData[$tid]['batches'][$bk];
                $avail = $b['received'] - $b['distFarmers'];
                $take  = min($left, $avail);
                if ($take <= 0) continue;
                $batchReportData[$tid]['batches'][$bk]['distFarmers'] += $take;
                $batchReportData[$tid]['totals']['distFarmers']       += $take;
                $myBatch[$bk] = ($myBatch[$bk] ?? 0) + $take;
                $left -= $take;
            }
        }

        if ($myBatch) {
            $allocationBatch[$aid] = $myBatch;
            $mapTech[$aid] = $tid;
        }
    }

    /* ---------------------------------------------------------------------
     * Planted by farmers = actual monitoring records (surviving + dead, taking
     * the fullest assessment per allocation). Attributed per (technician,
     * seedling) to the batches whose stock of that seedling was distributed,
     * capped so a batch never shows more planted than it distributed.
     * ------------------------------------------------------------------ */
    $slotPlant = [];
    $monitoringStmt = $pdo->query("
        SELECT m.technician_id, m.seedling_id, SUM(m.fullest) AS planted
        FROM (
            SELECT fa.technician_id, fa.seedling_id, fa.allocation_id,
                   MAX(COALESCE(mr.surviving_seedlings, 0) + COALESCE(mr.dead_seedlings, 0)) AS fullest
            FROM monitoring_records mr
            JOIN farmer_allocations fa ON mr.allocation_id = fa.allocation_id
            WHERE fa.item_type = 'seedling'
            GROUP BY fa.technician_id, fa.seedling_id, fa.allocation_id
        ) m
        GROUP BY m.technician_id, m.seedling_id
    ");
    foreach ($monitoringStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tid = (int)$row['technician_id'];
        $sid = (int)$row['seedling_id'];
        if (!isset($techBatchOrder[$tid])) continue;
        $left = (int)$row['planted'];

        if (isset($slotDist[$tid][$sid])) {
            foreach (array_keys($slotDist[$tid][$sid]) as $bk) {
                if ($left <= 0) break;
                $avail = $slotDist[$tid][$sid][$bk] - ($slotPlant[$tid][$sid][$bk] ?? 0);
                $take  = min($left, $avail);
                if ($take <= 0) continue;
                $slotPlant[$tid][$sid][$bk] = ($slotPlant[$tid][$sid][$bk] ?? 0) + $take;
                $batchReportData[$tid]['batches'][$bk]['plantedFarmers'] += $take;
                $batchReportData[$tid]['totals']['plantedFarmers']       += $take;
                $left -= $take;
            }
        }

        if ($left > 0) {
            foreach ($techBatchOrder[$tid] as $bk) {
                if ($left <= 0) break;
                $b     = $batchReportData[$tid]['batches'][$bk];
                $avail = $b['distFarmers'] - $b['plantedFarmers'];
                $take  = min($left, $avail);
                if ($take <= 0) continue;
                $batchReportData[$tid]['batches'][$bk]['plantedFarmers'] += $take;
                $batchReportData[$tid]['totals']['plantedFarmers']       += $take;
                $left -= $take;
            }
        }
    }

    /* ---------------------------------------------------------------------
     * Alive / Dead from the LATEST monitoring record per allocation.
     *
     * Only the newest visit is counted: successive monitoring visits re-count
     * the same standing crop, so summing them would inflate the batch every
     * time a technician files a report. This is what makes a 3-year-old batch
     * report its current alive/dead standing rather than a running total.
     * Attribution reuses the same slots and caps as 'planted' above.
     * ------------------------------------------------------------------ */
    $latestStmt = $pdo->query("
        SELECT fa.technician_id, fa.seedling_id, fa.allocation_id,
               COALESCE(mr.surviving_seedlings, 0) AS alive,
               COALESCE(mr.dead_seedlings, 0)      AS dead,
               mr.visit_date
        FROM farmer_allocations fa
        JOIN monitoring_records mr ON mr.allocation_id = fa.allocation_id
        WHERE fa.item_type = 'seedling'
          AND mr.record_id = (
                SELECT m2.record_id
                FROM monitoring_records m2
                WHERE m2.allocation_id = fa.allocation_id
                ORDER BY (m2.visit_date IS NULL), m2.visit_date DESC, m2.record_id DESC
                LIMIT 1
          )
        ORDER BY fa.technician_id, fa.seedling_id, fa.allocation_id
    ");
    $latestRows = $latestStmt->fetchAll(PDO::FETCH_ASSOC);

    // Pre-count monitoring records per batch for the "visits" column.
    $visitCountStmt = $pdo->query("
        SELECT mr.technician_id, fa.seedling_id, mr.allocation_id, COUNT(*) AS visits
        FROM monitoring_records mr
        JOIN farmer_allocations fa ON fa.allocation_id = mr.allocation_id
        WHERE fa.item_type = 'seedling'
        GROUP BY mr.technician_id, fa.seedling_id, mr.allocation_id
    ");
    $visitsByAllocation = [];
    foreach ($visitCountStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $visitsByAllocation[(int)$row['allocation_id']] = (int)$row['visits'];
    }

    $slotAlive = [];
foreach ($latestRows as $row) {
    $tid  = (int)$row['technician_id'];
    $sid  = (int)$row['seedling_id'];
    $aid  = (int)$row['allocation_id'];
    if (!isset($techBatchOrder[$tid])) continue;   // <-- add this
    $left = (int)$row['alive'] + (int)$row['dead'];
    if ($left <= 0) continue;
        $visits = $visitsByAllocation[$aid] ?? 1;
        $apply = static function (string $bk) use (&$batchReportData, $tid, $row, $left, $visits): int {
            $b    = &$batchReportData[$tid]['batches'][$bk];
            $room = $b['plantedFarmers'] - $b['alive'] - $b['dead'];
            $take = min($left, max(0, $room));
            if ($take <= 0) { unset($b); return 0; }
            $alive = (int)$row['alive'];
            $dead  = (int)$row['dead'];
            // Split the taken amount in the same proportion as the record.
            $takeAlive = (int)round($take * ($alive / $left));
            if ($takeAlive > $take) $takeAlive = $take;
            $takeDead = $take - $takeAlive;
            $b['alive']  += $takeAlive;
            $b['dead']   += $takeDead;
            $b['visits'] += $visits;
            $batchReportData[$tid]['totals']['alive']  += $takeAlive;
            $batchReportData[$tid]['totals']['dead']   += $takeDead;
            $batchReportData[$tid]['totals']['visits'] += $visits;
            if (!empty($row['visit_date']) && $row['visit_date'] !== '0000-00-00') {
                if ($b['last_visit'] === null || $row['visit_date'] > $b['last_visit']) {
                    $b['last_visit'] = $row['visit_date'];
                }
            }
            unset($b);
            return $take;
        };

        if (isset($slotDist[$tid][$sid])) {
            foreach (array_keys($slotDist[$tid][$sid]) as $bk) {
                if ($left <= 0) break;
                $used = $slotAlive[$tid][$sid][$bk] ?? 0;
                $avail = $slotDist[$tid][$sid][$bk] - $used;
                if ($avail <= 0) continue;
                $take = $apply($bk);
                $take = min($take, $avail);
                if ($take > 0) {
                    $slotAlive[$tid][$sid][$bk] = $used + $take;
                    $left -= $take;
                }
            }
        }

        if ($left > 0) {
            foreach ($techBatchOrder[$tid] as $bk) {
                if ($left <= 0) break;
                $take = $apply($bk);
                if ($take > 0) $left -= $take;
            }
        }
    }

    /* ---------------------------------------------------------------------
     * Clamp, derive the remaining figures, and fold pre-batch records into the
     * technician's earliest real batch so they show under a real label.
     * ------------------------------------------------------------------ */
    foreach ($batchReportData as $tid => &$td) {
        foreach ($td['batches'] as $bk => &$b) {
            $b['plantedFarmers'] = min($b['plantedFarmers'], $b['distFarmers']);
            // Alive + dead can never exceed what was actually planted.
            $assessed = $b['alive'] + $b['dead'];
            if ($assessed > $b['plantedFarmers'] && $assessed > 0) {
                $scale = $b['plantedFarmers'] / $assessed;
                $b['alive'] = (int)round($b['alive'] * $scale);
                $b['dead']  = (int)round($b['dead'] * $scale);
            }
            $standing = $b['alive'] + $b['dead'];
            $b['survival_rate'] = $standing > 0
                ? round(($b['alive'] / $standing) * 100, 1)
                : null;
            // Not yet given to any farmer.
            $b['pendingFarmers'] = max(0, $b['received'] - $b['distFarmers']);
        }
        unset($b);
        $td['totals']['plantedFarmers'] = min($td['totals']['plantedFarmers'], $td['totals']['distFarmers']);

        $totStanding = $td['totals']['alive'] + $td['totals']['dead'];
        if ($totStanding > $td['totals']['plantedFarmers'] && $totStanding > 0) {
            $scale = $td['totals']['plantedFarmers'] / $totStanding;
            $td['totals']['alive'] = (int)round($td['totals']['alive'] * $scale);
            $td['totals']['dead']  = (int)round($td['totals']['dead'] * $scale);
        }
        $totStanding = $td['totals']['alive'] + $td['totals']['dead'];
        $td['totals']['survival_rate'] = $totStanding > 0
            ? round(($td['totals']['alive'] / $totStanding) * 100, 1)
            : null;
        $td['totals']['pendingFarmers'] = max(0, $td['totals']['received'] - $td['totals']['distFarmers']);
    }
    unset($td);

    foreach ($batchReportData as $tid => &$td) {
        if (isset($td['batches']['legacy']) && isset($batchReportFirstReal[$tid])) {
            $target = &$td['batches'][$batchReportFirstReal[$tid]];
            foreach (['received', 'remaining', 'distFarmers', 'plantedFarmers',
                      'alive', 'dead', 'visits'] as $f) {
                $target[$f] += $td['batches']['legacy'][$f];
            }
            if ($target['last_visit'] === null
                || ($td['batches']['legacy']['last_visit'] !== null
                    && $td['batches']['legacy']['last_visit'] > $target['last_visit'])) {
                $target['last_visit'] = $td['batches']['legacy']['last_visit'];
            }
            unset($target);
            unset($td['batches']['legacy']);

            // Point the per-allocation map at the same batch the figures were
            // folded into, so the technician-side popup looks up a key that
            // still exists instead of the now-removed 'legacy' one.
            $foldTo = $batchReportFirstReal[$tid];
            foreach ($allocationBatch as $aid => $split) {
                if ((int)$mapTech[$aid] !== $tid || !isset($split['legacy'])) continue;
                $legacyAmt = $split['legacy'];
                unset($allocationBatch[$aid]['legacy']);
                $allocationBatch[$aid][$foldTo] = ($allocationBatch[$aid][$foldTo] ?? 0) + $legacyAmt;
            }
        }
    }
    unset($td);

    // Recompute the derived figures that the legacy fold-up invalidated.
    foreach ($batchReportData as &$td) {
        foreach ($td['batches'] as &$b) {
            $b['pendingFarmers'] = max(0, $b['received'] - $b['distFarmers']);
            $standing = $b['alive'] + $b['dead'];
            $b['survival_rate'] = $standing > 0 ? round(($b['alive'] / $standing) * 100, 1) : null;
        }
        unset($b);
    }
    unset($td);

    return [
        'report' => $batchReportData,
        'labels' => $techFirstBatchLabel,
        'allocationBatch' => $allocationBatch,
    ];
}

} // function_exists guard

if (!defined('DISTRIBUTION_BATCH_UNASSIGNED')) {
    /**
     * Bucket key for seedlings that cannot be traced to an Admin -> Technician
     * distribution batch at all, i.e. a technician the Admin never opened a
     * batch for. They still render as one card, under the same default label
     * the rest of the app has always fallen back to.
     */
    define('DISTRIBUTION_BATCH_UNASSIGNED', 'unassigned');
}

if (!function_exists('dominantDistributionBatchKey')) {

/**
 * The single Admin -> Technician distribution batch an allocation belongs to.
 *
 * Every current allocation carries exactly one distribution_batch_id, so the
 * split handed over by buildBatchLifecycleReport() is normally a single key.
 * Legacy rows and pool overflow can straddle two batches; the batch that
 * supplied the most seedlings wins, so one allocation is never counted on two
 * cards and the cards can always be summed without double counting.
 *
 * @param array $split [batchKey => quantity]
 */
function dominantDistributionBatchKey(array $split): string
{
    $key  = DISTRIBUTION_BATCH_UNASSIGNED;
    $best = 0;
    foreach ($split as $candidate => $amount) {
        $amount = (int)$amount;
        if ($amount > $best) {
            $best = $amount;
            $key  = (string)$candidate;
        }
    }
    return $key;
}

} // function_exists guard

if (!function_exists('buildFarmerDistributionStanding')) {

/**
 * A single farmer's standing crop, split by the ADMIN -> TECHNICIAN
 * distribution batch the seedlings came from.
 *
 * The batch-level figures in buildBatchLifecycleReport() describe the whole
 * batch across every farmer. The Designate Farm Location panel is scoped to
 * one farm, so the planted / alive / dead / survival rate shown on each batch
 * card must come from THAT farmer's own records while still being filed under
 * the batch the Admin actually distributed to the technician.
 *
 * $allocationBatch is the per-allocation map returned by
 * buildBatchLifecycleReport() -- [allocation_id => [batchKey => quantity]] --
 * so a card here can never disagree with the Admin's own batch report.
 *
 * Only the newest monitoring record per allocation is counted for alive/dead:
 * repeat visits re-count the same standing crop, so summing them would inflate
 * the numbers on every report the technician files. 'planted' is the fullest
 * assessment ever recorded for the allocation (surviving + dead), which is
 * what "planted" has always meant everywhere else in the app.
 *
 * @param array $allocationBatch [allocation_id => [batchKey => quantity]]
 * @return array [batchKey => [planted, alive, dead, survival_rate, visits,
 *                             last_visit, by_seedling => [seedling_id =>
 *                             [planted, alive, dead]]]]
 */
function buildFarmerDistributionStanding(PDO $pdo, int $farmerId, int $technicianId, array $allocationBatch): array
{
    $stmt = $pdo->prepare("
        SELECT fa.allocation_id, fa.seedling_id,
               COALESCE(mr.surviving_seedlings, 0) AS alive,
               COALESCE(mr.dead_seedlings, 0)      AS dead,
               MAX(COALESCE(mr.surviving_seedlings, 0) + COALESCE(mr.dead_seedlings, 0))
                   OVER (PARTITION BY fa.allocation_id) AS fullest,
               COUNT(*) OVER (PARTITION BY fa.allocation_id) AS visits,
               mr.visit_date
        FROM farmer_allocations fa
        JOIN monitoring_records mr ON mr.allocation_id = fa.allocation_id
        WHERE fa.farmer_id = ? AND fa.technician_id = ?
        ORDER BY (mr.visit_date IS NULL), mr.visit_date DESC, mr.record_id DESC
    ");
    $stmt->execute([$farmerId, $technicianId]);

    // Collapse to one row per allocation first: the fullest assessment, the
    // newest alive/dead, the visit count and the most recent visit date.
    $perAllocation = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $aid = (int)$row['allocation_id'];
        if (!isset($perAllocation[$aid])) {
            $perAllocation[$aid] = [
                'seedling_id' => (int)$row['seedling_id'],
                'fullest'     => (int)$row['fullest'],
                'alive'       => null,
                'dead'        => null,
                'visits'      => (int)$row['visits'],
                'last_visit'  => null,
            ];
        }
        // Rows arrive newest-first, so the first row seen is the latest visit.
        if ($perAllocation[$aid]['alive'] === null) {
            $perAllocation[$aid]['alive'] = (int)$row['alive'];
            $perAllocation[$aid]['dead']  = (int)$row['dead'];
        }
        $visit = $row['visit_date'] ?? null;
        if (!empty($visit) && $visit !== '0000-00-00'
            && ($perAllocation[$aid]['last_visit'] === null || $visit > $perAllocation[$aid]['last_visit'])) {
            $perAllocation[$aid]['last_visit'] = $visit;
        }
    }

    // The window's MAX is the fullest assessment and is what "planted" has
    // always meant. Every figure is accumulated PER ALLOCATION and then
    // summed, never maxed across allocations -- a farmer with three separate
    // allocations has three separate plantings to add up.
    $standing = [];
    foreach ($perAllocation as $aid => $allocation) {
        $batchKey = dominantDistributionBatchKey($allocationBatch[$aid] ?? []);
        if (!isset($standing[$batchKey])) {
            $standing[$batchKey] = [
                'planted'       => 0,
                'alive'         => 0,
                'dead'          => 0,
                'visits'        => 0,
                'last_visit'    => null,
                'survival_rate' => null,
                'by_seedling'   => [],
            ];
        }

        $seedlingId = (int)$allocation['seedling_id'];
        if (!isset($standing[$batchKey]['by_seedling'][$seedlingId])) {
            $standing[$batchKey]['by_seedling'][$seedlingId] = ['planted' => 0, 'alive' => 0, 'dead' => 0];
        }
        $standing[$batchKey]['planted'] += $allocation['fullest'];
        $standing[$batchKey]['alive']   += $allocation['alive'];
        $standing[$batchKey]['dead']    += $allocation['dead'];
        $standing[$batchKey]['visits']  += $allocation['visits'];
        $standing[$batchKey]['by_seedling'][$seedlingId]['planted'] += $allocation['fullest'];
        $standing[$batchKey]['by_seedling'][$seedlingId]['alive']   += $allocation['alive'];
        $standing[$batchKey]['by_seedling'][$seedlingId]['dead']    += $allocation['dead'];
        if ($allocation['last_visit'] !== null
            && ($standing[$batchKey]['last_visit'] === null
                || $allocation['last_visit'] > $standing[$batchKey]['last_visit'])) {
            $standing[$batchKey]['last_visit'] = $allocation['last_visit'];
        }
    }

    foreach ($standing as &$s) {
        $total = $s['alive'] + $s['dead'];
        $s['survival_rate'] = $total > 0 ? round(($s['alive'] / $total) * 100, 1) : null;
        // Planted can never be below what is currently being counted.
        if ($total > $s['planted']) $s['planted'] = $total;
    }
    unset($s);

    return $standing;
}

} // function_exists guard

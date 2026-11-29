<?php
/**
 * Shared group-based monitoring history: visits, seedling groups, and the
 * height change between them.
 *
 * Single source of truth for the per-visit measurements shown on BOTH sides of
 * the app:
 *   - Technician: technician_schedules.php (pre-fills the next visit),
 *     technician_reports.php (Height Progress by Group)
 *   - Admin:      survival_rate.php (Height Progress by Group)
 * so the two views can never disagree about what was measured.
 *
 * THE DATA MODEL
 * --------------
 * One monitoring_records row is ONE visit. The groups measured during that
 * visit live in the row's height_breakdown JSON:
 *
 *   [{"group_name":"Group 1","quantity":50,"height":45,"leaf_count":4,
 *     "leaf_color":"Green","pests":"No"}, ...]
 *
 * Two derived ideas sit on top of that, and both are computed here rather than
 * in the pages, so the technician and admin read identical numbers:
 *
 *   visit_number   visits are ordered by visit_date (ties broken by record_id)
 *                  and then numbered 1, 2, 3... so "Visit 2" always means the
 *                  same thing on both sides. Visit dates are compared at
 *                  day granularity, matching how the app already de-duplicates
 *                  same-day re-entries (latest record wins).
 *
 *   per-group height change   a group's height in this visit minus its height
 *                  in the previous visit that recorded the SAME group.
 *
 * GROUP IDENTITY
 * --------------
 * Groups are matched across visits by label, so a group's history stays
 * separated from its neighbours for the life of the batch. Records written
 * before groups were labelled have no group_name, and are matched by position
 * instead: the first group is "Group 1", the second "Group 2", and so on. That
 * keeps historic data readable without rewriting it, and a technician who keeps
 * the default labels keeps a stable identity either way. A label that only
 * exists in one visit has no predecessor, so it is reported as a new group
 * rather than being compared against an unrelated one.
 *
 * NOTHING here invents a measurement. Every height shown is either a group's
 * own recorded height or the record's own height column, and a visit with no
 * recorded height reports "not recorded" instead of carrying the previous
 * number forward as if it were new.
 */

if (!function_exists('monitoringGroupCondition')) {

/**
 * Scores one group's seedling condition from its own six figures.
 *
 * This is the single definition of the rule. It runs when a visit is saved (the
 * verdict is then stored in the group) and again for any record written before
 * that was stored, so the technician's form, the reports and the admin pages can
 * never apply different rules to the same group.
 *
 * A figure that was never measured is treated as unknown and simply does not
 * score, rather than counting as a zero-height or zero-leaf reading.
 *
 * @return string 'Good', 'At Risk', 'Critical', or 'N/A' when the group has no seedlings
 */
function monitoringGroupCondition(array $group): string
{
    $quantity = max(0, (int)($group['quantity'] ?? 0));
    if ($quantity <= 0) return 'N/A';

    $score = 0;

    $height = $group['height'] ?? null;
    if ($height !== null && $height !== '' && is_numeric($height)) {
        $height = (float)$height;
        $score += $height >= 40 ? 2 : ($height >= 30 ? 1 : -2);
    }

    $leafCount = $group['leaf_count'] ?? null;
    if ($leafCount !== null && $leafCount !== '' && is_numeric($leafCount)) {
        $leafCount = (int)$leafCount;
        $score += $leafCount >= 5 ? 2 : ($leafCount >= 3 ? 1 : -1);
    }

    $color = trim((string)($group['leaf_color'] ?? ''));
    $score += $color === 'Green' ? 1 : ($color === 'Yellow' ? -1 : ($color === 'Brown' ? -2 : 0));

    $pests = trim((string)($group['pests'] ?? ''));
    $score += $pests === 'Yes' ? -2 : ($pests === 'No' ? 1 : 0);

    if ($score >= 4) return 'Good';
    if ($score <= -1) return 'Critical';
    return 'At Risk';
}

} // function_exists guard

if (!function_exists('decodeMonitoringGroups')) {

/**
 * Decodes a height_breakdown JSON blob into labelled, typed groups.
 *
 * Unlabelled groups (records written before group_name existed) are labelled by
 * position so they still line up with the labels the app now stores.
 *
 * @param  mixed $json  the height_breakdown column value
 * @return array list of groups: label, key, position, quantity, height,
 *               leaf_count, leaf_color, pests, condition
 */
function decodeMonitoringGroups($json): array
{
    if (is_string($json)) {
        $json = trim($json);
        if ($json === '') return [];
    } elseif (!is_array($json)) {
        return [];
    }
    if (is_string($json)) {
        $decoded = json_decode($json, true);
    } else {
        $decoded = $json;
    }
    if (!is_array($decoded)) return [];

    $groups = [];
    foreach (array_values($decoded) as $position => $row) {
        if (!is_array($row)) continue;

        $label = isset($row['group_name']) ? trim((string)$row['group_name']) : '';
        if ($label === '') $label = 'Group ' . ($position + 1);

        $heightRaw = $row['height'] ?? '';
        $height    = (is_numeric($heightRaw) && (float)$heightRaw >= 0)
            ? round((float)$heightRaw, 2)
            : null;

        $leafRaw = $row['leaf_count'] ?? '';

        $quantity = max(0, (int)($row['quantity'] ?? 0));
        $leafColor = trim((string)($row['leaf_color'] ?? ''));
        $pests = trim((string)($row['pests'] ?? ''));

        /* The condition stored with the visit is what that group was filed as.
         * Rows written before it was stored carry no verdict, so it is scored
         * here from the group's own figures instead. */
        $storedCondition = trim((string)($row['condition'] ?? ''));
        $condition = $storedCondition !== ''
            ? $storedCondition
            : monitoringGroupCondition([
                'quantity'   => $quantity,
                'height'     => $height,
                'leaf_count' => ($leafRaw === '' || $leafRaw === null) ? null : max(0, (int)$leafRaw),
                'leaf_color' => $leafColor,
                'pests'      => $pests,
            ]);

        $groups[] = [
            'label'      => $label,
            'group_name' => $label,
            'key'        => mb_strtolower($label),
            'position'   => $position,
            'quantity'   => $quantity,
            'height'     => $height,
            'leaf_count' => ($leafRaw === '' || $leafRaw === null) ? null : max(0, (int)$leafRaw),
            'leaf_color' => $leafColor,
            'pests'      => $pests,
            'condition'  => $condition,
        ];
    }
    return $groups;
}

} // function_exists guard

if (!function_exists('weightedMonitoringHeight')) {

/**
 * The quantity-weighted average height across a visit's groups.
 *
 * This mirrors summarizeBreakdownTotals() in process_monitoring.php, which is
 * what writes the height column, so re-deriving it here agrees with what was
 * stored instead of quietly using a different rule.
 *
 * @return float|null null when no group carries both a quantity and a height
 */
function weightedMonitoringHeight(array $groups)
{
    $weighted = 0.0;
    $counted  = 0;
    foreach ($groups as $group) {
        $quantity = (int)($group['quantity'] ?? 0);
        $height   = $group['height'] ?? null;
        if ($quantity > 0 && $height !== null) {
            $weighted += $quantity * (float)$height;
            $counted  += $quantity;
        }
    }
    return $counted > 0 ? round($weighted / $counted, 2) : null;
}

} // function_exists guard

if (!function_exists('monitoringVisitSortKey')) {

/**
 * Day-granularity sort key for one monitoring record.
 *
 * Null and zero dates are treated as "not dated" rather than as the very
 * beginning of time, so an undated record still sorts sensibly against dated
 * ones instead of claiming to be Visit 1. Falls back to uploaded_at for those.
 */
function monitoringVisitSortKey(array $record): int
{
    $raw = trim((string)($record['visit_date'] ?? ''));
    if ($raw === '' || strpos($raw, '0000-00-00') === 0) {
        $raw = trim((string)($record['uploaded_at'] ?? ''));
    }
    if ($raw === '') return 0;
    $time = strtotime($raw);
    if ($time === false) return 0;
    // Collapse to midnight so two visits on the same day tie and fall back to
    // record_id, matching the report's own same-day handling.
    return (int)strtotime(date('Y-m-d', $time));
}

} // function_exists guard

if (!function_exists('sortMonitoringVisits')) {

/**
 * Orders monitoring records oldest-first and numbers them Visit 1, 2, 3...
 *
 * @return array the same records, re-indexed, each with 'visit_number'
 */
function sortMonitoringVisits(array $records): array
{
    $sorted = array_values($records);
    usort($sorted, static function (array $a, array $b): int {
        $keyA = monitoringVisitSortKey($a);
        $keyB = monitoringVisitSortKey($b);
        if ($keyA !== $keyB) return $keyA <=> $keyB;
        return (int)($a['record_id'] ?? 0) <=> (int)($b['record_id'] ?? 0);
    });
    foreach ($sorted as $index => $record) {
        $sorted[$index]['visit_number'] = $index + 1;
    }
    return $sorted;
}

} // function_exists guard

if (!function_exists('buildMonitoringVisitSeries')) {

/**
 * Builds the full visit-by-visit, group-by-group measurement history.
 *
 * @param  array $records monitoring records for ONE farmer and ONE batch, each
 *                        carrying at least record_id, visit_date and
 *                        height_breakdown
 * @return array {
 *   @type array $labels  every group label seen, in first-seen order
 *   @type array $visits  the visits, oldest first, each with its groups and the
 *                       change in each group's height since the previous visit
 * }
 */
function buildMonitoringVisitSeries(array $records): array
{
    $visits = [];
    $labels = [];

    foreach (sortMonitoringVisits($records) as $record) {
        $groups = decodeMonitoringGroups($record['height_breakdown'] ?? null);

        foreach ($groups as $group) {
            if (!in_array($group['label'], $labels, true)) {
                $labels[] = $group['label'];
            }
        }

        $columnHeight = $record['height'] ?? null;
        $columnHeight = (is_numeric($columnHeight) && (float)$columnHeight >= 0)
            ? round((float)$columnHeight, 2)
            : null;

        $surviving = $record['surviving_seedlings'] ?? null;
        $dead      = $record['dead_seedlings'] ?? null;
        $rate      = $record['survival_rate'] ?? null;
        // Callers pass rows straight from their own SELECT list, so this key is
        // not guaranteed to be present at all. Absent and NULL mean the same
        // thing here: fall back to surviving + dead.
        $monitored = $record['monitored_quantity'] ?? null;

        $visits[] = [
            'visit_number'   => (int)$record['visit_number'],
            'record_id'      => (int)($record['record_id'] ?? 0),
            'visit_date'     => (string)($record['visit_date'] ?? ''),
            'visit_date_ts'  => monitoringVisitSortKey($record),
            'condition'      => (string)($record['seedling_condition'] ?? 'N/A'),
            'monitored'      => $monitored !== null
                ? (int)$monitored
                : ((int)$surviving + (int)$dead),
            'surviving'      => $surviving !== null ? (int)$surviving : null,
            'dead'           => $dead !== null ? (int)$dead : null,
            'rate'           => is_numeric($rate) ? round((float)$rate, 2) : null,
            // Re-derived from the groups when possible, so the figure shown
            // always traces back to the individual measurements behind it.
            'average_height' => weightedMonitoringHeight($groups) ?? $columnHeight,
            'groups'         => $groups,
        ];
    }

    // Second pass: compare each group against the last height recorded for the
    // same group. Only a real measurement on both sides produces a delta; a
    // group missing from the previous visit, or not measured in this one, is
    // reported as unknown rather than being compared to the wrong visit.
    $previousHeight = [];
    foreach ($visits as $visitIndex => $visit) {
        foreach ($visit['groups'] as $groupIndex => $group) {
            $key  = $group['key'];
            $prev = $previousHeight[$key] ?? null;

            $group['prev_height'] = $prev;
            $group['delta']       = null;
            $group['delta_pct']   = null;

            if ($prev === null) {
                $group['direction'] = $group['height'] === null ? 'unknown' : 'baseline';
            } elseif ($group['height'] === null) {
                $group['direction'] = 'unknown';
            } else {
                $delta = round($group['height'] - $prev, 2);
                $group['delta']     = $delta;
                $group['delta_pct'] = $prev > 0 ? round(($delta / $prev) * 100, 1) : null;
                $group['direction'] = $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'flat');
            }

            // Carry the last known height so a visit that skipped this group
            // does not reset the comparison, but never invent a measurement:
            // the carried value is only ever used as the "previous" side.
            if ($group['height'] !== null) {
                $previousHeight[$key] = $group['height'];
            } else {
                $previousHeight[$key] = $prev;
            }

            $visits[$visitIndex]['groups'][$groupIndex] = $group;
        }
    }

    return ['labels' => $labels, 'visits' => $visits];
}

} // function_exists guard

if (!function_exists('latestMonitoringVisit')) {

/**
 * The most recent visit in a record set, with its groups and the visit number
 * the next visit will take.
 *
 * Used to pre-fill the next visit form: the technician sees the same groups,
 * with their previous heights, instead of an empty breakdown.
 *
 * @return array|null ['visit_number', 'record_id', 'visit_date', 'groups',
 *                     'next_visit_number', 'visit_count']
 */
function latestMonitoringVisit(array $records)
{
    $series = buildMonitoringVisitSeries($records);
    if (empty($series['visits'])) return null;

    $latest = $series['visits'][count($series['visits']) - 1];
    $latest['next_visit_number'] = count($series['visits']) + 1;
    $latest['visit_count']       = count($series['visits']);
    return $latest;
}

} // function_exists guard

if (!function_exists('formatMonitoringHeight')) {

/**
 * A recorded height for display, or an explicit "not recorded" so a blank can
 * never be mistaken for a measurement.
 */
function formatMonitoringHeight($height): string
{
    return $height === null ? 'Not recorded' : number_format((float)$height, 2) . ' cm';
}

} // function_exists guard

if (!function_exists('monitoringDeltaMeta')) {

/**
 * Presentation metadata for a group's change since the previous visit.
 *
 * @return array ['text', 'class', 'icon'] describing the direction, and an
 *               explicit "no comparison" state when there is nothing to
 *               compare against.
 */
function monitoringDeltaMeta($delta, $deltaPct = null): array
{
    if ($delta === null) {
        return ['text' => 'No comparison', 'class' => 'text-muted', 'icon' => '—'];
    }
    $delta = round((float)$delta, 2);
    if ($delta > 0) {
        $text = '+' . number_format($delta, 2) . ' cm';
        if ($deltaPct !== null) $text .= ' (' . ($deltaPct > 0 ? '+' : '') . number_format((float)$deltaPct, 1) . '%)';
        return ['text' => $text, 'class' => 'text-success', 'icon' => '▲'];
    }
    if ($delta < 0) {
        $text = number_format($delta, 2) . ' cm';
        if ($deltaPct !== null) $text .= ' (' . number_format((float)$deltaPct, 1) . '%)';
        return ['text' => $text, 'class' => 'text-danger', 'icon' => '▼'];
    }
    $text = '0.00 cm';
    if ($deltaPct !== null) $text .= ' (0.0%)';
    return ['text' => $text, 'class' => 'text-secondary', 'icon' => '='];
}

} // function_exists guard

if (!function_exists('deathReasonOptions')) {

/**
 * The selectable causes of death offered on the technician monitoring forms.
 * "Other" is the last option and pairs with a free-text field on the form.
 */
function deathReasonOptions(): array
{
    return [
        'Pest infestation',
        'Drought / lack of water',
        'Flooding / heavy rain',
        'Fire / burned by fire',
        'Eaten or damaged by cattle',
        'Eaten or damaged by goats',
        'Strong winds / typhoon',
        'Disease',
        'Soil or planting condition',
        'Physical damage',
        'Landslide',
        'Other',
    ];
}

} // function_exists guard

if (!function_exists('decodeDeathReasons')) {

/**
 * Normalises the stored death-reason value for one monitoring record.
 *
 * The column holds a JSON object of the form
 *
 *   {"causes":["Pest infestation", ...], "other":"...",
 *    "groups":[{"reason":"Pest infestation","quantity":50}, ...]}
 *
 * "groups" is the current shape: the number of seedlings lost to each reason.
 * "causes" is kept in step with it so older pages that only read the flat list
 * still show every reason.
 *
 * Records saved before "groups" existed have no quantities. Those come back with
 * a quantity of 0 so callers can tell "not broken down" from "broken down as
 * zero", and the cause is still listed rather than hidden.
 *
 * When the "Other" reason is used, it appears in the causes list and the free
 * text the technician typed rides in "other". Plain free text stored before this
 * feature reads back as a legacy "other".
 *
 * @return array ['causes' => string[], 'other' => string, 'groups' => array]
 */
function decodeDeathReasons($stored): array
{
    $empty = ['causes' => [], 'other' => '', 'groups' => []];
    $raw = is_scalar($stored) ? trim((string)$stored) : '';
    if ($raw === '') {
        return $empty;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !array_key_exists('causes', $decoded)) {
        return ['causes' => [], 'other' => trim((string)$raw), 'groups' => []];
    }

    $causes = array_values(array_unique(array_filter(array_map(
        static fn($c) => trim((string)$c),
        is_array($decoded['causes'] ?? null) ? $decoded['causes'] : []
    ))));
    $other = trim((string)($decoded['other'] ?? ''));

    // Build the grouped breakdown, keeping only reasons that are still known.
    $groups = [];
    foreach (is_array($decoded['groups'] ?? null) ? $decoded['groups'] : [] as $g) {
        if (!is_array($g)) continue;
        $reason = trim((string)($g['reason'] ?? ''));
        if ($reason === '') continue;
        if (!in_array($reason, deathReasonOptions(), true)) continue;
        $quantity = max(0, (int)($g['quantity'] ?? 0));
        if (isset($groups[$reason])) {
            $groups[$reason] += $quantity; // one row per reason
            continue;
        }
        $groups[$reason] = $quantity;
    }

    // Legacy rows with no quantities: list the cause, quantity unknown (0).
    if (!$groups) {
        foreach ($causes as $cause) {
            $groups[$cause] = 0;
        }
    }

    $groupList = [];
    foreach ($groups as $reason => $quantity) {
        $groupList[] = ['reason' => $reason, 'quantity' => $quantity];
    }

    return ['causes' => $causes, 'other' => $other, 'groups' => $groupList];
}

/**
 * Renders one grouped breakdown entry the way pages should display it: a reason
 * with its number of seedlings, or just the reason when no quantity was ever
 * recorded for it.
 *
 * @return array ['reason' => string, 'quantity' => int, 'label' => string]
 */
function deathReasonGroupRows($stored): array
{
    $decoded = decodeDeathReasons($stored);
    $other = $decoded['other'];
    $rows = [];

    foreach ($decoded['groups'] as $group) {
        $reason = $group['reason'];
        $quantity = (int)$group['quantity'];
        $display = ($reason === 'Other' && $other !== '') ? $other : $reason;
        $rows[] = [
            'reason'   => $reason,
            'quantity' => $quantity,
            'label'    => $quantity > 0
                ? $display . ' — ' . number_format($quantity)
                : $display,
        ];
    }

    return $rows;
}

} // function_exists guard

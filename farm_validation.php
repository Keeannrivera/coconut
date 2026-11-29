<?php
/**
 * Shared hectares / number-of-trees rules.
 * require_once this from the Beneficiary, Admin AND Technician save handlers
 * so all three sides enforce exactly the same limit.
 */

// Ratio: 1 hectare = approx. 70 trees.
const TREES_PER_HECTARE = 70;

// Explicit exceptions to the ratio, keyed by hectares formatted to 2 decimals.
// The spec states 0.5 ha => max 50 trees, but 0.5 x 70 = 35, so it is listed
// here. Delete this entry to use the pure 70/ha ratio everywhere.
const MAX_TREES_OVERRIDES = ['0.50' => 50];

/** Max trees allowed for a given hectare size (dynamic, floor of ha x 70). */
function calculateMaxTrees(float $hectares): int
{
    $key = number_format($hectares, 2, '.', '');
    if (isset(MAX_TREES_OVERRIDES[$key])) {
        return MAX_TREES_OVERRIDES[$key];
    }
    // round() first so float noise (e.g. 6.999999999) can't drop a tree
    return (int) floor(round($hectares * TREES_PER_HECTARE, 6));
}

/**
 * Validate raw form input.
 * Returns ['ok'=>bool, 'error'=>string, 'hectares'=>?float, 'trees'=>?int, 'max'=>?int]
 * Both values are optional (existing records may have neither), but if trees
 * is given, hectares is required so the limit can be computed.
 */
function validateFarmDetails($hectaresRaw, $treesRaw): array
{
    $h = trim((string) $hectaresRaw);
    $t = trim((string) $treesRaw);
    $out = ['ok' => true, 'error' => '', 'hectares' => null, 'trees' => null, 'max' => null];

    if ($h !== '') {
        if (!is_numeric($h) || (float) $h <= 0 || (float) $h > 999.99) {
            return ['ok' => false, 'error' => 'Hectares must be a number greater than 0 (up to 999.99).'] + $out;
        }
        $out['hectares'] = round((float) $h, 2);
        $out['max'] = calculateMaxTrees($out['hectares']);
    }

    if ($t !== '') {
        if (!preg_match('/^\d+$/', $t)) {
            return ['ok' => false, 'error' => 'Number of trees must be a whole number (0 or more).'] + $out;
        }
        $out['trees'] = (int) $t;
        if ($out['hectares'] === null) {
            return ['ok' => false, 'error' => 'Please enter the hectares before the number of trees.'] + $out;
        }
        if ($out['trees'] > $out['max']) {
            return ['ok' => false, 'error' =>
                "Number of trees ({$out['trees']}) exceeds the maximum of {$out['max']} trees allowed for "
                . rtrim(rtrim(number_format($out['hectares'], 2, '.', ''), '0'), '.') . " hectare(s)."] + $out;
        }
    }
    return $out;
}

/**
 * True if the submitted hectares/trees differ from what is stored.
 * Use it so untouched legacy values (which may already exceed the limit)
 * don't block unrelated edits; only changed values get validated.
 */
function farmDetailsChanged($hectaresRaw, $treesRaw, $currentHectares, $currentTrees): bool
{
    $h = trim((string) $hectaresRaw);
    $t = trim((string) $treesRaw);
    $newH = $h === '' ? null : (is_numeric($h) ? round((float) $h, 2) : false);
    $newT = $t === '' ? null : (preg_match('/^\d+$/', $t) ? (int) $t : false);
    $oldH = ($currentHectares === null || $currentHectares === '') ? null : round((float) $currentHectares, 2);
    $oldT = ($currentTrees === null || $currentTrees === '') ? null : (int) $currentTrees;
    return $newH !== $oldH || $newT !== $oldT;
}
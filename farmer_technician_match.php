<?php

/** Normalized string for location comparison (case-insensitive, trimmed). */
function farmer_location_norm(?string $s): string
{
    if ($s === null) {
        return '';
    }
    $s = trim($s);
    if ($s === '') {
        return '';
    }
    return strtolower(preg_replace('/\s+/u', ' ', $s));
}

/**
 * Pick technician_id whose assigned province/municipality/barangay best matches the farmer's address.
 * Priority: all three → municipality+province → province only.
 */
function farmer_match_technician_id(mysqli $conn, ?string $barangay, ?string $municipality, ?string $province): ?int
{
    $b = farmer_location_norm($barangay);
    $m = farmer_location_norm($municipality);
    $p = farmer_location_norm($province);
    if ($p === '') {
        return null;
    }

    $sql = "SELECT technician_id, province, municipality, barangay FROM technicians";
    $res = $conn->query($sql);
    if (!$res) {
        return null;
    }

    $bestId = null;
    $bestScore = -1;
    while ($row = $res->fetch_assoc()) {
        $tp = farmer_location_norm($row['province'] ?? null);
        $tm = farmer_location_norm($row['municipality'] ?? null);
        $tb = farmer_location_norm($row['barangay'] ?? null);

        $score = -1;
        if ($p === $tp && $m === $tm && $b !== '' && $b === $tb) {
            $score = 3;
        } elseif ($p === $tp && $m === $tm && $m !== '') {
            $score = 2;
        } elseif ($p === $tp && $p !== '') {
            $score = 1;
        }

        if ($score < 0) {
            continue;
        }
        $id = (int) $row['technician_id'];
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestId = $id;
        } elseif ($score === $bestScore && $bestId !== null && $id < $bestId) {
            $bestId = $id;
        }
    }

    return $bestScore >= 1 ? $bestId : null;
}

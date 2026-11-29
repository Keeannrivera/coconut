<?php
/* ============================================================================
 * Technician <-> beneficiary assignment: the one place the rule lives.
 *
 * THE RULE
 *   A technician's beneficiaries are the farmers whose (province, municipality)
 *   is one of that technician's rows in `technician_municipalities`. That table
 *   is the single source of truth (the admin screen already enforces one
 *   technician per municipality).
 *
 *   `farmers.technician_id` and the `technician_id` stamped on schedules,
 *   batches, allocations and monitoring records are only copies of that rule.
 *   They used to drift (deleted technician -> NULL, edited coverage -> stale
 *   id), and each page trusted a different copy, which is why the Allocation,
 *   Beneficiary List and Scheduling Visits sections disagreed.
 *
 *   Everything below derives from the coverage table, and
 *   syncTechnicianAssignments() rewrites the copies so every page - including
 *   ones that still filter on technician_id - sees the same answer.
 * ========================================================================== */

/* SQL fragment: "farmer row <alias> belongs to technician ?".
 * Contains exactly ONE positional placeholder (the technician id).
 * TRIM() makes stray spaces in either table irrelevant; the column collation
 * already makes the comparison case-insensitive. */
function technicianCoverageCondition(string $farmerAlias = 'f'): string {
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $farmerAlias);
    return "EXISTS (SELECT 1 FROM technician_municipalities tm_cov
                    WHERE tm_cov.technician_id = ?
                      AND TRIM(tm_cov.province)     = TRIM({$a}.province)
                      AND TRIM(tm_cov.municipality) = TRIM({$a}.municipality))";
}

/* True when the technician's current coverage includes this farmer row. */
function technicianCoversFarmer(PDO $pdo, int $techId, array $farmer): bool {
    $province     = trim((string)($farmer['province'] ?? ''));
    $municipality = trim((string)($farmer['municipality'] ?? ''));
    if ($techId <= 0 || $province === '' || $municipality === '') {
        return false;
    }
    $stmt = $pdo->prepare(
        "SELECT 1 FROM technician_municipalities
         WHERE technician_id = ? AND TRIM(province) = ? AND TRIM(municipality) = ? LIMIT 1"
    );
    $stmt->execute([$techId, $province, $municipality]);
    return (bool)$stmt->fetchColumn();
}

/* Is <table>.technician_id nullable? (Cached per request.) */
function assignmentColumnIsNullable(PDO $pdo, string $table, bool $refresh = false): bool {
    static $cache = [];
    if (!$refresh && array_key_exists($table, $cache)) {
        return $cache[$table];
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'technician_id'"
        );
        $stmt->execute([$table]);
        $v = $stmt->fetchColumn();
        return $cache[$table] = ($v === 'YES');
    } catch (PDOException $e) {
        return $cache[$table] = false;
    }
}

/* Re-points every stored copy of the assignment at the current coverage.
 *
 *   $techId = null  -> whole system (admin add / edit / delete technician).
 *   $techId = N     -> only rows that belong to, or should belong to, N
 *                      (cheap self-heal when a technician opens a page).
 *
 * What it does:
 *   1. farmers.technician_id          = the technician covering the farmer's
 *                                       municipality (NULL when nobody does).
 *   2. monitoring_schedules           follow the farmer to the current
 *                                       technician; schedules of a farmer nobody
 *                                       covers are detached, not left on a
 *                                       technician who no longer owns them.
 *   3. farmer_batches / farmer_allocations / monitoring_records
 *                                     rows orphaned by a deleted technician are
 *                                       adopted by the technician now covering
 *                                       the farmer. Rows owned by a live
 *                                       technician are left alone (audit trail,
 *                                       inventory accounting).
 *
 * Safe to run repeatedly. Each step is isolated so one missing table/column
 * cannot stop the rest. Returns the affected-row counts per step. */
function syncTechnicianAssignments(PDO $pdo, ?int $techId = null): array {
    $done = [];
    $scoped = $techId !== null;

    $run = function (string $label, string $sql, array $params = []) use ($pdo, &$done) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $done[$label] = $st->rowCount();
        } catch (PDOException $e) {
            error_log("syncTechnicianAssignments[$label]: " . $e->getMessage());
            $done[$label] = -1;
        }
    };

    // 1. Beneficiaries.
    $run('farmers',
        "UPDATE farmers f
         LEFT JOIN (SELECT TRIM(province) AS p, TRIM(municipality) AS m, MIN(technician_id) AS tid
                    FROM technician_municipalities
                    GROUP BY TRIM(province), TRIM(municipality)) c
                ON c.p = TRIM(f.province) AND c.m = TRIM(f.municipality)
         SET f.technician_id = c.tid
         WHERE NOT (f.technician_id <=> c.tid)" . ($scoped ? " AND (f.technician_id = ? OR c.tid = ?)" : ""),
        $scoped ? [$techId, $techId] : []);

    // 2. Schedules follow the beneficiary.
    $run('schedules_follow_farmer',
        "UPDATE monitoring_schedules s
         JOIN farmers f ON f.farmer_id = s.farmer_id
         SET s.technician_id = f.technician_id
         WHERE f.technician_id IS NOT NULL AND NOT (s.technician_id <=> f.technician_id)"
         . ($scoped ? " AND f.technician_id = ?" : ""),
        $scoped ? [$techId] : []);

    if (assignmentColumnIsNullable($pdo, 'monitoring_schedules')) {
        $run('schedules_detach_uncovered',
            "UPDATE monitoring_schedules s
             JOIN farmers f ON f.farmer_id = s.farmer_id
             SET s.technician_id = NULL
             WHERE f.technician_id IS NULL AND s.technician_id IS NOT NULL"
             . ($scoped ? " AND s.technician_id = ?" : ""),
            $scoped ? [$techId] : []);
    }

    // 3. Adopt records orphaned by a deleted technician.
    foreach (['farmer_batches', 'farmer_allocations', 'monitoring_records'] as $table) {
        if (!assignmentColumnIsNullable($pdo, $table)) {
            continue;
        }
        $run("adopt_$table",
            "UPDATE `$table` x
             JOIN farmers f ON f.farmer_id = x.farmer_id
             SET x.technician_id = f.technician_id
             WHERE x.technician_id IS NULL AND f.technician_id IS NOT NULL"
             . ($scoped ? " AND f.technician_id = ?" : ""),
            $scoped ? [$techId] : []);
    }

    return $done;
}

/* Throttled wrapper for technician-side pages: re-checks this technician's own
 * assignments at most every 30 seconds per session. */
function selfHealTechnicianAssignments(PDO $pdo, int $techId): void {
    $key = 'assignment_sync_at_' . $techId;
    if (isset($_SESSION[$key]) && (time() - (int)$_SESSION[$key]) < 30) {
        return;
    }
    syncTechnicianAssignments($pdo, $techId);
    $_SESSION[$key] = time();
}

/* Makes it possible to delete a technician WITHOUT destroying their
 * beneficiaries' history.
 *
 * Out of the box, deleting a technician cascade-deletes their schedules and
 * batches (and is blocked outright when allocations or monitoring records
 * exist). Here those four columns become nullable with ON DELETE SET NULL, so
 * the rows survive as "unassigned" until the replacement technician is given
 * the municipality, at which point syncTechnicianAssignments() hands them over.
 *
 * Idempotent; looks the real foreign-key names up instead of assuming them.
 * DDL commits implicitly, so call it OUTSIDE a transaction. Returns true when
 * all four tables are ready. */
function ensureTechnicianDetachSchema(PDO $pdo): bool {
    $ok = true;
    foreach (['monitoring_schedules', 'farmer_allocations', 'farmer_batches', 'monitoring_records'] as $table) {
        try {
            $exists = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
            $exists->execute([$table]);
            if (!$exists->fetchColumn()) {
                continue;
            }

            $fkStmt = $pdo->prepare(
                "SELECT k.CONSTRAINT_NAME, r.DELETE_RULE
                 FROM information_schema.KEY_COLUMN_USAGE k
                 JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                   ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
                  AND r.CONSTRAINT_NAME   = k.CONSTRAINT_NAME
                  AND r.TABLE_NAME        = k.TABLE_NAME
                 WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ?
                   AND k.COLUMN_NAME = 'technician_id'
                   AND k.REFERENCED_TABLE_NAME = 'technicians'"
            );
            $fkStmt->execute([$table]);
            $fks = $fkStmt->fetchAll(PDO::FETCH_ASSOC);

            $needsFix = !assignmentColumnIsNullable($pdo, $table);
            foreach ($fks as $fk) {
                if (strtoupper((string)$fk['DELETE_RULE']) !== 'SET NULL') {
                    $needsFix = true;
                }
            }
            if (!$needsFix) {
                continue;
            }

            $fkName = $fks[0]['CONSTRAINT_NAME'] ?? ('fk_' . $table . '_technician');
            foreach ($fks as $fk) {
                $pdo->exec("ALTER TABLE `$table` DROP FOREIGN KEY `" . str_replace('`', '', $fk['CONSTRAINT_NAME']) . "`");
            }
            $pdo->exec("ALTER TABLE `$table` MODIFY `technician_id` INT(11) NULL DEFAULT NULL");
            $pdo->exec("ALTER TABLE `$table` ADD CONSTRAINT `" . str_replace('`', '', $fkName) . "`
                        FOREIGN KEY (`technician_id`) REFERENCES `technicians` (`technician_id`) ON DELETE SET NULL");
            assignmentColumnIsNullable($pdo, $table, true); // drop the stale cached answer
        } catch (PDOException $e) {
            error_log("ensureTechnicianDetachSchema[$table]: " . $e->getMessage());
            $ok = false;
        }
    }
    return $ok;
}
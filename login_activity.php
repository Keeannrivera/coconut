<?php
/**
 * Login activity tracking for the Admin "Activity / Active Users" page.
 *
 * Stores ONE row per user (their latest login). user_type values:
 *   'Technician' | 'Farmer'
 *
 * Logging is best-effort only - a failure here must never break a normal
 * login, so every call degrades silently.
 */

function ensureLoginActivityTable(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS login_activity (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_type VARCHAR(20) NOT NULL,
                user_id INT NOT NULL,
                full_name VARCHAR(150) NOT NULL,
                username VARCHAR(100) NOT NULL,
                login_at DATETIME NOT NULL,
                UNIQUE KEY uq_login_user (user_type, user_id),
                KEY idx_login_at (login_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $ensured = true;
        return true;
    } catch (PDOException $e) {
        error_log('ensureLoginActivityTable: ' . $e->getMessage());
        return false;
    }
}

function recordLoginActivity(PDO $pdo, string $userType, int $userId, string $fullName, string $username): void
{
    if (!ensureLoginActivityTable($pdo)) {
        return;
    }
    try {
        $stmt = $pdo->prepare("
            INSERT INTO login_activity (user_type, user_id, full_name, username, login_at)
            VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                full_name = VALUES(full_name),
                username  = VALUES(username),
                login_at  = NOW()
        ");
        $stmt->execute([$userType, $userId, $fullName, $username]);
    } catch (PDOException $e) {
        error_log('recordLoginActivity: ' . $e->getMessage());
    }
}

/**
 * Human-friendly relative time ("just now", "12 minutes ago", "3 hours ago",
 * "5 days ago"). Falls back to a plain date for anything much older.
 */
function timeAgo(string $datetime, string $fallbackFormat = 'F j, Y'): string
{
    $ts = strtotime($datetime);
    if ($ts === false) {
        return $datetime;
    }
    $diff = time() - $ts;

    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return round($diff / 60) . ' minute' . (round($diff / 60) === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 86400) {
        return round($diff / 3600) . ' hour' . (round($diff / 3600) === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 604800) {
        return round($diff / 86400) . ' day' . (round($diff / 86400) === 1 ? '' : 's') . ' ago';
    }
    return date($fallbackFormat, $ts);
}
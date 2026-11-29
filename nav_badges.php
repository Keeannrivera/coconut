<?php

function getPendingScheduleCount(PDO $pdo, int $technicianId): int
{
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT s.schedule_id)
            FROM monitoring_schedules s
            JOIN farmers f ON s.farmer_id = f.farmer_id
            WHERE s.technician_id = ?
              AND COALESCE(s.status, '') NOT IN ('Completed', 'Rescheduled')
              AND NOT EXISTS (
                  SELECT 1 FROM monitoring_records mr
                  WHERE mr.schedule_id = s.schedule_id
              )
        ");
        $stmt->execute([$technicianId]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

function scheduleNavBadge(int $count): string
{
    if ($count <= 0) {
        return '';
    }
    $label = $count > 99 ? '99+' : (string)$count;
    return '<span class="nav-badge">' . htmlspecialchars($label) . '</span>';
}
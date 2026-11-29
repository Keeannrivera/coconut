<?php
session_start();
require_once '../database/db_connect.php';

header('Content-Type: application/json');

if (!isset($_SESSION['technician_id'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$tech_id = (int)$_SESSION['technician_id'];
$month   = (int)date('n');
$year    = (int)date('Y');

try {
    // 1. Seedlings & Seednuts received by technician (IN transactions, farmer_id IS NULL)
    $receiveStmt = $pdo->prepare("
        SELECT 
            SUM(sd.seedling_qty) AS total_seedlings,
            SUM(sd.seednut_qty) AS total_seednuts
        FROM seedling_distribution sd
        WHERE sd.technician_id = ?
          AND sd.farmer_id IS NULL
          AND sd.transaction_type = 'IN'
          AND MONTH(sd.date_received) = ?
          AND YEAR(sd.date_received) = ?
    ");
    $receiveStmt->execute([$tech_id, $month, $year]);
    $received = $receiveStmt->fetch(PDO::FETCH_ASSOC);

    $no_seedlings_received = (int)($received['total_seedlings'] ?? 0);
    $no_seednuts_received  = (int)($received['total_seednuts'] ?? 0);

    // Separate dates for seedlings and seednuts
    $seedlingDatesStmt = $pdo->prepare("
        SELECT GROUP_CONCAT(DISTINCT DATE(sd.date_received) ORDER BY sd.date_received SEPARATOR ', ') AS dates
        FROM seedling_distribution sd
        WHERE sd.technician_id = ?
          AND sd.farmer_id IS NULL
          AND sd.transaction_type = 'IN'
          AND sd.seedling_qty > 0
          AND MONTH(sd.date_received) = ?
          AND YEAR(sd.date_received) = ?
    ");
    $seedlingDatesStmt->execute([$tech_id, $month, $year]);
    $seedling_dates = $seedlingDatesStmt->fetchColumn() ?: '';

    $seednutDatesStmt = $pdo->prepare("
        SELECT GROUP_CONCAT(DISTINCT DATE(sd.date_received) ORDER BY sd.date_received SEPARATOR ', ') AS dates
        FROM seedling_distribution sd
        WHERE sd.technician_id = ?
          AND sd.farmer_id IS NULL
          AND sd.transaction_type = 'IN'
          AND sd.seednut_qty > 0
          AND MONTH(sd.date_received) = ?
          AND YEAR(sd.date_received) = ?
    ");
    $seednutDatesStmt->execute([$tech_id, $month, $year]);
    $seednut_dates = $seednutDatesStmt->fetchColumn() ?: '';

    // Varieties received
    $varietyStmt = $pdo->prepare("
        SELECT GROUP_CONCAT(DISTINCT cs.variety ORDER BY cs.seedling_name SEPARATOR ', ') AS varieties
        FROM seedling_distribution sd
        LEFT JOIN coconut_seedlings cs ON sd.seedling_id = cs.seedling_id
        WHERE sd.technician_id = ?
          AND sd.farmer_id IS NULL
          AND sd.transaction_type = 'IN'
          AND MONTH(sd.date_received) = ?
          AND YEAR(sd.date_received) = ?
    ");
    $varietyStmt->execute([$tech_id, $month, $year]);
    $type_variety = $varietyStmt->fetchColumn() ?: '';

    // Seedlings dispatched to farmers (farmer_allocations for this month)
    $dispatchStmt = $pdo->prepare("
        SELECT SUM(fa.quantity_given) AS total_dispatched
        FROM farmer_allocations fa
        WHERE fa.technician_id = ?
          AND MONTH(fa.date_distributed) = ?
          AND YEAR(fa.date_distributed) = ?
    ");
    $dispatchStmt->execute([$tech_id, $month, $year]);
    $no_seedlings_dispatched = (int)($dispatchStmt->fetchColumn() ?: 0);

    $no_seednuts_sown = $no_seednuts_received;

    // Get technician province for source_of_seednuts
    $techStmt = $pdo->prepare("SELECT province FROM technicians WHERE technician_id = ? LIMIT 1");
    $techStmt->execute([$tech_id]);
    $province = $techStmt->fetchColumn() ?: '';

    echo json_encode([
        'no_seedlings_received'   => $no_seedlings_received,
        'no_seednuts_received'    => $no_seednuts_received,
        'date_seedlings_received' => $seedling_dates,
        'date_seednuts_received'  => $seednut_dates,
        'source_of_seednuts'      => $province ? 'PCA ' . $province : 'PCA',
        'type_variety'            => $type_variety,
        'no_seednuts_sown'        => $no_seednuts_sown,
        'date_seednuts_sown'      => $seednut_dates,
        'no_seedlings_dispatched' => $no_seedlings_dispatched,
    ]);

} catch (PDOException $e) {
    error_log('get_report_data error: ' . $e->getMessage());
    echo json_encode(['error' => 'Database error']);
}

<?php
session_start();
require_once '../database/db_connect.php';
header('Content-Type: application/json');

if (!isset($_SESSION['technician_id'])) {
    echo json_encode(['error' => 'Not authorized']);
    exit();
}
$current_tech_id = (int)$_SESSION['technician_id'];

$farmer_id = filter_input(INPUT_POST, 'farmer_id', FILTER_VALIDATE_INT);
if (!$farmer_id) {
    echo json_encode(['error' => 'Invalid farmer']);
    exit();
}

try {
    // Make sure this farmer belongs to this technician.
    $check = $pdo->prepare("SELECT farmer_id FROM farmers WHERE farmer_id = ? AND technician_id = ?");
    $check->execute([$farmer_id, $current_tech_id]);
    if (!$check->fetch()) {
        echo json_encode(['error' => 'Not authorized for this farmer']);
        exit();
    }

    $upd = $pdo->prepare("UPDATE farmer_batches SET status = 'Completed', date_closed = NOW()
                           WHERE farmer_id = ? AND technician_id = ? AND status = 'Open'");
    $upd->execute([$farmer_id, $current_tech_id]);

    if ($upd->rowCount() === 0) {
        echo json_encode(['error' => 'No open batch found for this farmer']);
        exit();
    }

    echo json_encode(['success' => true]);
} catch (PDOException $e) {
    echo json_encode(['error' => 'Database error']);
}
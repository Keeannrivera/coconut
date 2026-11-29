<?php
session_start();
require_once '../database/db_connect.php';

header('Content-Type: application/json');

if (!isset($_SESSION['technician_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Not authenticated']);
    exit();
}

$technician_id = (int) $_SESSION['technician_id'];

try {
    $sql = "SELECT fa.allocation_id, fa.farmer_id, f.first_name, f.last_name,
                   fa.seedling_id, cs.seedling_name, cs.variety, fa.quantity_given,
                   fa.item_type, fa.batch_id,
                   COALESCE(
                       fb.batch_label,
                       db.batch_label,
                       (SELECT db2.batch_label FROM distribution_batches db2
                        WHERE db2.technician_id = fa.technician_id
                        ORDER BY db2.batch_number ASC, db2.batch_id ASC LIMIT 1),
                       'Batch 1'
                   ) AS batch_label,
                   COALESCE(
                       CASE WHEN fa.item_type = 'seednut' THEN sd.seednut_stock ELSE sd.seedling_stock END
                   , 0) AS tech_stock
            FROM farmer_allocations fa
            JOIN farmers f ON fa.farmer_id = f.farmer_id
            JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
            LEFT JOIN farmer_batches fb ON fa.batch_id = fb.batch_id
            LEFT JOIN distribution_batches db ON fa.distribution_batch_id = db.batch_id
            LEFT JOIN (
                SELECT seedling_id,
                       SUM(seedling_qty) AS seedling_stock,
                       SUM(seednut_qty) AS seednut_stock
                FROM seedling_distribution
                WHERE technician_id = ?
                GROUP BY seedling_id
            ) sd ON sd.seedling_id = fa.seedling_id
            WHERE fa.technician_id = ?
            ORDER BY f.last_name ASC, fa.batch_id ASC, cs.seedling_name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$technician_id, $technician_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['data' => $rows]);
    exit();

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error']);
    exit();
}

?>
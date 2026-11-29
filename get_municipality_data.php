<?php
session_start();
require_once '../database/db_connect.php';

header('Content-Type: application/json');

if (!isset($_SESSION['technician_id'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$tech_id     = (int)$_SESSION['technician_id'];
$municipality = isset($_GET['municipality']) ? trim($_GET['municipality']) : '';
$province     = isset($_GET['province']) ? trim($_GET['province']) : '';

if (!$municipality) {
    echo json_encode(['error' => 'Municipality required']);
    exit();
}

try {
    // 1. Get distinct barangays from farmers table for this municipality (assigned to this technician)
    $barangayStmt = $pdo->prepare("
        SELECT DISTINCT f.barangay
        FROM farmers f
        WHERE f.municipality = ?
          AND f.province = ?
          AND f.technician_id = ?
          AND f.barangay IS NOT NULL
          AND f.barangay != ''
        ORDER BY f.barangay
    ");
    $barangayStmt->execute([$municipality, $province, $tech_id]);
    $barangays = $barangayStmt->fetchAll(PDO::FETCH_COLUMN);

    // 2. District mapping (Region VI – Western Visayas legislative districts)
    $districtMap = [
        // Aklan
        'Altavas'       => '1st District',
        'Balete'        => '1st District',
        'Banga'         => '1st District',
        'Batan'         => '1st District',
        'Buruanga'      => '3rd District',
        'Ibajay'        => '3rd District',
        'Kalibo'        => '1st District',
        'Lezo'          => '1st District',
        'Libacao'       => '1st District',
        'Madalag'       => '1st District',
        'Makato'        => '1st District',
        'Malinao'       => '1st District',
        'Nabas'         => '3rd District',
        'New Washington' => '1st District',
        'Numancia'      => '1st District',
        'Tangalan'      => '3rd District',
        'Malay'         => '3rd District',
        'Pandan'        => '3rd District',
        'Bora'          => '3rd District',
        // Antique
        'Anini-y'       => '1st District',
        'Barbaza'       => '1st District',
        'Belison'       => '1st District',
        'Buguisong'     => '1st District',
        'Caluya'        => '2nd District',
        'Culasi'        => '2nd District',
        'Hamtic'        => '1st District',
        'Laua-an'       => '1st District',
        'Libertad'      => '2nd District',
        'Pandanan'      => '2nd District',
        'Pandora'       => '1st District',
        'Patnongon'     => '1st District',
        'San Jose'      => '1st District',
        'San Remigio'   => '2nd District',
        'Sebaste'       => '2nd District',
        'Sibalom'       => '1st District',
        'Tibiao'        => '2nd District',
        'Valderrama'    => '1st District',
        // Capiz
        'Cuartero'      => '1st District',
        'Dao'           => '1st District',
        'Dumalag'       => '1st District',
        'Dumarao'       => '1st District',
        'Ivisan'        => '2nd District',
        'Jamindan'      => '1st District',
        'Maayon'        => '2nd District',
        'Mambusao'      => '1st District',
        'Panay'         => '2nd District',
        'Panitan'       => '2nd District',
        'Pilar'         => '2nd District',
        'Pontevedra'    => '2nd District',
        'President Roxas' => '2nd District',
        'Roxas City'    => '2nd District',
        'Sapi-an'       => '2nd District',
        'Sigma'         => '1st District',
        // Guimaras
        'Buenavista'    => 'Lone District',
        'Jordan'        => 'Lone District',
        'Nueva Valencia' => 'Lone District',
        'San Lorenzo'   => 'Lone District',
        'Sibunag'       => 'Lone District',
        // Iloilo
        'Ajuy'          => '5th District',
        'Alimodian'     => '2nd District',
        'Anilao'        => '4th District',
        'Badiangan'     => '3rd District',
        'Balasan'       => '5th District',
        'Banate'        => '4th District',
        'Barotac Nuevo' => '4th District',
        'Barotac Viejo' => '5th District',
        'Batad'         => '5th District',
        'Bingawan'      => '3rd District',
        'Cabatuan'      => '3rd District',
        'Calinog'       => '3rd District',
        'Carles'        => '5th District',
        'Concepcion'    => '5th District',
        'Dingle'        => '4th District',
        'Dueñas'        => '4th District',
        'Dumangas'      => '4th District',
        'Estancia'      => '5th District',
        'Guimbal'       => '1st District',
        'Igbaras'       => '1st District',
        'Iloilo City'   => 'Lone District',
        'Janiuay'       => '3rd District',
        'Lambunao'      => '3rd District',
        'Leganes'       => '2nd District',
        'Leon'          => '2nd District',
        'Lemery'        => '5th District',
        'Lucban'        => '4th District',
        'Maasin'        => '3rd District',
        'Mina'          => '3rd District',
        'Miagao'        => '1st District',
        'New Lucena'    => '2nd District',
        'Oton'          => '1st District',
        'Pavia'         => '2nd District',
        'Passi City'    => '4th District',
        'Pototan'       => '3rd District',
        'San Dionisio'  => '5th District',
        'San Enrique'   => '4th District',
        'San Joaquin'   => '1st District',
        'San Miguel'    => '3rd District',
        'San Rafael'    => '5th District',
        'Santa Barbara' => '2nd District',
        'Sara'          => '5th District',
        'Tigbauan'      => '1st District',
        'Tubungan'      => '1st District',
        'Zarraga'       => '2nd District',
        // Negros Occidental
        'Bacolod City'  => '1st District',
        'Bago City'     => '4th District',
        'Binalbagan'    => '5th District',
        'Cadiz City'    => '2nd District',
        'Calatrava'     => '1st District',
        'Candoni'       => '6th District',
        'Cauayan'       => '6th District',
        'Enrique B. Magalona' => '2nd District',
        'Himamaylan City' => '5th District',
        'Hinigaran'     => '5th District',
        'Hinoba-an'     => '6th District',
        'Ilog'          => '6th District',
        'Isabela'       => '6th District',
        'Kabankalan City' => '6th District',
        'La Carlota City' => '4th District',
        'La Castellana' => '5th District',
        'Manapla'       => '2nd District',
        'Moises Padilla' => '5th District',
        'Murcia'        => '3rd District',
        'Pontevedra'    => '2nd District',
        'Pulupandan'    => '4th District',
        'Sagay City'    => '2nd District',
        'Salvador Benedicto' => '3rd District',
        'San Carlos City' => '1st District',
        'San Enrique'   => '3rd District',
        'Silay City'    => '2nd District',
        'Toboso'        => '1st District',
        'Valladolid'    => '4th District',
        'Victorias City' => '3rd District',
    ];

    $district = isset($districtMap[$municipality]) ? $districtMap[$municipality] : '';

    // 3. Seedling data for this municipality (via farmer_allocations → farmers)
    $seedStmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(fa.quantity_given), 0) AS total_dispatched,
            GROUP_CONCAT(DISTINCT cs.variety ORDER BY cs.seedling_name SEPARATOR ', ') AS varieties,
            GROUP_CONCAT(DISTINCT DATE(fa.date_distributed) ORDER BY fa.date_distributed SEPARATOR ', ') AS dispatch_dates
        FROM farmer_allocations fa
        JOIN farmers f ON fa.farmer_id = f.farmer_id
        LEFT JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
        WHERE fa.technician_id = ?
          AND f.municipality = ?
          AND f.province = ?
    ");
    $seedStmt->execute([$tech_id, $municipality, $province]);
    $seedData = $seedStmt->fetch(PDO::FETCH_ASSOC);

    $no_seedlings_dispatched = (int)($seedData['total_dispatched'] ?? 0);
    $type_variety = $seedData['varieties'] ?? '';
    $dispatch_dates = $seedData['dispatch_dates'] ?? '';

    // 4. Seedlings received by technician (total, not per municipality - these are incoming to tech)
    $receiveStmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(sd.seedling_qty), 0) AS total_seedlings,
            COALESCE(SUM(sd.seednut_qty), 0) AS total_seednuts,
            GROUP_CONCAT(DISTINCT DATE(sd.date_received) ORDER BY sd.date_received SEPARATOR ', ') AS receive_dates
        FROM seedling_distribution sd
        WHERE sd.technician_id = ?
          AND sd.farmer_id IS NULL
          AND sd.transaction_type = 'IN'
    ");
    $receiveStmt->execute([$tech_id]);
    $received = $receiveStmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'barangays'              => $barangays,
        'district'               => $district,
        'no_seedlings_dispatched' => $no_seedlings_dispatched,
        'type_variety'           => $type_variety,
        'dispatch_dates'         => $dispatch_dates,
        'no_seedlings_received'  => (int)($received['total_seedlings'] ?? 0),
        'no_seednuts_received'   => (int)($received['total_seednuts'] ?? 0),
        'date_seedlings_received' => $received['receive_dates'] ?? '',
    ]);

} catch (PDOException $e) {
    error_log('get_municipality_data error: ' . $e->getMessage());
    echo json_encode(['error' => 'Database error']);
}

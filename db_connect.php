<?php
$host = 'localhost';
$db   = 'pca';
$user = 'root';
$pass = '';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
     $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
     throw new \PDOException($e->getMessage(), (int)$e->getCode());
}

// Self-healing migration: keep a readable copy of the beneficiary password so
// PCA staff can view and read out login credentials. password stays bcrypt and
// remains the value verified at login; plain_password is display-only.
try {
    $plainPasswordColumn = $pdo->query("SHOW COLUMNS FROM farmer_accounts LIKE 'plain_password'")->fetch();
    if (!$plainPasswordColumn) {
        $pdo->exec("ALTER TABLE farmer_accounts ADD COLUMN plain_password VARCHAR(255) NULL AFTER password");
    }
} catch (\PDOException $e) {
    // Column missing and cannot be added (e.g. read-only DB): credential display
    // degrades to username only. Never fatal.
}
?>

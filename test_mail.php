<?php
/**
 * Mail test page. Open this in the browser to check that the visit
 * notification actually sends, without having to schedule a real visit.
 *
 * Delete this file once you are satisfied it works.
 */

require_once __DIR__ . '/visit_notification.php';

header('Content-Type: text/plain; charset=UTF-8');

echo "PCA visit notification - mail test\n";
echo str_repeat('=', 40) . "\n\n";

$username = pcaConfig('PCA_SMTP_USERNAME');
$password = pcaConfig('PCA_SMTP_PASSWORD');

printf("Sender account : %s\n", $username !== '' ? $username : '(not set)');
printf("From address   : %s\n", pcaConfig('PCA_MAIL_FROM_ADDRESS') ?: '(falls back to sender)');
printf("App password   : %s\n", $password !== '' ? 'set (' . strlen($password) . ' chars)' : 'NOT SET');
echo "\n";

if (!pcaMailConfigured()) {
    echo "RESULT: not attempted.\n";
    echo "Set PCA_SMTP_PASSWORD in includes/mail_config.php, then reload.\n";
} else {
    // The address to send the test to. Change this to your own address.
    $testEmail = $username;

    $mail = pcaCreateMailer();
    $mail->addAddress($testEmail, 'Mail Test');
    $mail->Subject = 'Scheduled Field Visit - PCA REGION VI (test)';
    $mail->Body = "This is a test of the PCA visit notification mailer.\r\n"
                . "If you are reading this, sending works.\r\n\r\n"
                . "COCO-TECH\r\n"
                . "Philippine Coconut Authority - Region VI";
    $mail->AltBody = $mail->Body;
    $mail->isHTML(true);
    $mail->Body = pcaVisitNotificationHtml(
        'Test Recipient',
        'This is a test of the PCA visit notification mailer. If you are reading this, sending works.',
        pcaFormatVisitDate(date('Y-m-d')),
        'Test Technician',
        'Calinog, Iloilo',
        false
    );

    try {
        $mail->send();
        echo "RESULT: sent.\n";
        echo "Check $testEmail (and spam) for the message.\n";
    } catch (Exception $e) {
        echo "RESULT: failed.\n";
        echo $e->getMessage() . "\n";
        echo "\n";
        echo "Common causes:\n";
        echo "  - the password is your normal Google password, not an app password\n";
        echo "  - the account has no 2-Step Verification, so no app password can exist\n";
        echo "  - the app password was revoked\n";
        echo "  - no internet connection or port 587 is blocked\n";
    }
}

// Also show whether real beneficiaries could be reached at all.
echo "\n" . str_repeat('-', 40) . "\n";
require_once __DIR__ . '/../database/db_connect.php';

try {
    $total = (int)$pdo->query("SELECT COUNT(*) FROM farmers")->fetchColumn();
    $withEmail = (int)$pdo->query("
        SELECT COUNT(DISTINCT f.farmer_id)
        FROM farmers f
        JOIN farmer_accounts a ON a.farmer_id = f.farmer_id
        WHERE a.username LIKE '%@%'
    ")->fetchColumn();

    echo "Beneficiaries with a usable email address: {$withEmail} of {$total}\n";
    if ($withEmail < $total) {
        echo "The other " . ($total - $withEmail) . " cannot be notified yet.\n";
    }
} catch (PDOException $e) {
    echo "Could not check beneficiary addresses: " . $e->getMessage() . "\n";
}
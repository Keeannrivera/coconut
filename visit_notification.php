<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/mail_config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
function pcaConfig(string $key): string
{
    $fromEnv = getenv($key);
    if ($fromEnv !== false && $fromEnv !== '') {
        return $fromEnv;
    }

    return defined($key) ? (string)constant($key) : '';
}
function pcaMailConfigured(): bool
{
    return pcaConfig('PCA_SMTP_USERNAME') !== '' && pcaConfig('PCA_SMTP_PASSWORD') !== '';
}
function pcaCreateMailer(): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';
    $mail->SMTPAuth   = true;
    $mail->Username   = pcaConfig('PCA_SMTP_USERNAME');
    $mail->Password   = pcaConfig('PCA_SMTP_PASSWORD');
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;
    $mail->CharSet    = 'UTF-8';
    $mail->Timeout    = 15;
    $mail->setFrom(
        pcaConfig('PCA_MAIL_FROM_ADDRESS') ?: pcaConfig('PCA_SMTP_USERNAME'),
        pcaConfig('PCA_MAIL_FROM_NAME') ?: 'Philippine Coconut Authority'
    );

    return $mail;
}
function pcaFarmerEmail(PDO $pdo, int $farmerId): ?string
{
    $stmt = $pdo->prepare("SELECT username FROM farmer_accounts WHERE farmer_id = ? ORDER BY id LIMIT 1");
    $stmt->execute([$farmerId]);
    $email = trim((string)$stmt->fetchColumn());

    return ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : null;
}

function pcaFormatVisitDate(string $date): string
{
    $dt = DateTime::createFromFormat('Y-m-d', substr(trim($date), 0, 10));
    return $dt ? $dt->format('F j, Y') : trim($date);
}
function pcaFormatVisitLocation(array $farmer, string $fallback): string
{
    $parts = array_filter([
        trim((string)($farmer['province'] ?? '')),
        trim((string)($farmer['municipality'] ?? '')),
        trim((string)($farmer['barangay'] ?? '')),
    ]);

    if (!$parts) {
        return trim($fallback) !== '' ? trim($fallback) : 'To be confirmed';
    }

    return implode(', ', $parts);
}

/**
 * Sends the "your technician will visit on this date" notice.
 *
 * @param bool $isReschedule Changes the wording so the beneficiary knows the
 *                          visit they were told about has moved.
 * @return bool True only when the mail was accepted by the SMTP server.
 */
function pcaSendVisitNotification(
    PDO $pdo,
    int $farmerId,
    string $visitDate,
    int $technicianId,
    bool $isReschedule = false,
    string $locationFallback = ''
): bool {
    if (!pcaMailConfigured()) {
        error_log('Visit notification skipped: SMTP credentials are not configured.');
        return false;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                f.first_name, f.last_name, f.middle_name, f.suffix,
                f.barangay, f.municipality, f.province,
                t.full_name AS technician_name,
                t.first_name AS technician_first,
                t.middle_name AS technician_middle,
                t.last_name AS technician_last,
                t.suffix AS technician_suffix
            FROM farmers f
            LEFT JOIN technicians t ON t.technician_id = ?
            WHERE f.farmer_id = ?
            LIMIT 1
        ");
        $stmt->execute([$technicianId, $farmerId]);
        $farmer = $stmt->fetch();

        if (!$farmer) {
            error_log("Visit notification skipped: no farmer row for farmer_id={$farmerId}.");
            return false;
        }

        $email = pcaFarmerEmail($pdo, $farmerId);
        if ($email === null) {
            error_log("Visit notification skipped: farmer_id={$farmerId} has no usable email address.");
            return false;
        }

        $farmerName = trim(pcaJoinNames($farmer, 'farmer'));
        $techName   = trim(pcaJoinNames($farmer, 'technician'));
        if ($techName === '') {
            $techName = 'Your PCA Technician';
        }

        $prettyDate  = pcaFormatVisitDate($visitDate);
        $location    = pcaFormatVisitLocation($farmer, $locationFallback);

        $subject = $isReschedule
            ? 'Scheduled Field Visit (Rescheduled) - PCA REGION VI'
            : 'Scheduled Field Visit - PCA REGION VI';

        $lead = $isReschedule
            ? 'We would like to inform you that your previously scheduled visit has been moved to a new date. A PCA technician will visit your coconut farm to check and monitor the coconut seedlings you received.'
            : 'We would like to inform you that a PCA technician will visit your coconut farm to check and monitor the coconut seedlings you received.';

        $details = "Visit Details:\r\n\r\n"
                 . "* Technician: {$techName}\r\n"
                 . "* Date of Visit: {$prettyDate}\r\n"
                 . "* Location: {$location}\r\n";

        $mail = pcaCreateMailer();
        $mail->addAddress($email, $farmerName);
        $mail->Subject = $subject;

        // Plain-text alternative so the notice still reads in clients that
        // refuse or fail to render HTML.
        $mail->Body = "Dear {$farmerName},\r\n\r\n"
                    . "Good day!\r\n\r\n"
                    . $lead . "\r\n\r\n"
                    . $details . "\r\n"
                    . "Please make sure that you are available on the scheduled date to assist the technician during the visit.\r\n\r\n"
                    . "Thank you for your cooperation.\r\n\r\n"
                    . "Philippine Coconut Authority – Region VI\r\n"
                    . "COCO-TECH: Coconut Seedling Monitoring and Web-Based Reporting Information System";
        $mail->AltBody = $mail->Body;

        $mail->isHTML(true);
        $mail->Body = pcaVisitNotificationHtml(
            $farmerName,
            $lead,
            $prettyDate,
            $techName,
            $location,
            $isReschedule
        );

        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Visit notification failed for farmer_id={$farmerId}: " . $e->getMessage());
        return false;
    } catch (PDOException $e) {
        error_log("Visit notification lookup failed for farmer_id={$farmerId}: " . $e->getMessage());
        return false;
    }
}

/**
 * Builds a display name from a row's name columns.
 *
 * The two tables disagree on shape: `farmers` stores bare first_name/last_name
 * with the _name suffix, `technicians` prefixes its columns and also keeps a
 * ready-made full_name. So the role selects the column names, and full_name is
 * the fallback when the individual columns were never filled in.
 *
 * @param array  $row    The farmer+technician row from the lookup query.
 * @param string $prefix 'farmer' or 'technician'.
 */
function pcaJoinNames(array $row, string $prefix): string
{
    $columns = $prefix === 'technician'
        ? [
            'first'  => 'technician_first',
            'middle' => 'technician_middle',
            'last'   => 'technician_last',
            'suffix' => 'technician_suffix',
        ]
        : [
            'first'  => 'first_name',
            'middle' => 'middle_name',
            'last'   => 'last_name',
            'suffix' => 'suffix',
        ];

    $value = static function (string $part) use ($row, $columns): string {
        return trim((string)($row[$columns[$part]] ?? ''));
    };

    $first  = $value('first');
    $middle = $value('middle');
    $last   = $value('last');
    $suffix = $value('suffix');

    $name = trim(implode(' ', array_filter([$first, $middle, $last])));

    // Fall back to the technician table's ready-made full_name when the split
    // name columns are empty.
    if ($name === '') {
        $name = trim((string)($row[$prefix . '_name'] ?? ''));
    }

    if ($name === '') {
        return '';
    }

    return $suffix !== '' ? $name . ' ' . $suffix : $name;
}

function pcaVisitNotificationHtml(
    string $farmerName,
    string $lead,
    string $prettyDate,
    string $techName,
    string $location,
    bool $isReschedule
): string {
    // Every value reaching the template comes from the database, so escape it.
    $farmerName = htmlspecialchars($farmerName, ENT_QUOTES, 'UTF-8');
    $lead       = htmlspecialchars($lead, ENT_QUOTES, 'UTF-8');
    $prettyDate = htmlspecialchars($prettyDate, ENT_QUOTES, 'UTF-8');
    $techName   = htmlspecialchars($techName, ENT_QUOTES, 'UTF-8');
    $location   = htmlspecialchars($location, ENT_QUOTES, 'UTF-8');

    $badgeLabel = $isReschedule ? 'RESCHEDULED' : 'SCHEDULED';
    $badgeColor = $isReschedule ? '#b45309' : '#198754';

    return <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <style>
            body { margin: 0; padding: 0; background: #f2f5f3; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #2b2b2b; line-height: 1.6; }
            .wrapper { width: 100%; padding: 24px 12px; }
            .container { max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
            .header { background: #145a32; color: #ffffff; padding: 24px; text-align: center; }
            .header h1 { margin: 0; font-size: 20px; letter-spacing: 0.5px; }
            .header p { margin: 6px 0 0; font-size: 13px; opacity: 0.9; }
            .badge { display: inline-block; margin-top: 14px; padding: 5px 14px; border-radius: 999px; background: {$badgeColor}; color: #ffffff; font-size: 12px; font-weight: 700; letter-spacing: 1px; }
            .content { padding: 28px 28px 8px; }
            .content p { margin: 0 0 16px; }
            table.details { width: 100%; border-collapse: collapse; margin: 20px 0; }
            table.details th, table.details td { text-align: left; padding: 11px 12px; border-bottom: 1px solid #e6ebe8; font-size: 15px; vertical-align: top; }
            table.details th { width: 34%; color: #145a32; font-weight: 600; white-space: nowrap; }
            .note { background: #eef6f0; border-left: 4px solid #198754; padding: 14px 16px; border-radius: 4px; margin: 20px 0; font-size: 15px; }
            .signature { margin-top: 24px; padding-top: 18px; border-top: 1px solid #e6ebe8; font-size: 15px; }
            .signature .org { font-weight: 700; color: #145a32; }
            .footer { padding: 16px 28px 24px; text-align: center; color: #7a8681; font-size: 12px; }
        </style>
    </head>
    <body>
        <div class="wrapper">
            <div class="container">
                <div class="header">
                    <h1>Scheduled Field Visit</h1>
                    <p>Philippine Coconut Authority &mdash; Region VI</p>
                    <span class="badge">{$badgeLabel}</span>
                </div>
                <div class="content">
                    <p>Dear {$farmerName},</p>
                    <p>Good day!</p>
                    <p>{$lead}</p>
                    <p><strong>Visit Details:</strong></p>
                    <table class="details">
                        <tr><th>Technician</th><td>{$techName}</td></tr>
                        <tr><th>Date of Visit</th><td>{$prettyDate}</td></tr>
                        <tr><th>Location</th><td>{$location}</td></tr>
                    </table>
                    <div class="note">
                        Please make sure that you are available on the scheduled date to assist the technician during the visit.
                    </div>
                    <p>Thank you for your cooperation.</p>
                    <div class="signature">
                        <span class="org">Philippine Coconut Authority &ndash; Region VI</span><br>
                        COCO-TECH: Coconut Seedling Monitoring and Web-Based Reporting Information System
                    </div>
                </div>
                <div class="footer">
                    This is an automated message. Please do not reply directly to this email.
                </div>
            </div>
        </div>
    </body>
    </html>
    HTML;
}
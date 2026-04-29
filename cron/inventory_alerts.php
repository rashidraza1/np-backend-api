<?php
/**
 * CRON Job: Kiosk Inventory Alerts
 * Execution: Every 15 minutes
 */

//require_once 'c:\xampp\htdocs\np-api\api\db.php';

require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;


// Simple encryption key - Should match api/email_config_api.php
define('ENCRYPTION_KEY', 'rsi-np-secret-key-2026');
define('ENCRYPTION_IV', '1234567890123456');

function decryptValue($value)
{
    if (empty($value))
        return $value;
    return openssl_decrypt($value, 'AES-256-CBC', ENCRYPTION_KEY, 0, ENCRYPTION_IV);
}

/**
 * Fetch all configurations from ps_config_settings
 */
function getSettings($pdo)
{
    $stmt = $pdo->query("SELECT section_key, field_key, field_value FROM ps_config_settings WHERE kiosk_id IS NULL");
    $raw = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $settings = [];
    foreach ($raw as $row) {
        $val = $row['field_value'];
        // Decrypt password
        if ($row['field_key'] === 'password') {
            $val = decryptValue($val);
        }
        $settings[$row['section_key']][$row['field_key']] = $val;
    }
    return $settings;
}

/**
 * Fetch inventory data for a kiosk
 */
function getInventory($pdo, $kioskId)
{
    $query = "SELECT 
                Denomination,
                SUM(CASE WHEN Status=0 AND CashBoxStatus=0 AND NoteStored=2 THEN 1 ELSE 0 END) as TotalMaster,
                SUM(CASE WHEN Status=1 AND CashBoxStatus=0 THEN 1 ELSE 0 END) as PayoutMaster,
                SUM(CASE WHEN Status=0 AND CashBoxStatus=0 AND NoteStored=1 THEN 1 ELSE 0 END) as TotalRecycle
              FROM ps_denominations 
              WHERE KioskID = :kioskId 
              AND Denomination IN (5, 10, 20, 50, 100, 200, 500, 1000)
              GROUP BY Denomination";
    $stmt = $pdo->prepare($query);
    $stmt->execute([':kioskId' => $kioskId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Check if alert should be sent based on frequency
 */
function shouldSendAlert($pdo, $kioskId, $type, $route, $frequency)
{
    if ($frequency === 'hourly') {
        $interval = '1 HOUR';
    } elseif ($frequency === 'daily') {
        $interval = '1 DAY';
    } else {
        // 'every_15_minutes' or default - always send if cron runs
        return true;
    }

    $stmt = $pdo->prepare("SELECT last_sent_at FROM ps_alert_logs 
                           WHERE kiosk_id = :kioskId AND alert_type = :type 
                           AND (route_number = :route OR (route_number IS NULL AND :route2 IS NULL)) 
                           AND last_sent_at > NOW() - INTERVAL $interval");
    $stmt->execute([':kioskId' => $kioskId, ':type' => $type, ':route' => $route, ':route2' => $route]);
    return $stmt->fetch() === false;
}

/**
 * Log the alert
 */
function logAlert($pdo, $kioskId, $type, $route)
{
    $stmt = $pdo->prepare("INSERT INTO ps_alert_logs (kiosk_id, alert_type, route_number, last_sent_at) 
                           VALUES (:kioskId, :type, :route, NOW()) 
                           ON DUPLICATE KEY UPDATE last_sent_at = NOW()");
    $stmt->execute([':kioskId' => $kioskId, ':type' => $type, ':route' => $route]);
}

/**
 * Log the email
 */
function logEmail($pdo, $kioskId, $type, $to, $subject, $message, $status)
{
    $stmt = $pdo->prepare("INSERT INTO ps_email_logs (kiosk_id, alert_type, to_email, subject, message, status) 
                           VALUES (:kioskId, :type, :to, :subject, :message, :status)");
    $stmt->execute([
        ':kioskId' => $kioskId,
        ':type' => $type,
        ':to' => $to,
        ':subject' => $subject,
        ':message' => $message,
        ':status' => $status
    ]);
}

/**
 * Send email (Placeholder for SMTP implementation)
 */
function sendEmail($to, $subject, $message, $smtpSettings)
{
    if (empty($to))
        return false;

    $mail = new PHPMailer(true);

    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host = $smtpSettings['host'] ?? '';
        $mail->SMTPAuth = true;
        $mail->Username = $smtpSettings['username'] ?? '';
        $mail->Password = $smtpSettings['password'] ?? '';

        $encryption = strtolower($smtpSettings['encryption'] ?? 'tls');
        if ($encryption === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->Port = (int) ($smtpSettings['port'] ?? 587);

        // Recipients
        $fromEmail = $smtpSettings['from_email'] ?? 'system@kiosk.com';
        $mail->setFrom($fromEmail, 'Kiosk Alerts');

        // Add recipients (support comma separated list)
        $toEmails = explode(',', $to);


        foreach ($toEmails as $email) {
            $email = trim($email);
            if (!empty($email)) {
                $mail->addAddress($email);
            }
        }

        // Content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $message;

        echo $mail->Send();
        return true;
    } catch (Exception $e) {
        // Log error if needed: error_log("PHPMailer Error: {$mail->ErrorInfo}");
        return false;
    }
}

// --- Main Execution ---

try {
    $settings = getSettings($pdo);
    $smtp = $settings['SMTP'] ?? [];
    $cbCfg = $settings['CASHBOX'] ?? [];
    $rnCfg = $settings['RECYCLE_NOTE'] ?? [];

    // Fetch all active kiosks
    $kioskStmt = $pdo->query("SELECT TableID as id, TitleEnglish as name FROM general_kiosk_master WHERE IsActive = 1");
    $kiosks = $kioskStmt->fetchAll();

    foreach ($kiosks as $kiosk) {
        $kioskId = $kiosk['id'];
        $kioskName = $kiosk['name'];
        $inventory = getInventory($pdo, $kioskId);

        // 1. CASHBOX ALERT
        $totalCashBox = 0;
        foreach ($inventory as $row) {
            $totalCashBox += (int) $row['TotalMaster'];
        }

        $cbThreshold = (int) ($cbCfg['cashbox_value'] ?? 10000);
        if ($totalCashBox >= 0) {
            $cbFrequency = $cbCfg['frequency'] ?? 'hourly';
            if (shouldSendAlert($pdo, $kioskId, 'CASHBOX', null, $cbFrequency)) {
                $to = $cbCfg['to_email'] ?? '';
                $subject = $cbCfg['subject'] ?? "CashBox Alert: $kioskName";
                //$message = $cbCfg['message'] ?? "CashBox alert for $kioskName ($kioskId). Total notes: $totalCashBox";
                $message = "CashBox alert for $kioskName ($kioskId). Total notes: $totalCashBox";

                // Replace placeholders
                $message = str_replace(['{kiosk_name}', '{kiosk_id}', '{total_cashbox}'], [$kioskName, $kioskId, $totalCashBox], $message);

                $status = sendEmail($to, $subject, $message, $smtp) ? 'SENT' : 'FAILED';
                logEmail($pdo, $kioskId, 'CASHBOX', $to, $subject, $message, $status);
                logAlert($pdo, $kioskId, 'CASHBOX', null);
            }
        }

        // 2. RECYCLE NOTE ALERT
        // First, fetch route mapping for this kiosk
        $routeStmt = $pdo->prepare("SELECT route, NoteValue FROM ps_note_routes WHERE KioskID = :kioskId AND route > 0");
        $routeStmt->execute([':kioskId' => $kioskId]);
        $routes = $routeStmt->fetchAll(PDO::FETCH_ASSOC);

        $rnThreshold = (int) ($rnCfg['note_value'] ?? 5);
        $rnFrequency = $rnCfg['frequency'] ?? 'hourly';
        $triggeredRoutes = [];

        foreach ($routes as $r) {
            $routeNum = $r['route'];
            $noteVal = $r['NoteValue'];

            // Find inventory for this note value
            $count = 0;
            foreach ($inventory as $row) {
                if ((int) $row['Denomination'] === (int) $noteVal) {
                    $count = max(0, (int) $row['TotalRecycle'] - (int) $row['PayoutMaster']);
                    break;
                }
            }

            if ($count < $rnThreshold) {
                if (shouldSendAlert($pdo, $kioskId, 'RECYCLE', $routeNum, $rnFrequency)) {
                    $triggeredRoutes[] = [
                        'route' => $routeNum,
                        'denomination' => $noteVal,
                        'count' => $count
                    ];
                }
            }
        }

        if (!empty($triggeredRoutes)) {
            $to = $rnCfg['to_email'] ?? '';
            $subject = $rnCfg['subject'] ?? "Recycle Note Alert: $kioskName";
            $messageBody = "Recycle alerts for $kioskName ($kioskId):<br><br>";

            foreach ($triggeredRoutes as $tr) {
                $messageBody .= "Route {$tr['route']} (Denomination {$tr['denomination']}): {$tr['count']} notes<br>";
            }

            $status = sendEmail($to, $subject, $messageBody, $smtp) ? 'SENT' : 'FAILED';
            logEmail($pdo, $kioskId, 'RECYCLE', $to, $subject, $messageBody, $status);

            foreach ($triggeredRoutes as $tr) {
                logAlert($pdo, $kioskId, 'RECYCLE', $tr['route']);
            }
        }
    }

    echo "Cron completed successfully at " . date('Y-m-d H:i:s') . "\n";

} catch (Throwable $e) {
    echo "Cron Error: " . $e->getMessage() . "\n";
}

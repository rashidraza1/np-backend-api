<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../api/bootstrap.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function campaign_load_smtp_settings(PDO $db): ?array {
    $row = $db->query('SELECT * FROM tblsurvey_campaign_smtp_settings WHERE is_active = 1 ORDER BY id DESC LIMIT 1')->fetch();
    if (!$row) return null;
    $row['smtp_password'] = campaign_decrypt($row['smtp_password_enc'] ?? '');
    return $row;
}

function campaign_smtp_send(PDO $db, string $toEmail, string $toName, string $subject, string $htmlBody): array {
    $settings = campaign_load_smtp_settings($db);
    if (!$settings) return ['success' => false, 'message' => 'SMTP is not configured.'];

    // Prefer PHPMailer if project already has it installed.
    if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        $mail = new PHPMailer(true);;
        try {
            $mail->isSMTP();
            $mail->Host = $settings['smtp_host'];
            $mail->Port = (int)$settings['smtp_port'];
            if (($settings['smtp_username'] ?? '') !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $settings['smtp_username'];
                $mail->Password = $settings['smtp_password'];
            }
            if (($settings['smtp_secure'] ?? '') !== 'none') $mail->SMTPSecure = $settings['smtp_secure'];
            $mail->setFrom($settings['from_email'], $settings['from_name'] ?: $settings['from_email']);
            if (!empty($settings['reply_to_email'])) $mail->addReplyTo($settings['reply_to_email']);
            $mail->addAddress($toEmail, $toName);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $htmlBody;
            $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody));
            $mail->send();
            return ['success' => true, 'message' => 'Email sent.'];
        } catch (Throwable $e) { return ['success' => false, 'message' => $e->getMessage()]; }
    }

    // Fallback for servers without PHPMailer. Uses PHP mail() with From header.
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type:text/html;charset=UTF-8\r\n";
    $headers .= 'From: ' . ($settings['from_name'] ?: $settings['from_email']) . ' <' . $settings['from_email'] . ">\r\n";
    if (!empty($settings['reply_to_email'])) $headers .= 'Reply-To: ' . $settings['reply_to_email'] . "\r\n";
    $ok = @mail($toEmail, $subject, $htmlBody, $headers);
    return ['success' => $ok, 'message' => $ok ? 'Email sent through PHP mail fallback.' : 'Email sending failed. Install PHPMailer for full SMTP support.'];
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/vms_mail_config.php';
require_once __DIR__ . '/vms_qr_helper.php';
require_once __DIR__ . '/vms_email_templates.php';
require_once __DIR__ . '/vms_badge_pdf_helper.php';

if (!function_exists('vms_mail_try_bootstrap_phpmailer')) {
    function vms_mail_try_bootstrap_phpmailer(): bool
    {
        if (class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            return true;
        }

        $autoload = __DIR__ . '/vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        }

        if (!class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            $phpMailerBase = __DIR__ . '/PHPMailer/src';
            $requiredFiles = [
                $phpMailerBase . '/PHPMailer.php',
                $phpMailerBase . '/SMTP.php',
                $phpMailerBase . '/Exception.php',
            ];
            $allPresent = true;
            foreach ($requiredFiles as $requiredFile) {
                if (!file_exists($requiredFile)) {
                    $allPresent = false;
                    break;
                }
            }
            if ($allPresent) {
                foreach ($requiredFiles as $requiredFile) {
                    require_once $requiredFile;
                }
            }
        }

        return class_exists('\PHPMailer\PHPMailer\PHPMailer');
    }
}

if (!function_exists('vms_mail_encode_header')) {
    function vms_mail_encode_header(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[\x20-\x7E]+$/', $value)) {
            return $value;
        }
        if (function_exists('mb_encode_mimeheader')) {
            return mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}

if (!function_exists('vms_mail_send_html')) {
    function vms_mail_send_html(string $to, string $subject, string $htmlBody, string $plainBody = '', array $attachments = []): void
    {
        $to = trim($to);
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Visitor email address is missing or invalid.');
        }

        $config = vms_mail_get_config();

        if (vms_mail_try_bootstrap_phpmailer()) {
            $mailClass = '\PHPMailer\PHPMailer\PHPMailer';

            try {
                $mail = new $mailClass(true);
                $mail->CharSet = 'UTF-8';
                $mail->Encoding = 'base64';

                if (($config['transport'] ?? 'smtp') === 'smtp') {
                    $smtp = $config['smtp'] ?? [];
                    $mail->isSMTP();
                    $mail->Host = (string) ($smtp['host'] ?? '');
                    $mail->Port = (int) ($smtp['port'] ?? 587);
                    $mail->SMTPAuth = (bool) ($smtp['auth'] ?? true);
                    $mail->Username = (string) ($smtp['username'] ?? '');
                    $mail->Password = (string) ($smtp['password'] ?? '');
                    $mail->Timeout = (int) ($smtp['timeout'] ?? 20);
                    $encryption = strtolower((string) ($smtp['encryption'] ?? 'tls'));
                    if ($encryption === 'tls') {
                        $mail->SMTPSecure = $mailClass::ENCRYPTION_STARTTLS;
                    } elseif ($encryption === 'ssl') {
                        $mail->SMTPSecure = $mailClass::ENCRYPTION_SMTPS;
                    }
                }

                $from = $config['from'] ?? [];
                $replyTo = $config['reply_to'] ?? [];
                $mail->setFrom((string) ($from['email'] ?? 'no-reply@example.com'), (string) ($from['name'] ?? 'RSI Visitor Management System'));
                if (!empty($replyTo['email'])) {
                    $mail->addReplyTo((string) $replyTo['email'], (string) ($replyTo['name'] ?? 'RSI Visitor Management System'));
                }

                $mail->addAddress($to);
                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body = $htmlBody;
                $mail->AltBody = $plainBody !== '' ? $plainBody : strip_tags($htmlBody);
                foreach ($attachments as $attachment) {
                    $content = (string) ($attachment['content'] ?? '');
                    if ($content === '') {
                        continue;
                    }
                    $mail->addStringAttachment(
                        $content,
                        (string) ($attachment['name'] ?? 'attachment.bin'),
                        'base64',
                        (string) ($attachment['type'] ?? 'application/octet-stream')
                    );
                }
                $mail->send();
                return;
            } catch (Throwable $exception) {
                if (empty($config['mail_fallback_enabled'])) {
                    throw new RuntimeException('Unable to send invitation email: ' . $exception->getMessage());
                }
            }
        }

        $from = $config['from'] ?? [];
        $fromEmail = (string) ($from['email'] ?? 'no-reply@example.com');
        $fromName = (string) ($from['name'] ?? 'RSI Visitor Management System');
        $encodedSubject = vms_mail_encode_header($subject);
        $encodedFromName = vms_mail_encode_header($fromName);

        $headers = [
            'MIME-Version: 1.0',
            'From: ' . sprintf('%s <%s>', $encodedFromName, $fromEmail),
            'Reply-To: ' . sprintf('%s <%s>', $encodedFromName, $fromEmail),
        ];

        if (!empty($attachments)) {
            $mixedBoundary = 'mix_' . md5((string) microtime(true));
            $altBoundary = 'alt_' . md5((string) (microtime(true) . 'alt'));
            $headers[] = 'Content-Type: multipart/mixed; boundary= . $mixedBoundary . ';

            $plainPart = $plainBody !== '' ? $plainBody : strip_tags($htmlBody);
            $message = '';
            $message .= '--' . $mixedBoundary . "\r\n";
            $message .= 'Content-Type: multipart/alternative; boundary= . $altBoundary . ' . "\r\n\r\n";
            $message .= '--' . $altBoundary . "\r\n";
            $message .= 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
            $message .= 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n";
            $message .= $plainPart . "\r\n\r\n";
            $message .= '--' . $altBoundary . "\r\n";
            $message .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
            $message .= 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n";
            $message .= $htmlBody . "\r\n\r\n";
            $message .= '--' . $altBoundary . '--' . "\r\n";

            foreach ($attachments as $attachment) {
                $content = (string) ($attachment['content'] ?? '');
                if ($content === '') {
                    continue;
                }
                $name = (string) ($attachment['name'] ?? 'attachment.bin');
                $type = (string) ($attachment['type'] ?? 'application/octet-stream');
                $message .= '--' . $mixedBoundary . "\r\n";
                $message .= 'Content-Type: ' . $type . '; name= . addslashes($name) . ' . "\r\n";
                $message .= 'Content-Transfer-Encoding: base64' . "\r\n";
                $message .= 'Content-Disposition: attachment; filename= . addslashes($name) . ' . "\r\n\r\n";
                $message .= chunk_split(base64_encode($content)) . "\r\n";
            }

            $message .= '--' . $mixedBoundary . '--';

            if (!function_exists('mail') || !@mail($to, $encodedSubject, $message, implode("\r\n", $headers))) {
                throw new RuntimeException('Unable to send invitation email with badge attachment. Configure SMTP settings or install PHPMailer in the common folder.');
            }
        } else {
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: 8bit';
            if (!function_exists('mail') || !@mail($to, $encodedSubject, $htmlBody, implode("\r\n", $headers))) {
                throw new RuntimeException('Unable to send invitation email. Configure SMTP settings or install PHPMailer in the common folder.');
            }
        }
    }
}

if (!function_exists('vms_mail_lookup_scalar')) {
    function vms_mail_lookup_scalar(mysqli $db, string $sql, string $types, array $params, string $field): string
    {
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            return '';
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        return trim((string) ($row[$field] ?? ''));
    }
}

if (!function_exists('vms_mail_lookup_company_name')) {
    function vms_mail_lookup_company_name(mysqli $db, int $companyId): string
    {
        return $companyId > 0
            ? vms_mail_lookup_scalar($db, 'SELECT CompanyNameEnglish FROM vms_companies WHERE TableID = ? LIMIT 1', 'i', [$companyId], 'CompanyNameEnglish')
            : '';
    }
}

if (!function_exists('vms_mail_lookup_branch_name')) {
    function vms_mail_lookup_branch_name(mysqli $db, int $branchId): string
    {
        return $branchId > 0
            ? vms_mail_lookup_scalar($db, 'SELECT BranchNameEnglish FROM vms_branches WHERE TableID = ? LIMIT 1', 'i', [$branchId], 'BranchNameEnglish')
            : '';
    }
}

if (!function_exists('vms_mail_lookup_employee_name')) {
    function vms_mail_lookup_employee_name(mysqli $db, int $employeeId): string
    {
        if ($employeeId <= 0) {
            return '';
        }
        return vms_mail_lookup_scalar($db, 'SELECT EmployeeName FROM vms_employees WHERE TableID = ? LIMIT 1', 'i', [$employeeId], 'EmployeeName');
    }
}

if (!function_exists('vms_mail_lookup_visitor_name')) {
    function vms_mail_lookup_visitor_name(mysqli $db, int $visitorId): string
    {
        if ($visitorId <= 0) {
            return '';
        }
        return vms_mail_lookup_scalar($db, 'SELECT VisitorNameEnglish FROM vms_visitors WHERE TableID = ? LIMIT 1', 'i', [$visitorId], 'VisitorNameEnglish');
    }
}

if (!function_exists('vms_send_visit_invitation_email')) {
    function vms_send_visit_invitation_email(mysqli $db, array $visit): array
    {
        $visitorEmail = trim((string) ($visit['visitor_email'] ?? ''));
        if ($visitorEmail === '' || filter_var($visitorEmail, FILTER_VALIDATE_EMAIL) === false) {
            return [
                'sent' => false,
                'message' => 'Visitor email address is missing or invalid.',
            ];
        }

        $companyId = (int) ($visit['company_id'] ?? 0);
        $branchId = (int) ($visit['branch_id'] ?? 0);
        $employeeId = (int) ($visit['employee_id'] ?? 0);
        $visitorId = (int) ($visit['visitor_id'] ?? 0);

        $normalizedVisit = [
            'visitor_name' => trim((string) ($visit['visitor_name'] ?? '')) ?: vms_mail_lookup_visitor_name($db, $visitorId),
            'company_name' => trim((string) ($visit['company_name'] ?? '')) ?: vms_mail_lookup_company_name($db, $companyId),
            'branch_name' => trim((string) ($visit['branch_name'] ?? '')) ?: vms_mail_lookup_branch_name($db, $branchId),
            'host_name' => trim((string) ($visit['host_name'] ?? '')) ?: vms_mail_lookup_employee_name($db, $employeeId),
            'visit_date' => trim((string) ($visit['visit_date'] ?? '-')),
            'visit_time' => trim((string) ($visit['visit_time'] ?? '-')),
            'visit_id' => trim((string) ($visit['visit_id'] ?? '')),
            'qr_value' => trim((string) ($visit['qr_value'] ?? '')) ?: trim((string) ($visit['visit_id'] ?? '')),
        ];

        $subject = vms_visit_invitation_subject($normalizedVisit);
        $htmlBody = vms_visit_invitation_html($normalizedVisit);
        $plainBody = vms_visit_invitation_plain($normalizedVisit);

        try {
            $badgeAttachment = vms_badge_build_visit_attachment($db, array_merge($visit, $normalizedVisit));
            vms_mail_send_html($visitorEmail, $subject, $htmlBody, $plainBody, [$badgeAttachment]);
            return [
                'sent' => true,
                'message' => 'Invitation email sent successfully.',
                'subject' => $subject,
                'attachment' => (string) ($badgeAttachment['name'] ?? ''),
            ];
        } catch (Throwable $exception) {
            return [
                'sent' => false,
                'message' => $exception->getMessage(),
            ];
        }
    }
}

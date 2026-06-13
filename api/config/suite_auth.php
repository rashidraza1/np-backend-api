<?php
declare(strict_types=1);

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/constants.php';

const SUITE_ACCESS_TOKEN_TTL = 900; // 15 minutes
const SUITE_REFRESH_TOKEN_TTL = 604800; // 7 days
const SUITE_JWT_ISSUER = 'RSI_BUSINESS_SUITE';
const SUITE_JWT_AUDIENCE = 'RSI_BUSINESS_SUITE_FRONTEND';

function suite_auth_secret(): string
{
    $secret = getenv('RSI_SUITE_JWT_SECRET');
    if (is_string($secret) && trim($secret) !== '') {
        return trim($secret);
    }
    if (defined('JWT_SECRET') && is_string(JWT_SECRET) && trim(JWT_SECRET) !== '') {
        return trim(JWT_SECRET);
    }
    return 'CHANGE_THIS_RSI_BUSINESS_SUITE_SECRET_IN_PRODUCTION';
}

function suite_auth_now(): string
{
    return date('Y-m-d H:i:s');
}

function suite_auth_ip_address(): string
{
    $keys = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_REAL_IP',
        'REMOTE_ADDR',
    ];
    foreach ($keys as $key) {
        $value = trim((string)($_SERVER[$key] ?? ''));
        if ($value === '') {
            continue;
        }
        if ($key === 'HTTP_X_FORWARDED_FOR') {
            $parts = explode(',', $value);
            return trim($parts[0]);
        }
        return $value;
    }
    return '';
}

function suite_auth_user_agent(): string
{
    return trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function suite_auth_session_id(): string
{
    return bin2hex(random_bytes(16));
}

function suite_auth_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function suite_auth_base64url_decode(string $data): string
{
    $remainder = strlen($data) % 4;
    if ($remainder > 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return (string) base64_decode(strtr($data, '-_', '+/'));
}

function suite_auth_sign(array $payload): string
{
    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $encodedHeader = suite_auth_base64url_encode((string) json_encode($header, JSON_UNESCAPED_SLASHES));
    $encodedPayload = suite_auth_base64url_encode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
    $signature = hash_hmac('sha256', $encodedHeader . '.' . $encodedPayload, suite_auth_secret(), true);
    return $encodedHeader . '.' . $encodedPayload . '.' . suite_auth_base64url_encode($signature);
}

function suite_auth_generate_access_token(array $claims): string
{
    $now = time();
    $payload = [
        'iss' => SUITE_JWT_ISSUER,
        'aud' => SUITE_JWT_AUDIENCE,
        'iat' => $now,
        'nbf' => $now,
        'exp' => $now + SUITE_ACCESS_TOKEN_TTL,
        'jti' => bin2hex(random_bytes(16)),
        'typ' => 'access',
    ] + $claims;

    return suite_auth_sign($payload);
}

function suite_auth_generate_refresh_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
}

function suite_auth_hash_refresh_token(string $refreshToken): string
{
    return hash('sha256', $refreshToken);
}

function suite_auth_validate_access_token(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }

    [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
    $expectedSignature = suite_auth_base64url_encode(
        hash_hmac('sha256', $encodedHeader . '.' . $encodedPayload, suite_auth_secret(), true)
    );

    if (!hash_equals($expectedSignature, $encodedSignature)) {
        return null;
    }

    $payload = json_decode(suite_auth_base64url_decode($encodedPayload), true);
    if (!is_array($payload)) {
        return null;
    }

    $now = time();
    if (($payload['typ'] ?? '') !== 'access') {
        return null;
    }
    if (($payload['iss'] ?? '') !== SUITE_JWT_ISSUER) {
        return null;
    }
    if (($payload['aud'] ?? '') !== SUITE_JWT_AUDIENCE) {
        return null;
    }
    if (isset($payload['nbf']) && (int)$payload['nbf'] > $now) {
        return null;
    }
    if (isset($payload['exp']) && (int)$payload['exp'] < $now) {
        return null;
    }

    return $payload;
}

function suite_auth_read_bearer_token(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }

    if (preg_match('/Bearer\s+(\S+)/i', (string)$header, $matches)) {
        return trim($matches[1]);
    }

    return '';
}

function suite_auth_call_procedure(string $procedureName, array $params = []): array
{
    $pdo = pdo();
    $placeholders = [];
    foreach ($params as $_) {
        $placeholders[] = '?';
    }
    $sql = 'CALL ' . $procedureName . '(' . implode(',', $placeholders) . ')';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_values($params));
    $rows = $stmt->fetchAll();
    while ($stmt->nextRowset()) {
        // exhaust additional rowsets if any
    }
    $stmt->closeCursor();
    return $rows;
}

function suite_auth_execute_procedure(string $procedureName, array $params = []): void
{
    $pdo = pdo();
    $placeholders = [];
    foreach ($params as $_) {
        $placeholders[] = '?';
    }
    $sql = 'CALL ' . $procedureName . '(' . implode(',', $placeholders) . ')';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_values($params));
    while ($stmt->nextRowset()) {
        // exhaust additional rowsets if any
    }
    $stmt->closeCursor();
}

function suite_auth_map_login_user(array $row): array
{
    $platformRoles = suite_auth_call_procedure('sp_suite_get_user_platform_roles', [(int)$row['UserTableID']]);
    $customerRoles = suite_auth_call_procedure('sp_suite_get_user_customer_roles', [(int)$row['UserTableID']]);

    return [
        'userTableID' => (int)$row['UserTableID'],
        'name' => (string)$row['Name'],
        'emailAddress' => (string)$row['EmailAddress'],
        'profileImage' => (string)($row['ProfileImage'] ?? ''),
        'customerTableID' => isset($row['CustomerTableID']) ? (int)$row['CustomerTableID'] : null,
        'customerName' => $row['CustomerName'] ?? null,
        'customerCode' => $row['CustomerCode'] ?? null,
        'isCustomerAdmin' => isset($row['IsCustomerAdmin']) ? (int)$row['IsCustomerAdmin'] === 1 : false,
        'hasPlatformAccess' => count($platformRoles) > 0,
        'platformRoles' => array_values(array_map(static function (array $role): array {
            return [
                'roleTableID' => (int)$role['RoleTableID'],
                'roleName' => (string)$role['RoleName'],
                'roleCode' => (string)$role['RoleCode'],
            ];
        }, $platformRoles)),
        'customerRoles' => array_values(array_map(static function (array $role): array {
            return [
                'roleTableID' => (int)$role['RoleTableID'],
                'roleName' => (string)$role['RoleName'],
                'roleCode' => (string)$role['RoleCode'],
                'productTableID' => isset($role['ProductTableID']) ? (int)$role['ProductTableID'] : null,
                'productName' => $role['ProductName'] ?? null,
                'productCode' => $role['ProductCode'] ?? null,
            ];
        }, $customerRoles)),
        'userType' => null,
    ];
}


function suite_auth_generate_temporary_password(int $length = 12): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $nums = '23456789';
    $special = '!@#$%^&*';
    $all = $upper . $lower . $nums . $special;
    $password = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $nums[random_int(0, strlen($nums) - 1)],
        $special[random_int(0, strlen($special) - 1)],
    ];
    for ($i = count($password); $i < $length; $i++) {
        $password[] = $all[random_int(0, strlen($all) - 1)];
    }
    shuffle($password);
    return implode('', $password);
}

function suite_auth_is_strong_password(string $password): bool
{
    return (bool) preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z\d]).{8,}$/', $password);
}

function suite_auth_get_setting(string $settingCode, ?string $defaultValue = null): ?string
{
    $rows = suite_auth_call_procedure('sp_suite_get_system_setting', [$settingCode]);
    if (count($rows) === 0) return $defaultValue;
    return isset($rows[0]['SettingValue']) ? (string)$rows[0]['SettingValue'] : $defaultValue;
}

function suite_auth_render_reset_email(array $data): string
{
    $map = [
        '{{Name}}' => htmlspecialchars((string)($data['Name'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '{{EmailAddress}}' => htmlspecialchars((string)($data['EmailAddress'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '{{TemporaryPassword}}' => htmlspecialchars((string)($data['TemporaryPassword'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '{{LoginUrl}}' => htmlspecialchars((string)($data['LoginUrl'] ?? ''), ENT_QUOTES, 'UTF-8'),
    ];
    $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8" /><meta name="viewport" content="width=device-width, initial-scale=1.0" /><title>RSI Reset Password Email Template</title></head><body style="margin:0;padding:0;background:#eef2f7;font-family:Arial,Helvetica,sans-serif;color:#0b1220;"><div style="width:100%;padding:32px 16px;box-sizing:border-box;"><div style="max-width:680px;margin:0 auto;background:#fff;border-radius:18px;overflow:hidden;box-shadow:0 18px 40px rgba(11,18,32,.12);border:1px solid #dce1ea;"><div style="background:linear-gradient(135deg,#0b1220 0%,#16213b 50%,#2447ff 100%);padding:28px 32px;color:#fff;"><div style="display:inline-block;padding:6px 12px;border-radius:999px;background:rgba(255,255,255,.12);font-size:11px;letter-spacing:.18em;text-transform:uppercase;font-weight:700;margin-bottom:14px;">RSI Business Suite</div><h1 style="margin:0;font-size:28px;line-height:1.2;font-weight:700;">Password Reset Completed</h1><p style="margin:10px 0 0;font-size:14px;line-height:1.7;color:rgba(255,255,255,.86);">A password reset request was completed successfully for your RSI Business Suite account.</p></div><div style="padding:32px;"><div style="background:#f8fafc;border:1px solid #dce1ea;border-radius:14px;padding:14px 16px;margin-bottom:24px;font-size:13px;color:#5a6478;"><b style="color:#0b1220;">Subject:</b> Congratulations, your password has been reset for RSI Business Suite access</div><p style="margin:0 0 18px;font-size:15px;line-height:1.8;color:#1e293b;">Dear <b>{{Name}}</b>,</p><p style="margin:0 0 18px;font-size:15px;line-height:1.8;color:#1e293b;">Your password has been reset successfully. Please use the temporary password below to sign in to your account.</p><div style="background:#f8fafc;border:1px solid #dce1ea;border-radius:16px;padding:22px;margin:22px 0;"><div style="font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#5a6478;margin-bottom:8px;text-align:center;">Temporary Password</div><div style="font-size:26px;font-weight:700;color:#2447ff;letter-spacing:.06em;margin:0 0 10px;word-break:break-word;text-align:center;">{{TemporaryPassword}}</div><p style="margin:0;font-size:13px;line-height:1.7;color:#5a6478;text-align:center;">This temporary password is system-generated and should be used for your next login.</p></div><div style="text-align:center;"><a href="{{LoginUrl}}" style="display:inline-block;margin-top:8px;background:#2447ff;color:#fff !important;text-decoration:none;padding:14px 24px;border-radius:12px;font-weight:700;font-size:14px;">Login to RSI Business Suite</a></div><ol style="margin:24px 0 0;padding:0 0 0 18px;color:#334155;"><li style="margin-bottom:10px;line-height:1.7;font-size:14px;">Open RSI Business Suite using the button above.</li><li style="margin-bottom:10px;line-height:1.7;font-size:14px;">Sign in with your registered email address: <b>{{EmailAddress}}</b>.</li><li style="margin-bottom:10px;line-height:1.7;font-size:14px;">Use the temporary password shown in this email.</li><li style="margin-bottom:10px;line-height:1.7;font-size:14px;">After login, you will be asked to change your password.</li></ol><div style="margin-top:24px;background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:14px;padding:16px 18px;font-size:13px;line-height:1.7;">If you did not request this password reset, please contact your system administrator or RSI support immediately.</div></div><div style="padding:22px 32px 30px;border-top:1px solid #e5e7eb;font-size:12px;line-height:1.8;color:#64748b;background:#fff;"><b style="color:#0b1220;">RSI Business Suite</b><br />Secure Access Notification<br /><br />This is an automated email. Please do not reply directly to this message.</div></div></div></body></html>
HTML;
    return strtr($template, $map);
}

function suite_auth_send_email(string $toEmail, string $toName, string $subject, string $htmlBody): void
{
    $rows = suite_auth_call_procedure('sp_suite_get_active_smtp_setting', []);
    if (count($rows) === 0) {
        throw new RuntimeException('SMTP settings are not configured.');
    }
    $smtp = $rows[0];
    $autoloadPaths = [
        __DIR__ . '/../../vendor/autoload.php',
        __DIR__ . '/../../common/vendor/autoload.php',
        dirname(__DIR__, 3) . '/vendor/autoload.php',
        dirname(__DIR__, 3) . '/common/vendor/autoload.php',
    ];
    $loaded = false;
    foreach ($autoloadPaths as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            $loaded = true;
            break;
        }
    }
    if (!$loaded && !class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        throw new RuntimeException('PHPMailer autoload could not be found.');
    }
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = (string)$smtp['SmtpHost'];
    $mail->Port = (int)$smtp['SmtpPort'];
    $mail->SMTPAuth = true;
    $mail->Username = (string)$smtp['SmtpUsername'];
    $mail->Password = (string)$smtp['SmtpPassword'];
    $encryption = (string)($smtp['SmtpEncryption'] ?? 'tls');
    if ($encryption !== '') {
        $mail->SMTPSecure = $encryption;
    }
    $mail->CharSet = 'UTF-8';
    $mail->setFrom((string)$smtp['FromEmailAddress'], (string)$smtp['FromDisplayName']);
    $mail->addAddress($toEmail, $toName);
    if (!empty($smtp['ReplyToEmailAddress'])) {
        $mail->addReplyTo((string)$smtp['ReplyToEmailAddress'], (string)($smtp['ReplyToDisplayName'] ?? ''));
    }
    $mail->isHTML(true);
    $mail->Subject = $subject;
    $mail->Body = $htmlBody;
    $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ["
", "
", "
", "
", "
"], $htmlBody));
    $mail->send();
}

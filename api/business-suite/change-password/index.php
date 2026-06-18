<?php
declare(strict_types=1);

ini_set('display_errors', '0');

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'CHANGE_PASSWORD';
const MIN_PASSWORD_LENGTH = 10;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$rawInput = file_get_contents('php://input');
$requestJson = json_decode($rawInput ?: '{}', true);
if (!is_array($requestJson)) {
    $requestJson = [];
}

$action = $_GET['action'] ?? $_POST['action'] ?? ($requestJson['action'] ?? null);
if ($action === null) {
    bad_request('Action is required.');
}

$db = db_connection();
$tokenPayload = decode_jwt_or_fail(get_bearer_token());
$userId = (int) ($tokenPayload['user_id'] ?? $tokenPayload['UserTableID'] ?? $tokenPayload['TableID'] ?? 0);
if ($userId <= 0) {
    unauthorized('Invalid login token.');
}

$permissions = get_menu_permissions($db, $userId, MENU_CODE);
enforce_view_permission($permissions);

try {
    switch ($action) {
        case 'bootstrap':
            handle_bootstrap($db, $permissions, $userId);
            break;

        case 'change-password':
        case 'change':
            enforce_permission($permissions, 'canEdit', 'You do not have permission to change password.');
            handle_change_password($db, $userId);
            break;

        default:
            bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    server_error($exception->getMessage() ?: 'Unable to process password change request.');
}

function get_json_body(): array
{
    global $requestJson;
    return is_array($requestJson) ? $requestJson : [];
}

function get_request_value(string $key, mixed $default = null): mixed
{
    $json = get_json_body();
    $aliases = [
        'current_password' => 'currentPassword',
        'new_password' => 'newPassword',
        'confirm_password' => 'confirmPassword',
        'sign_out_other_sessions' => 'signOutOtherSessions',
        'email_notification' => 'emailNotification',
    ];
    $altKey = $aliases[$key] ?? null;

    foreach ([$key, $altKey] as $candidate) {
        if (!$candidate) {
            continue;
        }
        if (array_key_exists($candidate, $_POST)) {
            return $_POST[$candidate];
        }
        if (array_key_exists($candidate, $_GET)) {
            return $_GET[$candidate];
        }
        if (array_key_exists($candidate, $json)) {
            return $json[$candidate];
        }
    }

    return $default;
}

function get_request_bool(string $key, bool $default = false): bool
{
    $value = get_request_value($key, $default ? 1 : 0);
    if (is_bool($value)) {
        return $value;
    }
    if (is_numeric($value)) {
        return ((int) $value) === 1;
    }
    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
}

function get_menu_permissions(mysqli $db, int $userId, string $menuCode): array
{
    $rows = call_sp_single($db, 'CALL sp_bs_get_user_menu_permissions(?, ?)', 'is', [$userId, $menuCode]);
    if (!$rows) {
        forbidden('Menu permission row not found.');
    }

    $row = $rows[0];
    return [
        'canView' => ((int) ($row['can_view'] ?? 0)) === 1,
        'canAdd' => ((int) ($row['can_add'] ?? 0)) === 1,
        'canEdit' => ((int) ($row['can_edit'] ?? 0)) === 1,
        'canDelete' => ((int) ($row['can_delete'] ?? 0)) === 1,
        'canClone' => ((int) ($row['can_clone'] ?? 0)) === 1,
        'canChangeStatus' => ((int) ($row['can_change_status'] ?? 0)) === 1,
        'canApprove' => ((int) ($row['can_approve'] ?? 0)) === 1,
        'canExport' => ((int) ($row['can_export'] ?? 0)) === 1,
        'canPrint' => ((int) ($row['can_print'] ?? 0)) === 1,
    ];
}

function enforce_view_permission(array $permissions): void
{
    if (!$permissions['canView']) {
        forbidden('You do not have view permission.');
    }
}

function enforce_permission(array $permissions, string $key, string $message): void
{
    if (!($permissions[$key] ?? false)) {
        forbidden($message);
    }
}

function validate_password_policy(string $currentPassword, string $newPassword, string $confirmPassword): void
{
    if ($currentPassword === '') {
        bad_request('Current password is required.');
    }
    if ($newPassword === '') {
        bad_request('New password is required.');
    }
    if ($confirmPassword === '') {
        bad_request('Confirm password is required.');
    }
    if ($newPassword !== $confirmPassword) {
        bad_request('Confirm password does not match.');
    }
    if ($newPassword === $currentPassword) {
        bad_request('New password must be different from current password.');
    }
    if (strlen($newPassword) < MIN_PASSWORD_LENGTH) {
        bad_request('Password must be at least 10 characters.');
    }
    if (!preg_match('/[A-Z]/', $newPassword)) {
        bad_request('Password must contain at least one uppercase letter.');
    }
    if (!preg_match('/[a-z]/', $newPassword)) {
        bad_request('Password must contain at least one lowercase letter.');
    }
    if (!preg_match('/\d/', $newPassword)) {
        bad_request('Password must contain at least one number.');
    }
    if (!preg_match('/[^A-Za-z0-9]/', $newPassword)) {
        bad_request('Password must contain at least one special character.');
    }
}

function create_password_hash(string $password): string
{
    if (defined('PASSWORD_ARGON2ID')) {
        return password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost' => 4,
            'threads' => 1,
        ]);
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function load_common_mail_helper(): bool
{
    if (function_exists('vms_mail_send_html')) {
        return true;
    }

    $candidatePaths = [
        __DIR__ . '/../../common/vms_mail_helper.php',
        __DIR__ . '/../common/vms_mail_helper.php',
        __DIR__ . '/../../../common/vms_mail_helper.php',
        __DIR__ . '/../../../../common/vms_mail_helper.php',
        __DIR__ . '/../../common/common/vms_mail_helper.php',
        __DIR__ . '/../common/common/vms_mail_helper.php',
        __DIR__ . '/../../../common/common/vms_mail_helper.php',
        __DIR__ . '/../../../../common/common/vms_mail_helper.php',
    ];

    foreach ($candidatePaths as $candidatePath) {
        $realPath = realpath($candidatePath);
        if ($realPath && is_file($realPath)) {
            require_once $realPath;
            return function_exists('vms_mail_send_html');
        }
    }

    return false;
}

function html_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function build_password_changed_email_html(array $userRow, string $changedOn, string $ipAddress): string
{
    $name = trim((string) ($userRow['name'] ?? '')) ?: 'User';
    $email = trim((string) ($userRow['email_address'] ?? ''));
    $changedOnText = $changedOn !== '' ? $changedOn : date('Y-m-d H:i:s');
    $ipText = $ipAddress !== '' ? $ipAddress : 'Not available';

    return '<!doctype html>'
        . '<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Password Changed</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f7fb;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">'
        . '<div style="max-width:640px;margin:0 auto;padding:28px 16px;">'
        . '<div style="background:#ffffff;border:1px solid #e5edf6;border-radius:22px;overflow:hidden;box-shadow:0 14px 36px rgba(15,23,42,0.08);">'
        . '<div style="height:4px;background:linear-gradient(90deg,#0a4ba8,#60a5fa);"></div>'
        . '<div style="padding:26px;">'
        . '<div style="display:inline-block;border:1px solid #dbeafe;background:#eff6ff;color:#0a4ba8;border-radius:999px;padding:7px 12px;font-size:11px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;">RSI Business Suite</div>'
        . '<h1 style="margin:18px 0 8px;font-size:24px;line-height:1.25;color:#0f172a;">Password Changed Successfully</h1>'
        . '<p style="margin:0 0 18px;font-size:15px;line-height:1.7;color:#475569;">Dear ' . html_escape($name) . ',</p>'
        . '<p style="margin:0 0 18px;font-size:15px;line-height:1.7;color:#475569;">This is a confirmation that your RSI Business Suite account password was changed successfully.</p>'
        . '<div style="background:#f8fbff;border:1px solid #d9e3f0;border-radius:16px;padding:16px;margin:18px 0;">'
        . '<table role="presentation" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;font-size:14px;color:#334155;">'
        . '<tr><td style="padding:8px 0;font-weight:700;width:160px;color:#64748b;">Account</td><td style="padding:8px 0;">' . html_escape($email) . '</td></tr>'
        . '<tr><td style="padding:8px 0;font-weight:700;color:#64748b;">Changed On</td><td style="padding:8px 0;">' . html_escape($changedOnText) . '</td></tr>'
        . '<tr><td style="padding:8px 0;font-weight:700;color:#64748b;">IP Address</td><td style="padding:8px 0;">' . html_escape($ipText) . '</td></tr>'
        . '</table>'
        . '</div>'
        . '<p style="margin:0 0 12px;font-size:14px;line-height:1.7;color:#475569;">If you made this change, no further action is required.</p>'
        . '<p style="margin:0;font-size:14px;line-height:1.7;color:#be123c;font-weight:700;">If you did not change your password, please contact your system administrator immediately.</p>'
        . '</div>'
        . '</div>'
        . '<div style="padding:16px 8px;text-align:center;font-size:12px;color:#94a3b8;">This is an automated security notification. Please do not reply to this email.</div>'
        . '</div>'
        . '</body></html>';
}

function build_password_changed_email_plain(array $userRow, string $changedOn, string $ipAddress): string
{
    $name = trim((string) ($userRow['name'] ?? '')) ?: 'User';
    $email = trim((string) ($userRow['email_address'] ?? ''));
    $changedOnText = $changedOn !== '' ? $changedOn : date('Y-m-d H:i:s');
    $ipText = $ipAddress !== '' ? $ipAddress : 'Not available';

    return "Dear {$name},\n\n"
        . "This is a confirmation that your RSI Business Suite account password was changed successfully.\n\n"
        . "Account: {$email}\n"
        . "Changed On: {$changedOnText}\n"
        . "IP Address: {$ipText}\n\n"
        . "If you made this change, no further action is required.\n"
        . "If you did not change your password, please contact your system administrator immediately.\n\n"
        . "This is an automated security notification. Please do not reply to this email.";
}

function send_password_changed_email(array $userRow, string $changedOn): array
{
    $email = trim((string) ($userRow['email_address'] ?? ''));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return [
            'sent' => false,
            'message' => 'User email address is missing or invalid.',
        ];
    }

    if (!load_common_mail_helper()) {
        return [
            'sent' => false,
            'message' => 'Common email helper was not found.',
        ];
    }

    $ipAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $subject = 'RSI Business Suite - Password Changed Successfully';
    $htmlBody = build_password_changed_email_html($userRow, $changedOn, $ipAddress);
    $plainBody = build_password_changed_email_plain($userRow, $changedOn, $ipAddress);

    try {
        vms_mail_send_html($email, $subject, $htmlBody, $plainBody);
        return [
            'sent' => true,
            'message' => 'Password change confirmation email sent successfully.',
        ];
    } catch (Throwable $exception) {
        return [
            'sent' => false,
            'message' => $exception->getMessage() ?: 'Unable to send password change confirmation email.',
        ];
    }
}

function handle_bootstrap(mysqli $db, array $permissions, int $userId): never
{
    $rows = call_sp_single($db, 'CALL sp_bs_change_password_user_get(?)', 'i', [$userId]);
    if (!$rows) {
        unauthorized('User account not found.');
    }
    $row = $rows[0];

    ok_response('Change Password bootstrap loaded successfully.', [
        'permissions' => $permissions,
        'currentUser' => [
            'userId' => (int) ($row['user_id'] ?? $userId),
            'name' => (string) ($row['name'] ?? ''),
            'emailAddress' => (string) ($row['email_address'] ?? ''),
            'passwordChangedOn' => $row['password_changed_on'] ?? null,
        ],
        'policy' => [
            'minLength' => MIN_PASSWORD_LENGTH,
            'requireUppercase' => true,
            'requireLowercase' => true,
            'requireNumber' => true,
            'requireSpecial' => true,
        ],
    ]);
}

function handle_change_password(mysqli $db, int $userId): never
{
    $currentPassword = (string) get_request_value('current_password', '');
    $newPassword = (string) get_request_value('new_password', '');
    $confirmPassword = (string) get_request_value('confirm_password', '');
    $signOutOtherSessions = get_request_bool('sign_out_other_sessions', true);
    $emailNotification = get_request_bool('email_notification', true);

    validate_password_policy($currentPassword, $newPassword, $confirmPassword);

    $rows = call_sp_single($db, 'CALL sp_bs_change_password_user_get(?)', 'i', [$userId]);
    if (!$rows) {
        unauthorized('User account not found.');
    }

    $row = $rows[0];
    if (((int) ($row['is_active'] ?? 0)) !== 1) {
        forbidden('User account is inactive.');
    }

    $storedHash = (string) ($row['login_password'] ?? '');
    if ($storedHash === '' || !password_verify($currentPassword, $storedHash)) {
        bad_request('Current password is incorrect.');
    }

    $newHash = create_password_hash($newPassword);
    if ($newHash === '') {
        server_error('Unable to create secure password hash.');
    }

    $resultRows = call_sp_single(
        $db,
        'CALL sp_bs_change_password_update(?, ?, ?, ?)',
        'isii',
        [$userId, $newHash, $signOutOtherSessions ? 1 : 0, $userId]
    );
    $result = $resultRows[0] ?? [];
    $passwordChangedOn = (string) ($result['password_changed_on'] ?? date('Y-m-d H:i:s'));

    $emailStatus = [
        'sent' => false,
        'message' => $emailNotification ? 'Email notification was requested but not processed.' : 'Email notification was not requested.',
    ];

    if ($emailNotification) {
        $emailStatus = send_password_changed_email($row, $passwordChangedOn);
    }

    $responseMessage = 'Password changed successfully.';
    if ($emailNotification) {
        $responseMessage .= $emailStatus['sent']
            ? ' Confirmation email sent successfully.'
            : ' Confirmation email could not be sent.';
    }

    ok_response($responseMessage, [
        'message' => $responseMessage,
        'passwordChangedOn' => $passwordChangedOn,
        'signOutOtherSessions' => $signOutOtherSessions,
        'revokedSessions' => (int) ($result['revoked_sessions'] ?? 0),
        'emailNotificationRequested' => $emailNotification,
        'emailNotificationSent' => (bool) ($emailStatus['sent'] ?? false),
        'emailNotificationMessage' => (string) ($emailStatus['message'] ?? ''),
    ]);
}

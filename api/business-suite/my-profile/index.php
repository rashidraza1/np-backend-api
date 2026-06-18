<?php
declare(strict_types=1);

ini_set('display_errors', '0');

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'MY_PROFILE';
const ENTITY_TYPE_USER = 'SUITE_USER';
const MEDIA_ROLE_PROFILE_IMAGE = 'profile_image';
const MAX_PROFILE_IMAGE_BYTES = 2097152;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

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
    header('Content-Type: application/json; charset=utf-8');
    bad_request('Action is required.');
}

$db = db_connection();

if ($action === 'media') {
    try {
        handle_media($db);
    } catch (Throwable $exception) {
        http_response_code(404);
        exit;
    }
}

header('Content-Type: application/json; charset=utf-8');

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

        case 'update':
        case 'save':
            enforce_permission($permissions, 'canEdit', 'You do not have permission to update My Profile.');
            handle_update($db, $userId);
            break;

        default:
            bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    $message = $exception->getMessage() ?: 'Unable to process My Profile request.';
    if (stripos($message, 'Duplicate entry') !== false || stripos($message, 'Email address already exists') !== false) {
        bad_request('Email address already exists. Please enter a different email address.');
    }
    if (stripos($message, 'Illegal mix of collations') !== false) {
        server_error('Database collation mismatch in My Profile procedure. Please run the latest incremental DB fix.');
    }
    server_error($message);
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
        'email_address' => 'emailAddress',
        'mobile_number' => 'mobileNumber',
        'use_default_profile_image' => 'useDefaultProfileImage',
        'profile_image' => 'profileImage',
        'media_token' => 'mediaToken',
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

function get_request_int(string $key, int $default = 0): int
{
    return (int) get_request_value($key, $default);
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

function get_token_secret(): string
{
    return (string) (getenv('APP_KEY') ?: getenv('JWT_SECRET') ?: 'rsi_business_suite_my_profile_media_secret');
}

function base64url_encode_value(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64url_decode_value(string $value): string
{
    $padding = strlen($value) % 4;
    if ($padding > 0) {
        $value .= str_repeat('=', 4 - $padding);
    }
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    if ($decoded === false) {
        http_response_code(404);
        exit;
    }
    return $decoded;
}

function sign_payload(array $payload): string
{
    $payloadString = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($payloadString === false) {
        server_error('Failed to create media token.');
    }
    $encodedPayload = base64url_encode_value($payloadString);
    $signature = hash_hmac('sha256', $encodedPayload, get_token_secret(), true);
    return $encodedPayload . '.' . base64url_encode_value($signature);
}

function sign_media_token(int $userId, string $mediaRole): string
{
    return sign_payload([
        'media' => true,
        'entity_name' => ENTITY_TYPE_USER,
        'entity_id' => $userId,
        'media_role' => $mediaRole,
        'exp' => time() + 86400,
    ]);
}

function verify_media_token(string $token, int $userId, string $mediaRole): void
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        http_response_code(404);
        exit;
    }

    [$encodedPayload, $encodedSignature] = $parts;
    $expected = base64url_encode_value(hash_hmac('sha256', $encodedPayload, get_token_secret(), true));
    if (!hash_equals($expected, $encodedSignature)) {
        http_response_code(404);
        exit;
    }

    $payload = json_decode(base64url_decode_value($encodedPayload), true);
    if (!is_array($payload)) {
        http_response_code(404);
        exit;
    }

    $valid = !empty($payload['media'])
        && (string) ($payload['entity_name'] ?? '') === ENTITY_TYPE_USER
        && (int) ($payload['entity_id'] ?? 0) === $userId
        && (string) ($payload['media_role'] ?? '') === $mediaRole
        && (int) ($payload['exp'] ?? 0) >= time();

    if (!$valid) {
        http_response_code(404);
        exit;
    }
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

function normalize_upload_name(string $fileName): string
{
    $fileName = trim($fileName);
    $fileName = preg_replace('/[^A-Za-z0-9._ -]/', '', $fileName) ?: 'profile-image';
    return preg_replace('/\s+/', ' ', $fileName) ?: 'profile-image';
}

function process_optional_image_upload(string $fieldName): array
{
    if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName]) || (int) $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['has_upload' => false, 'file_name' => '', 'mime_type' => '', 'file_size' => 0, 'file_blob' => ''];
    }

    $file = $_FILES[$fieldName];
    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        server_error('File upload failed.');
    }
    if ((int) $file['size'] > MAX_PROFILE_IMAGE_BYTES) {
        bad_request('Profile image size must be 2 MB or less.');
    }

    $info = getimagesize((string) $file['tmp_name']);
    if ($info === false) {
        bad_request('Invalid profile image uploaded.');
    }
    $mime = (string) ($info['mime'] ?? '');
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        bad_request('Profile image must be JPG, PNG, WEBP or GIF.');
    }

    $blob = file_get_contents((string) $file['tmp_name']);
    if ($blob === false || $blob === '') {
        bad_request('Uploaded profile image is empty.');
    }

    return [
        'has_upload' => true,
        'file_name' => normalize_upload_name((string) ($file['name'] ?? 'profile-image')),
        'mime_type' => $mime,
        'file_size' => strlen($blob),
        'file_blob' => $blob,
    ];
}

function upsert_entity_media(mysqli $db, int $entityId, string $mediaRole, array $media, int $userId): void
{
    if ($entityId <= 0 || empty($media['has_upload'])) {
        return;
    }

    $stmt = $db->prepare('CALL sp_bs_entity_media_upsert(?, ?, ?, ?, ?, ?, ?, ?)');
    if (!$stmt) {
        server_error('Failed to prepare profile image upload statement.');
    }

    $entityName = ENTITY_TYPE_USER;
    $fileName = (string) ($media['file_name'] ?? 'profile-image');
    $mimeType = (string) ($media['mime_type'] ?? 'application/octet-stream');
    $fileSize = (int) ($media['file_size'] ?? 0);
    $blob = (string) ($media['file_blob'] ?? '');

    // Keep the image in the DB media table. For this module we cap uploads at 2 MB,
    // so binding the blob as a string is reliable and avoids stored-procedure
    // driver issues with send_long_data on some hosting environments.
    $stmt->bind_param('sisssisi', $entityName, $entityId, $mediaRole, $fileName, $mimeType, $fileSize, $blob, $userId);

    if (!$stmt->execute()) {
        $message = $stmt->error ?: 'Failed to save profile image in media table.';
        $stmt->close();
        server_error($message);
    }
    while ($stmt->more_results() && $stmt->next_result()) {}
    $stmt->close();
}

function delete_entity_media(mysqli $db, int $entityId, string $mediaRole): void
{
    call_sp_single($db, 'CALL sp_bs_entity_media_delete(?, ?, ?)', 'sis', [ENTITY_TYPE_USER, $entityId, $mediaRole]);
}

function fetch_entity_media(mysqli $db, int $entityId, string $mediaRole): ?array
{
    $rows = call_sp_single($db, 'CALL sp_bs_entity_media_get(?, ?, ?)', 'sis', [ENTITY_TYPE_USER, $entityId, $mediaRole]);
    return $rows[0] ?? null;
}

function emit_media_blob(?array $media): never
{
    if (!$media || empty($media['file_blob'])) {
        http_response_code(404);
        exit;
    }

    $blob = $media['file_blob'];
    if (is_resource($blob)) {
        $blob = stream_get_contents($blob);
    }
    $blob = (string) $blob;
    $mime = (string) ($media['mime_type'] ?? 'application/octet-stream');
    $fileName = normalize_upload_name((string) ($media['file_name'] ?? 'profile-image'));

    header_remove('Content-Type');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) strlen($blob));
    header('Content-Disposition: inline; filename="' . str_replace('"', '', $fileName) . '"');
    header('Cache-Control: private, max-age=3600');
    echo $blob;
    exit;
}

function current_script_path(): string
{
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if ($scriptName === '') {
        return '/api/business-suite/my-profile/index.php';
    }
    return '/' . ltrim(str_replace('\\', '/', $scriptName), '/');
}

function build_media_endpoint(int $userId, ?string $modifiedOn = null): ?string
{
    if ($userId <= 0) {
        return null;
    }

    $url = current_script_path()
        . '?action=media&user_id=' . rawurlencode((string) $userId)
        . '&kind=' . rawurlencode(MEDIA_ROLE_PROFILE_IMAGE)
        . '&media_token=' . rawurlencode(sign_media_token($userId, MEDIA_ROLE_PROFILE_IMAGE));

    if ($modifiedOn) {
        $timestamp = strtotime((string) $modifiedOn);
        $url .= '&v=' . rawurlencode((string) ($timestamp ?: time()));
    }

    return $url;
}

function profile_payload_from_row(array $row): array
{
    $userId = (int) ($row['user_id'] ?? 0);
    $mediaModifiedOn = $row['profile_media_modified_on'] ?? null;
    $hasMedia = ((int) ($row['has_profile_media'] ?? 0)) === 1;

    return [
        'userId' => $userId,
        'name' => (string) ($row['name'] ?? ''),
        'emailAddress' => (string) ($row['email_address'] ?? ''),
        'mobileNumber' => (string) ($row['mobile_number'] ?? ''),
        'profileImageUrl' => $hasMedia ? build_media_endpoint($userId, $mediaModifiedOn ?: null) : null,
        'customerName' => (string) ($row['customer_name'] ?? ''),
        'isCustomerAdmin' => ((int) ($row['is_customer_admin'] ?? 0)) === 1,
        'isActive' => ((int) ($row['is_active'] ?? 0)) === 1,
        'lastLoginDateTime' => $row['last_login_date_time'] ?? null,
    ];
}

function load_profile(mysqli $db, int $userId): array
{
    $rows = call_sp_single($db, 'CALL sp_bs_my_profile_get(?)', 'i', [$userId]);
    if (!$rows) {
        unauthorized('User account not found.');
    }
    return profile_payload_from_row($rows[0]);
}

function validate_profile_values(string $name, string $email, string $mobile): void
{
    if ($name === '') {
        bad_request('Name is required.');
    }
    if (strlen($name) > 255) {
        bad_request('Name must be 255 characters or less.');
    }
    if ($email === '') {
        bad_request('Email address is required.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        bad_request('Enter a valid email address.');
    }
    if (strlen($email) > 255) {
        bad_request('Email address must be 255 characters or less.');
    }
    if ($mobile === '') {
        bad_request('Mobile number is required.');
    }
    if (!preg_match('/^\d+$/', $mobile)) {
        bad_request('Only numbers are allowed in mobile number.');
    }
    if (strlen($mobile) > 50) {
        bad_request('Mobile number must be 50 digits or less.');
    }
}

function handle_media(mysqli $db): never
{
    $userId = get_request_int('user_id');
    $kind = trim((string) get_request_value('kind', ''));
    $mediaToken = trim((string) get_request_value('media_token', ''));

    if ($userId <= 0 || $kind !== MEDIA_ROLE_PROFILE_IMAGE || $mediaToken === '') {
        http_response_code(404);
        exit;
    }

    verify_media_token($mediaToken, $userId, $kind);
    $media = fetch_entity_media($db, $userId, $kind);
    emit_media_blob($media);
}

function handle_bootstrap(mysqli $db, array $permissions, int $userId): never
{
    ok_response('My Profile bootstrap loaded successfully.', [
        'permissions' => $permissions,
        'profile' => load_profile($db, $userId),
    ]);
}

function handle_update(mysqli $db, int $userId): never
{
    $name = trim((string) get_request_value('name', ''));
    $email = trim((string) get_request_value('email_address', ''));
    $mobile = preg_replace('/\D+/', '', trim((string) get_request_value('mobile_number', ''))) ?? '';
    $useDefaultProfileImage = get_request_bool('use_default_profile_image', false);
    $profileImageUpload = process_optional_image_upload('profile_image');

    validate_profile_values($name, $email, $mobile);

    call_sp_single($db, 'CALL sp_bs_my_profile_update(?, ?, ?, ?, ?)', 'isssi', [$userId, $name, $email, $mobile, $userId]);

    if ($useDefaultProfileImage) {
        delete_entity_media($db, $userId, MEDIA_ROLE_PROFILE_IMAGE);
    }

    if (!empty($profileImageUpload['has_upload'])) {
        upsert_entity_media($db, $userId, MEDIA_ROLE_PROFILE_IMAGE, $profileImageUpload, $userId);
    }

    ok_response('Profile updated successfully.', [
        'message' => 'Profile updated successfully.',
        'profile' => load_profile($db, $userId),
    ]);
}

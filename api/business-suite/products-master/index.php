<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'PRODUCTS_MASTER';
const PRODUCT_IMAGE_WIDTH = 1200;
const PRODUCT_IMAGE_HEIGHT = 400;
const ENTITY_TYPE_PRODUCTS = 'PRODUCT_MASTER';
const MEDIA_FIELD_LOGO = 'logo';
const MEDIA_FIELD_IMAGE = 'image';
const ROUTE_TOKEN_TTL_SECONDS = 900;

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
    bad_request('Action is required.');
}

$db = db_connection();

try {
    if ($action === 'media') {
        handle_media($db);
    }
} catch (Throwable $exception) {
    http_response_code(404);
    exit;
}

$tokenPayload = decode_jwt_or_fail(get_bearer_token());
$userId = (int) $tokenPayload['user_id'];

$permissions = get_menu_permissions($db, $userId, MENU_CODE);
enforce_view_permission($permissions);

try {
    switch ($action) {
        case 'bootstrap':
            handle_bootstrap($db, $permissions);
            break;

        case 'list':
            handle_list($db);
            break;

        case 'get':
            handle_get($db);
            break;

        case 'media':
            handle_media($db);
            break;

        case 'check-code':
            handle_check_code($db);
            break;

        case 'issue-route-token':
            handle_issue_route_token($db, $permissions, $userId);
            break;

        case 'resolve-route-token':
            handle_resolve_route_token($db, $permissions, $userId);
            break;

        case 'create':
            enforce_permission($permissions, 'canAdd', 'You do not have add permission.');
            handle_create($db, $userId);
            break;

        case 'update':
            enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
            handle_update($db, $userId);
            break;

        case 'delete':
            enforce_permission($permissions, 'canDelete', 'You do not have delete permission.');
            handle_delete($db, $userId);
            break;

        case 'clone':
            enforce_permission($permissions, 'canClone', 'You do not have clone permission.');
            handle_clone($db, $userId);
            break;

        case 'toggle':
            enforce_permission($permissions, 'canChangeStatus', 'You do not have change status permission.');
            handle_toggle($db, $userId);
            break;

        case 'reorder':
            enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
            handle_reorder($db, $userId);
            break;

        default:
            bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    if (stripos($message, 'uq_bs_product_master_product_code') !== false || stripos($message, 'Duplicate entry') !== false) {
        bad_request('Product Code already exists. Please enter a different Product Code.');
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
        'product_id' => 'productId',
        'toggle_action' => 'toggleAction',
        'product_code' => 'productCode',
        'page_no' => 'pageNo',
        'page_size' => 'pageSize',
        'sort_key' => 'sortKey',
        'sort_dir' => 'sortDir',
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

function get_route_token_secret(): string
{
    return (string) (getenv('APP_KEY') ?: getenv('JWT_SECRET') ?: 'rsi_business_suite_products_master_route_secret');
}

function base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64url_decode(string $value): string
{
    $padding = strlen($value) % 4;
    if ($padding > 0) {
        $value .= str_repeat('=', 4 - $padding);
    }
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    if ($decoded === false) {
        bad_request('Secure route token is invalid.');
    }
    return $decoded;
}

function sign_route_payload(array $payload): string
{
    $payloadString = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($payloadString === false) {
        server_error('Failed to create secure route token.');
    }
    $encodedPayload = base64url_encode($payloadString);
    $signature = hash_hmac('sha256', $encodedPayload, get_route_token_secret(), true);
    return $encodedPayload . '.' . base64url_encode($signature);
}

function verify_route_token(string $token, string $purpose, int $userId): array
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        bad_request('Secure route token is invalid.');
    }

    [$encodedPayload, $encodedSignature] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', $encodedPayload, get_route_token_secret(), true));
    if (!hash_equals($expected, $encodedSignature)) {
        bad_request('Secure route token is invalid.');
    }

    $payload = json_decode(base64url_decode($encodedPayload), true);
    if (!is_array($payload)) {
        bad_request('Secure route token is invalid.');
    }

    if ((string) ($payload['purpose'] ?? '') !== $purpose) {
        bad_request('Secure route token purpose is invalid.');
    }

    if ((int) ($payload['user_id'] ?? 0) !== $userId) {
        forbidden('Secure route token does not belong to this user.');
    }

    if ((int) ($payload['exp'] ?? 0) < time()) {
        unauthorized('Secure route token has expired.');
    }

    $productId = (int) ($payload['product_id'] ?? 0);
    if ($productId <= 0) {
        bad_request('Secure route token is invalid.');
    }

    return [
        'product_id' => $productId,
        'purpose' => $purpose,
    ];
}


function sign_media_token(int $productId, string $kind): string
{
    return sign_route_payload([
        'media' => true,
        'product_id' => $productId,
        'kind' => $kind,
        'exp' => time() + 86400,
    ]);
}

function verify_media_token(string $token, int $productId, string $kind): void
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        http_response_code(404);
        exit;
    }

    [$encodedPayload, $encodedSignature] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', $encodedPayload, get_route_token_secret(), true));
    if (!hash_equals($expected, $encodedSignature)) {
        http_response_code(404);
        exit;
    }

    $payload = json_decode(base64url_decode($encodedPayload), true);
    if (!is_array($payload)) {
        http_response_code(404);
        exit;
    }

    if (empty($payload['media']) || (int) ($payload['product_id'] ?? 0) !== $productId || (string) ($payload['kind'] ?? '') !== $kind) {
        http_response_code(404);
        exit;
    }

    if ((int) ($payload['exp'] ?? 0) < time()) {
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


function build_media_endpoint(int $productId, string $kind, ?string $modifiedOn = null): ?string
{
    if ($productId <= 0 || !in_array($kind, [MEDIA_FIELD_LOGO, MEDIA_FIELD_IMAGE], true)) {
        return null;
    }
    $url = '/api/business-suite/products-master/index.php?action=media&product_id=' . $productId . '&kind=' . rawurlencode($kind) . '&media_token=' . rawurlencode(sign_media_token($productId, $kind));
    if ($modifiedOn) {
        $url .= '&v=' . rawurlencode((string) strtotime($modifiedOn));
    }
    return $url;
}

function normalize_upload_name(string $fileName): string
{
    $fileName = trim($fileName);
    $fileName = preg_replace('/[^A-Za-z0-9._ -]/', '', $fileName) ?: 'upload';
    return preg_replace('/\s+/', ' ', $fileName) ?: 'upload';
}

function process_optional_image_upload(string $fieldName, ?int $targetWidth = null, ?int $targetHeight = null, bool $forceJpeg = false): array
{
    if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName]) || (int) $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['has_upload' => false, 'file_name' => '', 'mime_type' => '', 'file_size' => 0, 'file_blob' => null];
    }

    $file = $_FILES[$fieldName];
    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        server_error('File upload failed for ' . $fieldName . '.');
    }
    if ((int) $file['size'] > 5 * 1024 * 1024) {
        bad_request('File size exceeds 5 MB for ' . $fieldName . '.');
    }

    $info = getimagesize($file['tmp_name']);
    if ($info === false) {
        bad_request('Invalid image uploaded for ' . $fieldName . '.');
    }

    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
        bad_request('Only PNG, JPG and WEBP images are allowed.');
    }

    $fileBlob = ($targetWidth !== null && $targetHeight !== null)
        ? resize_image_to_blob($file['tmp_name'], $mime, $targetWidth, $targetHeight, $forceJpeg)
        : file_get_contents($file['tmp_name']);

    if ($fileBlob === false || $fileBlob === null) {
        server_error('Failed to read uploaded file.');
    }

    return [
        'has_upload' => true,
        'file_name' => normalize_upload_name((string) $file['name']),
        'mime_type' => ($forceJpeg && $targetWidth !== null && $targetHeight !== null) ? 'image/jpeg' : $mime,
        'file_size' => strlen($fileBlob),
        'file_blob' => $fileBlob,
    ];
}

function resize_image_to_blob(string $sourcePath, string $mime, int $targetWidth, int $targetHeight, bool $forceJpeg = false): string
{
    if (!function_exists('imagecreatetruecolor')) {
        $blob = file_get_contents($sourcePath);
        if ($blob === false) {
            server_error('Failed to read uploaded image.');
        }
        return $blob;
    }

    $sourceImage = match ($mime) {
        'image/png' => imagecreatefrompng($sourcePath),
        'image/jpeg' => imagecreatefromjpeg($sourcePath),
        'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($sourcePath) : false,
        default => false,
    };

    if ($sourceImage === false) {
        server_error('Failed to read uploaded image.');
    }

    $sourceWidth = imagesx($sourceImage);
    $sourceHeight = imagesy($sourceImage);
    $canvas = imagecreatetruecolor($targetWidth, $targetHeight);

    if (!$forceJpeg && ($mime === 'image/png' || $mime === 'image/webp')) {
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
    } else {
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
    }

    $sourceRatio = $sourceWidth / max(1, $sourceHeight);
    $targetRatio = $targetWidth / max(1, $targetHeight);
    if ($sourceRatio > $targetRatio) {
        $scaledHeight = $targetHeight;
        $scaledWidth = (int) round($targetHeight * $sourceRatio);
    } else {
        $scaledWidth = $targetWidth;
        $scaledHeight = (int) round($targetWidth / max(0.0001, $sourceRatio));
    }

    $dstX = (int) round(($targetWidth - $scaledWidth) / 2);
    $dstY = (int) round(($targetHeight - $scaledHeight) / 2);

    imagecopyresampled($canvas, $sourceImage, $dstX, $dstY, 0, 0, $scaledWidth, $scaledHeight, $sourceWidth, $sourceHeight);

    ob_start();
    if ($forceJpeg) {
        imagejpeg($canvas, null, 88);
    } elseif ($mime === 'image/png') {
        imagepng($canvas);
    } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
        imagewebp($canvas, null, 90);
    } else {
        imagejpeg($canvas, null, 90);
    }
    $blob = (string) ob_get_clean();

    imagedestroy($sourceImage);
    imagedestroy($canvas);

    return $blob;
}

function upsert_entity_media(mysqli $db, int $entityId, string $fieldKey, array $media, int $userId): void
{
    if ($entityId <= 0 || empty($media['has_upload'])) {
        return;
    }

    $sql = 'CALL sp_bs_entity_media_upsert(?, ?, ?, ?, ?, ?, ?, ?)';
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        server_error('Failed to prepare media upload statement.');
    }

    $entityType = ENTITY_TYPE_PRODUCTS;
    $fileName = (string) ($media['file_name'] ?? '');
    $mimeType = (string) ($media['mime_type'] ?? 'application/octet-stream');
    $fileSize = (int) ($media['file_size'] ?? 0);
    $blob = (string) ($media['file_blob'] ?? '');

    /*
     * Keep this as a stored-procedure call, but bind the binary value as a normal
     * string. send_long_data() with CALL parameters is inconsistent across some
     * MySQL/PHP builds and was causing media rows not to be stored reliably.
     * The images are resized before this point, so this is safe for our size limits.
     */
    $stmt->bind_param('sisssisi', $entityType, $entityId, $fieldKey, $fileName, $mimeType, $fileSize, $blob, $userId);
    if (!$stmt->execute()) {
        $message = $stmt->error ?: 'Failed to save uploaded media.';
        $stmt->close();
        server_error($message);
    }
    while ($stmt->more_results() && $stmt->next_result()) {}
    $stmt->close();
}

function delete_entity_media(mysqli $db, int $entityId, string $fieldKey): void
{
    call_sp_single($db, 'CALL sp_bs_entity_media_delete(?, ?, ?)', 'sis', [ENTITY_TYPE_PRODUCTS, $entityId, $fieldKey]);
}


function mark_product_media_pointers(mysqli $db, int $productId, array $logoUpload, array $imageUpload, int $userId): void
{
    if ($productId <= 0) {
        return;
    }

    $logoFileName = !empty($logoUpload['has_upload']) ? (string) ($logoUpload['file_name'] ?? '') : '';
    $imageFileName = !empty($imageUpload['has_upload']) ? (string) ($imageUpload['file_name'] ?? '') : '';

    if ($logoFileName === '' && $imageFileName === '') {
        return;
    }

    $sql = "UPDATE bs_product_master
               SET logo_file_name = CASE WHEN ? <> '' THEN ? ELSE logo_file_name END,
                   logo_path = CASE WHEN ? <> '' THEN '__DB_MEDIA__' ELSE logo_path END,
                   image_file_name = CASE WHEN ? <> '' THEN ? ELSE image_file_name END,
                   image_path = CASE WHEN ? <> '' THEN '__DB_MEDIA__' ELSE image_path END,
                   modified_by = ?,
                   modified_on = CURRENT_TIMESTAMP
             WHERE product_id = ?
               AND is_deleted = 0";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        server_error('Failed to prepare product media pointer update.');
    }
    $stmt->bind_param('ssssssii', $logoFileName, $logoFileName, $logoFileName, $imageFileName, $imageFileName, $imageFileName, $userId, $productId);
    if (!$stmt->execute()) {
        $message = $stmt->error ?: 'Failed to update product media pointers.';
        $stmt->close();
        server_error($message);
    }
    $stmt->close();
}

function fetch_entity_media(mysqli $db, int $entityId, string $fieldKey): ?array
{
    $rows = call_sp_single($db, 'CALL sp_bs_entity_media_get(?, ?, ?)', 'sis', [ENTITY_TYPE_PRODUCTS, $entityId, $fieldKey]);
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
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) strlen($blob));
    header('Cache-Control: private, max-age=86400');
    echo $blob;
    exit;
}

function build_media_data_uri(mysqli $db, int $productId, string $kind): ?string
{
    if ($productId <= 0 || !in_array($kind, [MEDIA_FIELD_LOGO, MEDIA_FIELD_IMAGE], true)) {
        return null;
    }

    $media = fetch_entity_media($db, $productId, $kind);
    if (!$media || empty($media['file_blob'])) {
        return null;
    }

    $blob = $media['file_blob'];
    if (is_resource($blob)) {
        $blob = stream_get_contents($blob);
    }

    $blob = (string) $blob;
    if ($blob === '') {
        return null;
    }

    $mime = (string) ($media['mime_type'] ?? 'application/octet-stream');
    return 'data:' . $mime . ';base64,' . base64_encode($blob);
}


function handle_bootstrap(mysqli $db, array $permissions): never
{
    $resultSets = call_sp_multi($db, 'CALL sp_bs_products_bootstrap(?)', 's', [MENU_CODE]);
    $firstSet = $resultSets[0] ?? [];

    $pageSizes = [];
    $defaultPageSize = 10;

    if (isset($firstSet[0]['page_size_options'])) {
        $pageSizesRaw = (string) ($firstSet[0]['page_size_options'] ?? '10,25,50,100,250,500,1000');
        $defaultPageSize = (int) ($firstSet[0]['default_page_size'] ?? 10);
        $pageSizes = array_values(array_filter(array_map('intval', explode(',', $pageSizesRaw)), static fn($value) => $value > 0));
    } else {
        foreach ($firstSet as $row) {
            $value = (int) ($row['page_size_value'] ?? 0);
            if ($value > 0) {
                $pageSizes[] = $value;
                if ((int) ($row['is_default'] ?? 0) === 1) {
                    $defaultPageSize = $value;
                }
            }
        }
    }

    if (!$pageSizes) {
        $pageSizes = [10, 25, 50, 100, 250, 500, 1000];
    }
    $pageSizes = array_values(array_unique($pageSizes));
    sort($pageSizes);

    if (!in_array($defaultPageSize, $pageSizes, true)) {
        $defaultPageSize = $pageSizes[0];
    }

    ok_response('Bootstrap loaded successfully.', [
        'permissions' => $permissions,
        'pageSizeOptions' => $pageSizes,
        'defaultPageSize' => $defaultPageSize,
        'message' => 'Products Master bootstrap loaded.',
    ]);
}

function handle_list(mysqli $db): never
{
    $search = trim((string) ($_GET['search'] ?? ''));
    $status = trim((string) ($_GET['status'] ?? 'all'));
    $pageNo = max(1, (int) ($_GET['page_no'] ?? 1));
    $pageSize = max(1, (int) ($_GET['page_size'] ?? 10));
    $sortKey = trim((string) ($_GET['sort_key'] ?? 'product_name'));
    $sortDir = strtolower(trim((string) ($_GET['sort_dir'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';

    $resultSets = call_sp_multi(
        $db,
        'CALL sp_bs_products_list(?, ?, ?, ?, ?, ?)',
        'ssiiss',
        [$search, $status, $pageNo, $pageSize, $sortKey, $sortDir]
    );

    $rows = array_map(function (array $row) use ($db): array {
        $productId = (int) $row['product_id'];
        return [
            'productId' => $productId,
            'productName' => (string) $row['product_name'],
            'productCode' => (string) $row['product_code'],
            'productDescription' => (string) ($row['product_description'] ?? ''),
            'productRoute' => (string) $row['product_root_route'],
            'landingRoute' => (string) $row['landing_route'],
            'fullRoute' => (string) $row['full_route'],
            'launcherEnabled' => ((int) $row['launcher_enabled']) === 1,
            'isDimmed' => ((int) $row['is_dimmed']) === 1,
            'isActive' => ((int) $row['is_active']) === 1,
            'isPlatformOnly' => ((int) $row['is_platform_only']) === 1,
            'logoPath' => build_media_data_uri($db, $productId, MEDIA_FIELD_LOGO) ?: (!empty($row['logo_path']) ? build_media_endpoint($productId, MEDIA_FIELD_LOGO, $row['modified_on'] ?: null) : null),
            'imagePath' => build_media_data_uri($db, $productId, MEDIA_FIELD_IMAGE) ?: (!empty($row['image_path']) ? build_media_endpoint($productId, MEDIA_FIELD_IMAGE, $row['modified_on'] ?: null) : null),
            'logoFileName' => $row['logo_file_name'] ?: null,
            'imageFileName' => $row['image_file_name'] ?: null,
            'sortOrder' => (int) $row['sort_order'],
            'modifiedOn' => $row['modified_on'] ?: null,
        ];
    }, $resultSets[0] ?? []);

    $totalCount = (int) (($resultSets[1][0]['total_count'] ?? 0));

    ok_response('Listing loaded successfully.', [
        'rows' => $rows,
        'totalCount' => $totalCount,
    ]);
}

function handle_get(mysqli $db): never
{
    $productId = get_request_int('product_id');
    if ($productId <= 0) {
        bad_request('Product ID is required.');
    }

    $rows = call_sp_single($db, 'CALL sp_bs_products_get_by_id(?)', 'i', [$productId]);
    if (!$rows) {
        bad_request('Product not found.');
    }

    $row = $rows[0];
    ok_response('Record loaded successfully.', [
        'productId' => (int) $row['product_id'],
        'productName' => (string) $row['product_name'],
        'productCode' => (string) $row['product_code'],
        'productDescription' => (string) ($row['product_description'] ?? ''),
        'productRoute' => (string) $row['product_root_route'],
        'landingRoute' => (string) $row['landing_route'],
        'fullRoute' => (string) $row['full_route'],
        'launcherEnabled' => ((int) $row['launcher_enabled']) === 1,
        'isDimmed' => ((int) $row['is_dimmed']) === 1,
        'isActive' => ((int) $row['is_active']) === 1,
        'isPlatformOnly' => ((int) $row['is_platform_only']) === 1,
        'logoPath' => build_media_data_uri($db, (int) $row['product_id'], MEDIA_FIELD_LOGO) ?: (!empty($row['logo_path']) ? build_media_endpoint((int) $row['product_id'], MEDIA_FIELD_LOGO, $row['modified_on'] ?: null) : null),
        'imagePath' => build_media_data_uri($db, (int) $row['product_id'], MEDIA_FIELD_IMAGE) ?: (!empty($row['image_path']) ? build_media_endpoint((int) $row['product_id'], MEDIA_FIELD_IMAGE, $row['modified_on'] ?: null) : null),
        'logoFileName' => $row['logo_file_name'] ?: null,
        'imageFileName' => $row['image_file_name'] ?: null,
        'sortOrder' => (int) $row['sort_order'],
        'modifiedOn' => $row['modified_on'] ?: null,
    ]);
}

function validate_common_fields(array $source): array
{
    $productName = trim((string) ($source['product_name'] ?? ''));
    $productCode = strtoupper(trim((string) ($source['product_code'] ?? '')));
    $productDescription = trim((string) ($source['product_description'] ?? ''));
    $productRootRoute = trim((string) ($source['product_root_route'] ?? ''));
    $landingRoute = trim((string) ($source['landing_route'] ?? ''));

    if ($productName === '') {
        bad_request('Product is required.');
    }
    if ($productCode === '') {
        bad_request('Product Code is required.');
    }
    if ($productRootRoute === '') {
        bad_request('Product Route is required.');
    }
    if ($landingRoute === '') {
        bad_request('Landing Route is required.');
    }

    return [
        'product_name' => $productName,
        'product_code' => $productCode,
        'product_description' => $productDescription,
        'product_root_route' => $productRootRoute,
        'landing_route' => $landingRoute,
        'launcher_enabled' => ((int) ($source['launcher_enabled'] ?? 0)) === 1 ? 1 : 0,
        'is_dimmed' => ((int) ($source['is_dimmed'] ?? 0)) === 1 ? 1 : 0,
        'is_active' => ((int) ($source['is_active'] ?? 0)) === 1 ? 1 : 0,
        'is_platform_only' => ((int) ($source['is_platform_only'] ?? 0)) === 1 ? 1 : 0,
        'logo_mode' => trim((string) ($source['logo_mode'] ?? 'default')) === 'custom' ? 'custom' : 'default',
        'image_mode' => trim((string) ($source['image_mode'] ?? 'default')) === 'custom' ? 'custom' : 'default',
    ];
}

function handle_media(mysqli $db): never
{
    $productId = get_request_int('product_id');
    $kind = trim((string) get_request_value('kind', ''));
    $mediaToken = trim((string) get_request_value('media_token', ''));

    if ($productId <= 0 || !in_array($kind, [MEDIA_FIELD_LOGO, MEDIA_FIELD_IMAGE], true) || $mediaToken === '') {
        http_response_code(404);
        exit;
    }

    verify_media_token($mediaToken, $productId, $kind);

    $media = fetch_entity_media($db, $productId, $kind);
    emit_media_blob($media);
}

function handle_check_code(mysqli $db): never
{
    $productCode = strtoupper(trim((string) get_request_value('product_code', '')));
    $productId = get_request_int('product_id');

    if ($productCode === '') {
        ok_response('Product Code check completed.', ['duplicate' => false, 'message' => '']);
    }

    $rows = call_sp_single($db, 'CALL sp_bs_products_check_code(?, ?)', 'si', [$productCode, $productId]);
    $isDuplicate = ((int) ($rows[0]['is_duplicate'] ?? 0)) === 1;

    ok_response('Product Code check completed.', [
        'duplicate' => $isDuplicate,
        'message' => $isDuplicate ? 'Product Code already exists. Please enter a different Product Code.' : '',
    ]);
}

function handle_issue_route_token(mysqli $db, array $permissions, int $userId): never
{
    $payload = get_json_body();
    $productId = get_request_int('product_id');
    $purpose = trim((string) get_request_value('purpose', ''));

    if ($productId <= 0) {
        bad_request('Product ID is required.');
    }
    if (!in_array($purpose, ['edit', 'clone'], true)) {
        bad_request('Route token purpose is invalid.');
    }

    if ($purpose === 'edit') {
        enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
    } else {
        enforce_permission($permissions, 'canClone', 'You do not have clone permission.');
    }

    $rows = call_sp_single($db, 'CALL sp_bs_products_get_by_id(?)', 'i', [$productId]);
    if (!$rows) {
        bad_request('Product not found.');
    }

    $token = sign_route_payload([
        'product_id' => $productId,
        'user_id' => $userId,
        'purpose' => $purpose,
        'exp' => time() + ROUTE_TOKEN_TTL_SECONDS,
    ]);

    ok_response('Secure route token issued successfully.', [
        'token' => $token,
        'productId' => $productId,
        'purpose' => $purpose,
    ]);
}

function handle_resolve_route_token(mysqli $db, array $permissions, int $userId): never
{
    $payload = get_json_body();
    $token = trim((string) get_request_value('token', ''));
    $purpose = trim((string) get_request_value('purpose', ''));

    if ($token === '') {
        bad_request('Secure route token is required.');
    }
    if (!in_array($purpose, ['edit', 'clone'], true)) {
        bad_request('Route token purpose is invalid.');
    }

    if ($purpose === 'edit') {
        enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
    } else {
        enforce_permission($permissions, 'canClone', 'You do not have clone permission.');
    }

    $resolved = verify_route_token($token, $purpose, $userId);
    $rows = call_sp_single($db, 'CALL sp_bs_products_get_by_id(?)', 'i', [(int) $resolved['product_id']]);
    if (!$rows) {
        bad_request('Product not found.');
    }

    ok_response('Secure route token resolved successfully.', [
        'productId' => (int) $resolved['product_id'],
    ]);
}


function handle_create(mysqli $db, int $userId): never
{
    $payload = validate_common_fields($_POST);
    $logoUpload = process_optional_image_upload('product_logo', 300, 300);
    $imageUpload = process_optional_image_upload('product_image', PRODUCT_IMAGE_WIDTH, PRODUCT_IMAGE_HEIGHT, true);

    $logoFileName = ($payload['logo_mode'] === 'custom' && !empty($logoUpload['has_upload'])) ? ($logoUpload['file_name'] ?: '') : '';
    $logoPath = ($payload['logo_mode'] === 'custom' && !empty($logoUpload['has_upload'])) ? '__DB_MEDIA__' : '';
    $imageFileName = ($payload['image_mode'] === 'custom' && !empty($imageUpload['has_upload'])) ? ($imageUpload['file_name'] ?: '') : '';
    $imagePath = ($payload['image_mode'] === 'custom' && !empty($imageUpload['has_upload'])) ? '__DB_MEDIA__' : '';

    $rows = call_sp_single(
        $db,
        'CALL sp_bs_products_create(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'sssssiiiissssi',
        [
            $payload['product_name'],
            $payload['product_code'],
            $payload['product_description'],
            $payload['product_root_route'],
            $payload['landing_route'],
            $payload['launcher_enabled'],
            $payload['is_dimmed'],
            $payload['is_active'],
            $payload['is_platform_only'],
            $logoFileName,
            $logoPath,
            $imageFileName,
            $imagePath,
            $userId,
        ]
    );

    $productId = (int) ($rows[0]['product_id'] ?? 0);

    if ($payload['logo_mode'] === 'custom' && !empty($logoUpload['has_upload'])) {
        upsert_entity_media($db, $productId, MEDIA_FIELD_LOGO, $logoUpload, $userId);
    }
    if ($payload['image_mode'] === 'custom' && !empty($imageUpload['has_upload'])) {
        upsert_entity_media($db, $productId, MEDIA_FIELD_IMAGE, $imageUpload, $userId);
    }
    mark_product_media_pointers($db, $productId, $logoUpload, $imageUpload, $userId);

    ok_response('Product added Successfully', [
        'productId' => $productId,
        'message' => 'Product added Successfully',
    ]);
}


function handle_update(mysqli $db, int $userId): never
{
    $productId = (int) ($_POST['product_id'] ?? 0);
    if ($productId <= 0) {
        bad_request('Product ID is required.');
    }

    $payload = validate_common_fields($_POST);
    $currentRows = call_sp_single($db, 'CALL sp_bs_products_get_by_id(?)', 'i', [$productId]);
    if (!$currentRows) {
        bad_request('Product not found.');
    }
    $current = $currentRows[0];

    $logoUpload = process_optional_image_upload('product_logo', 300, 300);
    $imageUpload = process_optional_image_upload('product_image', PRODUCT_IMAGE_WIDTH, PRODUCT_IMAGE_HEIGHT, true);

    $logoHasExisting = !empty($current['logo_path']);
    $imageHasExisting = !empty($current['image_path']);

    $logoFileName = '';
    $logoPath = '';
    if ($payload['logo_mode'] === 'custom') {
        $logoFileName = !empty($logoUpload['has_upload']) ? (string) $logoUpload['file_name'] : (string) ($current['logo_file_name'] ?? '');
        $logoPath = ($logoFileName !== '' || $logoHasExisting) ? '__DB_MEDIA__' : '';
    } else {
        delete_entity_media($db, $productId, MEDIA_FIELD_LOGO);
    }

    $imageFileName = '';
    $imagePath = '';
    if ($payload['image_mode'] === 'custom') {
        $imageFileName = !empty($imageUpload['has_upload']) ? (string) $imageUpload['file_name'] : (string) ($current['image_file_name'] ?? '');
        $imagePath = ($imageFileName !== '' || $imageHasExisting) ? '__DB_MEDIA__' : '';
    } else {
        delete_entity_media($db, $productId, MEDIA_FIELD_IMAGE);
    }

    call_sp_single(
        $db,
        'CALL sp_bs_products_update(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'isssssiiiissssi',
        [
            $productId,
            $payload['product_name'],
            $payload['product_code'],
            $payload['product_description'],
            $payload['product_root_route'],
            $payload['landing_route'],
            $payload['launcher_enabled'],
            $payload['is_dimmed'],
            $payload['is_active'],
            $payload['is_platform_only'],
            $logoFileName,
            $logoPath,
            $imageFileName,
            $imagePath,
            $userId,
        ]
    );

    if ($payload['logo_mode'] === 'custom' && !empty($logoUpload['has_upload'])) {
        upsert_entity_media($db, $productId, MEDIA_FIELD_LOGO, $logoUpload, $userId);
    }
    if ($payload['image_mode'] === 'custom' && !empty($imageUpload['has_upload'])) {
        upsert_entity_media($db, $productId, MEDIA_FIELD_IMAGE, $imageUpload, $userId);
    }
    mark_product_media_pointers($db, $productId, $logoUpload, $imageUpload, $userId);

    ok_response('Product edited Successfully.', [
        'productId' => $productId,
        'message' => 'Product edited Successfully.',
    ]);
}

function handle_delete(mysqli $db, int $userId): never
{
    $payload = get_json_body();
    $productId = get_request_int('product_id');
    if ($productId <= 0) {
        bad_request('Product ID is required.');
    }

    delete_entity_media($db, $productId, MEDIA_FIELD_LOGO);
    delete_entity_media($db, $productId, MEDIA_FIELD_IMAGE);
    call_sp_single($db, 'CALL sp_bs_products_delete(?, ?)', 'ii', [$productId, $userId]);
    ok_response('Product deleted Successfully', ['message' => 'Product deleted Successfully']);
}

function handle_clone(mysqli $db, int $userId): never
{
    $payload = get_json_body();
    $productId = get_request_int('product_id');
    if ($productId <= 0) {
        bad_request('Product ID is required.');
    }

    $rows = call_sp_single($db, 'CALL sp_bs_products_clone(?, ?)', 'ii', [$productId, $userId]);
    ok_response('Product cloned Successfully', [
        'productId' => (int) ($rows[0]['product_id'] ?? 0),
        'message' => 'Product cloned Successfully',
    ]);
}

function handle_toggle(mysqli $db, int $userId): never
{
    $payload = get_json_body();
    $productId = get_request_int('product_id');
    $toggleAction = trim((string) get_request_value('toggle_action', ''));

    if ($productId <= 0) {
        bad_request('Product ID is required.');
    }

    match ($toggleAction) {
        'status' => call_sp_single($db, 'CALL sp_bs_products_toggle_status(?, ?)', 'ii', [$productId, $userId]),
        'launcher' => call_sp_single($db, 'CALL sp_bs_products_toggle_launcher(?, ?)', 'ii', [$productId, $userId]),
        'dimmed' => call_sp_single($db, 'CALL sp_bs_products_toggle_dimmed(?, ?)', 'ii', [$productId, $userId]),
        default => bad_request('Unsupported toggle action.'),
    };

    ok_response('Product updated successfully.', ['message' => 'Product updated successfully.']);
}

function handle_reorder(mysqli $db, int $userId): never
{
    $payload = get_json_body();
    $items = $payload['items'] ?? null;

    if (!is_array($items) || !$items) {
        bad_request('Reorder payload is required.');
    }

    $normalizedItems = array_map(static function (array $item): array {
        return [
            'product_id' => (int) ($item['product_id'] ?? 0),
            'sort_order' => (int) ($item['sort_order'] ?? 0),
        ];
    }, $items);

    $json = json_encode($normalizedItems, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        bad_request('Invalid reorder payload.');
    }

    call_sp_single($db, 'CALL sp_bs_products_reorder(?, ?)', 'si', [$json, $userId]);
    ok_response('Product sort order updated Successfully', ['message' => 'Product sort order updated Successfully']);
}
?>
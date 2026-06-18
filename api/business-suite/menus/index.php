<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'MENUS';
const ENTITY_TYPE_MENUS = 'MENU_MASTER';
const MEDIA_FIELD_ICON = 'icon';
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
$userId = (int) ($tokenPayload['user_id'] ?? $tokenPayload['UserTableID'] ?? 0);
if ($userId <= 0) {
    unauthorized('Invalid login token.');
}

$permissions = get_menu_permissions($db, $userId, MENU_CODE);
enforce_view_permission($permissions);

try {
    switch ($action) {
        case 'bootstrap': handle_bootstrap($db, $permissions); break;
        case 'list': handle_list($db); break;
        case 'get': handle_get($db); break;
        case 'issue-route-token': handle_issue_route_token($db, $permissions, $userId); break;
        case 'resolve-route-token': handle_resolve_route_token($db, $permissions, $userId); break;
        case 'create': enforce_permission($permissions, 'canAdd', 'You do not have add permission.'); handle_create($db, $userId); break;
        case 'update': enforce_permission($permissions, 'canEdit', 'You do not have edit permission.'); handle_update($db, $userId); break;
        case 'delete': enforce_permission($permissions, 'canDelete', 'You do not have delete permission.'); handle_delete($db, $userId); break;
        case 'toggle': enforce_permission($permissions, 'canChangeStatus', 'You do not have change status permission.'); handle_toggle($db, $userId); break;
        case 'toggle-tab': enforce_permission($permissions, 'canChangeStatus', 'You do not have change status permission.'); handle_toggle_tab($db, $userId); break;
        case 'move-menu': enforce_permission($permissions, 'canEdit', 'You do not have edit permission.'); handle_move_menu($db, $userId); break;
        case 'move-tab': enforce_permission($permissions, 'canEdit', 'You do not have edit permission.'); handle_move_tab($db, $userId); break;
        default: bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    if (stripos($message, 'uq_bs_menu_master_menu_code') !== false || stripos($message, 'Duplicate entry') !== false) {
        bad_request('Menu Code already exists. Please enter a different Menu Code.');
    }
    if (stripos($message, 'uq_bs_menu_tabs_menu_code') !== false) {
        bad_request('Tab Code already exists within this page. Please enter a different Tab Code.');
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
        'menu_id' => 'menuId',
        'tab_id' => 'tabId',
        'toggle_action' => 'toggleAction',
        'media_token' => 'mediaToken',
    ];
    $altKey = $aliases[$key] ?? null;
    foreach ([$key, $altKey] as $candidate) {
        if (!$candidate) continue;
        if (array_key_exists($candidate, $_POST)) return $_POST[$candidate];
        if (array_key_exists($candidate, $_GET)) return $_GET[$candidate];
        if (array_key_exists($candidate, $json)) return $json[$candidate];
    }
    return $default;
}

function get_request_int(string $key, int $default = 0): int
{
    return (int) get_request_value($key, $default);
}

function get_route_token_secret(): string
{
    return (string) (getenv('APP_KEY') ?: getenv('JWT_SECRET') ?: 'rsi_business_suite_menus_route_secret');
}

function base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64url_decode(string $value): string
{
    $padding = strlen($value) % 4;
    if ($padding > 0) $value .= str_repeat('=', 4 - $padding);
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    if ($decoded === false) bad_request('Secure route token is invalid.');
    return $decoded;
}

function sign_route_payload(array $payload): string
{
    $payloadString = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($payloadString === false) server_error('Failed to create secure route token.');
    $encodedPayload = base64url_encode($payloadString);
    $signature = hash_hmac('sha256', $encodedPayload, get_route_token_secret(), true);
    return $encodedPayload . '.' . base64url_encode($signature);
}

function verify_route_token(string $token, string $purpose, int $userId): array
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) bad_request('Secure route token is invalid.');
    [$encodedPayload, $encodedSignature] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', $encodedPayload, get_route_token_secret(), true));
    if (!hash_equals($expected, $encodedSignature)) bad_request('Secure route token is invalid.');
    $payload = json_decode(base64url_decode($encodedPayload), true);
    if (!is_array($payload)) bad_request('Secure route token is invalid.');
    if ((string) ($payload['purpose'] ?? '') !== $purpose) bad_request('Secure route token purpose is invalid.');
    if ((int) ($payload['user_id'] ?? 0) !== $userId) forbidden('Secure route token does not belong to this user.');
    if ((int) ($payload['exp'] ?? 0) < time()) unauthorized('Secure route token has expired.');
    $menuId = (int) ($payload['menu_id'] ?? 0);
    if ($menuId <= 0) bad_request('Secure route token is invalid.');
    return ['menu_id' => $menuId, 'purpose' => $purpose];
}

function sign_media_token(int $menuId): string
{
    return sign_route_payload(['media' => true, 'menu_id' => $menuId, 'kind' => MEDIA_FIELD_ICON, 'exp' => time() + 86400]);
}

function verify_media_token(string $token, int $menuId): void
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) { http_response_code(404); exit; }
    [$encodedPayload, $encodedSignature] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', $encodedPayload, get_route_token_secret(), true));
    if (!hash_equals($expected, $encodedSignature)) { http_response_code(404); exit; }
    $payload = json_decode(base64url_decode($encodedPayload), true);
    if (!is_array($payload) || empty($payload['media']) || (int) ($payload['menu_id'] ?? 0) !== $menuId || (int) ($payload['exp'] ?? 0) < time()) {
        http_response_code(404); exit;
    }
}

function call_sp_no_args(mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    if ($result === false) server_error($db->error ?: 'Database request failed.');
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $result->free();
    while ($db->more_results() && $db->next_result()) {
        $extra = $db->store_result();
        if ($extra instanceof mysqli_result) $extra->free();
    }
    return $rows;
}

function get_menu_permissions(mysqli $db, int $userId, string $menuCode): array
{
    $rows = call_sp_single($db, 'CALL sp_bs_get_user_menu_permissions(?, ?)', 'is', [$userId, $menuCode]);
    if (!$rows) forbidden('Menu permission row not found.');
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

function enforce_view_permission(array $permissions): void { if (!$permissions['canView']) forbidden('You do not have view permission.'); }
function enforce_permission(array $permissions, string $key, string $message): void { if (!($permissions[$key] ?? false)) forbidden($message); }

function normalize_upload_name(string $fileName): string
{
    $fileName = preg_replace('/[^A-Za-z0-9._ -]/', '', trim($fileName)) ?: 'upload';
    return preg_replace('/\s+/', ' ', $fileName) ?: 'upload';
}

function process_optional_image_upload(string $fieldName, int $targetWidth, int $targetHeight): array
{
    if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName]) || (int) $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['has_upload' => false, 'file_name' => '', 'mime_type' => '', 'file_size' => 0, 'file_blob' => null];
    }
    $file = $_FILES[$fieldName];
    if ((int) $file['error'] !== UPLOAD_ERR_OK) server_error('File upload failed for menu icon.');
    if ((int) $file['size'] > 2 * 1024 * 1024) bad_request('Menu icon file size cannot exceed 2 MB.');
    $info = getimagesize($file['tmp_name']);
    if ($info === false) bad_request('Invalid menu icon image.');
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) bad_request('Only PNG, JPG and WEBP images are allowed.');
    $blob = resize_image_to_blob($file['tmp_name'], $mime, $targetWidth, $targetHeight);
    $outputMime = function_exists('imagecreatetruecolor') ? 'image/png' : $mime;
    return ['has_upload' => true, 'file_name' => normalize_upload_name((string) $file['name']), 'mime_type' => $outputMime, 'file_size' => strlen($blob), 'file_blob' => $blob];
}

function resize_image_to_blob(string $sourcePath, string $mime, int $targetWidth, int $targetHeight): string
{
    if (!function_exists('imagecreatetruecolor')) {
        $blob = file_get_contents($sourcePath);
        if ($blob === false) server_error('Failed to read uploaded image.');
        return $blob;
    }
    switch ($mime) {
        case 'image/png': $source = @imagecreatefrompng($sourcePath); break;
        case 'image/jpeg': $source = @imagecreatefromjpeg($sourcePath); break;
        case 'image/webp': $source = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false; break;
        default: $source = false;
    }
    if ($source === false) {
        $blob = file_get_contents($sourcePath);
        if ($blob === false) server_error('Failed to process uploaded image.');
        return $blob;
    }
    $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
    imagefill($canvas, 0, 0, $transparent);
    $srcWidth = imagesx($source);
    $srcHeight = imagesy($source);
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $srcWidth, $srcHeight);
    ob_start();
    imagepng($canvas);
    $blob = (string) ob_get_clean();
    imagedestroy($source);
    imagedestroy($canvas);
    return $blob;
}

function upsert_menu_icon(mysqli $db, int $menuId, array $media, int $userId): void
{
    if ($menuId <= 0 || empty($media['has_upload'])) return;
    $stmt = $db->prepare('CALL sp_bs_entity_media_upsert(?, ?, ?, ?, ?, ?, ?, ?)');
    if (!$stmt) server_error('Failed to prepare media upload statement.');
    $entityType = ENTITY_TYPE_MENUS;
    $role = MEDIA_FIELD_ICON;
    $fileName = (string) ($media['file_name'] ?? '');
    $mimeType = (string) ($media['mime_type'] ?? 'application/octet-stream');
    $fileSize = (int) ($media['file_size'] ?? 0);
    $blob = (string) ($media['file_blob'] ?? '');
    $stmt->bind_param('sisssisi', $entityType, $menuId, $role, $fileName, $mimeType, $fileSize, $blob, $userId);
    if (!$stmt->execute()) {
        $message = $stmt->error ?: 'Failed to save menu icon.';
        $stmt->close();
        server_error($message);
    }
    while ($stmt->more_results() && $stmt->next_result()) {}
    $stmt->close();
}

function delete_menu_icon(mysqli $db, int $menuId): void
{
    call_sp_single($db, 'CALL sp_bs_entity_media_delete(?, ?, ?)', 'sis', [ENTITY_TYPE_MENUS, $menuId, MEDIA_FIELD_ICON]);
}

function fetch_menu_icon(mysqli $db, int $menuId): ?array
{
    $rows = call_sp_single($db, 'CALL sp_bs_entity_media_get(?, ?, ?)', 'sis', [ENTITY_TYPE_MENUS, $menuId, MEDIA_FIELD_ICON]);
    return $rows[0] ?? null;
}

function emit_media_blob(?array $media): never
{
    if (!$media || empty($media['file_blob'])) { http_response_code(404); exit; }
    $blob = $media['file_blob'];
    if (is_resource($blob)) $blob = stream_get_contents($blob);
    $blob = (string) $blob;
    $mime = (string) ($media['mime_type'] ?: 'application/octet-stream');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) strlen($blob));
    header('Cache-Control: private, max-age=300');
    echo $blob;
    exit;
}

function build_media_endpoint(int $menuId, ?string $modifiedOn = null): string
{
    $url = '/api/business-suite/menus/index.php?action=media&menu_id=' . $menuId . '&media_token=' . rawurlencode(sign_media_token($menuId));
    if ($modifiedOn) $url .= '&v=' . rawurlencode((string) strtotime($modifiedOn));
    return $url;
}

function build_menu_icon_data_uri(mysqli $db, int $menuId): ?string
{
    if ($menuId <= 0) return null;
    $media = fetch_menu_icon($db, $menuId);
    if (!$media || empty($media['file_blob'])) return null;
    $blob = $media['file_blob'];
    if (is_resource($blob)) $blob = stream_get_contents($blob);
    $blob = (string) $blob;
    if ($blob === '') return null;
    $mime = (string) ($media['mime_type'] ?: 'application/octet-stream');
    return 'data:' . $mime . ';base64,' . base64_encode($blob);
}

function fetch_tabs_map(mysqli $db, array $menuIds): array
{
    $menuIds = array_values(array_unique(array_map('intval', $menuIds)));
    if (!$menuIds) return [];
    $safeIds = implode(',', array_map('intval', $menuIds));
    $sql = "
        SELECT
            mt.menu_id,
            mt.menu_tab_id,
            mt.tab_name,
            mt.tab_code,
            COALESCE(mt.tab_route, '') AS tab_route,
            mt.show_in_navigation,
            mt.is_active,
            mt.sort_order,
            tp.permission_type,
            tp.sort_order AS permission_sort_order
        FROM bs_menu_tabs mt
        LEFT JOIN bs_menu_tab_permission_type_map tp ON tp.menu_tab_id = mt.menu_tab_id
        WHERE mt.is_deleted = 0
          AND mt.menu_id IN ($safeIds)
        ORDER BY mt.menu_id, mt.sort_order, mt.tab_name, tp.sort_order, tp.permission_type
    ";
    $result = $db->query($sql);
    if ($result === false) server_error($db->error ?: 'Failed to load tabs.');
    $tabsByMenu = [];
    while ($row = $result->fetch_assoc()) {
        $menuId = (int) $row['menu_id'];
        $tabId = (int) $row['menu_tab_id'];
        if (!isset($tabsByMenu[$menuId])) $tabsByMenu[$menuId] = [];
        if (!isset($tabsByMenu[$menuId][$tabId])) {
            $tabsByMenu[$menuId][$tabId] = [
                'id' => $tabId,
                'tabName' => (string) $row['tab_name'],
                'tabCode' => (string) $row['tab_code'],
                'tabRoute' => (string) $row['tab_route'],
                'showInNavigation' => ((int) $row['show_in_navigation']) === 1,
                'status' => ((int) $row['is_active']) === 1,
                'sequenceNo' => (int) $row['sort_order'],
                'permissionTypes' => [],
            ];
        }
        $permission = trim((string) ($row['permission_type'] ?? ''));
        if ($permission !== '') $tabsByMenu[$menuId][$tabId]['permissionTypes'][] = $permission;
    }
    $result->free();
    $final = [];
    foreach ($tabsByMenu as $menuId => $tabs) {
        $final[$menuId] = array_values($tabs);
    }
    return $final;
}

function map_menu_row(array $row, ?mysqli $db = null, array $tabsMap = []): array
{
    $productIds = array_values(array_filter(array_map('trim', explode(',', (string) ($row['product_ids'] ?? '')))));
    $productNames = array_values(array_filter(array_map('trim', explode('||', (string) ($row['product_names'] ?? '')))));
    $permissions = array_values(array_filter(array_map('trim', explode(',', (string) ($row['permission_types'] ?? '')))));
    $menuId = (int) ($row['menu_id'] ?? 0);
    $hasIcon = !empty($row['icon_path']);
    $iconUrl = '';
    if ($hasIcon) {
        $iconUrl = $db ? (build_menu_icon_data_uri($db, $menuId) ?: '') : '';
        if ($iconUrl === '') $iconUrl = build_media_endpoint($menuId, (string) ($row['modified_on'] ?? ''));
    }
    return [
        'id' => $menuId,
        'menuLevel' => empty($row['parent_menu_code']) ? 'Master' : 'Child',
        'menuName' => (string) ($row['menu_name'] ?? ''),
        'menuCode' => (string) ($row['menu_code'] ?? ''),
        'parentMenuId' => (string) ((int) ($row['parent_menu_id'] ?? 0) ?: ''),
        'parentMenuCode' => (string) ($row['parent_menu_code'] ?? ''),
        'parentMenuName' => (string) ($row['parent_menu_name'] ?? ''),
        'menuRoute' => ltrim((string) ($row['menu_route'] ?? ''), '/'),
        'showInNavigation' => ((int) ($row['show_in_navigation'] ?? 0)) === 1,
        'status' => ((int) ($row['is_active'] ?? 0)) === 1,
        'productIds' => $productIds,
        'productNames' => $productNames,
        'permissionTypes' => $permissions,
        'tabs' => $tabsMap[$menuId] ?? [],
        'iconMode' => $hasIcon ? 'custom' : 'default',
        'iconFileName' => (string) ($row['icon_file_name'] ?? ''),
        'iconPath' => (string) ($row['icon_path'] ?? ''),
        'iconUrl' => $iconUrl,
        'sortOrder' => (int) ($row['sort_order'] ?? 0),
        'modifiedOn' => (string) ($row['modified_on'] ?? ''),
    ];
}

function parse_json_array_field(string $fieldName): array
{
    $value = (string) ($_POST[$fieldName] ?? '[]');
    $decoded = json_decode($value, true);
    if (!is_array($decoded)) return [];
    return array_values(array_unique(array_filter(array_map('trim', array_map('strval', $decoded)))));
}

function parse_tabs_field(): array
{
    $value = (string) ($_POST['tabs_json'] ?? '[]');
    $decoded = json_decode($value, true);
    if (!is_array($decoded)) return [];
    $tabs = [];
    foreach ($decoded as $index => $tab) {
        if (!is_array($tab)) continue;
        $tabName = trim((string) ($tab['tabName'] ?? ''));
        $tabCode = strtoupper(trim((string) ($tab['tabCode'] ?? '')));
        if ($tabName === '' || $tabCode === '') continue;
        if (!preg_match('/^[A-Z0-9_]+$/', $tabCode)) bad_request('Tab Code can contain only letters, numbers and underscore.');
        $permissionTypes = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $tab['permissionTypes'] ?? [])))));
        $tabs[] = [
            'id' => (int) ($tab['id'] ?? 0),
            'tabName' => $tabName,
            'tabCode' => $tabCode,
            'tabRoute' => trim((string) ($tab['tabRoute'] ?? '')),
            'showInNavigation' => !empty($tab['showInNavigation']) ? 1 : 0,
            'status' => !empty($tab['status']) ? 1 : 0,
            'sequenceNo' => (int) ($tab['sequenceNo'] ?? ($index + 1)),
            'permissionTypes' => $permissionTypes,
        ];
    }
    return $tabs;
}

function validate_payload(): array
{
    $level = trim((string) ($_POST['menu_level'] ?? 'Master'));
    if (!in_array($level, ['Master', 'Child'], true)) bad_request('Menu Level is invalid.');
    $name = trim((string) ($_POST['menu_name'] ?? ''));
    $code = strtoupper(trim((string) ($_POST['menu_code'] ?? '')));
    $route = trim((string) ($_POST['menu_route'] ?? ''));
    if ($name === '') bad_request('Menu Title is required.');
    if ($code === '') bad_request('Menu Code is required.');
    if (!preg_match('/^[A-Z0-9_]+$/', $code)) bad_request('Menu Code can contain only letters, numbers and underscore.');
    if ($route === '') bad_request('Menu Route is required.');
    $parentId = (int) ($_POST['parent_menu_id'] ?? 0);
    $parentCode = trim((string) ($_POST['parent_menu_code'] ?? ''));
    if ($level === 'Child' && $parentId <= 0) bad_request('Parent Menu is required.');
    $tabs = $level === 'Child' ? parse_tabs_field() : [];
    return [
        'menu_level' => $level,
        'menu_name' => $name,
        'menu_code' => $code,
        'parent_menu_id' => $level === 'Master' ? 0 : $parentId,
        'parent_menu_code' => $level === 'Master' ? '' : $parentCode,
        'menu_route' => ltrim($route, '/'),
        'show_in_navigation' => (int) ($_POST['show_in_navigation'] ?? 0) === 1 ? 1 : 0,
        'is_active' => (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0,
        'product_ids' => parse_json_array_field('product_ids'),
        'permission_types' => parse_json_array_field('permission_types'),
        'icon_mode' => trim((string) ($_POST['icon_mode'] ?? 'default')) === 'custom' ? 'custom' : 'default',
        'tabs' => $tabs,
    ];
}

function sort_mapped_rows(array &$rows): void
{
    usort($rows, static function (array $a, array $b): int {
        $aParent = (string) ($a['parentMenuCode'] ?? '');
        $bParent = (string) ($b['parentMenuCode'] ?? '');
        if ($aParent === $bParent) {
            $cmp = ((int) ($a['sortOrder'] ?? 0)) <=> ((int) ($b['sortOrder'] ?? 0));
            return $cmp !== 0 ? $cmp : strcmp((string) ($a['menuName'] ?? ''), (string) ($b['menuName'] ?? ''));
        }
        if ($aParent === '') return -1;
        if ($bParent === '') return 1;
        $cmp = strcmp($aParent, $bParent);
        if ($cmp !== 0) return $cmp;
        return ((int) ($a['sortOrder'] ?? 0)) <=> ((int) ($b['sortOrder'] ?? 0));
    });
}

function handle_bootstrap(mysqli $db, array $permissions): never
{
    $pageRows = call_sp_single($db, 'CALL sp_bs_menus_bootstrap(?)', 's', [MENU_CODE]);
    $products = call_sp_no_args($db, 'CALL sp_bs_menus_products_catalog()');
    $pageRow = $pageRows[0] ?? ['page_size_options' => '10,25,50,100,250,500,1000', 'default_page_size' => 10];
    $pageSizes = array_values(array_filter(array_map('intval', explode(',', (string) ($pageRow['page_size_options'] ?? '')))));
    ok_response('Menus setup loaded successfully.', [
        'permissions' => $permissions,
        'pageSizes' => $pageSizes ?: [10,25,50,100,250,500,1000],
        'defaultPageSize' => (int) ($pageRow['default_page_size'] ?? 10),
        'products' => array_map(fn($row) => ['id' => (string) $row['product_root_route'], 'name' => (string) $row['product_name'], 'rootRoute' => (string) $row['product_root_route']], $products),
        'permissionCatalog' => [
            ['id' => 'view', 'label' => 'View'], ['id' => 'add', 'label' => 'Add'], ['id' => 'edit', 'label' => 'Edit'], ['id' => 'delete', 'label' => 'Delete'],
            ['id' => 'clone', 'label' => 'Duplicate Record'], ['id' => 'change_status', 'label' => 'Change Status'], ['id' => 'approve', 'label' => 'Approve'], ['id' => 'export', 'label' => 'Export'], ['id' => 'print', 'label' => 'Print'],
            ['id' => 'import', 'label' => 'Import'], ['id' => 'check_in', 'label' => 'Check In'], ['id' => 'check_out', 'label' => 'Check Out'],
        ],
    ]);
}

function handle_list(mysqli $db): never
{
    $search = trim((string) get_request_value('search', ''));
    $status = trim((string) get_request_value('status', 'All Status'));
    $productId = trim((string) get_request_value('product_id', ''));
    $rows = call_sp_single($db, 'CALL sp_bs_menus_list(?, ?, ?)', 'sss', ['', $status, $productId]);
    $tabsMap = fetch_tabs_map($db, array_map(static fn($row) => (int) ($row['menu_id'] ?? 0), $rows));
    $mapped = array_map(fn($row) => map_menu_row($row, $db, $tabsMap), $rows);
    if ($search !== '') {
        $keyword = mb_strtolower($search);
        $mapped = array_values(array_filter($mapped, static function (array $row) use ($keyword): bool {
            $haystack = [
                $row['menuName'] ?? '',
                $row['menuCode'] ?? '',
                $row['menuRoute'] ?? '',
                $row['parentMenuName'] ?? '',
            ];
            foreach (($row['tabs'] ?? []) as $tab) {
                $haystack[] = (string) ($tab['tabName'] ?? '');
                $haystack[] = (string) ($tab['tabCode'] ?? '');
                $haystack[] = (string) ($tab['tabRoute'] ?? '');
            }
            foreach ($haystack as $value) {
                if ($value !== '' && mb_stripos((string) $value, $keyword) !== false) return true;
            }
            return false;
        }));
    }
    sort_mapped_rows($mapped);
    ok_response('Menus loaded successfully.', ['rows' => $mapped, 'total' => count($mapped)]);
}

function handle_get(mysqli $db): never
{
    $menuId = get_request_int('menu_id');
    if ($menuId <= 0) bad_request('Menu ID is required.');
    $rows = call_sp_single($db, 'CALL sp_bs_menus_get_by_id(?)', 'i', [$menuId]);
    if (!$rows) bad_request('Menu not found.');
    $tabsMap = fetch_tabs_map($db, [$menuId]);
    ok_response('Menu loaded successfully.', map_menu_row($rows[0], $db, $tabsMap));
}

function handle_media(mysqli $db): never
{
    $menuId = get_request_int('menu_id');
    $token = trim((string) get_request_value('media_token', ''));
    if ($menuId <= 0 || $token === '') { http_response_code(404); exit; }
    verify_media_token($token, $menuId);
    emit_media_blob(fetch_menu_icon($db, $menuId));
}

function handle_issue_route_token(mysqli $db, array $permissions, int $userId): never
{
    $menuId = get_request_int('menu_id');
    $purpose = trim((string) get_request_value('purpose', ''));
    if ($menuId <= 0) bad_request('Menu ID is required.');
    if (!in_array($purpose, ['edit', 'clone'], true)) bad_request('Route token purpose is invalid.');
    if ($purpose === 'edit') enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
    else enforce_permission($permissions, 'canClone', 'You do not have clone permission.');
    $rows = call_sp_single($db, 'CALL sp_bs_menus_get_by_id(?)', 'i', [$menuId]);
    if (!$rows) bad_request('Menu not found.');
    $token = sign_route_payload(['menu_id' => $menuId, 'user_id' => $userId, 'purpose' => $purpose, 'exp' => time() + ROUTE_TOKEN_TTL_SECONDS]);
    ok_response('Secure route token issued successfully.', ['token' => $token, 'menuId' => $menuId, 'purpose' => $purpose]);
}

function handle_resolve_route_token(mysqli $db, array $permissions, int $userId): never
{
    $token = trim((string) get_request_value('token', ''));
    $purpose = trim((string) get_request_value('purpose', ''));
    if ($token === '') bad_request('Secure route token is required.');
    if ($purpose === 'edit') enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
    else enforce_permission($permissions, 'canClone', 'You do not have clone permission.');
    $resolved = verify_route_token($token, $purpose, $userId);
    ok_response('Secure route token resolved successfully.', ['menuId' => (int) $resolved['menu_id']]);
}

function handle_create(mysqli $db, int $userId): never
{
    $payload = validate_payload();
    $iconUpload = process_optional_image_upload('menu_icon', $payload['menu_level'] === 'Master' ? 40 : 24, $payload['menu_level'] === 'Master' ? 40 : 24);
    $hasIconUpload = !empty($iconUpload['has_upload']);
    $iconFileName = $hasIconUpload ? (string) $iconUpload['file_name'] : '';
    $iconPath = $hasIconUpload ? '__DB_MEDIA__' : '';
    $rows = call_sp_single($db, 'CALL sp_bs_menus_create(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ssissiisssssi', [
        $payload['menu_name'], $payload['menu_code'], $payload['parent_menu_id'], $payload['parent_menu_code'], $payload['menu_route'],
        $payload['show_in_navigation'], $payload['is_active'], $iconFileName, $iconPath, json_encode($payload['product_ids']), json_encode($payload['permission_types']), json_encode($payload['tabs']), $userId,
    ]);
    $menuId = (int) ($rows[0]['menu_id'] ?? 0);
    if ($hasIconUpload) upsert_menu_icon($db, $menuId, $iconUpload, $userId);
    ok_response('Navigation added successfully.', ['menuId' => $menuId, 'message' => 'Navigation added successfully.']);
}

function handle_update(mysqli $db, int $userId): never
{
    $menuId = get_request_int('menu_id');
    if ($menuId <= 0) bad_request('Menu ID is required.');
    $payload = validate_payload();
    $currentRows = call_sp_single($db, 'CALL sp_bs_menus_get_by_id(?)', 'i', [$menuId]);
    if (!$currentRows) bad_request('Menu not found.');
    $current = $currentRows[0];
    $iconUpload = process_optional_image_upload('menu_icon', $payload['menu_level'] === 'Master' ? 40 : 24, $payload['menu_level'] === 'Master' ? 40 : 24);
    $hasIconUpload = !empty($iconUpload['has_upload']);
    $iconFileName = '';
    $iconPath = '';
    if ($hasIconUpload) {
        $payload['icon_mode'] = 'custom';
        $iconFileName = (string) $iconUpload['file_name'];
        $iconPath = '__DB_MEDIA__';
    } elseif ($payload['icon_mode'] === 'custom') {
        $iconFileName = (string) ($current['icon_file_name'] ?? '');
        $iconPath = ($iconFileName !== '' || !empty($current['icon_path'])) ? '__DB_MEDIA__' : '';
    } else {
        delete_menu_icon($db, $menuId);
    }
    call_sp_single($db, 'CALL sp_bs_menus_update(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ississiisssssi', [
        $menuId, $payload['menu_name'], $payload['menu_code'], $payload['parent_menu_id'], $payload['parent_menu_code'], $payload['menu_route'],
        $payload['show_in_navigation'], $payload['is_active'], $iconFileName, $iconPath, json_encode($payload['product_ids']), json_encode($payload['permission_types']), json_encode($payload['tabs']), $userId,
    ]);
    if ($hasIconUpload) upsert_menu_icon($db, $menuId, $iconUpload, $userId);
    ok_response('Navigation edited successfully.', ['menuId' => $menuId, 'message' => 'Navigation edited successfully.']);
}

function handle_delete(mysqli $db, int $userId): never
{
    $menuId = get_request_int('menu_id');
    if ($menuId <= 0) bad_request('Menu ID is required.');
    call_sp_single($db, 'CALL sp_bs_menus_delete(?, ?)', 'ii', [$menuId, $userId]);
    ok_response('Navigation deleted successfully.', ['message' => 'Navigation deleted successfully.']);
}

function handle_toggle(mysqli $db, int $userId): never
{
    $menuId = get_request_int('menu_id');
    $toggle = trim((string) get_request_value('toggle_action', ''));
    if ($menuId <= 0) bad_request('Menu ID is required.');
    if (!in_array($toggle, ['status', 'show'], true)) bad_request('Unsupported toggle action.');
    call_sp_single($db, 'CALL sp_bs_menus_toggle(?, ?, ?)', 'isi', [$menuId, $toggle, $userId]);
    ok_response('Menu updated successfully.', ['message' => 'Menu updated successfully.']);
}

function handle_toggle_tab(mysqli $db, int $userId): never
{
    $tabId = get_request_int('tab_id');
    $toggle = trim((string) get_request_value('toggle_action', ''));
    if ($tabId <= 0) bad_request('Tab ID is required.');
    if (!in_array($toggle, ['status', 'show'], true)) bad_request('Unsupported toggle action.');
    call_sp_single($db, 'CALL sp_bs_menus_tab_toggle(?, ?, ?)', 'isi', [$tabId, $toggle, $userId]);
    ok_response('Tab updated successfully.', ['message' => 'Tab updated successfully.']);
}

function handle_move_menu(mysqli $db, int $userId): never
{
    $menuId = get_request_int('menu_id');
    $direction = trim((string) get_request_value('direction', ''));
    if ($menuId <= 0) bad_request('Menu ID is required.');
    if (!in_array($direction, ['up', 'down'], true)) bad_request('Direction is invalid.');
    call_sp_single($db, 'CALL sp_bs_menus_move(?, ?, ?)', 'isi', [$menuId, $direction, $userId]);
    ok_response('Menu order updated successfully.', ['message' => 'Menu order updated successfully.']);
}

function handle_move_tab(mysqli $db, int $userId): never
{
    $tabId = get_request_int('tab_id');
    $direction = trim((string) get_request_value('direction', ''));
    if ($tabId <= 0) bad_request('Tab ID is required.');
    if (!in_array($direction, ['up', 'down'], true)) bad_request('Direction is invalid.');
    call_sp_single($db, 'CALL sp_bs_menus_move_tab(?, ?, ?)', 'isi', [$tabId, $direction, $userId]);
    ok_response('Tab order updated successfully.', ['message' => 'Tab order updated successfully.']);
}

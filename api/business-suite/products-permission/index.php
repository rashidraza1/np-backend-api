<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'PRODUCTS_PERMISSION';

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
$tokenPayload = decode_jwt_or_fail(get_bearer_token());
$userId = (int) ($tokenPayload['user_id'] ?? 0);
if ($userId <= 0) {
    unauthorized('Invalid login session.');
}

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

        case 'save':
            enforce_permission($permissions, 'canEdit', 'You do not have edit permission.');
            handle_save($db, $userId);
            break;

        case 'toggle-product-status':
            enforce_permission($permissions, 'canChangeStatus', 'You do not have change status permission.');
            handle_toggle_product_status($db, $userId);
            break;

        default:
            bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    server_error($exception->getMessage());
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
        'product_root_route' => 'productRootRoute',
        'show_in_navigation' => 'showInNavigation',
        'permission_types' => 'permissionTypes',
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

function parse_permission_csv(?string $value): array
{
    if ($value === null || trim($value) === '') {
        return [];
    }
    $allowed = [
        'view' => true,
        'add' => true,
        'edit' => true,
        'delete' => true,
        'clone' => true,
        'change_status' => true,
        'approve' => true,
        'export' => true,
        'print' => true,
        'import' => true,
        'check_in' => true,
        'check_out' => true,
    ];
    $parts = array_map('trim', explode(',', $value));
    $result = [];
    foreach ($parts as $part) {
        if ($part !== '' && isset($allowed[$part]) && !in_array($part, $result, true)) {
            $result[] = $part;
        }
    }
    return $result;
}

function map_product_row(array $row): array
{
    $route = (string) ($row['product_root_route'] ?? '');
    return [
        'productRootRoute' => $route,
        'productName' => (string) ($row['product_name'] ?? ''),
        'productCode' => (string) ($row['product_code'] ?? ''),
        'isActive' => ((int) ($row['is_active'] ?? 0)) === 1,
        'isPlatform' => ((int) ($row['is_platform'] ?? 0)) === 1,
        'assignedCount' => (int) ($row['assigned_count'] ?? 0),
    ];
}

function map_permission_row(array $row): array
{
    return [
        'menuId' => (int) ($row['menu_id'] ?? 0),
        'menuCode' => (string) ($row['menu_code'] ?? ''),
        'parentMenuCode' => (string) ($row['parent_menu_code'] ?? ''),
        'parentMenuId' => isset($row['parent_menu_id']) ? (int) $row['parent_menu_id'] : null,
        'parentMenuName' => (string) ($row['parent_menu_name'] ?? ''),
        'menuName' => (string) ($row['menu_name'] ?? ''),
        'menuRoute' => (string) ($row['menu_route'] ?? ''),
        'showInNavigation' => ((int) ($row['show_in_navigation'] ?? 0)) === 1,
        'isActive' => ((int) ($row['is_active'] ?? 0)) === 1,
        'sequenceNo' => (int) ($row['sequence_no'] ?? 0),
        'permissionTypes' => parse_permission_csv($row['permission_types'] ?? null),
    ];
}

function handle_bootstrap(mysqli $db, array $permissions): never
{
    $rows = call_sp_single($db, 'CALL sp_bs_products_permission_products_catalog()', '', []);
    $products = array_values(array_filter(array_map('map_product_row', $rows), static fn(array $product): bool => $product['productRootRoute'] !== ''));

    ok_response('Products Permission bootstrap loaded successfully.', [
        'permissions' => $permissions,
        'products' => $products,
        'defaultProductRootRoute' => $products[0]['productRootRoute'] ?? '',
    ]);
}

function handle_list(mysqli $db): never
{
    $productRootRoute = trim((string) get_request_value('product_root_route', ''));
    if ($productRootRoute === '') {
        bad_request('Product is required.');
    }

    $rows = call_sp_single($db, 'CALL sp_bs_products_permission_list(?)', 's', [$productRootRoute]);
    ok_response('Products Permission loaded successfully.', [
        'productRootRoute' => $productRootRoute,
        'rows' => array_map('map_permission_row', $rows),
    ]);
}

function normalize_save_rows(mixed $rows): array
{
    if (!is_array($rows)) {
        bad_request('Rows payload is required.');
    }

    $allowedPermissions = [
        'view' => true,
        'add' => true,
        'edit' => true,
        'delete' => true,
        'clone' => true,
        'change_status' => true,
        'approve' => true,
        'export' => true,
        'print' => true,
        'import' => true,
        'check_in' => true,
        'check_out' => true,
    ];

    $normalized = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $menuId = (int) ($row['id'] ?? $row['menuId'] ?? 0);
        if ($menuId <= 0) {
            continue;
        }
        $permissionTypes = [];
        $sourcePermissions = $row['permissionTypes'] ?? $row['permission_types'] ?? [];
        if (is_array($sourcePermissions)) {
            foreach ($sourcePermissions as $permission) {
                $permission = trim((string) $permission);
                if ($permission !== '' && isset($allowedPermissions[$permission]) && !in_array($permission, $permissionTypes, true)) {
                    $permissionTypes[] = $permission;
                }
            }
        }
        $normalized[] = [
            'id' => $menuId,
            'sequenceNo' => max(0, (int) ($row['sequenceNo'] ?? $row['sequence_no'] ?? 0)),
            'showInNavigation' => !empty($row['showInNavigation']) || !empty($row['show_in_navigation']) ? 1 : 0,
            'status' => !empty($row['status']) || !empty($row['isActive']) || !empty($row['is_active']) ? 1 : 0,
            'permissionTypes' => $permissionTypes,
        ];
    }

    if (!$normalized) {
        bad_request('Rows payload is empty.');
    }

    return $normalized;
}

function handle_save(mysqli $db, int $userId): never
{
    $body = get_json_body();
    $productRootRoute = trim((string) get_request_value('product_root_route', ''));
    if ($productRootRoute === '') {
        bad_request('Product is required.');
    }

    $rows = normalize_save_rows($body['rows'] ?? null);
    $json = json_encode($rows, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        bad_request('Invalid rows payload.');
    }

    call_sp_single($db, 'CALL sp_bs_products_permission_save(?, ?, ?)', 'ssi', [$productRootRoute, $json, $userId]);
    ok_response('Products permission saved successfully.', ['message' => 'Products permission saved successfully.']);
}

function handle_toggle_product_status(mysqli $db, int $userId): never
{
    $productRootRoute = trim((string) get_request_value('product_root_route', ''));
    if ($productRootRoute === '') {
        bad_request('Product is required.');
    }

    $rows = call_sp_single($db, 'CALL sp_bs_products_permission_toggle_product_status(?, ?)', 'si', [$productRootRoute, $userId]);
    $isActive = ((int) ($rows[0]['is_active'] ?? 1)) === 1;
    ok_response('Product status updated successfully.', [
        'isActive' => $isActive,
        'message' => 'Product status updated successfully.',
    ]);
}
?>

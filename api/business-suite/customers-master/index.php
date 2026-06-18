<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'CUSTOMER_MASTER';
const ENTITY_CUSTOMER = 'CUSTOMER_MASTER';
const MEDIA_LOGO = 'logo';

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
if (!$action) {
    bad_request('Action is required.');
}

function body(): array { global $requestJson; return is_array($requestJson) ? $requestJson : []; }
function get_payload_customer_id(): int {
    $payload = get_payload();
    return (int) ($payload['customer']['customerId'] ?? $payload['customer']['customer_id'] ?? 0);
}
function get_payload_role_id(): int {
    $payload = get_payload();
    return (int) ($payload['role_id'] ?? $payload['roleId'] ?? 0);
}
function get_payload_customer_user_id(): int {
    $payload = get_payload();
    return (int) ($payload['customer_user_id'] ?? $payload['customerUserId'] ?? 0);
}
function get_payload(): array {
    $raw = $_POST['payload'] ?? null;
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
    return body();
}
function req(string $snake, string $camel = '', mixed $default = null): mixed {
    $json = body();
    $keys = array_values(array_filter([$snake, $camel]));
    foreach ($keys as $key) {
        if (array_key_exists($key, $_GET)) return $_GET[$key];
        if (array_key_exists($key, $_POST)) return $_POST[$key];
        if (array_key_exists($key, $json)) return $json[$key];
    }
    return $default;
}
function req_int(string $snake, string $camel = '', int $default = 0): int { return (int) req($snake, $camel, $default); }

if (!function_exists('call_sp_multi')) {
    function call_sp_multi(mysqli $db, string $sql, string $types = '', array $params = []): array {
        $stmt = $db->prepare($sql);
        if (!$stmt) { throw new RuntimeException($db->error); }
        if ($types !== '' && $params) { $stmt->bind_param($types, ...$params); }
        $stmt->execute();
        $sets = [];
        do {
            $result = $stmt->get_result();
            if ($result instanceof mysqli_result) {
                $sets[] = $result->fetch_all(MYSQLI_ASSOC);
                $result->free();
            }
        } while ($stmt->more_results() && $stmt->next_result());
        $stmt->close();
        while ($db->more_results() && $db->next_result()) { $r = $db->store_result(); if ($r) $r->free(); }
        return $sets;
    }
}
if (!function_exists('call_sp_single')) {
    function call_sp_single(mysqli $db, string $sql, string $types = '', array $params = []): array {
        $sets = call_sp_multi($db, $sql, $types, $params);
        return $sets[0] ?? [];
    }
}

function scalar_bool(mixed $value): int { return ((int) $value) === 1 || $value === true ? 1 : 0; }
function clean_string(mixed $value, int $max = 255): string { return mb_substr(trim((string) $value), 0, $max); }
function permissions_from_csv(?string $csv): array {
    $parts = array_filter(array_map('trim', explode(',', (string) $csv)));
    return array_values(array_unique($parts));
}
function permission_flag_name(string $permission): ?string {
    return match ($permission) {
        'view' => 'canView',
        'add' => 'canAdd',
        'edit' => 'canEdit',
        'delete' => 'canDelete',
        'clone' => 'canClone',
        'change_status' => 'canChangeStatus',
        'approve' => 'canApprove',
        'export' => 'canExport',
        'print' => 'canPrint',
        'import' => 'canImport',
        'check_in' => 'canCheckIn',
        'check_out' => 'canCheckOut',
        default => null,
    };
}
function empty_permission_flags(): array {
    return ['canView'=>false,'canAdd'=>false,'canEdit'=>false,'canDelete'=>false,'canClone'=>false,'canChangeStatus'=>false,'canApprove'=>false,'canExport'=>false,'canPrint'=>false,'canImport'=>false,'canCheckIn'=>false,'canCheckOut'=>false];
}


if (!function_exists('get_menu_permissions')) {
    function get_menu_permissions(mysqli $db, int $userId, string $menuCode): array
    {
        $empty = empty_permission_flags();
        try {
            $rows = call_sp_single($db, 'CALL sp_bs_get_user_menu_permissions(?, ?)', 'is', [$userId, $menuCode]);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to load menu permissions: ' . $exception->getMessage());
        }
        if (!$rows) {
            forbidden('Menu permission row not found.');
        }
        $row = $rows[0];
        return array_merge($empty, [
            'canView' => ((int) ($row['can_view'] ?? 0)) === 1,
            'canAdd' => ((int) ($row['can_add'] ?? 0)) === 1,
            'canEdit' => ((int) ($row['can_edit'] ?? 0)) === 1,
            'canDelete' => ((int) ($row['can_delete'] ?? 0)) === 1,
            'canClone' => ((int) ($row['can_clone'] ?? 0)) === 1,
            'canChangeStatus' => ((int) ($row['can_change_status'] ?? 0)) === 1,
            'canApprove' => ((int) ($row['can_approve'] ?? 0)) === 1,
            'canExport' => ((int) ($row['can_export'] ?? 0)) === 1,
            'canPrint' => ((int) ($row['can_print'] ?? 0)) === 1,
            'canImport' => ((int) ($row['can_import'] ?? 0)) === 1,
            'canCheckIn' => ((int) ($row['can_check_in'] ?? 0)) === 1,
            'canCheckOut' => ((int) ($row['can_check_out'] ?? 0)) === 1,
        ]);
    }
}

if (!function_exists('enforce_view_permission')) {
    function enforce_view_permission(array $permissions): void
    {
        if (empty($permissions['canView'])) {
            forbidden('You do not have view permission.');
        }
    }
}

if (!function_exists('enforce_permission')) {
    function enforce_permission(array $permissions, string $key, string $message): void
    {
        if (empty($permissions[$key])) {
            forbidden($message);
        }
    }
}
function permission_flags_from_types(array $types, array $menuPermissions): array {
    $flags = empty_permission_flags();
    foreach ($types as $permission) {
        $flag = permission_flag_name((string)$permission);
        if ($flag !== null) {
            $flags[$flag] = !empty($menuPermissions[$flag]);
        }
    }
    return $flags;
}
function default_customer_master_tabs(array $menuPermissions): array {
    $defs = [
        'customer_info' => ['CUSTOMER_INFO','Customer Info','Manage customer info',10,['view','edit']],
        'products' => ['PRODUCTS','Products','Manage products allocation',20,['view','edit']],
        'products_authorization' => ['PRODUCTS_AUTHORIZATION','Products Authorization','Manage product permissions',30,['view','edit']],
        'customer_roles' => ['CUSTOMER_ROLES','Customer Roles','Manage roles & authorizations',40,['view','add','edit','delete','clone','change_status']],
        'customer_users' => ['CUSTOMER_USERS','Customer Users','Manage users & authorizations',50,['view','add','edit','delete','clone','change_status']],
    ];
    $tabs = [];
    foreach ($defs as $key => $def) {
        [$code,$name,$description,$sequence,$types] = $def;
        $tabs[$key] = ['tabKey'=>$key,'tabCode'=>$code,'tabName'=>$name,'tabDescription'=>$description,'sequenceNo'=>$sequence,'permissions'=>permission_flags_from_types($types, $menuPermissions)];
    }
    return $tabs;
}
function customer_master_tab_key(string $code): string {
    return match (strtoupper($code)) {
        'CUSTOMER_INFO' => 'customer_info',
        'PRODUCTS' => 'products',
        'PRODUCTS_AUTHORIZATION' => 'products_authorization',
        'CUSTOMER_ROLES' => 'customer_roles',
        'CUSTOMER_USERS' => 'customer_users',
        default => strtolower($code),
    };
}
function get_customer_master_tab_permissions(mysqli $db, array $menuPermissions): array {
    $tabs = default_customer_master_tabs($menuPermissions);
    $sql = "SELECT mt.tab_code, mt.tab_name, COALESCE(mt.tab_description, '') AS tab_description, mt.sort_order, GROUP_CONCAT(tp.permission_type ORDER BY tp.sort_order SEPARATOR ',') AS permissions
              FROM bs_menu_master mm
              INNER JOIN bs_menu_tabs mt ON mt.menu_id = mm.menu_id AND mt.is_deleted = 0 AND mt.is_active = 1 AND mt.show_in_navigation = 1
              LEFT JOIN bs_menu_tab_permission_type_map tp ON tp.menu_tab_id = mt.menu_tab_id
             WHERE mm.menu_code = ? AND mm.is_deleted = 0
             GROUP BY mt.menu_tab_id, mt.tab_code, mt.tab_name, mt.tab_description, mt.sort_order
             ORDER BY mt.sort_order";
    $stmt = $db->prepare($sql);
    if (!$stmt) return $tabs;
    $menuCode = MENU_CODE;
    $stmt->bind_param('s', $menuCode);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $key = customer_master_tab_key((string)$row['tab_code']);
        if (!isset($tabs[$key])) continue;
        $types = permissions_from_csv($row['permissions'] ?? 'view');
        $tabs[$key] = [
            'tabKey' => $key,
            'tabCode' => (string)$row['tab_code'],
            'tabName' => (string)$row['tab_name'],
            'tabDescription' => (string)($row['tab_description'] ?: $tabs[$key]['tabDescription']),
            'sequenceNo' => (int)$row['sort_order'],
            'permissions' => permission_flags_from_types($types, $menuPermissions),
        ];
    }
    $stmt->close();
    return $tabs;
}
function enforce_tab_permission(array $tabs, string $tabKey, string $flag, string $message): void {
    if (empty($tabs[$tabKey]['permissions'][$flag])) bad_request($message);
}
function enforce_customer_save_tab_permissions(array $tabs): void {
    $payload = get_payload();
    if (array_key_exists('customer', $payload)) enforce_tab_permission($tabs, 'customer_info', 'canEdit', 'You do not have edit permission for Customer Info.');
    if (array_key_exists('products', $payload)) enforce_tab_permission($tabs, 'products', 'canEdit', 'You do not have edit permission for Products.');
    if (array_key_exists('permissions', $payload)) enforce_tab_permission($tabs, 'products_authorization', 'canEdit', 'You do not have edit permission for Products Authorization.');
}
function build_media_url(int $customerId, ?string $modifiedOn = null): ?string {
    if ($customerId <= 0) return null;
    $version = $modifiedOn ? '&v=' . rawurlencode($modifiedOn) : '';
    return 'index.php?action=media&customer_id=' . $customerId . '&kind=logo' . $version;
}
function fetch_customer_logo(mysqli $db, int $customerId): ?array {
    $sql = "SELECT file_name, mime_type, file_blob, modified_on FROM bs_entity_media WHERE entity_name = ? AND entity_id = ? AND media_role = ? AND is_active = 1 LIMIT 1";
    $entity = ENTITY_CUSTOMER; $role = MEDIA_LOGO;
    $stmt = $db->prepare($sql);
    if (!$stmt) return null;
    $stmt->bind_param('sis', $entity, $customerId, $role);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}
function save_customer_logo(mysqli $db, int $customerId, int $userId): void {
    if (empty($_FILES['logo_file']) || !is_uploaded_file($_FILES['logo_file']['tmp_name'])) return;
    $file = $_FILES['logo_file'];
    if ((int) $file['size'] <= 0) return;
    if ((int) $file['size'] > 4 * 1024 * 1024) bad_request('Customer logo must be 4MB or smaller.');
    $mime = mime_content_type($file['tmp_name']) ?: 'application/octet-stream';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/svg+xml'], true)) bad_request('Unsupported customer logo format.');
    $blob = file_get_contents($file['tmp_name']);
    $entity = ENTITY_CUSTOMER; $role = MEDIA_LOGO; $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $file['name']); $size = (int) $file['size'];
    $sql = "INSERT INTO bs_entity_media (entity_name, entity_id, media_role, file_name, mime_type, file_size, file_blob, is_active, created_by, created_on, modified_by, modified_on)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, NOW(), ?, NOW())
            ON DUPLICATE KEY UPDATE file_name=VALUES(file_name), mime_type=VALUES(mime_type), file_size=VALUES(file_size), file_blob=VALUES(file_blob), is_active=1, modified_by=VALUES(modified_by), modified_on=NOW()";
    $stmt = $db->prepare($sql);
    if (!$stmt) throw new RuntimeException($db->error);
    $stmt->bind_param('sisssisii', $entity, $customerId, $role, $name, $mime, $size, $blob, $userId, $userId);
    $stmt->execute();
    $stmt->close();
}
function deactivate_customer_logo(mysqli $db, int $customerId): void {
    $entity = ENTITY_CUSTOMER; $role = MEDIA_LOGO;
    $stmt = $db->prepare("UPDATE bs_entity_media SET is_active = 0, modified_on = NOW() WHERE entity_name = ? AND entity_id = ? AND media_role = ?");
    if ($stmt) { $stmt->bind_param('sis', $entity, $customerId, $role); $stmt->execute(); $stmt->close(); }
}

function handle_media(mysqli $db): never {
    $customerId = req_int('customer_id', 'customerId');
    $kind = clean_string(req('kind', '', ''), 20);
    if ($customerId <= 0 || $kind !== MEDIA_LOGO) { http_response_code(404); exit; }
    $media = fetch_customer_logo($db, $customerId);
    if (!$media) { http_response_code(404); exit; }
    $blob = $media['file_blob'];
    if (is_resource($blob)) $blob = stream_get_contents($blob);
    header('Content-Type: ' . ($media['mime_type'] ?: 'application/octet-stream'));
    header('Cache-Control: private, max-age=3600');
    echo $blob;
    exit;
}

function handle_bootstrap(mysqli $db, array $permissions, array $tabPermissions): never {
    $sets = call_sp_multi($db, 'CALL sp_bs_customers_bootstrap(?)', 's', [MENU_CODE]);
    $pageRow = $sets[0][0] ?? [];
    $raw = (string) ($pageRow['page_size_options'] ?? '10,25,50,100,250,500,1000');
    $pageSizes = array_values(array_filter(array_map('intval', explode(',', $raw)), static fn($v) => $v > 0));
    if (!$pageSizes) $pageSizes = [10,25,50,100,250,500,1000];
    $products = array_map(static fn($row) => [
        'productId' => (int) $row['product_id'],
        'productName' => (string) $row['product_name'],
        'productCode' => (string) $row['product_code'],
        'productRootRoute' => (string) $row['product_root_route'],
        'landingRoute' => (string) ($row['landing_route'] ?? ''),
        'logoPath' => $row['logo_path'] ?? null,
        'imagePath' => $row['image_path'] ?? null,
        'sortOrder' => (int) ($row['sort_order'] ?? 0),
        'isActive' => ((int) ($row['is_active'] ?? 0)) === 1,
        'isPlatformOnly' => ((int) ($row['is_platform_only'] ?? 0)) === 1,
    ], $sets[1] ?? []);
    ok_response('Bootstrap loaded successfully.', [
        'permissions' => $permissions,
        'tabs' => $tabPermissions,
        'pageSizeOptions' => $pageSizes,
        'defaultPageSize' => (int) ($pageRow['default_page_size'] ?? ($pageSizes[0] ?? 10)),
        'products' => $products,
        'countries' => array_values(array_map(static fn($r) => (string) $r['country_name'], $sets[2] ?? [])),
        'cities' => array_values(array_map(static fn($r) => (string) $r['city_name'], $sets[3] ?? [])),
    ]);
}

function map_customer_row(array $row): array {
    $id = (int) $row['customer_id'];
    $products = array_values(array_filter(array_map('trim', explode('||', (string) ($row['assigned_products'] ?? '')))));
    return [
        'customerId' => $id,
        'customerName' => (string) $row['customer_name'],
        'customerCode' => (string) $row['customer_code'],
        'customerDescription' => (string) ($row['customer_description'] ?? ''),
        'primaryContactName' => (string) ($row['primary_contact_name'] ?? ''),
        'primaryEmailAddress' => (string) ($row['primary_email_address'] ?? ''),
        'primaryMobileNumber' => (string) ($row['primary_mobile_number'] ?? ''),
        'countryName' => (string) ($row['country_name'] ?? ''),
        'cityName' => (string) ($row['city_name'] ?? ''),
        'isActive' => ((int) ($row['is_active'] ?? 0)) === 1,
        'logoPath' => !empty($row['has_logo']) ? build_media_url($id, $row['modified_on'] ?? null) : null,
        'logoFileName' => $row['logo_file_name'] ?? null,
        'assignedProducts' => $products,
        'usersCount' => (int) ($row['users_count'] ?? 0),
        'customerAdmins' => (int) ($row['customer_admins'] ?? 0),
        'rolesCount' => (int) ($row['roles_count'] ?? 0),
        'authorizationStatus' => (string) ($row['authorization_status'] ?? 'Pending'),
        'modifiedOn' => $row['modified_on'] ?? null,
    ];
}

function handle_list(mysqli $db): never {
    $sets = call_sp_multi($db, 'CALL sp_bs_customers_list(?, ?, ?, ?, ?, ?, ?, ?, ?)', 'sssssiiss', [
        clean_string(req('search','', ''), 200),
        clean_string(req('status','', 'all'), 20),
        clean_string(req('country','', ''), 150),
        clean_string(req('city','', ''), 150),
        clean_string(req('product_root_route','productRootRoute', ''), 255),
        max(1, req_int('page_no','pageNo', 1)),
        max(1, req_int('page_size','pageSize', 10)),
        clean_string(req('sort_key','sortKey', 'customer_name'), 50),
        strtolower(clean_string(req('sort_dir','sortDir', 'asc'), 10)) === 'desc' ? 'desc' : 'asc',
    ]);
    ok_response('Listing loaded successfully.', ['rows' => array_map('map_customer_row', $sets[0] ?? []), 'totalCount' => (int) (($sets[1][0]['total_count'] ?? 0))]);
}

function handle_check_code(mysqli $db): never {
    $code = clean_string(req('customer_code','customerCode', ''), 100);
    $id = req_int('customer_id','customerId');
    if ($code === '') bad_request('Customer Code is required.');
    $rows = call_sp_single($db, 'CALL sp_bs_customers_check_code(?, ?)', 'si', [$code, $id]);
    $dup = ((int) ($rows[0]['duplicate_count'] ?? 0)) > 0;
    ok_response('Customer code checked.', ['duplicate' => $dup, 'message' => $dup ? 'Customer Code already exists.' : 'Customer Code is available.']);
}

function handle_get(mysqli $db): never {
    $customerId = req_int('customer_id','customerId');
    if ($customerId <= 0) bad_request('Customer ID is required.');
    $sets = call_sp_multi($db, 'CALL sp_bs_customers_detail(?)', 'i', [$customerId]);
    if (empty($sets[0])) bad_request('Customer not found.');
    $c = $sets[0][0];
    $customer = [
        'customerId' => (int) $c['customer_id'],
        'customerName' => (string) $c['customer_name'],
        'customerCode' => (string) $c['customer_code'],
        'customerDescription' => (string) ($c['customer_description'] ?? ''),
        'primaryContactName' => (string) ($c['primary_contact_name'] ?? ''),
        'primaryEmailAddress' => (string) ($c['primary_email_address'] ?? ''),
        'primaryMobileNumber' => (string) ($c['primary_mobile_number'] ?? ''),
        'countryName' => (string) ($c['country_name'] ?? ''),
        'cityName' => (string) ($c['city_name'] ?? ''),
        'isActive' => ((int) ($c['is_active'] ?? 0)) === 1,
        'logoPath' => !empty($c['has_logo']) ? build_media_url($customerId, $c['modified_on'] ?? null) : null,
        'logoFileName' => $c['logo_file_name'] ?? null,
        'logoMode' => !empty($c['has_logo']) ? 'custom' : 'default',
    ];
    ok_response('Record loaded successfully.', [
        'customer' => $customer,
        'products' => array_map(static fn($r) => ['productRootRoute'=>(string)$r['product_root_route'], 'isAssigned'=>((int)$r['is_assigned'])===1, 'isDefault'=>((int)$r['is_default'])===1, 'isActive'=>((int)$r['is_active'])===1, 'sortOrder'=>(int)$r['sort_order']], $sets[1] ?? []),
        'authorization' => build_authorization_tree($sets[2] ?? []),
        'roles' => array_map(static fn($r) => ['roleId'=>(int)$r['role_id'], 'roleName'=>(string)$r['role_name'], 'roleCode'=>(string)$r['role_code'], 'isActive'=>((int)$r['is_active'])===1, 'productRootRoutes'=>array_values(array_filter(explode('||', (string)($r['product_root_routes'] ?? ''))))], $sets[3] ?? []),
        'rolePermissions' => array_map(static fn($r) => ['roleId'=>(int)$r['role_id'], 'productRootRoute'=>(string)$r['product_root_route'], 'menuId'=>(int)$r['menu_id'], 'menuTabId'=>isset($r['menu_tab_id']) ? ((int)$r['menu_tab_id'] ?: null) : null, 'permissionType'=>(string)$r['permission_type']], $sets[4] ?? []),
        'users' => build_users($sets[5] ?? []),
    ]);
}

function build_users(array $rows): array {
    $users = [];
    foreach ($rows as $r) {
        $id = (int) $r['customer_user_id'];
        if (!isset($users[$id])) {
            $users[$id] = ['customerUserId'=>$id, 'userId'=>(int)$r['user_id'], 'fullName'=>(string)$r['full_name'], 'email'=>(string)$r['email'], 'mobile'=>(string)($r['mobile'] ?? ''), 'roleIds'=>[], 'isCustomerAdmin'=>((int)$r['is_customer_admin'])===1, 'isActive'=>((int)$r['is_active'])===1];
        }
        if (!empty($r['role_id'])) $users[$id]['roleIds'][] = (int) $r['role_id'];
    }
    return array_values($users);
}

function build_authorization_tree(array $rows): array {
    $products = [];
    foreach ($rows as $r) {
        $route = (string) $r['product_root_route'];
        if (!isset($products[$route])) $products[$route] = ['productRootRoute'=>$route, 'productName'=>(string)($r['product_name'] ?? $route), 'productLogoPath'=>$r['product_logo_path'] ?? null, 'menus'=>[]];
        $type = (string) $r['row_type'];
        if ($type === 'menu') {
            $mid = (int) $r['menu_id'];
            if (!isset($products[$route]['menus'][$mid])) $products[$route]['menus'][$mid] = ['menuId'=>$mid, 'menuCode'=>(string)$r['menu_code'], 'menuName'=>(string)$r['menu_name'], 'isAssigned'=>((int)$r['assigned'])===1, 'pages'=>[], 'sequenceNo'=>(int)$r['sequence_no']];
        }
    }
    foreach ($rows as $r) {
        $route = (string) $r['product_root_route']; $type = (string) $r['row_type'];
        if ($type !== 'page') continue;
        $parent = (int) $r['parent_menu_id']; $mid = (int) $r['menu_id'];
        if (!isset($products[$route]['menus'][$parent])) continue;
        $products[$route]['menus'][$parent]['pages'][$mid] = ['menuId'=>$mid, 'menuCode'=>(string)$r['menu_code'], 'pageName'=>(string)$r['menu_name'], 'isAssigned'=>((int)$r['assigned'])===1, 'permissions'=>permissions_from_csv($r['permissions'] ?? ''), 'availablePermissions'=>permissions_from_csv($r['available_permissions'] ?? 'view'), 'tabs'=>[], 'sequenceNo'=>(int)$r['sequence_no']];
    }
    foreach ($rows as $r) {
        $route = (string) $r['product_root_route']; $type = (string) $r['row_type'];
        if ($type !== 'tab') continue;
        $parent = (int) $r['parent_menu_id']; $tabId = (int) $r['menu_tab_id'];
        foreach ($products[$route]['menus'] as &$menu) {
            if (isset($menu['pages'][$parent])) {
                $menu['pages'][$parent]['tabs'][] = ['menuTabId'=>$tabId, 'tabName'=>(string)$r['tab_name'], 'tabCode'=>(string)$r['tab_code'], 'isAssigned'=>((int)$r['assigned'])===1, 'permissions'=>permissions_from_csv($r['permissions'] ?? ''), 'availablePermissions'=>permissions_from_csv($r['available_permissions'] ?? 'view'), 'sequenceNo'=>(int)$r['sequence_no']];
                break;
            }
        }
        unset($menu);
    }
    foreach ($products as &$product) {
        $product['menus'] = array_values(array_map(static function($menu) { $menu['pages'] = array_values($menu['pages']); return $menu; }, $product['menus']));
    }
    unset($product);
    return array_values($products);
}

function validate_customer_payload(array $payload): array {
    $c = $payload['customer'] ?? [];
    if (!is_array($c)) bad_request('Customer data is required.');
    $name = clean_string($c['customerName'] ?? $c['customer_name'] ?? '', 255);
    $code = strtoupper(clean_string($c['customerCode'] ?? $c['customer_code'] ?? '', 100));
    $contact = clean_string($c['primaryContactName'] ?? $c['primary_contact_name'] ?? '', 255);
    $email = clean_string($c['primaryEmailAddress'] ?? $c['primary_email_address'] ?? '', 255);
    $mobile = preg_replace('/\D+/', '', clean_string($c['primaryMobileNumber'] ?? $c['primary_mobile_number'] ?? '', 50));
    $country = clean_string($c['countryName'] ?? $c['country_name'] ?? '', 150);
    $city = clean_string($c['cityName'] ?? $c['city_name'] ?? '', 150);
    if ($name === '' || $code === '' || $contact === '' || $email === '' || $mobile === '' || $country === '' || $city === '') bad_request('Please complete all required customer fields.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) bad_request('Invalid email address.');
    return ['customer_id'=>(int)($c['customerId'] ?? $c['customer_id'] ?? 0), 'name'=>$name, 'code'=>$code, 'description'=>clean_string($c['customerDescription'] ?? $c['customer_description'] ?? '', 5000), 'contact'=>$contact, 'email'=>$email, 'mobile'=>$mobile, 'country'=>$country, 'city'=>$city, 'is_active'=>scalar_bool($c['isActive'] ?? $c['is_active'] ?? 1), 'logo_mode'=>(string)($c['logoMode'] ?? $c['logo_mode'] ?? 'custom')];
}

function handle_save(mysqli $db, int $userId): never {
    $payload = get_payload();
    $customer = validate_customer_payload($payload);
    $db->begin_transaction();
    try {
        if ($customer['customer_id'] > 0) {
            call_sp_single($db, 'CALL sp_bs_customers_update(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'issssssssii', [$customer['customer_id'], $customer['name'], $customer['code'], $customer['description'], $customer['contact'], $customer['email'], $customer['mobile'], $customer['country'], $customer['city'], $customer['is_active'], $userId]);
            $customerId = $customer['customer_id'];
        } else {
            $row = call_sp_single($db, 'CALL sp_bs_customers_create(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ssssssssii', [$customer['name'], $customer['code'], $customer['description'], $customer['contact'], $customer['email'], $customer['mobile'], $customer['country'], $customer['city'], $customer['is_active'], $userId])[0] ?? [];
            $customerId = (int) ($row['customer_id'] ?? 0);
        }
        if ($customerId <= 0) throw new RuntimeException('Customer save failed.');
        call_sp_single($db, 'CALL sp_bs_customers_products_replace_start(?)', 'i', [$customerId]);
        foreach (($payload['products'] ?? []) as $product) {
            if (!is_array($product) || empty($product['productRootRoute'])) continue;
            if (!scalar_bool($product['isAssigned'] ?? 0)) continue;
            call_sp_single($db, 'CALL sp_bs_customers_product_set(?, ?, ?, ?, ?, ?)', 'isiiii', [$customerId, clean_string($product['productRootRoute'],255), scalar_bool($product['isDefault'] ?? 0), scalar_bool($product['isActive'] ?? 1), (int)($product['sortOrder'] ?? 0), $userId]);
        }
        call_sp_single($db, 'CALL sp_bs_customers_permissions_replace_start(?)', 'i', [$customerId]);
        foreach (($payload['permissions'] ?? []) as $perm) {
            if (!is_array($perm) || empty($perm['productRootRoute']) || empty($perm['menuId']) || empty($perm['permissionType'])) continue;
            call_sp_single($db, 'CALL sp_bs_customers_permission_set(?, ?, ?, ?, ?, ?, ?)', 'isiisii', [$customerId, clean_string($perm['productRootRoute'],255), (int)$perm['menuId'], isset($perm['menuTabId']) ? (int)$perm['menuTabId'] : 0, clean_string($perm['permissionType'],50), (int)($perm['sortOrder'] ?? 0), $userId]);
        }
        if ($customer['logo_mode'] === 'default' && empty($_FILES['logo_file'])) deactivate_customer_logo($db, $customerId);
        save_customer_logo($db, $customerId, $userId);
        $db->commit();
        ok_response('Customer saved successfully.', ['customerId'=>$customerId, 'message'=>'Customer saved successfully.']);
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}

function handle_toggle(mysqli $db, int $userId): never { $id = req_int('customer_id','customerId'); if ($id<=0) bad_request('Customer ID is required.'); call_sp_single($db, 'CALL sp_bs_customers_toggle(?, ?)', 'ii', [$id,$userId]); ok_response('Customer status changed.', ['message'=>'Customer status changed.']); }
function handle_delete(mysqli $db, int $userId): never { $id = req_int('customer_id','customerId'); if ($id<=0) bad_request('Customer ID is required.'); call_sp_single($db, 'CALL sp_bs_customers_delete(?, ?)', 'ii', [$id,$userId]); ok_response('Customer deleted.', ['message'=>'Customer deleted.']); }
function handle_duplicate(mysqli $db, int $userId): never { $id = req_int('customer_id','customerId'); if ($id<=0) bad_request('Customer ID is required.'); $row = call_sp_single($db, 'CALL sp_bs_customers_duplicate(?, ?)', 'ii', [$id,$userId])[0] ?? []; ok_response('Customer duplicated.', ['customerId'=>(int)($row['customer_id']??0), 'message'=>'Customer duplicated.']); }

function handle_save_role(mysqli $db, int $userId): never {
    $b = body(); $customerId = (int)($b['customer_id'] ?? 0); if ($customerId<=0) bad_request('Customer ID is required.');
    $roleId = (int)($b['role_id'] ?? 0); $name = clean_string($b['role_name'] ?? '',255); $code = strtoupper(clean_string($b['role_code'] ?? '',150)); if ($name==='' || $code==='') bad_request('Role Name and Role Code are required.');
    $db->begin_transaction();
    try { $row = call_sp_single($db, 'CALL sp_bs_customers_role_save(?, ?, ?, ?, ?, ?)', 'iissii', [$customerId,$roleId,$name,$code,scalar_bool($b['is_active'] ?? 1),$userId])[0] ?? []; $roleId = (int)($row['role_id'] ?? $roleId);
        call_sp_single($db, 'CALL sp_bs_customers_role_products_clear(?)', 'i', [$roleId]); foreach (($b['product_root_routes'] ?? []) as $route) call_sp_single($db,'CALL sp_bs_customers_role_product_set(?, ?, ?)', 'isi', [$roleId, clean_string($route,255), $userId]);
        call_sp_single($db, 'CALL sp_bs_customers_role_permissions_clear(?)', 'i', [$roleId]); foreach (($b['permissions'] ?? []) as $perm) { if (!is_array($perm) || empty($perm['productRootRoute']) || empty($perm['menuId']) || empty($perm['permissionType'])) continue; call_sp_single($db,'CALL sp_bs_customers_role_permission_set(?, ?, ?, ?, ?, ?, ?)', 'isiisii', [$roleId, clean_string($perm['productRootRoute'],255), (int)$perm['menuId'], isset($perm['menuTabId']) ? (int)$perm['menuTabId'] : 0, clean_string($perm['permissionType'],50), (int)($perm['sortOrder'] ?? 0), $userId]); }
        $db->commit(); ok_response('Role saved successfully.', ['roleId'=>$roleId,'message'=>'Role saved successfully.']); } catch (Throwable $e) { $db->rollback(); throw $e; }
}
function handle_toggle_role(mysqli $db, int $userId): never { $id=req_int('role_id','roleId'); if($id<=0) bad_request('Role ID is required.'); call_sp_single($db,'CALL sp_bs_customers_role_toggle(?,?)','ii',[$id,$userId]); ok_response('Role status changed.',['message'=>'Role status changed.']); }
function handle_delete_role(mysqli $db, int $userId): never { $id=req_int('role_id','roleId'); if($id<=0) bad_request('Role ID is required.'); call_sp_single($db,'CALL sp_bs_customers_role_delete(?,?)','ii',[$id,$userId]); ok_response('Role deleted.',['message'=>'Role deleted.']); }
function handle_duplicate_role(mysqli $db, int $userId): never { $id=req_int('role_id','roleId'); if($id<=0) bad_request('Role ID is required.'); $row=call_sp_single($db,'CALL sp_bs_customers_role_duplicate(?,?)','ii',[$id,$userId])[0]??[]; ok_response('Role duplicated.',['roleId'=>(int)($row['role_id']??0),'message'=>'Role duplicated.']); }

function handle_save_user(mysqli $db, int $userId): never {
    $b = body(); $customerId=(int)($b['customer_id']??0); if($customerId<=0) bad_request('Customer ID is required.');
    $name=clean_string($b['full_name']??'',255); $email=clean_string($b['email']??'',255); $mobile=preg_replace('/\D+/','',clean_string($b['mobile']??'',50)); if($name===''||$email===''||$mobile==='') bad_request('Name, Email and Mobile are required.'); if(!filter_var($email,FILTER_VALIDATE_EMAIL)) bad_request('Invalid email address.');
    $db->begin_transaction();
    try { $row=call_sp_single($db,'CALL sp_bs_customers_user_save(?, ?, ?, ?, ?, ?, ?, ?)', 'iisssiii', [$customerId,(int)($b['customer_user_id']??0),$name,$email,$mobile,scalar_bool($b['is_customer_admin']??0),scalar_bool($b['is_active']??1),$userId])[0]??[]; $customerUserId=(int)($row['customer_user_id']??0); $savedUserId=(int)($row['user_id']??0); if($customerUserId<=0) throw new RuntimeException('User save failed.'); call_sp_single($db,'CALL sp_bs_customers_user_roles_clear(?)','i',[$customerUserId]); foreach(($b['role_ids']??[]) as $roleId) call_sp_single($db,'CALL sp_bs_customers_user_role_set(?, ?, ?)', 'iii', [$customerUserId,(int)$roleId,$userId]); $db->commit(); ok_response('User saved successfully.',['customerUserId'=>$customerUserId,'userId'=>$savedUserId,'message'=>'User saved successfully.']); } catch(Throwable $e) { $db->rollback(); throw $e; }
}
function handle_toggle_user(mysqli $db, int $userId): never { $id=req_int('customer_user_id','customerUserId'); if($id<=0) bad_request('Customer User ID is required.'); call_sp_single($db,'CALL sp_bs_customers_user_toggle(?,?)','ii',[$id,$userId]); ok_response('User status changed.',['message'=>'User status changed.']); }
function handle_delete_user(mysqli $db, int $userId): never { $id=req_int('customer_user_id','customerUserId'); if($id<=0) bad_request('Customer User ID is required.'); call_sp_single($db,'CALL sp_bs_customers_user_delete(?,?)','ii',[$id,$userId]); ok_response('User deleted.',['message'=>'User deleted.']); }
function handle_duplicate_user(mysqli $db, int $userId): never { $id=req_int('customer_user_id','customerUserId'); if($id<=0) bad_request('Customer User ID is required.'); $row=call_sp_single($db,'CALL sp_bs_customers_user_duplicate(?,?)','ii',[$id,$userId])[0]??[]; ok_response('User duplicated.',['customerUserId'=>(int)($row['customer_user_id']??0),'userId'=>(int)($row['user_id']??0),'message'=>'User duplicated.']); }

/* Runtime dispatch is intentionally placed after helper declarations because PHP functions declared inside conditional blocks are registered only after the block executes. */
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
$userId = (int) ($tokenPayload['user_id'] ?? 0);
$permissions = get_menu_permissions($db, $userId, MENU_CODE);
$tabPermissions = get_customer_master_tab_permissions($db, $permissions);
enforce_view_permission($permissions);

try {
    switch ($action) {
        case 'bootstrap': handle_bootstrap($db, $permissions, $tabPermissions); break;
        case 'list': handle_list($db); break;
        case 'get': handle_get($db); break;
        case 'check-code': handle_check_code($db); break;
        case 'save': enforce_permission($permissions, ((int) get_payload_customer_id()) > 0 ? 'canEdit' : 'canAdd', 'You do not have permission to save customer.'); enforce_customer_save_tab_permissions($tabPermissions); handle_save($db, $userId); break;
        case 'toggle': enforce_permission($permissions, 'canChangeStatus', 'You do not have change status permission.'); handle_toggle($db, $userId); break;
        case 'delete': enforce_permission($permissions, 'canDelete', 'You do not have delete permission.'); handle_delete($db, $userId); break;
        case 'duplicate': enforce_permission($permissions, 'canClone', 'You do not have duplicate permission.'); handle_duplicate($db, $userId); break;
        case 'save-role': enforce_tab_permission($tabPermissions, 'customer_roles', get_payload_role_id() > 0 ? 'canEdit' : 'canAdd', 'You do not have permission to save customer role.'); handle_save_role($db, $userId); break;
        case 'toggle-role': enforce_tab_permission($tabPermissions, 'customer_roles', 'canChangeStatus', 'You do not have change status permission for customer roles.'); handle_toggle_role($db, $userId); break;
        case 'delete-role': enforce_tab_permission($tabPermissions, 'customer_roles', 'canDelete', 'You do not have delete permission for customer roles.'); handle_delete_role($db, $userId); break;
        case 'duplicate-role': enforce_tab_permission($tabPermissions, 'customer_roles', 'canClone', 'You do not have duplicate permission for customer roles.'); handle_duplicate_role($db, $userId); break;
        case 'save-user': enforce_tab_permission($tabPermissions, 'customer_users', get_payload_customer_user_id() > 0 ? 'canEdit' : 'canAdd', 'You do not have permission to save customer user.'); handle_save_user($db, $userId); break;
        case 'toggle-user': enforce_tab_permission($tabPermissions, 'customer_users', 'canChangeStatus', 'You do not have change status permission for customer users.'); handle_toggle_user($db, $userId); break;
        case 'delete-user': enforce_tab_permission($tabPermissions, 'customer_users', 'canDelete', 'You do not have delete permission for customer users.'); handle_delete_user($db, $userId); break;
        case 'duplicate-user': enforce_tab_permission($tabPermissions, 'customer_users', 'canClone', 'You do not have duplicate permission for customer users.'); handle_duplicate_user($db, $userId); break;
        default: bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    if (stripos($message, 'Duplicate entry') !== false || stripos($message, 'UK_suite_customers_CustomerCode') !== false) {
        bad_request('Customer Code already exists. Please enter a different Customer Code.');
    }
    server_error($message);
}


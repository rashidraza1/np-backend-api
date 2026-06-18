<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

const MENU_CODE = 'BUSINESS_SUITE_DASHBOARD';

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

$action = $_GET['action'] ?? $_POST['action'] ?? ($requestJson['action'] ?? 'summary');
$db = db_connection();

$tokenPayload = decode_jwt_or_fail(get_bearer_token());
$userId = (int) ($tokenPayload['user_id'] ?? 0);
if ($userId <= 0) {
    unauthorized('Invalid session. Please log in again.');
}

try {
    $permissions = get_menu_permissions($db, $userId, MENU_CODE);
    enforce_view_permission($permissions);

    switch ($action) {
        case 'summary':
        case 'bootstrap':
            handle_summary($db, $permissions);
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
        'from_date' => 'fromDate',
        'to_date' => 'toDate',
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

function validate_period(string $period): string
{
    $allowed = ['last_week', 'last_month', 'last_quarter', 'last_year', 'custom'];
    return in_array($period, $allowed, true) ? $period : 'last_month';
}

function validate_date_or_empty(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    $date = DateTime::createFromFormat('Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        bad_request('Invalid date format. Please use YYYY-MM-DD.');
    }

    return $value;
}

function handle_summary(mysqli $db, array $permissions): never
{
    $period = validate_period(trim((string) get_request_value('period', 'last_month')));
    $fromDate = validate_date_or_empty((string) get_request_value('from_date', ''));
    $toDate = validate_date_or_empty((string) get_request_value('to_date', ''));

    if ($period === 'custom' && ($fromDate === '' || $toDate === '')) {
        bad_request('From Date and To Date are required for custom period.');
    }

    if ($period === 'custom' && $fromDate > $toDate) {
        bad_request('From Date cannot be after To Date.');
    }

    $resultSets = call_sp_multi(
        $db,
        'CALL sp_bs_business_suite_dashboard_get(?, ?, ?)',
        'sss',
        [$period, $fromDate, $toDate]
    );

    $summaryRow = $resultSets[0][0] ?? [];
    $productRows = array_map(static function (array $row): array {
        return [
            'name' => (string) ($row['product_name'] ?? ''),
            'productCode' => (string) ($row['product_code'] ?? ''),
            'productRoute' => (string) ($row['product_root_route'] ?? ''),
            'customerCount' => (int) ($row['customer_count'] ?? 0),
            'percentage' => (float) ($row['percentage'] ?? 0),
        ];
    }, $resultSets[1] ?? []);

    $periodRow = $resultSets[2][0] ?? [];
    $monthlyGrowthRows = array_map(static function (array $row): array {
        return [
            'month' => (string) ($row['month_label'] ?? ''),
            'monthSort' => (string) ($row['month_sort'] ?? ''),
            'customers' => (int) ($row['customers'] ?? 0),
            'products' => (int) ($row['products'] ?? 0),
        ];
    }, $resultSets[3] ?? []);

    ok_response('Business Suite Dashboard loaded successfully.', [
        'permissions' => $permissions,
        'summary' => [
            'totalCustomers' => (int) ($summaryRow['total_customers'] ?? 0),
            'totalProducts' => (int) ($summaryRow['total_products'] ?? 0),
            'totalUsers' => (int) ($summaryRow['total_users'] ?? 0),
            'totalRoles' => (int) ($summaryRow['total_roles'] ?? 0),
            'totalProductAllocations' => (int) ($summaryRow['total_product_allocations'] ?? 0),
            'lastSyncTime' => (string) ($summaryRow['last_sync_time'] ?? ''),
        ],
        'productRows' => $productRows,
        'periodMetrics' => [
            'period' => (string) ($periodRow['period_key'] ?? $period),
            'fromDate' => (string) ($periodRow['from_date'] ?? ''),
            'toDate' => (string) ($periodRow['to_date'] ?? ''),
            'newCustomers' => (int) ($periodRow['new_customers'] ?? 0),
            'productOnboardings' => (int) ($periodRow['product_onboardings'] ?? 0),
            'avgProductsPerNewCustomer' => (float) ($periodRow['avg_products_per_new_customer'] ?? 0),
            'topProduct' => (string) ($periodRow['top_product'] ?? 'No Product'),
            'topProductCount' => (int) ($periodRow['top_product_count'] ?? 0),
            'customerGrowth' => (string) ($periodRow['customer_growth'] ?? '+0%'),
            'productGrowth' => (string) ($periodRow['product_growth'] ?? '+0%'),
        ],
        'monthlyGrowthTrend' => $monthlyGrowthRows,
    ]);
}

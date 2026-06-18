<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/response.php';
require_once __DIR__ . '/../../_shared/db.php';
require_once __DIR__ . '/../../_shared/jwt_auth.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');
header('Access-Control-Allow-Methods: GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$action = $_GET['action'] ?? 'list';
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
if ($userId <= 0) {
    unauthorized('Invalid user token.');
}

try {
    switch ($action) {
        case 'list':
            handle_list($db, $userId);
            break;
        default:
            bad_request('Unsupported action.');
    }
} catch (Throwable $exception) {
    server_error($exception->getMessage());
}

if (!function_exists('call_sp_multi')) {
    function call_sp_multi(mysqli $db, string $sql, string $types = '', array $params = []): array {
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException($db->error);
        }
        if ($types !== '' && $params) {
            $stmt->bind_param($types, ...$params);
        }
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
        while ($db->more_results() && $db->next_result()) {
            $result = $db->store_result();
            if ($result) {
                $result->free();
            }
        }
        return $sets;
    }
}

if (!function_exists('call_sp_single')) {
    function call_sp_single(mysqli $db, string $sql, string $types = '', array $params = []): array {
        $sets = call_sp_multi($db, $sql, $types, $params);
        return $sets[0] ?? [];
    }
}

function req(string $key, mixed $default = null): mixed {
    return $_GET[$key] ?? $_POST[$key] ?? $default;
}

function bool_int(mixed $value): bool {
    return ((int) $value) === 1 || $value === true;
}

function base_script_url(): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '/api/launcher/products.php';
    return $scheme . '://' . $host . $scriptName;
}

function media_url(int $productId, string $role): string {
    return base_script_url() . '?action=media&product_id=' . $productId . '&role=' . urlencode($role);
}

function map_launcher_row(array $row): array {
    $productId = (int) ($row['table_id'] ?? 0);
    $hasLogo = bool_int($row['has_logo'] ?? 0);
    $hasBanner = bool_int($row['has_banner'] ?? 0);
    $landingRoute = trim((string) ($row['landing_route'] ?? ''));
    if ($landingRoute !== '' && $landingRoute[0] !== '/') {
        $landingRoute = '/' . $landingRoute;
    }

    return [
        'tableID' => $productId,
        'productCode' => (string) ($row['product_code'] ?? ''),
        'productName' => (string) ($row['product_name'] ?? ''),
        'productDescription' => (string) ($row['product_description'] ?? ''),
        'productLogo' => $hasLogo ? media_url($productId, 'logo') : '',
        'productBannerImage' => $hasBanner ? media_url($productId, 'image') : '',
        'productRoute' => $landingRoute,
        'sortOrder' => (int) ($row['resolved_sort_order'] ?? $row['sort_order'] ?? 0),
        'isDimmed' => bool_int($row['is_dimmed'] ?? 0),
        'isPlatformOnly' => bool_int($row['is_platform_only'] ?? 0),
        'hasAccess' => bool_int($row['has_access'] ?? 0),
    ];
}

function handle_list(mysqli $db, int $userId): never {
    $rows = call_sp_single($db, 'CALL sp_bs_launcher_products_get(?)', 'i', [$userId]);
    ok_response('Launcher products loaded successfully.', ['products' => array_map('map_launcher_row', $rows)]);
}

function handle_media(mysqli $db): never {
    $productId = (int) req('product_id', 0);
    $role = strtolower(trim((string) req('role', 'image')));
    if ($productId <= 0) {
        http_response_code(404);
        exit;
    }
    if (!in_array($role, ['logo', 'image'], true)) {
        http_response_code(404);
        exit;
    }

    $rows = call_sp_single($db, 'CALL sp_bs_launcher_product_media_get(?, ?)', 'is', [$productId, $role]);
    $row = $rows[0] ?? null;
    if (!$row || empty($row['mime_type']) || !isset($row['file_blob'])) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . $row['mime_type']);
    header('Content-Length: ' . strlen((string) $row['file_blob']));
    header('Cache-Control: public, max-age=86400');
    echo $row['file_blob'];
    exit;
}

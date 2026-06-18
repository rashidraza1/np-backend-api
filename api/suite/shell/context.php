<?php
declare(strict_types=1);

require_once __DIR__ . '/../../middleware/suite_auth_middleware.php';

$claims = suite_auth_require_user();
$path = (string)($_GET['path'] ?? '/');
$path = trim($path);
if ($path === '') {
    $path = '/';
}

$userTableID = isset($claims['userTableID']) ? (int)$claims['userTableID'] : 0;
$customerTableID = isset($claims['customerTableID']) && $claims['customerTableID'] !== null ? (int)$claims['customerTableID'] : 0;
$normalizedPath = trim($path, '/');
$isBusinessControlPanel = $normalizedPath === 'rsibusinesscontrolpanel' || str_starts_with($normalizedPath, 'rsibusinesscontrolpanel/');

function build_shell_tree_from_flat_rows(array $rows): array {
    $menuMap = [];
    foreach ($rows as $index => $row) {
        $code = (string)($row['menu_code'] ?? '');
        if ($code === '') {
            continue;
        }

        $menuMap[$code] = [
            'tableID' => $index + 1,
            'parentMenuTableID' => null,
            'parentMenuCode' => (string)($row['parent_menu_code'] ?? ''),
            'menuLevel' => 1,
            'menuTitle' => (string)($row['menu_name'] ?? $code),
            'menuCode' => $code,
            'menuRoute' => (string)($row['menu_route'] ?? ''),
            'menuIconPath' => '',
            'isDashboard' => false,
            'menuType' => 'menu',
            'sortOrder' => isset($row['sort_order']) ? (int)$row['sort_order'] : ($index + 1),
            'showInSidebar' => true,
            'isLandingPage' => false,
            'children' => [],
        ];
    }

    $tree = [];
    foreach ($menuMap as $code => &$node) {
        $parentCode = $node['parentMenuCode'];
        if ($parentCode !== '' && isset($menuMap[$parentCode])) {
            $node['parentMenuTableID'] = $menuMap[$parentCode]['tableID'];
            $node['menuLevel'] = ($menuMap[$parentCode]['menuLevel'] ?? 1) + 1;
            $menuMap[$parentCode]['children'][] = &$node;
        } else {
            $tree[] = &$node;
        }
    }
    unset($node);

    return array_values($tree);
}

if ($isBusinessControlPanel) {
    $menus = suite_auth_call_procedure('sp_bs_get_visible_menus', [$userTableID, '/rsibusinesscontrolpanel']);
    $tree = build_shell_tree_from_flat_rows($menus);

    respond([
        'status' => true,
        'message' => 'Shell context loaded successfully.',
        'data' => [
            'product' => [
                'tableID' => 0,
                'productCode' => 'RSIBS',
                'productName' => 'RSI Business Control Panel',
                'productDescription' => '',
                'productLogo' => '',
                'productBannerImage' => '',
                'productRoute' => '/rsibusinesscontrolpanel',
                'isPlatformOnly' => true,
                'hasAccess' => true,
                'launcherDisplayMode' => 'Visible',
                'homeRoute' => '/rsibusinesscontrolpanel/mastersetup/products-master',
            ],
            'menus' => $tree,
            'user' => [
                'userTableID' => $userTableID,
                'name' => $claims['name'] ?? '',
                'emailAddress' => $claims['emailAddress'] ?? '',
            ],
            'useLegacyMenu' => false,
        ],
    ]);
}

$products = suite_auth_call_procedure('sp_suite_get_launcher_products', [$userTableID, $customerTableID ?: null]);
$matchedProduct = null;
$bestLength = -1;
foreach ($products as $product) {
    $route = trim((string)($product['ProductRoute'] ?? ''), '/');
    if ($route === '') {
        continue;
    }
    if ($normalizedPath === $route || str_starts_with($normalizedPath, $route . '/')) {
        if (strlen($route) > $bestLength) {
            $matchedProduct = $product;
            $bestLength = strlen($route);
        }
    }
}

if ($matchedProduct === null) {
    respond([
        'status' => true,
        'message' => 'No shell product matched the requested path.',
        'data' => [
            'product' => null,
            'menus' => [],
            'user' => [
                'userTableID' => $userTableID,
                'name' => $claims['name'] ?? '',
                'emailAddress' => $claims['emailAddress'] ?? '',
            ],
            'useLegacyMenu' => true,
        ],
    ]);
}

$productCode = (string)($matchedProduct['ProductCode'] ?? '');
$menus = suite_auth_call_procedure('sp_suite_get_product_sidebar_menus', [$userTableID, $customerTableID ?: null, $productCode]);
respond([
    'status' => true,
    'message' => 'Shell context loaded successfully.',
    'data' => [
        'product' => [
            'tableID' => (int)($matchedProduct['TableID'] ?? 0),
            'productCode' => $productCode,
            'productName' => (string)($matchedProduct['ProductName'] ?? ''),
            'productDescription' => (string)($matchedProduct['ProductDescription'] ?? ''),
            'productLogo' => (string)($matchedProduct['ProductLogo'] ?? ''),
            'productBannerImage' => (string)($matchedProduct['ProductBannerImage'] ?? ''),
            'productRoute' => (string)($matchedProduct['ProductRoute'] ?? ''),
            'isPlatformOnly' => ((int)($matchedProduct['PlatformOnly'] ?? 0)) === 1,
            'hasAccess' => true,
            'launcherDisplayMode' => ((int)($matchedProduct['Dimmed'] ?? 0)) === 1 ? 'Dimmed' : 'Visible',
            'homeRoute' => (string)($matchedProduct['ProductRoute'] ?? ''),
        ],
        'menus' => $menus,
        'user' => [
            'userTableID' => $userTableID,
            'name' => $claims['name'] ?? '',
            'emailAddress' => $claims['emailAddress'] ?? '',
        ],
        'useLegacyMenu' => true,
    ],
]);

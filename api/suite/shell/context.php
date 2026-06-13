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

$products = suite_auth_call_procedure('sp_suite_get_launcher_products', [$userTableID, $customerTableID ?: null]);
$matchedProduct = null;
$normalizedPath = trim($path, '/');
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

if ($matchedProduct === null && $normalizedPath === 'rsibusinesscontrolpanel') {
    foreach ($products as $product) {
        if (strtoupper((string)($product['ProductCode'] ?? '')) === 'RSIBS') {
            $matchedProduct = $product;
            break;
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

$hasAccess = isset($matchedProduct['HasAccess']) ? (int)$matchedProduct['HasAccess'] === 1 : false;
if (!$hasAccess) {
    respond([
        'status' => false,
        'message' => 'You do not have access to this product.',
    ], 403);
}

$productTableID = (int)$matchedProduct['TableID'];
$menuRows = suite_auth_call_procedure('sp_suite_get_product_sidebar_menus', [$productTableID]);

$menuMap = [];
foreach ($menuRows as $row) {
    $id = (int)$row['TableID'];
    $menuMap[$id] = [
        'tableID' => $id,
        'parentMenuTableID' => isset($row['ParentMenuTableID']) ? (int)$row['ParentMenuTableID'] : null,
        'menuLevel' => (int)$row['MenuLevel'],
        'menuTitle' => (string)$row['MenuTitle'],
        'menuCode' => (string)$row['MenuCode'],
        'menuRoute' => (string)($row['MenuRoute'] ?? ''),
        'menuIconPath' => (string)($row['MenuIconPath'] ?? ''),
        'isDashboard' => isset($row['IsDashboard']) ? (int)$row['IsDashboard'] === 1 : false,
        'menuType' => (string)($row['MenuType'] ?? ''),
        'sortOrder' => isset($row['ResolvedSortOrder']) ? (int)$row['ResolvedSortOrder'] : (int)$row['SortOrder'],
        'showInSidebar' => isset($row['ShowInSidebar']) ? (int)$row['ShowInSidebar'] === 1 : true,
        'isLandingPage' => isset($row['IsLandingPage']) ? (int)$row['IsLandingPage'] === 1 : false,
        'children' => [],
    ];
}

$tree = [];
foreach ($menuMap as $id => &$node) {
    $parentID = $node['parentMenuTableID'];
    if ($parentID && isset($menuMap[$parentID])) {
        $menuMap[$parentID]['children'][] = &$node;
    } else {
        $tree[] = &$node;
    }
}
unset($node);

$sortNodes = function (array &$nodes) use (&$sortNodes): void {
    usort($nodes, static function (array $a, array $b): int {
        return ($a['sortOrder'] <=> $b['sortOrder']) ?: strcmp($a['menuTitle'], $b['menuTitle']);
    });
    foreach ($nodes as &$child) {
        if (!empty($child['children'])) {
            $sortNodes($child['children']);
        }
    }
};
$sortNodes($tree);

$homeRoute = (string)($matchedProduct['ProductRoute'] ?? '');
foreach ($menuRows as $row) {
    if (isset($row['IsLandingPage']) && (int)$row['IsLandingPage'] === 1 && !empty($row['MenuRoute'])) {
        $homeRoute = (string)$row['MenuRoute'];
        break;
    }
}

respond([
    'status' => true,
    'message' => 'Shell context loaded successfully.',
    'data' => [
        'product' => [
            'tableID' => $productTableID,
            'productCode' => (string)$matchedProduct['ProductCode'],
            'productName' => (string)$matchedProduct['ProductName'],
            'productDescription' => (string)($matchedProduct['ProductDescription'] ?? ''),
            'productLogo' => (string)($matchedProduct['ProductLogo'] ?? ''),
            'productBannerImage' => (string)($matchedProduct['ProductBannerImage'] ?? ''),
            'productRoute' => (string)($matchedProduct['ProductRoute'] ?? ''),
            'isPlatformOnly' => isset($matchedProduct['IsPlatformOnly']) ? (int)$matchedProduct['IsPlatformOnly'] === 1 : false,
            'hasAccess' => true,
            'launcherDisplayMode' => (string)($matchedProduct['LauncherDisplayMode'] ?? 'Visible'),
            'homeRoute' => $homeRoute,
        ],
        'menus' => array_values($tree),
        'user' => [
            'userTableID' => $userTableID,
            'name' => $claims['name'] ?? '',
            'emailAddress' => $claims['emailAddress'] ?? '',
        ],
        'useLegacyMenu' => count($menuRows) === 0,
    ],
]);

<?php
declare(strict_types=1);

require_once __DIR__ . '/../../middleware/suite_auth_middleware.php';

try {
    $claims = suite_auth_require_user();
    $userTableID = (int)($claims['userTableID'] ?? $claims['sub'] ?? 0);
    $customerTableID = isset($claims['customerTableID']) && $claims['customerTableID'] !== null
        ? (int)$claims['customerTableID']
        : null;

    if ($userTableID <= 0) {
        respond([
            'status' => false,
            'message' => 'Authenticated user could not be identified.',
        ], 401);
    }

    $rows = suite_auth_call_procedure('sp_suite_get_launcher_products', [$userTableID, $customerTableID]);

    $products = array_map(static function (array $row): array {
        return [
            'tableID' => (int)($row['TableID'] ?? 0),
            'productCode' => (string)($row['ProductCode'] ?? ''),
            'productName' => (string)($row['ProductName'] ?? ''),
            'productDescription' => (string)($row['ProductDescription'] ?? ''),
            'productLogo' => (string)($row['ProductLogo'] ?? ''),
            'productBannerImage' => (string)($row['ProductBannerImage'] ?? ''),
            'productRoute' => (string)($row['ProductRoute'] ?? ''),
            'sortOrder' => (int)($row['ResolvedSortOrder'] ?? $row['SortOrder'] ?? 0),
            'launcherDisplayMode' => (string)($row['LauncherDisplayMode'] ?? 'Visible'),
            'isPlatformOnly' => isset($row['IsPlatformOnly']) ? (int)$row['IsPlatformOnly'] === 1 : false,
            'hasAccess' => isset($row['HasAccess']) ? (int)$row['HasAccess'] === 1 : false,
        ];
    }, $rows);

    respond([
        'status' => true,
        'data' => $products,
    ]);
} catch (Throwable $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred: ' . $e->getMessage(),
    ], 500);
}

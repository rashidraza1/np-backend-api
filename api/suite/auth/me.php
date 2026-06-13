<?php
declare(strict_types=1);

require_once __DIR__ . '/../../middleware/suite_auth_middleware.php';

try {
    $claims = suite_auth_require_user();
    $userTableID = (int)($claims['userTableID'] ?? $claims['sub'] ?? 0);
    if ($userTableID <= 0) {
        respond([
            'status' => false,
            'message' => 'Authenticated user could not be identified.',
        ], 401);
    }

    $rows = suite_auth_call_procedure('sp_suite_get_user_profile', [$userTableID]);
    if (count($rows) === 0) {
        respond([
            'status' => false,
            'message' => 'User profile not found.',
        ], 404);
    }

    $row = $rows[0];
    respond([
        'status' => true,
        'data' => [
            'fullName' => (string)($row['Name'] ?? ''),
            'email' => (string)($row['EmailAddress'] ?? ''),
            'profileImage' => (string)($row['ProfileImage'] ?? ''),
            'customerTableID' => isset($row['CustomerTableID']) ? (int)$row['CustomerTableID'] : null,
            'customerName' => $row['CustomerName'] ?? null,
            'isCustomerAdmin' => isset($row['IsCustomerAdmin']) ? (int)$row['IsCustomerAdmin'] === 1 : false,
        ],
    ]);
} catch (Throwable $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred: ' . $e->getMessage(),
    ], 500);
}

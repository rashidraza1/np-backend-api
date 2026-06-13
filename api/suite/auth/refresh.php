<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/suite_auth.php';

try {
    $input = inputJson();
    $refreshToken = trim((string)($input['refreshToken'] ?? ''));
    if ($refreshToken === '') {
        respond([
            'status' => false,
            'message' => 'Refresh token is required.',
        ], 400);
    }

    $refreshTokenHash = suite_auth_hash_refresh_token($refreshToken);
    $rows = suite_auth_call_procedure('sp_suite_get_refresh_token', [$refreshTokenHash]);
    if (count($rows) === 0) {
        respond([
            'status' => false,
            'message' => 'Refresh token is invalid.',
        ], 401);
    }

    $tokenRow = $rows[0];
    if ((int)($tokenRow['IsActive'] ?? 0) !== 1 || !empty($tokenRow['RevokedDateTime'])) {
        respond([
            'status' => false,
            'message' => 'Refresh token is no longer active.',
        ], 401);
    }

    if (!empty($tokenRow['ExpiryDateTime']) && strtotime((string)$tokenRow['ExpiryDateTime']) < time()) {
        suite_auth_execute_procedure('sp_suite_revoke_refresh_token', [$refreshTokenHash, suite_auth_now()]);
        respond([
            'status' => false,
            'message' => 'Refresh token has expired.',
        ], 401);
    }

    $userProfileRows = suite_auth_call_procedure('sp_suite_get_user_profile', [(int)$tokenRow['UserTableID']]);
    if (count($userProfileRows) === 0) {
        respond([
            'status' => false,
            'message' => 'User profile not found for refresh token.',
        ], 404);
    }

    $profile = $userProfileRows[0];
    $platformRoles = suite_auth_call_procedure('sp_suite_get_user_platform_roles', [(int)$tokenRow['UserTableID']]);
    $accessToken = suite_auth_generate_access_token([
        'sub' => (string)((int)$tokenRow['UserTableID']),
        'userTableID' => (int)$tokenRow['UserTableID'],
        'emailAddress' => (string)($profile['EmailAddress'] ?? ''),
        'name' => (string)($profile['Name'] ?? ''),
        'customerTableID' => isset($profile['CustomerTableID']) ? (int)$profile['CustomerTableID'] : null,
        'isCustomerAdmin' => isset($profile['IsCustomerAdmin']) ? (int)$profile['IsCustomerAdmin'] === 1 : false,
        'hasPlatformAccess' => count($platformRoles) > 0,
    ]);

    respond([
        'status' => true,
        'message' => 'Access token refreshed successfully.',
        'token' => $accessToken,
    ]);
} catch (Throwable $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred during refresh: ' . $e->getMessage(),
    ], 500);
}

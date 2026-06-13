<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/suite_auth.php';

try {
    $input = inputJson();
    $refreshToken = trim((string)($input['refreshToken'] ?? ''));
    $token = suite_auth_read_bearer_token();
    $claims = $token !== '' ? suite_auth_validate_access_token($token) : null;
    $userTableID = is_array($claims) ? (int)($claims['userTableID'] ?? $claims['sub'] ?? 0) : 0;

    if ($refreshToken !== '') {
        suite_auth_execute_procedure('sp_suite_revoke_refresh_token', [
            suite_auth_hash_refresh_token($refreshToken),
            suite_auth_now(),
        ]);
    }

    if ($userTableID > 0) {
        suite_auth_execute_procedure('sp_suite_log_user_login', [
            $userTableID,
            null,
            suite_auth_now(),
            'Logout',
            null,
            suite_auth_ip_address(),
            suite_auth_user_agent(),
            null,
        ]);
    }

    respond([
        'status' => true,
        'message' => 'Logout successful.',
    ]);
} catch (Throwable $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred during logout: ' . $e->getMessage(),
    ], 500);
}

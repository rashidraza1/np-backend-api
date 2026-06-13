<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/suite_auth.php';

try {
    $input = inputJson();
    $emailAddress = trim((string)($input['emailAddress'] ?? $input['email'] ?? ''));
    $password = (string)($input['password'] ?? '');

    if ($emailAddress === '' || $password === '') {
        respond(['status' => false, 'message' => 'Email and password are required.'], 400);
    }

    $rows = suite_auth_call_procedure('sp_suite_get_user_for_login', [$emailAddress]);
    if (count($rows) === 0) {
        respond(['status' => false, 'message' => 'Invalid credentials, please enter the correct credentials'], 401);
    }

    $userRow = $rows[0];
    $userTableID = (int)$userRow['UserTableID'];
    $sessionID = suite_auth_session_id();
    $ipAddress = suite_auth_ip_address();
    $userAgent = suite_auth_user_agent();
    $now = suite_auth_now();
    $maxAttempts = (int)(suite_auth_get_setting('MAX_INVALID_LOGIN_ATTEMPTS', '3') ?? '3');
    if ($maxAttempts <= 0) $maxAttempts = 3;

    if ((int)$userRow['IsActive'] !== 1) {
        respond(['status' => false, 'message' => 'User account is inactive.'], 403);
    }
    if ((int)$userRow['IsLocked'] === 1) {
        respond(['status' => false, 'message' => 'Your account is locked. Please contact administrator or reset your password.'], 423);
    }

    if (!password_verify($password, (string)$userRow['LoginPassword'])) {
        suite_auth_execute_procedure('sp_suite_increment_failed_login_attempts', [$userTableID, $maxAttempts]);
        suite_auth_execute_procedure('sp_suite_log_user_login', [$userTableID, $now, null, 'Failed', 'Invalid Password', $ipAddress, $userAgent, $sessionID]);
        $latest = suite_auth_call_procedure('sp_suite_get_user_for_login', [$emailAddress]);
        $locked = count($latest) > 0 ? (int)$latest[0]['IsLocked'] === 1 : false;
        if ($locked) {
            respond(['status' => false, 'message' => 'Your account is locked after 3 invalid attempts. Please reset your password or contact administrator.'], 423);
        }
        respond(['status' => false, 'message' => 'Invalid credentials, please enter the correct credentials'], 401);
    }

    suite_auth_execute_procedure('sp_suite_reset_failed_login_attempts', [$userTableID]);

    $customerTableID = isset($userRow['CustomerTableID']) ? (int)$userRow['CustomerTableID'] : null;
    $loginUser = suite_auth_map_login_user($userRow);
    $requirePasswordChange = ((int)($userRow['IsTemporaryPassword'] ?? 0) === 1) || ((int)($userRow['ForcePasswordChange'] ?? 0) === 1);

    $accessToken = suite_auth_generate_access_token([
        'sub' => (string)$userTableID,
        'userTableID' => $userTableID,
        'emailAddress' => $loginUser['emailAddress'],
        'name' => $loginUser['name'],
        'customerTableID' => $customerTableID,
        'isCustomerAdmin' => $loginUser['isCustomerAdmin'],
        'hasPlatformAccess' => $loginUser['hasPlatformAccess'],
        'requirePasswordChange' => $requirePasswordChange,
    ]);

    $refreshToken = suite_auth_generate_refresh_token();
    $refreshTokenHash = suite_auth_hash_refresh_token($refreshToken);
    $refreshExpiry = date('Y-m-d H:i:s', time() + SUITE_REFRESH_TOKEN_TTL);

    suite_auth_execute_procedure('sp_suite_store_refresh_token', [$userTableID, $customerTableID, $refreshTokenHash, $now, $refreshExpiry, $ipAddress, $userAgent]);
    suite_auth_execute_procedure('sp_suite_update_last_login', [$userTableID, $now, $userTableID]);
    suite_auth_execute_procedure('sp_suite_log_user_login', [$userTableID, $now, null, 'Success', null, $ipAddress, $userAgent, $sessionID]);

    respond([
        'status' => true,
        'message' => 'Login successful.',
        'token' => $accessToken,
        'refreshToken' => $refreshToken,
        'requirePasswordChange' => $requirePasswordChange,
        'data' => $loginUser,
    ]);
} catch (Throwable $e) {
    respond(['status' => false, 'message' => 'An error occurred during login: ' . $e->getMessage()], 500);
}

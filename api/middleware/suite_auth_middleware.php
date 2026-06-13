<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/suite_auth.php';

function suite_auth_require_user(): array
{
    $token = suite_auth_read_bearer_token();
    if ($token === '') {
        respond([
            'status' => false,
            'message' => 'Unauthorized: Access token is required.',
        ], 401);
    }

    $claims = suite_auth_validate_access_token($token);
    if (!is_array($claims)) {
        respond([
            'status' => false,
            'message' => 'Unauthorized: Invalid or expired access token.',
        ], 401);
    }

    return $claims;
}

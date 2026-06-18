<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/suite_auth.php';

function get_bearer_token(): string
{
    $token = suite_auth_read_bearer_token();
    if ($token === '') {
        unauthorized('JWT token is missing.');
    }

    return $token;
}

function decode_jwt_or_fail(string $token): array
{
    $payload = suite_auth_validate_access_token($token);
    if (!is_array($payload)) {
        unauthorized('JWT token signature is invalid.');
    }

    if (!isset($payload['user_id']) && isset($payload['userTableID'])) {
        $payload['user_id'] = (int) $payload['userTableID'];
    }

    if (!isset($payload['user_id']) && isset($payload['sub'])) {
        $payload['user_id'] = (int) $payload['sub'];
    }

    if (!isset($payload['user_id']) || (int) $payload['user_id'] <= 0) {
        unauthorized('JWT token does not contain user_id.');
    }

    return $payload;
}
?>
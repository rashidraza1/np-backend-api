<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/jwt_helper.php';
require_once __DIR__ . '/../config/helpers.php';

function authenticate(): array {
    $headers = getallheaders();
    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';

    if (empty($authHeader) || !preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        respond([
            'status' => false,
            'message' => 'Unauthorized: No token provided'
        ], 401);
    }

    $token = $matches[1];
    $userData = JWTHelper::validate($token);

    if (!$userData) {
        respond([
            'status' => false,
            'message' => 'Unauthorized: Invalid or expired token'
        ], 401);
    }

    return $userData;
}

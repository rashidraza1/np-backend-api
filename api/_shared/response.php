<?php
declare(strict_types=1);

function json_response(int $statusCode, bool $success, string $message, mixed $data = null): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ok_response(string $message, mixed $data = null): never
{
    json_response(200, true, $message, $data);
}

function bad_request(string $message): never
{
    json_response(400, false, $message, null);
}

function unauthorized(string $message = 'Unauthorized'): never
{
    json_response(401, false, $message, null);
}

function forbidden(string $message = 'Forbidden'): never
{
    json_response(403, false, $message, null);
}

function server_error(string $message = 'Internal server error'): never
{
    json_response(500, false, $message, null);
}
?>
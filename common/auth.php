<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/functions.php';

function vms_start_session_if_needed(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function vms_base64url_decode(string $value): string
{
    $remainder = strlen($value) % 4;
    if ($remainder > 0) {
        $value .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($value, '-_', '+/')) ?: '';
}

function vms_read_bearer_token(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
    if (stripos($header, 'Bearer ') === 0) {
        return trim(substr($header, 7));
    }
    return '';
}

function vms_decode_jwt_payload(string $token): array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        vms_send_error('Invalid JWT token supplied.', 401);
    }

    [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
    $signature = vms_base64url_decode($encodedSignature);
    $signedData = $encodedHeader . '.' . $encodedPayload;
    $expected = hash_hmac('sha256', $signedData, JWT_SECRET_KEY, true);

    if (!hash_equals($expected, $signature)) {
        vms_send_error('JWT signature validation failed.', 401);
    }

    $payload = json_decode(vms_base64url_decode($encodedPayload), true);
    if (!is_array($payload)) {
        vms_send_error('Unable to decode JWT payload.', 401);
    }

    if (isset($payload['exp']) && (int) $payload['exp'] < time()) {
        vms_send_error('JWT token has expired.', 401);
    }

    return $payload;
}

function vms_get_authenticated_user_id(bool $required = true): int
{
    if (ENABLE_JWT_AUTH) {
        $token = vms_read_bearer_token();
        if ($token === '') {
            if ($required) {
                vms_send_error('Authorization token is required.', 401);
            }
            return DEFAULT_AUTH_USER_ID;
        }

        $payload = vms_decode_jwt_payload($token);
        foreach (['user_id', 'UserID', 'sub'] as $key) {
            if (isset($payload[$key]) && (int) $payload[$key] > 0) {
                return (int) $payload[$key];
            }
        }

        if ($required) {
            vms_send_error('JWT user id claim was not found.', 401);
        }

        return DEFAULT_AUTH_USER_ID;
    }

    vms_start_session_if_needed();
    $sessionValue = $_SESSION[SESSION_USER_ID_KEY] ?? DEFAULT_AUTH_USER_ID;
    $userId = (int) $sessionValue;

    if ($userId <= 0 && $required) {
        return DEFAULT_AUTH_USER_ID;
    }

    return $userId > 0 ? $userId : DEFAULT_AUTH_USER_ID;
}

function vms_get_authenticated_company_id(bool $required = true): int
{
    if (ENABLE_JWT_AUTH) {
        $token = vms_read_bearer_token();
        if ($token !== '') {
            $payload = vms_decode_jwt_payload($token);
            foreach (['company_id', 'CompanyID'] as $key) {
                if (isset($payload[$key]) && (int) $payload[$key] > 0) {
                    return (int) $payload[$key];
                }
            }
        }
        if ($required) {
            vms_send_error('Authenticated company scope is required.', 401);
        }
        return DEFAULT_COMPANY_ID;
    }

    vms_start_session_if_needed();
    $sessionValue = $_SESSION[SESSION_COMPANY_ID_KEY] ?? DEFAULT_COMPANY_ID;
    $companyId = (int) $sessionValue;
    if ($companyId <= 0 && $required) {
        vms_send_error('Authenticated company scope is required.', 401);
    }
    return $companyId > 0 ? $companyId : DEFAULT_COMPANY_ID;
}

function vms_get_authenticated_branch_id(bool $required = true): int
{
    if (ENABLE_JWT_AUTH) {
        $token = vms_read_bearer_token();
        if ($token !== '') {
            $payload = vms_decode_jwt_payload($token);
            foreach (['branch_id', 'BranchID'] as $key) {
                if (isset($payload[$key]) && (int) $payload[$key] > 0) {
                    return (int) $payload[$key];
                }
            }
        }
        if ($required) {
            vms_send_error('Authenticated branch scope is required.', 401);
        }
        return DEFAULT_BRANCH_ID;
    }

    vms_start_session_if_needed();
    $sessionValue = $_SESSION[SESSION_BRANCH_ID_KEY] ?? DEFAULT_BRANCH_ID;
    $branchId = (int) $sessionValue;
    if ($branchId <= 0 && $required) {
        vms_send_error('Authenticated branch scope is required.', 401);
    }
    return $branchId > 0 ? $branchId : DEFAULT_BRANCH_ID;
}

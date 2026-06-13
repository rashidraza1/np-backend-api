<?php
declare(strict_types=1);

require_once __DIR__ . '/../../middleware/suite_auth_middleware.php';

try {
    $claims = suite_auth_require_user();
    $input = inputJson();
    $newPassword = (string)($input['newPassword'] ?? '');
    $confirmPassword = (string)($input['confirmPassword'] ?? '');
    if (!suite_auth_is_strong_password($newPassword)) {
        respond(['status' => false, 'message' => 'Password must be at least 8 characters and include uppercase, lowercase, number, and special character.'], 400);
    }
    if ($newPassword !== $confirmPassword) {
        respond(['status' => false, 'message' => 'Passwords do not match.'], 400);
    }
    $hash = password_hash($newPassword, PASSWORD_ARGON2ID);
    suite_auth_execute_procedure('sp_suite_update_user_password', [
        (int)$claims['userTableID'],
        $hash,
    ]);
    respond(['status' => true, 'message' => 'Password updated successfully.']);
} catch (Throwable $e) {
    respond(['status' => false, 'message' => $e->getMessage()], 500);
}

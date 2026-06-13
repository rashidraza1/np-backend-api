<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/suite_auth.php';

try {
    $input = inputJson();
    $emailAddress = trim((string)($input['emailAddress'] ?? $input['email'] ?? ''));
    if ($emailAddress === '') {
        respond(['status' => false, 'message' => 'Incorrect email address entered, Please enter the correct email address'], 400);
    }

    $rows = suite_auth_call_procedure('sp_suite_get_user_for_login', [$emailAddress]);
    if (count($rows) === 0 || (int)$rows[0]['IsActive'] !== 1) {
        respond(['status' => false, 'message' => 'Incorrect email address entered, Please enter the correct email address'], 404);
    }

    $userRow = $rows[0];
    $tempPassword = suite_auth_generate_temporary_password();
    $passwordHash = password_hash($tempPassword, PASSWORD_ARGON2ID);
    suite_auth_execute_procedure('sp_suite_set_temporary_password', [
        (int)$userRow['UserTableID'],
        $passwordHash,
    ]);

    $loginUrl = (string)(suite_auth_get_setting('LOGIN_URL', '') ?? '');
    if ($loginUrl === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $loginUrl = $scheme . '://' . $host . '/admin/sign-in';
    }
    $subject = 'Congratulations, your password has been reset for RSI Business Suite access';
    $html = suite_auth_render_reset_email([
        'Name' => (string)$userRow['Name'],
        'EmailAddress' => (string)$userRow['EmailAddress'],
        'TemporaryPassword' => $tempPassword,
        'LoginUrl' => $loginUrl,
    ]);

    suite_auth_send_email((string)$userRow['EmailAddress'], (string)$userRow['Name'], $subject, $html);

    respond(['status' => true, 'message' => 'Reset password email sent successfully.']);
} catch (Throwable $e) {
    respond(['status' => false, 'message' => $e->getMessage()], 500);
}

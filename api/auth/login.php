<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/webservice_helper.php';
require_once __DIR__ . '/../config/jwt_helper.php';

try {
    $input = inputJson();

    $username = $input['username'] ?? '';
    $password = $input['password'] ?? '';

    if (empty($username) || empty($password)) {
        respond([
            'status' => false,
            'message' => 'Username and password are required'
        ], 400);
    }

    // Call Internal Webservice
    $wsResponse = WebserviceHelper::call('general', 'LoginRSIGeneralSystemUser', [
        'Email' => $username,
        'Password' => $password
    ]);

    $data = $wsResponse['data'];

    if (isset($data['status']) && $data['status'] === 'SUCCESS') {
        // Generate JWT Token
        $payload = [
            'userId' => $data['UserID'],
            'username' => $username,
            // Add other user details if available in $data
        ];

        $token = JWTHelper::generate($payload);

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['UserID'] = $data['UserID'];


        respond([
            'status' => true,
            'message' => 'Login successful',
            'token' => $token,
            'data' => [
                'username' => $username,
                'userId' => $data['UserID'],
                'userType' => $data['UserType']
            ]
        ]);
    } else {
        respond([
            'status' => false,
            'message' => $data['message'] ?? 'Invalid username or password'
        ], 401);
    }

} catch (Exception $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred during login: ' . $e->getMessage()
    ], 500);
}

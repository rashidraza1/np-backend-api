<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../middleware/auth_middleware.php';
require_once __DIR__ . '/../config/webservice_helper.php';

try {
    // Make authentication optional to prevent unauthorized redirects on public survey pages
    $headers = getallheaders();
    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    
    $userId = 0;
    if (!empty($authHeader) && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        require_once __DIR__ . '/../config/jwt_helper.php';
        $userData = JWTHelper::validate($matches[1]);
        if ($userData) {
            $userId = $userData['userId'];
        }
    }

    if ($userId > 0) {
        // Call Internal Webservice to get permissions
        $wsResponse = WebserviceHelper::call('general', 'RSIModulesWithFeaturesByUser', [
            'UserID' => $userId
        ]);

        $data = $wsResponse['data'];

        if (isset($data['status']) && $data['status'] === 'SUCCESS') {
            respond([
                'status' => true,
                'data' => $data['data']['RecordListing'] ?? []
            ]);
        } else {
            respond([
                'status' => false,
                'message' => 'Failed to fetch permissions'
            ], 500);
        }
    } else {
        // Return empty permissions for unauthenticated users instead of 401
        respond([
            'status' => true,
            'data' => []
        ]);
    }

} catch (Exception $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred: ' . $e->getMessage()
    ], 500);
}

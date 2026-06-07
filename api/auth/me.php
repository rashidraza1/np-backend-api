<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../middleware/auth_middleware.php';
require_once __DIR__ . '/../config/webservice_helper.php';

try {
    $userData = authenticate(); // Validate JWT
    
    $userId = $userData['userId'];

    // Call Internal Webservice to get full user details
    $wsResponse = WebserviceHelper::call('general', 'RSIGeneralSystemUsers', [
        'TableID' => $userId
    ]);

    $data = $wsResponse['data'];

    if (isset($data['status']) && $data['status'] === 'SUCCESS' && !empty($data['data']['RecordListing'])) {
        $user = $data['data']['RecordListing'][0];
        respond([
            'status' => true,
            'data' => [
                'fullName' => $user['FullNameEnglish'] ?? $user['FullNameArabic'] ?? 'User',
                'email' => $user['Email'] ?? '',
                'profileImage' => $user['ProfileImage'] ?? ''
            ]
        ]);
    } else {
        respond([
            'status' => false,
            'message' => 'User not found'
        ], 404);
    }

} catch (Exception $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred: ' . $e->getMessage()
    ], 500);
}

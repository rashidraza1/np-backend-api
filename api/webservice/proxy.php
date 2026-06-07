<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/webservice_helper.php';
require_once __DIR__ . '/../middleware/auth_middleware.php';

// Authenticate the request
authenticate();

// Get input data
$input = json_decode(file_get_contents('php://input'), true) ?? [];

$class = $input['class'] ?? $_GET['class'] ?? '';
$action = $input['action'] ?? $_GET['action'] ?? '';
$params = $input['params'] ?? $input;

// Remove class and action from params if they were passed in the body
unset($params['class'], $params['action']);

if (empty($class) || empty($action)) {
    respond([
        'status' => false,
        'message' => 'Missing class or action'
    ], 400);
}

try {
    $response = WebserviceHelper::call($class, $action, $params);
    respond($response['data'], $response['status_code']);
} catch (Exception $e) {
    respond([
        'status' => false,
        'message' => $e->getMessage()
    ], 500);
}

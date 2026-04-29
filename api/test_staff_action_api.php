<?php
$apiUrl = 'http://localhost/np-api/api/staff_action_api.php';

// Test POST
$postData = [
    'KioskID' => 1,
    'StaffID' => 1,
    'LogType' => '1',
    'Details' => 'Initial Test Login'
];

$ch = curl_init($apiUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postData));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
$postResponse = curl_exec($ch);
curl_close($ch);

echo "POST Response:\n" . $postResponse . "\n\n";

// Test GET
$getResponse = file_get_contents($apiUrl);
echo "GET Response:\n" . $getResponse . "\n";

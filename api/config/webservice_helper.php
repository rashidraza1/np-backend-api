<?php
declare(strict_types=1);

require_once __DIR__ . '/constants.php';

class WebserviceHelper
{
    public static function call(string $class, string $action, array $body = []): array
    {
        $queryParams = http_build_query([
            'class' => $class,
            'action' => $action,
            'WebServiceUserName' => WS_USERNAME,
            'Password' => WS_PASSWORD
        ]);

        $url = WS_BASE_URL . $queryParams;
        $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE);

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Content-Length: ' . strlen($jsonBody)
            ],
            CURLOPT_TIMEOUT => 30
        ]);

        $response = curl_exec($ch);

        $error = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($error) {
            throw new Exception("Webservice Connection Error: " . $error);
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Webservice Response Error: Invalid JSON");
        }

        return [
            'status_code' => $httpCode,
            'data' => $data
        ];
    }
}

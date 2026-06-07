<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/bootstrap.php';

function campaign_load_sms_settings(PDO $db): array {
    $row = $db->query('SELECT * FROM tblsurvey_campaign_sms_settings WHERE is_active = 1 ORDER BY id DESC LIMIT 1')->fetch();
    if (!$row) return ['mode' => 'simulation', 'sender_id' => 'SURVEY'];
    $row['api_token'] = campaign_decrypt($row['api_token_enc'] ?? '');
    $row['basic_password'] = campaign_decrypt($row['basic_password_enc'] ?? '');
    return $row;
}

function campaign_sms_render_template(string $template, string $mobile, string $message, string $senderId): string {
    return str_replace(['{Mobile}', '{Message}', '{SenderID}'], [$mobile, $message, $senderId], $template);
}

function campaign_send_sms(PDO $db, string $mobile, string $message): array {
    $settings = campaign_load_sms_settings($db);
    if (($settings['mode'] ?? 'simulation') !== 'live') {
        return ['success' => true, 'status' => 'simulated', 'message' => 'SMS simulated successfully.'];
    }
    $url = (string)($settings['api_url'] ?? '');
    if ($url === '') return ['success' => false, 'status' => 'failed', 'message' => 'SMS API URL is not configured.'];

    $method = strtoupper((string)($settings['api_method'] ?? 'POST'));
    $senderId = (string)($settings['sender_id'] ?? 'SURVEY');
    $body = campaign_sms_render_template((string)($settings['request_template'] ?? ''), $mobile, $message, $senderId);
    $headers = ['Content-Type: application/json'];
    if (($settings['auth_type'] ?? '') === 'bearer') $headers[] = 'Authorization: Bearer ' . ($settings['api_token'] ?? '');
    if (($settings['auth_type'] ?? '') === 'custom_header') $headers[] = ($settings['api_key_name'] ?: 'Authorization') . ': ' . ($settings['api_token'] ?? '');

    $ch = curl_init();
    if ($method === 'GET') {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query(['to' => $mobile, 'message' => $message, 'sender' => $senderId]);
    } else {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
    if (($settings['auth_type'] ?? '') === 'basic') curl_setopt($ch, CURLOPT_USERPWD, ($settings['basic_username'] ?? '') . ':' . ($settings['basic_password'] ?? ''));
    $response = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ok = $response !== false && $code >= 200 && $code < 300;
    return ['success' => $ok, 'status' => $ok ? 'sent' : 'failed', 'message' => $ok ? 'SMS sent.' : ($err ?: 'SMS API failed.'), 'provider_response' => (string)$response, 'http_code' => $code];
}

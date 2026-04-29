<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

// Simple encryption key - In a real app, this should be in an environment variable
define('ENCRYPTION_KEY', 'rsi-np-secret-key-2026');
define('ENCRYPTION_IV', '1234567890123456');

function encryptValue($value) {
    if (empty($value)) return $value;
    return openssl_encrypt($value, 'AES-256-CBC', ENCRYPTION_KEY, 0, ENCRYPTION_IV);
}

function decryptValue($value) {
    if (empty($value)) return $value;
    return openssl_decrypt($value, 'AES-256-CBC', ENCRYPTION_KEY, 0, ENCRYPTION_IV);
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        $kioskId = $_GET['KioskID'] ?? null;

        // 1. Fetch form structure
        $masterQuery = "SELECT m.*, v.option_value, v.option_label 
                        FROM ps_config_master m 
                        LEFT JOIN ps_config_values v ON m.id = v.master_id 
                        WHERE m.is_active = 1 
                        ORDER BY m.section_key, m.sort_order";
        $stmt = $pdo->query($masterQuery);
        $rawData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $formStructure = [];
        foreach ($rawData as $row) {
            $section = $row['section_key'];
            $field = $row['field_key'];

            if (!isset($formStructure[$section])) {
                $formStructure[$section] = [];
            }

            if (!isset($formStructure[$section][$field])) {
                $formStructure[$section][$field] = [
                    'id' => $row['id'],
                    'label' => $row['label'],
                    'type' => $row['input_type'],
                    'value' => '', // Default
                    'options' => []
                ];
            }

            if ($row['option_value'] !== null) {
                $formStructure[$section][$field]['options'][] = [
                    'value' => $row['option_value'],
                    'label' => $row['option_label']
                ];
            }
        }

        // 2. Fetch saved values
        $settingsQuery = "SELECT section_key, field_key, field_value FROM ps_config_settings WHERE kiosk_id IS NULL OR kiosk_id = :kioskId";
        $stmtSettings = $pdo->prepare($settingsQuery);
        $stmtSettings->execute([':kioskId' => $kioskId]);
        $settings = $stmtSettings->fetchAll(PDO::FETCH_ASSOC);

        foreach ($settings as $set) {
            $section = $set['section_key'];
            $field = $set['field_key'];
            $val = $set['field_value'];

            if (isset($formStructure[$section][$field])) {
                // Decrypt if it's a password field
                if ($formStructure[$section][$field]['type'] === 'password') {
                    $val = decryptValue($val);
                }
                $formStructure[$section][$field]['value'] = $val;
            }
        }

        // 3. Fetch Email Logs (Limit to 50)
        $logsStmt = $pdo->query("SELECT * FROM ps_email_logs ORDER BY created_at DESC LIMIT 50");
        $logs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'status' => 'SUCCESS',
            'data' => [
                'sections' => $formStructure,
                'logs' => $logs
            ]
        ]);

    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $kioskId = $input['KioskID'] ?? null;
        $configs = $input['configs'] ?? []; // Expected format: { "SMTP": { "host": "...", "port": "..." }, ... }

        if (empty($configs)) {
            throw new Exception("No configuration data provided.");
        }

        $pdo->beginTransaction();

        $upsertQuery = "INSERT INTO ps_config_settings (section_key, field_key, field_value, kiosk_id) 
                        VALUES (:section, :field, :value, :kioskId) 
                        ON DUPLICATE KEY UPDATE field_value = VALUES(field_value)";
        $stmtUpsert = $pdo->prepare($upsertQuery);

        // Fetch master fields for validation and encryption check
        $masterFieldsStmt = $pdo->query("SELECT section_key, field_key, input_type FROM ps_config_master WHERE is_active = 1");
        $masterFieldsRaw = $masterFieldsStmt->fetchAll(PDO::FETCH_ASSOC);
        $masterFields = [];
        foreach ($masterFieldsRaw as $mf) {
            $masterFields[$mf['section_key']][$mf['field_key']] = $mf['input_type'];
        }

        foreach ($configs as $section => $fields) {
            if (!isset($masterFields[$section])) continue;

            foreach ($fields as $fieldKey => $value) {
                if (!isset($masterFields[$section][$fieldKey])) continue;

                $type = $masterFields[$section][$fieldKey];

                // Encryption for passwords
                if ($type === 'password' && !empty($value)) {
                    $value = encryptValue($value);
                }

                $stmtUpsert->execute([
                    ':section' => $section,
                    ':field' => $fieldKey,
                    ':value' => (string)$value,
                    ':kioskId' => $kioskId
                ]);
            }
        }

        $pdo->commit();

        echo json_encode([
            'status' => 'SUCCESS',
            'message' => 'Configurations saved successfully.'
        ]);

    } else {
        http_response_code(405);
        echo json_encode(['status' => 'ERROR', 'message' => 'Method not allowed']);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode([
        'status' => 'ERROR',
        'message' => $e->getMessage()
    ]);
}

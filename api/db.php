<?php
/*
 * Update only these values for your server.
 * Keep this file outside public web root if your framework allows it.
 */
$DB_HOST = 'localhost';
$DB_NAME = 'rsi_national_paint';
$DB_USER = 'root';
$DB_PASS = '';
$DB_CHARSET = 'utf8';

$options = array(
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
);

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset={$DB_CHARSET}",
        $DB_USER,
        $DB_PASS,
        $options
    );
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array(
        'success' => false,
        'message' => 'Database connection failed. Please check api/db.php connection details.',
        'error' => $e->getMessage()
    ));
    exit;
}

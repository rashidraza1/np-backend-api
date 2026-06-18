<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_OFF);

function db_connection(): mysqli
{
    $host = getenv('DB_HOST') ?: 'localhost';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASSWORD') ?: '';
    $name = getenv('DB_NAME') ?: 'rsi_business_suite';
    $port = (int) (getenv('DB_PORT') ?: '3306');

    $db = new mysqli($host, $user, $pass, $name, $port);
    if ($db->connect_errno) {
        server_error('Database connection failed.');
    }

    $db->set_charset('utf8mb4');
    return $db;
}

function map_db_error_message(string $message): string
{
    $normalized = strtolower($message);

    if (str_contains($normalized, 'uq_bs_product_master_product_code') || (str_contains($normalized, 'duplicate entry') && str_contains($normalized, 'product_code'))) {
        return 'Product Code already exists. Please enter a different Product Code.';
    }

    if (str_contains($normalized, 'duplicate entry')) {
        return 'A duplicate record already exists. Please review the entered values.';
    }

    if (str_contains($normalized, 'foreign key constraint fails')) {
        return 'This record cannot be deleted because it is linked with other records.';
    }

    if (str_contains($normalized, 'cannot be null')) {
        return 'A required value is missing. Please review the form and try again.';
    }

    return 'A database error occurred. Please try again.';
}

function consume_all_results(mysqli $db): void
{
    while ($db->more_results()) {
        $db->next_result();
        $result = $db->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    }
}

function call_sp_single(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        server_error('Failed to prepare stored procedure call.');
    }

    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }

    if (!$stmt->execute()) {
        $message = $stmt->error ?: 'Stored procedure execution failed.';
        $stmt->close();
        server_error(map_db_error_message($message));
    }

    $rows = [];
    $result = $stmt->get_result();
    if ($result instanceof mysqli_result) {
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
    }
    $stmt->close();
    consume_all_results($db);

    return $rows;
}

function call_sp_multi(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        server_error('Failed to prepare stored procedure call.');
    }

    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }

    if (!$stmt->execute()) {
        $message = $stmt->error ?: 'Stored procedure execution failed.';
        $stmt->close();
        server_error(map_db_error_message($message));
    }

    $resultSets = [];
    do {
        $result = $stmt->get_result();
        if ($result instanceof mysqli_result) {
            $resultSets[] = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        }
    } while ($stmt->more_results() && $stmt->next_result());

    $stmt->close();
    consume_all_results($db);

    return $resultSets;
}
?>
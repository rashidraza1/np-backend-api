<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/constants.php';

function vms_get_db_connection(): mysqli
{


    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $connection = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, DB_PORT);
    $connection->set_charset('utf8mb4');
    $connection->query("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");

    return $connection;
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();

    if ($action !== 'list') {
        vms_send_error('Unsupported action supplied.', 400);
    }

    $statement = $db->prepare('SELECT TableID, CompanyCode, CompanyNameEnglish, CompanyNameArabic, IsActive FROM vms_companies WHERE IsActive = 1 ORDER BY CompanyNameEnglish ASC, TableID ASC');
    $statement->execute();
    $result = $statement->get_result();
    $rows = $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $statement->close();

    vms_send_success($rows, 'Company options loaded successfully.', ['totalCount' => count($rows)]);
});

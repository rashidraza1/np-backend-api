<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $search = vms_read_string($_GET, 'search', '');

    if ($search !== '') {
        $like = '%' . $search . '%';
        $rows = vms_exec_procedure(
            $db,
            'SELECT TableID, CompanyNameEnglish FROM vms_companies WHERE IsActive = 1 AND CompanyNameEnglish LIKE ? ORDER BY CompanyNameEnglish ASC',
            's',
            [$like]
        );
    } else {
        $rows = vms_exec_procedure(
            $db,
            'SELECT TableID, CompanyNameEnglish FROM vms_companies WHERE IsActive = 1 ORDER BY CompanyNameEnglish ASC'
        );
    }

    vms_send_success($rows, 'Companies loaded successfully.');
});

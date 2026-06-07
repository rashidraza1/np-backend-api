<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $companyIdRaw = $_GET['companyId'] ?? 'all';
    $companyId = $companyIdRaw === 'all' ? 0 : (int) $companyIdRaw;

    if ($companyId > 0) {
        $rows = vms_exec_procedure($db, 'SELECT TableID, BranchNameEnglish FROM vms_branches WHERE CompanyID = ? AND IsActive = 1 ORDER BY BranchNameEnglish ASC', 'i', [$companyId]);
    } else {
        $rows = vms_exec_procedure($db, 'SELECT TableID, BranchNameEnglish FROM vms_branches WHERE IsActive = 1 ORDER BY BranchNameEnglish ASC');
    }
    vms_send_success($rows, 'Branches loaded successfully.');
});

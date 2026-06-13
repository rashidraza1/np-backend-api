<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $fallbackCompanyId = vms_get_authenticated_company_id(true);
    $companyIdRaw = trim((string) ($_GET['companyId'] ?? ''));
    $companyId = $companyIdRaw !== '' && strtolower($companyIdRaw) !== 'all' ? (int) $companyIdRaw : $fallbackCompanyId;
    $branchId = vms_get_authenticated_branch_id(true);
    $search = vms_read_string($_GET, 'search', '');
    $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_receptionist_hosts(?, ?, ?)', 'iis', [$companyId, $branchId, $search]);
    vms_send_success($rows, 'Hosts loaded successfully.');
});

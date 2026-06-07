<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $companyId = vms_get_authenticated_company_id(true);
    $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_receptionist_visitor_categories(?)', 'i', [$companyId]);
    vms_send_success($rows, 'Visitor categories loaded successfully.');
});

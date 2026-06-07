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

    $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_companies()');
    vms_send_success($rows, 'Company options loaded successfully.');
});

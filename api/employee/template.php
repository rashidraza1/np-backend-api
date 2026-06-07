<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/functions.php';

vms_handle_preflight();

action();

function action(): void
{
    $action = strtolower(trim((string) ($_GET['action'] ?? 'download')));
    if ($action !== 'download') {
        vms_send_error('Unsupported action supplied.', 400);
    }

    vms_send_download(EMPLOYEE_TEMPLATE_PATH, 'employee_upload_template.xlsx');
}

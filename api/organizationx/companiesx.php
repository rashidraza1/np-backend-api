<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();

    switch ($action) {
        case 'list':
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_companies_list(?, ?)',
                'ss',
                [
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'status', 'all'),
                ]
            );
            vms_send_success($rows, 'Companies loaded successfully.');
            break;

        case 'get':
            $tableId = vms_require_table_id($_GET);
            $rows = vms_exec_procedure($db, 'CALL sp_vms_company_get(?)', 'i', [$tableId]);
            vms_send_success($rows, 'Company loaded successfully.');
            break;

        case 'save':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_company_save(?, ?, ?, ?, ?, ?, ?)',
                'issssii',
                [
                    vms_read_int($request, 'TableID'),
                    vms_read_string($request, 'CompanyCode'),
                    vms_read_string($request, 'CompanyNameEnglish'),
                    vms_read_string($request, 'CompanyNameArabic'),
                    vms_read_string($request, 'Description'),
                    vms_read_bool_int($request, 'IsActive', 1),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Company saved successfully.');
            break;

        case 'toggle_status':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_company_toggle_status(?, ?, ?)',
                'iii',
                [
                    vms_require_table_id($request),
                    vms_read_bool_int($request, 'IsActive', 1),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Company status updated successfully.');
            break;

        case 'delete':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_company_delete(?, ?)',
                'ii',
                [
                    vms_require_table_id($request),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Company deleted successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

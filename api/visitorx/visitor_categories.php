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
            $companyId = vms_read_string($_GET, 'companyId', 'all');
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_visitor_categories_list(?, ?, ?)',
                'ssi',
                [
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'status', 'all'),
                    $companyId === 'all' ? 0 : (int) $companyId,
                ]
            );
            vms_send_success($rows, 'Visitor categories loaded successfully.');
            break;

        case 'get':
            $rows = vms_exec_procedure($db, 'CALL sp_vms_visitor_category_get(?)', 'i', [vms_require_table_id($_GET)]);
            vms_send_success($rows, 'Visitor category loaded successfully.');
            break;

        case 'save':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_visitor_category_save(?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiissssii',
                [
                    vms_read_int($request, 'TableID'),
                    vms_read_int($request, 'CompanyID'),
                    vms_read_bool_int($request, 'IsForAllCompanies', 0),
                    vms_read_string($request, 'VisitorCategoryCode'),
                    vms_read_string($request, 'VisitorCategoryNameEnglish'),
                    vms_read_string($request, 'VisitorCategoryNameArabic'),
                    vms_read_string($request, 'Description'),
                    vms_read_bool_int($request, 'IsActive', 1),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Visitor category saved successfully.');
            break;

        case 'toggle_status':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_visitor_category_toggle_status(?, ?, ?)',
                'iii',
                [
                    vms_require_table_id($request),
                    vms_read_bool_int($request, 'IsActive', 1),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Visitor category status updated successfully.');
            break;

        case 'delete':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_visitor_category_delete(?, ?)',
                'ii',
                [
                    vms_require_table_id($request),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Visitor category deleted successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

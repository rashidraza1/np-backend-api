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
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $sortKey = vms_allowed_sort_key(vms_read_string($_GET, 'sortKey', 'company'), ['code', 'company', 'nameEn', 'status'], 'company');
            $sortDir = vms_allowed_sort_dir(vms_read_string($_GET, 'sortDir', 'asc'));

            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_departments_list(?, ?, ?, ?, ?, ?, ?)',
                'ssiisss',
                [
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'status', 'all'),
                    vms_read_string($_GET, 'companyId', 'all'),
                    $page,
                    $pageSize,
                    $sortKey,
                    $sortDir,
                ]
            );

            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Departments loaded successfully.', [
                'page' => $page,
                'pageSize' => $pageSize,
                'totalCount' => $totalCount,
            ]);
            break;

        case 'save':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_department_save(?, ?, ?, ?, ?, ?, ?, ?)',
                'iissssii',
                [
                    vms_read_int($request, 'TableID'),
                    vms_read_int($request, 'CompanyID'),
                    vms_read_string($request, 'DepartmentCode'),
                    vms_read_string($request, 'DepartmentNameEnglish'),
                    vms_read_string($request, 'DepartmentNameArabic'),
                    vms_read_string($request, 'Description'),
                    vms_read_bool_int($request, 'IsActive', 1),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Department saved successfully.');
            break;

        case 'delete':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure($db, 'CALL sp_vms_department_delete(?, ?)', 'ii', [vms_require_table_id($request), $userId]);
            vms_send_success($rows, 'Department deleted successfully.');
            break;

        case 'toggle_status':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_department_toggle_status(?, ?, ?)',
                'iii',
                [vms_require_table_id($request), vms_read_bool_int($request, 'IsActive', 1), $userId]
            );
            vms_send_success($rows, 'Department status updated successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

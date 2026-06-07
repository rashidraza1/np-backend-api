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
            $sortKey = vms_allowed_sort_key(vms_read_string($_GET, 'sortKey', 'nameEn'), ['code', 'company', 'nameEn', 'status'], 'nameEn');
            $sortDir = vms_allowed_sort_dir(vms_read_string($_GET, 'sortDir', 'asc'));
            $companyIdRaw = vms_read_string($_GET, 'companyId', 'all');
            $companyId = $companyIdRaw === 'all' ? 0 : (int) $companyIdRaw;

            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_visitor_categories_list(?, ?, ?, ?, ?, ?, ?)',
                'ssiiiss',
                [
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'status', 'all'),
                    $companyId,
                    $page,
                    $pageSize,
                    $sortKey,
                    $sortDir,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Visitor categories loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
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
                [vms_require_table_id($request), vms_read_bool_int($request, 'IsActive', 1), $userId]
            );
            vms_send_success($rows, 'Visitor category status updated successfully.');
            break;

        case 'delete':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure($db, 'CALL sp_vms_visitor_category_delete(?, ?)', 'ii', [vms_require_table_id($request), $userId]);
            vms_send_success($rows, 'Visitor category deleted successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $companyId = vms_get_authenticated_company_id(true);
    $branchId = vms_get_authenticated_branch_id(true);

    switch ($action) {
        case 'server_time':
            $rows = [[
                'ServerDate' => date('Y-m-d'),
                'ServerTime' => date('H:i'),
                'ServerDateTime' => date('Y-m-d H:i:s'),
            ]];
            vms_send_success($rows, 'Server time loaded successfully.');
            break;

        case 'counts':
            $tabKey = vms_read_string($_GET, 'tabKey', 'visitor-flow');
            $rows = vms_exec_procedure($db, 'CALL sp_vms_receptionist_dashboard_counts(?, ?, ?)', 'iis', [$companyId, $branchId, $tabKey]);
            vms_send_success($rows, 'Dashboard counts loaded successfully.');
            break;

        case 'visitor_flow_list':
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visitor_flow_list(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iissssssii',
                [
                    $companyId,
                    $branchId,
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'employeeSearch'),
                    vms_read_string($_GET, 'departmentName'),
                    vms_read_string($_GET, 'approvalStatus'),
                    vms_read_string($_GET, 'visitStatus'),
                    vms_read_string($_GET, 'movementStatus'),
                    $page,
                    $pageSize,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Visitor flow loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
            break;

        case 'approval_list':
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_approval_list(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iissssssii',
                [
                    $companyId,
                    $branchId,
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'employeeSearch'),
                    vms_read_string($_GET, 'departmentName'),
                    vms_read_string($_GET, 'approvalStatus'),
                    vms_read_string($_GET, 'visitStatus'),
                    vms_read_string($_GET, 'visitorCategory'),
                    $page,
                    $pageSize,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Approvals loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
            break;

        case 'check_list':
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_checkin_checkout_list(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iissssssii',
                [
                    $companyId,
                    $branchId,
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'employeeSearch'),
                    vms_read_string($_GET, 'departmentName'),
                    vms_read_string($_GET, 'approvalStatus'),
                    vms_read_string($_GET, 'visitStatus'),
                    vms_read_string($_GET, 'visitorCategory'),
                    $page,
                    $pageSize,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Check-in/check-out list loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
            break;

        case 'badges_list':
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_badges_list(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iissssssii',
                [
                    $companyId,
                    $branchId,
                    vms_read_string($_GET, 'search'),
                    vms_read_string($_GET, 'employeeSearch'),
                    vms_read_string($_GET, 'departmentName'),
                    vms_read_string($_GET, 'badgeStatus'),
                    vms_read_string($_GET, 'visitStatus'),
                    vms_read_string($_GET, 'visitorCategory'),
                    $page,
                    $pageSize,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Badges loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
            break;

        case 'invitations_list':
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_invitations_list(?, ?, ?, ?, ?)',
                'iisii',
                [
                    $companyId,
                    $branchId,
                    vms_read_string($_GET, 'search'),
                    $page,
                    $pageSize,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Invitations loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
            break;

        case 'visit_details':
            $visitId = vms_read_int($_GET, 'visitId');
            $rows = vms_exec_procedure($db, 'CALL sp_vms_receptionist_visit_details(?, ?, ?)', 'iii', [$visitId, $companyId, $branchId]);
            vms_send_success($rows, 'Visit details loaded successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

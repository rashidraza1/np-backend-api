<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

function receptionist_user_name(array $request): string
{
    return vms_read_string($request, 'UserName', 'Reception Desk');
}
function receptionist_user_code(array $request): string
{
    return vms_read_string($request, 'UserCode', 'REC-001');
}
function receptionist_user_department(array $request): string
{
    return vms_read_string($request, 'UserDepartment', 'Reception');
}

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();
    $companyId = vms_get_authenticated_company_id(true);
    $branchId = vms_get_authenticated_branch_id(true);
    $userId = vms_get_authenticated_user_id(true);

    switch ($action) {
        case 'save_registration':
        case 'save_invitation':
            $visitSource = $action === 'save_invitation' ? 'Invitation' : 'Walk-In';
            $visitRows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visit_save(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiiiiissssdissssis',
                [
                    vms_read_int($request, 'TableID'),
                    $companyId,
                    $branchId,
                    vms_read_int($request, 'VisitorID'),
                    vms_read_int($request, 'EmployeeID'),
                    vms_read_int($request, 'DepartmentID'),
                    vms_read_int($request, 'VisitPurposeID'),
                    $visitSource,
                    vms_read_string($request, 'VisitDate'),
                    vms_read_string($request, 'VisitTime'),
                    vms_read_string($request, 'VisitDateTime'),
                    (float) (vms_read_string($request, 'ExpectedVisitDurationInHrs', '0')),
                    vms_read_int($request, 'NumberOfVisitors', 1),
                    vms_read_string($request, 'ApprovalRule'),
                    vms_read_string($request, 'BadgeRequirement'),
                    vms_read_string($request, 'VehicleEntering'),
                    vms_read_string($request, 'ReceptionNotes'),
                    $userId,
                    vms_read_string($request, 'CurrentVisitStatus', ''),
                ]
            );

            $visitId = !empty($visitRows) ? (int) ($visitRows[0]['TableID'] ?? 0) : 0;
            if ($visitId > 0 && strtoupper(vms_read_string($request, 'VehicleEntering', 'No')) === 'YES') {
                vms_exec_procedure(
                    $db,
                    'CALL sp_vms_receptionist_vehicle_save(?, ?, ?, ?, ?, ?)',
                    'iiissi',
                    [
                        $visitId,
                        $companyId,
                        $branchId,
                        vms_read_string($request, 'VehicleCity'),
                        vms_read_string($request, 'VehiclePlateNo'),
                        $userId,
                    ]
                );
            }

            if ($action === 'save_invitation' && $visitId > 0) {
                $channels = trim(vms_read_string($request, 'Channels', 'SMS + Email'));
                $channelLabel = $channels !== '' ? $channels : 'SMS + Email';
                vms_exec_procedure(
                    $db,
                    'CALL sp_vms_receptionist_invitation_send(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'iiissssssiss',
                    [
                        $visitId,
                        $companyId,
                        $branchId,
                        vms_read_string($request, 'SMSMobileNo'),
                        vms_read_string($request, 'EmailAddress'),
                        $channelLabel,
                        vms_read_string($request, 'QRCodeValue'),
                        vms_read_string($request, 'QRCodeFileName'),
                        vms_read_string($request, 'QRCodeFilePath'),
                        $userId,
                        receptionist_user_name($request),
                        vms_read_string($request, 'Remarks'),
                    ]
                );
            }

            vms_send_success($visitRows, $action === 'save_invitation' ? 'Invitation saved successfully.' : 'Registration saved successfully.');
            break;

        case 'approval_action':
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_approval_action(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiississss',
                [
                    vms_read_int($request, 'ApprovalID'),
                    $companyId,
                    $branchId,
                    vms_read_string($request, 'ApprovalStatus'),
                    vms_read_string($request, 'Remarks'),
                    $userId,
                    receptionist_user_name($request),
                    receptionist_user_code($request),
                    receptionist_user_department($request),
                    vms_read_string($request, 'VisitStatus'),
                ]
            );
            vms_send_success($rows, 'Approval action completed successfully.');
            break;

        case 'checkin':
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_checkin(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiisssissss',
                [
                    vms_read_int($request, 'VisitID'),
                    $companyId,
                    $branchId,
                    vms_read_string($request, 'BadgeNo'),
                    vms_read_string($request, 'ActionSource', 'Manual'),
                    vms_read_string($request, 'ScanValue'),
                    $userId,
                    receptionist_user_name($request),
                    receptionist_user_code($request),
                    receptionist_user_department($request),
                    vms_read_string($request, 'Remarks'),
                ]
            );
            vms_send_success($rows, 'Visitor checked in successfully.');
            break;

        case 'checkout':
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_checkout(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiisissss',
                [
                    vms_read_int($request, 'VisitID'),
                    $companyId,
                    $branchId,
                    vms_read_string($request, 'ActionSource', 'Manual'),
                    vms_read_string($request, 'ScanValue'),
                    $userId,
                    receptionist_user_name($request),
                    receptionist_user_code($request),
                    receptionist_user_department($request),
                    vms_read_string($request, 'Remarks'),
                ]
            );
            vms_send_success($rows, 'Visitor checked out successfully.');
            break;

        case 'badge_action':
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_badge_action(?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiisissss',
                [
                    vms_read_int($request, 'VisitID'),
                    $companyId,
                    $branchId,
                    vms_read_string($request, 'ActionType'),
                    $userId,
                    receptionist_user_name($request),
                    receptionist_user_code($request),
                    receptionist_user_department($request),
                    vms_read_string($request, 'Remarks'),
                ]
            );
            vms_send_success($rows, 'Badge action completed successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

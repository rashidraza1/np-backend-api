<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

function security_user_name(array $request): string
{
    return vms_read_string($request, 'UserName', 'Security Desk');
}

function security_user_code(array $request): string
{
    return vms_read_string($request, 'UserCode', 'SEC-001');
}

function security_payload_message(array $row, string $fallback): string
{
    $message = trim((string) ($row['MessageText'] ?? ''));
    return $message !== '' ? $message : $fallback;
}

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();

    $companyId = vms_get_authenticated_company_id(true);
    $branchId = vms_get_authenticated_branch_id(true);
    $userId = vms_get_authenticated_user_id(true);

    switch ($action) {
        case 'scan_qr':
            $qrCodeValue = vms_read_string($request, 'QRCodeValue');
            if ($qrCodeValue === '') {
                vms_send_error('QR code value is required.');
            }

            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_security_process_attendance_qr(?, ?, ?, ?, ?, ?)',
                'iissis',
                [
                    $companyId,
                    $branchId,
                    $qrCodeValue,
                    security_user_name($request),
                    $userId,
                    security_user_code($request),
                ]
            );

            if (empty($rows)) {
                vms_send_success([], 'No gate pass found for the scanned QR code.');
            }

            $first = $rows[0];
            $status = strtolower(trim((string) ($first['AttendanceStatus'] ?? 'notfound')));

            if ($status === 'success') {
                vms_send_success($rows, security_payload_message($first, 'Attendance processed successfully.'));
            }

            if ($status === 'invalid') {
                vms_send_success($rows, security_payload_message($first, 'Gate pass is not valid for today.'));
            }

            vms_send_success($rows, security_payload_message($first, 'No gate pass found for the scanned QR code.'));
            break;

        case 'search_mobile':
            $mobileNo = preg_replace('/\D+/', '', vms_read_string($request, 'MobileNo'));
            if ($mobileNo === '') {
                vms_send_error('Mobile number is required.');
            }

            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_security_process_attendance_mobile(?, ?, ?, ?, ?, ?)',
                'iissis',
                [
                    $companyId,
                    $branchId,
                    $mobileNo,
                    security_user_name($request),
                    $userId,
                    security_user_code($request),
                ]
            );

            if (empty($rows)) {
                vms_send_success([], 'No visitor found for the entered mobile number.');
            }

            $first = $rows[0];
            $status = strtolower(trim((string) ($first['AttendanceStatus'] ?? 'notfound')));

            if ($status === 'success') {
                vms_send_success($rows, security_payload_message($first, 'Attendance processed successfully.'));
            }

            if ($status === 'invalid') {
                vms_send_success($rows, security_payload_message($first, 'Gate pass is not valid for today.'));
            }

            vms_send_success($rows, security_payload_message($first, 'No visitor found for the entered mobile number.'));
            break;

        default:
            vms_send_error('Invalid action supplied.', 400);
    }
});

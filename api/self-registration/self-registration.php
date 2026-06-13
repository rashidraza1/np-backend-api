<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
if (file_exists(__DIR__ . '/../../common/vms_mail_helper.php')) {
    require_once __DIR__ . '/../../common/vms_mail_helper.php';
}

vms_handle_preflight();

function self_registration_company_id_from_request(array $request): int
{
    $companyId = vms_read_int($_GET, 'companyId', 0);
    if ($companyId <= 0) {
        $companyId = vms_read_int($request, 'CompanyID', 0);
    }
    return $companyId;
}

function self_registration_branch_id_from_request(array $request): int
{
    $branchId = vms_read_int($_GET, 'branchId', 0);
    if ($branchId <= 0) {
        $branchId = vms_read_int($request, 'BranchID', 0);
    }
    return $branchId;
}

function self_registration_required_string(array $request, string $key, string $message): string
{
    $value = vms_read_string($request, $key);
    if ($value === '') {
        vms_send_error($message);
    }
    return $value;
}

function self_registration_optional_email(array $request, string $key): string
{
    $value = trim((string) ($request[$key] ?? ''));
    if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
        vms_send_error('Enter a valid email address.');
    }
    return $value;
}


function self_registration_format_time_for_email(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '-';
    }

    $formats = ['H:i:s', 'H:i'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt instanceof DateTime) {
            return $dt->format('h:i A');
        }
    }

    return $value;
}

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();

    switch ($action) {
        case 'companies':
            $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_public_companies()');
            vms_send_success($rows, 'Companies loaded successfully.');
            break;

        case 'branches':
            $companyId = self_registration_company_id_from_request($request);
            if ($companyId <= 0) {
                vms_send_error('Company is required.');
            }
            $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_public_branches(?)', 'i', [$companyId]);
            vms_send_success($rows, 'Branches loaded successfully.');
            break;

        case 'visitor_categories':
            $companyId = self_registration_company_id_from_request($request);
            $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_receptionist_visitor_categories(?)', 'i', [$companyId]);
            vms_send_success($rows, 'Visitor categories loaded successfully.');
            break;

        case 'visit_purposes':
            $companyId = self_registration_company_id_from_request($request);
            $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_receptionist_visit_purposes(?)', 'i', [$companyId]);
            vms_send_success($rows, 'Visit purposes loaded successfully.');
            break;

        case 'verify_host':
            $companyId = self_registration_company_id_from_request($request);
            $branchId = self_registration_branch_id_from_request($request);
            $email = trim(vms_read_string($_GET, 'email', vms_read_string($request, 'email')));
            if ($companyId <= 0 || $branchId <= 0) {
                vms_send_error('Company and Branch are required.');
            }
            if ($email === '') {
                vms_send_error('Host Email Address is required.');
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                vms_send_error('Enter a valid host email address.');
            }
            $rows = vms_exec_procedure($db, 'CALL sp_vms_lookup_public_host_by_email(?, ?, ?)', 'iis', [$companyId, $branchId, $email]);
            if (empty($rows)) {
                vms_send_error('Host not found. Please enter a valid host email address.', 404);
            }
            vms_send_success($rows, 'Host verified successfully.');
            break;

        case 'lookup_visitor':
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visitor_lookup(?, ?, ?)',
                'sss',
                [
                    vms_numeric_only(vms_read_string($_GET, 'mobileNo')),
                    vms_numeric_only(vms_read_string($_GET, 'emiratesIdNo')),
                    trim(vms_read_string($_GET, 'passportNo')),
                ]
            );
            vms_send_success($rows, 'Visitor lookup completed.');
            break;

        case 'submit':
            $visitorName = self_registration_required_string($request, 'VisitorNameEnglish', 'Full Name is required.');
            $mobileNo = vms_numeric_only(self_registration_required_string($request, 'MobileNo', 'Mobile Number is required.'));
            $emailAddress = self_registration_required_string($request, 'EmailAddress', 'Email Address is required.');
            if (filter_var($emailAddress, FILTER_VALIDATE_EMAIL) === false) {
                vms_send_error('Enter a valid email address.');
            }
            $emiratesIdNo = vms_numeric_only(vms_read_string($request, 'EmiratesIDNo'));
            $passportNo = vms_read_string($request, 'PassportNo');
            $companyNameEnglish = self_registration_required_string($request, 'CompanyNameEnglish', 'Company Name is required.');
            $nationality = self_registration_required_string($request, 'Nationality', 'Nationality is required.');
            $visitorCategoryId = vms_read_int($request, 'VisitorCategoryID');
            $companyId = vms_read_int($request, 'CompanyID');
            $branchId = vms_read_int($request, 'BranchID');
            $employeeId = vms_read_int($request, 'EmployeeID');
            $departmentId = vms_read_int($request, 'DepartmentID');
            $visitPurposeId = vms_read_int($request, 'VisitPurposeID');
            $visitDate = self_registration_required_string($request, 'VisitDate', 'Visit Date is required.');
            $visitTime = self_registration_required_string($request, 'VisitTime', 'Visit Time is required.');
            $approvalRule = 'Approval Not Required';
            $badgeRequirement = vms_read_string($request, 'BadgeRequirement', 'Badge Required');
            $vehicleEntering = vms_read_string($request, 'VehicleEntering', 'No');
            $vehicleCity = vms_read_string($request, 'VehicleCity');
            $vehiclePlateNo = vms_read_string($request, 'VehiclePlateNo');
            $remarks = vms_read_string($request, 'ReceptionNotes');
            $hostEmail = self_registration_required_string($request, 'HostEmail', 'Host Email Address is required.');
            $expectedDuration = (float) vms_read_string($request, 'ExpectedVisitDurationInHrs', '1');
            $numberOfVisitors = vms_read_int($request, 'NumberOfVisitors', 1);

            if ($mobileNo === '') {
                vms_send_error('Mobile Number is required.');
            }
            if ($emiratesIdNo === '' && $passportNo === '') {
                vms_send_error('Either Emirates ID or Passport Number is required.');
            }
            if ($companyId <= 0 || $branchId <= 0) {
                vms_send_error('Company and Branch are required.');
            }
            if ($visitorCategoryId <= 0) {
                vms_send_error('Visitor Category is required.');
            }
            if ($visitPurposeId <= 0) {
                vms_send_error('Purpose of Visit is required.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate)) {
                vms_send_error('Visit Date format is invalid.');
            }

            $visitDateObject = DateTime::createFromFormat('Y-m-d', $visitDate);
            $todayObject = new DateTime('today');

            if (!$visitDateObject || $visitDateObject->format('Y-m-d') !== $visitDate) {
                vms_send_error('Visit Date format is invalid.');
            }

            // if ($visitDateObject < $todayObject) {
            //     vms_send_error('Visit Date cannot be in the past.');
            // }

            if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $visitTime)) {
                vms_send_error('Visit Time format is invalid.');
            }
            if (filter_var($hostEmail, FILTER_VALIDATE_EMAIL) === false) {
                vms_send_error('Invalid email, Host not found');
            }
            if (strcasecmp($vehicleEntering, 'Yes') === 0 && ($vehicleCity === '' || $vehiclePlateNo === '')) {
                vms_send_error('Vehicle City and Plate Number are required when vehicle entering is Yes.');
            }

            $hostRows = vms_exec_procedure($db, 'CALL sp_vms_lookup_public_host_by_email(?, ?, ?)', 'iis', [$companyId, $branchId, $hostEmail]);
            if (empty($hostRows)) {
                vms_send_error('Invalid email, Host not found', 404);
            }

            $resolvedHost = $hostRows[0];
            $hostName = (string) ($resolvedHost['EmployeeName'] ?? $resolvedHost['DisplayLabel'] ?? $resolvedHost['NameEnglish'] ?? '');
            $employeeId = (int) ($resolvedHost['EmployeeID'] ?? $resolvedHost['TableID'] ?? 0);
            $departmentId = (int) ($resolvedHost['DepartmentID'] ?? $departmentId);

            if ($employeeId <= 0) {
                vms_send_error('Invalid email, Host not found', 404);
            }

            $existingVisitorRows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visitor_lookup(?, ?, ?)',
                'sss',
                [$mobileNo, $emiratesIdNo, $passportNo]
            );
            $existingVisitor = $existingVisitorRows[0] ?? null;
            $visitorTableId = (int) ($existingVisitor['TableID'] ?? 0);
            $visitorCode = (string) ($existingVisitor['VisitorCode'] ?? '');
            $photoFileName = (string) ($existingVisitor['PhotoFileName'] ?? '');
            $photoFilePath = (string) ($existingVisitor['PhotoFilePath'] ?? '');

            $savedVisitorRows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visitor_save(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'issssssssssissi',
                [
                    $visitorTableId,
                    $visitorCode,
                    $visitorName,
                    '',
                    $mobileNo,
                    $emailAddress,
                    $emiratesIdNo,
                    $passportNo,
                    $companyNameEnglish,
                    '',
                    $nationality,
                    $visitorCategoryId,
                    $photoFileName,
                    $photoFilePath,
                    0,
                ]
            );

            if (empty($savedVisitorRows)) {
                vms_send_error('Unable to save visitor.');
            }

            $savedVisitor = $savedVisitorRows[0];
            $visitorId = (int) ($savedVisitor['TableID'] ?? 0);
            if ($visitorId <= 0) {
                vms_send_error('Unable to resolve visitor profile.');
            }


            $visitRows = vms_exec_procedure(
                $db,
                'CALL sp_vms_public_self_registration_visit_save(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiiissssdisssssisii',
                [
                    0,
                    $companyId,
                    $branchId,
                    $visitorId,
                    $employeeId,
                    $departmentId,
                    $visitPurposeId,
                    'Walk-In',
                    $visitDate,
                    $visitTime,
                    $visitDate . ' ' . (strlen($visitTime) === 5 ? $visitTime . ':00' : $visitTime),
                    $expectedDuration,
                    max(1, $numberOfVisitors),
                    $approvalRule,
                    $badgeRequirement,
                    $vehicleEntering,
                    $remarks,
                    0,
                    $hostEmail,
                    $visitorCategoryId,
                ]
            );

            if (empty($visitRows)) {
                vms_send_error('Unable to save visit.');
            }

            $savedVisit = $visitRows[0];
            $visitId = (int) ($savedVisit['TableID'] ?? 0);
            if ($visitId <= 0) {
                vms_send_error('Unable to resolve visit.');
            }

            if (strcasecmp($vehicleEntering, 'Yes') === 0) {
                vms_exec_procedure(
                    $db,
                    'CALL sp_vms_receptionist_vehicle_save(?, ?, ?, ?, ?, ?)',
                    'iiissi',
                    [
                        $visitId,
                        $companyId,
                        $branchId,
                        $vehicleCity,
                        $vehiclePlateNo,
                        0,
                    ]
                );
            }

            if (function_exists('vms_send_visit_invitation_email')) {
                $companyNameForEmail = vms_mail_lookup_company_name($db, $companyId);
                $branchNameForEmail = vms_mail_lookup_branch_name($db, $branchId);

                vms_send_visit_invitation_email($db, [
                    'visitor_email' => $emailAddress,
                    'visitor_name' => $visitorName,
                    'visit_date' => $visitDateObject->format('d M Y'),
                    'visit_time' => self_registration_format_time_for_email($visitTime),
                    'company_name' => $companyNameForEmail !== '' ? $companyNameForEmail : $companyNameEnglish,
                    'branch_name' => $branchNameForEmail !== '' ? $branchNameForEmail : '',
                    'host_name' => $hostName !== '' ? $hostName : vms_mail_lookup_employee_name($db, $employeeId),
                    'visit_id' => (string) $visitId,
                    'qr_value' => (string) $visitId,
                ]);
            }

            vms_send_success([
                [
                    'VisitorID' => $visitorId,
                    'VisitID' => $visitId,
                    'VisitCode' => $savedVisit['VisitCode'] ?? '',
                    'CurrentApprovalStatus' => $savedVisit['CurrentApprovalStatus'] ?? 'Pending',
                    'CurrentVisitStatus' => $savedVisit['CurrentVisitStatus'] ?? 'Pending Approval',
                ],
            ], 'Self registration submitted successfully and invitation emailed.');
            break;

        default:
            vms_send_error('Unsupported action.', 404);
    }
});

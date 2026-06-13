<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$commonAuth = __DIR__ . '/../../common/auth.php';
$commonDb = __DIR__ . '/../../common/db.php';
$commonFunctions = __DIR__ . '/../../common/functions.php';
$commonMailHelper = __DIR__ . '/../../common/vms_mail_helper.php';

//session_start();

$_SESSION['CompanyID'] = 1;
$_SESSION['BranchID'] = 1;
$_SESSION['EmployeeID'] = 1;
$_SESSION['EmployeeName'] = 'Test';
$_SESSION['EmployeeCode'] = 123;
$_SESSION['DepartmentID'] = 1;
$_SESSION['DepartmentName'] = 'IT';

if (file_exists($commonAuth)) {
    require_once $commonAuth;
}
if (file_exists($commonDb)) {
    require_once $commonDb;
}
if (file_exists($commonFunctions)) {
    require_once $commonFunctions;
}
if (file_exists($commonMailHelper)) {
    require_once $commonMailHelper;
}

header('Content-Type: application/json; charset=utf-8');

function staff_json_response(bool $success, $data = null, string $message = '', int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function staff_read_json_body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function staff_read_string(array $source, string $key, string $default = ''): string
{
    if (!array_key_exists($key, $source)) {
        return $default;
    }

    return trim((string) $source[$key]);
}

function staff_read_int(array $source, string $key, int $default = 0): int
{
    if (!array_key_exists($key, $source) || $source[$key] === '' || $source[$key] === null) {
        return $default;
    }

    return (int) $source[$key];
}

function staff_require_session_value(string $key): string
{
    if (!isset($_SESSION[$key]) || $_SESSION[$key] === '' || $_SESSION[$key] === null) {
        throw new RuntimeException("Missing required session value: {$key}");
    }

    return trim((string) $_SESSION[$key]);
}


function staff_format_time_for_email(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '-';
    }

    foreach (['H:i:s', 'H:i'] as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt instanceof DateTime) {
            return $dt->format('h:i A');
        }
    }

    return $value;
}

function staff_get_host_context(): array
{
    return [
        'companyId' => (int) staff_require_session_value('CompanyID'),
        'companyName' => isset($_SESSION['CompanyName']) ? trim((string) $_SESSION['CompanyName']) : trim((string) $_SESSION['CompanyID']),
        'branchId' => (int) staff_require_session_value('BranchID'),
        'branchName' => isset($_SESSION['BranchName']) ? trim((string) $_SESSION['BranchName']) : trim((string) $_SESSION['BranchID']),
        'employeeId' => (int) staff_require_session_value('EmployeeID'),
        'employeeName' => staff_require_session_value('EmployeeName'),
        'employeeCode' => staff_require_session_value('EmployeeCode'),
        'departmentId' => (int) staff_require_session_value('DepartmentID'),
        'departmentName' => staff_require_session_value('DepartmentName'),
    ];
}

function staff_get_db(): mysqli
{
    global $conn, $db, $mysqli, $connection;

    foreach ([$conn ?? null, $db ?? null, $mysqli ?? null, $connection ?? null] as $candidate) {
        if ($candidate instanceof mysqli) {
            return $candidate;
        }
    }

    if (function_exists('vms_get_db_connection')) {
        $candidate = vms_get_db_connection();
        if ($candidate instanceof mysqli) {
            return $candidate;
        }
    }

    throw new RuntimeException('MySQL connection not available from common DB bootstrap.');
}


function staff_resolve_master_id_from_value_or_label(string $tableName, string $idColumn, string $labelColumn, string $rawValue): int
{
    $candidate = trim($rawValue);
    if ($candidate === '') {
        return 0;
    }

    if (ctype_digit($candidate)) {
        return (int) $candidate;
    }

    $db = staff_get_db();
    $sql = "SELECT {$idColumn} AS resolvedId
            FROM {$tableName}
            WHERE {$labelColumn} = ?
            LIMIT 1";

    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare master lookup statement.');
    }

    $stmt->bind_param('s', $candidate);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    $stmt->close();

    if (!$row || !isset($row['resolvedId'])) {
        throw new RuntimeException("Invalid selection provided for {$labelColumn}.");
    }

    return (int) $row['resolvedId'];
}

function staff_clear_results(mysqli $db): void
{
    while ($db->more_results()) {
        $db->next_result();
        $result = $db->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    }
}

function staff_call_procedure(string $procedureName, array $params = []): array
{
    $db = staff_get_db();


    $placeholders = implode(',', array_fill(0, count($params), '?'));
    $sql = 'CALL ' . $procedureName . '(' . $placeholders . ')';
    $stmt = $db->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Unable to prepare stored procedure ' . $procedureName . ': ' . $db->error);
    }

    if (!empty($params)) {
        $types = '';
        $bindValues = [];

        foreach ($params as $param) {
            if (is_int($param)) {
                $types .= 'i';
            } elseif (is_float($param)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
            $bindValues[] = $param;
        }

        $stmt->bind_param($types, ...$bindValues);
    }

    if (!$stmt->execute()) {
        $error = $stmt->error ?: $db->error;
        $stmt->close();
        staff_clear_results($db);
        throw new RuntimeException('Stored procedure ' . $procedureName . ' failed: ' . $error);
    }

    $rows = [];
    $result = $stmt->get_result();
    if ($result instanceof mysqli_result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();
    }

    $stmt->close();
    staff_clear_results($db);

    return $rows;
}

function staff_assert_create_invitation(array $payload): void
{
    if (staff_read_string($payload, 'visitorName') === '') {
        throw new RuntimeException('Visitor Name is required.');
    }
    if (staff_read_string($payload, 'mobileNo') === '') {
        throw new RuntimeException('Mobile Number is required.');
    }
    if (staff_read_string($payload, 'emailAddress') === '') {
        throw new RuntimeException('Email is required.');
    }
    if (!filter_var(staff_read_string($payload, 'emailAddress'), FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Email address is not valid.');
    }
    if (staff_read_string($payload, 'companyName') === '') {
        throw new RuntimeException('Company is required.');
    }
    if (staff_read_string($payload, 'nationality') === '') {
        throw new RuntimeException('Nationality is required.');
    }
    if (staff_read_string($payload, 'visitorCategoryId') === '') {
        throw new RuntimeException('Visitor Category is required.');
    }
    if (staff_read_string($payload, 'visitPurposeId') === '') {
        throw new RuntimeException('Purpose of Visit is required.');
    }
    if (staff_read_string($payload, 'visitDate') === '' || staff_read_string($payload, 'visitTime') === '') {
        throw new RuntimeException('Visit Date and Visit Time are required.');
    }
    if (staff_read_string($payload, 'numberOfVisitors') === '') {
        throw new RuntimeException('Number of Visitors is required.');
    }
    if (staff_read_string($payload, 'expectedVisitDurationInHrs') === '') {
        throw new RuntimeException('Expected Visit Duration in Hrs is required.');
    }
    if (staff_read_string($payload, 'emiratesIdNo') === '' && staff_read_string($payload, 'passportNo') === '') {
        throw new RuntimeException('Either Emirates ID # or Passport # is mandatory.');
    }
    if (staff_read_string($payload, 'inviteChannel') === '') {
        throw new RuntimeException('Send Invitation By is required.');
    }
}

try {
    $hostContext = staff_get_host_context();
    $action = isset($_GET['action']) ? trim((string) $_GET['action']) : '';

    switch ($action) {
        case 'meta':
            $categories = staff_call_procedure('sp_vms_staff_get_active_visitorcategories');
            $purposes = staff_call_procedure('sp_vms_staff_get_active_visitpurposes');

            $categoryRows = array_map(static function (array $row): array {
                return [
                    'value' => (string) ($row['value'] ?? ''),
                    'label' => (string) ($row['label'] ?? ''),
                ];
            }, $categories);

            $purposeRows = array_map(static function (array $row): array {
                return [
                    'value' => (string) ($row['value'] ?? ''),
                    'label' => (string) ($row['label'] ?? ''),
                ];
            }, $purposes);

            staff_json_response(true, [
                'hostContext' => $hostContext,
                'visitorCategories' => $categoryRows,
                'visitPurposes' => $purposeRows,
            ]);
            break;

        case 'summary':
            $rows = staff_call_procedure('sp_vms_staff_get_summary', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
            ]);

            $row = $rows[0] ?? [
                'InvitationsSentToday' => 0,
                'PendingApprovals' => 0,
                'MyVisitorsToday' => 0,
                'VisitorsCurrentlyInside' => 0,
                'CompletedVisitsToday' => 0,
            ];

            staff_json_response(true, [
                'invitationsSentToday' => (int) $row['InvitationsSentToday'],
                'pendingApprovals' => (int) $row['PendingApprovals'],
                'myVisitorsToday' => (int) $row['MyVisitorsToday'],
                'visitorsCurrentlyInside' => (int) $row['VisitorsCurrentlyInside'],
                'completedVisitsToday' => (int) $row['CompletedVisitsToday'],
            ]);
            break;

        case 'lookupVisitor':
            $query = isset($_GET['query']) ? trim((string) $_GET['query']) : '';
            $rows = $query === ''
                ? []
                : staff_call_procedure('sp_vms_staff_lookup_visitor', [
                    $hostContext['companyId'],
                    $hostContext['branchId'],
                    $query,
                ]);

            $data = array_map(static function (array $row): array {
                return [
                    'visitorId' => (string) ($row['visitorId'] ?? ''),
                    'visitorName' => (string) ($row['visitorName'] ?? ''),
                    'mobileNo' => (string) ($row['mobileNo'] ?? ''),
                    'emailAddress' => (string) ($row['emailAddress'] ?? ''),
                    'emiratesIdNo' => (string) ($row['emiratesIdNo'] ?? ''),
                    'passportNo' => (string) ($row['passportNo'] ?? ''),
                    'companyName' => (string) ($row['companyName'] ?? ''),
                    'nationality' => (string) ($row['nationality'] ?? ''),
                    'visitorCategoryId' => (string) ($row['visitorCategoryId'] ?? ''),
                ];
            }, $rows);

            staff_json_response(true, $data);
            break;

        case 'approvals':
            $rows = staff_call_procedure('sp_vms_staff_get_pending_approvals', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
                isset($_GET['search']) ? trim((string) $_GET['search']) : '',
                isset($_GET['approvalStatus']) ? trim((string) $_GET['approvalStatus']) : '',
                isset($_GET['visitStatus']) ? trim((string) $_GET['visitStatus']) : '',
            ]);

            $data = array_map(static function (array $row): array {
                return [
                    'requestId' => (string) ($row['requestId'] ?? ''),
                    'visitorId' => (string) ($row['visitorId'] ?? ''),
                    'visitId' => (string) ($row['visitId'] ?? ''),
                    'requestIso' => (string) ($row['requestIso'] ?? ''),
                    'visitIso' => (string) ($row['visitIso'] ?? ''),
                    'visitorName' => (string) ($row['visitorName'] ?? ''),
                    'visitorMobile' => (string) ($row['visitorMobile'] ?? ''),
                    'visitorCompany' => (string) ($row['visitorCompany'] ?? ''),
                    'visitorCategory' => (string) ($row['visitorCategory'] ?? ''),
                    'purpose' => (string) ($row['purpose'] ?? ''),
                    'approvalRule' => (string) ($row['approvalRule'] ?? ''),
                    'approvalStatus' => (string) ($row['approvalStatus'] ?? ''),
                    'visitStatus' => (string) ($row['visitStatus'] ?? ''),
                    'remarks' => (string) ($row['remarks'] ?? ''),
                ];
            }, $rows);

            staff_json_response(true, $data);
            break;

        case 'visitorsToday':
            $rows = staff_call_procedure('sp_vms_staff_get_my_visitors_today', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
                isset($_GET['search']) ? trim((string) $_GET['search']) : '',
                isset($_GET['visitStatus']) ? trim((string) $_GET['visitStatus']) : '',
            ]);

            $requestedVisitDate = isset($_GET['visitDate']) ? trim((string) $_GET['visitDate']) : '';
            if ($requestedVisitDate !== '') {
                $rows = array_values(array_filter($rows, static function (array $row) use ($requestedVisitDate): bool {
                    $visitIso = trim((string) ($row['visitIso'] ?? $row['VisitDateTime'] ?? ''));
                    if ($visitIso === '') {
                        return false;
                    }
                    return strpos($visitIso, $requestedVisitDate) === 0;
                }));
            }

            $data = array_map(static function (array $row): array {
                return [
                    'visitId' => (string) ($row['visitId'] ?? $row['VisitID'] ?? ''),
                    'visitIso' => (string) ($row['visitIso'] ?? $row['VisitDateTime'] ?? ''),
                    'visitorId' => (string) ($row['visitorId'] ?? $row['VisitorID'] ?? ''),
                    'visitorName' => (string) ($row['visitorName'] ?? $row['VisitorNameEnglish'] ?? ''),
                    'visitorMobile' => (string) ($row['visitorMobile'] ?? $row['MobileNo'] ?? ''),
                    'visitorCompany' => (string) ($row['visitorCompany'] ?? $row['CompanyNameEnglish'] ?? ''),
                    'visitorCategory' => (string) ($row['visitorCategory'] ?? $row['VisitorCategoryNameEnglish'] ?? ''),
                    'status' => (string) ($row['status'] ?? $row['CurrentVisitStatus'] ?? ''),
                    'purpose' => (string) ($row['purpose'] ?? $row['VisitPurposeNameEnglish'] ?? ''),
                    'visitorPhotoPath' => (string) ($row['visitorPhotoPath'] ?? $row['VisitorPhotoPath'] ?? $row['PhotoFilePath'] ?? ''),
                    'visitorEmail' => (string) ($row['visitorEmail'] ?? $row['EmailAddress'] ?? ''),
                    'nationality' => (string) ($row['nationality'] ?? $row['Nationality'] ?? ''),
                    'emiratesIdNo' => (string) ($row['emiratesIdNo'] ?? $row['EmiratesIDNo'] ?? ''),
                    'passportNo' => (string) ($row['passportNo'] ?? $row['PassportNo'] ?? ''),
                    'departmentName' => (string) ($row['departmentName'] ?? $row['DepartmentNameEnglish'] ?? ''),
                    'employeeName' => (string) ($row['employeeName'] ?? $row['EmployeeName'] ?? ''),
                    'employeeCode' => (string) ($row['employeeCode'] ?? $row['EmployeeCode'] ?? ''),
                    'employeeMobile' => (string) ($row['employeeMobile'] ?? $row['EmployeeMobileNo'] ?? ''),
                    'approvalStatus' => (string) ($row['approvalStatus'] ?? $row['CurrentApprovalStatus'] ?? ''),
                    'approvalRule' => (string) ($row['approvalRule'] ?? $row['ApprovalRule'] ?? ''),
                    'badgeRequirement' => (string) ($row['badgeRequirement'] ?? $row['BadgeRequirement'] ?? ''),
                    'inviteChannel' => (string) ($row['inviteChannel'] ?? $row['InviteChannel'] ?? ''),
                    'numberOfVisitors' => (string) ($row['numberOfVisitors'] ?? $row['NumberOfVisitors'] ?? ''),
                    'expectedVisitDurationInHrs' => (string) ($row['expectedVisitDurationInHrs'] ?? $row['ExpectedVisitDurationInHrs'] ?? ''),
                    'notes' => (string) ($row['notes'] ?? $row['ReceptionNotes'] ?? ''),
                    'checkInDateTime' => (string) ($row['checkInDateTime'] ?? $row['CheckInDateTime'] ?? ''),
                    'checkOutDateTime' => (string) ($row['checkOutDateTime'] ?? $row['CheckOutDateTime'] ?? ''),
                    'badgeNo' => (string) ($row['badgeNo'] ?? $row['BadgeNo'] ?? ''),
                    'vehicleEntering' => (string) ($row['vehicleEntering'] ?? $row['VehicleEntering'] ?? ''),
                    'vehicleCity' => (string) ($row['vehicleCity'] ?? $row['VehicleCity'] ?? ''),
                    'vehiclePlateNo' => (string) ($row['vehiclePlateNo'] ?? $row['VehiclePlateNo'] ?? ''),
                ];
            }, $rows);

            staff_json_response(true, $data);
            break;

        case 'visitDetails':
            $visitId = staff_read_string($_GET, 'visitId');
            if ($visitId === '') {
                throw new RuntimeException('Visit ID is required.');
            }

            $rows = staff_call_procedure('sp_vms_receptionist_visit_details', [
                (int) $visitId,
                $hostContext['companyId'],
                $hostContext['branchId'],
            ]);

            staff_json_response(true, $rows);
            break;

        case 'createInvitation':
            $payload = staff_read_json_body();
            staff_assert_create_invitation($payload);




            $rows = staff_call_procedure('sp_vms_staff_create_invitation', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
                $hostContext['departmentId'],
                staff_read_int($payload, 'visitorId', 0),
                staff_read_string($payload, 'visitorName'),
                staff_read_string($payload, 'mobileNo'),
                staff_read_string($payload, 'emailAddress'),
                staff_read_string($payload, 'emiratesIdNo'),
                staff_read_string($payload, 'passportNo'),
                staff_read_string($payload, 'companyName'),
                staff_read_string($payload, 'nationality'),
                staff_resolve_master_id_from_value_or_label(
                    'vms_visitorcategories',
                    'TableID',
                    'VisitorCategoryNameEnglish',
                    staff_read_string($payload, 'visitorCategoryId')
                ),
                staff_read_string($payload, 'notes'),
                staff_read_string($payload, 'visitDate'),
                staff_read_string($payload, 'visitTime'),
                staff_read_int($payload, 'numberOfVisitors', 1),
                staff_read_int($payload, 'expectedVisitDurationInHrs', 1),
                staff_resolve_master_id_from_value_or_label(
                    'vms_visitpurposes',
                    'TableID',
                    'VisitPurposeNameEnglish',
                    staff_read_string($payload, 'visitPurposeId')
                ),
                'Approval Not Required',
                'Badge Required',
                staff_read_string($payload, 'inviteChannel'),
                staff_read_string($payload, 'vehicleEntering'),
                staff_read_string($payload, 'vehicleCity'),
                staff_read_string($payload, 'vehiclePlateNo'),
                $hostContext['employeeId'],
                staff_read_string($payload, 'Description', 'Test Description')


            ]);

            $row = $rows[0] ?? [];
            $responseMessage = (string) ($row['message'] ?? 'Invitation created successfully.');

            $approvalRuleValue = 'Approval Not Required';
            $inviteChannel = staff_read_string($payload, 'inviteChannel');
            $shouldEmailImmediately = strcasecmp($approvalRuleValue, 'Approval Not Required') === 0
                && strcasecmp($inviteChannel, 'Email') === 0;

            if ($shouldEmailImmediately && function_exists('vms_send_visit_invitation_email')) {
                $mailDb = staff_get_db();
                $visitIdValue = (string) ($row['visitId'] ?? $row['VisitID'] ?? $row['TableID'] ?? '');
                if ($visitIdValue === '') {
                    throw new RuntimeException('Visit ID is missing. Unable to send invitation email.');
                }

                $companyNameForEmail = vms_mail_lookup_company_name($mailDb, $hostContext['companyId']);
                $branchNameForEmail = vms_mail_lookup_branch_name($mailDb, $hostContext['branchId']);

                vms_send_visit_invitation_email($mailDb, [
                    'visitor_email' => staff_read_string($payload, 'emailAddress'),
                    'visitor_name' => staff_read_string($payload, 'visitorName'),
                    'visit_date' => date('d M Y', strtotime(staff_read_string($payload, 'visitDate'))),
                    'visit_time' => staff_format_time_for_email(staff_read_string($payload, 'visitTime')),
                    'company_name' => $companyNameForEmail !== '' ? $companyNameForEmail : $hostContext['companyName'],
                    'branch_name' => $branchNameForEmail !== '' ? $branchNameForEmail : $hostContext['branchName'],
                    'host_name' => $hostContext['employeeName'],
                    'visit_id' => $visitIdValue,
                    'qr_value' => $visitIdValue,
                ]);

                $responseMessage = 'Invitation created and emailed successfully.';
            }

            staff_json_response(true, [
                'visitId' => (string) ($row['visitId'] ?? $row['VisitID'] ?? $row['TableID'] ?? ''),
                'invitationCode' => (string) ($row['invitationCode'] ?? ''),
                'message' => $responseMessage,
            ]);
            break;

        case 'approve':
            $payload = staff_read_json_body();
            $visitId = staff_read_string($payload, 'visitId');
            if ($visitId === '') {
                throw new RuntimeException('Visit ID is required.');
            }

            $rows = staff_call_procedure('sp_vms_staff_approve_visit', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
                $visitId,
                staff_read_string($payload, 'remarks'),
            ]);

            $row = $rows[0] ?? [];
            staff_json_response(true, ['message' => (string) ($row['message'] ?? 'Visit approved successfully.')]);
            break;

        case 'reject':
            $payload = staff_read_json_body();
            $visitId = staff_read_string($payload, 'visitId');
            if ($visitId === '') {
                throw new RuntimeException('Visit ID is required.');
            }

            $rows = staff_call_procedure('sp_vms_staff_reject_visit', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
                $visitId,
                staff_read_string($payload, 'remarks'),
            ]);

            $row = $rows[0] ?? [];
            staff_json_response(true, ['message' => (string) ($row['message'] ?? 'Visit rejected successfully.')]);
            break;

        case 'hostReady':
            $payload = staff_read_json_body();
            $visitId = staff_read_string($payload, 'visitId');
            if ($visitId === '') {
                throw new RuntimeException('Visit ID is required.');
            }

            $rows = staff_call_procedure('sp_vms_staff_host_ready', [
                $hostContext['companyId'],
                $hostContext['branchId'],
                $hostContext['employeeId'],
                $visitId,
            ]);

            $row = $rows[0] ?? [];
            staff_json_response(true, ['message' => (string) ($row['message'] ?? 'Reception notified successfully.')]);
            break;

        default:
            staff_json_response(false, null, 'Unknown action.', 404);
    }
} catch (Throwable $exception) {
    staff_json_response(false, null, $exception->getMessage(), 500);
}
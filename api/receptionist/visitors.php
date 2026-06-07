<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

function receptionist_read_email(array $request): string
{
    return trim((string) ($request['EmailAddress'] ?? ''));
}

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();

    switch ($action) {
        case 'lookup':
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

        case 'save':
            $userId = vms_get_authenticated_user_id(true);
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visitor_save(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'issssssssssissi',
                [
                    vms_read_int($request, 'TableID'),
                    vms_read_string($request, 'VisitorCode'),
                    vms_read_string($request, 'VisitorNameEnglish'),
                    vms_read_string($request, 'VisitorNameArabic'),
                    vms_numeric_only(vms_read_string($request, 'MobileNo')),
                    receptionist_read_email($request),
                    vms_numeric_only(vms_read_string($request, 'EmiratesIDNo')),
                    vms_read_string($request, 'PassportNo'),
                    vms_read_string($request, 'CompanyNameEnglish'),
                    vms_read_string($request, 'CompanyNameArabic'),
                    vms_read_string($request, 'Nationality'),
                    vms_read_int($request, 'VisitorCategoryID'),
                    vms_read_string($request, 'PhotoFileName'),
                    vms_read_string($request, 'PhotoFilePath'),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Visitor saved successfully.');
            break;

        case 'upload_photo':
        case 'capture_photo':
            $userId = vms_get_authenticated_user_id(true);
            $visitorId = vms_read_int($_POST, 'VisitorID', 0);
            $visitId = vms_read_int($_POST, 'VisitID', 0);
            $companyId = vms_get_authenticated_company_id(true);
            $branchId = vms_get_authenticated_branch_id(true);

            if ($visitorId <= 0) {
                vms_send_error('Valid VisitorID is required.');
            }

            if ($action === 'upload_photo') {
                if (!isset($_FILES['VisitorPhoto'])) {
                    vms_send_error('Visitor photo file is required.');
                }
                $savedFile = vms_save_uploaded_file($_FILES['VisitorPhoto'], VISITOR_UPLOAD_DIR, 'visitor_');
                $originalName = $savedFile['originalName'];
                $storedName = $savedFile['storedName'];
                $webPath = $savedFile['webPath'];
            } else {
                $imageData = trim((string) ($_POST['ImageData'] ?? ''));
                if ($imageData === '') {
                    vms_send_error('ImageData is required.');
                }
                if (str_contains($imageData, ',')) {
                    [, $imageData] = explode(',', $imageData, 2);
                }
                $binary = base64_decode($imageData, true);
                if ($binary === false) {
                    vms_send_error('Invalid base64 image data.');
                }
                vms_ensure_directory(VISITOR_UPLOAD_DIR);
                $storedName = 'captured_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.png';
                $absolutePath = rtrim(VISITOR_UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $storedName;
                file_put_contents($absolutePath, $binary);
                $originalName = $storedName;
                $webPath = rtrim(VISITOR_UPLOAD_WEB_PATH, '/') . '/' . $storedName;
            }

            $documentRows = vms_exec_procedure(
                $db,
                'CALL sp_vms_receptionist_visitor_document_save(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiisssssdi',
                [
                    $visitorId,
                    $visitId,
                    $companyId,
                    $branchId,
                    $action === 'capture_photo' ? 'CapturedPhoto' : 'Photo',
                    '',
                    $originalName,
                    $storedName,
                    $webPath,
                    0.0,
                    $userId,
                ]
            );

            if (!empty($documentRows) && isset($documentRows[0]['PhotoFilePath'])) {
                $statement = $db->prepare('UPDATE vms_visitors SET PhotoFileName = ?, PhotoFilePath = ?, ModifiedBy = ?, ModificationDateTime = NOW() WHERE TableID = ?');
                $statement->bind_param('ssii', $originalName, $webPath, $userId, $visitorId);
                $statement->execute();
                $statement->close();
            }

            vms_send_success([
                [
                    'VisitorID' => $visitorId,
                    'VisitID' => $visitId,
                    'PhotoFileName' => $originalName,
                    'PhotoFilePath' => $webPath,
                ]
            ], 'Visitor photo updated successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

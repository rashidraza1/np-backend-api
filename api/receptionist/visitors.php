<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();


function receptionist_resize_image_to_portrait(string $absolutePath, int $targetWidth = 200, int $targetHeight = 250): void
{
    if (!function_exists('imagecreatetruecolor') || !is_file($absolutePath)) {
        return;
    }

    $info = @getimagesize($absolutePath);
    if (!is_array($info) || empty($info[2])) {
        return;
    }

    $mime = (string) ($info['mime'] ?? '');
    switch ($mime) {
        case 'image/jpeg':
            $source = @imagecreatefromjpeg($absolutePath);
            break;
        case 'image/png':
            $source = @imagecreatefrompng($absolutePath);
            break;
        case 'image/gif':
            $source = @imagecreatefromgif($absolutePath);
            break;
        case 'image/webp':
            $source = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($absolutePath) : false;
            break;
        default:
            $source = false;
            break;
    }

    if (!$source) {
        return;
    }

    $srcWidth = imagesx($source);
    $srcHeight = imagesy($source);
    if ($srcWidth <= 0 || $srcHeight <= 0) {
        imagedestroy($source);
        return;
    }

    $scale = max($targetWidth / $srcWidth, $targetHeight / $srcHeight);
    $resizedWidth = (int) ceil($srcWidth * $scale);
    $resizedHeight = (int) ceil($srcHeight * $scale);
    $offsetX = (int) floor(($targetWidth - $resizedWidth) / 2);
    $offsetY = (int) floor(($targetHeight - $resizedHeight) / 2);

    $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
    $white = imagecolorallocate($canvas, 255, 255, 255);
    imagefill($canvas, 0, 0, $white);
    imagecopyresampled($canvas, $source, $offsetX, $offsetY, 0, 0, $resizedWidth, $resizedHeight, $srcWidth, $srcHeight);

    switch ($mime) {
        case 'image/png':
            imagepng($canvas, $absolutePath, 7);
            break;
        case 'image/gif':
            imagegif($canvas, $absolutePath);
            break;
        case 'image/webp':
            if (function_exists('imagewebp')) {
                imagewebp($canvas, $absolutePath, 90);
            } else {
                imagejpeg($canvas, $absolutePath, 92);
            }
            break;
        default:
            imagejpeg($canvas, $absolutePath, 92);
            break;
    }

    imagedestroy($canvas);
    imagedestroy($source);
}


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
                $savedFile = vms_save_uploaded_file($_FILES['VisitorPhoto'], VISITOR_UPLOAD_DIR, 'visitor_', VISITOR_UPLOAD_WEB_PATH);
                $originalName = $savedFile['originalName'];
                $storedName = $savedFile['storedName'];
                $webPath = $savedFile['webPath'];
                receptionist_resize_image_to_portrait(rtrim(VISITOR_UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $storedName, 200, 250);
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
                receptionist_resize_image_to_portrait($absolutePath, 200, 250);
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

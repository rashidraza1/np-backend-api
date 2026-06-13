<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';

function vms_send_json(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');

    if (ALLOW_CORS) {
        header('Access-Control-Allow-Origin: ' . ALLOWED_ORIGIN);
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        if (ALLOW_CREDENTIALS) {
            header('Access-Control-Allow-Credentials: true');
        }
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function vms_send_success(array $data = [], string $message = 'OK', array $meta = []): void
{
    vms_send_json(200, [
        'success' => true,
        'message' => $message,
        'data' => $data,
        'meta' => $meta,
    ]);
}

function vms_send_error(string $message, int $statusCode = 400, array $errors = []): void
{
    vms_send_json($statusCode, [
        'success' => false,
        'message' => $message,
        'errors' => $errors,
    ]);
}

function vms_handle_preflight(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        vms_send_json(200, ['success' => true, 'message' => 'Preflight OK']);
    }
}

function vms_get_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function vms_get_request_data(): array
{
    $json = vms_get_json_body();
    return !empty($json) ? $json : $_POST;
}

function vms_get_action(): string
{
    $body = vms_get_request_data();
    return strtolower(trim((string) ($_GET['action'] ?? $body['action'] ?? '')));
}

function vms_read_string(array $source, string $key, string $default = ''): string
{
    return array_key_exists($key, $source) ? trim((string) $source[$key]) : $default;
}

function vms_read_int(array $source, string $key, int $default = 0): int
{
    return array_key_exists($key, $source) ? (int) $source[$key] : $default;
}

function vms_read_bool_int(array $source, string $key, int $default = 0): int
{
    if (!array_key_exists($key, $source)) {
        return $default;
    }

    $value = $source[$key];

    if (is_bool($value)) {
        return $value ? 1 : 0;
    }

    $value = strtolower(trim((string) $value));

    if (in_array($value, ['1', 'true', 'yes', 'on'], true)) {
        return 1;
    }

    if (in_array($value, ['0', 'false', 'no', 'off', ''], true)) {
        return 0;
    }

    return $default;
}

function vms_read_page(array $source): int
{
    $page = vms_read_int($source, 'page', 1);
    return $page > 0 ? $page : 1;
}

function vms_read_page_size(array $source): int
{
    $pageSize = vms_read_int($source, 'pageSize', 25);
    return $pageSize > 0 ? $pageSize : 25;
}

function vms_allowed_sort_key(string $input, array $allowed, string $default): string
{
    return in_array($input, $allowed, true) ? $input : $default;
}

function vms_allowed_sort_dir(string $input, string $default = 'asc'): string
{
    $input = strtolower($input);
    return in_array($input, ['asc', 'desc'], true) ? $input : $default;
}

function vms_exec_procedure(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $statement = $db->prepare($sql);
    if ($types !== '' && !empty($params)) {
        $statement->bind_param($types, ...$params);
    }
    $statement->execute();

    $rows = [];
    $result = $statement->get_result();
    if ($result instanceof mysqli_result) {
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
    }

    $statement->close();
    while ($db->more_results() && $db->next_result()) {
        $extraResult = $db->store_result();
        if ($extraResult instanceof mysqli_result) {
            $extraResult->free();
        }
    }
    return $rows;
}

function vms_try(callable $callback): void
{
    try {
        $callback();
    } catch (mysqli_sql_exception $exception) {
        vms_send_error(trim($exception->getMessage()) !== '' ? $exception->getMessage() : 'Database operation failed.', 500);
    } catch (Throwable $exception) {
        vms_send_error(trim($exception->getMessage()) !== '' ? $exception->getMessage() : 'Unexpected server error.', 500);
    }
}

function vms_numeric_only(string $value): string
{
    return preg_replace('/[^0-9]/', '', $value) ?? '';
}

function vms_ensure_directory(string $path): void
{
    if (!is_dir($path)) {
        mkdir($path, 0775, true);
    }
}

function vms_resolve_public_upload_path(string $fileName, string $baseWebPath = EMPLOYEE_UPLOAD_WEB_PATH): string
{
    return rtrim($baseWebPath, '/') . '/' . ltrim($fileName, '/');
}

function vms_save_uploaded_file(array $file, string $directory, string $prefix = 'emp_', string $baseWebPath = EMPLOYEE_UPLOAD_WEB_PATH): array
{
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        vms_send_error('Valid uploaded file is required.');
    }

    vms_ensure_directory($directory);

    $originalName = (string) ($file['name'] ?? 'upload.bin');
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $safeExtension = preg_replace('/[^a-z0-9]/', '', $extension) ?: 'bin';
    $uniqueName = $prefix . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $safeExtension;
    $destination = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $uniqueName;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        vms_send_error('Unable to save uploaded file.', 500);
    }

    return [
        'originalName' => $originalName,
        'storedName' => $uniqueName,
        'webPath' => vms_resolve_public_upload_path($uniqueName, $baseWebPath),
    ];
}

function vms_send_download(string $absolutePath, string $downloadName): void
{
    if (!is_file($absolutePath)) {
        vms_send_error('Requested file was not found.', 404);
    }

    header('Content-Description: File Transfer');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . basename($downloadName) . '"');
    header('Content-Length: ' . (string) filesize($absolutePath));
    readfile($absolutePath);
    exit;
}

function vms_column_letters_to_index(string $letters): int
{
    $letters = strtoupper($letters);
    $index = 0;
    $length = strlen($letters);
    for ($i = 0; $i < $length; $i++) {
        $index = ($index * 26) + (ord($letters[$i]) - 64);
    }
    return $index - 1;
}

function vms_parse_xlsx_rows(string $filePath): array
{



    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        vms_send_error('Unable to open Excel file.', 400);
    }

    $sharedStrings = [];
    $sharedStringsXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedStringsXml !== false) {
        $sharedStringsXml = preg_replace('/xmlns(:[a-zA-Z0-9_]+)?="[^"]*"/i', '', $sharedStringsXml);
        $sharedStringsXml = preg_replace('/(<\/?)[a-zA-Z0-9_]+:/i', '$1', $sharedStringsXml);
        $shared = simplexml_load_string($sharedStringsXml, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_PARSEHUGE);
        if ($shared !== false) {
            foreach ($shared->si as $stringItem) {
                if (isset($stringItem->t)) {
                    $sharedStrings[] = (string) $stringItem->t;
                    continue;
                }
                $text = '';
                foreach ($stringItem->r as $run) {
                    $text .= (string) $run->t;
                }
                $sharedStrings[] = $text;
            }
        }
    }

    $sheetXml = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $filename = $zip->getNameIndex($i);
        if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', (string)$filename)) {
            $sheetXml = $zip->getFromIndex($i);
            break;
        }
    }
    
    $zip->close();
    if ($sheetXml === false) {
        vms_send_error('Worksheet data was not found in the Excel file.', 400);
    }

    $sheetXml = preg_replace('/xmlns(:[a-zA-Z0-9_]+)?="[^"]*"/i', '', $sheetXml);
    $sheetXml = preg_replace('/(<\/?)[a-zA-Z0-9_]+:/i', '$1', $sheetXml);
    $sheet = simplexml_load_string($sheetXml, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_PARSEHUGE);
    
    if ($sheet === false || !isset($sheet->sheetData)) {
        vms_send_error('Unable to read worksheet data.', 400);
    }

    $rows = [];
    foreach ($sheet->sheetData->row as $row) {
        $rowValues = [];
        foreach ($row->c as $cell) {
            $reference = (string) ($cell['r'] ?? '');
            preg_match('/([A-Z]+)/', $reference, $matches);
            $columnIndex = vms_column_letters_to_index($matches[1] ?? 'A');
            $type = (string) ($cell['t'] ?? '');
            $value = '';
            if ($type === 's') {
                $sharedIndex = (int) ($cell->v ?? 0);
                $value = $sharedStrings[$sharedIndex] ?? '';
            } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                $value = (string) $cell->is->t;
            } else {
                $value = isset($cell->v) ? (string) $cell->v : '';
            }
            $rowValues[$columnIndex] = trim($value);
        }
        if (!empty($rowValues)) {
            ksort($rowValues);
            $rows[] = $rowValues;
        }
    }

    if (count($rows) <= 1) {
        return [];
    }

    $headerRow = array_shift($rows);
    $headers = [];
    foreach ($headerRow as $index => $headerValue) {
        $headers[$index] = trim($headerValue);
    }

    $result = [];
    foreach ($rows as $rowValues) {
        $assoc = [];
        $hasAnyValue = false;
        foreach ($headers as $index => $headerName) {
            if ($headerName === '') {
                continue;
            }
            $cellValue = trim((string) ($rowValues[$index] ?? ''));
            if ($cellValue !== '') {
                $hasAnyValue = true;
            }
            $assoc[$headerName] = $cellValue;
        }
        if ($hasAnyValue) {
            $result[] = $assoc;
        }
    }
    return $result;
}

function vms_lookup_company_id_by_name(mysqli $db, string $name): int
{
    $name = trim($name);
    if ($name === '') {
        return 0;
    }
    $statement = $db->prepare('SELECT TableID FROM vms_companies WHERE CompanyNameEnglish = ? LIMIT 1');
    $statement->bind_param('s', $name);
    $statement->execute();
    $result = $statement->get_result();
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $statement->close();
    return (int) ($row['TableID'] ?? 0);
}

function vms_lookup_branch_id_by_name(mysqli $db, int $companyId, string $name): int
{
    $name = trim($name);
    if ($name === '') {
        return 0;
    }
    if ($companyId > 0) {
        $statement = $db->prepare('SELECT TableID FROM vms_branches WHERE CompanyID = ? AND BranchNameEnglish = ? LIMIT 1');
        $statement->bind_param('is', $companyId, $name);
    } else {
        $statement = $db->prepare('SELECT TableID FROM vms_branches WHERE BranchNameEnglish = ? LIMIT 1');
        $statement->bind_param('s', $name);
    }
    $statement->execute();
    $result = $statement->get_result();
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $statement->close();
    return (int) ($row['TableID'] ?? 0);
}

function vms_lookup_department_id_by_name(mysqli $db, int $companyId, string $name): int
{
    $name = trim($name);
    if ($name === '') {
        return 0;
    }
    if ($companyId > 0) {
        $statement = $db->prepare('SELECT TableID FROM vms_departments WHERE CompanyID = ? AND DepartmentNameEnglish = ? LIMIT 1');
        $statement->bind_param('is', $companyId, $name);
    } else {
        $statement = $db->prepare('SELECT TableID FROM vms_departments WHERE DepartmentNameEnglish = ? LIMIT 1');
        $statement->bind_param('s', $name);
    }
    $statement->execute();
    $result = $statement->get_result();
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $statement->close();
    return (int) ($row['TableID'] ?? 0);
}

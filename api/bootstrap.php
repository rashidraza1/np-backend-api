<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
/**
 * Survey Campaign module bootstrap.
 * This file is intentionally self-contained but will reuse your existing survey/config helpers if available.
 */

$__campaignHelperPaths = [
    __DIR__ . '/../../survey/config/cors.php',
    __DIR__ . '/../config/cors.php',
    __DIR__ . '/../../config/cors.php',
];
foreach ($__campaignHelperPaths as $__path) {
    if (is_file($__path)) {
        require_once $__path;
        break;
    }
}

$__campaignHelperPaths = [
    __DIR__ . '/../../survey/config/helpers.php',
    __DIR__ . '/../config/helpers.php',
    __DIR__ . '/../../config/helpers.php',
];
foreach ($__campaignHelperPaths as $__path) {
    if (is_file($__path)) {
        require_once $__path;
        break;
    }
}

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    exit;
}

date_default_timezone_set(getenv('SURVEY_CAMPAIGN_TIMEZONE') ?: 'Asia/Dubai');

function campaign_respond(array $payload, int $status = 200): void
{
    if (function_exists('respond')) {
        respond($payload, $status);
        return;
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function campaign_db(): PDO
{
    if (function_exists('pdo')) {
        $db = pdo();
        if ($db instanceof PDO) {
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            return $db;
        }
    }
    $host = getenv('DB_HOST') ?: (defined('DATABASE_HOST') ? DATABASE_HOST : '127.0.0.1');
    $name = getenv('DB_NAME') ?: (defined('DATABASE_NAME') ? DATABASE_NAME : 'rsi_vms_1');
    $user = getenv('DB_USER') ?: (defined('DATABASE_USER') ? DATABASE_USER : 'root');
    $pass = getenv('DB_PASS') ?: (defined('DATABASE_PASSWORD') ? DATABASE_PASSWORD : '');
    $dsn = "mysql:host={$host};dbname={$name};charset=utf8mb4";
    $db = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $db;
}

function campaign_input(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $json = json_decode($raw, true);
    if (is_array($json))
        return $json;
    if (!empty($_POST))
        return $_POST;
    return [];
}

function campaign_method(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function campaign_str($value): string
{
    return trim((string) ($value ?? ''));
}

function campaign_bool($value): int
{
    return ($value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on') ? 1 : 0;
}

function campaign_secret_key(): string
{
    $secret = getenv('SURVEY_CAMPAIGN_SECRET');
    if (!$secret && defined('SURVEY_CAMPAIGN_SECRET'))
        $secret = SURVEY_CAMPAIGN_SECRET;
    if (!$secret) {
        // Change this in production through environment variable SURVEY_CAMPAIGN_SECRET.
        $secret = 'CHANGE_THIS_SURVEY_CAMPAIGN_SECRET_2026_RSI';
    }
    return hash('sha256', (string) $secret, true);
}

function campaign_encrypt(?string $plain): ?string
{
    if ($plain === null || $plain === '')
        return $plain;
    if (!function_exists('openssl_encrypt'))
        return base64_encode($plain);
    $iv = random_bytes(16);
    $cipher = openssl_encrypt($plain, 'AES-256-CBC', campaign_secret_key(), OPENSSL_RAW_DATA, $iv);
    if ($cipher === false)
        return base64_encode($plain);
    return 'enc:v1:' . base64_encode($iv . $cipher);
}

function campaign_decrypt(?string $stored): ?string
{
    if ($stored === null || $stored === '')
        return $stored;
    if (str_starts_with($stored, 'enc:v1:') && function_exists('openssl_decrypt')) {
        $data = base64_decode(substr($stored, 7), true);
        if ($data !== false && strlen($data) > 16) {
            $iv = substr($data, 0, 16);
            $cipher = substr($data, 16);
            $plain = openssl_decrypt($cipher, 'AES-256-CBC', campaign_secret_key(), OPENSSL_RAW_DATA, $iv);
            if ($plain !== false)
                return $plain;
        }
    }
    $decoded = base64_decode($stored, true);
    return $decoded !== false ? $decoded : $stored;
}

function campaign_normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function campaign_normalize_mobile(string $mobile): string
{
    $m = trim($mobile);
    $m = str_replace([' ', '-', '(', ')', '.'], '', $m);
    if (str_starts_with($m, '00'))
        $m = '+' . substr($m, 2);
    if (preg_match('/^0(5\d{8})$/', $m, $mm))
        $m = '+971' . $mm[1];
    if (preg_match('/^971(5\d{8})$/', $m, $mm))
        $m = '+971' . $mm[1];
    return $m;
}

function campaign_email_mx_valid(string $email): bool
{
    $parts = explode('@', $email);
    if (count($parts) !== 2)
        return false;
    $domain = $parts[1];
    if ($domain === '')
        return false;
    if (function_exists('getmxrr')) {
        $mx = [];
        if (@getmxrr($domain, $mx) && count($mx) > 0)
            return true;
    }
    if (function_exists('checkdnsrr')) {
        return @checkdnsrr($domain, 'MX') || @checkdnsrr($domain, 'A');
    }
    return true; // DNS functions unavailable on some Windows installs.
}

function campaign_validate_contact(PDO $db, array $data, ?int $ignoreId = null): array
{
    $errors = [];
    $name = campaign_str($data['name'] ?? '');
    $email = campaign_normalize_email(campaign_str($data['email'] ?? ''));
    $mobile = campaign_normalize_mobile(campaign_str($data['mobile'] ?? ''));
    $categoryId = (int) ($data['category_id'] ?? 0);

    if ($name === '')
        $errors['name'] = 'Contact name is required.';
    if ($email === '')
        $errors['email'] = 'Email address is required.';
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL))
        $errors['email'] = 'Invalid email address format.';
    elseif (!campaign_email_mx_valid($email))
        $errors['email'] = 'Email domain cannot receive emails.';

    if ($mobile === '')
        $errors['mobile'] = 'Mobile number is required.';
    //elseif (!preg_match('/^\+?[0-9]{8,15}$/', $mobile)) $errors['mobile'] = 'Invalid mobile number format.';

    if ($categoryId <= 0)
        $errors['category_id'] = 'Category is required.';

    if (!$errors && $categoryId > 0) {
        $sqlEmail = 'SELECT id FROM tblsurvey_campaign_contacts WHERE category_id = ? AND normalized_email = ? AND deleted_at IS NULL';
        $argsEmail = [$categoryId, $email];
        if ($ignoreId) {
            $sqlEmail .= ' AND id <> ?';
            $argsEmail[] = $ignoreId;
        }
        $stmt = $db->prepare($sqlEmail . ' LIMIT 1');
        $stmt->execute($argsEmail);
        if ($stmt->fetch())
            $errors['email'] = 'Email already exists in this category.';

        $sqlMobile = 'SELECT id FROM tblsurvey_campaign_contacts WHERE category_id = ? AND normalized_mobile = ? AND deleted_at IS NULL';
        $argsMobile = [$categoryId, $mobile];
        if ($ignoreId) {
            $sqlMobile .= ' AND id <> ?';
            $argsMobile[] = $ignoreId;
        }
        $stmt = $db->prepare($sqlMobile . ' LIMIT 1');
        $stmt->execute($argsMobile);
        if ($stmt->fetch())
            $errors['mobile'] = 'Mobile already exists in this category.';
    }

    return [
        'valid' => empty($errors),
        'errors' => $errors,
        'normalized' => [
            'name' => $name,
            'email' => $email,
            'mobile' => $mobile,
            'category_id' => $categoryId,
            'email_status' => isset($errors['email']) ? 'invalid' : 'valid',
            'mobile_status' => isset($errors['mobile']) ? 'invalid' : 'valid',
        ],
    ];
}

function campaign_make_token(PDO $db, string $table, string $column, int $length = 32): string
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
    do {
        $token = strtoupper(substr(bin2hex(random_bytes(24)), 0, $length));
        $stmt->execute([$token]);
    } while ((int) $stmt->fetchColumn() > 0);
    return $token;
}

function campaign_base_url(): string
{
    $env = trim((string) (getenv('SURVEY_PUBLIC_BASE_URL') ?: 'http://localhost:5173/survey'));
    if ($env !== '')
        return rtrim($env, '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host;
}

function campaign_surveys_table_has_public_token(PDO $db): bool
{
    static $has = null;
    if ($has !== null)
        return $has;
    try {
        $stmt = $db->query("SHOW COLUMNS FROM surveys LIKE 'public_token'");
        $has = (bool) $stmt->fetch();
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}

function campaign_table_has_column(PDO $db, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache))
        return $cache[$key];
    try {
        $stmt = $db->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool) $stmt->fetch();
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function campaign_submission_path(): string
{
    $path = trim((string) (getenv('SURVEY_CAMPAIGN_SUBMISSION_PATH') ?: '/survey/campaign-submission'));
    if ($path === '')
        $path = '/survey/campaign-submission';
    return '/' . ltrim($path, '/');
}

function campaign_submission_link(PDO $db, int $surveyId, string $recipientToken = ''): string
{
    $base = campaign_base_url();
    $path = campaign_submission_path();
    $query = ['survey_id' => $surveyId];
    if ($recipientToken !== '')
        $query['rtoken'] = $recipientToken;
    return $base . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function campaign_public_link(PDO $db, int $surveyId, string $recipientToken): string
{
    $base = campaign_base_url();
    $token = '';
    if (campaign_surveys_table_has_public_token($db)) {
        $stmt = $db->prepare('SELECT public_token FROM surveys WHERE id = ? LIMIT 1');
        $stmt->execute([$surveyId]);
        $token = (string) ($stmt->fetchColumn() ?: '');
    }
    if ($token !== '') {
        return $base . '/survey/campaign-submission?survey_id=' . $surveyId . '&rtoken=' . rawurlencode($recipientToken);
    }
    return $base . '/survey/campaign-submission?survey_id=' . $surveyId . '&rtoken=' . rawurlencode($recipientToken);
}

function report_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_general_ci");
    return $pdo;
}

function report_cors_headers(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}
function json_response(array $payload, int $status = 200): void
{
    report_cors_headers();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail_response(string $message, int $status = 400, array $extra = []): void
{
    json_response(array_merge(['ok' => false, 'error' => $message], $extra), $status);
}

function request_array(string $key): array
{
    $value = $_GET[$key] ?? $_POST[$key] ?? [];
    if (is_array($value)) {
        return array_values(array_filter(array_map('strval', $value), static fn($v) => $v !== '' && $v !== 'all'));
    }
    $value = trim((string) $value);
    if ($value === '' || strtolower($value) === 'all') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $value)), static fn($v) => $v !== '' && strtolower($v) !== 'all'));
}

function request_string(string $key, string $default = ''): string
{
    return trim((string) ($_GET[$key] ?? $_POST[$key] ?? $default));
}

function request_int(string $key, int $default = 0): int
{
    return (int) ($_GET[$key] ?? $_POST[$key] ?? $default);
}

function valid_date_or_null(?string $value): ?string
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    return $dt && $dt->format('Y-m-d') === $value ? $value : null;
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalize_language(string $language): string
{
    $language = strtolower(trim($language));
    if (in_array($language, ['ar', 'arabic'], true))
        return 'Arabic';
    if (in_array($language, ['en', 'english'], true))
        return 'English';
    return $language !== '' ? ucfirst($language) : 'Unknown';
}

function numeric_value($value): ?float
{
    if ($value === null)
        return null;
    if (is_numeric($value))
        return (float) $value;
    $text = trim((string) $value);
    if ($text === '')
        return null;
    if (preg_match('/-?\d+(?:\.\d+)?/', $text, $m)) {
        return (float) $m[0];
    }
    return null;
}

function answer_display(array $answer): string
{
    if (!empty($answer['answer_text']))
        return (string) $answer['answer_text'];
    if (!empty($answer['uploaded_file_name']))
        return (string) $answer['uploaded_file_name'];
    if (!empty($answer['answer_json'])) {
        $decoded = json_decode($answer['answer_json'], true);
        if (is_array($decoded)) {
            return implode(', ', array_map('strval', array_values($decoded)));
        }
        return (string) $answer['answer_json'];
    }
    return '';
}

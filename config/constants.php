<?php
declare(strict_types=1);

define('APP_TIMEZONE', 'Asia/Dubai');

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'rsi_business_suite');
define('DB_USER', 'root');
define('DB_PASSWORD', '');

define('ENABLE_JWT_AUTH', false);
define('JWT_SECRET_KEY', 'CHANGE_THIS_SECRET_KEY');
define('JWT_ALGORITHM', 'HS256');
define('JWT_USER_ID_CLAIM', 'UserID');

#$_SESSION['UserID'] = 1;
#$_SESSION['SESSION_USER_ID_KEY'] = 1;
define('SESSION_USER_ID_KEY', 'UserID');
define('SESSION_COMPANY_ID_KEY', 'CompanyID');
define('SESSION_BRANCH_ID_KEY', 'BranchID');

const DEFAULT_AUTH_USER_ID = 1;
const DEFAULT_COMPANY_ID = 1;
const DEFAULT_BRANCH_ID = 1;



define('ALLOW_CORS', true);
define('ALLOWED_ORIGIN', $_SERVER['HTTP_ORIGIN'] ?? '*');
define('ALLOW_CREDENTIALS', true);

date_default_timezone_set(APP_TIMEZONE);

define('UPLOAD_BASE_DIR', dirname(__DIR__) . '/api/uploads');
define('EMPLOYEE_UPLOAD_DIR', UPLOAD_BASE_DIR . '/employees');
define('EMPLOYEE_UPLOAD_WEB_PATH', '/api/uploads/employees');
define('EMPLOYEE_TEMPLATE_PATH', dirname(__DIR__) . '/api/assets/employee_upload_template.xlsx');
define('VISITOR_UPLOAD_DIR', UPLOAD_BASE_DIR . '/visitors');
define('VISITOR_UPLOAD_WEB_PATH', '/API/uploads/visitors');


//declare(strict_types=1);

// const DB_HOST = '127.0.0.1';
// const DB_PORT = 3306;
// const DB_NAME = 'rsi_vms_1';
// const DB_USER = 'root';
// const DB_PASSWORD = '';

// const ENABLE_JWT_AUTH = false;
// const JWT_SECRET_KEY = 'CHANGE_THIS_SECRET_KEY';
// const JWT_ALGORITHM = 'HS256';
// const JWT_ISSUER = 'RSI_VMS';

// const SESSION_USER_ID_KEY = 'UserID';
// const DEFAULT_AUTH_USER_ID = 1;

// const ALLOW_CORS = true;
// const ALLOWED_ORIGIN = '*';
// const ALLOW_CREDENTIALS = false;


<?php
declare(strict_types=1);



define('APP_TIMEZONE', 'Asia/Dubai');

defined('DB_HOST') || define('DB_HOST', '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', 3306);
defined('DB_NAME') || define('DB_NAME', 'rsi_vms_6');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASSWORD') || define('DB_PASSWORD', '');

define('ENABLE_JWT_AUTH', false);
define('JWT_SECRET_KEY', 'CHANGE_THIS_SECRET_KEY');
define('JWT_ALGORITHM', 'HS256');
define('JWT_USER_ID_CLAIM', 'UserID');

define('SESSION_USER_ID_KEY', 'UserID');
define('ALLOW_CORS', true);
define('ALLOWED_ORIGIN', '*');
define('ALLOW_CREDENTIALS', true);

date_default_timezone_set(APP_TIMEZONE);

// // Webservice Configuration
define('WS_BASE_URL', 'http://100.100.118.46/rsi-business-suite-backend/rsi-business-suite-webservices/webservice/?');
define('WS_USERNAME', 'WebserviceUser');
define('WS_PASSWORD', 'oqkq12345234'); // Using the one found in existing code, or user can change it

// // JWT Configuration
define('JWT_SECRET', 'your_super_secret_key_change_this_in_production');
define('JWT_EXPIRATION', 3600 * 24); // 24 hours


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

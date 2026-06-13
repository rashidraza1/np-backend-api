<?php
const DB_HOST = 'localhost';
const DB_NAME = 'rsi_business_suite';
const DB_USER = 'root';
const DB_PASS = '';


// define('DB_HOST', '127.0.0.1');
// define('DB_NAME', 'survey_system');
// define('DB_USER', 'root');
// define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// Frontend can call /api/survey_reports/report-summary.php by default.
define('SURVEY_REPORT_API_VERSION', '1.0.0');

// Safety limits. Export intentionally allows more rows than screen drill-down.
define('REPORT_SCREEN_LIMIT', 500);
define('REPORT_EXPORT_LIMIT', 50000);

// Optional: set this to your application name for exports.
define('REPORT_COMPANY_NAME', 'RSI Survey Management System');
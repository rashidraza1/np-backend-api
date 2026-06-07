<?php
declare(strict_types=1);
require_once __DIR__ . '/config/cors.php';
require_once __DIR__ . '/config/helpers.php';
$db = pdo();
$devices = $db->query("SELECT id, device_name AS name, branch_name AS branch, device_code AS code FROM devices WHERE is_active = 1 ORDER BY branch_name, device_name")->fetchAll();
$themes = $db->query("SELECT id, name, code, layout_mode AS layoutMode, language_mode AS languageMode, status FROM themes ORDER BY name")->fetchAll();
$branches = $db->query("SELECT DISTINCT branch_name AS name FROM devices WHERE branch_name IS NOT NULL AND branch_name <> '' ORDER BY branch_name")->fetchAll();
respond(['success'=>true,'data'=>['devices'=>$devices,'themes'=>$themes,'branches'=>$branches]]);

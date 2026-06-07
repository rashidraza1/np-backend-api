<?php
require_once __DIR__ . '/common/db.php';
$db = vms_get_db_connection();
$result = $db->query("SHOW CREATE PROCEDURE sp_vms_companies_list");
$row = $result->fetch_assoc();
echo $row['Create Procedure'];

$result = $db->query("SHOW CREATE PROCEDURE sp_vms_branches_list");
$row = $result->fetch_assoc();
echo "\n\n" . $row['Create Procedure'];

$result = $db->query("SHOW CREATE PROCEDURE sp_vms_departments_list");
$row = $result->fetch_assoc();
echo "\n\n" . $row['Create Procedure'];

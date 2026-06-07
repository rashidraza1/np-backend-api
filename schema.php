<?php
$db = new mysqli('127.0.0.1', 'root', '', 'rsi_vms_1');
$res = $db->query("SHOW CREATE TABLE vms_employees");
$row = $res->fetch_assoc();
echo $row['Create Table'];

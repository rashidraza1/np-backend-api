<?php
require_once __DIR__ . '/common/db.php';
$db = vms_get_db_connection();

// Alter database collation
if (!$db->query("ALTER DATABASE `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
    die("Failed to alter db: " . $db->error);
}

// Recreate procedures so they inherit the new database collation
$res = $db->query("SHOW PROCEDURE STATUS WHERE Db = DATABASE()");
if (!$res) die("Failed to list procs: " . $db->error);

$procs = [];
while ($row = $res->fetch_assoc()) {
    $procs[] = $row['Name'];
}

foreach ($procs as $proc) {
    $cRes = $db->query("SHOW CREATE PROCEDURE `$proc`");
    $cRow = $cRes->fetch_assoc();
    $createSql = $cRow['Create Procedure'];

    $db->query("DROP PROCEDURE IF EXISTS `$proc`");
    if (!$db->query($createSql)) {
        echo "Failed to recreate $proc: " . $db->error . "\n";
    } else {
        echo "Recreated $proc\n";
    }
}
echo "Done.\n";

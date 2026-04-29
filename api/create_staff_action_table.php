<?php
require_once 'db.php';

try {
    $sql = "CREATE TABLE IF NOT EXISTS ps_staff_action (
        TableID INT AUTO_INCREMENT PRIMARY KEY,
        KioskID INT NOT NULL,
        StaffID INT NOT NULL,
        LogType ENUM('1', '2', '3', '4', '5') NOT NULL COMMENT '1:Login, 2:Logout, 3:Cash Refill, 4:Maintenance, 5:Error Handling',
        Details TEXT,
        DateTime DATETIME NOT NULL,
        INDEX (KioskID),
        INDEX (StaffID),
        INDEX (LogType),
        INDEX (DateTime)
    )";
    
    $pdo->exec($sql);
    echo "Table ps_staff_action created successfully.\n";
} catch (PDOException $e) {
    echo "Error creating table: " . $e->getMessage() . "\n";
}

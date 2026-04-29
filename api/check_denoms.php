<?php
require_once 'db.php';
$stmt = $pdo->query('DESC ps_denominations');
foreach($stmt->fetchAll() as $row) {
    echo $row['Field'] . "\n";
}

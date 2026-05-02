<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

try {
    if (!isset($_GET['StaffActionID'])) {
        throw new Exception("Missing StaffActionID.");
    }
    $staffActionId = $_GET['StaffActionID'];

    // 1. Fetch Staff Action Info
    $stmt = $pdo->prepare("SELECT StaffID, KioskID, LogType FROM ps_staff_action WHERE TableID = :id");
    $stmt->execute([':id' => $staffActionId]);
    $action = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$action) {
        throw new Exception("Staff action not found.");
    }

    $staffId = $action['StaffID'];
    $kioskId = $action['KioskID'];
    $logType = (int) $action['LogType'];

    // 2. Determine Query Conditions based on LogType
    $whereConditions = [];
    $params = [':staffActionId' => $staffActionId];

    switch ($logType) {
        case 1: // Note Filling
            $whereConditions[] = "StaffID = :staffId";
            $whereConditions[] = "StaffActionID = :staffActionId";
            $whereConditions[] = "NoteStored = 1";
            $params[':staffId'] = $staffId;
            break;
        case 2: // Coin Filling
            $whereConditions[] = "StaffID = :staffId";
            $whereConditions[] = "StaffActionID = :staffActionId";
            $whereConditions[] = "Denomination = 1";
            $params[':staffId'] = $staffId;
            break;
        case 3: // Coin Payout
            $whereConditions[] = "EmptyPayoutStaffID = :staffId";
            $whereConditions[] = "CashBoxStatus = 1";
            $whereConditions[] = "Denomination = 1";
            $whereConditions[] = "StaffActionID = :staffActionId";
            $params[':staffId'] = $staffId;
            break;
        case 4: // Empty Payout
            $whereConditions[] = "EmptyPayoutStaffID = :staffId";
            $whereConditions[] = "NoteStored = 2";
            $whereConditions[] = "StaffActionID = :staffActionId";
            $params[':staffId'] = $staffId;
            break;
        case 5: // Cash Box Replacement
            $whereConditions[] = "EmptyPayoutStaffID = :staffId";
            $whereConditions[] = "CashBoxStatus = 1";
            $whereConditions[] = "StaffActionID = :staffActionId";
            $params[':staffId'] = $staffId;
            break;
        default:
            throw new Exception("Invalid LogType: $logType");
    }

    $whereStr = implode(" AND ", $whereConditions);

    // 3. Fetch Inventory Data
    // We use the same calculation logic as note_route_api.php but with specific filters
    $inventoryQuery = "SELECT 
                        Denomination,
                        SUM(CASE WHEN Status=0 AND CashBoxStatus=0 AND NoteStored=2 THEN 1 ELSE 0 END) as TotalMaster,
                        SUM(CASE WHEN CashBoxStatus=1 THEN 1 ELSE 0 END) as CashBoxReplacement,
                        SUM(CASE WHEN Status=1 AND CashBoxStatus=0 THEN 1 ELSE 0 END) as PayoutMaster,
                        SUM(CASE WHEN Status=0 AND CashBoxStatus=0 AND NoteStored=1 THEN 1 ELSE 0 END) as TotalRecycle
                      FROM ps_denominations 
                      WHERE $whereStr
                      GROUP BY Denomination";

    $invStmt = $pdo->prepare($inventoryQuery);
    $invStmt->execute($params);
    $inventoryRaw = $invStmt->fetchAll(PDO::FETCH_ASSOC);

    $inventoryMap = [];
    $availableDenominations = [5, 10, 20, 50, 100, 200, 500, 1000];

    foreach ($inventoryRaw as $row) {
        $val = (int) $row['Denomination'];
        if ($val === 1)
            continue; // Handle coin separately if needed, but the query might include it

        $totalMaster = (int) $row['TotalMaster'];
        $payoutMaster = (int) $row['PayoutMaster'];
        $rawRecycle = (int) $row['TotalRecycle'];

        if ($logType == 5) {

            $totalMaster = (int) $row['CashBoxReplacement'];

        }

        $recycleCount = max(0, $rawRecycle - $payoutMaster);
        $cashBox = $totalMaster;
        $totalNote = $cashBox + $recycleCount;
        $amount = $totalNote * $val;

        $inventoryMap[$val] = [
            'cashBox' => $cashBox,
            'coinCount' => 0,
            'recycleCount' => $recycleCount,
            'totalNote' => $totalNote,
            'amount' => $amount,
            'coinCountAmount' => 0
        ];
    }

    // 4. Handle Coin (Denomination 1) separately as per logic
    if ($logType == 2 || $logType == 3) {
        $coinQuery = "SELECT COUNT(*) as CountValue FROM ps_denominations WHERE $whereStr AND Denomination = 1";
        $coinStmt = $pdo->prepare($coinQuery);
        $coinStmt->execute($params);
        $coinCount = (int) $coinStmt->fetchColumn();

        $inventoryMap[1] = [
            'cashBox' => $coinCount,
            'coinCount' => $coinCount,
            'recycleCount' => 0,
            'totalNote' => $coinCount,
            'amount' => $coinCount * 1,
            'coinCountAmount' => $coinCount * 1
        ];
    }

    echo json_encode([
        'status' => 'SUCCESS',
        'logType' => $logType,
        'inventory' => $inventoryMap,
        'denominations' => $availableDenominations
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'ERROR',
        'message' => $e->getMessage()
    ]);
}

<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        if (!isset($_GET['KioskID'])) {
            throw new Exception("Missing KioskID.");
        }
        $kioskId = $_GET['KioskID'];

        $stmt = $pdo->prepare("SELECT route, id,NoteValue, RecycleCount FROM ps_note_routes WHERE KioskID = :kioskId and route > 0 ORDER BY route ASC");
        $stmt->execute([':kioskId' => $kioskId]);
        $routes = $stmt->fetchAll();

        // Standard UAE Denominations
        $availableDenominations = [5, 10, 20, 50, 100, 200, 500, 1000];

        // Fetch Inventory Logic
        $inventory = [];

        // Fetch Notes Inventory
        $inventoryQuery = "SELECT 
                            Denomination,
                            SUM(CASE WHEN Status=0 AND CashBoxStatus=0 AND NoteStored=2 THEN 1 ELSE 0 END) as TotalMaster,
                            SUM(CASE WHEN Status=1 AND CashBoxStatus=0 THEN 1 ELSE 0 END) as PayoutMaster,
                            SUM(CASE WHEN Status=0 AND CashBoxStatus=0 AND NoteStored=1 THEN 1 ELSE 0 END) as TotalRecycle
                          FROM ps_denominations 
                          WHERE KioskID = :kioskId AND Denomination IN (5, 10, 20, 50, 100, 200, 500, 1000)
                          GROUP BY Denomination";
        $invStmt = $pdo->prepare($inventoryQuery);
        $invStmt->execute([':kioskId' => $kioskId]);
        $inventoryRaw = $invStmt->fetchAll(PDO::FETCH_ASSOC);

        $inventoryMap = [];
        foreach ($inventoryRaw as $row) {
            $val = (int) $row['Denomination'];
            $totalMaster = (int) $row['TotalMaster'];
            $payoutMaster = (int) $row['PayoutMaster'];
            $rawRecycle = (int) $row['TotalRecycle'];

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

        // Fetch Coin Inventory (Denomination 1)
        $coinQuery = "SELECT COUNT(*) as CountValue FROM ps_denominations WHERE Denomination = 1 AND Status = 0 AND KioskID = :kioskId";
        $coinStmt = $pdo->prepare($coinQuery);
        $coinStmt->execute([':kioskId' => $kioskId]);
        $coinCount = $coinStmt->fetchColumn();

        $inventoryMap[1] = [
            'cashBox' => 0,
            'coinCount' => (int) $coinCount,
            'recycleCount' => 0,
            'totalNote' => (int) $coinCount,
            'amount' => 0,
            'coinCountAmount' => (int) $coinCount * 1
        ];

        echo json_encode([
            'status' => 'SUCCESS',
            'data' => $routes,
            'inventory' => $inventoryMap,
            'denominations' => $availableDenominations
        ]);

    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);

        $kioskId = $_GET['ID'] ?? $input['KioskID'] ?? null;
        $routes = $input['routes'] ?? [];

        if (!$kioskId || !is_array($routes)) {
            throw new Exception("Missing KioskID or invalid routes data.");
        }

        // Standard UAE Denominations
        $allNoteValues = [5, 10, 20, 50, 100, 200, 500, 1000];

        // Validation for duplicate values in selected routes
        $selectedValues = [];
        foreach ($routes as $routeData) {
            if (!empty($routeData['NoteValue'])) {
                $selectedValues[] = (int) $routeData['NoteValue'];
            }
        }
        if (count($selectedValues) !== count(array_unique($selectedValues))) {
            throw new Exception("Duplicate note values are not allowed.");
        }

        // Check all routes for the given KioskID. If ANY record has RecycleCount > 0, stop execution.
        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM ps_note_routes WHERE KioskID = :kioskId AND RecycleCount > 0");
        $checkStmt->execute([':kioskId' => $kioskId]);
        $hasRecycleCount = $checkStmt->fetchColumn() > 0;

        if ($hasRecycleCount) {
            echo json_encode([
                "status" => "ERROR",
                "message" => "The cassettes are not empty, please empty the cassettes in order to update the denomination"
            ]);
            exit;
        }

        $pdo->beginTransaction();

        // Prepare UPDATE statement for specific routes
        $sqlUpdateRoute = "UPDATE ps_note_routes 
                SET 
                RecycleCount = IF(NoteValue <=> :noteValueCheck, RecycleCount, 0),
                denomination = :denomination, 
                NoteValue = :noteValue,
                LastUpdated = CURRENT_TIMESTAMP
                WHERE KioskID = :kioskId AND route = :route";

        $stmtUpdateRoute = $pdo->prepare($sqlUpdateRoute);

        foreach ($routes as $routeData) {
            $route = $routeData['route'] ?? null;
            $noteValue = isset($routeData['NoteValue']) ? (int) $routeData['NoteValue'] : null;

            if ($route !== null) {
                $denomination = "0";
                if ($noteValue !== null && $noteValue > 0) {
                    $denomination = ($noteValue * 100) . ' AED';
                }

                $stmtUpdateRoute->execute([
                    ':kioskId' => $kioskId,
                    ':route' => $route,
                    ':noteValueCheck' => $noteValue,
                    ':noteValue' => $noteValue,
                    ':denomination' => $denomination
                ]);
            }
        }

        // Handle remaining unused note values for route = 0
        $unusedValues = array_values(array_diff($allNoteValues, $selectedValues));

        // Fetch route = 0 rows to update them individually
        $stmtFetchZero = $pdo->prepare("SELECT id, NoteValue FROM ps_note_routes WHERE KioskID = :kioskId AND route = 0 ORDER BY id ASC");
        $stmtFetchZero->execute([':kioskId' => $kioskId]);
        $zeroRows = $stmtFetchZero->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($zeroRows)) {
            $sqlUpdateById = "UPDATE ps_note_routes 
                    SET 
                    RecycleCount = IF(NoteValue <=> :noteValueCheck, RecycleCount, 0),
                    denomination = :denomination, 
                    NoteValue = :noteValue,
                    LastUpdated = CURRENT_TIMESTAMP
                    WHERE id = :id";
            $stmtUpdateById = $pdo->prepare($sqlUpdateById);

            foreach ($zeroRows as $index => $row) {
                $newValue = isset($unusedValues[$index]) ? $unusedValues[$index] : 0;
                $newDenomination = ($newValue > 0) ? ($newValue * 100) . ' AED' : "0";

                $stmtUpdateById->execute([
                    ':id' => $row['id'],
                    ':noteValueCheck' => $newValue,
                    ':noteValue' => $newValue,
                    ':denomination' => $newDenomination
                ]);
            }
        }

        $pdo->commit();

        echo json_encode([
            'status' => 'SUCCESS',
            'message' => 'Recycle notes updated successfully.'
        ]);
    } else {
        http_response_code(405);
        echo json_encode(['status' => 'ERROR', 'message' => 'Method not allowed']);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode([
        'status' => 'ERROR',
        'message' => $e->getMessage()
    ]);
}

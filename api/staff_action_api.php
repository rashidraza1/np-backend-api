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
        $kioskId = $_GET['KioskID'] ?? null;
        $staffId = $_GET['StaffID'] ?? null;
        $logType = $_GET['LogType'] ?? null;
        $startDate = $_GET['StartDate'] ?? null;
        $endDate = $_GET['EndDate'] ?? null;

        // Pagination
        $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 100; // Increased limit as it's a log
        $offset = ($page - 1) * $limit;

        $where = ["1=1"];
        $params = [];

        if ($kioskId) {
            $where[] = "sa.KioskID = :kioskId";
            $params[':kioskId'] = $kioskId;
        }
        if ($staffId) {
            $where[] = "sa.StaffID = :staffId";
            $params[':staffId'] = $staffId;
        }
        if ($logType) {
            $where[] = "sa.LogType = :logType";
            $params[':logType'] = $logType;
        }
        if ($startDate) {
            $where[] = "sa.DateTime >= :startDate";
            $params[':startDate'] = $startDate . " 00:00:00";
        }
        if ($endDate) {
            $where[] = "sa.DateTime <= :endDate";
            $params[':endDate'] = $endDate . " 23:59:59";
        }

        $whereStr = implode(" AND ", $where);

        // Get total count for pagination
        $countSql = "SELECT COUNT(*) FROM ps_staff_action sa WHERE $whereStr";
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $totalRows = $countStmt->fetchColumn();

        // Fetch data
        $sql = "SELECT 
                    sa.TableID,
                    sa.KioskID,
                    k.TitleEnglish as KioskName,
                    sa.StaffID,
                    s.FullName as StaffName,
                    sa.LogType,
                    sa.DateTime,
                    (SELECT SUM(d.Denomination) 
                     FROM ps_denominations d 
                     WHERE d.StaffActionID = sa.TableID
                     AND (
                         (sa.LogType = '1' AND d.NoteStored = 1 AND d.CashBoxStatus = 0) OR
                         (sa.LogType = '2' AND d.Denomination = 1) OR
                         (sa.LogType = '3' AND d.Denomination = 1 AND d.CashBoxStatus = 1) OR
                         (sa.LogType = '4' AND d.NoteStored = 2) OR
                         (sa.LogType = '5' AND d.CashBoxStatus = 1)
                     )
                    ) as TotalAmount
                FROM ps_staff_action sa
                LEFT JOIN general_kiosk_master k ON sa.KioskID = k.TableID
                LEFT JOIN ps_staffregistration s ON sa.StaffID = s.TableID
                WHERE $whereStr
                ORDER BY sa.DateTime DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $logs = $stmt->fetchAll();

        echo json_encode([
            'status' => 'SUCCESS',
            'data' => $logs,
            'pagination' => [
                'total' => $totalRows,
                'page' => $page,
                'limit' => $limit,
                'pages' => ceil($totalRows / $limit)
            ]
        ]);

    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);

        $kioskId = $input['KioskID'] ?? null;
        $staffId = $input['StaffID'] ?? null;
        $logType = $input['LogType'] ?? null;
        $dateTime = $input['DateTime'] ?? date('Y-m-d H:i:s');

        if (!$kioskId || !$staffId || !$logType) {
            throw new Exception("Missing required fields: KioskID, StaffID, LogType");
        }

        // Validate LogType
        if (!in_array($logType, ['1', '2', '3', '4', '5'])) {
            throw new Exception("Invalid LogType. Must be 1-5.");
        }

        $sql = "INSERT INTO ps_staff_action (KioskID, StaffID, LogType, DateTime) 
                VALUES (:kioskId, :staffId, :logType, :dateTime)";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':kioskId' => $kioskId,
            ':staffId' => $staffId,
            ':logType' => $logType,
            ':dateTime' => $dateTime
        ]);

        echo json_encode([
            'status' => 'SUCCESS',
            'message' => 'Staff action recorded successfully',
            'id' => $pdo->lastInsertId()
        ]);
    } else {
        http_response_code(405);
        echo json_encode(['status' => 'ERROR', 'message' => 'Method not allowed']);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'ERROR',
        'message' => $e->getMessage()
    ]);
}

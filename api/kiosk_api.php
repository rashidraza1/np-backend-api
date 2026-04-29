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
        // Fetch kiosk list or single kiosk
        $id = $_GET['id'] ?? null;
        $search = $_GET['search'] ?? '';

        if ($id) {
            $stmt = $pdo->prepare("SELECT TableID as id, TitleEnglish as name, TitleArabic, IsActive FROM general_kiosk_master WHERE TableID = :id");
            $stmt->execute([':id' => $id]);
            $kiosk = $stmt->fetch();
            echo json_encode(['success' => true, 'data' => $kiosk]);
        } else {
            $sql = "SELECT TableID as id, TitleEnglish as name, TitleArabic, IsActive FROM general_kiosk_master";
            if (!empty($search)) {
                $sql .= " WHERE TitleEnglish LIKE :search";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':search' => "%$search%"]);
            } else {
                $sql .= " ORDER BY TitleEnglish ASC";
                $stmt = $pdo->prepare($sql);
                $stmt->execute();
            }
            $kiosks = $stmt->fetchAll();
            echo json_encode(['success' => true, 'data' => $kiosks]);
        }
    } elseif ($method === 'POST') {
        // Update kiosk fields
        $input = json_decode(file_get_contents('php://input'), true);

        $id = $input['id'] ?? null;
        $name = $input['name'] ?? null;
        $titleArabic = $input['TitleArabic'] ?? null;
        $status = $input['status'] ?? null;

        if (!$id) {
            throw new Exception("Missing required field: id.");
        }

        $updates = [];
        $params = [':id' => $id];

        if ($name !== null) {
            $updates[] = "TitleEnglish = :name";
            $params[':name'] = $name;
        }
        if ($titleArabic !== null) {
            $updates[] = "TitleArabic = :titleArabic";
            $params[':titleArabic'] = $titleArabic;
        }
        if ($status !== null) {
            $updates[] = "IsActive = :status";
            $params[':status'] = ($status === "Active" || $status === "1" || $status === 1) ? "1" : "0";
        }

        if (empty($updates)) {
            throw new Exception("No fields provided for update.");
        }

        $sql = "UPDATE general_kiosk_master SET " . implode(", ", $updates) . " WHERE TableID = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        echo json_encode([
            'success' => true,
            'message' => 'Kiosk updated successfully.'
        ]);
    } else {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}

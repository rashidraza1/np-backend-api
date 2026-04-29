<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        if (isset($_GET['id'])) {
            // Get single staff
            $id = $_GET['id'];
            $stmt = $pdo->prepare("SELECT TableID as id, FullName, Email, EmpCode, PIN, Status FROM ps_staffregistration WHERE TableID = :id");
            $stmt->execute([':id' => $id]);
            $staff = $stmt->fetch();
            
            if ($staff) {
                echo json_encode(['status' => 'SUCCESS', 'data' => $staff]);
            } else {
                http_response_code(404);
                echo json_encode(['status' => 'ERROR', 'message' => 'Staff not found']);
            }
        } else {
            // List staff
            $search = $_GET['search'] ?? '';
            $status = $_GET['status'] ?? '';
            
            $sql = "SELECT TableID as id, FullName, Email, EmpCode, PIN, Status FROM ps_staffregistration WHERE 1=1";
            $params = [];
            
            if (!empty($search)) {
                $sql .= " AND (FullName LIKE :search1 OR Email LIKE :search2 OR EmpCode LIKE :search3)";
                $params[':search1'] = "%$search%";
                $params[':search2'] = "%$search%";
                $params[':search3'] = "%$search%";
            }
            if ($status !== '') {
                $sql .= " AND Status = :status";
                $params[':status'] = $status;
            }
            
            $sql .= " ORDER BY TableID DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $staffList = $stmt->fetchAll();
            
            echo json_encode(['status' => 'SUCCESS', 'data' => $staffList]);
        }
    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        
        $fullName = $input['FullName'] ?? null;
        $email = $input['Email'] ?? null;
        $empCode = $input['EmpCode'] ?? null;
        $pin = $input['PIN'] ?? null;
        $status = $input['Status'] ?? '1';
        $createdBy = $input['CreatedBy'] ?? 'Admin';
        
        if (!$fullName || !$email || !$empCode || !$pin) {
            throw new Exception("Missing required fields.");
        }
        
        // Check for duplicate Email or EmpCode
        $checkSql = "SELECT Email, EmpCode FROM ps_staffregistration WHERE Email = :email OR EmpCode = :empCode";
        $checkStmt = $pdo->prepare($checkSql);
        $checkStmt->execute([':email' => $email, ':empCode' => $empCode]);
        $existing = $checkStmt->fetch();
        
        if ($existing) {
            if ($existing['Email'] === $email) {
                throw new Exception("A staff member with this Email already exists.");
            }
            if ($existing['EmpCode'] === $empCode) {
                throw new Exception("A staff member with this EmpCode already exists.");
            }
        }
        
        $sql = "INSERT INTO ps_staffregistration (FullName, Email, EmpCode, PIN, Status, CreatedBy) VALUES (:fullName, :email, :empCode, :pin, :status, :createdBy)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':fullName' => $fullName,
            ':email' => $email,
            ':empCode' => $empCode,
            ':pin' => $pin,
            ':status' => $status,
            ':createdBy' => $createdBy
        ]);
        
        echo json_encode(['status' => 'SUCCESS', 'message' => 'Staff created successfully', 'id' => $pdo->lastInsertId()]);
    } elseif ($method === 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true);
        $id = $_GET['id'] ?? null;
        
        if (!$id) {
            throw new Exception("Missing staff ID.");
        }
        
        $updates = [];
        $params = [':id' => $id];
        
        if (isset($input['FullName'])) { $updates[] = "FullName = :fullName"; $params[':fullName'] = $input['FullName']; }
        if (isset($input['Email'])) { $updates[] = "Email = :email"; $params[':email'] = $input['Email']; }
        if (isset($input['EmpCode'])) { $updates[] = "EmpCode = :empCode"; $params[':empCode'] = $input['EmpCode']; }
        if (isset($input['PIN']) && trim($input['PIN']) !== '') { $updates[] = "PIN = :pin"; $params[':pin'] = $input['PIN']; }
        if (isset($input['Status'])) { $updates[] = "Status = :status"; $params[':status'] = $input['Status']; }
        
        $updates[] = "ModifiedBy = :modifiedBy"; 
        $params[':modifiedBy'] = $input['ModifiedBy'] ?? 'Admin';
        
        if (empty($updates)) {
            throw new Exception("No fields to update.");
        }
        
        // Check for duplicate Email or EmpCode if they are being updated
        if (isset($input['Email']) || isset($input['EmpCode'])) {
            $checkSql = "SELECT Email, EmpCode FROM ps_staffregistration WHERE (Email = :email OR EmpCode = :empCode) AND TableID != :id";
            $checkParams = [':id' => $id];
            // We use the input values if provided, otherwise we'd need to fetch the existing values
            // To be safe, we just check against the provided input values if they are in the request
            $checkEmail = $input['Email'] ?? null;
            $checkEmpCode = $input['EmpCode'] ?? null;
            
            // Adjust the query based on what's being updated
            if ($checkEmail && $checkEmpCode) {
                $checkParams[':email'] = $checkEmail;
                $checkParams[':empCode'] = $checkEmpCode;
            } elseif ($checkEmail) {
                $checkSql = "SELECT Email FROM ps_staffregistration WHERE Email = :email AND TableID != :id";
                $checkParams[':email'] = $checkEmail;
            } elseif ($checkEmpCode) {
                $checkSql = "SELECT EmpCode FROM ps_staffregistration WHERE EmpCode = :empCode AND TableID != :id";
                $checkParams[':empCode'] = $checkEmpCode;
            }
            
            $checkStmt = $pdo->prepare($checkSql);
            $checkStmt->execute($checkParams);
            $existing = $checkStmt->fetch();
            
            if ($existing) {
                if ($checkEmail && isset($existing['Email']) && $existing['Email'] === $checkEmail) {
                    throw new Exception("A staff member with this Email already exists.");
                }
                if ($checkEmpCode && isset($existing['EmpCode']) && $existing['EmpCode'] === $checkEmpCode) {
                    throw new Exception("A staff member with this EmpCode already exists.");
                }
            }
        }
        
        $sql = "UPDATE ps_staffregistration SET " . implode(', ', $updates) . " WHERE TableID = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        
        echo json_encode(['status' => 'SUCCESS', 'message' => 'Staff updated successfully']);
    } elseif ($method === 'DELETE') {
        $id = $_GET['id'] ?? null;
        
        if (!$id) {
            throw new Exception("Missing staff ID.");
        }
        
        $sql = "DELETE FROM ps_staffregistration WHERE TableID = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        
        echo json_encode(['status' => 'SUCCESS', 'message' => 'Staff deleted successfully']);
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

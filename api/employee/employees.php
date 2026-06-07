<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();

    switch ($action) {
        case 'list':
            $page = vms_read_page($_GET);
            $pageSize = vms_read_page_size($_GET);
            $sortKey = vms_allowed_sort_key(vms_read_string($_GET, 'sortKey', 'nameEn'), ['code', 'company', 'nameEn', 'designation', 'email', 'mobile', 'status'], 'nameEn');
            $sortDir = vms_allowed_sort_dir(vms_read_string($_GET, 'sortDir', 'asc'));
            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_employees_list(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'siiissssiiis',
                [
                    vms_read_string($_GET, 'search'),
                    vms_read_int($_GET, 'companyId'),
                    vms_read_int($_GET, 'branchId'),
                    vms_read_int($_GET, 'departmentId'),
                    vms_read_string($_GET, 'status', 'all'),
                    vms_read_string($_GET, 'hostFilter', 'all'),
                    vms_read_string($_GET, 'companyAssignmentFilter', 'all'),
                    vms_read_string($_GET, 'branchAssignmentFilter', 'all'),
                    $page,
                    $pageSize,
                    $sortKey,
                    $sortDir,
                ]
            );
            $totalCount = !empty($rows) ? (int) ($rows[0]['TotalRecords'] ?? count($rows)) : 0;
            vms_send_success($rows, 'Employees loaded successfully.', ['page' => $page, 'pageSize' => $pageSize, 'totalCount' => $totalCount]);
            break;

        case 'save':
            $userId = vms_get_authenticated_user_id(true);
            
            $photoFileName = vms_read_string($request, 'EmployeePhotoFileName');
            $photoFilePath = vms_read_string($request, 'EmployeePhotoFilePath');

            if (isset($_FILES['EmployeePhoto']) && is_uploaded_file((string) ($_FILES['EmployeePhoto']['tmp_name'] ?? ''))) {
                $savedFile = vms_save_uploaded_file($_FILES['EmployeePhoto'], EMPLOYEE_UPLOAD_DIR, 'employee_');
                $photoFileName = $savedFile['originalName'];
                $photoFilePath = $savedFile['webPath'];
            }

            $rows = vms_exec_procedure(
                $db,
                'CALL sp_vms_employee_save(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'isssiiisssssssssisi',
                [
                    vms_read_int($request, 'EmployeeID'),
                    vms_read_string($request, 'CompanyAssignment', 'company'),
                    vms_read_int($request, 'CompanyID'),
                    vms_read_string($request, 'BranchAssignment', 'all'),
                    vms_read_int($request, 'BranchID'),
                    vms_read_int($request, 'DepartmentID'),
                    vms_read_string($request, 'EmployeeCode'),
                    vms_read_string($request, 'EmployeeName'),
                    vms_read_string($request, 'Gender', 'Male'),
                    vms_read_string($request, 'Email'),
                    vms_numeric_only(vms_read_string($request, 'DirectLine')),
                    vms_numeric_only(vms_read_string($request, 'Ext')),
                    vms_numeric_only(vms_read_string($request, 'MobileNo')),
                    vms_read_string($request, 'Designation'),
                    $photoFileName,
                    $photoFilePath,
                    vms_read_int($request, 'IsHost', 1),
                    vms_read_string($request, 'Status', 'Active'),
                    $userId,
                ]
            );
            vms_send_success($rows, 'Employee saved successfully.');
            break;

        case 'toggle_status':
            $userId = vms_get_authenticated_user_id(true);
            vms_exec_procedure(
                $db,
                'CALL sp_vms_employee_toggle_status(?, ?, ?)',
                'isi',
                [
                    vms_read_int($request, 'EmployeeID'),
                    vms_read_string($request, 'Status', 'Active'),
                    $userId,
                ]
            );
            vms_send_success([], 'Employee status updated successfully.');
            break;

        case 'delete':
            $userId = vms_get_authenticated_user_id(true);
            vms_exec_procedure($db, 'CALL sp_vms_employee_delete(?, ?)', 'ii', [vms_read_int($request, 'EmployeeID'), $userId]);
            vms_send_success([], 'Employee deleted successfully.');
            break;

        case 'upload_photo':
            $userId = vms_get_authenticated_user_id(true);
            $employeeId = vms_read_int($_POST, 'EmployeeID', 0);
            if ($employeeId <= 0) {
                vms_send_error('Valid EmployeeID is required.');
            }
            if (!isset($_FILES['EmployeePhoto'])) {
                vms_send_error('Employee photo file is required.');
            }
            //echo EMPLOYEE_UPLOAD_DIR;
            $savedFile = vms_save_uploaded_file($_FILES['EmployeePhoto'], EMPLOYEE_UPLOAD_DIR, 'employee_');
            $statement = $db->prepare('UPDATE vms_employees SET EmployeePhotoFileName = ?, EmployeePhotoFilePath = ?, modifiedby = ?, modicationdatetime = NOW() WHERE EmployeeID = ?');
            $statement->bind_param('ssii', $savedFile['originalName'], $savedFile['webPath'], $userId, $employeeId);
            $statement->execute();
            $statement->close();

            $statement = $db->prepare('SELECT e.EmployeeID, e.EmployeeCode, e.EmployeeName, e.Gender, e.Email, e.DirectLine, e.Ext, e.MobileNo, e.Designation, e.EmployeePhotoFileName, e.EmployeePhotoFilePath, e.CompanyAssignment, e.CompanyID, c.CompanyNameEnglish, e.BranchAssignment, e.BranchID, b.BranchNameEnglish, e.DepartmentID, d.DepartmentNameEnglish, e.IsHost, e.Status FROM vms_employees e LEFT JOIN vms_companies c ON c.TableID = e.CompanyID LEFT JOIN vms_branches b ON b.TableID = e.BranchID LEFT JOIN vms_departments d ON d.TableID = e.DepartmentID WHERE e.EmployeeID = ? LIMIT 1');
            $statement->bind_param('i', $employeeId);
            $statement->execute();
            $result = $statement->get_result();
            $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
            if ($result instanceof mysqli_result) {
                $result->free();
            }
            $statement->close();
            vms_send_success($row ? [$row] : [], 'Employee photo updated successfully.');
            break;

        case 'import':
            $userId = vms_get_authenticated_user_id(true);
            if (!isset($_FILES['EmployeeExcel'])) {
                vms_send_error('Excel file is required.');
            }
            $fileInfo = $_FILES['EmployeeExcel'];
            if (!is_uploaded_file((string) ($fileInfo['tmp_name'] ?? ''))) {
                vms_send_error('Valid Excel file is required.');
            }



            $rows = vms_parse_xlsx_rows((string) $fileInfo['tmp_name']);
            $added = 0;
            $updated = 0;
            $discarded = 0;
            $errors = [];
            $rowIndex = 1;

            //print_r($rows);
            foreach ($rows as $row) {
                $rowIndex++;
                $companyAssignmentText = strtolower(trim((string) ($row['Company Assignment'] ?? 'Specific Company')));
                $branchAssignmentText = strtolower(trim((string) ($row['Branch Assignment'] ?? 'All Branches')));
                $companyAssignment = in_array($companyAssignmentText, ['all', 'all companies', 'all companies only'], true) ? 'all' : 'company';
                $branchAssignment = in_array($branchAssignmentText, ['branch', 'specific branch', 'specific branch only'], true) ? 'branch' : 'all';

                $employeeCode = trim((string) ($row['Employee Code'] ?? ''));
                $employeeName = trim((string) ($row['Employee Name'] ?? ''));
                $gender = trim((string) ($row['Gender'] ?? 'Male'));
                $designation = trim((string) ($row['Designation'] ?? ''));
                $email = trim((string) ($row['Email'] ?? ''));
                $directLine = vms_numeric_only(trim((string) ($row['Direct Line'] ?? '')));
                $ext = vms_numeric_only(trim((string) ($row['Ext'] ?? '')));
                $mobileNo = vms_numeric_only(trim((string) ($row['Mobile #'] ?? '')));
                $employeeTypeText = strtolower(trim((string) ($row['Employee Type'] ?? 'Host Enabled')));
                $status = trim((string) ($row['Status'] ?? 'Active'));
                $photoFileName = trim((string) ($row['Employee Photo File Name'] ?? ''));

                if ($employeeCode === '' || $employeeName === '' || $designation === '' || $email === '' || $directLine === '') {
                    $errors[] = "Row {$rowIndex}: Missing required fields (Employee Code, Name, Designation, Email, or Direct Line).";
                    $discarded++;
                    continue;
                }

                $companyId = 0;
                $branchId = 0;
                $departmentId = 0;

                if ($companyAssignment === 'company') {


                    $companyId = vms_lookup_company_id_by_name($db, trim((string) ($row['Company'] ?? '')));
                    $departmentId = vms_lookup_department_id_by_name($db, $companyId, trim((string) ($row['Department'] ?? '')));
                    if ($companyId <= 0 || $departmentId <= 0) {
                        $errors[] = "Row {$rowIndex}: Invalid Company ('" . trim((string) ($row['Company'] ?? '')) . "') or Department ('" . trim((string) ($row['Department'] ?? '')) . "').";
                        $discarded++;
                        continue;
                    }
                    if ($branchAssignment === 'branch') {
                        $branchId = vms_lookup_branch_id_by_name($db, $companyId, trim((string) ($row['Branch'] ?? '')));
                        if ($branchId <= 0) {
                            $errors[] = "Row {$rowIndex}: Invalid Branch ('" . trim((string) ($row['Branch'] ?? '')) . "').";
                            $discarded++;
                            continue;
                        }
                    }
                }

                $isHost = in_array($employeeTypeText, ['host enabled', 'host', 'yes', '1'], true) ? 1 : 0;
                $normalizedStatus = strtolower($status) === 'inactive' ? 'Inactive' : 'Active';
                $normalizedGender = strtolower($gender) === 'female' ? 'Female' : 'Male';

                $statement = $db->prepare('SELECT EmployeeID, Email FROM vms_employees WHERE EmployeeCode = ? LIMIT 1');
                $statement->bind_param('s', $employeeCode);
                $statement->execute();
                $result = $statement->get_result();

                $existingByCode = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
                if ($result instanceof mysqli_result) {
                    $result->free();
                }
                $statement->close();

                $existingId = (int) ($existingByCode['EmployeeID'] ?? 0);

                $statement = $db->prepare('SELECT EmployeeID FROM vms_employees WHERE Email = ? AND EmployeeID <> ? LIMIT 1');
                $statement->bind_param('si', $email, $existingId);
                $statement->execute();
                $result = $statement->get_result();
                $emailConflict = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
                if ($result instanceof mysqli_result) {
                    $result->free();
                }
                $statement->close();

                if ($emailConflict) {
                    $errors[] = "Row {$rowIndex}: Email '{$email}' already exists for another employee.";
                    $discarded++;
                    continue;
                }

                $companyId = $companyId === 0 ? null : $companyId;
                $branchId = $branchId === 0 ? null : $branchId;
                $departmentId = $departmentId === 0 ? null : $departmentId;

                if ($existingId > 0) {
                    $statement = $db->prepare('UPDATE vms_employees SET CompanyAssignment = ?, CompanyID = ?, BranchAssignment = ?, BranchID = ?, DepartmentID = ?, EmployeeName = ?, Gender = ?, Email = ?, DirectLine = ?, Ext = ?, MobileNo = ?, Designation = ?, IsHost = ?, Status = ?, EmployeePhotoFileName = ?, modifiedby = ?, modicationdatetime = NOW() WHERE EmployeeID = ?');
                    $statement->bind_param('sisiisssssssisiii', $companyAssignment, $companyId, $branchAssignment, $branchId, $departmentId, $employeeName, $normalizedGender, $email, $directLine, $ext, $mobileNo, $designation, $isHost, $normalizedStatus, $photoFileName, $userId, $existingId);
                    $statement->execute();
                    $statement->close();
                    $updated++;
                } else {
                    echo $branchId;
                    $statement = $db->prepare('INSERT INTO vms_employees (EmployeeCode, EmployeeName, Gender, Email, DirectLine, Ext, MobileNo, Designation, EmployeePhotoFileName, EmployeePhotoFilePath, CompanyAssignment, CompanyID, BranchAssignment, BranchID, DepartmentID, IsHost, Status, createdby, creationdateitme, modifiedby, modicationdatetime) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, NOW())');
                    $emptyPhotoPath = '';
                    $statement->bind_param('sssssssssssisiisiii', $employeeCode, $employeeName, $normalizedGender, $email, $directLine, $ext, $mobileNo, $designation, $photoFileName, $emptyPhotoPath, $companyAssignment, $companyId, $branchAssignment, $branchId, $departmentId, $isHost, $normalizedStatus, $userId, $userId);
                    $statement->execute();
                    $statement->close();
                    $added++;
                }
            }

            vms_send_success([], sprintf('%d new employees added / %d employees updated / %d employees discarded', $added, $updated, $discarded), [
                'added' => $added,
                'updated' => $updated,
                'discarded' => $discarded,
                'errors' => $errors,
            ]);
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

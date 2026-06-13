<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/suite_auth.php';

try {
    $token = suite_auth_read_bearer_token();
    if ($token === '') {
        respond([
            'status' => true,
            'data' => [],
        ]);
    }

    $claims = suite_auth_validate_access_token($token);
    if (!is_array($claims)) {
        respond([
            'status' => true,
            'data' => [],
        ]);
    }

    $userTableID = (int)($claims['userTableID'] ?? $claims['sub'] ?? 0);
    if ($userTableID <= 0) {
        respond([
            'status' => true,
            'data' => [],
        ]);
    }

    $rows = suite_auth_call_procedure('sp_suite_get_user_permissions', [$userTableID]);

    $grouped = [];
    foreach ($rows as $row) {
        $menuTitle = (string)($row['MenuTitle'] ?? '');
        $featureTitle = (string)($row['FeatureName'] ?? '');
        $permissionCode = strtoupper((string)($row['PermissionCode'] ?? ''));
        if ($menuTitle === '' || $featureTitle === '' || $permissionCode === '') {
            continue;
        }

        if (!isset($grouped[$menuTitle])) {
            $grouped[$menuTitle] = [
                'ModuleTitleEnglish' => $menuTitle,
                'Features' => [],
            ];
        }

        if (!isset($grouped[$menuTitle]['Features'][$featureTitle])) {
            $grouped[$menuTitle]['Features'][$featureTitle] = [
                'FeatureTitleEnglish' => $featureTitle,
                'ReadPermission' => 0,
                'AddPermission' => 0,
                'EditPermission' => 0,
                'DeletePermission' => 0,
                'PrintPermission' => 0,
                'ExportPermission' => 0,
                'ApprovePermission' => 0,
                'CheckInPermission' => 0,
                'CheckOutPermission' => 0,
            ];
        }

        $map = [
            'VIEW' => 'ReadPermission',
            'ADD' => 'AddPermission',
            'EDIT' => 'EditPermission',
            'DELETE' => 'DeletePermission',
            'PRINT' => 'PrintPermission',
            'EXPORT' => 'ExportPermission',
            'APPROVE' => 'ApprovePermission',
            'CHECK_IN' => 'CheckInPermission',
            'CHECK_OUT' => 'CheckOutPermission',
        ];

        if (isset($map[$permissionCode])) {
            $grouped[$menuTitle]['Features'][$featureTitle][$map[$permissionCode]] = 1;
        }
    }

    $result = [];
    foreach ($grouped as $module) {
        $module['Features'] = array_values($module['Features']);
        $result[] = $module;
    }

    respond([
        'status' => true,
        'data' => $result,
    ]);
} catch (Throwable $e) {
    respond([
        'status' => false,
        'message' => 'An error occurred: ' . $e->getMessage(),
    ], 500);
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/../../common/db.php';
require_once __DIR__ . '/../../common/functions.php';
require_once __DIR__ . '/../../common/auth.php';

vms_handle_preflight();

function reporting_csv(array $source, string $key): string
{
    if (!array_key_exists($key, $source)) {
        return '';
    }

    $value = $source[$key];
    if (is_array($value)) {
        $clean = array_values(array_filter(array_map(static fn($item): string => trim((string) $item), $value), static fn($item): bool => $item !== ''));
        return implode(',', $clean);
    }

    return trim((string) $value);
}

function reporting_first_rows(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    return vms_exec_procedure($db, $sql, $types, $params);
}

vms_try(function (): void {
    $db = vms_get_db_connection();
    $action = vms_get_action();
    $request = vms_get_request_data();

    $sessionCompanyId = vms_get_authenticated_company_id(true);
    $sessionBranchId = vms_get_authenticated_branch_id(true);

    switch ($action) {
        case 'bootstrap':
            $categories = reporting_first_rows($db, 'CALL sp_vms_report_categories_list()');
            $reports = reporting_first_rows($db, 'CALL sp_vms_report_catalog_list(?)', 's', ['']);

            $companies = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['companies', $sessionCompanyId, $sessionBranchId]);
            $branches = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['branches', $sessionCompanyId, $sessionBranchId]);
            $departments = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['departments', $sessionCompanyId, $sessionBranchId]);
            $hosts = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['hosts', $sessionCompanyId, $sessionBranchId]);
            $visitorCategories = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['visitor_categories', $sessionCompanyId, $sessionBranchId]);
            $visitPurposes = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['visit_purposes', $sessionCompanyId, $sessionBranchId]);
            $statuses = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['statuses', $sessionCompanyId, $sessionBranchId]);
            $sources = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['sources', $sessionCompanyId, $sessionBranchId]);
            $channels = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['channels', $sessionCompanyId, $sessionBranchId]);
            $siteTypes = reporting_first_rows($db, 'CALL sp_vms_report_filter_options(?, ?, ?)', 'sii', ['site_types', $sessionCompanyId, $sessionBranchId]);

            vms_send_success([
                'categories' => $categories,
                'reports' => $reports,
                'companies' => $companies,
                'branches' => $branches,
                'departments' => $departments,
                'hosts' => $hosts,
                'visitorCategories' => $visitorCategories,
                'visitPurposes' => $visitPurposes,
                'statuses' => $statuses,
                'sources' => $sources,
                'channels' => $channels,
                'siteTypes' => $siteTypes,
            ], 'Reporting bootstrap loaded successfully.');
            break;

        case 'run':
            $reportName = vms_read_string($request, 'reportName');
            if ($reportName === '') {
                vms_send_error('Report name is required.');
            }

            $reportType = vms_read_string($request, 'reportType', 'Summary');
            $outputView = vms_read_string($request, 'outputView', 'Textual');
            $graphType = vms_read_string($request, 'graphType', 'Bar Chart');

            $companyCsv = reporting_csv($request, 'companyIds');
            $branchCsv = reporting_csv($request, 'branchIds');
            $departmentCsv = reporting_csv($request, 'departmentIds');
            $hostCsv = reporting_csv($request, 'hostIds');
            $visitorCategoryCsv = reporting_csv($request, 'visitorCategoryIds');
            $purposeCsv = reporting_csv($request, 'purposeIds');
            $statusCsv = reporting_csv($request, 'statuses');
            $sourceCsv = reporting_csv($request, 'sources');
            $channelCsv = reporting_csv($request, 'channels');
            $siteTypeCsv = reporting_csv($request, 'siteTypes');
            $fromDate = vms_read_string($request, 'fromDate');
            $toDate = vms_read_string($request, 'toDate');

            $rows = reporting_first_rows(
                $db,
                'CALL sp_vms_report_run_textual(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'ssssssssssssssii',
                [
                    $reportName,
                    $reportType,
                    $companyCsv,
                    $branchCsv,
                    $departmentCsv,
                    $hostCsv,
                    $visitorCategoryCsv,
                    $purposeCsv,
                    $statusCsv,
                    $sourceCsv,
                    $channelCsv,
                    $siteTypeCsv,
                    $fromDate,
                    $toDate,
                    $sessionCompanyId,
                    $sessionBranchId,
                ]
            );

            $graphRows = reporting_first_rows(
                $db,
                'CALL sp_vms_report_run_graphical(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'ssssssssssssssssii',
                [
                    $reportName,
                    $reportType,
                    $outputView,
                    $graphType,
                    $companyCsv,
                    $branchCsv,
                    $departmentCsv,
                    $hostCsv,
                    $visitorCategoryCsv,
                    $purposeCsv,
                    $statusCsv,
                    $sourceCsv,
                    $channelCsv,
                    $siteTypeCsv,
                    $fromDate,
                    $toDate,
                    $sessionCompanyId,
                    $sessionBranchId,
                ]
            );

            $summary = reporting_first_rows(
                $db,
                'CALL sp_vms_report_run_summary(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'ssssssssssssssii',
                [
                    $reportName,
                    $companyCsv,
                    $branchCsv,
                    $departmentCsv,
                    $hostCsv,
                    $visitorCategoryCsv,
                    $purposeCsv,
                    $statusCsv,
                    $sourceCsv,
                    $channelCsv,
                    $siteTypeCsv,
                    $fromDate,
                    $toDate,
                    '',
                    $sessionCompanyId,
                    $sessionBranchId,
                ]
            );

            $columns = [];
            if (!empty($rows)) {
                $columns = array_keys($rows[0]);
            }

            vms_send_success([
                'rows' => $rows,
                'columns' => $columns,
                'graphRows' => $graphRows,
                'summary' => array_map(static fn(array $row): array => [
                    'label' => (string) ($row['Label'] ?? ''),
                    'value' => (string) ($row['Value'] ?? ''),
                ], $summary),
            ], 'Report generated successfully.');
            break;

        default:
            vms_send_error('Unsupported action supplied.', 400);
    }
});

<?php
declare(strict_types=1);

require_once __DIR__ . '/vms_qr_helper.php';

if (!function_exists('vms_visit_invitation_subject')) {
    function vms_visit_invitation_subject(array $visit): string
    {
        $companyName = trim((string) ($visit['company_name'] ?? 'RSI Concepts'));
        $visitDate = trim((string) ($visit['visit_date'] ?? 'Date'));
        $visitTime = trim((string) ($visit['visit_time'] ?? 'Time'));
        return sprintf('%s Visit Invitation - %s / %s', $companyName, $visitDate, $visitTime);
    }
}

if (!function_exists('vms_visit_invitation_plain')) {
    function vms_visit_invitation_plain(array $visit): string
    {
        $visitorName = trim((string) ($visit['visitor_name'] ?? 'Visitor'));
        $companyName = trim((string) ($visit['company_name'] ?? 'RSI Concepts'));
        $branchName = trim((string) ($visit['branch_name'] ?? '-'));
        $hostName = trim((string) ($visit['host_name'] ?? '-'));
        $visitDate = trim((string) ($visit['visit_date'] ?? '-'));
        $visitTime = trim((string) ($visit['visit_time'] ?? '-'));
        $visitId = trim((string) ($visit['visit_id'] ?? ''));
        $qrValue = trim((string) ($visit['qr_value'] ?? $visitId));

        return "Dear {$visitorName},\n\n"
            . "Thank you for submitting your details. Please find your visit invitation details below. "
            . "Please keep this email with you and present the QR code at the security desk for quick check-in.\n\n"
            . "Visit Date: {$visitDate}\n"
            . "Visit Time: {$visitTime}\n"
            . "Company: {$companyName}\n"
            . "Branch: {$branchName}\n"
            . "Host: {$hostName}\n"
            . "Visit ID: {$visitId}\n\n"
            . "Thanks and regards,\n{$companyName}";
    }
}

if (!function_exists('vms_visit_invitation_html')) {
    function vms_visit_invitation_html(array $visit): string
    {
        $visitorName = htmlspecialchars(trim((string) ($visit['visitor_name'] ?? 'Visitor')), ENT_QUOTES, 'UTF-8');
        $companyName = htmlspecialchars(trim((string) ($visit['company_name'] ?? 'RSI Concepts')), ENT_QUOTES, 'UTF-8');
        $branchName = htmlspecialchars(trim((string) ($visit['branch_name'] ?? '-')), ENT_QUOTES, 'UTF-8');
        $hostName = htmlspecialchars(trim((string) ($visit['host_name'] ?? '-')), ENT_QUOTES, 'UTF-8');
        $visitDate = htmlspecialchars(trim((string) ($visit['visit_date'] ?? '-')), ENT_QUOTES, 'UTF-8');
        $visitTime = htmlspecialchars(trim((string) ($visit['visit_time'] ?? '-')), ENT_QUOTES, 'UTF-8');
        $visitId = htmlspecialchars(trim((string) ($visit['visit_id'] ?? '')), ENT_QUOTES, 'UTF-8');
        $qrValueRaw = trim((string) ($visit['qr_value'] ?? $visitId));
        $qrValue = htmlspecialchars($qrValueRaw, ENT_QUOTES, 'UTF-8');
        $qrUrl = htmlspecialchars(vms_qr_image_url($qrValueRaw), ENT_QUOTES, 'UTF-8');

        $rows = [
            ['Visit Date', $visitDate],
            ['Visit Time', $visitTime],
            ['Company', $companyName],
            ['Branch', $branchName],
            ['Host', $hostName],
            ['Visit ID', $visitId],
        ];

        $rowsHtml = '';
        foreach ($rows as [$label, $value]) {
            $rowsHtml .= '<tr>'
                . '<td style="padding:12px 14px;border-bottom:1px solid #e6eef5;color:#5b7184;font-size:14px;font-weight:700;">' . $label . '</td>'
                . '<td style="padding:12px 14px;border-bottom:1px solid #e6eef5;color:#173a57;font-size:14px;font-weight:800;text-align:right;">' . $value . '</td>'
                . '</tr>';
        }

        return '<!DOCTYPE html>'
            . '<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8" /></head>'
            . '<body style="margin:0;padding:24px;background:#eef3f8;font-family:Arial,Helvetica,sans-serif;color:#1f3347;">'
            . '<div style="max-width:860px;margin:0 auto;background:#ffffff;border:1px solid #d8e2ec;border-radius:28px;overflow:hidden;box-shadow:0 22px 55px rgba(15,23,42,0.08);">'
            . '<div style="background:linear-gradient(90deg,#0d6aa7 0%,#08b7c9 100%);padding:22px 24px;color:#ffffff;">'
            . '<div style="display:flex;align-items:center;gap:14px;">'
            . '<div style="width:58px;height:58px;border-radius:16px;background:rgba(255,255,255,0.18);display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:800;letter-spacing:0.04em;">RSI</div>'
            . '<div><div style="font-size:24px;font-weight:800;">RSI Visitor Management System</div><div style="margin-top:4px;font-size:14px;opacity:0.94;">Visitor Invitation Details</div></div>'
            . '</div></div>'
            . '<div style="padding:28px;">'
            . '<div style="padding:22px 20px;border-radius:22px;background:linear-gradient(180deg,#ffffff 0%,#f8fbff 100%);border:1px solid #dde8f1;">'
            . '<p style="margin:0 0 8px;color:#4e657a;font-size:15px;line-height:1.7;">Dear <strong>' . $visitorName . '</strong>,</p>'
            . '<p style="margin:0;color:#4e657a;font-size:15px;line-height:1.7;">Thank you for submitting your details. Please find your visit invitation details below. Please keep this email with you and present the QR code at the security desk for quick check-in.</p>'
            . '</div>'
            . '<div style="display:grid;grid-template-columns:1.2fr 0.8fr;gap:18px;margin-top:22px;">'
            . '<div>'
            . '<div style="border:1px solid #dde8f1;border-radius:22px;background:#ffffff;padding:20px;">'
            . '<div style="display:inline-flex;align-items:center;gap:10px;color:#0d6aa7;font-size:18px;font-weight:800;margin-bottom:16px;">Visit Details</div>'
            . '<table style="width:100%;border-collapse:collapse;">' . $rowsHtml . '</table>'
            . '</div>'
            . '<div style="margin-top:18px;border:1px solid #f5e2b8;border-radius:22px;background:linear-gradient(180deg,#fffdf6 0%,#fff9eb 100%);padding:20px;">'
            . '<div style="color:#9a6a00;font-size:16px;font-weight:800;margin-bottom:8px;">Important Note</div>'
            . '<p style="margin:0;color:#7b6226;font-size:14px;line-height:1.65;">Please arrive a few minutes before your scheduled time. The QR code below will be scanned at the security check in to complete your entry.</p>'
            . '</div></div>'
            . '<div>'
            . '<div style="height:100%;border:1px solid #dde8f1;border-radius:22px;background:linear-gradient(180deg,#ffffff 0%,#f8fbff 100%);padding:20px;text-align:center;">'
            . '<img src="' . $qrUrl . '" alt="Visit QR Code" style="width:250px;height:250px;border-radius:22px;border:1px solid #dce8f3;background:#ffffff;padding:10px;box-sizing:border-box;display:block;margin:0 auto;" />'
            . '</div></div>'
            . '</div>'
            . '<div style="border-top:1px solid #e6eef5;padding-top:18px;display:grid;gap:4px;color:#50677c;font-size:15px;margin-top:22px;">'
            . '<p style="margin:0;">Thanks and regards,</p>'
            . '<strong style="color:#173a57;font-size:16px;">' . $companyName . '</strong>'
            . '<span style="color:#6a8093;font-size:14px;">Visitor Management Team</span>'
            . '</div></div></div></body></html>';
    }
}

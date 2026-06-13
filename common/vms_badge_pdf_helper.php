<?php
declare(strict_types=1);

require_once __DIR__ . '/vms_qr_helper.php';

if (!function_exists('vms_badge_escape_pdf_text')) {
    function vms_badge_escape_pdf_text(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $safe = $converted !== false ? $converted : $text;
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $safe);
    }
}

if (!function_exists('vms_badge_limit_text')) {
    function vms_badge_limit_text(string $text, int $maxLength): string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '-';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($trimmed) <= $maxLength) {
                return $trimmed;
            }
            return rtrim(mb_substr($trimmed, 0, max(0, $maxLength - 1))) . '…';
        }
        if (strlen($trimmed) <= $maxLength) {
            return $trimmed;
        }
        return rtrim(substr($trimmed, 0, max(0, $maxLength - 3))) . '...';
    }
}

if (!function_exists('vms_badge_parse_date')) {
    function vms_badge_parse_date(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $formats = [
            'Y-m-d',
            'Y-m-d H:i:s',
            'd M Y',
            'd/m/Y',
            'd-m-Y',
            DateTimeInterface::ATOM,
        ];

        foreach ($formats as $format) {
            $dt = DateTimeImmutable::createFromFormat($format, $value);
            if ($dt instanceof DateTimeImmutable) {
                return $dt;
            }
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }

        return (new DateTimeImmutable())->setTimestamp($timestamp);
    }
}

if (!function_exists('vms_badge_day_suffix')) {
    function vms_badge_day_suffix(int $day): string
    {
        if ($day >= 11 && $day <= 13) {
            return 'th';
        }
        return match ($day % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }
}

if (!function_exists('vms_badge_format_filename_date')) {
    function vms_badge_format_filename_date(?DateTimeImmutable $date): string
    {
        $date = $date ?? new DateTimeImmutable();
        $day = (int) $date->format('j');
        return sprintf('%d%s %s %s', $day, vms_badge_day_suffix($day), $date->format('F'), $date->format('Y'));
    }
}

if (!function_exists('vms_badge_safe_filename_base')) {
    function vms_badge_safe_filename_base(string $value): string
    {
        $value = trim($value);
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $safe = $converted !== false ? $converted : $value;
        $safe = preg_replace('/[^A-Za-z0-9() ._-]+/', '', $safe) ?? 'Visitor';
        $safe = preg_replace('/\s+/', ' ', $safe) ?? 'Visitor';
        $safe = trim($safe, " .-_\t\n\r\0\x0B");
        return $safe !== '' ? $safe : 'Visitor';
    }
}

if (!function_exists('vms_badge_build_filename')) {
    function vms_badge_build_filename(array $badge): string
    {
        $visitorName = vms_badge_safe_filename_base((string) ($badge['visitor_name'] ?? 'Visitor'));
        $visitDate = vms_badge_parse_date((string) ($badge['visit_date_raw'] ?? $badge['visit_date'] ?? ''));
        return $visitorName . '(' . vms_badge_format_filename_date($visitDate) . ').pdf';
    }
}

if (!function_exists('vms_badge_lookup_payload')) {
    function vms_badge_lookup_payload(mysqli $db, int $visitId): array
    {
        if ($visitId <= 0) {
            return [];
        }

        $sql = "SELECT
                    v.TableID AS VisitID,
                    v.VisitDate,
                    v.VisitDateTime,
                    COALESCE(vb.BadgeNo, '') AS BadgeNo,
                    COALESCE(vis.VisitorNameEnglish, '') AS VisitorName,
                    COALESCE(vis.CompanyNameEnglish, '') AS VisitorCompany,
                    COALESCE(dep.DepartmentNameEnglish, '-') AS Department,
                    COALESCE(cat.VisitorCategoryNameEnglish, '-') AS VisitorCategory
                FROM vms_visits v
                LEFT JOIN (
                    SELECT b1.VisitID, b1.BadgeNo
                    FROM vms_visitbadges b1
                    INNER JOIN (
                        SELECT VisitID, MAX(TableID) AS MaxTableID
                        FROM vms_visitbadges
                        WHERE IsActive = 1
                        GROUP BY VisitID
                    ) latestBadge ON latestBadge.VisitID = b1.VisitID AND latestBadge.MaxTableID = b1.TableID
                ) vb ON vb.VisitID = v.TableID
                LEFT JOIN vms_visitors vis ON vis.TableID = v.VisitorID AND vis.IsActive = 1
                LEFT JOIN vms_departments dep ON dep.TableID = v.DepartmentID AND dep.IsActive = 1
                LEFT JOIN vms_visitorcategories cat ON cat.TableID = vis.VisitorCategoryID AND cat.IsActive = 1
                WHERE v.TableID = ?
                LIMIT 1";

        $stmt = $db->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $visitId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result instanceof mysqli_result ? ($result->fetch_assoc() ?: []) : [];
        $stmt->close();
        return is_array($row) ? $row : [];
    }
}

if (!function_exists('vms_badge_resolve_payload')) {
    function vms_badge_resolve_payload(mysqli $db, array $visit): array
    {
        $visitId = (int) ($visit['visit_id'] ?? $visit['visitId'] ?? 0);
        $dbRow = vms_badge_lookup_payload($db, $visitId);

        $visitDateRaw = (string) ($dbRow['VisitDate'] ?? $dbRow['VisitDateTime'] ?? $visit['visit_date_raw'] ?? $visit['visit_date'] ?? '');
        $visitDate = vms_badge_parse_date($visitDateRaw);

        return [
            'visit_id' => $visitId,
            'badge_no' => trim((string) ($visit['badge_no'] ?? $dbRow['BadgeNo'] ?? '')) ?: 'Pending',
            'visitor_name' => trim((string) ($visit['visitor_name'] ?? $dbRow['VisitorName'] ?? '')) ?: 'Visitor',
            'visitor_company' => trim((string) ($visit['visitor_company'] ?? $visit['company_name'] ?? $dbRow['VisitorCompany'] ?? '')) ?: '-',
            'department' => trim((string) ($visit['department_name'] ?? $dbRow['Department'] ?? '')) ?: '-',
            'visitor_category' => trim((string) ($visit['visitor_category'] ?? $dbRow['VisitorCategory'] ?? '')) ?: '-',
            'visit_date_raw' => $visitDateRaw,
            'visit_date' => $visitDate instanceof DateTimeImmutable ? $visitDate->format('d/m/Y') : '-',
            'qr_value' => trim((string) ($visit['qr_value'] ?? $visit['visit_id'] ?? '')) ?: (string) $visitId,
        ];
    }
}

if (!class_exists('VmsSimplePdfBuilder')) {
    class VmsSimplePdfBuilder
    {
        private array $objects = [];

        public function addObject(string $body): int
        {
            $this->objects[] = $body;
            return count($this->objects);
        }

        public function build(int $rootObject): string
        {
            $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
            $offsets = [0];
            foreach ($this->objects as $index => $body) {
                $offsets[] = strlen($pdf);
                $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
            }
            $xrefOffset = strlen($pdf);
            $pdf .= "xref\n0 " . (count($this->objects) + 1) . "\n";
            $pdf .= "0000000000 65535 f \n";
            for ($i = 1; $i < count($offsets); $i++) {
                $pdf .= sprintf('%010d 00000 n ' . "\n", $offsets[$i]);
            }
            $pdf .= "trailer\n<< /Size " . (count($this->objects) + 1) . " /Root {$rootObject} 0 R >>\n";
            $pdf .= "startxref\n{$xrefOffset}\n%%EOF";
            return $pdf;
        }
    }
}

if (!function_exists('vms_badge_pdf_color_fill')) {
    function vms_badge_pdf_color_fill(array $rgb): string
    {
        return sprintf('%.3F %.3F %.3F rg', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }
}

if (!function_exists('vms_badge_pdf_color_stroke')) {
    function vms_badge_pdf_color_stroke(array $rgb): string
    {
        return sprintf('%.3F %.3F %.3F RG', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }
}

if (!function_exists('vms_badge_pdf_rect')) {
    function vms_badge_pdf_rect(float $x, float $y, float $w, float $h, string $mode = 'f'): string
    {
        return sprintf('%.2F %.2F %.2F %.2F re %s', $x, $y, $w, $h, $mode);
    }
}

if (!function_exists('vms_badge_pdf_polygon')) {
    function vms_badge_pdf_polygon(array $points, string $mode = 'f'): string
    {
        if (count($points) < 2) {
            return '';
        }
        $command = sprintf('%.2F %.2F m ', $points[0][0], $points[0][1]);
        for ($i = 1; $i < count($points); $i++) {
            $command .= sprintf('%.2F %.2F l ', $points[$i][0], $points[$i][1]);
        }
        $command .= 'h ' . $mode;
        return $command;
    }
}

if (!function_exists('vms_badge_pdf_circle')) {
    function vms_badge_pdf_circle(float $cx, float $cy, float $r, string $mode = 'f'): string
    {
        $c = 0.552284749831;
        $ox = $r * $c;
        $oy = $r * $c;
        return sprintf(
            '%.2F %.2F m %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %s',
            $cx + $r, $cy,
            $cx + $r, $cy + $oy, $cx + $ox, $cy + $r, $cx, $cy + $r,
            $cx - $ox, $cy + $r, $cx - $r, $cy + $oy, $cx - $r, $cy,
            $cx - $r, $cy - $oy, $cx - $ox, $cy - $r, $cx, $cy - $r,
            $cx + $ox, $cy - $r, $cx + $r, $cy - $oy, $cx + $r, $cy,
            $mode
        );
    }
}

if (!function_exists('vms_badge_pdf_text')) {
    function vms_badge_pdf_text(float $x, float $y, string $text, string $fontAlias, float $size): string
    {
        return sprintf('BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET', $fontAlias, $size, $x, $y, vms_badge_escape_pdf_text($text));
    }
}

if (!function_exists('vms_badge_fetch_local_binary')) {
    function vms_badge_fetch_local_binary(string $path): string
    {
        $data = @file_get_contents($path);
        return is_string($data) ? $data : '';
    }
}

if (!function_exists('vms_badge_fetch_remote_binary')) {
    function vms_badge_fetch_remote_binary(string $url): string
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 15,
                'follow_location' => 1,
                'user_agent' => 'RSI-VMS-Badge/1.0',
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $data = @file_get_contents($url, false, $context);
        return is_string($data) ? $data : '';
    }
}

if (!function_exists('vms_badge_parse_png')) {
    function vms_badge_parse_png(string $pngData): array
    {
        if (strncmp($pngData, "\x89PNG\r\n\x1a\n", 8) !== 0) {
            throw new RuntimeException('Invalid PNG image for badge QR.');
        }

        $offset = 8;
        $width = 0;
        $height = 0;
        $bitDepth = 8;
        $colorType = 2;
        $palette = '';
        $transparency = '';
        $idat = '';
        $interlace = 0;

        while ($offset < strlen($pngData)) {
            $length = unpack('N', substr($pngData, $offset, 4))[1];
            $offset += 4;
            $type = substr($pngData, $offset, 4);
            $offset += 4;
            $chunk = substr($pngData, $offset, $length);
            $offset += $length + 4;

            if ($type === 'IHDR') {
                [$width, $height, $bitDepth, $colorType] = array_values(unpack('Nwidth/Nheight/Cbit/Ccolor', substr($chunk, 0, 10)));
                $interlace = ord($chunk[12] ?? "\0");
            } elseif ($type === 'PLTE') {
                $palette = $chunk;
            } elseif ($type === 'tRNS') {
                $transparency = $chunk;
            } elseif ($type === 'IDAT') {
                $idat .= $chunk;
            } elseif ($type === 'IEND') {
                break;
            }
        }

        if ($width <= 0 || $height <= 0 || $idat === '') {
            throw new RuntimeException('Incomplete PNG image for badge QR.');
        }
        if ($interlace !== 0) {
            throw new RuntimeException('Interlaced PNG images are not supported for badge QR.');
        }

        $colors = match ($colorType) {
            0 => 1,
            2 => 3,
            3 => 1,
            4 => 1,
            6 => 3,
            default => throw new RuntimeException('Unsupported PNG color type for badge QR.'),
        };

        $info = [
            'width' => $width,
            'height' => $height,
            'bits' => $bitDepth,
            'colorType' => $colorType,
            'colors' => $colors,
            'palette' => $palette,
            'transparency' => $transparency,
            'data' => $idat,
            'decodeParms' => sprintf('/Predictor 15 /Colors %d /BitsPerComponent %d /Columns %d', $colors, $bitDepth, $width),
            'smask' => null,
        ];

        if (($colorType === 4 || $colorType === 6) && $bitDepth === 8) {
            $decoded = zlib_decode($idat);
            if (!is_string($decoded)) {
                throw new RuntimeException('Unable to decode PNG badge QR stream.');
            }
            $bytesPerPixel = $colorType === 6 ? 4 : 2;
            $colorChannels = $colorType === 6 ? 3 : 1;
            $rowLength = 1 + ($width * $bytesPerPixel);
            $colorData = '';
            $alphaData = '';
            for ($row = 0; $row < $height; $row++) {
                $rowData = substr($decoded, $row * $rowLength, $rowLength);
                if ($rowData === '') {
                    continue;
                }
                $filter = $rowData[0];
                $pixels = substr($rowData, 1);
                $colorRow = $filter;
                $alphaRow = $filter;
                for ($i = 0; $i < strlen($pixels); $i += $bytesPerPixel) {
                    $pixel = substr($pixels, $i, $bytesPerPixel);
                    $colorRow .= substr($pixel, 0, $colorChannels);
                    $alphaRow .= substr($pixel, $colorChannels, 1);
                }
                $colorData .= $colorRow;
                $alphaData .= $alphaRow;
            }
            $info['data'] = gzcompress($colorData);
            $info['colors'] = $colorChannels;
            $info['decodeParms'] = sprintf('/Predictor 15 /Colors %d /BitsPerComponent %d /Columns %d', $colorChannels, $bitDepth, $width);
            $info['smask'] = [
                'data' => gzcompress($alphaData),
                'decodeParms' => sprintf('/Predictor 15 /Colors 1 /BitsPerComponent %d /Columns %d', $bitDepth, $width),
                'bits' => $bitDepth,
                'width' => $width,
                'height' => $height,
            ];
        }

        return $info;
    }
}

if (!function_exists('vms_badge_add_png_image')) {
    function vms_badge_add_png_image(VmsSimplePdfBuilder $pdf, string $pngData): array
    {
        $info = vms_badge_parse_png($pngData);

        $smaskObject = 0;
        if (is_array($info['smask'])) {
            $smaskStream = $info['smask']['data'];
            $smaskObject = $pdf->addObject(
                sprintf(
                    "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent %d /Filter /FlateDecode /DecodeParms << %s >> /Length %d >>\nstream\n%s\nendstream",
                    $info['smask']['width'],
                    $info['smask']['height'],
                    $info['smask']['bits'],
                    $info['smask']['decodeParms'],
                    strlen($smaskStream),
                    $smaskStream
                )
            );
        }

        $colorSpace = '/DeviceRGB';
        if ($info['colorType'] === 0 || $info['colorType'] === 4) {
            $colorSpace = '/DeviceGray';
        } elseif ($info['colorType'] === 3) {
            $colorSpace = sprintf('[/Indexed /DeviceRGB %d <%s>]', (int) ((strlen($info['palette']) / 3) - 1), strtoupper(bin2hex($info['palette'])));
        }

        $dictionary = sprintf(
            '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent %d /Filter /FlateDecode /DecodeParms << %s >>',
            $info['width'],
            $info['height'],
            $colorSpace,
            $info['bits'],
            $info['decodeParms']
        );
        if ($smaskObject > 0) {
            $dictionary .= ' /SMask ' . $smaskObject . ' 0 R';
        }
        $dictionary .= sprintf(' /Length %d >>', strlen($info['data']));
        $imageObject = $pdf->addObject($dictionary . "\nstream\n" . $info['data'] . "\nendstream");

        return [
            'object' => $imageObject,
            'width' => $info['width'],
            'height' => $info['height'],
        ];
    }
}

if (!function_exists('vms_badge_draw_text_center')) {
    function vms_badge_draw_text_center(float $centerX, float $y, string $text, string $fontAlias, float $size, float $approxFactor = 0.52): string
    {
        $text = vms_badge_limit_text($text, 40);
        $width = strlen($text) * $size * $approxFactor;
        return vms_badge_pdf_text($centerX - ($width / 2), $y, $text, $fontAlias, $size);
    }
}

if (!function_exists('vms_badge_generate_pdf_binary')) {
    function vms_badge_generate_pdf_binary(array $badge): string
    {
        $pdf = new VmsSimplePdfBuilder();
        $fontRegular = $pdf->addObject('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>');
        $fontBold = $pdf->addObject('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>');

        $templatePath = __DIR__ . '/assets/badge_email_system_template.png';
        $bgObject = 0;
        $bgBinary = vms_badge_fetch_local_binary($templatePath);
        if ($bgBinary !== '') {
            try {
                $bgImage = vms_badge_add_png_image($pdf, $bgBinary);
                $bgObject = (int) ($bgImage['object'] ?? 0);
            } catch (Throwable $exception) {
                $bgObject = 0;
            }
        }

        $qrObject = 0;
        $qrUrl = vms_qr_image_url((string) ($badge['qr_value'] ?? $badge['visit_id'] ?? '0'), 360);
        $qrBinary = vms_badge_fetch_remote_binary($qrUrl);
        if ($qrBinary !== '') {
            try {
                $qrImage = vms_badge_add_png_image($pdf, $qrBinary);
                $qrObject = (int) ($qrImage['object'] ?? 0);
            } catch (Throwable $exception) {
                $qrObject = 0;
            }
        }

        $pageWidth = 595.0;
        $pageHeight = 842.0;
        $content = [];

        if ($bgObject > 0) {
            $content[] = sprintf('q %.2F 0 0 %.2F 0 0 cm /Im1 Do Q', $pageWidth, $pageHeight);
        }

        if ($qrObject > 0) {
            $imgW = 136.0;
            $imgH = 136.0;
            $imgX = 229.5;
            $imgY = 511.0;
            $content[] = sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Im2 Do Q', $imgW, $imgH, $imgX, $imgY);
        }

        $rows = [
            [(string) ($badge['badge_no'] ?? 'Pending'), 311.0, 496.0],
            [vms_badge_limit_text((string) ($badge['visitor_name'] ?? 'Visitor'), 24), 311.0, 456.5],
            [vms_badge_limit_text((string) ($badge['visitor_company'] ?? '-'), 24), 311.0, 417.0],
            [vms_badge_limit_text((string) ($badge['department'] ?? '-'), 24), 311.0, 377.5],
            [vms_badge_limit_text((string) ($badge['visitor_category'] ?? '-'), 24), 311.0, 338.0],
            [vms_badge_limit_text((string) ($badge['visit_date'] ?? '-'), 24), 311.0, 298.5],
        ];

        foreach ($rows as [$text, $x, $y]) {
            $content[] = vms_badge_pdf_color_fill([11, 46, 120]);
            $content[] = vms_badge_pdf_text((float) $x, (float) $y, (string) $text, 'F2', 10.8);
        }

        $contentStream = implode("
", $content);
        $resources = '<< /Font << /F1 ' . $fontRegular . ' 0 R /F2 ' . $fontBold . ' 0 R >>';
        $xObjects = [];
        if ($bgObject > 0) {
            $xObjects[] = '/Im1 ' . $bgObject . ' 0 R';
        }
        if ($qrObject > 0) {
            $xObjects[] = '/Im2 ' . $qrObject . ' 0 R';
        }
        if (!empty($xObjects)) {
            $resources .= ' /XObject << ' . implode(' ', $xObjects) . ' >>';
        }
        $resources .= ' >>';

        $contentsObject = $pdf->addObject(sprintf('<< /Length %d >>' . "
stream
%s
endstream", strlen($contentStream), $contentStream));
        $pageObject = $pdf->addObject(sprintf('<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>', 0, $pageWidth, $pageHeight, $resources, $contentsObject));
        $pagesObject = $pdf->addObject(sprintf('<< /Type /Pages /Kids [%d 0 R] /Count 1 >>', $pageObject));
        $catalogObject = $pdf->addObject(sprintf('<< /Type /Catalog /Pages %d 0 R >>', $pagesObject));

        $raw = $pdf->build($catalogObject);
        $raw = preg_replace('/\/Parent 0 0 R/', '/Parent ' . $pagesObject . ' 0 R', $raw, 1) ?? $raw;
        return $raw;
    }
}

if (!function_exists('vms_badge_build_visit_attachment')) {
    function vms_badge_build_visit_attachment(mysqli $db, array $visit): array
    {
        $badge = vms_badge_resolve_payload($db, $visit);
        $content = vms_badge_generate_pdf_binary($badge);
        return [
            'name' => vms_badge_build_filename($badge),
            'type' => 'application/pdf',
            'content' => $content,
        ];
    }
}

<?php
declare(strict_types=1);

if (!function_exists('vms_qr_image_url')) {
    function vms_qr_image_url(string $value, int $size = 260): string
    {
        $encoded = rawurlencode(trim($value));
        return "https://quickchart.io/qr?size={$size}&text={$encoded}";
    }
}

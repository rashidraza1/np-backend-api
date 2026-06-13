<?php
declare(strict_types=1);

if (!function_exists('vms_mail_get_config')) {
    function vms_mail_get_config(): array
    {
        return [
            // smtp | mail
            'transport' => 'smtp',
            'smtp' => [
                'host' => 'mail.rsidemos.com',
                'port' => 587,
                'username' => 'email@rsidemos.com',
                'password' => 'XThfaDT~9{XN',
                'encryption' => 'tls', // tls | ssl | ''
                'auth' => true,
                'timeout' => 20,
            ],
            'from' => [
                'email' => 'email@rsidemos.com',
                'name' => 'RSI Visitor Management System',
            ],
            'reply_to' => [
                'email' => 'no-reply@example.com',
                'name' => 'RSI Visitor Management System',
            ],
            'company_display_name' => 'RSI Concepts',
            'mail_fallback_enabled' => true,
        ];
    }
}

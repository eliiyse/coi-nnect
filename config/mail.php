<?php
require_once __DIR__ . '/../src/env.php';

$mailSettings = [
    'MAIL_HOST'       => env('MAIL_HOST', 'smtp.gmail.com'),
    'MAIL_PORT'       => (int)env('MAIL_PORT', '587'),
    'MAIL_SECURE'     => env('MAIL_SECURE', 'tls'),
    'MAIL_USERNAME'   => env('MAIL_USERNAME', ''),
    'MAIL_PASSWORD'   => env('MAIL_PASSWORD', ''),
    'MAIL_FROM_NAME'  => env('MAIL_FROM_NAME', 'COI-Nnect'),
    'BACKUP_OTP_TO'   => env('BACKUP_OTP_TO', ''),
];
foreach ($mailSettings as $name => $value) {
    if (!defined($name)) define($name, $value);
}
unset($mailSettings, $name, $value);

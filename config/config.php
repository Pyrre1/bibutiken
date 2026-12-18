<?php
return [
    'app' => [
        'url' => rtrim($_ENV['APP_URL'], '/'),
    ],

    'db' => [
        'host' => $_ENV['DB_HOST'],
        'name' => $_ENV['DB_NAME'],
        'user' => $_ENV['DB_USER'],
        'pass' => $_ENV['DB_PASS'],
    ],

    'mail' => [
        'from_email'    => $_ENV['MAIL_FROM'],
        'from_name'     => $_ENV['MAIL_FROM_NAME'],
        'contact_email' => $_ENV['CONTACT_EMAIL'],
        'privacy_email' => $_ENV['PRIVACY_EMAIL'],
        'secret_key'    => $_ENV['MAIL_SECRET_KEY'],
        'smtp_host'     => ($_ENV['MAIL_SMTP_HOST'] ?? '') ?: 'mailout.one.com',
        'smtp_port'     => (int)(($_ENV['MAIL_SMTP_PORT'] ?? '') ?: 587),
        'smtp_user'     => $_ENV['MAIL_FROM'],
        'smtp_pass'     => $_ENV['MAIL_SMTP_PASS'],
    ],
];
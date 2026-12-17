<?php

// Reads settings from .env into $_ENV. Not getenv(): createImmutable does not call putenv(),
// and on one.com there are no server env vars to fall back on.
final class Env
{
    private const REQUIRED_KEYS = [
        'DB_HOST',
        'DB_NAME',
        'DB_USER',
        'DB_PASS',
        'APP_URL',
        'MAIL_FROM',
        'MAIL_FROM_NAME',
        'CONTACT_EMAIL',
        'PRIVACY_EMAIL',
        'MAIL_SMTP_PASS',
        'MAIL_SECRET_KEY',
    ];

    public static function load(string $directory): void
    {
        $dotenv = Dotenv\Dotenv::createImmutable($directory);
        $dotenv->load();
        $dotenv->required(self::REQUIRED_KEYS);
    }
}

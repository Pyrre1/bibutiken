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

    // Plain http is only accepted for these hosts, so dev needs no extra setting
    // that could be left on by mistake in production.
    private const DEV_HTTP_HOSTS = ['localhost', '127.0.0.1'];

    public static function load(string $directory): void
    {
        $dotenv = Dotenv\Dotenv::createImmutable($directory);
        $dotenv->load();
        $dotenv->required(self::REQUIRED_KEYS);
        self::assertValidAppUrl($_ENV['APP_URL']);
    }

    // RFC 8058 one-click unsubscribe needs an HTTPS URL, and a wrong base breaks
    // every unsubscribe link in sent mail. The value is left out of the message.
    public static function assertValidAppUrl(string $url): void
    {
        $parts = parse_url($url) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';

        if ($scheme === 'https' && $host !== '') {
            return;
        }
        if ($scheme === 'http' && in_array($host, self::DEV_HTTP_HOSTS, true)) {
            return;
        }
        throw new RuntimeException('APP_URL must start with https:// (http:// only for localhost in dev)');
    }
}

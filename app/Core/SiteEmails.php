<?php

// Public addresses from .env. MAIL_FROM is only the sender (webb@) and is never shown:
// customers write to CONTACT_EMAIL, GDPR requests go to PRIVACY_EMAIL.
final class SiteEmails
{
    private static ?array $mailConfig = null;

    public static function contact(): string
    {
        return self::mailConfig()['contact_email'];
    }

    public static function privacy(): string
    {
        return self::mailConfig()['privacy_email'];
    }

    private static function mailConfig(): array
    {
        return self::$mailConfig ??= (require __DIR__ . '/../../config/config.php')['mail'];
    }
}

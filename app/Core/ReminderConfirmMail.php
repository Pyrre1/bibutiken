<?php

require_once __DIR__ . '/ReminderConfirmToken.php';

/**
 * Builds the reminder form's confirmation mail (28b). System text, not an admin template:
 * the owner has no reason to edit it and a broken edit would stop every sign-up.
 * {namn} is filled in by MailService::send, which escapes it for HTML.
 */
final class ReminderConfirmMail
{
    public const CONFIRM_PATH = '/paminnelse/bekrafta';
    /** Same as ReminderConfirmation::RESEND_AFTER_DAYS: when the link dies, a new one may be sent. */
    public const LINK_VALID_DAYS = 7;
    private const SUBJECT = 'Bekräfta att du vill få mejl från Strängnäs Biredskap';
    private const INTRO = 'Någon, förhoppningsvis du, har skrivit in den här adressen på vår webbplats '
        . 'för att få ett mejl när beställningen av vinterfoder öppnar.';
    private const LINK_TEXT = 'Ja, jag vill få mejl';
    private const OUTRO = 'Länken gäller i %d dagar. Har du inte anmält dig kan du strunta i det här mejlet, '
        . 'då händer ingenting.';

    /** @return array{subject: string, html: string, plain: string} */
    public static function build(string $email, string $name, int $expiresAt, string $appUrl, string $secretKey): array
    {
        $url = $appUrl . self::CONFIRM_PATH . '?' . http_build_query([
            'epost'  => $email,
            'namn'   => $name,
            'giltig' => $expiresAt,
            'token'  => ReminderConfirmToken::sign($expiresAt, $email, $name, $secretKey),
        ], '', '&', PHP_QUERY_RFC3986);

        $outro = sprintf(self::OUTRO, self::LINK_VALID_DAYS);
        $plain = "Hej {namn}!\n\n" . self::INTRO . "\n\n" . self::LINK_TEXT . ":\n" . $url . "\n\n" . $outro . "\n";
        $html  = '<p>Hej {namn}!</p><p>' . htmlspecialchars(self::INTRO) . '</p>'
            . '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars(self::LINK_TEXT) . '</a></p>'
            . '<p>' . htmlspecialchars($outro) . '</p>';

        return ['subject' => self::SUBJECT, 'html' => $html, 'plain' => $plain];
    }
}

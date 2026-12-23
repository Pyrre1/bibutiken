<?php

/**
 * Checks the name and email typed into the public forms. Anyone can submit them, and the
 * name ends up in mails ("Hej <name>") and in an admin confirm() dialog.
 */
class CustomerInput
{
    /** Fits customers.name (VARCHAR 255) with room to spare; real names are far shorter. */
    public const NAME_MAX_LENGTH = 100;
    /** RFC 5321 limit for an address in a mail command. */
    public const EMAIL_MAX_LENGTH = 254;
    /** Line breaks and other control characters: they break the admin confirm() dialog (78). */
    private const CONTROL_CHARACTER_PATTERN = '/\p{Cc}/u';

    /** Returns a Swedish error message, or null when the name is acceptable. Expects a trimmed name. */
    public static function nameError(string $name): ?string
    {
        if ($name === '') {
            return 'Ange ditt namn.';
        }
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return 'Namnet får vara högst ' . self::NAME_MAX_LENGTH . ' tecken.';
        }
        // preg_match returns false for invalid UTF-8: reject that too.
        if (preg_match(self::CONTROL_CHARACTER_PATTERN, $name) !== 0) {
            return 'Namnet innehåller otillåtna tecken.';
        }
        return null;
    }

    /** Returns a Swedish error message, or null when the email is acceptable. Expects a trimmed email. */
    public static function emailError(string $email): ?string
    {
        if (strlen($email) > self::EMAIL_MAX_LENGTH || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Ange en giltig e-postadress.';
        }
        return null;
    }
}

<?php

require_once __DIR__ . '/../../Core/SubscribeToken.php';
require_once __DIR__ . '/../../Core/ReminderConfirmToken.php';
require_once __DIR__ . '/../../Core/ReminderConfirmMail.php';
require_once __DIR__ . '/../../Models/Customer.php';
require_once __DIR__ . '/../../Models/BlockedEmail.php';
require_once __DIR__ . '/../../Core/RequestInput.php';

/**
 * Signed links that put a customer on the season list: re-subscribe (28c) and the
 * reminder form's confirmation (28b). GET shows a confirm button, POST adds the role.
 * Why: mail scanners and link previews open links with GET, which would
 * otherwise subscribe people who never clicked.
 */
class SubscribeController
{
    private const ERROR_HELP = 'Testa igen med länken i mejlet, eller kontakta oss på mejl så lägger vi till dig.';
    private const SUBSCRIBE_PATH = '/prenumerera';
    private const SEASON_ROLE = 'vinterfoder';
    private const BLOCKED_MESSAGE = 'Den här adressen kan inte läggas till.';

    public static function index(): void
    {
        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        $input  = $isPost ? $_POST : $_GET;

        // Junk in the id (a mangled link) → 0 → "Ogiltig länk." page; an array → 400.
        $customerId = RequestInput::wholeNumber($input, 'id') ?? 0;
        $role       = trim(RequestInput::string($input, 'roll'));
        $token      = trim(RequestInput::string($input, 'token'));

        $linkError = self::linkError($customerId, $role, $token);
        if ($linkError !== null) {
            self::showError($linkError);
            return;
        }

        if (!$isPost) {
            self::showConfirmForm(self::SUBSCRIBE_PATH, ['id' => (string) $customerId, 'roll' => $role, 'token' => $token]);
            return;
        }

        if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
            self::showError('Sidan har gått ut.');
            return;
        }

        // Already subscribed or unknown id: same page (no info leakage)
        Customer::addRole($customerId, $role);
        self::showConfirmation();
    }

    /**
     * Confirm link from the reminder form's mail (28b). Clicking it proves the inbox owner
     * asked, so the customer is created here, not on the form. The owner's ingen_mejl stays.
     */
    public static function confirmReminder(): void
    {
        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        $input  = $isPost ? $_POST : $_GET;

        $email     = RequestInput::string($input, 'epost');
        $name      = RequestInput::string($input, 'namn');
        $expiresAt = RequestInput::wholeNumber($input, 'giltig') ?? 0;
        $token     = RequestInput::string($input, 'token');

        $linkError = self::reminderLinkError($email, $name, $expiresAt, $token);
        if ($linkError !== null) {
            self::showError($linkError);
            return;
        }

        if (!$isPost) {
            $fields = ['epost' => $email, 'namn' => $name, 'giltig' => (string) $expiresAt, 'token' => $token];
            self::showConfirmForm(ReminderConfirmMail::CONFIRM_PATH, $fields, $email);
            return;
        }

        if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
            self::showError('Sidan har gått ut.');
            return;
        }

        // New customer gets the role on creation; an existing one (name untouched) gets it added
        $customerId = Customer::findOrCreateCustomer($name, $email, self::SEASON_ROLE);
        Customer::addRole($customerId, self::SEASON_ROLE);
        self::showConfirmation();
    }

    private static function reminderLinkError(string $email, string $name, int $expiresAt, string $token): ?string
    {
        if ($email === '' || $name === '' || $expiresAt <= 0 || $token === '') {
            return 'Ogiltig länk.';
        }

        $config    = require __DIR__ . '/../../../config/config.php';
        $secretKey = $config['mail']['secret_key'];
        // Signature first, so a forged link never gets the "expired, sign up again" text
        if (!ReminderConfirmToken::matches($expiresAt, $email, $name, $token, $secretKey)) {
            return 'Ogiltig länk.';
        }
        if (!ReminderConfirmToken::isValid($expiresAt, $email, $name, $token, $secretKey, time())) {
            return 'Länken har gått ut. Anmäl dig igen på sidan för vinterfoder.';
        }
        // Checked after the signature, so only a real link learns of the block
        if (BlockedEmail::isBlocked($email)) {
            return self::BLOCKED_MESSAGE;
        }

        return null;
    }

    private static function linkError(int $customerId, string $role, string $token): ?string
    {
        if ($customerId <= 0 || $role === '' || $token === '') {
            return 'Ogiltig länk.';
        }

        // Same roles a customer may leave by link: ingen_mejl and admin roles stay owner-only
        if (!in_array($role, Customer::getUnsubscribableRoles(), true)) {
            return 'Ogiltig roll.';
        }

        $config = require __DIR__ . '/../../../config/config.php';
        if (!SubscribeToken::isValid($customerId, $role, $token, $config['mail']['secret_key'])) {
            return 'Ogiltig eller utgången länk.';
        }
        // A link mailed before the owner blocked the address
        $customer = Customer::getCustomerById($customerId);
        if ($customer !== null && BlockedEmail::isBlocked($customer['email'])) {
            return self::BLOCKED_MESSAGE;
        }

        return null;
    }

    /** @param array<string, string> $hiddenFields */
    private static function showConfirmForm(string $formAction, array $hiddenFields, ?string $email = null): void
    {
        http_response_code(200);
        $pageTitle = 'Få mejl när beställningen öppnar';
        require __DIR__ . '/../../Views/public/prenumerera.php';
    }

    private static function showConfirmation(): void
    {
        http_response_code(200);
        $pageTitle = 'Du får mejl igen';
        require __DIR__ . '/../../Views/public/prenumererad.php';
    }

    private static function showError(string $message): void
    {
        http_response_code(400);
        $errorMessage = $message;
        $errorHelp = self::ERROR_HELP;
        $pageTitle = 'Något gick fel';
        require __DIR__ . '/../../Views/public/avregistrerad_fel.php';
    }
}

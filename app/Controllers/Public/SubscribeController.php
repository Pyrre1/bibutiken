<?php

require_once __DIR__ . '/../../Core/SubscribeToken.php';
require_once __DIR__ . '/../../Models/Customer.php';

/**
 * Re-subscribe link (28c). GET shows a confirm button, POST adds the role.
 * Why: mail scanners and link previews open links with GET, which would
 * otherwise subscribe people who never clicked.
 */
class SubscribeController
{
    private const ERROR_HELP = 'Testa igen med länken i mejlet, eller kontakta oss på mejl så lägger vi till dig.';

    public static function index(): void
    {
        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        $input  = $isPost ? $_POST : $_GET;

        $customerId = isset($input['id']) ? (int) $input['id'] : 0;
        $role       = isset($input['roll']) ? trim((string) $input['roll']) : '';
        $token      = isset($input['token']) ? trim((string) $input['token']) : '';

        $linkError = self::linkError($customerId, $role, $token);
        if ($linkError !== null) {
            self::showError($linkError);
            return;
        }

        if (!$isPost) {
            self::showConfirmForm($customerId, $role, $token);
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

        return null;
    }

    private static function showConfirmForm(int $customerId, string $role, string $token): void
    {
        http_response_code(200);
        $pageTitle = 'Få mejl igen';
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

<?php

require_once __DIR__ . '/../../Core/UnsubscribeToken.php';
require_once __DIR__ . '/../../Core/SubscribeToken.php';
require_once __DIR__ . '/../../Models/Customer.php';
require_once __DIR__ . '/../../Core/RequestInput.php';

/**
 * GET shows a confirm button, POST unsubscribes.
 * Why: mail scanners and link previews open links with GET, which would
 * otherwise unsubscribe people who never clicked.
 */
class UnsubscribeController
{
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
            self::showConfirmForm($customerId, $role, $token);
            return;
        }

        if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
            self::showError('Sidan har gått ut.');
            return;
        }

        // Already removed or never had the role: show success anyway (no info leakage)
        Customer::removeRole($customerId, $role);
        self::showConfirmation($customerId, $role);
    }

    /**
     * RFC 8058 one-click unsubscribe, POSTed by the mail client from the
     * List-Unsubscribe header. No CSRF check: the client has no session, and the
     * HMAC link token already proves the request comes from our mail.
     * Parameters are in the query string; the body only says List-Unsubscribe=One-Click.
     */
    public static function oneClick(): void
    {
        header('Content-Type: text/plain; charset=utf-8');

        // GET must never unsubscribe: scanners and previews follow links
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo 'Endast POST.';
            return;
        }

        $customerId = RequestInput::wholeNumber($_GET, 'id') ?? 0;
        $role       = trim(RequestInput::string($_GET, 'roll'));
        $token      = trim(RequestInput::string($_GET, 'token'));

        $linkError = self::linkError($customerId, $role, $token);
        if ($linkError !== null) {
            http_response_code(400);
            echo $linkError;
            return;
        }

        // Already removed or never had the role: same answer (no info leakage)
        Customer::removeRole($customerId, $role);
        http_response_code(200);
        echo 'Du är avregistrerad.';
    }

    private static function linkError(int $customerId, string $role, string $token): ?string
    {
        if ($customerId <= 0 || $role === '' || $token === '') {
            return 'Ogiltig länk.';
        }

        // Allowed roles come from the database, not hardcoded
        if (!in_array($role, Customer::getUnsubscribableRoles(), true)) {
            return 'Ogiltig roll.';
        }

        $config = require __DIR__ . '/../../../config/config.php';
        if (!UnsubscribeToken::isValid($customerId, $role, $token, $config['mail']['secret_key'])) {
            return 'Ogiltig eller utgången länk.';
        }

        return null;
    }

    private static function showConfirmForm(int $customerId, string $role, string $token): void
    {
        http_response_code(200);
        $pageTitle = 'Avregistrera dig';
        require __DIR__ . '/../../Views/public/avregistrera.php';
    }

    /** Offers a signed re-subscribe button: undoing a misclick needs no mail to the owner (28c). */
    private static function showConfirmation(int $customerId, string $role): void
    {
        $config = require __DIR__ . '/../../../config/config.php';
        $subscribeToken = SubscribeToken::sign($customerId, $role, $config['mail']['secret_key']);
        http_response_code(200);
        $pageTitle = 'Avregistrerad';
        require __DIR__ . '/../../Views/public/avregistrerad.php';
    }

    private static function showError(string $message): void
    {
        http_response_code(400);
        $errorMessage = $message;
        $pageTitle = 'Något gick fel';
        require __DIR__ . '/../../Views/public/avregistrerad_fel.php';
    }
}

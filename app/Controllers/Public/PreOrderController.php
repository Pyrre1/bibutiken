<?php

class PreOrderController
{
    /** Bots submit within a second or two; a person needs longer to read and fill in. */
    private const MIN_SECONDS_BEFORE_SUBMIT = 10;
    private const FORM_SHOWN_AT_SESSION_KEY = 'preorder_form_shown_at';
    /** Carries the order number across the redirect after a successful order (Post/Redirect/Get). */
    private const SUCCESS_ORDER_NUMBER_SESSION_KEY = 'preorder_success_order_number';
    private const FORM_PATH = '/vinterfoder';
    private const REMINDER_SUCCESS_MESSAGE = 'Tack! Vi har skickat ett mejl till dig: klicka på länken i mejlet för att bekräfta. '
        . 'Först då får du mejl när beställningen öppnar.';
    private const REMINDER_SEND_FAILED_MESSAGE = 'Vi kunde inte skicka mejlet just nu. Försök igen om en stund.';
    private const SECONDS_PER_DAY = 86400;
    private const SEASON_ROLE = 'vinterfoder';
    private const SUBSCRIBE_PATH = '/prenumerera';
    private const RESUBSCRIBE_QUESTION = 'Vill du få mejl när beställningen öppnar nästa år?';
    private const RESUBSCRIBE_LINK_TEXT = 'Ja, skicka mejl till mig';

    public static function index(): void
    {
        require_once __DIR__ . '/../../Core/Database.php';
        require_once __DIR__ . '/../../Models/PreOrder.php';
        require_once __DIR__ . '/../../Models/Product.php';
        require_once __DIR__ . '/../../Models/Settings.php';
        require_once __DIR__ . '/../../Models/Customer.php';
        require_once __DIR__ . '/../../Models/MailTemplate.php';
        require_once __DIR__ . '/../../Core/Security.php';
        require_once __DIR__ . '/../../Core/OrderMailVars.php';
        require_once __DIR__ . '/../../Core/ErrorSummary.php';
        require_once __DIR__ . '/../../Core/CustomerInput.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';
        require_once __DIR__ . '/../../Core/ReminderConfirmMail.php';
        require_once __DIR__ . '/../../Models/ReminderConfirmation.php';
        require_once __DIR__ . '/../../Models/BlockedEmail.php';
        require_once __DIR__ . '/../../Models/CustomerRetention.php';

        $pageTitle    = 'Förbeställning';
        $activePage   = 'preorder';
        $extraStyles  = ['/assets/css/preorder.css'];
        $extraScripts = ['/assets/js/preorder.js'];

        // Server-side clock: a browser-supplied timestamp could be faked or left out.
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $_SESSION[self::FORM_SHOWN_AT_SESSION_KEY] = time();
        }

        if (Settings::get('preorder_enabled', '1') !== '1') {
            $reminderMessage = null;
            $reminderError   = null;

            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reminder_submit'])) {
                [$reminderMessage, $reminderError] = self::handleReminderSignup();
            }

            require __DIR__ . '/../../Views/public/_header.php';
            require __DIR__ . '/../../Views/public/vinterfoder_stangd.php';
            require __DIR__ . '/../../Views/public/_footer.php';
            return;
        }

        $error             = null;
        $successOrderNumber = $_SESSION[self::SUCCESS_ORDER_NUMBER_SESSION_KEY] ?? null;
        unset($_SESSION[self::SUCCESS_ORDER_NUMBER_SESSION_KEY]);
        $formValues        = ['customer_name' => '', 'customer_email' => ''];
        $cartItems         = [];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $attemptedEmail = strtolower(trim(RequestInput::string($_POST, 'customer_email')));
            $spamReason     = self::spamRejectionReason($attemptedEmail);

            if ($spamReason === 'honeypot') {
                // Silent: no error, so the bot learns nothing about the honeypot
            } elseif ($spamReason !== null) {
                $error = self::rejectionMessage($spamReason);
            } else {
                $formValues['customer_name']  = trim(RequestInput::string($_POST, 'customer_name'));
                $formValues['customer_email'] = trim(RequestInput::string($_POST, 'customer_email'));

                // Product ids come from the page's own select: anything else is tampering (400).
                // Quantities are typed, so a typo gets a form error below instead.
                $submittedProductIds = RequestInput::intList($_POST, 'product_id');
                $submittedQuantities = RequestInput::stringList($_POST, 'quantity');

                $validationErrors = array_values(array_filter([
                    CustomerInput::nameError($formValues['customer_name']),
                    CustomerInput::emailError($formValues['customer_email']),
                    BlockedEmail::isBlocked($formValues['customer_email']) ? self::blockedOrderMessage() : null,
                ]));

                $activeProducts = Product::getActiveProductsById();
                $orderItems     = [];

                if (empty($submittedProductIds)) {
                    $validationErrors[] = 'Lägg till minst en produkt i beställningen.';
                } else {
                    foreach ($submittedProductIds as $index => $productId) {
                        $quantity  = (int) ($submittedQuantities[$index] ?? 0);

                        $cartItems[] = [
                            'product_id' => $productId,
                            'quantity'   => $submittedQuantities[$index] ?? '',
                        ];

                        if (!isset($activeProducts[$productId])) {
                            $validationErrors[] = 'En vald produkt finns inte längre. Kontrollera din beställning.';
                            continue;
                        }

                        if ($quantity < 1 || $quantity > 9999) {
                            $validationErrors[] = 'Ange ett giltigt antal (1-9999) för ' . $activeProducts[$productId]['name'] . '.';
                            continue;
                        }

                        $orderItems[] = [
                            'product_id'       => $productId,
                            'quantity'         => $quantity,
                            'unit_price_ore'   => (int) $activeProducts[$productId]['price_ore'],
                            'needs_manual_work' => (int) $activeProducts[$productId]['needs_manual_work'],
                        ];
                    }
                }

                if ($validationErrors) {
                    $error = implode(' ', array_unique($validationErrors));
                } else {
                    // Recorded only for a valid order, so fixing a typo does not use up the hourly limit.
                    PreOrder::recordAttempt(self::clientIpHash());
                    $order = PreOrder::insertOrder(
                        $formValues['customer_name'],
                        $formValues['customer_email'],
                        $orderItems
                    );
                    try {
                        self::sendConfirmation(
                            $order['customer_id'],
                            $order['id'],
                            $orderItems,
                            $activeProducts,
                            $order
                        );
                    } catch (Throwable $e) {
                        error_log('Pre-order confirmation email failed for order ' . $order['id'] . ': ' . ErrorSummary::forLog($e));
                    }

                    // Redirect so F5 reloads a GET instead of re-sending the order. Dropping the
                    // shown-at time makes a double click or a re-sent old POST count as too fast.
                    $_SESSION[self::SUCCESS_ORDER_NUMBER_SESSION_KEY] = $order['order_number'];
                    unset($_SESSION[self::FORM_SHOWN_AT_SESSION_KEY]);
                    header('Location: ' . self::FORM_PATH, true, 303);
                    return;
                }
            }
        }

        $products     = Product::getActiveProducts();
        $privacyEmail = SiteEmails::privacy();

        require __DIR__ . '/../../Views/public/_header.php';
        require __DIR__ . '/../../Views/public/vinterfoder.php';
        require __DIR__ . '/../../Views/public/_footer.php';
    }

    /**
     * Stops a script from filling the customer list with addresses that later get the
     * season-opening mail. Shares the order form's spam checks and rate-limit table.
     * Double opt-in (28b): only a confirmation link is mailed; the customer is added on confirm.
     * The same answer whether a mail was sent or held back by the resend limit (no hint either way).
     *
     * @return array{0: ?string, 1: ?string} [success message, error message]
     */
    private static function handleReminderSignup(): array
    {
        $name       = trim(RequestInput::string($_POST, 'reminder_name'));
        $email      = strtolower(trim(RequestInput::string($_POST, 'reminder_email')));
        $spamReason = self::spamRejectionReason($email);

        if ($spamReason === 'honeypot') {
            return [self::REMINDER_SUCCESS_MESSAGE, null]; // fake success: reveal nothing to the bot
        }
        if ($spamReason !== null) {
            return [null, self::rejectionMessage($spamReason)];
        }
        $inputError = CustomerInput::nameError($name) ?? CustomerInput::emailError($email);
        if ($inputError !== null) {
            return [null, $inputError];
        }

        // Recorded only after validation, so a typo does not use up the hourly limit.
        PreOrder::recordAttempt(self::clientIpHash());

        // Same answer as a sent link: the form must not tell anyone which addresses are blocked
        if (BlockedEmail::isBlocked($email)) {
            return [self::REMINDER_SUCCESS_MESSAGE, null];
        }

        $config    = require __DIR__ . '/../../../config/config.php';
        $secretKey = $config['mail']['secret_key'];
        if (!ReminderConfirmation::claimSendSlot($email, $secretKey)) {
            return [self::REMINDER_SUCCESS_MESSAGE, null];
        }
        try {
            self::sendReminderConfirmation($name, $email, $config);
        } catch (RuntimeException $e) {
            ReminderConfirmation::releaseSendSlot($email, $secretKey);
            error_log('Reminder confirmation email failed: ' . ErrorSummary::forLog($e));
            return [null, self::REMINDER_SEND_FAILED_MESSAGE];
        }
        return [self::REMINDER_SUCCESS_MESSAGE, null];
    }

    /** No customer id and no role: no unsubscribe footer, nobody is on a list yet. */
    private static function sendReminderConfirmation(string $name, string $email, array $config): void
    {
        $expiresAt = time() + ReminderConfirmMail::LINK_VALID_DAYS * self::SECONDS_PER_DAY;
        $mail = ReminderConfirmMail::build($email, $name, $expiresAt, $config['app']['url'], $config['mail']['secret_key']);

        require_once __DIR__ . '/../../Core/MailService.php';
        (new MailService())->send($email, $name, $mail['subject'], $mail['html'], $mail['plain'], ['namn' => $name]);
    }

    /** Public for tests that look up this request's rate-limit rows. */
    public static function clientIpHash(): string
    {
        $config = require __DIR__ . '/../../../config/config.php';
        return PreOrder::hashIp($_SERVER['REMOTE_ADDR'] ?? '', $config['mail']['secret_key']);
    }

    /**
     * Returns why a public POST looks like spam (a preorder_rejected_log reason), or null.
     * Logs every rejection. Cheap checks that need no shared state come before the IP limit.
     */
    private static function spamRejectionReason(string $attemptedEmail): ?string
    {
        $hashedIp = self::clientIpHash();
        $reason   = match (true) {
            !Security::validateCsrf($_POST['csrf_token'] ?? null) => 'csrf',
            !empty($_POST['website'])                             => 'honeypot',
            self::isSubmittedTooFast()                            => 'timing',
            !PreOrder::checkRateLimit($hashedIp)                  => 'rate_limit',
            default                                               => null,
        };

        if ($reason !== null) {
            $loggedEmail = ($reason === 'honeypot' && $attemptedEmail !== '') ? $attemptedEmail : null;
            PreOrder::logRejected($hashedIp, $reason, $loggedEmail);
        }
        return $reason;
    }

    /** A POST without a recorded page view counts as too fast: the form was never shown. */
    private static function isSubmittedTooFast(): bool
    {
        $shownAt = $_SESSION[self::FORM_SHOWN_AT_SESSION_KEY] ?? null;
        return !is_int($shownAt) || time() - $shownAt < self::MIN_SECONDS_BEFORE_SUBMIT;
    }

    /** Shown, not silent: a real order must not vanish. Whoever types the address learns it is blocked (user OK 2026-12-29). */
    private static function blockedOrderMessage(): string
    {
        return 'Vi kan inte ta emot beställningar till den här e-postadressen. Kontakta oss på ' . SiteEmails::contact() . '.';
    }

    private static function rejectionMessage(string $spamReason): string
    {
        return match ($spamReason) {
            'csrf'       => 'Ogiltig begäran, försök igen.',
            'timing'     => 'Formuläret skickades för snabbt. Vänta några sekunder och försök igen.',
            'rate_limit' => 'Många har skickat formuläret från ditt nätverk den senaste timmen. '
                . 'Försök igen om en stund, eller mejla oss på ' . SiteEmails::contact() . '.',
        };
    }

    private static function sendConfirmation(
        int $customerId,
        int $orderId,
        array $orderItems,
        array $activeProducts,
        array $order = []
    ): void {
        // Sent even with ingen_mejl: it blocks only non-order mail (decision 2026-12-23)
        $customer = Customer::getCustomerById($customerId);
        if (!$customer) return;
        $roles = array_column($customer['roles'], 'name');
        // Stored values, not the typed ones: anyone can order with someone else's address.
        $customerName  = $customer['name'];
        $customerEmail = $customer['email'];

        // Build {varor} — product list lines
        $lines = [];
        foreach ($orderItems as $item) {
            $name    = $activeProducts[$item['product_id']]['name'] ?? 'Okänd produkt';
            $lines[] = sprintf('%s × %d st', $name, $item['quantity']);
        }
        $varaPlain = implode("\n", $lines);
        $varaHtml  = implode('<br>', array_map('htmlspecialchars', $lines));

        $tmpl = MailTemplate::findBySystemKey(MailTemplate::KEY_ORDER_CONFIRMATION);
        if ($tmpl === null) {
            error_log('sendConfirmation: no mail_templates row with system_key order_confirmation');
            return;
        }

        $vars = OrderMailVars::build(
            $customerName,
            $varaPlain,
            $order['order_number'] ?? ''
        );

        // For HTML body, swap plain newline product list for <br> separated version
        $bodyHtml  = nl2br(htmlspecialchars($tmpl['brodtext']));
        $bodyHtml  = str_replace('{varor}', $varaHtml, $bodyHtml);
        $bodyPlain = $tmpl['brodtext'];

        // Since 28 an order never re-adds the season role, so offer it (not to the owner's ingen_mejl block)
        if (!in_array(self::SEASON_ROLE, $roles, true) && !in_array('ingen_mejl', $roles, true)) {
            $resubscribeUrl = self::resubscribeUrl($customerId);
            $bodyPlain .= "\n\n" . self::RESUBSCRIBE_QUESTION . "\n" . self::RESUBSCRIBE_LINK_TEXT . ":\n" . $resubscribeUrl;
            $bodyHtml  .= '<p>' . htmlspecialchars(self::RESUBSCRIBE_QUESTION) . ' <a href="'
                . htmlspecialchars($resubscribeUrl) . '">' . htmlspecialchars(self::RESUBSCRIBE_LINK_TEXT) . '</a></p>';
        }

        require_once __DIR__ . '/../../Core/MailService.php';
        $mailer = new MailService();
        $mailer->send(
            $customerEmail,
            $customerName,
            $tmpl['amne'],
            $bodyHtml,
            $bodyPlain,
            $vars,
            'vinterfoder',
            $customerId,
            $orderId
        );
    }

    private static function resubscribeUrl(int $customerId): string
    {
        require_once __DIR__ . '/../../Core/SubscribeToken.php';
        $config = require __DIR__ . '/../../../config/config.php';
        $token  = SubscribeToken::sign($customerId, self::SEASON_ROLE, $config['mail']['secret_key']);
        return $config['app']['url'] . self::SUBSCRIBE_PATH
            . '?id=' . $customerId . '&roll=' . urlencode(self::SEASON_ROLE) . '&token=' . $token;
    }
}

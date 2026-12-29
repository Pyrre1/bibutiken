<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Spam checks on the open winter feed order form.
 * Needs the local test database. Every test is rolled back.
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class PreOrderFormSpamTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.98'; // TEST-NET-1, never a real visitor
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        Settings::set('preorder_enabled', '1');
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN];
        $_SERVER['REMOTE_ADDR'] = self::TEST_IP;
    }

    protected function tearDown(): void
    {
        $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** The old check trusted a browser timestamp and passed when the field was missing. */
    public function testOrderWithoutPageLoadIsRejectedAsTooFast(): void
    {
        $page = $this->postOrder();

        self::assertStringContainsString('för snabbt', $page);
    }

    public function testPageLoadRecordsFormShownTime(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        PreOrderController::index();
        ob_end_clean();

        self::assertIsInt($_SESSION[self::SESSION_KEY_FORM_SHOWN_AT] ?? null);
    }

    public function testRateLimitAllowsUpToLimitPerIp(): void
    {
        $hashedIp = PreOrderController::clientIpHash();
        for ($i = 1; $i < PreOrder::SUBMITS_PER_IP_PER_HOUR; $i++) {
            PreOrder::recordAttempt($hashedIp);
        }
        self::assertTrue(PreOrder::checkRateLimit($hashedIp));

        PreOrder::recordAttempt($hashedIp);
        self::assertFalse(PreOrder::checkRateLimit($hashedIp));
    }

    /** The privacy text named a hardcoded address, then the sender address (webb@) nobody reads. */
    public function testPrivacyTextLinksConfiguredPrivacyEmail(): void
    {
        $privacyEmail = SiteEmails::privacy();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        PreOrderController::index();
        $page = (string) ob_get_clean();

        self::assertStringContainsString(
            'kontakta oss på <a href="mailto:' . $privacyEmail . '">' . $privacyEmail . '</a>',
            $page
        );
    }

    private function postOrder(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'customer_name'  => 'Test Testsson',
            'customer_email' => 'order-spam-test@example.invalid',
            'csrf_token'     => self::CSRF_TOKEN,
        ];
        ob_start();
        PreOrderController::index();
        return (string) ob_get_clean();
    }
}

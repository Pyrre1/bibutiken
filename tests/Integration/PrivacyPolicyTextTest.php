<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';
require_once __DIR__ . '/../../app/Core/MailService.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Models/CustomerRetention.php';
require_once __DIR__ . '/../../app/Models/ReminderConfirmation.php';
require_once __DIR__ . '/../../app/Controllers/Public/PrivacyController.php';
require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';

/**
 * The privacy policy states what the code does (104): periods come from the code's constants,
 * so the text can't drift. Both order-season forms warn that inactive customers are removed.
 * Needs the bibdev stack (header banners, settings); rolled back. Separate processes: views use require_once.
 */
#[RunTestsInSeparateProcesses]
final class PrivacyPolicyTextTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const HOST_BACKUP_TEXT = '14 dagar';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        $connection = Database::getConnection();
        if (getenv('DB_NAME') === self::TEST_DATABASE && $connection->inTransaction()) {
            $connection->rollBack();
        }
    }

    public function testPolicyStatesTheRealRetentionPeriods(): void
    {
        $page = $this->render([PrivacyController::class, 'index']);

        self::assertStringNotContainsString('24 timmar', $page, 'old, wrong IP period');
        self::assertStringContainsString(PreOrder::RATE_LIMIT_RETENTION_HOURS . ' timmar', $page);
        self::assertStringContainsString(PreOrder::REJECTED_LOG_RETENTION_DAYS . ' dagar', $page);
        self::assertStringContainsString(CustomerRetention::INACTIVE_SEASONS . ' säsonger', $page);
        self::assertStringContainsString(MailService::MAIL_LOG_RETENTION_YEARS . ' år', $page);
        self::assertStringContainsString(MailService::UNLINKED_RETENTION_DAYS . ' dagar', $page);
        self::assertStringContainsString(ReminderConfirmation::RESEND_AFTER_DAYS . ' dagar', $page);
        self::assertStringContainsString(self::HOST_BACKUP_TEXT, $page);
    }

    public function testPolicyNamesEachLegalBasis(): void
    {
        $page = $this->render([PrivacyController::class, 'index']);

        self::assertStringContainsString('avtal', $page);
        self::assertStringContainsString('berättigat intresse', $page);
        self::assertStringContainsString('samtycke', $page);
    }

    public function testPolicyExplainsUnsubscribeBlockListAndExports(): void
    {
        $page = $this->render([PrivacyController::class, 'index']);

        self::assertStringContainsString('Avregistrera mig från dessa mejl', $page);
        self::assertStringContainsString('mejl som gäller din beställning', $page, 'order mail continues after unsubscribe');
        self::assertStringContainsString('spärr', $page);
        self::assertStringContainsString('exporter', $page);
    }

    /** One erase request covers the whole company, but the Bookkeeping Act keeps accounting records 7 years (Art. 17(3)(b)). */
    public function testPolicyExplainsBookkeepingIsKeptByLaw(): void
    {
        $page = $this->render([PrivacyController::class, 'index']);

        self::assertStringContainsString('bokföringslagen', $page);
        self::assertStringContainsString('7 år', $page);
    }

    public function testOpenOrderFormWarnsInactiveCustomersAreRemoved(): void
    {
        Settings::set('preorder_enabled', '1');

        $page = $this->render([PreOrderController::class, 'index']);

        self::assertStringContainsString($this->inactivityLine(), $page);
    }

    public function testClosedOrderPageWarnsInactiveCustomersAreRemoved(): void
    {
        Settings::set('preorder_enabled', '0');

        $page = $this->render([PreOrderController::class, 'index']);

        self::assertStringContainsString($this->inactivityLine(), $page);
    }

    private function inactivityLine(): string
    {
        return 'Beställer du inte på ' . CustomerRetention::INACTIVE_SEASONS . ' säsonger';
    }

    private function render(callable $controllerAction): string
    {
        ob_start();
        try {
            $controllerAction();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}

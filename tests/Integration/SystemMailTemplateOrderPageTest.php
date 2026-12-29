<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminOrderController.php';

/**
 * Arrival/reminder modals are filled from the system templates by key, not by name (40).
 * Needs the bibdev stack; rolled back. Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class SystemMailTemplateOrderPageTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const ARRIVAL_SUBJECT = 'arrival-subject-systemmailtemplatetest';
    private const REMINDER_SUBJECT = 'reminder-subject-systemmailtemplatetest';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['admin_id' => 1];
    }

    protected function tearDown(): void
    {
        $_GET = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testRenamedTemplatesStillFillModals(): void
    {
        $this->renameAndSetSubject('arrival', self::ARRIVAL_SUBJECT);
        $this->renameAndSetSubject('reminder', self::REMINDER_SUBJECT);

        $page = $this->orderPage();

        self::assertStringContainsString('value="' . self::ARRIVAL_SUBJECT . '"', $page);
        self::assertStringContainsString('value="' . self::REMINDER_SUBJECT . '"', $page);
    }

    private function renameAndSetSubject(string $systemKey, string $subject): void
    {
        $stmt = Database::getConnection()->prepare(
            'UPDATE mail_templates SET namn = ?, amne = ? WHERE system_key = ?'
        );
        $stmt->execute(['Omdöpt ' . $systemKey, $subject, $systemKey]);
        self::assertSame(1, $stmt->rowCount(), "System template '$systemKey' missing. Run db/024 on the dev database.");
    }

    private function orderPage(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        ob_start();
        AdminOrderController::index();
        return (string) ob_get_clean();
    }
}

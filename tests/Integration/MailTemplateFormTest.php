<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminMailController.php';

/** Needs the local test database. Every test is rolled back. */
final class MailTemplateFormTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const STORED_BODY = 'stored-body-mailtemplateformtest';
    private const TYPED_BODY = 'typed-body-mailtemplateformtest {pris}';
    private const TYPED_SUBJECT = 'typed-subject-mailtemplateformtest';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
    }

    protected function tearDown(): void
    {
        $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testFailedEditRefillsTypedTextAndOpensCard(): void
    {
        $templateId = $this->insertTemplate();

        $page = $this->post([
            'csrf_token'  => self::CSRF_TOKEN,
            'template_id' => (string) $templateId,
            'namn'        => 'Testmall',
            'amne'        => self::TYPED_SUBJECT,
            'brodtext'    => self::TYPED_BODY,
            'roll'        => 'vinterfoder',
        ]);

        self::assertStringContainsString('Okänd variabel', $page);
        self::assertStringContainsString(Security::e(self::TYPED_BODY), $page);
        self::assertStringNotContainsString(self::STORED_BODY, $page);
        self::assertStringContainsString('id="tmpl-' . $templateId . '" open>', $page);
        self::assertSame(self::STORED_BODY, $this->storedBody($templateId));
    }

    public function testFailedNewTemplateRefillsNewForm(): void
    {
        $page = $this->post([
            'csrf_token'  => self::CSRF_TOKEN,
            'template_id' => '0',
            'namn'        => '',
            'amne'        => self::TYPED_SUBJECT,
            'brodtext'    => self::TYPED_BODY,
            'roll'        => 'vinterfoder',
        ]);

        self::assertStringContainsString('Alla fält måste fyllas i.', $page);
        self::assertStringContainsString('value="' . self::TYPED_SUBJECT . '"', $page);
        self::assertStringContainsString(Security::e(self::TYPED_BODY) . '</textarea>', $page);
        self::assertStringContainsString('id="tmpl-new" style="margin-top:var(--space-6)" open>', $page);
    }

    /** A forged cross-site POST must not pre-fill a template the owner could then save with one click. */
    public function testBadCsrfDoesNotRefillForm(): void
    {
        $page = $this->post([
            'csrf_token'  => 'wrong',
            'template_id' => '0',
            'namn'        => 'Testmall',
            'amne'        => self::TYPED_SUBJECT,
            'brodtext'    => self::TYPED_BODY,
            'roll'        => 'vinterfoder',
        ]);

        self::assertStringContainsString('Ogiltig begäran', $page);
        self::assertStringNotContainsString(self::TYPED_SUBJECT, $page);
        self::assertStringNotContainsString(Security::e(self::TYPED_BODY), $page);
    }

    private function insertTemplate(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO mail_templates (namn, amne, brodtext, roll, created_at, updated_at)
              VALUES (?, ?, ?, ?, NOW(), NOW())'
        )->execute(['Testmall', 'Stored subject', self::STORED_BODY, 'vinterfoder']);
        return (int) $pdo->lastInsertId();
    }

    private function storedBody(int $templateId): string
    {
        $stmt = Database::getConnection()->prepare('SELECT brodtext FROM mail_templates WHERE id = ?');
        $stmt->execute([$templateId]);
        return (string) $stmt->fetchColumn();
    }

    /** @param array<string, string> $params */
    private function post(array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'save_template'] + $params;
        ob_start();
        AdminMailController::index();
        return (string) ob_get_clean();
    }
}

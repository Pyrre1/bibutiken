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

    public function testUnknownRoleIsRefused(): void
    {
        $page = $this->post($this->newTemplateParams('okand-roll-mailtemplateformtest'));

        self::assertStringContainsString('Okänd roll.', $page);
        self::assertSame(0, $this->countTemplatesWithSubject(self::TYPED_SUBJECT));
    }

    public function testKnownRoleNotYetInDatabaseIsSaved(): void
    {
        $page = $this->post($this->newTemplateParams('generell'));

        self::assertStringContainsString('Mall skapad.', $page);
        self::assertSame(1, $this->countTemplatesWithSubject(self::TYPED_SUBJECT));
    }

    /** A role already stored stays valid, so editing such a template does not force a role change. */
    public function testRoleAlreadyInDatabaseIsSaved(): void
    {
        $storedRole = 'lagrad-roll-mailtemplateformtest';
        $templateId = $this->insertTemplate($storedRole);

        $page = $this->post(['template_id' => (string) $templateId] + $this->newTemplateParams($storedRole));

        self::assertStringContainsString('Mall uppdaterad.', $page);
        self::assertSame(1, $this->countTemplatesWithSubject(self::TYPED_SUBJECT));
    }

    /** System templates (40): text editable, role locked even if a different one is posted. */
    public function testSystemTemplateRenameKeepsRoleAndKey(): void
    {
        $templateId = $this->systemTemplateId('arrival');

        $page = $this->post([
            'csrf_token'  => self::CSRF_TOKEN,
            'template_id' => (string) $templateId,
            'namn'        => 'Omdöpt mall',
            'amne'        => self::TYPED_SUBJECT,
            'brodtext'    => self::STORED_BODY,
            'roll'        => 'generell',
        ]);

        self::assertStringContainsString('Mall uppdaterad.', $page);
        $row = $this->templateRow($templateId);
        self::assertSame('Omdöpt mall', $row['namn']);
        self::assertSame('vinterfoder', $row['roll']);
        self::assertSame('arrival', $row['system_key']);
    }

    public function testSystemTemplateDeleteIsRefused(): void
    {
        $templateId = $this->systemTemplateId('order_confirmation');

        $page = $this->post([
            'action'      => 'delete_template',
            'csrf_token'  => self::CSRF_TOKEN,
            'template_id' => (string) $templateId,
        ]);

        self::assertStringContainsString('Systemmallar kan inte tas bort.', $page);
        self::assertNotNull($this->templateRow($templateId));
    }

    public function testSystemTemplateCardHasNoRoleSelectOrDeleteButton(): void
    {
        $templateId = $this->systemTemplateId('reminder');

        $page = $this->get();

        self::assertStringNotContainsString('id="roll-' . $templateId . '"', $page);
        self::assertStringNotContainsString('data-id="' . $templateId . '"', $page);
    }

    private function systemTemplateId(string $systemKey): int
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM mail_templates WHERE system_key = ?');
        $stmt->execute([$systemKey]);
        $id = $stmt->fetchColumn();
        self::assertNotFalse($id, "System template '$systemKey' missing. Run db/024 on the dev database.");
        return (int) $id;
    }

    /** @return array<string, mixed>|null */
    private function templateRow(int $templateId): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT namn, roll, system_key FROM mail_templates WHERE id = ?');
        $stmt->execute([$templateId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private function get(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        ob_start();
        AdminMailController::index();
        return (string) ob_get_clean();
    }

    /** @return array<string, string> */
    private function newTemplateParams(string $role): array
    {
        return [
            'csrf_token'  => self::CSRF_TOKEN,
            'template_id' => '0',
            'namn'        => 'Testmall',
            'amne'        => self::TYPED_SUBJECT,
            'brodtext'    => self::STORED_BODY,
            'roll'        => $role,
        ];
    }

    private function countTemplatesWithSubject(string $subject): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM mail_templates WHERE amne = ?');
        $stmt->execute([$subject]);
        return (int) $stmt->fetchColumn();
    }

    private function insertTemplate(string $role = 'vinterfoder'): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO mail_templates (namn, amne, brodtext, roll, created_at, updated_at)
              VALUES (?, ?, ?, ?, NOW(), NOW())'
        )->execute(['Testmall', 'Stored subject', self::STORED_BODY, $role]);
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
        $_POST = $params + ['action' => 'save_template'];
        ob_start();
        AdminMailController::index();
        return (string) ob_get_clean();
    }
}

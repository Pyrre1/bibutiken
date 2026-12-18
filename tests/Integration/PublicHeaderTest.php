<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PrivacyController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Shared public header. Needs the local test database (the header reads banners).
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class PublicHeaderTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const THIRD_PARTY_FONT_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com'];
    private const OLD_HARDCODED_EMAIL = 'info@strangnas-biredskap.se';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
    }

    /** Google Fonts sent every visitor's IP to Google. Fonts are now served from our own host. */
    public function testLoadsNoThirdPartyFonts(): void
    {
        $page = $this->renderPrivacyPage();

        self::assertStringContainsString('/assets/css/fonts.css', $page);
        foreach (self::THIRD_PARTY_FONT_HOSTS as $host) {
            self::assertStringNotContainsString($host, $page);
        }
    }

    /** Header and privacy page hardcoded one address; contact and GDPR mail now go to configured ones. */
    public function testHeaderLinksContactEmailAndPrivacyPageLinksPrivacyEmail(): void
    {
        $page = $this->renderPrivacyPage();

        self::assertStringContainsString('href="mailto:' . SiteEmails::contact() . '"', $page);
        self::assertStringContainsString('href="mailto:' . SiteEmails::privacy() . '"', $page);
        self::assertStringNotContainsString(self::OLD_HARDCODED_EMAIL, $page);
        self::assertStringNotContainsString((string) getenv('MAIL_FROM'), $page);
    }

    /** PrivacyController set $title, but the header reads $pageTitle. */
    public function testPrivacyPageHasOwnTitle(): void
    {
        self::assertStringContainsString('<title>Integritetspolicy - Bibutiken</title>', $this->renderPrivacyPage());
    }

    private function renderPrivacyPage(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        PrivacyController::index();
        return (string) ob_get_clean();
    }
}

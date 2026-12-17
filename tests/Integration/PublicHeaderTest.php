<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PrivacyController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';

/**
 * Shared public header. Needs the local test database (the header reads banners).
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class PublicHeaderTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const THIRD_PARTY_FONT_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com'];

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
    }

    /** Google Fonts sent every visitor's IP to Google. Fonts are now served from our own host. */
    public function testLoadsNoThirdPartyFonts(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        PrivacyController::index();
        $page = (string) ob_get_clean();

        self::assertStringContainsString('/assets/css/fonts.css', $page);
        foreach (self::THIRD_PARTY_FONT_HOSTS as $host) {
            self::assertStringNotContainsString($host, $page);
        }
    }
}

<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/Asset.php';

/** 152: CSS/JS URLs carry the file's change time, so a changed file is fetched, not served from cache. */
final class AssetTest extends TestCase
{
    private const PUBLIC_DIR = __DIR__ . '/../public';
    private const EXISTING = '/assets/js/admin-orders.js';
    private const MISSING = '/assets/js/no-such-file.js';
    private const APP_GLOB_DEPTHS = ['/*.php', '/*/*.php', '/*/*/*.php'];
    private const ASSET_LITERAL = '#[\'"](/assets/(?:css|js)/[^\'"?]+)[\'"]#';

    public function testUrlCarriesFileChangeTime(): void
    {
        $expected = self::EXISTING . '?v=' . filemtime(self::PUBLIC_DIR . self::EXISTING);

        self::assertSame($expected, Asset::url(self::EXISTING));
    }

    public function testMissingFileKeepsPathAndIsLogged(): void
    {
        $this->expectErrorLog();

        self::assertSame(self::MISSING, Asset::url(self::MISSING));
    }

    /** A typo would only show as a log line and an unversioned URL: catch it here instead. */
    public function testEveryAssetPathInAppExists(): void
    {
        $paths = [];
        foreach (self::APP_GLOB_DEPTHS as $pattern) {
            foreach (glob(__DIR__ . '/../app' . $pattern) as $file) {
                preg_match_all(self::ASSET_LITERAL, (string) file_get_contents($file), $matches);
                $paths = [...$paths, ...$matches[1]];
            }
        }
        self::assertNotEmpty($paths, 'no asset paths found: pattern out of date?');

        $missing = array_values(array_filter(array_unique($paths), fn(string $path) => !is_file(self::PUBLIC_DIR . $path)));
        self::assertSame([], $missing);
    }
}

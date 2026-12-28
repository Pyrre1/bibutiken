<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard (group 4): controllers read request fields only through RequestInput, so an
 * array or text where a string or number belongs is a 400, never a TypeError (500) or a silent
 * (int) array === 1. Static: the handlers end in exit, which an in-process test cannot survive.
 */
final class RawRequestInputGuardTest extends TestCase
{
    private const CONTROLLER_DIR = __DIR__ . '/../app/Controllers/';
    /** Grows per finding in group 4; becomes every controller when the group is done. */
    private const COVERED_CONTROLLERS = [
        'Public/PreOrderController.php',
        'Admin/LoginController.php',
        'Admin/AdminOrderController.php',
        'Admin/CustomerController.php',
        'Admin/AdminBeeProductController.php',
        'Admin/HoursController.php',
        'Admin/AdminProductController.php',
        'Admin/BannerController.php',
        'Admin/AdminMailController.php',
    ];
    /** Safe with any type: isset()/empty() never throw, and validateCsrf takes mixed. */
    private const ALLOWED_RAW_READS = [
        '/\bisset\(\s*\$_(?:POST|GET)\[[^\]]+\]\s*\)/',
        '/\bempty\(\s*\$_(?:POST|GET)\[[^\]]+\]\s*\)/',
        '/Security::validateCsrf\(\$_POST\[\'csrf_token\'\] \?\? null\)/',
    ];
    private const RAW_READ_PATTERN = '/\$_(?:POST|GET)\s*\[/';

    /** @return array<string, array{string}> */
    public static function controllers(): array
    {
        $cases = [];
        foreach (self::COVERED_CONTROLLERS as $file) {
            $cases[$file] = [$file];
        }
        return $cases;
    }

    #[DataProvider('controllers')]
    public function testControllerReadsNoRawRequestFields(string $file): void
    {
        $lines = file(self::CONTROLLER_DIR . $file, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines, "Cannot read $file");

        $rawReads = [];
        foreach ($lines as $index => $line) {
            $withoutAllowed = preg_replace(self::ALLOWED_RAW_READS, '', $line);
            if (preg_match(self::RAW_READ_PATTERN, $withoutAllowed) === 1) {
                $rawReads[] = ($index + 1) . ': ' . trim($line);
            }
        }

        self::assertSame([], $rawReads, "Read these through RequestInput in $file");
    }
}

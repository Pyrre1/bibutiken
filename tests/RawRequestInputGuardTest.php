<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard (group 4): controllers read request fields only through RequestInput, so an
 * array or text where a string or number belongs is a 400, never a TypeError (500) or a silent
 * (int) array === 1. Static: the handlers end in exit, which an in-process test cannot survive.
 * Covers every controller (group 4 end); a new controller is checked without being listed.
 */
final class RawRequestInputGuardTest extends TestCase
{
    private const CONTROLLER_GLOB = __DIR__ . '/../app/Controllers/*/*.php';
    /** "$input = $_POST;" or "$input = $isPost ? $_POST : $_GET;": reads of $input are raw reads too. */
    private const ALIAS_PATTERN = '/\$(\w+)\s*=\s*(?:[^;=]*\?\s*)?\$_(?:POST|GET)\s*(?::\s*\$_(?:POST|GET)\s*)?;/';
    private const SUPERGLOBALS = ['_POST', '_GET'];

    /** @return array<string, array{string}> */
    public static function controllers(): array
    {
        $files = glob(self::CONTROLLER_GLOB);
        self::assertNotEmpty($files, 'No controllers found');
        $cases = [];
        foreach ($files as $file) {
            $cases[basename(dirname($file)) . '/' . basename($file)] = [$file];
        }
        return $cases;
    }

    #[DataProvider('controllers')]
    public function testControllerReadsNoRawRequestFields(string $file): void
    {
        $source = file_get_contents($file);
        self::assertIsString($source, "Cannot read $file");

        $rawVariables = self::rawVariables($source);
        // Safe with any type: isset()/empty() never throw, and validateCsrf takes mixed.
        $allowedReads = [
            '/\bisset\(\s*\$' . $rawVariables . '\[[^\]]+\]\s*\)/',
            '/\bempty\(\s*\$' . $rawVariables . '\[[^\]]+\]\s*\)/',
            '/Security::validateCsrf\(\$_POST\[\'csrf_token\'\] \?\? null\)/',
        ];
        $rawReadPattern = '/\$' . $rawVariables . '\s*\[/';

        $rawReads = [];
        foreach (explode("\n", $source) as $index => $line) {
            $withoutAllowed = preg_replace($allowedReads, '', $line);
            if (preg_match($rawReadPattern, $withoutAllowed) === 1) {
                $rawReads[] = ($index + 1) . ': ' . trim($line);
            }
        }

        self::assertSame([], $rawReads, 'Read these through RequestInput in ' . basename($file));
    }

    /** The alias rule itself: a guard that misses $input would pass on raw reads. */
    public function testAliasOfSuperglobalCountsAsRaw(): void
    {
        $source = '<?php $input = $isPost ? $_POST : $_GET; $x = RequestInput::string($_POST, \'a\');';

        self::assertSame('(?:_POST|_GET|input)', self::rawVariables($source));
    }

    /** Regex alternation of $_POST, $_GET and every variable this file assigns from them. */
    private static function rawVariables(string $source): string
    {
        preg_match_all(self::ALIAS_PATTERN, $source, $matches);
        $names = array_unique([...self::SUPERGLOBALS, ...$matches[1]]);
        return '(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names)) . ')';
    }
}

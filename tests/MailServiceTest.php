<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/MailService.php';

final class MailServiceTest extends TestCase
{
    public function testHtmlBodyEscapesCustomerValues(): void
    {
        $html = MailService::substituteHtml('<p>Hej {namn}</p>', ['namn' => '<b>Anna</b> & "Bo"']);

        self::assertSame('<p>Hej &lt;b&gt;Anna&lt;/b&gt; &amp; &quot;Bo&quot;</p>', $html);
    }

    public function testHtmlBodyKeepsLineBreaksInProductList(): void
    {
        $html = MailService::substituteHtml('{vara}', ['vara' => "Foder\nLåda"]);

        self::assertSame("Foder<br />\nLåda", $html);
    }

    public function testPlainTextIsNotEscaped(): void
    {
        self::assertSame('Hej Bo & Co', MailService::substitute('Hej {namn}', ['namn' => 'Bo & Co']));
    }
}

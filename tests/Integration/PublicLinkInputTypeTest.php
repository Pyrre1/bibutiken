<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tampered field types on the signed mail links (group 4 end): /avregistrera, /prenumerera and
 * /paminnelse/bekrafta read through RequestInput. Over HTTP (TEST_BASE_URL, set in
 * scripts/test.sh): the handlers render a page and the Router sets the 400.
 */
final class PublicLinkInputTypeTest extends TestCase
{
    private const HTTP_BAD_REQUEST = 400;
    private const ROUTER_BAD_REQUEST_TEXT = 'Ogiltig begäran';
    /** Heading of avregistrerad_fel.php, the link error page with help text. */
    private const FRIENDLY_ERROR_HEADING = 'Något gick fel';

    protected function setUp(): void
    {
        if (getenv('TEST_BASE_URL') === false) {
            self::markTestSkipped('Requires TEST_BASE_URL');
        }
    }

    /** @return array<string, array{string, string, string}> method, path, query string */
    public static function tamperedLinks(): array
    {
        return [
            // (int) array was 1 and (string) array was "Array" + a warning; the token check then failed.
            'unsubscribe id as array'      => ['GET', '/avregistrera', 'id[]=1&roll=vinterfoder&token=x'],
            'unsubscribe roll as array'    => ['GET', '/avregistrera', 'id=1&roll[]=vinterfoder&token=x'],
            'unsubscribe token as array'   => ['POST', '/avregistrera', 'id=1&roll=vinterfoder&token[]=x'],
            'one-click id as array'        => ['POST', '/avregistrera/direkt', 'id[]=1&roll=vinterfoder&token=x'],
            'one-click token as array'     => ['POST', '/avregistrera/direkt', 'id=1&roll=vinterfoder&token[]=x'],
            'subscribe id as array'        => ['GET', '/prenumerera', 'id[]=1&roll=vinterfoder&token=x'],
            'subscribe token as array'     => ['POST', '/prenumerera', 'id=1&roll=vinterfoder&token[]=x'],
            'reminder epost as array'      => ['GET', '/paminnelse/bekrafta', 'epost[]=a@b.se&namn=x&giltig=1&token=x'],
            'reminder giltig as array'     => ['GET', '/paminnelse/bekrafta', 'epost=a@b.se&namn=x&giltig[]=1&token=x'],
        ];
    }

    #[DataProvider('tamperedLinks')]
    public function testTamperedLinkIsBadRequest(string $method, string $path, string $query): void
    {
        [$status, $page] = $this->request($method, $path, $query);

        self::assertSame(self::HTTP_BAD_REQUEST, $status);
        self::assertStringContainsString(self::ROUTER_BAD_REQUEST_TEXT, $page);
    }

    /** @return array<string, array{string, string}> path, query string */
    public static function mangledLinks(): array
    {
        return [
            'unsubscribe id with junk' => ['/avregistrera', 'id=12abc&roll=vinterfoder&token=x'],
            'reminder giltig as text'  => ['/paminnelse/bekrafta', 'epost=a@b.se&namn=x&giltig=snart&token=x'],
        ];
    }

    /** A link a mail client mangled is no attack: the person keeps the page with help text. */
    #[DataProvider('mangledLinks')]
    public function testMangledLinkKeepsFriendlyErrorPage(string $path, string $query): void
    {
        [, $page] = $this->request('GET', $path, $query);

        self::assertStringContainsString(self::FRIENDLY_ERROR_HEADING, $page);
        self::assertStringNotContainsString(self::ROUTER_BAD_REQUEST_TEXT, $page);
    }

    /** @return array{int, string} status, body */
    private function request(string $method, string $path, string $query): array
    {
        $curl = curl_init(rtrim((string) getenv('TEST_BASE_URL'), '/') . $path . '?' . $query);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        // POST handlers read the body, not the query: send the same fields there too.
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $query);
        }
        $page = curl_exec($curl);
        self::assertNotFalse($page, 'HTTP request failed: ' . curl_error($curl));
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $page];
    }
}

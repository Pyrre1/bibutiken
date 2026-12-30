<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/AdminDeviceCookie.php';
require_once __DIR__ . '/../../app/Models/LoginThrottle.php';

/**
 * Login over real HTTP against the running stack.
 * Finding 44: parallel wrong logins must not get more password checks than the lockout allows
 * (the race only shows with parallel requests). Finding 43: a successful login sets the device cookie.
 * The test user is committed (the web server cannot see a test transaction) and deleted in tearDown,
 * together with the shared unknown-devices counter it uses.
 */
final class LoginLockoutRaceTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_USERNAME = 'lockout-race-test-user';
    private const WRONG_PASSWORD = 'wrong-password-lockout-race-test';
    private const LOGIN_PATH = '/admin/login';
    private const PARALLEL_REQUESTS = 12;
    private const TEST_PASSWORD = 'correct-horse-lockout-race-test';
    private const HTTP_TIMEOUT_SECONDS = 20;

    private string $baseUrl;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        $baseUrl = getenv('TEST_BASE_URL');
        if ($baseUrl === false || $baseUrl === '') {
            self::markTestSkipped('Requires TEST_BASE_URL (set by scripts/test.sh)');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->deleteTestRows();
        Database::getConnection()
            ->prepare('INSERT INTO admin_users (username, password_hash) VALUES (?, ?)')
            ->execute([self::TEST_USERNAME, password_hash(self::TEST_PASSWORD, PASSWORD_DEFAULT)]);
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            $this->deleteTestRows();
        }
    }

    public function testParallelWrongLoginsGetAtMostMaxPasswordChecks(): void
    {
        // One session per request: requests sharing a PHP session are serialized by the session lock.
        $sessions = [];
        for ($i = 0; $i < self::PARALLEL_REQUESTS; $i++) {
            $sessions[] = $this->openLoginSession();
        }

        $this->postLoginsInParallel($sessions, self::WRONG_PASSWORD);

        $stmt = Database::getConnection()->prepare(
            "SELECT COUNT(*) FROM admin_login_log WHERE username = ? AND result = 'wrong_password'"
        );
        $stmt->execute([self::TEST_USERNAME]);
        self::assertLessThanOrEqual(LoginThrottle::MAX_ATTEMPTS, (int) $stmt->fetchColumn());
    }

    public function testSuccessfulLoginSetsDeviceCookie(): void
    {
        $setCookies = $this->postLoginsInParallel([$this->openLoginSession()], self::TEST_PASSWORD);

        $deviceCookies = array_values(array_filter(
            $setCookies[0],
            static fn (string $header): bool => str_starts_with($header, AdminDeviceCookie::NAME . '=')
        ));
        self::assertCount(1, $deviceCookies);
        self::assertStringContainsStringIgnoringCase('path=/admin', $deviceCookies[0]);
        self::assertStringContainsStringIgnoringCase('httponly', $deviceCookies[0]);
        self::assertStringContainsStringIgnoringCase('samesite=strict', $deviceCookies[0]);
        self::assertStringContainsStringIgnoringCase('expires=', $deviceCookies[0]);
    }

    /** @return array{cookie: string, token: string} */
    private function openLoginSession(): array
    {
        $cookie = null;
        $curl = curl_init($this->baseUrl . self::LOGIN_PATH);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$cookie): int {
                if (preg_match('/^Set-Cookie:\s*(PHPSESSID=[^;]+)/i', $header, $match)) {
                    $cookie = $match[1];
                }
                return strlen($header);
            },
        ]);
        $body = curl_exec($curl);
        if ($body === false || $cookie === null) {
            self::fail('Could not open a login session: ' . curl_error($curl));
        }
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match)) {
            self::fail('No CSRF token on the login page');
        }
        return ['cookie' => $cookie, 'token' => html_entity_decode($match[1])];
    }

    /**
     * @param list<array{cookie: string, token: string}> $sessions
     * @return list<list<string>> the Set-Cookie values of each response
     */
    private function postLoginsInParallel(array $sessions, string $password): array
    {
        $multi = curl_multi_init();
        $handles = [];
        $setCookies = [];
        foreach ($sessions as $index => $session) {
            $setCookies[$index] = [];
            $curl = curl_init($this->baseUrl . self::LOGIN_PATH);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'csrf_token' => $session['token'],
                    'username' => self::TEST_USERNAME,
                    'password' => $password,
                ]),
                CURLOPT_COOKIE => $session['cookie'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$setCookies, $index): int {
                    if (preg_match('/^Set-Cookie:\s*(.+?)\s*$/i', $header, $match)) {
                        $setCookies[$index][] = $match[1];
                    }
                    return strlen($header);
                },
            ]);
            curl_multi_add_handle($multi, $curl);
            $handles[] = $curl;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi);
            }
        } while ($running > 0 && $status === CURLM_OK);
        foreach ($handles as $curl) {
            self::assertContains(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), [200, 302], 'Login POST failed');
            curl_multi_remove_handle($multi, $curl);
        }
        curl_multi_close($multi);
        return $setCookies;
    }

    private function deleteTestRows(): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('DELETE FROM admin_login_log WHERE username = ?')->execute([self::TEST_USERNAME]);
        $pdo->prepare('DELETE FROM admin_users WHERE username = ?')->execute([self::TEST_USERNAME]);
        $pdo->prepare('DELETE FROM admin_login_throttle WHERE bucket = ?')
            ->execute([LoginThrottle::UNKNOWN_DEVICES_BUCKET]);
    }
}

<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';

/**
 * Finding 44: parallel wrong logins must not get more password checks than the lockout allows.
 * Real HTTP against the running stack, because the race only shows with parallel requests.
 * The test user is committed (the web server cannot see a test transaction) and deleted in tearDown.
 */
final class LoginLockoutRaceTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_USERNAME = 'lockout-race-test-user';
    private const WRONG_PASSWORD = 'wrong-password-lockout-race-test';
    private const LOGIN_PATH = '/admin/login';
    private const PARALLEL_REQUESTS = 12;
    private const MAX_ATTEMPTS = 5; // Auth::MAX_ATTEMPTS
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
            ->execute([self::TEST_USERNAME, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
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

        $this->postLoginsInParallel($sessions);

        $stmt = Database::getConnection()->prepare(
            "SELECT COUNT(*) FROM admin_login_log WHERE username = ? AND result = 'wrong_password'"
        );
        $stmt->execute([self::TEST_USERNAME]);
        self::assertLessThanOrEqual(self::MAX_ATTEMPTS, (int) $stmt->fetchColumn());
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

    /** @param list<array{cookie: string, token: string}> $sessions */
    private function postLoginsInParallel(array $sessions): void
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($sessions as $session) {
            $curl = curl_init($this->baseUrl . self::LOGIN_PATH);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'csrf_token' => $session['token'],
                    'username' => self::TEST_USERNAME,
                    'password' => self::WRONG_PASSWORD,
                ]),
                CURLOPT_COOKIE => $session['cookie'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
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
            self::assertSame(200, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'Login POST failed');
            curl_multi_remove_handle($multi, $curl);
        }
        curl_multi_close($multi);
    }

    private function deleteTestRows(): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('DELETE FROM admin_login_log WHERE username = ?')->execute([self::TEST_USERNAME]);
        $pdo->prepare('DELETE FROM admin_users WHERE username = ?')->execute([self::TEST_USERNAME]);
    }
}

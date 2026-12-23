<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/Router.php';
foreach (glob(__DIR__ . '/../../app/Controllers/Admin/*.php') as $controllerFile) {
    require_once $controllerFile;
}

/**
 * Regression guard: every admin route needs a login, every admin POST needs a valid CSRF token.
 * Routes come from Router and actions from the controller source, so new ones are covered unasked.
 *
 * Auth runs over HTTP against the running stack: requireLogin() ends in exit, which an
 * in-process test cannot observe. CSRF runs in-process inside a rolled-back transaction,
 * in separate processes so a handler that skips the check and reaches exit fails the test.
 *
 * Two checks per forged POST: no table changed, and the page shows the CSRF error. The second
 * covers actions that need ids or fields before they write, which the snapshot cannot see
 * because forged POSTs carry only `action`.
 */
#[RunTestsInSeparateProcesses]
final class AdminAccessTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const LOGIN_PATH = '/admin/login';
    /** Login must work without a session; logout is 137 (Later). */
    private const ROUTES_WITHOUT_LOGIN = [self::LOGIN_PATH, '/admin/logout'];
    /** Only these handle POST forms; other methods (CSV exports) are GET downloads. */
    private const POST_HANDLER_METHOD = 'index';
    private const NO_ACTION = '';
    private const ACTION_PATTERN = '/\$action\s*===\s*\'(\w+)\'/';
    private const HANDLES_POST_MARKER = "=== 'POST'";
    private const CSRF_ERROR_TEXT = 'Ogiltig begäran';
    private const HTTP_TIMEOUT_SECONDS = 10;

    /** @return array<string, array{string, string}> */
    public static function protectedRoutes(): array
    {
        $cases = [];
        foreach (array_keys(self::adminRoutes()) as $path) {
            if (in_array($path, self::ROUTES_WITHOUT_LOGIN, true)) {
                continue;
            }
            foreach (['GET', 'POST'] as $method) {
                $cases["$method $path"] = [$method, $path];
            }
        }
        return $cases;
    }

    /** @return array<string, array{class-string, string, bool}> class, action, handles POST */
    public static function postActions(): array
    {
        $cases = [];
        foreach (self::postControllers() as $class) {
            $source = (string) file_get_contents((new ReflectionClass($class))->getFileName());
            preg_match_all(self::ACTION_PATTERN, $source, $matches);
            $handlesPost = str_contains($source, self::HANDLES_POST_MARKER);
            $actions = array_unique([self::NO_ACTION, ...$matches[1]]);
            foreach ($actions as $action) {
                $label = $class . ' ' . ($action === self::NO_ACTION ? '(no action)' : $action);
                $cases[$label] = [$class, $action, $handlesPost];
            }
        }
        return $cases;
    }

    #[DataProvider('protectedRoutes')]
    public function testRouteWithoutSessionRedirectsToLogin(string $method, string $path): void
    {
        $baseUrl = getenv('TEST_BASE_URL');
        if ($baseUrl === false || $baseUrl === '') {
            self::markTestSkipped('Requires TEST_BASE_URL (set by scripts/test.sh)');
        }

        [$status, $location, $body] = $this->request($method, rtrim($baseUrl, '/') . $path);

        self::assertSame(302, $status);
        self::assertSame(self::LOGIN_PATH, $location);
        self::assertSame('', $body, 'Admin content leaked before the redirect');
    }

    #[DataProvider('postActions')]
    public function testPostWithoutCsrfIsRejected(string $class, string $action, bool $handlesPost): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];

        // A GET first: some pages tidy data on every load (expired week hours), which is not under test.
        $this->runController($class, 'GET', []);
        $before = $this->snapshotTables();

        $page = $this->runController($class, 'POST', $action === self::NO_ACTION ? [] : ['action' => $action]);

        self::assertSame($before, $this->snapshotTables());
        if ($handlesPost) {
            self::assertStringContainsString(self::CSRF_ERROR_TEXT, $page);
        }
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        $connection = Database::getConnection();
        if (getenv('DB_NAME') === self::TEST_DATABASE && $connection->inTransaction()) {
            $connection->rollBack();
        }
    }

    /** @return array<string, array{class-string, string}> */
    private static function adminRoutes(): array
    {
        $routes = (new ReflectionClassConstant(Router::class, 'ROUTES'))->getValue();
        return array_filter($routes, static fn(string $path): bool => str_starts_with($path, '/admin'), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<class-string> */
    private static function postControllers(): array
    {
        $classes = [];
        foreach (self::adminRoutes() as $path => [$class, $method]) {
            if ($method === self::POST_HANDLER_METHOD && !in_array($path, self::ROUTES_WITHOUT_LOGIN, true)) {
                $classes[] = $class;
            }
        }
        return array_values(array_unique($classes));
    }

    /** @return array{int, ?string, string} status, Location header, body */
    private function request(string $method, string $url): array
    {
        $location = null;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$location): int {
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, strlen('Location:')));
                }
                return strlen($header);
            },
        ]);
        $body = curl_exec($curl);
        if ($body === false) {
            self::fail("HTTP request to $url failed: " . curl_error($curl));
        }
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $location, $body];
    }

    /** @param array<string, string> $params */
    private function runController(string $class, string $method, array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $params;
        ob_start();
        $class::index();
        return (string) ob_get_clean();
    }

    /** @return array<string, string> table name => hash of all rows, order-independent */
    private function snapshotTables(): array
    {
        $connection = Database::getConnection();
        $snapshot = [];
        foreach ($connection->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $rowHashes = array_map(
                static fn(array $row): string => md5(json_encode($row, JSON_THROW_ON_ERROR)),
                $connection->query("SELECT * FROM `$table`")->fetchAll()
            );
            sort($rowHashes);
            $snapshot[$table] = md5(implode(',', $rowHashes));
        }
        return $snapshot;
    }
}

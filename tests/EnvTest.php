<?php

use PHPUnit\Framework\TestCase;

// Regression for finding 1: on one.com there are no server env vars, only .env.
// Runs in a child process with an empty environment, because the test runner itself
// gets the dev settings as real env vars, which would hide the bug.
final class EnvTest extends TestCase
{
    private const DOTENV_VALUES = [
        'DB_HOST' => 'db.test',
        'DB_NAME' => 'test_db',
        'DB_USER' => 'test_user',
        'DB_PASS' => 'test_pass',
        'APP_URL' => 'https://shop.test',
        'MAIL_FROM' => 'from@shop.test',
        'MAIL_FROM_NAME' => 'Test Shop',
        'CONTACT_EMAIL' => 'contact@shop.test',
        'PRIVACY_EMAIL' => 'privacy@shop.test',
        'MAIL_SMTP_PASS' => 'smtp_pass',
        'MAIL_SECRET_KEY' => 'secret',
    ];

    private string $dotenvDirectory;

    protected function setUp(): void
    {
        $this->dotenvDirectory = sys_get_temp_dir() . '/envtest-' . bin2hex(random_bytes(4));
        mkdir($this->dotenvDirectory);
    }

    protected function tearDown(): void
    {
        @unlink($this->dotenvDirectory . '/.env');
        rmdir($this->dotenvDirectory);
    }

    public function testConfigLoadsFromDotenvWithoutServerEnvVars(): void
    {
        $this->writeDotenv(self::DOTENV_VALUES);

        $config = $this->loadConfigInCleanProcess();

        self::assertSame('db.test', $config['db']['host']);
        self::assertSame('test_db', $config['db']['name']);
        self::assertSame('test_user', $config['db']['user']);
        self::assertSame('test_pass', $config['db']['pass']);
        self::assertSame('from@shop.test', $config['mail']['from_email']);
        self::assertSame('contact@shop.test', $config['mail']['contact_email']);
        self::assertSame('privacy@shop.test', $config['mail']['privacy_email']);
        self::assertSame('secret', $config['mail']['secret_key']);
        self::assertSame('smtp_pass', $config['mail']['smtp_pass']);
        self::assertSame('mailout.one.com', $config['mail']['smtp_host']);
        self::assertSame(587, $config['mail']['smtp_port']);
    }

    public function testFailsLoudlyWhenARequiredKeyIsMissing(): void
    {
        $values = self::DOTENV_VALUES;
        unset($values['DB_HOST']);
        $this->writeDotenv($values);

        $this->expectExceptionMessageMatches('/DB_HOST is missing/');
        $this->loadConfigInCleanProcess();
    }

    private function writeDotenv(array $values): void
    {
        $lines = array_map(fn ($key, $value) => "$key=\"$value\"", array_keys($values), $values);
        file_put_contents($this->dotenvDirectory . '/.env', implode("\n", $lines) . "\n");
    }

    private function loadConfigInCleanProcess(): array
    {
        $projectRoot = dirname(__DIR__);
        $script = sprintf(
            'require %s; require %s; Env::load(%s); echo json_encode(require %s);',
            var_export($projectRoot . '/vendor/autoload.php', true),
            var_export($projectRoot . '/app/Core/Env.php', true),
            var_export($this->dotenvDirectory, true),
            var_export($projectRoot . '/config/config.php', true),
        );

        $emptyEnvironment = ['ENVTEST_CLEAN' => '1'];
        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $emptyEnvironment,
        );
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException("Config load failed: $output $errors");
        }
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}

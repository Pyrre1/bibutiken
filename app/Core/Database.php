<?php

class Database
{
    private static ?PDO $instance = null;
    private static int $savepointDepth = 0;

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            $config = require __DIR__ . '/../../config/config.php';
            $db = $config['db'];

            $dsn = "mysql:host={$db['host']};dbname={$db['name']};charset=utf8mb4";

            self::$instance = new PDO($dsn, $db['user'], $db['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }

        return self::$instance;
    }

    /**
     * Runs $work atomically and returns its result. Inside an already active transaction
     * it uses a SAVEPOINT, so a failure undoes only this work and the outer transaction
     * (e.g. a test's rollback wrapper) stays open.
     *
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    public static function transaction(callable $work): mixed
    {
        $pdo = self::getConnection();
        if ($pdo->inTransaction()) {
            return self::runInSavepoint($pdo, $work);
        }

        $pdo->beginTransaction();
        try {
            $result = $work($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function runInSavepoint(PDO $pdo, callable $work): mixed
    {
        // Unique per nesting level: MariaDB replaces a savepoint that reuses a name.
        $savepoint = 'sp_' . ++self::$savepointDepth;
        $pdo->exec("SAVEPOINT {$savepoint}");
        try {
            $result = $work($pdo);
            $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
            return $result;
        } catch (Throwable $e) {
            $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
            throw $e;
        } finally {
            self::$savepointDepth--;
        }
    }
}
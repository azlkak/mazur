<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * MySQL access for the database suite. Only a loopback database whose name ends in _test is
 * accepted, so a production DSN can never be used by mistake. Without MAZUR_TEST_DSN the
 * database tests are skipped locally; CI runs them with --fail-on-skipped.
 */
final class TestDatabase
{
    public static function config(TestCase $test): array
    {
        $dsn = (string)getenv('MAZUR_TEST_DSN');
        if ($dsn === '') $test->markTestSkipped('MAZUR_TEST_DSN is not set (MySQL test database)');
        if (!preg_match('/\Amysql:host=127\.0\.0\.1;port=\d+;dbname=[a-z0-9_]+_test;charset=utf8mb4\z/', $dsn)) {
            throw new RuntimeException('MAZUR_TEST_DSN must point to a loopback database whose name ends in _test');
        }
        return ['dsn' => $dsn, 'user' => (string)getenv('MAZUR_TEST_DB_USER'), 'password' => (string)getenv('MAZUR_TEST_DB_PASSWORD')];
    }

    /** Recreates only the two importer tables, from the production schema. */
    public static function reset(array $config): PDO
    {
        $db = new PDO($config['dsn'], $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec("SET time_zone = '+00:00'");
        $db->exec('DROP TABLE IF EXISTS mls_offers, mls_batches');
        $schema = (string)file_get_contents(MAZUR_PRIVATE . '/schema.sql');
        foreach (['mls_batches', 'mls_offers'] as $table) {
            if (!preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \(.*?\) ENGINE=InnoDB;/s', $schema, $match)) {
                throw new RuntimeException('schema.sql no longer defines ' . $table);
            }
            $db->exec($match[0]);
        }
        return $db;
    }
}

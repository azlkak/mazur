<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Gives every test an empty importer ROOT with MLS and EstiCRM feed folders.
 * The importer echoes its log lines; they are captured so test output stays clean,
 * and exposed through importerLog() for assertions.
 */
abstract class MazurTestCase extends TestCase
{
    private string $captured = '';

    protected function setUp(): void
    {
        Fixtures::clear(ROOT);
        mkdir(ROOT . '/images', 0700);
        Fixtures::feed(ROOT);
        Fixtures::feed(ROOT . '/esticrm');
        $this->captured = '';
        ob_start(function (string $buffer): string { $this->captured .= $buffer; return ''; });
    }

    protected function tearDown(): void
    {
        ob_end_clean();
    }

    protected function importerLog(): string
    {
        return is_file(ROOT . '/logs/import.log') ? (string)file_get_contents(ROOT . '/logs/import.log') : '';
    }

    protected function feedRoot(string $source): string
    {
        return $source === 'mls' ? ROOT : ROOT . '/esticrm';
    }

    /** Asserts that $callback throws a RuntimeException whose message contains $message. */
    protected function assertRejected(string $message, callable $callback): void
    {
        try {
            $callback();
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
            return;
        }
        $this->fail('Expected the importer to reject the package with: ' . $message);
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The package queue in bin/import.php (processImportQueue, failure reports, run status),
 * with the database import and email replaced by recording callbacks.
 */
final class ImportQueueTest extends MazurTestCase
{
    private array $imported = [];
    private array $notified = [];

    public static function sources(): array
    {
        return ['MLS' => ['mls'], 'EstiCRM' => ['esticrm']];
    }

    private function config(): array
    {
        return ['min_age_seconds' => 600, 'import_retry_attempts' => 2];
    }

    private function runQueue(string $source, ?callable $import = null): array
    {
        $import ??= function (string $path): void { $this->imported[] = basename($path); unlink($path); };
        return processImportQueue($this->feedRoot($source), $this->config(), $source,
            function (string $path) use ($import): void { $import($path); },
            function (array $report): void { $this->notified[] = $report; });
    }

    private function package(string $source, string $stamp, string $dir = 'incoming', string $content = 'zip', int $age = 3600): string
    {
        $path = $this->feedRoot($source) . '/' . $dir . '/EstiCRM_42_' . $stamp . '.zip';
        file_put_contents($path, $content . $stamp);
        touch($path, time() - $age);
        return $path;
    }

    private function logsDir(): string
    {
        return ROOT . '/logs'; // EstiCRM shares the main logs folder.
    }

    #[DataProvider('sources')]
    public function testEmptyQueueImportsNothingAndSendsNothing(string $source): void
    {
        $summary = $this->runQueue($source);
        $this->assertSame(['imported' => 0, 'failed' => 0, 'last_error' => ''], $summary);
        $this->assertSame([], $this->imported);
        $this->assertSame([], $this->notified);
        $this->assertSame([], glob($this->logsDir() . '/batch-failure-*'));
    }

    #[DataProvider('sources')]
    public function testImportsInTimestampOrderAcrossFoldersAndLeavesFreshUploadsForLater(string $source): void
    {
        $this->package($source, '20261101130000');
        $this->package($source, '20261101110000', 'processing');
        $this->package($source, '20261101120000', 'errors');
        $fresh = $this->package($source, '20261101140000', 'incoming', 'zip', 30);

        $summary = $this->runQueue($source);

        $this->assertSame(['EstiCRM_42_20261101110000.zip', 'EstiCRM_42_20261101120000.zip', 'EstiCRM_42_20261101130000.zip'], $this->imported);
        $this->assertSame(3, $summary['imported']);
        $this->assertFileExists($fresh, 'A package still being uploaded (younger than min_age_seconds) waits');
    }

    #[DataProvider('sources')]
    public function testPackagesAreClaimedIntoProcessingBeforeImport(string $source): void
    {
        $this->package($source, '20261101120000');
        $seen = null;
        $this->runQueue($source, function (string $path) use (&$seen): void { $seen = $path; unlink($path); });
        $this->assertSame($this->feedRoot($source) . '/processing/EstiCRM_42_20261101120000.zip', $seen);
    }

    #[DataProvider('sources')]
    public function testFailingPackageIsRetriedOnceThenQuarantinedWithoutBlockingLaterPackages(string $source): void
    {
        $this->package($source, '20261101120000', 'incoming', 'broken');
        $this->package($source, '20261101130000');
        $attempts = 0;
        $summary = $this->runQueue($source, function (string $path) use (&$attempts): void {
            if (str_contains((string)file_get_contents($path), 'broken')) { $attempts++; throw new RuntimeException('Invalid XML'); }
            $this->imported[] = basename($path);
            unlink($path);
        });

        $this->assertSame(2, $attempts, 'Initial attempt plus one immediate retry');
        $this->assertSame(['imported' => 1, 'failed' => 1, 'last_error' => 'Invalid XML'], $summary);
        $this->assertSame(['EstiCRM_42_20261101130000.zip'], $this->imported);
        $this->assertFileExists($this->feedRoot($source) . '/errors/EstiCRM_42_20261101120000.zip');

        $this->assertCount(1, $this->notified, 'One failure email per incident');
        $report = $this->notified[0];
        $this->assertSame($source, $report['source']);
        $this->assertSame('failed', $report['result']);
        $this->assertSame(2, $report['attempts']);
        $this->assertSame('Invalid XML', $report['first_error']);

        $reports = glob($this->logsDir() . '/batch-failure-' . $source . '-*.json');
        $this->assertCount(1, $reports);
        $saved = json_decode((string)file_get_contents($reports[0]), true);
        $this->assertSame('failed:Invalid XML', $saved['notified']);
        $this->assertStringContainsString('attempt 2 failed: Invalid XML', $this->importerLog());
    }

    #[DataProvider('sources')]
    public function testRepeatedFailureIsNotEmailedAgainButRecoveryIs(string $source): void
    {
        $this->package($source, '20261101120000', 'incoming', 'broken');
        $fail = function (): void { throw new RuntimeException('Invalid XML'); };
        $this->runQueue($source, $fail);
        $this->runQueue($source, $fail);
        $this->assertCount(1, $this->notified, 'Same error on the next cron run does not email again');

        $this->runQueue($source);
        $this->assertCount(2, $this->notified);
        $this->assertSame('recovered', $this->notified[1]['result']);
        $this->assertSame(['EstiCRM_42_20261101120000.zip'], $this->imported);
        $this->assertSame([], glob($this->feedRoot($source) . '/errors/*.zip'));
    }

    public function testUndeliveredFailureEmailIsRetriedOnTheNextRun(): void
    {
        $this->package('mls', '20261101120000', 'incoming', 'broken');
        $calls = 0;
        $summary = processImportQueue(ROOT, $this->config(), 'mls',
            function (): void { throw new RuntimeException('Invalid XML'); },
            function () use (&$calls): void { $calls++; throw new RuntimeException('mail() failed'); });
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(1, $calls, 'A failing mailer is tried once per run, not in a loop');
        $this->assertStringContainsString('failure notification was not sent; will retry on next run', $this->importerLog());

        $this->runQueue('mls', function (): void { throw new RuntimeException('Invalid XML'); });
        $this->assertCount(1, $this->notified, 'The pending alert is delivered on the next run');
    }

    public function testStalePackageNeedsManualReconciliationAndIsNotRetried(): void
    {
        $this->package('mls', '20261101100000');
        $attempts = 0;
        $stale = function (string $path) use (&$attempts): void { $attempts++; assertPackageOrder($path, '20261101120000'); };
        $first = $this->runQueue('mls', $stale);
        $second = $this->runQueue('mls', $stale);

        $this->assertSame(1, $attempts, 'An older package is never replayed over newer data');
        $this->assertSame(1, $first['failed']);
        $this->assertSame(1, $second['failed'], 'It keeps the feed in error until someone reconciles it');
        $this->assertTrue($this->notified[0]['manual_reconciliation']);
        $this->assertFileExists(ROOT . '/errors/EstiCRM_42_20261101100000.zip');
    }

    public function testBadlyNamedAndSymlinkedPackagesAreQuarantined(): void
    {
        file_put_contents(ROOT . '/incoming/no-timestamp.zip', 'x');
        touch(ROOT . '/incoming/no-timestamp.zip', time() - 3600);
        $target = ROOT . '/outside.zip';
        file_put_contents($target, 'secret');
        symlink($target, ROOT . '/incoming/EstiCRM_42_20261101120000.zip');

        $summary = $this->runQueue('mls');

        $this->assertSame(0, $summary['imported']);
        $this->assertSame(2, $summary['failed']);
        $this->assertSame([], $this->imported);
        $this->assertFileExists(ROOT . '/errors/no-timestamp.zip');
        $this->assertTrue(is_link(ROOT . '/errors/EstiCRM_42_20261101120000.zip'));
        $this->assertSame('secret', file_get_contents($target), 'The symlink target is never touched');
    }

    public function testFeedsAreIsolated(): void
    {
        $this->package('esticrm', '20261101120000');
        $this->assertSame(0, $this->runQueue('mls')['imported'], 'The MLS run never picks up EstiCRM packages');
        $this->assertSame(1, $this->runQueue('esticrm')['imported']);
    }

    public function testRecordRunTracksSuccessAndErrorsForTheMonitor(): void
    {
        recordRun('mls', 'running');
        $running = json_decode((string)file_get_contents(ROOT . '/logs/status-mls.json'), true);
        $this->assertSame('running', $running['result']);
        $this->assertSame(0, $running['last_success_at']);

        recordRun('mls', 'error', str_repeat('e', 300));
        $error = json_decode((string)file_get_contents(ROOT . '/logs/status-mls.json'), true);
        $this->assertSame('error', $error['result']);
        $this->assertSame(200, strlen($error['last_error']));
        $this->assertGreaterThan(0, $error['last_error_at']);

        recordRun('mls', 'success');
        $ok = json_decode((string)file_get_contents(ROOT . '/logs/status-mls.json'), true);
        $this->assertSame('success', $ok['result']);
        $this->assertSame('', $ok['last_error']);
        $this->assertSame($error['last_error_at'], $ok['last_error_at'], 'The last error time is kept for the panel');
        $this->assertGreaterThan(0, $ok['last_success_at']);

        recordRun('vixcrm', 'success');
        $this->assertFileDoesNotExist(ROOT . '/logs/status-vixcrm.json', 'Only the two FTP feeds are recorded here');
    }

    public function testImportLockSkipsCleanlyWhenAnotherImportRuns(): void
    {
        $handle = null;
        $lock = acquireImportLock(ROOT . '/import.lock', function ($h, int &$wouldBlock) use (&$handle): bool {
            $handle = $h; $wouldBlock = 1; return false;
        });
        $this->assertNull($lock);
        $this->assertFalse(is_resource($handle), 'The lock handle is closed');

        $this->assertRejected('Cannot acquire import lock', fn() => acquireImportLock(ROOT . '/import.lock',
            fn($h, int &$wouldBlock): bool => false));

        $real = acquireImportLock(ROOT . '/import.lock');
        $this->assertIsResource($real);
        fclose($real);
    }
}

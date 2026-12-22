<?php
declare(strict_types=1);

/**
 * Runs the real cron entry points (bin/import.php and bin/check-integrations.php) as separate
 * processes in a disposable copy of the server's mls/ folder, with a MySQL test database and a
 * fake sendmail that stores every email. Nothing is delivered and no production path is used.
 */
final class CronRunTest extends MazurTestCase
{
    private const ALERTS = ['kate@example.invalid', 'biuro@example.invalid'];
    private const IMPORT_ALERTS = ['import@example.invalid'];

    private string $server;
    private string $outbox;
    private PDO $db;
    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentials = TestDatabase::config($this);
        $this->db = TestDatabase::reset($this->credentials);
        $this->server = Fixtures::tempDir('mazur-cron');
        $this->outbox = Fixtures::tempDir('mazur-outbox');
        mkdir($this->server . '/bin', 0700);
        foreach (['bin/import.php', 'bin/check-integrations.php', 'integration-health.php', 'integration-alerts.php'] as $file) {
            copy(MAZUR_PRIVATE . '/' . $file, $this->server . '/' . $file);
        }
        mkdir($this->server . '/images', 0700);
        Fixtures::feed($this->server);
        Fixtures::feed($this->server . '/esticrm');
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        Fixtures::remove($this->server);
        Fixtures::remove($this->outbox);
        parent::tearDown();
    }

    private function writeConfig(array $overrides = []): void
    {
        $config = Fixtures::importerConfig(array_replace($this->credentials, [
            'enabled' => true,
            'notification_emails' => self::IMPORT_ALERTS,
            'integration_notification_emails' => self::ALERTS,
        ], $overrides));
        file_put_contents($this->server . '/config.php', '<?php return ' . var_export($config, true) . ';');
    }

    /** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
    private function cli(string $script, string ...$arguments): array
    {
        $sendmail = PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__) . '/Support/fake-sendmail.php') . ' ' . escapeshellarg($this->outbox);
        $process = proc_open([PHP_BINARY, '-d', 'sendmail_path=' . $sendmail, '-d', 'display_errors=stderr', $this->server . '/bin/' . $script, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start ' . $script);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $out, $err];
    }

    /** @return list<array{to:string,subject:string,body:string}> */
    private function mail(): array
    {
        $messages = [];
        $files = glob($this->outbox . '/*.eml');
        sort($files);
        foreach ($files as $file) {
            [$head, $body] = explode("\n\n", str_replace("\r\n", "\n", (string)file_get_contents($file)), 2) + [1 => ''];
            preg_match('/^To: (.+)$/m', $head, $to);
            preg_match('/^Subject: (.+)$/m', $head, $subject);
            $messages[] = ['to' => trim($to[1] ?? ''), 'subject' => mb_decode_mimeheader(trim($subject[1] ?? '')), 'body' => $body];
        }
        return $messages;
    }

    private function clearMail(): void
    {
        Fixtures::clear($this->outbox);
    }

    private function runStatus(string $source): array
    {
        return json_decode((string)file_get_contents($this->server . '/logs/status-' . $source . '.json'), true);
    }

    private function addBatch(string $source, int $secondsAgo): void
    {
        $insert = $this->db->prepare("INSERT INTO mls_batches (source, sha256, file_name, export_type, offer_count, imported_at)
            VALUES (?, ?, ?, 'incremental', 1, UTC_TIMESTAMP() - INTERVAL ? SECOND)");
        $insert->execute([$source, hash('sha256', $source . $secondsAgo), 'EstiCRM_42_20261101120000.zip', $secondsAgo]);
    }

    private function monitorSummary(string $stdout): array
    {
        $this->assertMatchesRegularExpression('/^Integration status monitor: \{.*\}$/m', $stdout);
        preg_match('/^Integration status monitor: (\{.*\})$/m', $stdout, $match);
        return json_decode($match[1], true, 8, JSON_THROW_ON_ERROR);
    }

    public function testNoPackagesArrivingIsReportedByTheMonitorEvenThoughTheImporterSucceeds(): void
    {
        // Same situation as December 2026: mls/incoming stays empty.
        [$code, , $err] = $this->cli('import.php');
        $this->assertSame(0, $code, $err);
        $this->assertSame('success', $this->runStatus('mls')['result'], 'An empty queue is a successful run');
        $this->assertSame([], $this->mail(), 'The importer itself never emails about an empty queue');

        [$code, $out, $err] = $this->cli('check-integrations.php');
        $this->assertSame(0, $code, $err);
        $this->assertSame(['sent' => 2, 'failed' => 0, 'busy' => false], $this->monitorSummary($out));
        $mail = $this->mail();
        $this->assertSame(self::ALERTS, array_column($mail, 'to'));
        $this->assertSame('MazurEstate - status integracji - MLS', $mail[0]['subject']);
        $this->assertStringContainsString('Ostatni import: brak danych', $mail[0]['body']);

        [, $out] = $this->cli('check-integrations.php');
        $this->assertSame(0, $this->monitorSummary($out)['sent'], 'The 5-minute cron does not repeat the alert');

        // Packages resume: the incident is cleared, so a later outage alerts again.
        $this->addBatch('mls', 600);
        [, $out] = $this->cli('check-integrations.php');
        $this->assertSame(0, $this->monitorSummary($out)['sent']);
        $state = json_decode((string)file_get_contents($this->server . '/runtime/integration-alerts.json'), true);
        $this->assertSame([], $state['feeds']);
    }

    public function testValidPackagesFromBothFeedsAreImportedAndTheMonitorStaysQuiet(): void
    {
        $this->writeConfig(['esticrm_import_enabled' => true]);
        Fixtures::package($this->server . '/incoming', 'EstiCRM_42_20261220100000.zip',
            Fixtures::offers('incremental', Fixtures::activeOffer('11', [], ['p.png'])), ['p.png' => Fixtures::png()]);
        Fixtures::package($this->server . '/esticrm/incoming', 'EstiCRM_7_20261220101500.zip',
            Fixtures::offers('incremental', Fixtures::activeOffer('21', ['locationProvinceName' => 'ŁÓDZKIE'])));

        [$mlsCode, $mlsOut, $mlsErr] = $this->cli('import.php');
        [$estiCode, , $estiErr] = $this->cli('import.php', '--source=esticrm');
        $this->assertSame(0, $mlsCode, $mlsErr);
        $this->assertSame(0, $estiCode, $estiErr);
        $this->assertStringContainsString('Location search checked: 1 publishable offers, 0 without city', $mlsOut);

        $offers = $this->db->query('SELECT source, source_id, publishable FROM mls_offers ORDER BY source')->fetchAll();
        $this->assertSame([
            ['source' => 'esticrm', 'source_id' => '21', 'publishable' => 1],
            ['source' => 'mls', 'source_id' => '11', 'publishable' => 1],
        ], array_map(fn($row) => ['source' => $row['source'], 'source_id' => $row['source_id'], 'publishable' => (int)$row['publishable']], $offers));
        $this->assertCount(1, glob($this->server . '/archive/*.zip'));
        $this->assertCount(1, glob($this->server . '/esticrm/archive/*.zip'));
        $this->assertSame('success', $this->runStatus('mls')['result']);
        $this->assertSame('success', $this->runStatus('esticrm')['result']);

        [$code, $out, $err] = $this->cli('check-integrations.php');
        $this->assertSame(0, $code, $err);
        $this->assertSame(0, $this->monitorSummary($out)['sent']);
        $this->assertSame([], $this->mail());
    }

    public function testBrokenPackageIsQuarantinedAndBothAlertsAreSentOnce(): void
    {
        $path = $this->server . '/incoming/EstiCRM_42_20261220100000.zip';
        file_put_contents($path, 'this is not a zip');
        touch($path, time() - 3600);

        [$code, $out] = $this->cli('import.php');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('attempt 2 failed: Invalid or incomplete ZIP', $out);
        $this->assertFileExists($this->server . '/errors/EstiCRM_42_20261220100000.zip');
        $this->assertSame('error', $this->runStatus('mls')['result']);
        $importMail = $this->mail();
        $this->assertCount(1, $importMail);
        $this->assertSame('import@example.invalid', $importMail[0]['to']);
        $this->assertSame('MazurEstate - błąd importu - MLS', $importMail[0]['subject']);
        $this->assertStringContainsString('Paczka: EstiCRM_42_20261220100000.zip', $importMail[0]['body']);

        $this->clearMail();
        [$code] = $this->cli('import.php');
        $this->assertSame(1, $code, 'The feed stays in error while the package is unresolved');
        $this->assertSame([], $this->mail(), 'The same failure is not emailed every hour');

        $this->addBatch('mls', 600);
        [$code, $out] = $this->cli('check-integrations.php');
        $this->assertSame(0, $code);
        $this->assertSame(2, $this->monitorSummary($out)['sent']);
        $this->assertStringContainsString('Status: Wymaga uwagi', $this->mail()[0]['body']);
        $this->assertStringContainsString('z błędem: 0 / 0 / 1', $this->mail()[0]['body']);
    }

    public function testDisabledImporterFailsWithoutTouchingTheQueue(): void
    {
        $this->writeConfig(['enabled' => false]);
        $package = Fixtures::package($this->server . '/incoming', 'EstiCRM_42_20261220100000.zip', Fixtures::offers('full', Fixtures::activeOffer('1')));
        [$code, , $err] = $this->cli('import.php');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('MLS importer disabled', $err);
        $this->assertFileExists($package);

        [$code, , $err] = $this->cli('import.php', '--source=esticrm');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('EstiCRM importer disabled', $err);
    }

    public function testDryRunCheckReportsAPackageWithoutWritingAnything(): void
    {
        $package = Fixtures::package($this->server, 'EstiCRM_42_20261220100000.zip', Fixtures::offers('full',
            Fixtures::activeOffer('1'), Fixtures::activeOffer('2', ['locationProvinceName' => 'POMORSKIE'])));
        [$code, $out, $err] = $this->cli('import.php', '--check', $package);
        $this->assertSame(0, $code, $err);
        $report = json_decode($out, true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['full', 2, 1], [$report['export'], $report['offers'], $report['offers_in_region']]);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM mls_offers')->fetchColumn());

        [$code] = $this->cli('import.php', '--unknown');
        $this->assertSame(1, $code);
    }

    public function testMonitorThatCannotReachTheDatabaseAlertsWithoutLeakingCredentials(): void
    {
        $this->writeConfig(['password' => 'wrong-password-do-not-leak']);
        [$code, $out, $err] = $this->cli('check-integrations.php');
        $this->assertSame(1, $code);
        $this->assertSame(2, $this->monitorSummary($out)['sent']);
        $this->assertStringContainsString('could not read integration status', $err);
        $mail = $this->mail();
        $this->assertSame('MazurEstate - status integracji - monitor integracji', $mail[0]['subject']);
        foreach ([$out, $err, $mail[0]['body']] as $text) {
            $this->assertStringNotContainsString('wrong-password-do-not-leak', $text);
            $this->assertStringNotContainsString('mysql:', $text);
        }
    }

    public function testMonitorWithoutRecipientsAndWrongArgumentsExitsWithAnError(): void
    {
        $this->writeConfig(['integration_notification_emails' => []]);
        [$code, , $err] = $this->cli('check-integrations.php');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('notifications are not configured', $err);

        [$code, , $err] = $this->cli('check-integrations.php', '--force');
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Usage:', $err);
        $this->assertSame([], $this->mail());
    }

    public function testTestMailModeSendsOnlyTheTestMessage(): void
    {
        [$code, $out] = $this->cli('check-integrations.php', '--test-mail');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('"sent":2', $out);
        $this->assertSame(['MazurEstate - TEST powiadomień integracji', 'MazurEstate - TEST powiadomień integracji'], array_column($this->mail(), 'subject'));
        $this->assertDirectoryDoesNotExist($this->server . '/runtime', 'A test email never creates incident state');
    }
}

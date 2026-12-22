<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The integration monitor (integration-health.php, integration-alerts.php) used by
 * bin/check-integrations.php and the admin panel. Email delivery is a recording callback.
 */
final class IntegrationMonitorTest extends MazurTestCase
{
    private const NOW = 1_800_000_000;
    private const RECIPIENTS = ['biuro@example.invalid', 'kate@example.invalid'];

    private array $mail = [];
    private string $statePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mail = [];
        $this->statePath = ROOT . '/runtime/integration-alerts.json';
    }

    private function state(string $source, array $health, array $counts = [], array $oldest = [], ?array $batches = null): array
    {
        $batches ??= [['imported_at' => self::NOW - 600]];
        return mazurIntegrationState($source, true, $health, $counts + ['incoming' => 0, 'processing' => 0, 'errors' => 0], $oldest, $batches, self::NOW);
    }

    private function healthy(int $ago = 300): array
    {
        return ['result' => 'success', 'last_run_at' => self::NOW - $ago];
    }

    private function notify(array $feeds, int $at = self::NOW, ?callable $send = null, ?callable $acquire = null): array
    {
        $send ??= function (string $to, string $subject, string $body): bool { $this->mail[] = [$to, $subject, $body]; return true; };
        return mazurNotifyIntegrationStatus(['feeds' => $feeds], $this->statePath, self::RECIPIENTS, $send, $at, $acquire);
    }

    private static function feed(string $state, string $reason = '', array $extra = []): array
    {
        return $extra + ['enabled' => true, 'state' => $state, 'state_reason' => $reason, 'incoming' => 0, 'processing' => 0,
            'errors' => 0, 'last_run_at' => self::NOW - 300, 'batches' => [['imported_at' => self::NOW - 7200]]];
    }

    // --- Feed state -------------------------------------------------------------------

    public function testHealthyFeedsAreOk(): void
    {
        $this->assertSame(['ok', ''], $this->state('mls', $this->healthy()));
        $this->assertSame(['ok', ''], $this->state('esticrm', $this->healthy(), [], [], []), 'EstiCRM does not need regular packages');
        $this->assertSame(['disabled', ''], mazurIntegrationState('mls', false, ['result' => 'error'], ['errors' => 3], [], [], self::NOW));
    }

    public function testErrorsWinOverEverythingElse(): void
    {
        $this->assertSame(['error', ''], $this->state('mls', ['result' => 'error', 'last_run_at' => self::NOW - 60]));
        $this->assertSame(['error', ''], $this->state('esticrm', $this->healthy(), ['errors' => 1]), 'A quarantined package needs attention');
    }

    public function testMissingOrInvalidTelemetryIsUnknown(): void
    {
        $this->assertSame(['unknown', ''], $this->state('mls', []));
        $this->assertSame(['unknown', ''], $this->state('mls', ['result' => 'weird', 'last_run_at' => self::NOW]));
    }

    public static function staleCases(): array
    {
        $now = self::NOW;
        return [
            'cron stopped (2 h 15 min)' => [['result' => 'success', 'last_run_at' => $now - 8101], [], ['stale', 'run']],
            'cron at threshold' => [['result' => 'success', 'last_run_at' => $now - 8100], [], ['ok', '']],
            'import stuck over 90 min' => [['result' => 'running', 'last_run_at' => $now - 5401], [], ['stale', 'run']],
            'import running 90 min' => [['result' => 'running', 'last_run_at' => $now - 5400], [], ['running', '']],
            'package waiting in incoming' => [['result' => 'success', 'last_run_at' => $now - 60], ['incoming' => $now - 8101], ['stale', 'incoming']],
            'package stuck in processing' => [['result' => 'success', 'last_run_at' => $now - 60], ['processing' => $now - 5401], ['stale', 'processing']],
        ];
    }

    #[DataProvider('staleCases')]
    public function testStaleImporterAndStuckPackagesAreDetected(array $health, array $oldest, array $expected): void
    {
        foreach (['mls', 'esticrm'] as $source) $this->assertSame($expected, $this->state($source, $health, [], $oldest));
    }

    public function testMlsWithoutNewPackagesIsNotOkEvenThoughTheImporterSucceeds(): void
    {
        // The December incident: the importer kept reporting success while no ZIP arrived.
        $this->assertSame(['ok', ''], $this->state('mls', $this->healthy(), [], [], [['imported_at' => self::NOW - 10800]]));
        $this->assertSame(['quiet', ''], $this->state('mls', $this->healthy(), [], [], [['imported_at' => self::NOW - 10801]]));
        // PR #39 adds a separate 48 h "stalled" state; either way the feed must not look healthy.
        $this->assertContains($this->state('mls', $this->healthy(), [], [], [['imported_at' => self::NOW - 49 * 3600]])[0], ['quiet', 'stalled']);
        $this->assertContains($this->state('mls', $this->healthy(), [], [], [])[0], ['quiet', 'stalled'], 'No package ever imported');
    }

    // --- Recipients and CLI ------------------------------------------------------------

    public function testRecipientsComeFromThePrivateOverrideFileAndAreValidated(): void
    {
        $config = ['integration_notification_emails' => ['Biuro@Example.invalid', 'biuro@example.invalid']];
        $this->assertSame(['biuro@example.invalid'], mazurIntegrationRecipients($config), 'Lower-cased and deduplicated');
        $this->assertSame([], mazurIntegrationRecipients([]));

        $file = ROOT . '/integration-notifications.php';
        file_put_contents($file, "<?php return ['emails' => ['kate@example.invalid']];");
        $this->assertSame(['kate@example.invalid'], mazurIntegrationRecipients($config, $file), 'The override file wins');
        $this->assertSame(['biuro@example.invalid'], mazurIntegrationRecipients($config, ROOT . '/missing.php'));

        foreach ([['not-an-email'], ["a@example.invalid\r\nBcc: x@example.invalid"], [42], 'a@example.invalid'] as $bad) {
            $this->assertRejected('Invalid integration notification recipients',
                fn() => mazurIntegrationRecipients(['integration_notification_emails' => $bad]));
        }
        file_put_contents($file, "<?php return ['to' => []];");
        $this->assertRejected('Invalid integration notification recipients', fn() => mazurIntegrationRecipients([], $file));
    }

    public function testCliAcceptsOnlyKnownModes(): void
    {
        $this->assertSame('monitor', mazurIntegrationCliMode([]));
        $this->assertSame('test', mazurIntegrationCliMode(['--test-mail']));
        $this->expectException(InvalidArgumentException::class);
        mazurIntegrationCliMode(['--test-mail', '--force']);
    }

    public function testTestMailTouchesNoIncidentState(): void
    {
        $summary = mazurSendIntegrationTest(self::RECIPIENTS, function (string $to, string $subject, string $body): bool {
            $this->mail[] = [$to, $subject, $body];
            return $to !== self::RECIPIENTS[1];
        });
        $this->assertSame(['sent' => 1, 'failed' => 1], $summary);
        $this->assertStringContainsString('TEST', $this->mail[0][1]);
        $this->assertFileDoesNotExist($this->statePath);
    }

    // --- Messages ----------------------------------------------------------------------

    public function testAlertMessageIsPolishAndNeverContainsRawErrors(): void
    {
        [$subject, $body] = mazurIntegrationAlertMessage('esticrm', self::feed('error', '', [
            'last_error' => 'SQLSTATE[HY000] mysql:host=srv.hstgr.io password=hunter2', 'incoming' => 1, 'errors' => 2,
            'last_run_at' => 1_766_250_000, 'batches' => [['imported_at' => 1_766_246_400]],
        ]));
        $this->assertSame('MazurEstate - status integracji - EstiCRM', $subject);
        $this->assertStringContainsString('Status: Wymaga uwagi', $body);
        $this->assertStringContainsString('Paczki oczekujące / w trakcie / z błędem: 1 / 0 / 2', $body);
        $this->assertStringContainsString('Ostatnie uruchomienie: 20.12.2025 18:00:00 CET', $body, 'Times are shown in Warsaw time');
        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringNotContainsString('mysql:', $body);

        [, $quiet] = mazurIntegrationAlertMessage('mls', self::feed('quiet', '', ['batches' => []]));
        $this->assertStringContainsString('Ostatni import: brak danych', $quiet);
        [$monitorSubject, $monitor] = mazurIntegrationAlertMessage('monitor', ['state' => 'error']);
        $this->assertStringEndsWith('monitor integracji', $monitorSubject);
        $this->assertStringNotContainsString('Paczki', $monitor);
    }

    public function testStaleMessagesExplainTheReason(): void
    {
        $this->assertStringContainsString('oczekuje ponad 2 godziny', mazurIntegrationAlertMessage('mls', self::feed('stale', 'incoming'))[1]);
        $this->assertStringContainsString('ponad 90 minut', mazurIntegrationAlertMessage('mls', self::feed('stale', 'processing'))[1]);
        $this->assertStringContainsString('Brak potwierdzenia uruchomienia', mazurIntegrationAlertMessage('mls', self::feed('stale', 'run'))[1]);
    }

    // --- Notifications -----------------------------------------------------------------

    public function testErrorEmailsEachRecipientOnceAndStoresOnlyHashedAddresses(): void
    {
        $this->assertSame(['sent' => 2, 'failed' => 0, 'busy' => false], $this->notify(['esticrm' => self::feed('error')]));
        $this->assertSame(self::RECIPIENTS, array_column($this->mail, 0));
        $this->assertSame(['sent' => 0, 'failed' => 0, 'busy' => false], $this->notify(['esticrm' => self::feed('error')], self::NOW + 300));
        $this->assertCount(2, $this->mail, 'The next 5-minute check does not repeat the email');

        $stored = (string)file_get_contents($this->statePath);
        $this->assertStringNotContainsString('@', $stored, 'Addresses are not written to the server state');
        $this->assertSame(0600, fileperms($this->statePath) & 0777);
    }

    public function testNoPackagesEverImportedEmailsAboutMls(): void
    {
        [$state, $reason] = $this->state('mls', $this->healthy(), [], [], []);
        $summary = $this->notify(['mls' => self::feed($state, $reason, ['batches' => []]), 'esticrm' => self::feed('ok')]);

        $this->assertSame(2, $summary['sent']);
        $this->assertSame(['MazurEstate - status integracji - MLS', 'MazurEstate - status integracji - MLS'], array_column($this->mail, 1));
        $this->assertStringContainsString('Ostatni import: brak danych', $this->mail[0][2]);
        $this->notify(['mls' => self::feed($state, $reason, ['batches' => []])], self::NOW + 600);
        $this->assertCount(2, $this->mail, 'Deduplicated while the outage continues');
    }

    public function testAChangedStateOrReasonIsANewIncidentAndRecoveryResetsIt(): void
    {
        $this->notify(['mls' => self::feed('stale', 'run')]);
        $this->notify(['mls' => self::feed('stale', 'incoming')], self::NOW + 300);
        $this->assertCount(4, $this->mail);

        $this->notify(['mls' => self::feed('ok')], self::NOW + 600);
        $this->assertArrayNotHasKey('mls', json_decode((string)file_get_contents($this->statePath), true)['feeds']);
        $this->notify(['mls' => self::feed('stale', 'incoming')], self::NOW + 900);
        $this->assertCount(6, $this->mail, 'The same problem after a recovery is reported again');
    }

    public function testRunningIsNotARecovery(): void
    {
        $this->notify(['mls' => self::feed('error')]);
        $this->notify(['mls' => self::feed('running')], self::NOW + 300);
        $this->notify(['mls' => self::feed('error')], self::NOW + 600);
        $this->assertCount(2, $this->mail);
    }

    public function testDisabledOkAndRunningFeedsNeverEmail(): void
    {
        $this->notify([
            'mls' => self::feed('ok'), 'esticrm' => self::feed('running'),
            'vixcrm' => self::feed('stale', 'run'), 'monitor' => self::feed('error', '', ['enabled' => false]),
        ]);
        $this->assertSame([], $this->mail);
        $this->notify(['vixcrm' => self::feed('error')]);
        $this->assertCount(2, $this->mail, 'VixCRM emails only on errors');
    }

    public function testFailedDeliveryIsRetriedAfterFiveMinutesOnlyForThatRecipient(): void
    {
        $attempts = [];
        $flaky = function (string $to) use (&$attempts): bool {
            $attempts[] = $to;
            if ($to === self::RECIPIENTS[1] && count($attempts) === 2) throw new RuntimeException('SMTP down');
            return true;
        };
        $this->assertSame(['sent' => 1, 'failed' => 1, 'busy' => false], $this->notify(['mls' => self::feed('error')], self::NOW, $flaky));
        $this->notify(['mls' => self::feed('error')], self::NOW + 299, $flaky);
        $this->assertCount(2, $attempts, 'No retry storm inside the cooldown');
        $this->notify(['mls' => self::feed('error')], self::NOW + 300, $flaky);
        $this->assertSame([self::RECIPIENTS[0], self::RECIPIENTS[1], self::RECIPIENTS[1]], $attempts);
    }

    public function testMonitorFailureIsItselfReported(): void
    {
        $snapshot = mazurIntegrationMonitorFailure();
        $summary = mazurNotifyIntegrationStatus($snapshot, $this->statePath, self::RECIPIENTS,
            function (string $to, string $subject, string $body): bool { $this->mail[] = [$to, $subject, $body]; return true; }, self::NOW);
        $this->assertSame(2, $summary['sent']);
        $this->assertStringContainsString('Nie udało się sprawdzić statusu integracji', $this->mail[0][2]);
    }

    public function testBusyLockSkipsAndCorruptStateFailsLoudly(): void
    {
        $this->assertSame(['sent' => 0, 'failed' => 0, 'busy' => true],
            $this->notify(['mls' => self::feed('error')], self::NOW, null, fn($handle): bool => false));
        $this->assertSame([], $this->mail);

        $this->assertDirectoryExists(dirname($this->statePath));
        file_put_contents($this->statePath, '{"version":2,"feeds":[]}');
        $this->assertRejected('Invalid integration alert state', fn() => $this->notify(['mls' => self::feed('error')]));
        $this->assertSame([], $this->mail, 'A broken state file must not cause an email storm');
    }

    public function testNoRecipientsMeansNoWork(): void
    {
        $summary = mazurNotifyIntegrationStatus(['feeds' => ['mls' => self::feed('error')]], $this->statePath, [],
            fn(): bool => true, self::NOW);
        $this->assertSame(['sent' => 0, 'failed' => 0, 'busy' => false], $summary);
        $this->assertFileDoesNotExist($this->statePath);
    }
}

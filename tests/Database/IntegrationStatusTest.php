<?php
declare(strict_types=1);

/** integrationStatus(): the snapshot shared by the admin panel and the monitor, read from MySQL and the feed folders. */
final class IntegrationStatusTest extends MazurTestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = TestDatabase::reset(TestDatabase::config($this));
    }

    private function snapshot(array $config = ['enabled' => true, 'esticrm_import_enabled' => true]): array
    {
        return integrationStatus($this->db, $config, ROOT, time());
    }

    private function health(string $source, string $result, int $ago, string $error = ''): void
    {
        file_put_contents(ROOT . '/logs/status-' . $source . '.json', json_encode([
            'result' => $result, 'last_run_at' => time() - $ago, 'last_success_at' => time() - $ago,
            'last_error_at' => $error === '' ? 0 : time() - $ago, 'last_error' => $error,
        ]));
    }

    private function batch(string $source, int $secondsAgo, int $offers = 3): void
    {
        $this->db->prepare("INSERT INTO mls_batches (source, sha256, file_name, export_type, offer_count, imported_at)
            VALUES (?, ?, 'EstiCRM_42_20261220100000.zip', 'incremental', ?, UTC_TIMESTAMP() - INTERVAL ? SECOND)")
            ->execute([$source, hash('sha256', $source . $secondsAgo), $offers, $secondsAgo]);
    }

    private function offer(string $source, string $id, int $publishable): void
    {
        $this->db->prepare("INSERT INTO mls_offers (source, source_id, source_export_at, batch_sha256, publishable, fields_json, images_json)
            VALUES (?, ?, '2026-12-20 10:00:00', ?, ?, '{}', '[]')")->execute([$source, $id, str_repeat('a', 64), $publishable]);
    }

    public function testHealthyFeedsWithCountsPerSource(): void
    {
        $this->health('mls', 'success', 120);
        $this->health('esticrm', 'success', 300);
        $this->batch('mls', 1800, 42);
        $this->offer('mls', '1', 1);
        $this->offer('mls', '2', 0);
        $this->offer('esticrm', '1', 1);

        $feeds = $this->snapshot()['feeds'];
        $this->assertSame('ok', $feeds['mls']['state']);
        $this->assertSame('ok', $feeds['esticrm']['state']);
        $this->assertSame([2, 1], [$feeds['mls']['offers_total'], $feeds['mls']['offers_publishable']]);
        $this->assertSame([1, 1], [$feeds['esticrm']['offers_total'], $feeds['esticrm']['offers_publishable']]);
        $this->assertSame(42, $feeds['mls']['batches'][0]['offer_count']);
        $this->assertEqualsWithDelta(time() - 1800, $feeds['mls']['batches'][0]['imported_at'], 5, 'Batch times are UTC epoch seconds');
        $this->assertSame('disabled', $feeds['vixcrm']['state']);
    }

    public function testNoPackagesForMlsIsNotHealthy(): void
    {
        $this->health('mls', 'success', 120);
        $this->assertContains($this->snapshot()['feeds']['mls']['state'], ['quiet', 'stalled'], 'Never imported anything');

        $this->batch('mls', 4 * 3600);
        $this->assertSame('quiet', $this->snapshot()['feeds']['mls']['state'], 'Last package over three hours ago');
    }

    public function testFolderCountsAndWaitingPackagesAreReported(): void
    {
        $this->health('mls', 'success', 120);
        $this->health('esticrm', 'success', 120);
        $this->batch('mls', 600);
        touch(ROOT . '/incoming/EstiCRM_42_20261220100000.zip', time() - 9000);
        touch(ROOT . '/esticrm/errors/EstiCRM_7_20261220100000.zip');
        touch(ROOT . '/esticrm/incoming/readme.txt');

        $feeds = $this->snapshot()['feeds'];
        $this->assertSame(['stale', 'incoming', 1], [$feeds['mls']['state'], $feeds['mls']['state_reason'], $feeds['mls']['incoming']]);
        $this->assertSame(['error', 1, 0], [$feeds['esticrm']['state'], $feeds['esticrm']['errors'], $feeds['esticrm']['incoming']],
            'Only ZIP files count');
    }

    public function testErrorTextIsShownOnlyWhileTheFeedIsInError(): void
    {
        $this->health('mls', 'error', 60, 'Invalid XML');
        $this->assertSame('Invalid XML', $this->snapshot()['feeds']['mls']['last_error']);
        $this->health('mls', 'success', 60, 'Invalid XML');
        $this->batch('mls', 60);
        $this->assertSame('', $this->snapshot()['feeds']['mls']['last_error']);
    }

    public function testCorruptOrOversizedTelemetryIsUnknown(): void
    {
        file_put_contents(ROOT . '/logs/status-mls.json', '{broken');
        file_put_contents(ROOT . '/logs/status-esticrm.json', json_encode(['result' => 'success', 'last_run_at' => time(), 'pad' => str_repeat('x', 3000)]));
        $feeds = $this->snapshot()['feeds'];
        $this->assertSame('unknown', $feeds['mls']['state']);
        $this->assertSame('unknown', $feeds['esticrm']['state']);
    }

    public function testDisabledFeedsAndVixCrm(): void
    {
        $this->batch('vixcrm', 600, 250);
        file_put_contents(ROOT . '/logs/status-vixcrm.json', json_encode(['result' => 'error', 'last_run_at' => time(), 'last_error' => 'HTTP 500']));
        $feeds = $this->snapshot(['enabled' => false, 'esticrm_import_enabled' => false, 'vixcrm_import_enabled' => true])['feeds'];
        $this->assertSame('disabled', $feeds['mls']['state']);
        $this->assertSame('disabled', $feeds['esticrm']['state']);
        $this->assertSame(['error', 'HTTP 500', 1], [$feeds['vixcrm']['state'], $feeds['vixcrm']['last_error'], $feeds['vixcrm']['errors']]);
    }
}

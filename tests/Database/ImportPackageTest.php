<?php
declare(strict_types=1);

/** importPackage() against a real MySQL test database, for the MLS and EstiCRM feeds. */
final class ImportPackageTest extends MazurTestCase
{
    private PDO $db;
    private array $config;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $credentials = TestDatabase::config($this);
        $this->db = TestDatabase::reset($credentials);
        $this->config = Fixtures::importerConfig($credentials);
    }

    /** Imports one package as the cron run would after claiming it. Returns the watermark. */
    private function import(string $source, string $export, array $offers, array $entries = [], string $watermark = ''): string
    {
        $this->sequence++;
        $stamp = sprintf('2026110112%02d00', $this->sequence);
        $feed = $this->feedRoot($source);
        $path = Fixtures::package($feed . '/processing', 'EstiCRM_42_' . $stamp . '.zip', Fixtures::offers($export, ...$offers), $entries);
        importPackage($path, $this->config, $source, $feed, $watermark);
        $this->assertFileDoesNotExist($path, 'The package leaves processing after a commit');
        return $watermark;
    }

    private function offers(string $source): array
    {
        $query = $this->db->prepare('SELECT source_id, publishable, location_city, location_district, source_export_at, fields_json, images_json
            FROM mls_offers WHERE source = ? ORDER BY CAST(source_id AS UNSIGNED)');
        $query->execute([$source]);
        $rows = [];
        foreach ($query->fetchAll() as $row) $rows[$row['source_id']] = $row;
        return $rows;
    }

    public function testMlsPackageIsStoredPublishedAndArchived(): void
    {
        $watermark = $this->import('mls', 'incremental', [
            Fixtures::activeOffer('1', ['locationExportCityName' => 'Piaseczno', 'price' => '1 200 000'], ['a.png']),
            Fixtures::activeOffer('2', ['offerExport' => '0']),
            Fixtures::activeOffer('3', ['status' => '1']),
            Fixtures::activeOffer('4', ['locationProvinceName' => 'POMORSKIE']),
        ], ['a.png' => Fixtures::png()]);

        $rows = $this->offers('mls');
        $this->assertSame(['1', '2', '3'], array_map('strval', array_keys($rows)), 'A new out-of-region offer is not stored');
        $this->assertSame(1, (int)$rows['1']['publishable']);
        $this->assertSame('Piaseczno', $rows['1']['location_city'], 'Export city wins over the internal city');
        $this->assertSame('Mokotów', $rows['1']['location_district']);
        $this->assertSame('1 200 000', json_decode($rows['1']['fields_json'], true)['price']);
        $image = hash('sha256', Fixtures::png()) . '.png';
        $this->assertSame([$image], json_decode($rows['1']['images_json'], true));
        $this->assertFileExists(ROOT . '/images/' . $image);
        $this->assertSame(0, (int)$rows['2']['publishable'], 'MLS needs offerExport=1');
        $this->assertSame(0, (int)$rows['3']['publishable'], 'Only status 3 is active');

        $batch = $this->db->query("SELECT source, file_name, export_type, offer_count FROM mls_batches")->fetch();
        $this->assertSame(['source' => 'mls', 'file_name' => 'EstiCRM_42_20261101120100.zip', 'export_type' => 'incremental', 'offer_count' => 4], $batch);
        $this->assertSame('20261101120100', $watermark);
        $this->assertCount(1, glob(ROOT . '/archive/*.zip'));
        $this->assertStringContainsString('mls: imported batch', $this->importerLog());
    }

    public function testEstiCrmOffersArePublishedWithoutRegionOrExportFlagAndStaySeparate(): void
    {
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1')]);
        $this->import('esticrm', 'incremental', [
            Fixtures::activeOffer('1', ['offerExport' => '0', 'locationProvinceName' => 'MAŁOPOLSKIE', 'locationCityName' => 'Kraków']),
        ]);

        $esti = $this->offers('esticrm');
        $this->assertSame(1, (int)$esti['1']['publishable']);
        $this->assertSame('Kraków', $esti['1']['location_city']);
        $this->assertCount(1, $this->offers('mls'), 'Same ID in two sources does not collide');
        $this->assertCount(1, glob(ROOT . '/esticrm/archive/*.zip'), 'EstiCRM archives in its own folder');
    }

    public function testFullSnapshotRemovesMissingOffersOnlyFromItsOwnSource(): void
    {
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1'), Fixtures::activeOffer('2')]);
        $this->import('esticrm', 'incremental', [Fixtures::activeOffer('2')]);
        $this->import('mls', 'full', [Fixtures::activeOffer('2')]);

        $this->assertSame(['2'], array_map('strval', array_keys($this->offers('mls'))));
        $this->assertSame(['2'], array_map('strval', array_keys($this->offers('esticrm'))), 'An MLS snapshot never deletes EstiCRM offers');
    }

    public function testDeletesAndOutOfOrderUpdatesRespectExportTime(): void
    {
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1', ['exportDate' => '2026-11-01 10:00:00', 'price' => 'new'])]);
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1', ['action' => 'update', 'exportDate' => '2026-11-01 09:00:00', 'price' => 'old'])]);
        $this->assertSame('new', json_decode($this->offers('mls')['1']['fields_json'], true)['price'], 'An older record never overwrites newer data');

        $this->import('mls', 'incremental', [Fixtures::offer(['id' => '1', 'action' => 'delete', 'exportDate' => '2026-11-01 09:30:00'])]);
        $this->assertCount(1, $this->offers('mls'), 'An older delete is ignored');
        $this->import('mls', 'incremental', [Fixtures::offer(['id' => '1', 'action' => 'delete', 'exportDate' => '2026-11-01 10:00:00'])]);
        $this->assertSame([], $this->offers('mls'));
    }

    public function testOfferMovedOutOfMazowieckieIsHidden(): void
    {
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1', [], ['a.png'])], ['a.png' => Fixtures::png()]);
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1', ['action' => 'update', 'locationProvinceName' => 'POMORSKIE'])]);
        $row = $this->offers('mls')['1'];
        $this->assertSame(0, (int)$row['publishable']);
        $this->assertSame('POMORSKIE', json_decode($row['fields_json'], true)['locationProvinceName']);
    }

    public function testUpdateWithoutPicturesKeepsTheGalleryAndFullSnapshotCleansUnusedImages(): void
    {
        $png = Fixtures::png();
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1', [], ['a.png']), Fixtures::activeOffer('2', [], ['b.png'])],
            ['a.png' => $png, 'b.png' => $png . 'x']);
        $this->assertCount(2, glob(ROOT . '/images/*'));
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1', ['action' => 'update', 'price' => '1'])]);
        $this->assertCount(1, json_decode($this->offers('mls')['1']['images_json'], true));

        $this->import('mls', 'full', [Fixtures::activeOffer('1')]);
        $this->assertSame([hash('sha256', $png) . '.png'], array_map('basename', glob(ROOT . '/images/*')),
            'Images of offers removed by a full snapshot are deleted');
    }

    public function testTheSamePackageIsNeverImportedTwice(): void
    {
        $feed = ROOT;
        $offers = Fixtures::offers('incremental', Fixtures::activeOffer('1'));
        $first = Fixtures::package($feed . '/processing', 'EstiCRM_42_20261101120000.zip', $offers);
        $bytes = (string)file_get_contents($first);
        $watermark = '';
        importPackage($first, $this->config, 'mls', $feed, $watermark);
        $this->db->exec("UPDATE mls_offers SET fields_json = '{\"marker\":\"kept\"}'");

        file_put_contents($first, $bytes);
        importPackage($first, $this->config, 'mls', $feed, $watermark);
        $this->assertSame('{"marker":"kept"}', $this->offers('mls')['1']['fields_json']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM mls_batches')->fetchColumn());
        $this->assertFileDoesNotExist($first, 'A re-sent duplicate is removed, not left in the queue');
    }

    public function testInvalidPackageRollsBackAndStalePackageIsRefused(): void
    {
        $this->import('mls', 'incremental', [Fixtures::activeOffer('1')]);
        $broken = Fixtures::package(ROOT . '/processing', 'EstiCRM_42_20261101130000.zip',
            Fixtures::offers('incremental', Fixtures::activeOffer('2'), Fixtures::activeOffer('3', ['action' => 'archive'])));
        $watermark = '';
        $this->assertRejected('Unsupported offer action', fn() => importPackage($broken, $this->config, 'mls', ROOT, $watermark));
        $this->assertCount(1, $this->offers('mls'), 'Nothing from a rejected package is written');
        $this->assertFileExists($broken, 'The queue decides where a failed package goes');

        $old = Fixtures::package(ROOT . '/processing', 'EstiCRM_42_20261001000000.zip', Fixtures::offers('full', Fixtures::activeOffer('9')));
        $watermark = '20261101120100';
        $this->expectException(StaleImportPackage::class);
        importPackage($old, $this->config, 'mls', ROOT, $watermark);
    }
}

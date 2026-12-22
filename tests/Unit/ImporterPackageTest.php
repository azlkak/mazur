<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

/** Package parsing and validation in bin/import.php (inspect and helpers), for both feeds. */
final class ImporterPackageTest extends MazurTestCase
{
    private function inspectPackage(string $offersXml, array $entries = [], string $source = 'mls', array $config = [],
        string $name = 'EstiCRM_42_20261101120000.zip'): array
    {
        $path = Fixtures::package(ROOT . '/incoming', $name, $offersXml, $entries);
        return inspect($path, Fixtures::importerConfig($config), $source);
    }

    public static function sources(): array
    {
        return ['MLS' => ['mls'], 'EstiCRM' => ['esticrm']];
    }

    #[DataProvider('sources')]
    public function testReadsOffersFieldsAndGallery(string $source): void
    {
        [$rows, $images, $bytes, $export, $skipped] = $this->inspectPackage(Fixtures::offers('incremental',
            Fixtures::activeOffer('101', ['exportDate' => '2026-11-01 11:59:00', 'price' => '850000'], ['p1.png', 'p1.png'])),
            ['p1.png' => Fixtures::png()], $source);

        $this->assertSame('incremental', $export);
        $this->assertSame([], $skipped);
        $this->assertSame(['101'], array_map('strval', array_keys($rows)));
        $row = $rows['101'];
        $this->assertSame('create', $row['action']);
        $this->assertSame('2026-11-01 11:59:00', $row['stamp']);
        $this->assertSame('850000', $row['fields']['price']);
        $this->assertArrayNotHasKey('pictures', $row['fields']);
        $stored = hash('sha256', Fixtures::png()) . '.png';
        $this->assertSame(['p1.png' => $stored], $images, 'Images are stored by content hash, once');
        $this->assertSame([$stored, $stored], $row['gallery'], 'Gallery keeps the feed order');
        $this->assertGreaterThan(0, $bytes);
    }

    public function testExportDateFallsBackToThePackageTimestamp(): void
    {
        [$rows] = $this->inspectPackage(Fixtures::offers('incremental', Fixtures::activeOffer('7')));
        $this->assertSame('2026-11-01 12:00:00', $rows['7']['stamp']);
        $this->assertNull($rows['7']['gallery'], 'No <pictures> keeps the existing gallery');
    }

    public function testMlsKeepsOutOfRegionIdsWithoutImagesWhileEstiCrmHasNoRegionFilter(): void
    {
        $xml = Fixtures::offers('full',
            Fixtures::activeOffer('1'),
            Fixtures::activeOffer('2', ['locationProvinceName' => 'POMORSKIE'], ['p.png']),
            Fixtures::activeOffer('3', ['locationExportProvinceName' => 'mazowieckie', 'locationProvinceName' => 'POMORSKIE']));
        [$mls, $mlsImages] = $this->inspectPackage($xml, ['p.png' => Fixtures::png()], 'mls');
        $this->assertArrayNotHasKey('out_of_region', $mls['1']);
        $this->assertTrue($mls['2']['out_of_region'], 'Full snapshots must still list excluded IDs');
        $this->assertNull($mls['2']['gallery']);
        $this->assertSame([], $mlsImages, 'Images of excluded offers are not stored');
        $this->assertArrayNotHasKey('out_of_region', $mls['3'], 'Export province wins and is case-insensitive');

        [$esti, $estiImages] = $this->inspectPackage($xml, ['p.png' => Fixtures::png()], 'esticrm');
        foreach (['1', '2', '3'] as $id) $this->assertArrayNotHasKey('out_of_region', $esti[$id]);
        $this->assertCount(1, $estiImages);
    }

    public function testBadOfferRecordsAreSkippedAndReportedInsteadOfFailingThePackage(): void
    {
        $same = Fixtures::activeOffer('5');
        [$rows, , , , $skipped] = $this->inspectPackage(Fixtures::offers('incremental',
            Fixtures::activeOffer('abc<>'),
            $same, $same,
            Fixtures::activeOffer('6', ['price' => '1']), Fixtures::activeOffer('6', ['price' => '2']), Fixtures::activeOffer('6'),
            Fixtures::activeOffer('8')));

        $this->assertSame(['5', '8'], array_map('strval', array_keys($rows)), 'Conflicting duplicates are dropped entirely');
        $this->assertSame([
            ['id' => 'abc??', 'reason' => 'invalid_id'],
            ['id' => '5', 'reason' => 'identical_duplicate'],
            ['id' => '6', 'reason' => 'conflicting_duplicate'],
            ['id' => '6', 'reason' => 'conflicting_duplicate'],
        ], $skipped);
    }

    public function testIncrementalDeleteIsAccepted(): void
    {
        [$rows] = $this->inspectPackage(Fixtures::offers('incremental', Fixtures::offer(['id' => '9', 'action' => 'delete'])));
        $this->assertSame('delete', $rows['9']['action']);
    }

    public static function rejectedPackages(): array
    {
        $offer = Fixtures::activeOffer('1');
        return [
            'XML entity (XXE)' => ['Unsafe XML', '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><offers export="full">' . $offer . '</offers>'],
            'broken XML' => ['Invalid XML', '<offers export="full"><offer>'],
            'unknown export type' => ['Unsupported export type', Fixtures::offers('partial', $offer)],
            'wrong root element' => ['Unsupported export type', '<listings export="full">' . $offer . '</listings>'],
            'unknown record' => ['Unknown XML record', '<offers export="full"><agent/></offers>'],
            'unknown action' => ['Unsupported offer action', Fixtures::offers('incremental', Fixtures::activeOffer('1', ['action' => 'archive']))],
            'delete in full export' => ['Full export may only contain active offers', Fixtures::offers('full', Fixtures::offer(['id' => '1', 'action' => 'delete']))],
            'invalid export date' => ['Invalid export timestamp', Fixtures::offers('incremental', Fixtures::activeOffer('1', ['exportDate' => '2026-02-30 10:00:00']))],
            'nested field' => ['Unexpected offer structure', '<offers export="incremental"><offer><id>1</id><action>create</action><price><a>1</a></price></offer></offers>'],
            'repeated field' => ['Unexpected offer structure', '<offers export="incremental"><offer><id>1</id><action>create</action><price>1</price><price>2</price></offer></offers>'],
            'picture missing from ZIP' => ['Missing image', Fixtures::offers('incremental', Fixtures::activeOffer('1', [], ['absent.jpg']))],
            'empty full export' => ['Full export is unexpectedly empty', Fixtures::offers('full')],
        ];
    }

    #[DataProvider('rejectedPackages')]
    public function testRejectsUnsafeOrInvalidPackages(string $message, string $offersXml): void
    {
        foreach (['mls', 'esticrm'] as $source) {
            $this->assertRejected($message, fn() => $this->inspectPackage($offersXml, [], $source));
        }
    }

    public static function rejectedArchives(): array
    {
        return [
            'path traversal entry' => ['Unsupported or duplicate ZIP filename', ['../evil.xml' => '<x/>']],
            'nested folder entry' => ['Unsupported or duplicate ZIP filename', ['img/p.png' => Fixtures::png()]],
            'executable entry' => ['Unsupported or duplicate ZIP filename', ['shell.php' => '<?php']],
            'missing definitions' => ['Missing XML files', ['definitions.xml' => null, 'p.png' => Fixtures::png()]],
            'two offer files' => ['Multiple offer XML files', ['extra.xml' => '<offers/>', 'p.png' => Fixtures::png()]],
            'image is not an image' => ['Invalid image', ['p.png' => 'not really a png']],
            'definitions has wrong root' => ['Invalid definitions root', ['definitions.xml' => '<offers/>', 'p.png' => Fixtures::png()]],
            'offers.xml replaced' => ['Invalid XML', ['offers.xml' => 'garbage', 'p.png' => Fixtures::png()]],
        ];
    }

    #[DataProvider('rejectedArchives')]
    public function testRejectsUnsafeArchives(string $message, array $entries): void
    {
        $xml = Fixtures::offers('incremental', Fixtures::activeOffer('1', [], ['p.png']));
        $this->assertRejected($message, fn() => $this->inspectPackage($xml, $entries));
    }

    public function testEnforcesConfiguredSizeLimits(): void
    {
        $xml = Fixtures::offers('incremental', Fixtures::activeOffer('1', [], ['p.png']));
        $entries = ['p.png' => Fixtures::png()];
        $this->assertRejected('ZIP exceeds limit', fn() => $this->inspectPackage($xml, $entries, 'mls', ['max_zip_bytes' => 10]));
        $this->assertRejected('Too many ZIP entries', fn() => $this->inspectPackage($xml, $entries, 'mls', ['max_entries' => 2]));
        $this->assertRejected('Entry exceeds size limit', fn() => $this->inspectPackage($xml, $entries, 'mls', ['max_xml_bytes' => 20]));
        $this->assertRejected('Entry exceeds size limit', fn() => $this->inspectPackage($xml, $entries, 'mls', ['max_image_bytes' => 10]));
        $this->assertRejected('Expanded ZIP exceeds limit', fn() => $this->inspectPackage($xml, $entries, 'mls', ['max_expanded_bytes' => 50]));
        $this->assertRejected('Full export is unexpectedly empty', fn() => $this->inspectPackage(
            Fixtures::offers('full', Fixtures::activeOffer('1')), [], 'mls', ['min_full_offers' => 2]));
    }

    public function testRejectsTruncatedZipAndSymlinkedPackage(): void
    {
        $path = ROOT . '/incoming/EstiCRM_42_20261101120000.zip';
        $valid = Fixtures::package(ROOT, 'valid.zip', Fixtures::offers('full', Fixtures::activeOffer('1')));
        file_put_contents($path, substr((string)file_get_contents($valid), 0, 60));
        $this->assertRejected('Invalid or incomplete ZIP', fn() => inspect($path, Fixtures::importerConfig(), 'mls'));

        $link = ROOT . '/incoming/EstiCRM_42_20261101130000.zip';
        symlink($valid, $link);
        $this->assertRejected('symlink', fn() => inspect($link, Fixtures::importerConfig(), 'mls'));
    }

    public static function packageNames(): array
    {
        return [
            'MLS production name' => ['EstiCRM_42_20261101120000.zip', '20261101120000'],
            'older name with separator' => ['export_20260930_235959.zip', '20260930235959'],
            'full path' => ['/home/x/mls/incoming/MLS_1_20261231000000.zip', '20261231000000'],
        ];
    }

    #[DataProvider('packageNames')]
    public function testReadsTheBatchTimestampFromThePackageName(string $name, string $expected): void
    {
        $this->assertSame($expected, batchTimestamp($name));
    }

    public function testRejectsPackageNamesWithoutATimestamp(): void
    {
        foreach (['offers.zip', 'EstiCRM_42_2026110112.zip', 'EstiCRM_42_20261101120000.zip.part', 'EstiCRM_42_20261101120000.ZIP'] as $name) {
            $this->assertRejected('Unrecognized batch timestamp', fn() => batchTimestamp($name));
        }
    }

    public function testOlderPackageThanTheLastCommittedOneIsStale(): void
    {
        assertPackageOrder('A_20261101120000.zip', '');
        assertPackageOrder('A_20261101120000.zip', '20261101120000');
        $this->expectException(StaleImportPackage::class);
        assertPackageOrder('A_20261101115959.zip', '20261101120000');
    }

    public function testErrorMessagesNeverLeakDatabaseDetails(): void
    {
        $pdo = new PDOException('SQLSTATE[HY000] [1045] Access denied for user secret_user@10.0.0.1 (password: YES)', 1045);
        $pdo->errorInfo = ['HY000', 1045, 'secret'];
        $message = safeImportError($pdo);
        $this->assertSame('Database failure; SQLSTATE 1045; driver 1045', $message);
        $this->assertSame('Invalid JSON data in package', safeImportError(new JsonException('Syntax error near password')));
        $this->assertSame('Unexpected importer error', safeImportError(new TypeError('internal path /home/u101822986')));
        $this->assertSame(200, strlen(safeImportError(new RuntimeException(str_repeat('x', 500)))));
    }

    public function testRegionHelpers(): void
    {
        $this->assertTrue(isMazowieckie(['locationProvinceName' => ' mazowieckie ']));
        $this->assertFalse(isMazowieckie(['locationProvinceName' => '']));
        $this->assertFalse(isMazowieckie(['locationExportProvinceName' => 'POMORSKIE', 'locationProvinceName' => 'MAZOWIECKIE']));
        $this->assertTrue(isSupportedRegion(['locationProvinceName' => 'POMORSKIE'], 'esticrm'));
        $this->assertFalse(isSupportedRegion(['locationProvinceName' => 'POMORSKIE'], 'mls'));
    }
}

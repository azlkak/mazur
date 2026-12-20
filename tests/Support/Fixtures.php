<?php
declare(strict_types=1);

/** Disposable files shaped like real MLS/EstiCRM FTP packages. */
final class Fixtures
{
    /** A valid 1x1 PNG, so image validation runs on real bytes without ext-gd. */
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public static function tempDir(string $prefix): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(6));
        if (!mkdir($path, 0700)) throw new RuntimeException('Cannot create fixture directory');
        return $path;
    }

    /** Creates the folder layout the importer expects for one feed. */
    public static function feed(string $root): string
    {
        foreach (['incoming', 'processing', 'errors', 'archive', 'logs'] as $dir) {
            if (!is_dir($root . '/' . $dir)) mkdir($root . '/' . $dir, 0700, true);
        }
        return $root;
    }

    /** One <offer> record. Fields are written in order; pictures are file names inside the ZIP. */
    public static function offer(array $fields, ?array $pictures = null): string
    {
        $xml = '<offer>';
        foreach ($fields as $name => $value) {
            $xml .= '<' . $name . '>' . htmlspecialchars((string)$value, ENT_XML1) . '</' . $name . '>';
        }
        if ($pictures !== null) {
            $xml .= '<pictures>';
            foreach ($pictures as $picture) $xml .= '<picture>' . htmlspecialchars($picture, ENT_XML1) . '</picture>';
            $xml .= '</pictures>';
        }
        return $xml . '</offer>';
    }

    /** An active Mazowieckie offer with the fields the importer reads. */
    public static function activeOffer(string $id, array $overrides = [], ?array $pictures = null): string
    {
        return self::offer($overrides + [
            'id' => $id,
            'action' => 'create',
            'status' => '3',
            'offerExport' => '1',
            'locationProvinceName' => 'MAZOWIECKIE',
            'locationCityName' => 'Warszawa',
            'locationPrecinctName' => 'Mokotów',
        ], $pictures);
    }

    public static function offers(string $export, string ...$offers): string
    {
        return '<offers export="' . $export . '">' . implode('', $offers) . '</offers>';
    }

    /**
     * Writes a ZIP package. $entries maps names to bytes; offers.xml and definitions.xml are
     * added unless given. The file is back-dated so the importer's min-age guard accepts it.
     */
    public static function package(string $dir, string $name, string $offersXml, array $entries = [], int $age = 3600): string
    {
        $path = $dir . '/' . $name;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create ZIP');
        $entries += ['definitions.xml' => '<definitions/>', 'offers.xml' => $offersXml];
        foreach ($entries as $entry => $bytes) {
            if ($bytes !== null) $zip->addFromString($entry, $bytes);
        }
        $zip->close();
        touch($path, time() - $age);
        return $path;
    }

    public static function png(): string
    {
        return base64_decode(self::PNG, true);
    }

    public static function importerConfig(array $overrides = []): array
    {
        $config = require MAZUR_PRIVATE . '/config.example.php';
        return array_replace($config, ['notification_emails' => [], 'integration_notification_emails' => []], $overrides);
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) return;
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') self::remove($path . '/' . $name);
        }
        rmdir($path);
    }

    /** Empties a directory without removing it (the importer's ROOT is a constant). */
    public static function clear(string $path): void
    {
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') self::remove($path . '/' . $name);
        }
    }
}

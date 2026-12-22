<?php
declare(strict_types=1);
require_once __DIR__ . '/../server/mls/public/api/location-pages.php';

function expectLocation(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function locationOffer(string $id, string $district, array $extra = []): array
{
    return $extra + ['id' => $id, 'title' => "Oferta $id", 'titleLanguage' => 'pl', 'type' => 'Mieszkanie', 'transaction' => 'sprzedaż', 'city' => 'Warszawa',
        'district' => $district, 'price' => 1000000, 'currency' => 'PLN', 'area' => 50, 'plotArea' => 0, 'rooms' => 2, 'floor' => '1',
        'exportedAt' => '2026-12-20 10:00:00', 'images' => []];
}

$root = dirname(__DIR__);
$content = mazurLocationContent();
foreach ($content as $slug => $entry) {
    foreach (MAZUR_LOCATION_LANGUAGES as $lang) {
        foreach (['name', 'title', 'lead', 'area', 'transport', 'check'] as $key) {
            if (trim((string)($entry['text'][$lang][$key] ?? '')) === '') throw new RuntimeException("$slug/$lang: $key is empty");
        }
    }
}
expectLocation(count($content) === 6, 'Every page has all texts in four languages');

$htaccess = (string)file_get_contents($root . '/server/mls/public/.htaccess');
preg_match('~^RewriteRule (\S*mieszkania-na-sprzedaz-\S*) lokalizacje/index\.php~m', $htaccess, $rule);
foreach (array_keys($content) as $slug) {
    foreach (MAZUR_LOCATION_LANGUAGES as $lang) {
        if (!preg_match('~' . $rule[1] . '~D', ltrim(mazurLocationPath($slug, $lang), '/'))) throw new RuntimeException("No rewrite for $lang/$slug");
    }
}
expectLocation(!preg_match('~' . $rule[1] . '~D', 'mieszkania-na-sprzedaz-inne/'), 'Rewrite rule covers exactly the known pages');
$js = (string)file_get_contents($root . '/assets/js/property-page.js');
preg_match("~slugs:\[([^\]]+)\]~", $js, $slugs);
expectLocation(str_replace("'", '', $slugs[1]) === implode(',', array_keys($content)), '/mieszkania/ links to the same pages');
foreach (MAZUR_LOCATION_LANGUAGES as $lang) {
    $names = "'" . implode("','", array_map(static fn(array $entry): string => $entry['text'][$lang]['name'], $content)) . "'";
    if (!str_contains($js, $names)) throw new RuntimeException("District names differ in property-page.js ($lang)");
}

$items = [
    locationOffer('1', 'Wola'), locationOffer('2', 'Wola Mirów', ['exportedAt' => '2026-12-21 10:00:00', 'price' => 600000]),
    locationOffer('3', 'Mokotów'), locationOffer('4', 'Wola', ['transaction' => 'wynajem', 'price' => 4000]),
    locationOffer('5', '', ['city' => 'Stalowa Wola']), locationOffer('6', 'Wola', ['type' => 'Dom']),
    locationOffer('7', 'Wola', ['price' => 6500, 'title' => '<script>alert(1)</script>']), locationOffer('8', ''),
];
$wola = mazurLocationSelect($items, 'Wola');
expectLocation(array_column($wola, 'id') === ['2', '1', '7'], 'Only apartments for sale in the district and its parts, newest first');
$stats = mazurLocationStats($wola);
expectLocation($stats['count'] === 3 && $stats['priceFrom'] === 600000.0 && $stats['unit'] === 16000.0, 'Wrong prices are left out of the figures');
expectLocation(mazurLocationMedian([3, 1, 2]) === 2.0 && mazurLocationMedian([1, 2]) === 1.5 && mazurLocationMedian([]) === 0.0, 'Median');

foreach (MAZUR_LOCATION_LANGUAGES as $lang) {
    $template = (string)file_get_contents($root . '/' . ($lang === 'pl' ? '' : $lang . '/') . 'mieszkania/index.html');
    $html = mazurLocationRender('wola', $lang, $wola, $template);
    $prefix = $lang === 'pl' ? '' : '/' . $lang;
    foreach (['<html lang="' . $lang . '">', '<base href="/mieszkania-na-sprzedaz-wola/">', 'content="index,follow', 'G-YQDFZ9T9DC',
        '<link rel="canonical" href="https://mazurestate.pl' . $prefix . '/mieszkania-na-sprzedaz-wola/">', 'href="' . $prefix . '/oferta/?id=2"',
        '&lt;script&gt;alert(1)', 'href="' . $prefix . '/mieszkania-na-sprzedaz-wilanow/"'] as $needle) {
        if (!str_contains($html, $needle)) throw new RuntimeException("$lang: missing $needle");
    }
    if (substr_count($html, '<base') !== 1 || substr_count($html, '<h1>') !== 1 || substr_count($html, 'hreflang=') !== 5 || str_contains($html, '<script>alert')) throw new RuntimeException("$lang: page structure");
    preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $json);
    if (json_decode($json[1], true, 512, JSON_THROW_ON_ERROR)['@graph'][0]['mainEntity']['numberOfItems'] !== 3) throw new RuntimeException("$lang: structured data");
}
expectLocation(true, 'Page, metadata and structured data in four languages');
$template = (string)file_get_contents($root . '/mieszkania/index.html');
$few = mazurLocationRender('wola', 'pl', array_slice($wola, 0, 2), $template);
expectLocation(str_contains($few, 'noindex,follow') && !str_contains($few, 'hreflang='), 'A page with too few offers stays out of the index');
expectLocation(str_contains(mazurLocationRender('wola', 'pl', [], $template), 'Nie mamy teraz ofert') && str_contains(mazurLocationRender('wola', 'pl', null, $template), 'chwilowo niedostępne'), 'Empty and unavailable states');
$many = [];
for ($i = 0; $i < 40; $i++) $many[] = locationOffer((string)(100 + $i), 'Wola');
$full = mazurLocationRender('wola', 'pl', $many, $template);
expectLocation(preg_match_all('~<a [^>]*href="/oferta/\?id=~', $full) === 40 && substr_count($full, 'category-card"') === 6, 'Every offer is linked, six with photos');

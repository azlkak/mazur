<?php
declare(strict_types=1);
// Renders offers from fixtures with the real templates; no database needed.
define('MAZUR_OFFER_RENDER_ONLY', true);
require_once __DIR__ . '/../server/mls/public/oferta/index.php';

function expectOffer(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function offerTemplate(string $lang): string
{
    return (string)file_get_contents(__DIR__ . '/../' . ($lang === 'pl' ? '' : $lang . '/') . 'oferta/index.html');
}
function offerSeed(string $html): array
{
    preg_match('/<script id="server-offer" type="application\/json" data-lang="([a-z]+)">(.*?)<\/script>/s', $html, $match);
    return ['lang' => $match[1] ?? '', 'payload' => json_decode(html_entity_decode($match[2] ?? 'null'), true)];
}

$base = [
    'id' => 'esti-215181', 'number' => 'MZ-1', 'title' => 'Mieszkanie 3-pokojowe z balkonem', 'type' => 'Mieszkanie', 'mainTypeId' => '1',
    'transaction' => 'sprzedaż', 'city' => 'Warszawa', 'district' => 'Mokotów', 'province' => 'mazowieckie',
    'price' => 1234567.0, 'currency' => 'PLN', 'area' => 61.5, 'usableArea' => 0.0, 'plotArea' => 0.0, 'rooms' => 3,
    'floor' => '2', 'buildingFloors' => '5', 'buildingYear' => '2015',
    'description' => "Jasne mieszkanie.\nBlisko metra.", 'descriptionDocument' => null, 'descriptionLanguage' => 'pl',
    'features' => ['Balkon', 'Komórka lokatorska'], 'exportedAt' => '2026-12-01 10:00:00',
    'images' => ['https://api.mazurestate.pl/api/mls-image.php?file=a.jpg'],
];

// Polish page keeps its old behaviour and points to the translated copies.
$pl = offerRender($base, offerTemplate('pl'), ['lang' => 'pl', 'languages' => ['en', 'ru']]);
expectOffer(str_contains($pl, '<title>Mieszkanie 3-pokojowe z balkonem | MazurEstate</title>'), 'PL title rendered');
expectOffer(str_contains($pl, 'content="index,follow,max-image-preview:large"'), 'PL page indexable');
expectOffer(str_contains($pl, '<link rel="canonical" href="https://mazurestate.pl/oferta/?id=esti-215181">'), 'PL canonical unchanged');
expectOffer(str_contains($pl, 'hreflang="en" href="https://mazurestate.pl/en/oferta/?id=esti-215181"')
    && str_contains($pl, 'hreflang="ru"') && !str_contains($pl, 'hreflang="uk"')
    && str_contains($pl, 'hreflang="x-default" href="https://mazurestate.pl/oferta/?id=esti-215181"'), 'PL hreflang lists only published translations');
expectOffer(str_contains($pl, '1 234 567 PLN') && str_contains($pl, '>MIESZKANIE NA SPRZEDAŻ<'), 'PL price and eyebrow');
expectOffer(offerSeed($pl)['lang'] === 'pl' && offerSeed($pl)['payload']['offer']['id'] === 'esti-215181', 'PL seed marked pl');
$plOnly = offerRender($base, offerTemplate('pl'));
expectOffer(!str_contains($plOnly, 'hreflang'), 'No hreflang when an offer has no translations');

// Structured data: a listing with price, area and the agency as provider.
preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $pl, $ld);
$listing = json_decode($ld[1] ?? 'null', true);
expectOffer(($listing['@type'] ?? '') === 'RealEstateListing' && $listing['provider']['@id'] === 'https://mazurestate.pl/#business', 'Offer JSON-LD is a RealEstateListing from the agency');
expectOffer($listing['offers']['price'] === 1234567 || $listing['offers']['price'] === 1234567.0, 'JSON-LD price');
expectOffer($listing['offers']['priceCurrency'] === 'PLN' && str_ends_with($listing['offers']['businessFunction'], '#Sell'), 'JSON-LD currency and sale');
expectOffer($listing['mainEntity']['@type'] === 'Apartment' && $listing['mainEntity']['floorSize']['value'] === 61.5 && $listing['mainEntity']['numberOfRooms'] === 3, 'JSON-LD apartment, area and rooms');
expectOffer($listing['mainEntity']['address']['addressLocality'] === 'Warszawa' && !isset($listing['datePosted']), 'JSON-LD address; no datePosted from the export time');
$rent = offerRender(['transaction' => 'wynajem', 'price' => 0.0, 'type' => 'Dom'] + $base, offerTemplate('pl'));
preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $rent, $ld);
$rentListing = json_decode($ld[1], true);
expectOffer(!isset($rentListing['offers']) && $rentListing['mainEntity']['@type'] === 'SingleFamilyResidence', 'No Offer without a price; house type');

// English page with a published translation.
$en = $base;
$en['title'] = 'Three-room apartment with balcony';
$en['description'] = "Bright apartment.\nNear the metro.";
$en['descriptionLanguage'] = 'en';
$en['parameterTranslations'] = ['features' => ['Komórka lokatorska' => 'Storage room']];
$enHtml = offerRender($en, offerTemplate('en'), ['lang' => 'en', 'translated' => true, 'languages' => ['en', 'ru']]);
expectOffer(str_contains($enHtml, '<title>Three-room apartment with balcony | MazurEstate</title>'), 'EN title in HTML');
expectOffer(str_contains($enHtml, '<h1>Three-room apartment with balcony</h1>'), 'EN h1 without lang override');
expectOffer(str_contains($enHtml, '<p>Bright apartment.</p><p>Near the metro.</p>'), 'EN description in HTML');
expectOffer(str_contains($enHtml, 'content="index,follow,max-image-preview:large"'), 'Translated EN page indexable');
expectOffer(str_contains($enHtml, '<link rel="canonical" href="https://mazurestate.pl/en/oferta/?id=esti-215181">'), 'EN self canonical');
expectOffer(str_contains($enHtml, '"inLanguage":"en"'), 'EN JSON-LD language');
expectOffer(!str_contains($enHtml, 'Sample property listing') && !str_contains($enHtml, 'noindex'), 'Sample template title and noindex gone');
expectOffer(str_contains($enHtml, '>APARTMENT FOR SALE<') && str_contains($enHtml, '1,234,567 PLN') && str_contains($enHtml, '20,074 PLN/m²'), 'EN eyebrow and number format');
expectOffer(str_contains($enHtml, '<span>Area</span><strong>61.50 m²</strong>') && str_contains($enHtml, '<span>Property type</span><strong>Apartment</strong>'), 'EN parameter labels');
expectOffer(str_contains($enHtml, 'Masovian Voivodeship'), 'EN province');
expectOffer(str_contains($enHtml, '<span>✓ Balcony</span>') && str_contains($enHtml, '<span>✓ Storage room</span>'), 'EN features translated');
expectOffer(str_contains($enHtml, '<p class="eyebrow">FEATURES</p><h2>Key features</h2>') && str_contains($enHtml, '>Home</a><span>›</span>'), 'EN headings and breadcrumb');
$enSeed = offerSeed($enHtml);
expectOffer($enSeed['lang'] === 'en' && $enSeed['payload']['offer']['title'] === 'Three-room apartment with balcony', 'EN seed carries the translation');

// Ukrainian page without a translation: readable, but not indexed and pointing at the original.
$uk = $base;
$ukHtml = offerRender($uk, offerTemplate('uk'), ['lang' => 'uk', 'translated' => false, 'languages' => ['en']]);
expectOffer(str_contains($ukHtml, 'content="noindex,follow"'), 'Untranslated UK page noindex');
expectOffer(str_contains($ukHtml, '<link rel="canonical" href="https://mazurestate.pl/oferta/?id=esti-215181">'), 'Untranslated UK canonical to PL');
expectOffer(!str_contains($ukHtml, 'hreflang'), 'Untranslated UK page has no hreflang');
expectOffer(str_contains($ukHtml, '<h1 lang="pl">Mieszkanie 3-pokojowe z balkonem</h1>'), 'Polish title marked lang=pl on UK page');
expectOffer(str_contains($ukHtml, '<span>Площа</span>') && str_contains($ukHtml, '<span lang="pl">✓ Komórka lokatorska</span>'), 'UK labels translated, unknown feature kept Polish');

// Escaping and the RU template.
$danger = $en;
$danger['title'] = '<script>alert(1)</script>';
$ruHtml = offerRender($danger, offerTemplate('ru'), ['lang' => 'ru', 'translated' => true, 'languages' => ['ru']]);
expectOffer(!str_contains($ruHtml, '<script>alert(1)</script>') && str_contains($ruHtml, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'Translated text escaped');
expectOffer(str_contains($ruHtml, '<link rel="canonical" href="https://mazurestate.pl/ru/oferta/?id=esti-215181">'), 'RU canonical');

// Rewrite rule sends only language offer URLs with an id to PHP.
$htaccess = (string)file_get_contents(__DIR__ . '/../server/mls/public/.htaccess');
preg_match('/RewriteCond %\{QUERY_STRING\} (\S+)\nRewriteRule \^\(en\|uk\|ru\)\/oferta\/(\S+) oferta\/index\.php\?ssr_lang=\$1 \[QSA,L\]/', $htaccess, $rule);
expectOffer($rule !== [], 'Rewrite rule present');
$cond = '/' . str_replace('/', '\/', $rule[1]) . '/';
$path = '/^(en|uk|ru)\/oferta\/' . str_replace('/', '\/', $rule[2]) . '/';
expectOffer(preg_match($cond, 'id=esti-215181') === 1 && preg_match($cond, 'lang=en&id=313329') === 1 && preg_match($cond, '') === 0 && preg_match($cond, 'id=') === 0 && preg_match($cond, 'xid=1') === 0, 'Rewrite only with an id');
expectOffer(preg_match($path, 'en/oferta/') === 1 && preg_match($path, 'ru/oferta/index.html') === 1 && preg_match($path, 'de/oferta/') === 0 && preg_match($path, 'en/oferta/x') === 0, 'Rewrite only for language offer paths');

if (($argv[1] ?? '') === '--preview') {
    foreach (['pl' => $pl, 'en' => $enHtml, 'uk' => $ukHtml] as $lang => $html) file_put_contents(sys_get_temp_dir() . "/mazur-offer-$lang.html", $html);
}

// Every API file the offer page and sitemap load must ship in the Hostinger build.
$build = (string)file_get_contents(__DIR__ . '/build-hostinger-site.py');
foreach (['server/mls/public/oferta/index.php', 'server/mls/public/sitemap-oferty.php', 'server/mls/public/api/offer-seo-lib.php'] as $file) {
    preg_match_all("/require_once __DIR__ \\. '[^']*?api\\/([a-z-]+\\.php)'|require_once __DIR__ \\. '\\/([a-z-]+\\.php)'/", (string)file_get_contents(__DIR__ . '/../' . $file), $requires, PREG_SET_ORDER);
    foreach ($requires as $match) {
        $name = $match[2] ?? '' ?: $match[1];
        expectOffer(str_contains($build, '"public/api/' . $name . '"'), "$name is deployed with " . basename($file));
    }
}

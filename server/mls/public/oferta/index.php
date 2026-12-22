<?php
declare(strict_types=1);

// Deploy beside the existing oferta/index.html. Git remains the source of truth;
// Hostinger executes this file so crawlers receive the actual offer in HTML.
require_once __DIR__ . '/../api/offer-seo-lib.php';
require_once __DIR__ . '/../api/offer-translation-read.php';

function offerHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function offerReplace(string $html, string $needle, string $replacement): string
{
    $position = strpos($html, $needle);
    if ($position === false) throw new RuntimeException('Offer template changed');
    return substr_replace($html, $replacement, $position, strlen($needle));
}

function offerNumber(float $value, int $decimals = 0): string
{
    return number_format($value, $decimals, ',', ' ');
}

const OFFER_LANGUAGES = ['pl', 'en', 'uk', 'ru'];

/** Labels mirror offerUi in oferta/script.js, so the first paint matches the JS render. */
function offerCopy(string $lang): array
{
    static $copy = [
        'pl' => ['home' => 'Strona główna', 'rent' => 'na wynajem', 'sale' => 'na sprzedaż', 'monthly' => 'miesięcznie',
            'priceOnRequest' => 'Cena na zapytanie', 'meta' => 'Sprawdź cenę, zdjęcia i szczegóły oferty MazurEstate.',
            'photo' => 'zdjęcie', 'allPhotos' => 'Zobacz wszystkie zdjęcia',
            'labels' => ['Powierzchnia', 'Liczba pokoi', 'Powierzchnia działki', 'Piętro', 'Typ nieruchomości', 'Rok budowy', 'Numer oferty'],
            'description' => 'O NIERUCHOMOŚCI', 'descriptionEmpty' => 'Skontaktuj się z nami, aby poznać szczegóły tej nieruchomości.',
            'features' => 'UDOGODNIENIA', 'highlights' => 'Najważniejsze atuty', 'featureEmpty' => 'Szczegóły dostępne u doradcy',
            'typeNames' => [], 'featureNames' => [], 'province' => []],
        'en' => ['home' => 'Home', 'rent' => 'for rent', 'sale' => 'for sale', 'monthly' => 'per month',
            'priceOnRequest' => 'Price on request', 'meta' => 'Price, photos and property details from MazurEstate.',
            'photo' => 'photo', 'allPhotos' => 'View all photos',
            'labels' => ['Area', 'Rooms', 'Plot area', 'Floor', 'Property type', 'Year built', 'Property number'],
            'description' => 'ABOUT THE PROPERTY', 'descriptionEmpty' => 'Contact us for details about this property.',
            'features' => 'FEATURES', 'highlights' => 'Key features', 'featureEmpty' => 'Details available from an adviser',
            'typeNames' => ['Mieszkanie' => 'Apartment', 'Apartament' => 'Apartment', 'Dom' => 'House', 'Dom wolnostojący' => 'Detached house', 'Działka' => 'Plot', 'Lokal użytkowy' => 'Commercial unit', 'Lokal komercyjny' => 'Commercial property', 'Biuro' => 'Office', 'Magazyn' => 'Warehouse', 'Hala' => 'Industrial hall'],
            'featureNames' => ['Balkon' => 'Balcony', 'Taras' => 'Terrace', 'Ogród' => 'Garden', 'Miejsce parkingowe' => 'Parking space', 'Parking podziemny' => 'Underground parking', 'Garaż' => 'Garage', 'Winda' => 'Lift', 'Internet' => 'Internet', 'Teren zamknięty' => 'Gated property'],
            'province' => ['MAZOWIECKIE' => 'Masovian Voivodeship']],
        'uk' => ['home' => 'Головна', 'rent' => 'в оренду', 'sale' => 'на продаж', 'monthly' => 'на місяць',
            'priceOnRequest' => 'Ціна за запитом', 'meta' => 'Ціна, фото та деталі пропозиції MazurEstate.',
            'photo' => 'фото', 'allPhotos' => 'Переглянути всі фото',
            'labels' => ['Площа', 'Кількість кімнат', 'Площа ділянки', 'Поверх', 'Тип нерухомості', 'Рік побудови', 'Номер пропозиції'],
            'description' => 'ПРО НЕРУХОМІСТЬ', 'descriptionEmpty' => 'Зв’яжіться з нами, щоб дізнатися більше про цю нерухомість.',
            'features' => 'ОСОБЛИВОСТІ', 'highlights' => 'Головні переваги', 'featureEmpty' => 'Подробиці у консультанта',
            'typeNames' => ['Mieszkanie' => 'Квартира', 'Apartament' => 'Апартаменти', 'Dom' => 'Будинок', 'Dom wolnostojący' => 'Окремий будинок', 'Działka' => 'Земельна ділянка', 'Lokal użytkowy' => 'Комерційне приміщення', 'Lokal komercyjny' => 'Комерційне приміщення', 'Biuro' => 'Офіс', 'Magazyn' => 'Склад', 'Hala' => 'Виробниче приміщення'],
            'featureNames' => ['Balkon' => 'Балкон', 'Taras' => 'Тераса', 'Ogród' => 'Сад', 'Miejsce parkingowe' => 'Паркомісце', 'Parking podziemny' => 'Підземний паркінг', 'Garaż' => 'Гараж', 'Winda' => 'Ліфт', 'Internet' => 'Інтернет', 'Teren zamknięty' => 'Закрита територія'],
            'province' => ['MAZOWIECKIE' => 'Мазовецьке воєводство']],
        'ru' => ['home' => 'Главная', 'rent' => 'в аренду', 'sale' => 'на продажу', 'monthly' => 'в месяц',
            'priceOnRequest' => 'Цена по запросу', 'meta' => 'Цена, фото и подробности предложения MazurEstate.',
            'photo' => 'фото', 'allPhotos' => 'Посмотреть все фото',
            'labels' => ['Площадь', 'Количество комнат', 'Площадь участка', 'Этаж', 'Тип недвижимости', 'Год постройки', 'Номер предложения'],
            'description' => 'О НЕДВИЖИМОСТИ', 'descriptionEmpty' => 'Свяжитесь с нами, чтобы узнать подробности об этой недвижимости.',
            'features' => 'ОСОБЕННОСТИ', 'highlights' => 'Главные преимущества', 'featureEmpty' => 'Подробности у консультанта',
            'typeNames' => ['Mieszkanie' => 'Квартира', 'Apartament' => 'Апартаменты', 'Dom' => 'Дом', 'Dom wolnostojący' => 'Отдельный дом', 'Działka' => 'Участок', 'Lokal użytkowy' => 'Коммерческое помещение', 'Lokal komercyjny' => 'Коммерческое помещение', 'Biuro' => 'Офис', 'Magazyn' => 'Склад', 'Hala' => 'Производственное помещение'],
            'featureNames' => ['Balkon' => 'Балкон', 'Taras' => 'Терраса', 'Ogród' => 'Сад', 'Miejsce parkingowe' => 'Парковочное место', 'Parking podziemny' => 'Подземная парковка', 'Garaż' => 'Гараж', 'Winda' => 'Лифт', 'Internet' => 'Интернет', 'Teren zamknięty' => 'Закрытая территория'],
            'province' => ['MAZOWIECKIE' => 'Мазовецкое воеводство']],
    ];
    return $copy[$lang] ?? $copy['pl'];
}

/** schema.org type for the CRM property type (Polish names from MLS/EstiCRM). */
function offerSchemaType(string $kind): string
{
    $name = mb_strtolower($kind, 'UTF-8');
    if (str_contains($name, 'mieszkan') || str_contains($name, 'apartament')) return 'Apartment';
    if (str_contains($name, 'dom')) return 'SingleFamilyResidence';
    return 'Place';
}

function offerUrl(string $id, string $lang): string
{
    return 'https://mazurestate.pl/' . ($lang === 'pl' ? '' : $lang . '/') . 'oferta/?id=' . rawurlencode($id);
}

function offerNumberIn(float $value, string $lang, int $decimals = 0): string
{
    return $lang === 'en' ? number_format($value, $decimals, '.', ',') : number_format($value, $decimals, ',', ' ');
}

/**
 * @param array $context lang: page language; translated: whether title/description are in that
 *   language; languages: every language with a published translation (always includes pl).
 */
function offerRender(array $offer, string $template, array $context = []): string
{
    $lang = in_array($context['lang'] ?? 'pl', OFFER_LANGUAGES, true) ? (string)($context['lang'] ?? 'pl') : 'pl';
    $translated = $lang === 'pl' || !empty($context['translated']);
    $languages = array_values(array_intersect(OFFER_LANGUAGES, array_merge(['pl'], $context['languages'] ?? [])));
    $copy = offerCopy($lang);
    $names = $offer['parameterTranslations'] ?? [];
    $id = (string)$offer['id'];
    $canonical = offerUrl($id, $translated ? $lang : 'pl');
    $title = (string)$offer['title'];
    $titleLang = (string)($offer['descriptionLanguage'] ?? 'pl');
    $titleAttr = $titleLang !== $lang ? ' lang="' . offerHtml($titleLang) . '"' : '';
    $city = (string)$offer['city'];
    $district = (string)$offer['district'];
    $province = (string)$offer['province'];
    $provinceName = $copy['province'][mb_strtoupper($province, 'UTF-8')] ?? ($names['province'] ?? $province);
    $location = implode(', ', array_filter([$city, $district], static fn($v): bool => $v !== ''));
    $locationFull = $location . ($provinceName !== '' ? ' · ' . $provinceName : '');
    $description = trim((string)$offer['description']);
    $summary = $title . ($location !== '' ? ' — ' . $location : '') . '. ' . $copy['meta'];
    $transaction = $offer['transaction'] === 'wynajem' ? $copy['rent'] : $copy['sale'];
    $currency = (string)$offer['currency'] ?: 'PLN';
    $price = (float)$offer['price'] > 0
        ? offerNumberIn((float)$offer['price'], $lang) . ' ' . $currency
        : $copy['priceOnRequest'];
    $area = (float)$offer['area'];
    $unit = $area > 0 && (float)$offer['price'] > 0
        ? offerNumberIn(round((float)$offer['price'] / $area), $lang) . ' ' . $currency . '/m²'
        : '';
    $kind = (string)$offer['type'];
    $kindName = $names['type'] ?? ($copy['typeNames'][trim($kind)] ?? $kind);
    $images = $offer['images'];
    $mainImage = (string)($images[0] ?? '');
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'RealEstateListing',
        '@id' => $canonical . '#webpage',
        'url' => $canonical,
        'name' => $title . ' | MazurEstate',
        'description' => $summary,
        'inLanguage' => $translated ? $lang : 'pl',
        'isPartOf' => ['@id' => 'https://mazurestate.pl/#website'],
    ];
    if ($mainImage !== '') {
        $schema['primaryImageOfPage'] = $mainImage;
        $schema['image'] = array_values(array_slice(array_map('strval', $images), 0, 10));
    }
    $posted = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)($offer['exportedAt'] ?? ''), new DateTimeZone('UTC'));
    if ($posted !== false) $schema['datePosted'] = $posted->format('Y-m-d');
    $schema['provider'] = ['@id' => 'https://mazurestate.pl/#business'];
    $address = ['@type' => 'PostalAddress', 'addressCountry' => 'PL'];
    if ($city !== '') $address['addressLocality'] = $city;
    if ($province !== '') $address['addressRegion'] = mb_strtolower($province, 'UTF-8');
    $place = ['@type' => offerSchemaType($kind), 'name' => $title, 'address' => $address];
    if ($area > 0) $place['floorSize'] = ['@type' => 'QuantitativeValue', 'value' => $area, 'unitCode' => 'MTK'];
    if ((int)$offer['rooms'] > 0 && $kind !== 'Działka') $place['numberOfRooms'] = (int)$offer['rooms'];
    $schema['mainEntity'] = $place;
    if ((float)$offer['price'] > 0) {
        $schema['offers'] = [
            '@type' => 'Offer',
            'price' => (float)$offer['price'],
            'priceCurrency' => $currency,
            'businessFunction' => 'http://purl.org/goodrelations/v1#' . ($offer['transaction'] === 'wynajem' ? 'LeaseOut' : 'Sell'),
            'availability' => 'https://schema.org/InStock',
            'url' => $canonical,
            'seller' => ['@id' => 'https://mazurestate.pl/#business'],
        ];
    }
    // Untranslated language copies stay out of the index and point at the Polish original.
    $alternates = '';
    if ($translated && count($languages) > 1) {
        foreach ($languages as $alternate) {
            $alternates .= '<link rel="alternate" hreflang="' . $alternate . '" href="' . offerHtml(offerUrl($id, $alternate)) . '">' . "\n";
        }
        $alternates .= '<link rel="alternate" hreflang="x-default" href="' . offerHtml(offerUrl($id, 'pl')) . '">' . "\n";
    }
    $seo = '<!-- SEO START -->' . "\n"
        . '<title>' . offerHtml($title) . ' | MazurEstate</title>' . "\n"
        . '<meta name="description" content="' . offerHtml($summary) . '">' . "\n"
        . '<meta name="robots" content="' . ($translated ? 'index,follow,max-image-preview:large' : 'noindex,follow') . '">' . "\n"
        . '<meta name="mazur-offer-ssr" content="1">' . "\n"
        . '<link rel="canonical" href="' . offerHtml($canonical) . '">' . "\n"
        . $alternates
        . '<meta property="og:type" content="article">' . "\n"
        . '<meta property="og:title" content="' . offerHtml($title) . ' | MazurEstate">' . "\n"
        . '<meta property="og:description" content="' . offerHtml($summary) . '">' . "\n"
        . '<meta property="og:url" content="' . offerHtml($canonical) . '">' . "\n"
        . ($mainImage !== '' ? '<meta property="og:image" content="' . offerHtml($mainImage) . '">' . "\n" : '')
        . '<script type="application/ld+json">'
        . json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
        . '</script>' . "\n"
        . '<script src="../assets/js/language-routing.js?v=20261006-offer-translation"></script>' . "\n"
        . '<script src="../assets/js/seo-config.js"></script>' . "\n"
        . '<script src="../assets/js/seo.js?v=20261222-business-schema"></script>' . "\n"
        . '<!-- SEO END -->';
    $count = 0;
    $template = preg_replace_callback('/<!-- SEO START -->.*?<!-- SEO END -->/s', static fn(): string => $seo, $template, 1, $count);
    if ($count !== 1 || $template === null) throw new RuntimeException('Offer SEO template changed');

    if ($lang !== 'pl') {
        $template = offerReplace($template, '>Strona główna</a><span>›</span>', '>' . offerHtml($copy['home']) . '</a><span>›</span>');
    }
    $template = offerReplace($template, '<strong>Oferta</strong>', '<strong>' . offerHtml($location ?: $title) . '</strong>');
    $template = offerReplace($template, '<span class="eyebrow">OFERTA</span><h1>Wczytywanie oferty…</h1><p class="location"></p>',
        '<span class="eyebrow">' . offerHtml(mb_strtoupper($kindName . ' ' . $transaction, 'UTF-8')) . '</span>'
        . '<h1' . $titleAttr . '>' . offerHtml($title) . '</h1><p class="location">' . offerHtml($locationFull) . '</p>');
    $template = offerReplace($template, '<div class="head-price" hidden><strong></strong><span></span></div>',
        '<div class="head-price"><strong>' . offerHtml($price) . '</strong><span>'
        . offerHtml(trim(($offer['transaction'] === 'wynajem' ? $copy['monthly'] : '') . ($unit !== '' ? ' · ' . $unit : ''), ' ·'))
        . '</span></div>');

    $galleryImages = $images !== [] ? $images : ['../assets/images/category-apartments.webp'];
    $gallery = '<section class="gallery" id="gallery">';
    foreach (array_slice($galleryImages, 0, 5) as $index => $src) {
        $class = $index === 0 ? ' class="gallery-main"' : ($index === 4 && count($galleryImages) > 5 ? ' class="gallery-more"' : '');
        $gallery .= '<button' . $class . ' type="button"><img src="' . offerHtml((string)$src)
            . '" alt="' . offerHtml($title . ' — ' . $copy['photo'] . ' ' . ($index + 1))
            . '" loading="' . ($index === 0 ? 'eager' : 'lazy') . '" decoding="async">';
        if ($index === 4 && count($galleryImages) > 5) {
            $gallery .= '<span>' . offerHtml($copy['allPhotos']) . ' · ' . count($galleryImages) . '</span>';
        }
        $gallery .= '</button>';
    }
    $gallery .= '</section>';
    $template = offerReplace($template, '<section class="gallery" id="gallery" hidden></section>', $gallery);
    $template = offerReplace($template, '<div class="property-layout" hidden>', '<div class="property-layout">');

    $labels = $copy['labels'];
    $floor = (string)$offer['floor'] !== '' ? (string)($names['floor'] ?? $offer['floor']) : '';
    $pairs = [
        [$labels[0], $area > 0 ? offerNumberIn($area, $lang, fmod($area, 1.0) === 0.0 ? 0 : 2) . ' m²' : '—'],
        [$kind === 'Działka' ? $labels[2] : $labels[1],
            $kind === 'Działka' ? ((float)$offer['plotArea'] > 0 ? offerNumberIn((float)$offer['plotArea'], $lang) . ' m²' : '—') : ((int)$offer['rooms'] > 0 ? (string)$offer['rooms'] : '—')],
        [$labels[3], $floor !== '' ? $floor . ((string)$offer['buildingFloors'] !== '' ? ' / ' . $offer['buildingFloors'] : '') : '—'],
        [$labels[4], $kindName ?: '—'],
        [$labels[5], (string)$offer['buildingYear'] ?: '—'],
        [$labels[6], (string)$offer['number'] ?: $id],
    ];
    $parameters = '<section class="parameter-grid">';
    foreach ($pairs as [$label, $value]) {
        $parameters .= '<article><span>' . offerHtml($label) . '</span><strong>' . offerHtml($value) . '</strong></article>';
    }
    $parameters .= '</section>';
    $count = 0;
    $template = preg_replace_callback('/<section class="parameter-grid">.*?<\/section>/s', static fn(): string => $parameters, $template, 1, $count);
    if ($count !== 1 || $template === null) throw new RuntimeException('Offer parameter template changed');

    $body = '<section class="description"><p class="eyebrow">' . offerHtml($copy['description']) . '</p><h2' . $titleAttr . '>' . offerHtml($title) . '</h2>';
    $paragraphs = preg_split('/\n+/u', $description !== '' ? $description : $copy['descriptionEmpty']);
    $body .= '<div class="description-reader"' . ($description !== '' ? $titleAttr : '') . '>';
    foreach ($paragraphs ?: [] as $paragraph) {
        if (trim($paragraph) !== '') $body .= '<p>' . offerHtml(trim($paragraph)) . '</p>';
    }
    $body .= '</div></section>';
    $template = offerReplace($template, '<section class="description"></section>', $body);

    $features = $offer['features'] ?: [];
    $featureHtml = '';
    foreach (array_slice($features ?: [$copy['featureEmpty']], 0, 20) as $feature) {
        $feature = (string)$feature;
        $name = $features ? ($names['features'][$feature] ?? ($copy['featureNames'][$feature] ?? null)) : $feature;
        $featureHtml .= '<span' . ($lang !== 'pl' && $name === null ? ' lang="pl"' : '') . '>✓ ' . offerHtml($name ?? $feature) . '</span>';
    }
    $template = offerReplace($template,
        '<section class="features"><p class="eyebrow">UDOGODNIENIA</p><h2>Najważniejsze atuty</h2><div></div></section>',
        '<section class="features"><p class="eyebrow">' . offerHtml($copy['features']) . '</p><h2>' . offerHtml($copy['highlights']) . '</h2><div>' . $featureHtml . '</div></section>');

    $seed = json_encode(['offer' => $offer], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    // The legacy detail script runs synchronously near the end of the page.
    // Make the payload available before that script executes.
    return offerReplace($template, '<script src="script.js',
        '<script id="server-offer" type="application/json" data-lang="' . $lang . '">' . $seed . '</script><script src="script.js');
}

/** Applies the published translation for one language; returns whether one existed. */
function offerLocalize(array &$offer, ?array $translation, string $lang): bool
{
    if ($translation === null) return false;
    $offer['title'] = $translation['title'];
    $offer['description'] = $translation['description'];
    $offer['descriptionDocument'] = $translation['descriptionDocument'];
    $offer['descriptionLanguage'] = $lang;
    return true;
}

// Tests include this file only for the render functions.
if (defined('MAZUR_OFFER_RENDER_ONLY')) return;

// /en|uk|ru/oferta/?id=… is rewritten here with ssr_lang (see public/.htaccess).
$lang = in_array($_GET['ssr_lang'] ?? '', ['en', 'uk', 'ru'], true) ? (string)$_GET['ssr_lang'] : 'pl';
$template = $lang === 'pl' ? __DIR__ . '/index.html' : __DIR__ . '/../' . $lang . '/oferta/index.html';
$id = (string)($_GET['id'] ?? '');
if (($_GET['format'] ?? '') === 'features') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    try {
        $offer = portalParseOfferId($id) !== null ? mazurSeoFindOffer(mazurSeoDb(), $id) : null;
        if ($offer === null) {
            http_response_code(404);
            echo '{"error":"Offer not found"}';
        } else {
            echo json_encode(['id' => $id, 'features' => $offer['features']],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    } catch (Throwable $error) {
        error_log('Mazur offer features unavailable: ' . get_class($error));
        http_response_code(503);
        echo '{"error":"Offer temporarily unavailable"}';
    }
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache, must-revalidate');
if ($id === '' && is_file($template)) {
    // Generic route is deliberately noindex; only real, visible IDs are indexable.
    readfile($template);
    exit;
}
if (portalParseOfferId($id) === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    if (is_file($template)) readfile($template);
    exit;
}
try {
    $db = mazurSeoDb();
    $found = mazurSeoFindOfferWithFields($db, $id);
    if ($found === null) {
        http_response_code(404);
        header('Cache-Control: no-store');
        if (is_file($template)) readfile($template);
        exit;
    }
    if (!is_file($template)) throw new RuntimeException('Offer template missing');
    $offer = $found['offer'];
    $languages = [];
    $translated = false;
    foreach (['en', 'uk', 'ru'] as $candidate) {
        $translation = mazurTranslationForOffer($db, $found['source'], $found['sourceId'], $candidate);
        if ($translation === null) continue;
        $languages[] = $candidate;
        if ($candidate === $lang) $translated = offerLocalize($offer, $translation, $lang);
    }
    if ($lang !== 'pl') $offer['parameterTranslations'] = mazurOfferParameterTranslations($db, $found['fields'], $lang);
    echo offerRender($offer, (string)file_get_contents($template),
        ['lang' => $lang, 'translated' => $translated, 'languages' => $languages]);
} catch (Throwable $error) {
    error_log('Mazur offer SSR unavailable: ' . get_class($error));
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Oferta chwilowo niedostępna</title><h1>Oferta chwilowo niedostępna</h1><p>Spróbuj ponownie za kilka minut.</p></html>';
}

<?php
declare(strict_types=1);

// Location pages: /mieszkania-na-sprzedaz-<slug>/ and the /en|uk|ru/ copies.
// One district of Warsaw, its current offers and price figures, all in the HTML.
// Included by lokalizacje/index.php and sitemap-lokalizacje.php; no output of its own.
require_once __DIR__ . '/offer-seo-lib.php';
require_once __DIR__ . '/offer-list.php';

const MAZUR_LOCATION_LANGUAGES = ['pl', 'en', 'uk', 'ru'];
const MAZUR_LOCATION_ROUTE = 'mieszkania-na-sprzedaz-';
const MAZUR_LOCATION_CARDS = 6;       // photos: Hostinger answers 429 after about ten quick requests
const MAZUR_LOCATION_LIST_OPEN = 12;  // text rows shown before "show the rest"
const MAZUR_LOCATION_MIN_INDEX = 3;   // fewer offers: the page works but stays out of Google

function mazurLocationContent(): array
{
    static $content = null;
    return $content ??= require __DIR__ . '/location-content.php';
}

function mazurLocationEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mazurLocationPath(string $slug, string $lang): string
{
    return ($lang === 'pl' ? '/' : '/' . $lang . '/') . MAZUR_LOCATION_ROUTE . $slug . '/';
}

/** The same filter as "all offers" in the search, so both always show the same offers. */
function mazurLocationSearch(string $district): array
{
    return ['type' => 'mieszkania', 'transaction' => 'sprzedaz', 'location' => 'Warszawa, ' . $district];
}

function mazurLocationSelect(array $items, string $district): array
{
    $query = mazurOfferListQuery(mazurLocationSearch($district));
    $matches = array_values(array_filter($items, static fn(array $item): bool => mazurOfferListMatches($item, $query)));
    usort($matches, static fn(array $a, array $b): int => strcmp((string)$b['exportedAt'], (string)$a['exportedAt']));
    return $matches;
}

function mazurLocationMedian(array $values): float
{
    if ($values === []) return 0.0;
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 ? (float)$values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/** Asking prices only. Entries with an obviously wrong price (e.g. a rent) are left out. */
function mazurLocationStats(array $offers): array
{
    $prices = $units = $areas = [];
    foreach ($offers as $offer) {
        $price = (float)$offer['price'];
        $area = (float)$offer['area'];
        if ($price <= 0 || $area <= 0 || $price / $area < 3000 || $price / $area > 150000) continue;
        $prices[] = $price;
        $units[] = $price / $area;
        $areas[] = $area;
    }
    return ['count' => count($offers), 'priceFrom' => $prices ? min($prices) : 0.0,
        'unit' => round(mazurLocationMedian($units), -2), 'area' => round(mazurLocationMedian($areas))];
}

function mazurLocationNumber(float $value, string $lang): string
{
    $decimals = fmod($value, 1.0) === 0.0 ? 0 : 1;
    return $lang === 'en' ? number_format($value, $decimals, '.', ',') : number_format($value, $decimals, ',', "\u{00A0}");
}

function mazurLocationCopy(string $lang): array
{
    return [
        'pl' => ['home' => 'Strona główna', 'category' => 'Mieszkania', 'call' => 'Zapytaj o mieszkanie', 'seeOffers' => 'Zobacz oferty',
            'count' => 'Liczba ofert', 'from' => 'Ceny od', 'unit' => 'Mediana ceny za m²', 'area' => 'Mediana powierzchni',
            'statsNote' => 'Dane z aktualnych ofert na naszej stronie. To ceny ofertowe, ceny transakcyjne mogą być inne.',
            'offersEyebrow' => 'Aktualne oferty', 'newest' => 'Najnowsze mieszkania', 'more' => 'Pozostałe oferty', 'rest' => 'Pokaż kolejne oferty',
            'search' => 'Filtruj te oferty w wyszukiwarce', 'rooms' => 'Pokoje', 'ask' => 'Cena na zapytanie',
            'empty' => 'Nie mamy teraz ofert w tej dzielnicy. Zadzwoń, a poszukamy dla Ciebie.',
            'error' => 'Oferty są chwilowo niedostępne. Spróbuj ponownie za kilka minut.',
            'aboutEyebrow' => 'O dzielnicy', 'areaTitle' => 'Jaka to okolica', 'transportTitle' => 'Dojazd', 'checkTitle' => 'Na co zwrócić uwagę',
            'othersEyebrow' => 'Inne dzielnice', 'othersTitle' => 'Porównaj z innymi częściami Warszawy',
            'contactTitle' => 'Nie widzisz odpowiedniego mieszkania?', 'contactText' => 'Powiedz nam, czego szukasz. Sprawdzimy także oferty, których nie ma jeszcze na stronie.',
            'meta' => 'Aktualne oferty z cenami i zdjęciami, mediana ceny za m² oraz opis dzielnicy i dojazdu.'],
        'en' => ['home' => 'Home', 'category' => 'Apartments', 'call' => 'Ask about an apartment', 'seeOffers' => 'See properties',
            'count' => 'Properties', 'from' => 'Prices from', 'unit' => 'Median price per m²', 'area' => 'Median floor area',
            'statsNote' => 'Based on the current properties on our website. These are asking prices; final sale prices may differ.',
            'offersEyebrow' => 'Current properties', 'newest' => 'Latest apartments', 'more' => 'More properties', 'rest' => 'Show more properties',
            'search' => 'Filter these properties in the search', 'rooms' => 'Rooms', 'ask' => 'Price on request',
            'empty' => 'We have no properties in this district right now. Call us and we will search for you.',
            'error' => 'The properties are temporarily unavailable. Please try again in a few minutes.',
            'aboutEyebrow' => 'About the district', 'areaTitle' => 'What the area is like', 'transportTitle' => 'Getting around', 'checkTitle' => 'What to look out for',
            'othersEyebrow' => 'Other districts', 'othersTitle' => 'Compare with other parts of Warsaw',
            'contactTitle' => 'Can’t see the right apartment?', 'contactText' => 'Tell us what you are looking for. We will also check properties that are not on the website yet.',
            'meta' => 'Current properties with prices and photos, the median price per m², and a guide to the district and its transport.'],
        'uk' => ['home' => 'Головна', 'category' => 'Квартири', 'call' => 'Запитати про квартиру', 'seeOffers' => 'Переглянути пропозиції',
            'count' => 'Кількість пропозицій', 'from' => 'Ціни від', 'unit' => 'Медіана ціни за м²', 'area' => 'Медіана площі',
            'statsNote' => 'За даними актуальних пропозицій на нашому сайті. Це ціни в оголошеннях, фактичні ціни угод можуть відрізнятися.',
            'offersEyebrow' => 'Актуальні пропозиції', 'newest' => 'Найновіші квартири', 'more' => 'Інші пропозиції', 'rest' => 'Показати більше пропозицій',
            'search' => 'Фільтрувати ці пропозиції в пошуку', 'rooms' => 'Кімнати', 'ask' => 'Ціна за запитом',
            'empty' => 'Зараз немає пропозицій у цьому районі. Зателефонуйте, і ми пошукаємо для Вас.',
            'error' => 'Пропозиції тимчасово недоступні. Спробуйте ще раз за кілька хвилин.',
            'aboutEyebrow' => 'Про район', 'areaTitle' => 'Яка це місцевість', 'transportTitle' => 'Транспорт', 'checkTitle' => 'На що звернути увагу',
            'othersEyebrow' => 'Інші райони', 'othersTitle' => 'Порівняйте з іншими частинами Варшави',
            'contactTitle' => 'Не бачите відповідної квартири?', 'contactText' => 'Розкажіть, що Ви шукаєте. Ми перевіримо й ті пропозиції, яких ще немає на сайті.',
            'meta' => 'Актуальні пропозиції з цінами та фото, медіана ціни за м², опис району й транспорту.'],
        'ru' => ['home' => 'Главная', 'category' => 'Квартиры', 'call' => 'Спросить о квартире', 'seeOffers' => 'Смотреть предложения',
            'count' => 'Количество предложений', 'from' => 'Цены от', 'unit' => 'Медиана цены за м²', 'area' => 'Медиана площади',
            'statsNote' => 'По данным актуальных предложений на нашем сайте. Это цены в объявлениях, фактические цены сделок могут отличаться.',
            'offersEyebrow' => 'Актуальные предложения', 'newest' => 'Новые квартиры', 'more' => 'Другие предложения', 'rest' => 'Показать больше предложений',
            'search' => 'Фильтровать эти предложения в поиске', 'rooms' => 'Комнаты', 'ask' => 'Цена по запросу',
            'empty' => 'Сейчас нет предложений в этом районе. Позвоните, и мы поищем для вас.',
            'error' => 'Предложения временно недоступны. Попробуйте ещё раз через несколько минут.',
            'aboutEyebrow' => 'О районе', 'areaTitle' => 'Какой это район', 'transportTitle' => 'Транспорт', 'checkTitle' => 'На что обратить внимание',
            'othersEyebrow' => 'Другие районы', 'othersTitle' => 'Сравните с другими частями Варшавы',
            'contactTitle' => 'Не видите подходящей квартиры?', 'contactText' => 'Расскажите, что вы ищете. Мы проверим и те предложения, которых ещё нет на сайте.',
            'meta' => 'Актуальные предложения с ценами и фото, медиана цены за м², описание района и транспорта.'],
    ][$lang];
}

function mazurLocationOfferPath(array $offer, string $lang): string
{
    return ($lang === 'pl' ? '' : '/' . $lang) . '/oferta/?id=' . rawurlencode((string)$offer['id']);
}

function mazurLocationFacts(array $offer, array $t, string $lang): string
{
    $facts = [];
    if ((float)$offer['area'] > 0) $facts[] = mazurLocationNumber((float)$offer['area'], $lang) . ' m²';
    if ((int)$offer['rooms'] > 0) $facts[] = $t['rooms'] . ': ' . (int)$offer['rooms'];
    return implode(' · ', $facts);
}

function mazurLocationPrice(array $offer, array $t, string $lang): string
{
    return (float)$offer['price'] > 0
        ? mazurLocationNumber(round((float)$offer['price']), $lang) . "\u{00A0}" . ((string)$offer['currency'] ?: 'PLN')
        : $t['ask'];
}

function mazurLocationTitleLang(array $offer, string $lang): string
{
    $titleLang = (string)($offer['titleLanguage'] ?? 'pl');
    return $titleLang === $lang ? '' : ' lang="' . mazurLocationEscape($titleLang) . '"';
}

function mazurLocationCard(array $offer, array $t, string $lang): string
{
    $e = 'mazurLocationEscape';
    $photo = (string)($offer['images'][0] ?? '');
    $sizes = '';
    if (preg_match('~/mls-image\.php\?name=[^&]+$~D', $photo)) {
        $sizes = ' srcset="' . $e($photo . '&w=600 600w, ' . $photo . '&w=1000 1000w') . '" sizes="(max-width: 600px) 92vw, (max-width: 960px) 46vw, 440px"';
    }
    return '<a class="offer-card category-card" href="' . $e(mazurLocationOfferPath($offer, $lang)) . '">'
        . '<img src="' . $e($photo !== '' ? $photo : '../assets/images/category-apartments-638.webp') . '"' . $sizes . ' alt="" loading="lazy" decoding="async" width="600" height="450">'
        . '<div class="category-card-body"><span class="category-card-place">' . $e(implode(' · ', array_filter([(string)$offer['city'], (string)$offer['district']]))) . '</span>'
        . '<h3' . mazurLocationTitleLang($offer, $lang) . '>' . $e((string)$offer['title']) . '</h3>'
        . '<p class="category-card-facts">' . $e(mazurLocationFacts($offer, $t, $lang)) . '</p>'
        . '<p class="category-card-price">' . $e(mazurLocationPrice($offer, $t, $lang)) . '</p></div></a>';
}

function mazurLocationRow(array $offer, array $t, string $lang): string
{
    $e = 'mazurLocationEscape';
    return '<li><a href="' . $e(mazurLocationOfferPath($offer, $lang)) . '"><span class="location-row-title"' . mazurLocationTitleLang($offer, $lang) . '>'
        . $e((string)$offer['title']) . '</span><span class="location-row-facts">' . $e(mazurLocationFacts($offer, $t, $lang))
        . '</span><strong>' . $e(mazurLocationPrice($offer, $t, $lang)) . '</strong></a></li>';
}

function mazurLocationSchema(string $slug, string $lang, string $title, string $description, array $offers, array $t): array
{
    $base = 'https://mazurestate.pl';
    $url = $base . mazurLocationPath($slug, $lang);
    $prefix = $base . ($lang === 'pl' ? '/' : '/' . $lang . '/');
    $list = [];
    foreach ($offers as $index => $offer) {
        $list[] = ['@type' => 'ListItem', 'position' => $index + 1, 'url' => $base . mazurLocationOfferPath($offer, $lang), 'name' => (string)$offer['title']];
    }
    $name = mazurLocationContent()[$slug]['text'][$lang]['name'];
    return ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'CollectionPage', '@id' => $url . '#webpage', 'url' => $url, 'name' => $title, 'description' => $description, 'inLanguage' => $lang,
            'isPartOf' => ['@id' => $base . '/#website'], 'provider' => ['@id' => $base . '/#business'],
            'about' => ['@type' => 'Place', 'name' => $name, 'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Warszawa', 'addressCountry' => 'PL']],
            'mainEntity' => ['@type' => 'ItemList', 'numberOfItems' => count($list), 'itemListElement' => $list]],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => $t['home'], 'item' => $prefix],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $t['category'], 'item' => $prefix . 'mieszkania/'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $name, 'item' => $url],
        ]],
    ]];
}

/**
 * The whole page. $template is the language's mieszkania/index.html: its <head> (analytics,
 * icons, styles) is reused so those stay in one place. $offers is null when the database failed.
 */
function mazurLocationRender(string $slug, string $lang, ?array $offers, string $template): string
{
    $e = 'mazurLocationEscape';
    $t = mazurLocationCopy($lang);
    $text = mazurLocationContent()[$slug]['text'][$lang];
    $district = mazurLocationContent()[$slug]['district'];
    $path = mazurLocationPath($slug, $lang);
    $prefix = $lang === 'pl' ? '/' : '/' . $lang . '/';
    $index = $offers !== null && count($offers) >= MAZUR_LOCATION_MIN_INDEX;
    $title = $text['title'] . ' | MazurEstate';
    $description = $text['title'] . '. ' . $t['meta'];

    $seo = "<!-- SEO START -->\n<title>" . $e($title) . "</title>\n"
        . '<meta name="description" content="' . $e($description) . "\">\n"
        . '<meta name="robots" content="' . ($index ? 'index,follow,max-image-preview:large' : 'noindex,follow') . "\">\n"
        . "<meta name=\"mazur-search-ssr\" content=\"1\">\n" // seo.js keeps server metadata when it sees this
        . '<link rel="canonical" href="https://mazurestate.pl' . $e($path) . "\">\n";
    if ($index) {
        foreach ([...MAZUR_LOCATION_LANGUAGES, 'x-default'] as $alternate) {
            $seo .= '<link rel="alternate" hreflang="' . $alternate . '" href="https://mazurestate.pl' . $e(mazurLocationPath($slug, $alternate === 'x-default' ? 'pl' : $alternate)) . "\">\n";
        }
    }
    $seo .= '<meta property="og:type" content="website"><meta property="og:site_name" content="MazurEstate"><meta property="og:title" content="' . $e($title)
        . '"><meta property="og:description" content="' . $e($description) . '"><meta property="og:url" content="https://mazurestate.pl' . $e($path) . "\">\n"
        . '<script type="application/ld+json">' . json_encode(mazurLocationSchema($slug, $lang, $text['title'], $description, $offers ?? [], $t),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n"
        . '<script src="../assets/js/language-routing.js?v=20261006-offer-translation"></script>' . "\n"
        . '<script src="../assets/js/seo-config.js"></script>' . "\n"
        . '<script src="../assets/js/seo.js?v=20261222-business-schema"></script>' . "\n<!-- SEO END -->";

    $end = stripos($template, '</head>');
    if ($end === false) throw new RuntimeException('Category template changed');
    $head = preg_replace('~<base\b[^>]*>~i', '', substr($template, 0, $end));
    $head = preg_replace_callback('~<!-- SEO START -->.*?<!-- SEO END -->~s', static fn(): string => $seo, (string)$head, 1, $count);
    if ($head === null || $count !== 1) throw new RuntimeException('Category SEO template changed');
    // Relative links and the language menu resolve against the page's own folder.
    $head = preg_replace('~<head>~i', '<head><base href="' . $e(mazurLocationPath($slug, 'pl')) . '">', $head, 1);
    $head .= '<link rel="stylesheet" href="../assets/css/site-chrome.css?v=20261002-logo"><link rel="stylesheet" href="../assets/css/location-pages.css?v=20261222">';

    $resultsUrl = $prefix . 'wyniki-wyszukiwania/?' . http_build_query(mazurLocationSearch($district));
    $phone = 'tel:+48503937749';
    $body = '<header class="site-header"><div class="shell header-bar"><a href="' . $prefix . '"><img class="logo" src="../assets/images/mazur-estate-logo-transparent.png" alt="MazurEstate"></a></div></header><main>'
        . '<section class="hero location-hero"><div class="shell hero-card"><img class="hero-image" src="../assets/images/category-apartments.webp" alt="" fetchpriority="high">'
        . '<a class="back-link" href="' . $prefix . 'mieszkania/">← ' . $e($t['category']) . '</a><div class="hero-copy"><p class="eyebrow">Warszawa · ' . $e($text['name']) . '</p>'
        . '<h1>' . $e($text['title']) . '</h1><p class="lead">' . $e($text['lead']) . '</p><div class="location-actions"><a class="button button-light" href="' . $e($path) . '#oferty">' . $e($t['seeOffers'])
        . '</a><a class="button location-call" href="' . $phone . '">' . $e($t['call']) . '</a></div></div></div></section>';

    if ($offers) {
        $stats = mazurLocationStats($offers);
        $tiles = [[$t['count'], (string)$stats['count']]];
        if ($stats['priceFrom'] > 0) {
            $tiles[] = [$t['from'], mazurLocationNumber($stats['priceFrom'], $lang) . "\u{00A0}PLN"];
            $tiles[] = [$t['unit'], mazurLocationNumber($stats['unit'], $lang) . "\u{00A0}PLN"];
            $tiles[] = [$t['area'], mazurLocationNumber($stats['area'], $lang) . "\u{00A0}m²"];
        }
        $body .= '<section class="location-stats shell"><dl>';
        foreach ($tiles as [$label, $value]) $body .= '<div><dt>' . $e($label) . '</dt><dd>' . $e($value) . '</dd></div>';
        $body .= '</dl><p>' . $e($t['statsNote']) . '</p></section>';
    }

    $body .= '<section class="category-offers" id="oferty"><div class="shell"><div class="category-offers-head"><div><p class="eyebrow">' . $e($t['offersEyebrow']) . '</p><h2>' . $e($t['newest']) . '</h2></div></div>';
    if (!$offers) {
        $body .= '<p class="category-offers-note">' . $e($offers === null ? $t['error'] : $t['empty']) . '</p>';
    } else {
        $body .= '<div class="category-offers-grid">';
        foreach (array_slice($offers, 0, MAZUR_LOCATION_CARDS) as $offer) $body .= mazurLocationCard($offer, $t, $lang);
        $body .= '</div>';
        $rows = array_map(static fn(array $offer): string => mazurLocationRow($offer, $t, $lang), array_slice($offers, MAZUR_LOCATION_CARDS));
        if ($rows) {
            $body .= '<h3 class="location-more">' . $e($t['more']) . '</h3><ul class="location-rows">' . implode('', array_slice($rows, 0, MAZUR_LOCATION_LIST_OPEN)) . '</ul>';
            $rest = array_slice($rows, MAZUR_LOCATION_LIST_OPEN);
            if ($rest) $body .= '<details class="location-rest"><summary>' . $e($t['rest']) . ' (' . count($rest) . ')</summary><ul class="location-rows">' . implode('', $rest) . '</ul></details>';
        }
        $body .= '<a class="button button-primary category-offers-all" href="' . $e($resultsUrl) . '">' . $e($t['search']) . '</a>';
    }
    $body .= '</div></section>';

    $body .= '<section class="content location-about"><div class="shell"><p class="eyebrow">' . $e($t['aboutEyebrow']) . '</p><div class="location-texts">';
    foreach (['area' => 'areaTitle', 'transport' => 'transportTitle', 'check' => 'checkTitle'] as $key => $heading) {
        $body .= '<article><h2>' . $e($t[$heading]) . '</h2><p>' . $e($text[$key]) . '</p></article>';
    }
    $body .= '</div><nav class="location-others" aria-labelledby="location-others-title"><p class="eyebrow">' . $e($t['othersEyebrow']) . '</p><h2 id="location-others-title">' . $e($t['othersTitle']) . '</h2><ul class="location-links">';
    foreach (mazurLocationContent() as $other => $entry) {
        if ($other !== $slug) $body .= '<li><a href="' . $e(mazurLocationPath($other, $lang)) . '">' . $e($entry['text'][$lang]['name']) . '</a></li>';
    }
    $body .= '</ul></nav><div class="contact-strip"><div><h2>' . $e($t['contactTitle']) . '</h2><p>' . $e($t['contactText']) . '</p></div><a class="button button-light" href="' . $phone . '">+48 503 937 749</a></div></div></section></main>'
        . '<footer class="footer"><div class="shell footer-row"><span>© 2026 MazurEstate</span><span>Warszawa · info@mazurestate.pl</span></div></footer>'
        . '<script src="../assets/js/location-page.js?v=20261222"></script><script src="../assets/js/site-chrome.js?v=20261002-layout"></script><script src="../assets/js/cookie-consent.js?v=ga4-20260928"></script>';
    return $head . '</head><body>' . $body . '</body></html>';
}

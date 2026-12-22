<?php
declare(strict_types=1);

// Offer list for the search page (api/offers.php). Filtering, sorting and paging run here so the
// browser downloads one page of results instead of the whole catalogue. Items have the
// same shape as mls-test.php, which stays untouched for the featured-offers panel.
// The rules mirror wyniki-wyszukiwania/script.js (its fallback still uses them).
require_once __DIR__ . '/portal-visibility.php';
require_once __DIR__ . '/offer-source.php';
require_once __DIR__ . '/offer-translation-read.php';
require_once __DIR__ . '/offer-price.php';

const MAZUR_OFFER_LIST_TYPES = ['mieszkania', 'domy', 'dzialki', 'lokale'];
const MAZUR_OFFER_LIST_SORTS = ['newest', 'oldest', 'price-asc', 'price-desc', 'area-asc', 'area-desc'];
const MAZUR_OFFER_LIST_PER_PAGE = [5, 10, 20, 50];

/** Every visible offer, in the catalogue order (EstiCRM first, newest export first). */
function mazurOfferListItems(PDO $db, string $language): array
{
    [$hiddenIds, $hiddenProperties] = portalHiddenSets($db);
    $prices = portalPriceOverrides($db);
    $translatedTitles = mazurTranslationTitles($db, $language);
    $hasSource = portalOffersHaveSource($db);
    $rows = $db->query($hasSource
        ? "SELECT source, source_id, source_export_at, fields_json, images_json FROM mls_offers WHERE publishable = 1 ORDER BY (source = 'esticrm') DESC, source_export_at DESC, source_id DESC"
        : "SELECT 'mls' AS source, source_id, source_export_at, fields_json, images_json FROM mls_offers WHERE publishable = 1 ORDER BY source_export_at DESC, source_id DESC"
    );
    $offers = [];
    $seenProperties = [];
    foreach ($rows as $row) {
        $fields = json_decode($row['fields_json'], true, 512, JSON_THROW_ON_ERROR);
        if (portalIsHidden($hiddenIds, $hiddenProperties, (string)$row['source'], (string)$row['source_id'], $fields)) continue;
        $companyId = trim((string)($fields['companyId'] ?? ''));
        $number = trim((string)($fields['number'] ?? ''));
        $propertyKey = $companyId !== '' && $number !== '' ? $companyId . ':' . $number : '';
        if ($propertyKey !== '' && isset($seenProperties[$propertyKey])) continue;
        if ($propertyKey !== '') $seenProperties[$propertyKey] = true;
        $offers[] = mazurOfferListItem($row, $fields, $prices, $translatedTitles, $language);
    }
    return $offers;
}

function mazurOfferListItem(array $row, array $fields, array $prices, array $translatedTitles, string $language): array
{
    $images = json_decode($row['images_json'], true, 512, JSON_THROW_ON_ERROR);
    $images = array_values(array_filter(is_array($images) ? $images : [], static fn($name): bool => is_string($name)));
    $city = trim((string)(($fields['locationExportCityName'] ?? '') ?: ($fields['locationCityName'] ?? '')));
    $district = trim((string)(($fields['locationExportPrecinctName'] ?? '') ?: ($fields['locationPrecinctName'] ?? '')));
    $type = trim((string)($fields['typeName'] ?? 'Nieruchomość'));
    $title = trim((string)($fields['portalTitle'] ?? ''));
    if ($title === '') $title = $type . ($city !== '' ? ' — ' . $city : '');
    $titleKey = $row['source'] . ':' . $row['source_id'];
    return [
        'id' => portalPublicOfferId((string)$row['source'], (string)$row['source_id']),
        'number' => (string)($fields['numberExport'] ?? $fields['number'] ?? ''),
        'title' => $translatedTitles[$titleKey] ?? $title,
        'titleLanguage' => isset($translatedTitles[$titleKey]) ? $language : 'pl',
        'type' => $type,
        'transaction' => match ((string)($fields['transaction'] ?? '')) {
            '131' => 'sprzedaż',
            '132' => 'wynajem',
            default => '',
        },
        'city' => $city,
        'district' => $district,
        'price' => portalOfferPrice($fields, $prices, (string)$row['source'], (string)$row['source_id']),
        'currency' => ((string)($fields['priceCurrency'] ?? '')) === '2' ? 'PLN' : '',
        'area' => (float)($fields['areaTotal'] ?? 0),
        'plotArea' => (float)($fields['areaPlot'] ?? 0),
        'rooms' => (int)($fields['apartmentRoomNumber'] ?? 0),
        'floor' => (string)($fields['apartmentFloor'] ?? ''),
        'exportedAt' => (string)$row['source_export_at'],
        'imageCount' => count($images),
        'images' => array_map(static fn(string $name): string => portalImageUrl($name), array_slice($images, 0, 5)),
    ];
}

/** Same buckets as categoryFor() in wyniki-wyszukiwania/script.js. */
function mazurOfferListCategory(string $type): ?string
{
    $name = trim(mb_strtolower($type, 'UTF-8'));
    if (str_starts_with($name, 'działka') || str_contains($name, 'grunt')) return 'dzialki';
    if (str_starts_with($name, 'mieszkanie') || str_starts_with($name, 'apartament')) return 'mieszkania';
    if (str_starts_with($name, 'dom')) return 'domy';
    if (preg_match('/lokal|komerc|biuro|magazyn|hala|obiekt/u', $name)) return 'lokale';
    return null;
}

/** Lower case without Polish diacritics, as normalizeLocation() in the browser. */
function mazurOfferListNormalize(string $value): string
{
    $value = trim(mb_strtolower($value, 'UTF-8'));
    $value = str_replace('ł', 'l', $value);
    if (class_exists('Normalizer')) {
        $value = (string)Normalizer::normalize($value, Normalizer::FORM_D);
        return (string)preg_replace('/\p{Mn}+/u', '', $value);
    }
    return strtr($value, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);
}

/** numericValue() from the browser: digits only, or a decimal with a comma or dot. */
function mazurOfferListNumber(mixed $value, bool $decimal = false): float
{
    $text = is_scalar($value) ? (string)$value : '';
    if ($decimal) {
        $text = str_replace(',', '.', preg_replace('/\s/u', '', $text) ?? '');
        $text = preg_replace('/[^\d.]/', '', $text) ?? '';
        return is_numeric($text) ? (float)$text : 0.0;
    }
    $digits = preg_replace('/\D/', '', $text) ?? '';
    return $digits === '' ? 0.0 : (float)$digits;
}

/** Reads the search page's URL parameters into a validated query. */
function mazurOfferListQuery(array $get): array
{
    $text = static fn(string $key): string => is_string($get[$key] ?? null) ? $get[$key] : '';
    $type = in_array($text('type'), MAZUR_OFFER_LIST_TYPES, true) ? $text('type') : 'mieszkania';
    $rooms = array_values(array_unique(array_map('intval', array_filter(explode(',', $text('rooms')), static fn(string $v): bool => (bool)preg_match('/^[1-6]$/D', $v)))));
    $page = preg_match('/^[1-9][0-9]{0,4}$/D', $text('page')) ? (int)$text('page') : 1;
    $perPage = (int)$text('perPage');
    return [
        'type' => $type,
        'transaction' => $text('transaction') === 'wynajem' ? 'wynajem' : 'sprzedaz',
        'location' => mb_substr($text('location'), 0, 120, 'UTF-8'),
        'priceMin' => mazurOfferListNumber($text('priceMin')),
        'priceMax' => mazurOfferListNumber($text('priceMax') ?: $text('price')) ?: INF,
        'areaMin' => mazurOfferListNumber($text('areaMin') ?: $text('area'), true),
        'areaMax' => mazurOfferListNumber($text('areaMax'), true) ?: INF,
        'rooms' => $rooms,
        'floor' => preg_match('/^[0-4]$/D', $text('floor')) ? $text('floor') : '',
        'unitMin' => mazurOfferListNumber($text('unitMin')),
        'unitMax' => mazurOfferListNumber($text('unitMax')) ?: INF,
        'plotMin' => mazurOfferListNumber($text('plotMin')),
        'plotMax' => mazurOfferListNumber($text('plotMax')) ?: INF,
        'photos' => $text('photos') === '1',
        'sort' => in_array($text('sort'), MAZUR_OFFER_LIST_SORTS, true) ? $text('sort') : 'newest',
        'page' => $page,
        'perPage' => in_array($perPage, MAZUR_OFFER_LIST_PER_PAGE, true) ? $perPage : 10,
    ];
}

function mazurOfferListMatches(array $item, array $query): bool
{
    if (mazurOfferListCategory((string)$item['type']) !== $query['type']) return false;
    if (($item['transaction'] === 'wynajem' ? 'wynajem' : 'sprzedaz') !== $query['transaction']) return false;
    $location = implode(', ', array_filter([(string)$item['city'], (string)$item['district']], static fn(string $v): bool => $v !== ''));
    if ($query['location'] !== '' && !str_contains(mazurOfferListNormalize($location), mazurOfferListNormalize($query['location']))) return false;
    $price = (float)$item['price'];
    $area = (float)$item['area'];
    if ($price < $query['priceMin'] || $price > $query['priceMax']) return false;
    if ($area < $query['areaMin'] || $area > $query['areaMax']) return false;
    if ($query['type'] === 'mieszkania' && $query['rooms']) {
        $rooms = (int)$item['rooms'];
        $roomMatch = false;
        foreach ($query['rooms'] as $count) $roomMatch = $roomMatch || ($count === 6 ? $rooms >= 6 : $rooms === $count);
        if (!$roomMatch) return false;
    }
    if ($query['type'] === 'mieszkania' && $query['floor'] !== '') {
        $floorRaw = mb_strtolower((string)$item['floor'], 'UTF-8');
        $floor = preg_match('/parter|ground/u', $floorRaw) ? 0 : (preg_match('/^\d+$/D', $floorRaw) ? (int)$floorRaw : null);
        if ($floor === null) return false;
        if ($query['floor'] === '4' ? $floor < 4 : $floor !== (int)$query['floor']) return false;
    }
    if ($query['unitMin'] > 0 && !($area > 0 && $price / $area >= $query['unitMin'])) return false;
    if (is_finite($query['unitMax']) && !($area > 0 && $price / $area <= $query['unitMax'])) return false;
    if ($query['type'] === 'dzialki' && ((float)$item['plotArea'] < $query['plotMin'] || (float)$item['plotArea'] > $query['plotMax'])) return false;
    if ($query['photos'] && !$item['images']) return false;
    return true;
}

/** Filters, sorts (stable, like Array.prototype.sort) and returns one page. */
function mazurOfferListSelect(array $items, array $query): array
{
    $matches = array_values(array_filter($items, static fn(array $item): bool => mazurOfferListMatches($item, $query)));
    $time = static fn(array $item): int => strtotime((string)$item['exportedAt'] . ' UTC') ?: 0;
    $compare = match ($query['sort']) {
        'price-asc' => static fn(array $a, array $b): int => $a['price'] <=> $b['price'],
        'price-desc' => static fn(array $a, array $b): int => $b['price'] <=> $a['price'],
        'area-asc' => static fn(array $a, array $b): int => $a['area'] <=> $b['area'],
        'area-desc' => static fn(array $a, array $b): int => $b['area'] <=> $a['area'],
        'oldest' => static fn(array $a, array $b): int => $time($a) <=> $time($b),
        default => static fn(array $a, array $b): int => $time($b) <=> $time($a),
    };
    usort($matches, $compare); // PHP 8 sorting is stable.
    $count = count($matches);
    $pages = (int)ceil($count / $query['perPage']);
    $page = $pages > 0 ? min($query['page'], $pages) : 1;
    return [
        'count' => $count,
        'page' => $page,
        'pages' => $pages,
        'perPage' => $query['perPage'],
        'offers' => array_slice($matches, ($page - 1) * $query['perPage'], $query['perPage']),
    ];
}

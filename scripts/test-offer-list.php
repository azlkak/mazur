<?php
declare(strict_types=1);
// Filtering, sorting and paging for api/offers.php. No database needed.
require_once __DIR__ . '/../server/mls/public/api/offer-list.php';

function expectList(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function listItem(string $id, array $fields = []): array
{
    return $fields + ['id' => $id, 'number' => '', 'title' => "Oferta $id", 'titleLanguage' => 'pl', 'type' => 'Mieszkanie',
        'transaction' => 'sprzedaż', 'city' => 'Warszawa', 'district' => '', 'price' => 500000.0, 'currency' => 'PLN',
        'area' => 50.0, 'plotArea' => 0.0, 'rooms' => 2, 'floor' => '1', 'exportedAt' => '2026-12-01 10:00:00',
        'imageCount' => 1, 'images' => ['https://example.test/a.jpg']];
}
$ids = static fn(array $result): array => array_column($result['offers'], 'id');
$select = static fn(array $items, array $get): array => mazurOfferListSelect($items, mazurOfferListQuery($get));

$items = [
    listItem('a', ['district' => 'Mokotów', 'price' => 900000.0, 'area' => 60.0, 'rooms' => 3, 'floor' => 'parter', 'exportedAt' => '2026-12-05 10:00:00']),
    listItem('b', ['city' => 'Łódź', 'price' => 300000.0, 'area' => 40.0, 'rooms' => 1, 'floor' => '5', 'images' => [], 'imageCount' => 0]),
    listItem('c', ['transaction' => 'wynajem', 'price' => 4000.0]),
    listItem('d', ['type' => 'Dom wolnostojący', 'price' => 1500000.0, 'area' => 150.0]),
    listItem('e', ['type' => 'Działka budowlana', 'plotArea' => 1200.0, 'price' => 400000.0, 'area' => 1200.0]),
    listItem('f', ['type' => 'Lokal użytkowy', 'transaction' => 'wynajem', 'price' => 8000.0]),
    listItem('g', ['type' => 'Apartament', 'rooms' => 7, 'price' => 2500000.0, 'area' => 120.5, 'exportedAt' => '2026-11-01 10:00:00']),
    listItem('h', ['type' => 'Garaż']),
];
for ($i = 0; $i < 23; $i++) $items[] = listItem("p$i", ['exportedAt' => sprintf('2026-10-%02d 10:00:00', $i + 1), 'price' => 100000.0 + $i]);

expectList($ids($select($items, ['type' => 'domy', 'transaction' => 'sprzedaz'])) === ['d'], 'Category from the property type');
expectList($ids($select($items, ['type' => 'dzialki'])) === ['e'] && $ids($select($items, ['type' => 'lokale', 'transaction' => 'wynajem'])) === ['f'], 'Plots and commercial; unknown types excluded');
expectList($ids($select($items, ['type' => 'mieszkania', 'transaction' => 'wynajem'])) === ['c'], 'Transaction filter');
expectList($ids($select($items, ['location' => 'mokotow'])) === ['a'] && $ids($select($items, ['location' => 'LODZ'])) === ['b'], 'Location ignores case and Polish letters');
expectList($ids($select($items, ['priceMin' => '800 000', 'priceMax' => '1000000'])) === ['a'], 'Price range with spaces');
expectList($ids($select($items, ['areaMin' => '120,5'])) === ['g'] && $ids($select($items, ['area' => '55'])) === ['a', 'g'], 'Decimal area and legacy area parameter');
expectList($ids($select($items, ['rooms' => '3,6'])) === ['a', 'g'], 'Rooms with 6 meaning 6 or more');
expectList($ids($select($items, ['floor' => '0'])) === ['a'] && $ids($select($items, ['floor' => '4'])) === ['b'], 'Ground floor and 4 or higher');
expectList($ids($select($items, ['unitMin' => '15000'])) === ['a', 'g'], 'Price per m²');
expectList($ids($select($items, ['type' => 'dzialki', 'plotMin' => '1500'])) === [], 'Plot area for plots');
expectList(!in_array('b', $ids($select($items, ['photos' => '1', 'perPage' => '50'])), true), 'Photos only');
$page = $select($items, ['perPage' => '10', 'page' => '2']);
expectList($page['count'] === 26 && $page['pages'] === 3 && $page['page'] === 2 && count($page['offers']) === 10, 'Paging counts');
expectList($ids($select($items, []))[0] === 'a' && $ids($select($items, ['sort' => 'oldest']))[0] === 'p0', 'Newest and oldest by export date');
expectList($ids($select($items, ['sort' => 'price-desc']))[0] === 'g' && $ids($select($items, ['sort' => 'price-asc']))[0] === 'p0', 'Price sort');
expectList($select($items, ['page' => '99'])['page'] === 3 && $select($items, ['page' => '-1', 'perPage' => '7'])['perPage'] === 10, 'Out-of-range page clamped, unknown page size reset');
$same = array_map(static fn(int $i): array => listItem("s$i"), range(1, 5));
expectList($ids($select($same, ['sort' => 'price-asc'])) === ['s1', 's2', 's3', 's4', 's5'], 'Stable sort keeps catalogue order for ties');
expectList($select([], [])['pages'] === 0 && $select([], [])['offers'] === [], 'Empty result');

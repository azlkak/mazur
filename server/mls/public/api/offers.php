<?php
declare(strict_types=1);
// Search results: one filtered, sorted page. Parameters are the search page's
// own URL parameters plus sort, page and perPage. mls-test.php keeps the full list.
require_once __DIR__ . '/offer-list.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=60');
header('X-Content-Type-Options: nosniff');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (in_array($origin, ['https://mazurestate.pl', 'https://www.mazurestate.pl', 'https://azlkak.github.io'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

try {
    $language = mazurTranslationLanguage($_GET['lang'] ?? 'pl');
    $config = require dirname(__DIR__, 2) . '/mls/config.php';
    $db = new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]);
    $result = mazurOfferListSelect(mazurOfferListItems($db, $language), mazurOfferListQuery($_GET));
    echo json_encode(['demo' => false] + $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    error_log('Mazur offer list unavailable: ' . get_class($error));
    http_response_code(500);
    header('Cache-Control: no-store');
    echo '{"error":"Nie udało się pobrać ofert"}';
}

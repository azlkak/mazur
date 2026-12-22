<?php
declare(strict_types=1);

// Serves /mieszkania-na-sprzedaz-<slug>/ and its /en|uk|ru/ copies (see public/.htaccess).
require_once __DIR__ . '/../api/location-pages.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($requestPath)
    || !preg_match('~^/(?:(en|uk|ru)/)?' . MAZUR_LOCATION_ROUTE . '([a-z-]+?)(/(?:index\.html)?)?$~D', $requestPath, $match)
    || !isset(mazurLocationContent()[$match[2]])) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    exit('Not found');
}
$lang = $match[1] ?: 'pl';
$slug = $match[2];
$query = $_GET;
$oldLang = $query['lang'] ?? null;
$targetLang = is_string($oldLang) && in_array($oldLang, MAZUR_LOCATION_LANGUAGES, true) ? $oldLang : $lang;
if ($targetLang !== $lang || isset($query['lang']) || ($match[3] ?? '') !== '/') {
    unset($query['lang']);
    header('Location: ' . mazurLocationPath($slug, $targetLang) . ($query ? '?' . http_build_query($query) : ''), true, 301);
    exit;
}

$template = file_get_contents(__DIR__ . '/../' . ($lang === 'pl' ? '' : $lang . '/') . 'mieszkania/index.html');
if ($template === false) {
    http_response_code(503);
    header('X-Robots-Tag: noindex');
    exit('Page template unavailable');
}
$offers = null;
try {
    $cacheKey = 'mazur-location-v1-' . $lang . '-' . $slug;
    $cached = function_exists('apcu_fetch') ? apcu_fetch($cacheKey) : false;
    $offers = is_array($cached) ? $cached
        : mazurLocationSelect(mazurOfferListItems(mazurSeoDb(), $lang), mazurLocationContent()[$slug]['district']);
    if (!is_array($cached) && function_exists('apcu_store')) apcu_store($cacheKey, $offers, 300);
} catch (Throwable $error) {
    error_log('Mazur location page offers unavailable: ' . get_class($error));
}
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if ($offers === null) {
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store');
} else {
    header('Cache-Control: public, max-age=60, must-revalidate');
}
echo mazurLocationRender($slug, $lang, $offers, $template);

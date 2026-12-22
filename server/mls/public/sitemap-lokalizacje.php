<?php
declare(strict_types=1);
// Location pages with enough current offers to be indexed.
require_once __DIR__ . '/api/location-pages.php';

try {
    $items = mazurOfferListItems(mazurSeoDb(), 'pl');
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
    foreach (mazurLocationContent() as $slug => $entry) {
        if (count(mazurLocationSelect($items, $entry['district'])) < MAZUR_LOCATION_MIN_INDEX) continue;
        foreach (MAZUR_LOCATION_LANGUAGES as $lang) {
            $xml .= '<url><loc>https://mazurestate.pl' . mazurLocationPath($slug, $lang) . '</loc>';
            foreach ([...MAZUR_LOCATION_LANGUAGES, 'x-default'] as $alternate) {
                $xml .= '<xhtml:link rel="alternate" hreflang="' . $alternate . '" href="https://mazurestate.pl' . mazurLocationPath($slug, $alternate === 'x-default' ? 'pl' : $alternate) . '"/>';
            }
            $xml .= "</url>\n";
        }
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo $xml . '</urlset>';
} catch (Throwable $error) {
    error_log('Mazur location sitemap unavailable: ' . get_class($error));
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('Retry-After: 300');
    echo 'Location sitemap temporarily unavailable';
}

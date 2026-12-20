<?php
declare(strict_types=1);
require_once __DIR__ . '/api/offer-seo-lib.php';
require_once __DIR__ . '/api/offer-translation-read.php';

function mazurSitemapOfferUrl(string $id, string $lang): string
{
    return 'https://mazurestate.pl/' . ($lang === 'pl' ? '' : $lang . '/') . 'oferta/?id=' . rawurlencode($id);
}

try {
    $xml = new XMLWriter();
    if (!$xml->openMemory()) throw new RuntimeException('Cannot open XML writer');
    $xml->startDocument('1.0', 'UTF-8');
    $xml->startElement('urlset');
    $xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
    $xml->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
    $db = mazurSeoDb();
    // Only offers with a published translation get language URLs; the rest stay Polish-only.
    $translated = [];
    foreach (['en', 'uk', 'ru'] as $lang) $translated[$lang] = mazurTranslationTitles($db, $lang);
    $count = 0;
    foreach (mazurSeoVisibleOfferUrls($db) as $item) {
        $languages = ['pl'];
        foreach ($translated as $lang => $titles) if (isset($titles[$item['key']])) $languages[] = $lang;
        $lastmod = '';
        if ($item['lastmod'] !== '') {
            $modified = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $item['lastmod'], new DateTimeZone('UTC'));
            if ($modified !== false) $lastmod = $modified->format('Y-m-d');
        }
        foreach ($languages as $lang) {
            $xml->startElement('url');
            $xml->writeElement('loc', mazurSitemapOfferUrl($item['id'], $lang));
            if ($lastmod !== '') $xml->writeElement('lastmod', $lastmod);
            if (count($languages) > 1) {
                foreach (array_merge($languages, ['x-default']) as $alternate) {
                    $xml->startElement('xhtml:link');
                    $xml->writeAttribute('rel', 'alternate');
                    $xml->writeAttribute('hreflang', $alternate);
                    $xml->writeAttribute('href', mazurSitemapOfferUrl($item['id'], $alternate === 'x-default' ? 'pl' : $alternate));
                    $xml->endElement();
                }
            }
            $xml->endElement();
            $count++;
            if ($count > 50000) throw new RuntimeException('Sitemap exceeds 50,000 URLs; split required');
        }
    }
    $xml->endElement();
    $xml->endDocument();
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');
    echo $xml->outputMemory();
} catch (Throwable $error) {
    error_log('Mazur offer sitemap unavailable: ' . get_class($error));
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('Retry-After: 300');
    echo 'Offer sitemap temporarily unavailable';
}

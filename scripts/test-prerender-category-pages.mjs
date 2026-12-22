import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { renderCategory, insertMarkup } from './prerender-category-pages.mjs';

const source = await readFile(new URL('../assets/js/property-page.js', import.meta.url), 'utf8');

test('renders each category in each language', () => {
  const cases = [['pl', 'domy', 'domy', 'Domy'], ['en', 'lokale', 'lokale-komercyjne', 'Commercial'], ['uk', 'dzialki', 'dzialki', 'Ділянка'], ['ru', 'mieszkania', 'mieszkania', 'Квартир']];
  for (const [lang, type, route, word] of cases) {
    const markup = renderCategory(source, { lang, type, route });
    assert.match(markup, /<h1>[^<]+<\/h1>/);
    assert.ok(markup.includes(word), `${lang}/${route} contains ${word}`);
    assert.ok(!markup.includes('<script'), 'no scripts in the markup');
  }
});

test('inserts markup and marks the language', () => {
  const html = '<html><body data-property-type="domy"><script src="x.js"></script></body></html>';
  const out = insertMarkup(html, '<main><h1>X</h1></main>', 'en');
  assert.equal(out, '<html><body data-property-type="domy" data-prerendered="en"><main><h1>X</h1></main><script src="x.js"></script></body></html>');
});

test('property-page.js keeps prerendered markup for the same language only', () => {
  assert.match(source, /if \(document\.body\.dataset\.prerendered !== lang\) document\.body\.innerHTML = /);
});

test('has the search and the offers section preset to the category', () => {
  for (const [lang, prefix] of [['pl', ''], ['en', '/en'], ['uk', '/uk'], ['ru', '/ru']]) {
    for (const [type, route, transaction] of [['domy', 'domy', 'sprzedaz'], ['dzialki', 'dzialki', 'sprzedaz'], ['mieszkania', 'mieszkania', 'sprzedaz'], ['lokale', 'lokale-komercyjne', 'wynajem']]) {
      const markup = renderCategory(source, { lang, type, route });
      assert.ok(markup.includes(`data-compact-search="${type}" data-transaction="${transaction}"`), `${lang}/${route} search`);
      assert.ok(markup.includes(`id="category-offers" data-type="${type}" data-transaction="${transaction}"`), `${lang}/${route} offers`);
      assert.ok(markup.includes(`href="${prefix}/wyniki-wyszukiwania/?type=${type}&transaction=${transaction}"`), `${lang}/${route} link to all offers`);
      assert.ok(!markup.includes('undefined'), `${lang}/${route} has every text`);
    }
  }
});

test('each category page loads the search with its own type', async () => {
  for (const [type, route] of [['domy', 'domy'], ['dzialki', 'dzialki'], ['mieszkania', 'mieszkania'], ['lokale', 'lokale-komercyjne']]) {
    for (const lang of ['', 'en/', 'uk/', 'ru/']) {
      const html = await readFile(new URL(`../${lang}${route}/index.html`, import.meta.url), 'utf8');
      assert.match(html, new RegExp(`compact-search\\.js[^>]*data-search-type="${type}"`), `${lang}${route}`);
      assert.match(html, /category-offers\.js/, `${lang}${route}`);
    }
  }
});

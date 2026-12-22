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

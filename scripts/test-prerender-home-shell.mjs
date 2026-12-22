import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { insertShell } from './prerender-home-shell.mjs';

const read = name => readFile(new URL(`../${name}`, import.meta.url), 'utf8');
const page = '<html><head><link rel="stylesheet" href="assets/css/fonts.css?v=1" data-inline></head><body id="top"><x-dc><helmet><style>h1{color:red}</style></helmet></x-dc></body></html>';

test('puts the shell first in body and its styles in head', () => {
  const out = insertShell(page, '<h1>$& X</h1>', href => { assert.equal(href, 'assets/css/fonts.css'); return '@font-face{src:url(../fonts/a.woff2)}'; });
  assert.ok(out.includes('<body id="top">\n<div id="home-shell"><h1>$& X</h1></div><x-dc>'));
  const head = out.slice(0, out.indexOf('</head>'));
  assert.ok(head.includes('url(/assets/fonts/a.woff2)') && head.includes('h1{color:red}'));
  assert.ok(!head.includes('data-inline'));
  assert.throws(() => insertShell(out, '', () => ''), /already/);
});

for (const file of ['index.html', 'en/index.html', 'uk/index.html', 'ru/index.html']) {
  test(`${file} keeps the first paint free of scripts and removes the shell`, async () => {
    const html = await read(file);
    const external = [...html.matchAll(/<script\b[^>]*\bsrc=[^>]*>/g)].map(match => match[0]);
    assert.ok(external.length && external.every(tag => /\bdefer\b/.test(tag)), 'all external scripts are deferred');
    assert.match(external.at(-1), /support\.js/, 'support.js runs after the translation scripts');
    assert.match(html, /getElementById\('home-shell'\)\?\.remove\(\)/);
    assert.match(html, /x-dc\{display:none!important\}/);
  });
}

test('page scripts leave the homepage template alone', async () => {
  for (const file of ['assets/js/enquiry.js', 'assets/js/featured-offers.js']) assert.match(await read(file), /closest\('x-dc'\)\) ?return/, file);
});

#!/usr/bin/env node
/*
 * Write the content of the category pages (/domy/, /dzialki/, /lokale-komercyjne/,
 * /mieszkania/ and their /en|uk|ru/ copies) into the built HTML.
 *
 * Usage: node scripts/prerender-category-pages.mjs /absolute/path/to/build/public
 *
 * assets/js/property-page.js builds these pages in the browser by replacing
 * <body>. Here the same script runs in a small sandbox (node:vm) with the page's
 * language and type, and its markup is placed in <body> before the scripts.
 * The body gets data-prerendered="<lang>", and property-page.js then keeps the
 * markup and only wires up the language menu. Search engines and other crawlers
 * get the text without running JavaScript.
 */
import { readFile, writeFile, stat } from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';

const ROUTES = ['domy', 'dzialki', 'lokale-komercyjne', 'mieszkania'];
const LANGS = ['pl', 'en', 'uk', 'ru'];

/** Runs property-page.js and returns the markup it would put in <body>. */
export function renderCategory(source, { lang, type, route }) {
  let markup = null;
  const body = { dataset: { propertyType: type }, set innerHTML(value) { markup = value; throw new Error('rendered'); } };
  const context = {
    window: { MAZUR_LANG: lang === 'pl' ? undefined : lang },
    location: { search: '', pathname: (lang === 'pl' ? '/' : `/${lang}/`) + route + '/' },
    URLSearchParams,
    document: { body, documentElement: {}, title: '' },
  };
  context.window.MAZUR_LANG ??= 'pl';
  try { vm.runInNewContext(source, context, { timeout: 1000 }); } catch (error) { if (markup === null) throw error; }
  if (!markup || !markup.includes('<h1>')) throw new Error(`No markup for ${lang}/${route}`);
  return markup;
}

export function insertMarkup(html, markup, lang) {
  const match = html.match(/<body data-property-type="([a-z]+)">/);
  if (!match) throw new Error('Category body tag not found');
  return html.replace(match[0], `<body data-property-type="${match[1]}" data-prerendered="${lang}">${markup}`);
}

async function main() {
  const root = path.resolve(process.argv[2] || '');
  if (!process.argv[2] || !(await stat(root).catch(() => null))?.isDirectory()) {
    console.error('Usage: node scripts/prerender-category-pages.mjs /absolute/path/to/build/public');
    process.exit(2);
  }
  const source = await readFile(path.join(root, 'assets/js/property-page.js'), 'utf8');
  let count = 0;
  for (const lang of LANGS) {
    for (const route of ROUTES) {
      const file = path.join(root, lang === 'pl' ? '' : lang, route, 'index.html');
      const html = await readFile(file, 'utf8');
      if (html.includes('data-prerendered=')) throw new Error(`${file} is already prerendered`);
      const type = html.match(/<body data-property-type="([a-z]+)">/)?.[1];
      if (!type) throw new Error(`${file}: no data-property-type`);
      await writeFile(file, insertMarkup(html, renderCategory(source, { lang, type, route }), lang));
      count++;
      console.log(`ok   /${lang === 'pl' ? '' : lang + '/'}${route}/`);
    }
  }
  console.log(`Prerendered ${count} category pages.`);
}

if (import.meta.url === `file://${process.argv[1]}`) await main();

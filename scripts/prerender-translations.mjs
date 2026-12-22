#!/usr/bin/env node
/*
 * Bake the English, Ukrainian and Russian translations into the static HTML of
 * the built site, so search engines and other crawlers get translated text
 * without running JavaScript.
 *
 * Usage: node scripts/prerender-translations.mjs /absolute/path/to/build/public
 *
 * How it works, for each /en|uk|ru/<page>/index.html in the build:
 *  1. Load the page in headless Chrome with every request outside the local
 *     server blocked, and record every text and attribute change the page's
 *     translation scripts make (original value -> final value).
 *  2. Apply those changes to an inert parse of the page's source and write the
 *     result back. The translation scripts still run in the browser; they
 *     simply find the text already translated.
 *  3. Load the rewritten page again and check that it throws no new script
 *     errors and that the visible text a visitor ends up with is the same as
 *     before (the only allowed difference: a string the page translates in one
 *     place is now translated in another place the scripts missed). A page that
 *     fails is restored and the run exits non-zero.
 *
 * Changes inside <head>, inside template expressions ({{ ... }}) and inside
 * offer content (loaded from the API) are left alone.
 */
import http from 'node:http';
import { readFile, readdir, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

const LANGS = ['en', 'uk', 'ru'];
// Offer and search pages are noindex templates filled from the API. Category pages
// are written in their own language by prerender-category-pages.mjs (run first);
// here the only changes would come from the shared header script, which must stay
// in JavaScript because property-page.js looks for its own header.
const SKIP = new Set(['oferta', 'wyniki-wyszukiwania', 'domy', 'dzialki', 'lokale-komercyjne', 'mieszkania']);
const SETTLE_MS = 4500; // translation scripts re-run at 1.5 s and 3 s
const ATTRS = ['aria-label', 'placeholder', 'title', 'alt', 'href'];
const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json',
  '.png': 'image/png', '.jpg': 'image/jpeg', '.webp': 'image/webp', '.svg': 'image/svg+xml', '.xml': 'application/xml' };

const root = path.resolve(process.argv[2] || '');
if (!process.argv[2] || !(await stat(root).catch(() => null))?.isDirectory()) {
  console.error('Usage: node scripts/prerender-translations.mjs /absolute/path/to/build/public');
  process.exit(2);
}

function startServer() {
  const server = http.createServer(async (req, res) => {
    try {
      let file = path.join(root, decodeURIComponent(new URL(req.url, 'http://x').pathname));
      if (!file.startsWith(root)) throw new Error('outside root');
      if ((await stat(file)).isDirectory()) file = path.join(file, 'index.html');
      const body = await readFile(file);
      res.writeHead(200, { 'Content-Type': TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream' });
      res.end(body);
    } catch {
      res.writeHead(404); res.end();
    }
  });
  return new Promise(resolve => server.listen(0, '127.0.0.1', () => resolve(server)));
}

// Runs in the page before any of its own scripts.
function installRecorder() {
  const textOriginal = new Map(); // text node -> its first value
  const attrOriginal = new Map(); // element -> Map(attr -> first value)
  const htmlOriginal = new Map(); // element whose children were replaced -> its first innerHTML
  const original = node => (textOriginal.has(node) ? textOriginal.get(node) : node.nodeValue);
  const serialize = nodes => {
    const holder = document.implementation.createHTMLDocument('').createElement('div');
    nodes.forEach(node => holder.appendChild(holder.ownerDocument.importNode(node, true)));
    return holder.innerHTML;
  };
  new MutationObserver(records => {
    for (const record of records) {
      if (record.type === 'characterData') {
        // Keep the first real value: a renderer may create a text node empty and fill it in later.
        if (!textOriginal.get(record.target)?.trim()) textOriginal.set(record.target, record.oldValue);
      } else if (record.type === 'attributes') {
        let attrs = attrOriginal.get(record.target);
        if (!attrs) attrOriginal.set(record.target, attrs = new Map());
        if (!attrs.has(record.attributeName)) attrs.set(record.attributeName, record.oldValue);
      } else if (record.removedNodes.length === 1 && record.addedNodes.length === 1
          && record.removedNodes[0].nodeType === 3 && record.addedNodes[0].nodeType === 3) {
        // element.textContent = '...' swaps one text node for another
        textOriginal.set(record.addedNodes[0], original(record.removedNodes[0]));
      } else if (record.removedNodes.length && record.addedNodes.length && !htmlOriginal.has(record.target)
          && record.target.nodeType === 1 && !record.previousSibling && !record.nextSibling) {
        // element.innerHTML = '...' replaces all of an element's children at once
        htmlOriginal.set(record.target, serialize(record.removedNodes));
      }
    }
  }).observe(document, { subtree: true, childList: true, characterData: true, characterDataOldValue: true,
    attributes: true, attributeOldValue: true });
  window.__mazurTranslationChanges = (attrNames) => {
    const skip = el => !el || el.closest('head,script,style,.featured-card,.offer-card,.description-reader');
    const text = [], attrs = [], html = [];
    for (const [el, before] of htmlOriginal) {
      if (!el.isConnected || skip(el) || el === document.body || !before.trim() || before.includes('{{')) continue;
      if (el.querySelector('.featured-card,.offer-card') || el.innerHTML === before) continue;
      const selector = [];
      for (let node = el; node && node !== document.body; node = node.parentElement) {
        const classes = [...node.classList].map(name => `.${CSS.escape(name)}`).join('');
        selector.unshift(node.id ? `#${CSS.escape(node.id)}` : `${node.localName}${classes}`);
      }
      html.push([`body > ${selector.join(' > ')}`, el.innerHTML, before]);
    }
    for (const [node, before] of textOriginal) {
      // Nodes the page later replaced still count: the homepage translates its
      // template first and then renders it into new nodes.
      if (skip(node.parentElement)) continue;
      if (before && before !== node.nodeValue && !before.includes('{{') && node.nodeValue.trim()) text.push([before, node.nodeValue]);
    }
    for (const [el, map] of attrOriginal) {
      if (!el.isConnected || skip(el)) continue;
      for (const [name, before] of map) {
        const after = el.getAttribute(name);
        if (attrNames.includes(name) && before && after && before !== after && !before.includes('{{')) attrs.push([name, before, after]);
      }
    }
    return { text, attrs, html };
  };
}

// Runs in the page: apply the recorded changes to an inert parse of the source.
function applyChanges({ source, text, attrs, html }) {
  const pick = pairs => {
    const seen = new Map(), conflicts = new Set();
    for (const [key, value] of pairs) {
      if (seen.has(key) && seen.get(key) !== value) conflicts.add(key);
      else seen.set(key, value);
    }
    conflicts.forEach(key => seen.delete(key));
    return { map: seen, conflicts: conflicts.size };
  };
  const texts = pick(text);
  const attrPairs = pick(attrs.map(([name, before, after]) => [`${name}\u0000${before}`, after]));
  const doc = new DOMParser().parseFromString(source, 'text/html');
  // Blocks rewritten with innerHTML, found by a selector that must match one element.
  const blocks = pick(html.map(([selector, after]) => [selector, after]));
  let changed = 0;
  for (const [selector, next] of blocks.map) {
    const found = doc.querySelectorAll(selector);
    if (found.length === 1) { found[0].innerHTML = next; changed++; }
  }
  const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    if (node.parentElement?.closest('script,style')) continue;
    const next = texts.map.get(node.nodeValue);
    if (next !== undefined) { node.nodeValue = next; changed++; }
  }
  for (const el of doc.body.querySelectorAll('*')) {
    for (const name of el.getAttributeNames()) {
      const next = attrPairs.map.get(`${name}\u0000${el.getAttribute(name)}`);
      if (next !== undefined) { el.setAttribute(name, next); changed++; }
    }
  }
  const doctype = source.match(/^\s*<!doctype[^>]*>/i)?.[0].trim() || '<!DOCTYPE html>';
  return { html: `${doctype}\n${doc.documentElement.outerHTML}\n`, changed, conflicts: texts.conflicts + attrPairs.conflicts + blocks.conflicts };
}

async function finalText(context, url) {
  const page = await context.newPage();
  const errors = new Set();
  page.on('pageerror', error => errors.add(error.message));
  await page.goto(url, { waitUntil: 'load' });
  await page.waitForTimeout(SETTLE_MS);
  const result = await page.evaluate(attrNames => ({
    visible: document.body.innerText.replace(/\s+/g, ' ').trim(),
    changes: window.__mazurTranslationChanges(attrNames),
  }), ATTRS);
  await page.close();
  return { ...result, errors };
}

const server = await startServer();
const origin = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ channel: process.env.PRERENDER_CHROME_CHANNEL || undefined });
const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, locale: 'en-US' });
await context.addInitScript(installRecorder);
await context.route('**/*', route => (route.request().url().startsWith(origin) ? route.continue() : route.abort()));

const words = value => value.replace(/<[^>]*>/g, ' ').split(/\s+/).filter(Boolean);
const count = list => list.reduce((map, word) => map.set(word, (map.get(word) || 0) + 1), new Map());
const minus = (a, b) => [...a].flatMap(([word, n]) => Array(Math.max(0, n - (b.get(word) || 0))).fill(word));

// The visible text must not change, except where a string the page already
// translates elsewhere is now translated in one more place.
function sameForVisitor(before, after, changes) {
  if (before.visible === after.visible) return true;
  const pairs = [...changes.text, ...changes.html.map(([, to, from]) => [from, to])];
  const sources = new Set(pairs.flatMap(([from]) => words(from)));
  const targets = new Set(pairs.flatMap(([, to]) => words(to)));
  const b = count(words(before.visible)), a = count(words(after.visible));
  return minus(b, a).every(word => sources.has(word)) && minus(a, b).every(word => targets.has(word));
}

async function prerender(lang, folder) {
  const file = path.join(root, lang, folder, 'index.html');
  if (!(await stat(file).catch(() => null))) return null;
  const url = `${origin}/${lang}/${folder ? `${folder}/` : ''}`;
  const source = await readFile(file, 'utf8');
  const before = await finalText(context, url);
  const scratch = await context.newPage();
  const result = await scratch.evaluate(applyChanges, { source, ...before.changes });
  await scratch.close();
  await writeFile(file, result.html);
  const after = await finalText(context, url);
  const newErrors = [...after.errors].filter(message => !before.errors.has(message));
  if (newErrors.length) {
    await writeFile(file, source);
    return [false, `FAIL ${url}: script errors after prerendering, page left as it was:\n  ${newErrors.join('\n  ')}`];
  }
  if (!sameForVisitor(before, after, before.changes)) {
    await writeFile(file, source); // keep the working page
    let i = 0; while (i < before.visible.length && before.visible[i] === after.visible[i]) i++;
    return [false, `FAIL ${url}: visible text changed after prerendering, page left as it was.\n`
      + `  before: …${before.visible.slice(Math.max(0, i - 60), i + 80)}…\n`
      + `  after:  …${after.visible.slice(Math.max(0, i - 60), i + 80)}…`];
  }
  const extra = before.visible === after.visible ? '' : ', also translated strings the scripts missed';
  return [true, `ok   ${url}: ${result.changed} values baked in${result.conflicts ? `, ${result.conflicts} ambiguous left to JS` : ''}${extra}`];
}

const jobs = [];
for (const lang of LANGS) {
  const entries = await readdir(path.join(root, lang), { withFileTypes: true }).catch(() => []);
  jobs.push([lang, ''], ...entries.filter(e => e.isDirectory() && !SKIP.has(e.name)).map(e => [lang, e.name]));
}
const results = [];
await Promise.all(Array.from({ length: Number(process.env.PRERENDER_CONCURRENCY || 4) }, async () => {
  while (jobs.length) {
    const result = await prerender(...jobs.shift());
    if (result) { results.push(result); (result[0] ? console.log : console.error)(result[1]); }
  }
}));
const failures = results.filter(([ok]) => !ok).length, pages = results.length;
await browser.close();
server.close();
console.log(`Prerendered ${pages - failures} of ${pages} translated pages.`);
process.exit(failures ? 1 : 0);

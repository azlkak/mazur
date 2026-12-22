#!/usr/bin/env node
/*
 * Put a static copy of the homepage header and hero into the built HTML, so the
 * first screen is painted before any JavaScript is downloaded.
 *
 * Usage: node scripts/prerender-home-shell.mjs /absolute/path/to/build/public
 *
 * The homepage is rendered in the browser by assets/js/support.js (React). For
 * /, /en/, /uk/ and /ru/ this script:
 *  1. loads the page in headless Chrome, with every request outside the local
 *     server blocked, and copies the rendered header and hero section,
 *  2. writes the copy into <div id="home-shell"> at the start of <body>, and
 *     puts the styles it needs (links marked data-inline and the template's own
 *     <style>) into <head>,
 *  3. loads the result again and checks that the copy matches the hero React
 *     renders and that it is gone once React has taken over.
 * componentDidMount in index.html removes the copy. Run this last, after
 * prerender-translations.mjs, so the copy is in the page's language.
 */
import http from 'node:http';
import { readFile, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';

const LANGS = ['pl', 'en', 'uk', 'ru'];
const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.webp': 'image/webp', '.png': 'image/png', '.woff2': 'font/woff2' };

/** Returns the page source with the shell and its styles added. */
export function insertShell(html, shell, readCss) {
  if (html.includes('id="home-shell"')) throw new Error('The page already has a home shell');
  let inlined = 0;
  let out = html.replace(/<link\b[^>]*\bdata-inline\b[^>]*>/g, tag => {
    const href = tag.match(/href="([^"?]+)/)[1];
    inlined++;
    // Styles move from assets/css/ into the page, so their relative addresses change.
    const css = readCss(href).replace(/url\((['"]?)\.\.\//g, 'url($1/assets/');
    return `<style>${css.trim()}</style>`;
  });
  if (!inlined) throw new Error('No stylesheet is marked data-inline');
  const styles = [...(out.match(/<helmet>([\s\S]*?)<\/helmet>/)?.[1] || '').matchAll(/<style>([\s\S]*?)<\/style>/g)].map(match => match[1].trim());
  if (!styles.length) throw new Error('Template styles not found');
  out = out.replace('</head>', () => `<style>${styles.join('\n')}</style>\n</head>`);
  const body = out.match(/<body id="top">/);
  if (!body) throw new Error('Homepage body tag not found');
  return out.replace(body[0], () => `${body[0]}\n<div id="home-shell">${shell}</div>`);
}

function startServer(root) {
  const server = http.createServer(async (req, res) => {
    try {
      let file = path.join(root, decodeURIComponent(new URL(req.url, 'http://x').pathname));
      if (!file.startsWith(root)) throw new Error('outside root');
      if ((await stat(file)).isDirectory()) file = path.join(file, 'index.html');
      const body = await readFile(file);
      res.writeHead(200, { 'Content-Type': TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream' });
      res.end(body);
    } catch { res.writeHead(404); res.end(); }
  });
  return new Promise(resolve => server.listen(0, '127.0.0.1', () => resolve(server)));
}

// Runs in the page: the rendered header and hero, without editor attributes.
function copyShell() {
  const root = document.querySelector('#dc-root #page-root').cloneNode(false);
  const main = document.createElement('main');
  root.append(document.querySelector('#dc-root #site-header').cloneNode(true), main);
  main.append(document.querySelector('#dc-root #hero-section').cloneNode(true));
  for (const el of [root, ...root.querySelectorAll('*')]) el.removeAttribute('data-dc-tpl');
  return root.outerHTML;
}

const text = value => value.replace(/\s+/g, ' ').trim();

async function main() {
  const root = path.resolve(process.argv[2] || '');
  if (!process.argv[2] || !(await stat(root).catch(() => null))?.isDirectory()) {
    console.error('Usage: node scripts/prerender-home-shell.mjs /absolute/path/to/build/public');
    process.exit(2);
  }
  const { chromium } = await import('playwright');
  const css = new Map();
  for (const name of ['fonts.css', 'responsive.css', 'cookie-consent.css']) css.set(`assets/css/${name}`, await readFile(path.join(root, 'assets/css', name), 'utf8'));
  const readCss = href => { if (!css.has(href)) throw new Error(`Unexpected inline stylesheet ${href}`); return css.get(href); };
  const server = await startServer(root);
  const origin = `http://127.0.0.1:${server.address().port}`;
  const browser = await chromium.launch({ channel: process.env.PRERENDER_CHROME_CHANNEL || undefined });
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await context.route('**/*', route => (route.request().url().startsWith(origin) ? route.continue() : route.abort()));

  // Loads the page and waits until React has rendered and the translation scripts have settled.
  const open = async url => {
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(url, { waitUntil: 'load' });
    await page.waitForSelector('#dc-root #hero-section', { timeout: 15000 });
    await page.waitForTimeout(3500);
    return { page, errors };
  };
  const heroText = page => page.evaluate(() => document.querySelector('#dc-root #hero-section').textContent);

  let failures = 0;
  await Promise.all(LANGS.map(async lang => {
    const file = path.join(root, lang === 'pl' ? '' : lang, 'index.html');
    const url = `${origin}/${lang === 'pl' ? '' : `${lang}/`}`;
    const source = await readFile(file, 'utf8');
    try {
      const before = await open(url);
      const shell = await before.page.evaluate(copyShell);
      if (/\{\{|<script/.test(shell)) throw new Error('the copy contains template code');
      await before.page.close();
      await writeFile(file, insertShell(source, shell, readCss));
      const after = await open(url);
      const shellText = await after.page.evaluate(markup => { const el = document.createElement('div'); el.innerHTML = markup; return el.querySelector('#hero-section').textContent; }, shell);
      const newErrors = after.errors.filter(message => !before.errors.includes(message));
      if (newErrors.length) throw new Error(`script errors: ${newErrors.join('; ')}`);
      if (await after.page.locator('#home-shell').count()) throw new Error('the copy is still there after React rendered');
      // A form built inside the template loses its listeners and its hidden attributes.
      if (await after.page.locator('#dc-root #contact-form form .mazur-contact__context[hidden]').count() !== 1) throw new Error('the contact form was not set up after React rendered');
      if (text(shellText) !== text(await heroText(after.page))) throw new Error('the copy differs from the rendered hero');
      await after.page.close();
      console.log(`ok   ${lang}: ${Math.round(shell.length / 1024)} KB shell`);
    } catch (error) {
      failures++;
      await writeFile(file, source); // keep the working page
      console.error(`FAIL ${lang}: ${error.message}`);
    }
  }));
  await browser.close();
  server.close();
  process.exit(failures ? 1 : 0);
}

if (import.meta.url === `file://${process.argv[1]}`) await main();

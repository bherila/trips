// Run against CI's production bundle and a disposable origin. No account or database required.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';

import { chromium } from 'playwright';

const trip = '01aaaaaaaaaaaaaaaaaaaaaaaa';
const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
const scripts = ['navbar', 'trips/main'].map((key) => `<script type="module" src="/build/${manifest[`resources/js/${key}.tsx`].file}"></script>`).join('');
const layout = (body) => `<!doctype html><html lang="en"><head><meta name="trips-page" content="1"><meta name="csrf-token" content="test">${scripts}</head><body>
  <div id="navbar" data-authenticated="true"></div><div id="sync" data-user="1" data-worker="/sw.js"></div>
  <div id="live">${body}</div></body></html>`;
let network = 'online';
const server = createServer((req, res) => {
  const url = req.url;
  const reply = (data, mime = 'text/html', status = 200) => {
    res.writeHead(status, { 'Content-Type': mime, 'Cache-Control': 'no-store' });
    res.end(data);
  };
  if (url === '/sw.js') return reply(readFileSync('resources/js/worker.js'), 'application/javascript');
  if (url === '/build/manifest.json') return reply(JSON.stringify(manifest), 'application/json');
  if (/^\/build\/assets\/[\w.-]+$/.test(url)) return reply(readFileSync('public' + url), url.endsWith('.js') ? 'application/javascript' : 'text/css');
  if (url === '/offline') return reply(layout('No copy'));
  if (network === 'portal') return reply('<html>Purchase Wi-Fi</html>');
  if (network === 'stalled') {
    res.writeHead(200);
    res.write('<html>');
    return;
  }
  if (url === '/offline/state') {
    if (network === 'expired') return reply('{"message":"Sign in"}', 'application/json', 401);
    return reply(JSON.stringify({ user: '1', csrf: 'test', trips: network === 'revoked' ? [] : [trip], current: [], build: '1' }), 'application/json');
  }
  if (url === '/trips') return reply(layout(`<div data-save-trip="${trip}"></div>`));
  if (url === '/trips/' + trip) return reply(layout(`My reservation<div data-save-trip="${trip}" data-files></div>`));
  return reply('Missing', 'text/plain', 404);
});

await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = 'http://127.0.0.1:' + server.address().port;
const browser = await chromium.launch();
try {
  const context = await browser.newContext({ baseURL: base });
  const page = await context.newPage();
  page.setDefaultTimeout(15_000);
  page.on('pageerror', (error) => console.error(error));
  await page.goto('/trips');
  await page.waitForFunction(() => !!navigator.serviceWorker.controller && !!localStorage.getItem('trips.kept'));
  await page.getByText('Download for offline use').click();
  await page.getByText('Available offline').waitFor();
  await page.goto('/trips/' + trip);
  await page.getByText('Travel documents').click();
  await page.locator('input[type=file]').setInputFiles({ name: 'pass.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') });
  await page.getByText('pass.pdf', { exact: true }).waitFor();
  await context.setOffline(true);
  await page.reload();
  await page.getByText('Available offline').waitFor();
  await page.getByText('Travel documents').click();
  await page.getByText('pass.pdf', { exact: true }).waitFor();
  // Inspect what the browser receives from the Open button without relying on a PDF viewer.
  await page.evaluate(() => {
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = function () {
      HTMLAnchorElement.prototype.click = click;
      window.openedFile = fetch(this.href).then(async (response) => [response.headers.get('content-type'), await response.text()]);
    };
  });
  await page.getByRole('button', { name: 'pass.pdf', exact: true }).click();
  await page.waitForFunction(() => !!window.openedFile);
  assert.deepEqual(await page.evaluate(() => window.openedFile), ['application/pdf', '%PDF-1.4']);
  network = 'portal';
  await context.setOffline(false);
  await page.reload();
  await page.getByText('You’re offline.').waitFor();
  assert.equal(await page.evaluate(() => navigator.onLine), true);
  const alert = page.waitForEvent('dialog');
  const click = page.getByRole('button', { name: 'Sign out' }).click();
  const dialog = await alert;
  assert.match(dialog.message(), /Could not confirm/);
  await dialog.accept();
  await click;
  network = 'stalled';
  await page.reload();
  await page.getByText('My reservation').waitFor();
  assert.ok(await page.evaluate(() => document.documentElement.dataset.keptAt));
  network = 'expired';
  await page.getByText('Retry connection').click();
  await page.getByText('You were signed out.').waitFor();
  network = 'online';
  await page.reload();
  await page.getByText('Sync now').waitFor();
  assert.equal(await page.evaluate(async () => (await (await caches.open('trips-documents')).keys()).length), 1);
  network = 'revoked';
  await page.getByText('Sync now').click();
  await page.waitForFunction(async (path) => {
    const pages = await caches.open('trips-pages');
    const files = await caches.open('trips-documents');
    return !(await pages.match(path)) && (await files.keys()).length === 0;
  }, '/trips/' + trip);
  await page.getByText('pass.pdf', { exact: true }).waitFor({ state: 'detached' });
} finally {
  await browser.close();
  server.closeAllConnections();
  server.close();
}

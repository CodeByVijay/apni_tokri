/**
 * Map initialization with production Maps key + local delivery-location.js overlay.
 * Env: AT_MAP_BASE (default https://veggietokri.com)
 */
import { createRequire } from 'node:module';
import { readFileSync } from 'fs';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';

const require = createRequire(join(dirname(fileURLToPath(import.meta.url)), '../storage/acceptance-tools/package.json'));
const { chromium } = require('playwright');

const __dirname = dirname(fileURLToPath(import.meta.url));
const root = join(__dirname, '..');
const localJs = readFileSync(join(root, 'assets/js/delivery-location.js'), 'utf8');
const base = (process.env.AT_MAP_BASE || 'https://veggietokri.com').replace(/\/$/, '');

let pass = 0;
let fail = 0;
function ok(c, m) {
  if (c) {
    pass += 1;
    console.log(`OK: ${m}`);
  } else {
    fail += 1;
    console.log(`FAIL: ${m}`);
  }
}

const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext({ viewport: { width: 390, height: 900 } });
const page = await ctx.newPage();

await page.addInitScript(() => {
  navigator.geolocation.getCurrentPosition = (ok) => {
    setTimeout(() => {
      ok({
        coords: { latitude: 22.7202, longitude: 75.8585, accuracy: 25 },
        timestamp: Date.now(),
      });
    }, 30);
  };
  navigator.geolocation.watchPosition = (ok) => {
    const id = 1;
    setTimeout(() => {
      ok({
        coords: { latitude: 22.7202, longitude: 75.8585, accuracy: 25 },
        timestamp: Date.now(),
      });
    }, 80);
    return id;
  };
  navigator.geolocation.clearWatch = () => {};
});

await page.route('**/assets/js/delivery-location.js*', (route) => {
  route.fulfill({ status: 200, contentType: 'application/javascript', body: localJs });
});

await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.evaluate(() => {
  try {
    sessionStorage.setItem('at_dl_auto_dismissed', '1');
  } catch (e) {
    /* ignore */
  }
  document.querySelector('[data-at-open-modal="#at-delivery-modal"]')?.click();
});
await page.locator('#at-delivery-modal.is-open').waitFor({ timeout: 20000 });
await page.locator('[data-at-dl-map]').click();
await page.locator('.at-dl__step.is-active[data-at-dl-step="map"]').waitFor({ timeout: 15000 });

await page.waitForTimeout(5000);
const state = await page.evaluate(() => {
  const formStep = document.querySelector('.at-dl__step.is-active[data-at-dl-step="form"]');
  const mapStep = document.querySelector('.at-dl__step.is-active[data-at-dl-step="map"]');
  const err = document.querySelector('[data-at-dl-map-el] .gm-err-container');
  const mapEl = document.querySelector('[data-at-dl-map-el]');
  const hasCanvas = mapEl ? mapEl.querySelector('.gm-style') !== null : false;
  return {
    onForm: !!formStep,
    onMap: !!mapStep,
    gmErr: !!err,
    hasCanvas,
    point: document.querySelector('[data-at-dl-mappoint]')?.textContent || '',
  };
});

ok(!state.onForm, 'map step did not fall back to manual form');
ok(state.onMap, 'map step remains active');
ok(!state.gmErr, 'no Google Maps gm-err-container');
ok(state.hasCanvas, 'interactive Google Map canvas rendered');
ok(state.point.length > 10, 'map status line populated');

await page.screenshot({ path: join(root, 'storage/acceptance-screenshots/dl-map-init-390.png'), fullPage: false });

await ctx.close();
await browser.close();
console.log(`\nMAP_INIT_SUMMARY pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
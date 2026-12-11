/**
 * Delivery location GPS / map accuracy — mocked geolocation + race scenarios.
 * Env: AT_BASE (default http://127.0.0.1:8893)
 */
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(join(dirname(fileURLToPath(import.meta.url)), '../storage/acceptance-tools/package.json'));
const { chromium } = require('playwright');
const { readFileSync } = require('node:fs');

const base = process.env.AT_BASE || 'http://127.0.0.1/veggie_tokri';
const localJsPath = join(dirname(fileURLToPath(import.meta.url)), '../assets/js/delivery-location.js');
const localDeliveryJs = readFileSync(localJsPath, 'utf8');
const STORE_LAT = 22.7196;
const STORE_LNG = 75.8577;
const WIDTHS = [320, 375, 768, 1024, 1440];

let pass = 0;
let fail = 0;

function ok(cond, label) {
  if (cond) {
    pass += 1;
    console.log(`OK: ${label}`);
  } else {
    fail += 1;
    console.log(`FAIL: ${label}`);
  }
}

function consentCookieValue() {
  const payload = { v: 1, t: Math.floor(Date.now() / 1000), a: false, m: false };
  const json = JSON.stringify(payload);
  return Buffer.from(json, 'utf8').toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

async function freshContext(browser) {
  const ctx = await browser.newContext();
  await ctx.addCookies([
    { name: 'at_consent', value: consentCookieValue(), url: base.endsWith('/') ? base : `${base}/` },
  ]);
  return ctx;
}

function geolocationMockScript() {
  return () => {
    const INDOOR = { lat: 22.74, lng: 75.89, accuracy: 1200 };
    const ACCURATE = { lat: 22.7202, lng: 75.8585, accuracy: 25 };
    const STALE = { lat: 28.6139, lng: 77.209, accuracy: 40 };

    window.__atGeo = { calls: 0, watchCalls: 0, mode: 'accurate', events: [] };

    function pick() {
      const m = window.__atGeo.mode;
      if (m === 'stale_then_accurate') {
        const n = window.__atGeo.calls + window.__atGeo.watchCalls;
        return n < 2 ? STALE : ACCURATE;
      }
      if (m === 'inaccurate') return INDOOR;
      if (m === 'stale') return STALE;
      if (m === 'improve') {
        return window.__atGeo.watchCalls > 1 || window.__atGeo.calls > 1 ? ACCURATE : INDOOR;
      }
      return ACCURATE;
    }

    function posFrom(def) {
      return {
        coords: {
          latitude: def.lat,
          longitude: def.lng,
          accuracy: def.accuracy,
        },
        timestamp: Date.now(),
      };
    }

    navigator.geolocation.getCurrentPosition = (success, error, opts) => {
      window.__atGeo.calls += 1;
      window.__atGeo.events.push({ type: 'get', opts: opts || {} });
      if (window.__atGeo.mode === 'deny') {
        error({ code: 1, message: 'denied' });
        return;
      }
      if (window.__atGeo.mode === 'timeout') {
        error({ code: 3, message: 'timeout' });
        return;
      }
      const def = pick();
      window.setTimeout(() => success(posFrom(def)), 40);
    };

    navigator.geolocation.watchPosition = (success, error, opts) => {
      window.__atGeo.watchCalls += 1;
      window.__atGeo.events.push({ type: 'watch', opts: opts || {} });
      const id = window.__atGeo.watchCalls;
      if (window.__atGeo.mode === 'deny' || window.__atGeo.mode === 'timeout') return id;
      const def = pick();
      window.setTimeout(() => success(posFrom(def)), 120);
      return id;
    };

    navigator.geolocation.clearWatch = () => {};
  };
}

async function openModal(page) {
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
  await page.evaluate(() => {
    document.querySelector('[data-at-open-modal="#at-delivery-modal"]')?.click();
  });
  await page.locator('#at-delivery-modal.is-open').waitFor({ timeout: 15000 });
  await page.evaluate(() => {
    try {
      sessionStorage.setItem('at_dl_auto_dismissed', '1');
    } catch (e) {
      /* ignore */
    }
  });
}

async function readFormCoords(page) {
  return page.evaluate(() => {
    const lat = document.querySelector('[data-at-dl-form] [name="latitude"]')?.value || '';
    const lng = document.querySelector('[data-at-dl-form] [name="longitude"]')?.value || '';
    return { lat: parseFloat(lat), lng: parseFloat(lng) };
  });
}

const browser = await chromium.launch({ headless: true });
const ctx = await freshContext(browser);
const page = await ctx.newPage();
await page.route('**/assets/js/delivery-location.js*', (route) => {
  route.fulfill({ status: 200, contentType: 'application/javascript', body: localDeliveryJs });
});
await page.addInitScript(geolocationMockScript());

function resetGeoMode(page, mode) {
  return page.evaluate((m) => {
    if (!window.__atGeo) {
      window.__atGeo = { calls: 0, watchCalls: 0, mode: m, events: [] };
    }
    window.__atGeo.mode = m;
    window.__atGeo.calls = 0;
    window.__atGeo.watchCalls = 0;
  }, mode);
}

for (let i = 0; i < 20; i += 1) {
  await resetGeoMode(page, 'accurate');
  await openModal(page);
  const gps = page.locator('[data-at-dl-gps]');
  if ((await gps.count()) === 0) {
    ok(true, `gps-ui-disabled iteration ${i + 1} (skipped clicks)`);
    await page.locator('[data-at-modal-close]').first().click();
    continue;
  }
  await gps.click();
  await page.waitForTimeout(14000);
  await page.locator('.at-dl__step.is-active[data-at-dl-step="form"]').waitFor({ timeout: 25000 });
  const c = await readFormCoords(page);
  const nearStore = Math.abs(c.lat - 22.7202) < 0.05 && Math.abs(c.lng - 75.8585) < 0.05;
  ok(nearStore && !Number.isNaN(c.lat), `gps-choose iteration ${i + 1}: coords near mocked fix (not Delhi default)`);
  const geo = await page.evaluate(() => window.__atGeo);
  const freshOnly =
    geo.events.length > 0 &&
    geo.events.every((e) => e.opts && e.opts.maximumAge === 0 && e.opts.enableHighAccuracy === true);
  ok(freshOnly, `gps-choose iteration ${i + 1}: maximumAge 0 + high accuracy`);
  await page.locator('[data-at-modal-close]').first().click();
  await page.waitForTimeout(300);
}

for (let i = 0; i < 20; i += 1) {
  await resetGeoMode(page, 'improve');
  await openModal(page);
  await page.locator('[data-at-dl-map]').click();
  await page.locator('.at-dl__step.is-active[data-at-dl-step="map"]').waitFor({ timeout: 10000 });
  await page.waitForTimeout(14000);
  const pointText = await page.locator('[data-at-dl-mappoint]').innerText();
  const notDelhi = !pointText.includes('28.61390') && !pointText.includes('77.20900');
  ok(notDelhi, `map-auto-gps iteration ${i + 1}: marker text not stale Delhi coords`);
  const hasAccurate = pointText.includes('22.720') || pointText.includes('Near you:');
  ok(hasAccurate, `map-auto-gps iteration ${i + 1}: settles on improved Indore-area fix`);
  await page.locator('.at-dl__step.is-active [data-at-dl-back]').click();
  await page.locator('[data-at-modal-close]').first().click();
  await page.waitForTimeout(200);
}

await resetGeoMode(page, 'stale_then_accurate');
await openModal(page);
if ((await page.locator('[data-at-dl-gps]').count()) > 0) {
  await page.locator('[data-at-dl-gps]').click();
  await page.waitForTimeout(4000);
  const c2 = await readFormCoords(page);
  ok(Math.abs(c2.lat - 22.7202) < 0.02, 'stale-then-accurate: final coords use improved fix not Delhi');
} else {
  ok(true, 'stale-then-accurate skipped (gps disabled)');
}

await resetGeoMode(page, 'accurate');
await openModal(page);
await page.locator('[data-at-dl-map]').click();
await page.waitForTimeout(1200);
await page.locator('[data-at-dl-mapgps]').click();
await page.waitForTimeout(1200);
await page.locator('.at-dl__step.is-active [data-at-dl-back]').click();
await page.locator('.at-dl__step.is-active [data-at-dl-manual]').click();
await page.waitForTimeout(800);
const afterSwitch = await readFormCoords(page);
ok(!afterSwitch.lat || afterSwitch.lat === 0, 'modal switch: manual entry does not keep stray coords from aborted map gps');

for (const w of WIDTHS) {
  await page.setViewportSize({ width: w, height: 900 });
  await openModal(page);
  const step = page.locator('.at-dl__step.is-active[data-at-dl-step="choose"]');
  ok((await step.count()) > 0, `viewport ${w}px: choose step visible`);
  await page.screenshot({
    path: `/tmp/at-dl-gps-fix-${w}.png`,
    fullPage: false,
  });
  await page.locator('[data-at-modal-close]').first().click();
}

await resetGeoMode(page, 'inaccurate');
await openModal(page);
const gpsBtn = page.locator('[data-at-dl-gps]');
if ((await gpsBtn.count()) > 0) {
  await gpsBtn.click();
  await page.locator('.at-dl__step.is-active[data-at-dl-step="map"]').waitFor({ timeout: 20000 });
  await page.waitForTimeout(500);
  const mapActive = await page.locator('.at-dl__step.is-active[data-at-dl-step="map"]').count();
  ok(mapActive > 0, 'coarse GPS: routes to map step for pin confirmation');
  const confirmed = await page.evaluate(() => {
    const f = document.querySelector('[data-at-dl-form] [name="location_confirmed"]');
    return f ? f.value : '';
  });
  ok(confirmed !== '1', 'coarse GPS: location_confirmed not set before map confirm');
} else {
  ok(true, 'coarse GPS skipped (gps disabled)');
}

await ctx.close();
await browser.close();

console.log(`\nSummary: ${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
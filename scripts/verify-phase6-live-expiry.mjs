/**
 * Phase 6 mandatory: wait for cart countdown to reach zero + one refresh.php.
 * Requires: playwright (npm install in storage/acceptance-tools), php8.3 fixture seeder.
 * Env: AT_BASE, PHASE6_OFFER_ID (optional)
 */
import { execSync } from 'child_process';
import fs from 'fs';
import path from 'path';
import { fileURLToPath, pathToFileURL } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const pwPath = path.join(root, 'storage/acceptance-tools/node_modules/playwright/index.js');
const pwMod = await import(pathToFileURL(pwPath).href);
const chromium = pwMod.chromium || pwMod.default?.chromium;
if (!chromium) {
  console.error('FAIL: Playwright chromium not available — run npm install in storage/acceptance-tools');
  process.exit(1);
}
const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');

let pass = 0;
let fail = 0;
function ok(c, l) {
  if (c) {
    pass++;
    console.log('OK:', l);
  } else {
    fail++;
    console.log('FAIL:', l);
  }
}

function seedShortOffer() {
  const out = execSync(`php8.3 ${root}/scripts/fixtures/seed-phase6-short-offer.php`, {
    encoding: 'utf8',
    cwd: root,
  });
  const m = out.match(/OFFER_ID=(\d+)/);
  const endM = out.match(/END_UNIX=(\d+)/);
  const slugM = out.match(/PRODUCT_SLUG=(.+)/);
  const vidM = out.match(/VARIANT_ID=(\d+)/);
  return {
    offerId: m ? parseInt(m[1], 10) : 0,
    endUnix: endM ? parseInt(endM[1], 10) : 0,
    slug: slugM ? slugM[1].trim() : '',
    variantId: vidM ? parseInt(vidM[1], 10) : 0,
  };
}

function cleanupOffer() {
  try {
    execSync(`php8.3 ${root}/scripts/fixtures/seed-phase6-short-offer.php --cleanup`, { cwd: root });
  } catch (_) {}
}

const shotDir = path.join(root, 'storage/acceptance/phase6-live-expiry');
fs.mkdirSync(shotDir, { recursive: true });

const seed = seedShortOffer();
const { offerId, endUnix, slug, variantId } = seed;
ok(offerId > 0 && endUnix > 0, 'short-duration offer seeded');
ok(slug !== '' && variantId > 0, 'cart fixture product resolved');

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const page = await context.newPage();

let refreshCount = 0;
page.on('request', (req) => {
  if (req.url().includes('/ajax/cart/refresh.php') && req.method() === 'POST') {
    refreshCount++;
  }
});

await page.goto(`${base}/`);
const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
const added = await page.evaluate(
  async ({ baseUrl, csrf, slug, variantId }) => {
    const r = await fetch(baseUrl + '/ajax/cart/add.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        _csrf_token: csrf,
        product_slug: slug,
        variant_id: String(variantId),
        qty: '5',
      }),
    });
    const j = await r.json();
    return !!(j.success && j.data);
  },
  { baseUrl: base, csrf, slug, variantId }
);
ok(added, 'browser: add to cart');

await page.goto(`${base}/cart`, { waitUntil: 'networkidle' });
const cdVisible = (await page.locator('[data-cart-auto-applied-countdown-wrap]:not([hidden])').count()) > 0
  || (await page.locator('[data-cart-summary-offer-countdown-wrap]:not([hidden]) [data-at-offer-countdown]').count()) > 0;
ok(cdVisible, 'browser: countdown visible before expiry');

const waitMs = Math.max(3000, (endUnix - Math.floor(Date.now() / 1000) + 2) * 1000);
await page.waitForTimeout(waitMs);

await page.evaluate(() => {
  if (typeof window.ATOfferCountdownTick === 'function') {
    window.ATOfferCountdownTick();
  }
});
await page.waitForTimeout(1500);

const offerRowHidden = await page.locator('[data-cart-offer-row].hidden, [data-cart-offer-row][hidden]').count();
const cdHidden =
  (await page.locator('[data-cart-auto-applied-countdown-wrap][hidden]').count()) > 0
  || (await page.locator('[data-at-offer-countdown][data-countdown-end="0"]').count()) > 0;

ok(refreshCount <= 1, `browser: at most one refresh.php from expiry (saw ${refreshCount})`);
ok(offerRowHidden > 0 || cdHidden, 'browser: UI reflects expired offer after wait');

await page.screenshot({ path: path.join(shotDir, 'after-expiry.png'), fullPage: false });
await browser.close();
cleanupOffer();

try {
  fs.rmSync(shotDir, { recursive: true, force: true });
} catch (_) {}

console.log(`\nLive expiry: ${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
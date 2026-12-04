/**
 * Acceptance: compact benefits bundle + cart checkout navigation loader.
 * Env: AT_BASE (default http://127.0.0.1:8893)
 */
import { createRequire } from 'module';
import path from 'path';
import { fileURLToPath } from 'url';

const require = createRequire(
  path.join(path.dirname(fileURLToPath(import.meta.url)), '../storage/acceptance-tools/package.json')
);
const { chromium } = require('playwright');

const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
let pass = 0;
let fail = 0;
const heightLog = {};

function ok(c, l) {
  if (c) {
    pass++;
    console.log(`OK: ${l}`);
  } else {
    fail++;
    console.log(`FAIL: ${l}`);
  }
}

async function dismissConsent(page) {
  const accept = page.locator('.at-consent__btn--primary, button:has-text("Accept all")');
  if ((await accept.count()) && (await accept.first().isVisible())) {
    await accept.first().click();
    await page.waitForTimeout(300);
  }
}

async function ensureCartLine(page) {
  await page.goto(`${base}/cart`);
  await dismissConsent(page);
  if ((await page.locator('.at-line-item[data-line-key]').count()) > 0) {
    return true;
  }
  await page.goto(`${base}/`);
  await dismissConsent(page);
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
  const added = await page.evaluate(
    async ({ baseUrl, csrf0 }) => {
      const pick = document.querySelector('button.js-demo-add-cart[data-product][data-variant-id]');
      if (!pick) return false;
      const r = await fetch(`${baseUrl}/ajax/cart/add`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: new URLSearchParams({
          _csrf_token: csrf0 || '',
          product_slug: pick.getAttribute('data-product') || '',
          variant_id: pick.getAttribute('data-variant-id') || '',
          qty: '3',
        }),
        credentials: 'same-origin',
      });
      const j = await r.json();
      return !!j?.success;
    },
    { baseUrl: base, csrf0: csrf }
  );
  if (!added) return false;
  await page.goto(`${base}/cart`);
  return (await page.locator('.at-line-item[data-line-key]').count()) > 0;
}

async function bundleHeight(page) {
  return page.evaluate(() => {
    const el = document.querySelector('[data-cart-benefits-bundle]:not(.hidden)');
    if (!el) return null;
    return Math.round(el.getBoundingClientRect().height);
  });
}

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const page = await context.newPage();

const cartReady = await ensureCartLine(page);
ok(cartReady, 'cart has line item');
await page.waitForSelector('[data-cart-benefits-bundle]', { timeout: 15000 }).catch(() => {});

ok((await page.locator('[data-cart-benefits-bundle]').count()) > 0, 'cart has benefits bundle');

for (const w of widths) {
  await page.setViewportSize({ width: w, height: 900 });
  await page.waitForTimeout(120);
  heightLog[w] = await bundleHeight(page);
}

for (const w of [320, 360, 390, 430]) {
  const h = heightLog[w];
  if (h != null) {
    ok(h <= 180, `mobile ${w}px bundle height ${h}px`);
  }
}
console.log('HEIGHTS_JSON=' + JSON.stringify(heightLog));

const dualSuccess = await page.evaluate(() => {
  const b = document.querySelector('[data-cart-benefits-bundle]');
  if (!b) return null;
  return {
    successRows: b.querySelectorAll('.at-dlvp--success-row').length,
    progressBars: b.querySelectorAll('[data-cart-delivery-progress],[data-cart-min-order-progress]').length,
  };
});
if (dualSuccess && dualSuccess.successRows === 2) {
  ok(dualSuccess.progressBars === 0, 'both success: no progress bars in bundle');
}

const pendingLoc = await page.locator('[data-delivery-banner-state="pending_location"]').count();
if (pendingLoc > 0) {
  ok((await page.locator('[data-cart-min-order-banner]').count()) === 0, 'pending location: no min-order row');
  await page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="location"]').first().click();
  await page.waitForTimeout(200);
  ok(
    (await page.locator('[data-cart-checkout-cta].is-loading').count()) === 0,
    'location CTA: no nav loader'
  );
  await page.keyboard.press('Escape');
}

const checkoutMode = page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="checkout"]');
if ((await checkoutMode.count()) && (await checkoutMode.first().getAttribute('href')) !== '#') {
  await page.setViewportSize({ width: 390, height: 900 });
  await checkoutMode.first().click({ noWaitAfter: true });
  await page.waitForTimeout(100);
  ok(
    (await page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="checkout"].is-loading').count()) >= 1,
    'main checkout CTA shows is-loading on click'
  );
  await page.goto(`${base}/cart`);
  await page.waitForSelector('[data-cart-benefits-bundle]');
  const sticky = page.locator('.at-cart-sticky__cta[data-cart-checkout-mode="checkout"]');
  if ((await sticky.count()) && (await sticky.getAttribute('href')) !== '#') {
    await sticky.click({ noWaitAfter: true });
    await page.waitForTimeout(100);
    ok(
      (await page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="checkout"].is-loading').count()) >= 2,
      'sticky + main checkout CTAs sync is-loading'
    );
  }
}

await page.goto(`${base}/checkout`);
ok((await page.locator('[data-cart-benefits-bundle]').count()) > 0, 'checkout has benefits bundle');
const payScript = await page.content();
ok(payScript.includes('Starting payment'), 'checkout payment loader script unchanged');

await browser.close();
console.log(`\nSummary: pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
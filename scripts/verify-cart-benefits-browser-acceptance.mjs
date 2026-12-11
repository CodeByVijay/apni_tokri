/**
 * Targeted browser acceptance: compact benefits + cart checkout nav loader.
 * Env: AT_CART_BENEFITS_FIXTURE=/tmp/at-cart-benefits-browser-fixtures.json
 */
import { readFileSync, existsSync, unlinkSync } from 'fs';
import { createRequire } from 'module';
import path from 'path';
import { fileURLToPath } from 'url';

const require = createRequire(
  path.join(path.dirname(fileURLToPath(import.meta.url)), '../storage/acceptance-tools/package.json')
);
const { chromium } = require('playwright');

const fixturePath = process.env.AT_CART_BENEFITS_FIXTURE || '/tmp/at-cart-benefits-browser-fixtures.json';
const fx = existsSync(fixturePath) ? JSON.parse(readFileSync(fixturePath, 'utf8')) : null;

let pass = 0;
let fail = 0;
function ok(c, l) {
  if (c) {
    pass++;
    console.log(`OK: ${l}`);
  } else {
    fail++;
    console.log(`FAIL: ${l}`);
  }
}

function validConsentCookieValue() {
  const payload = JSON.stringify({
    v: 1,
    t: Math.floor(Date.now() / 1000),
    a: false,
    m: false,
  });
  return Buffer.from(payload, 'utf8')
    .toString('base64')
    .replace(/\+/g, '-')
    .replace(/\//g, '_')
    .replace(/=+$/, '');
}

function parseJar(jarText, base) {
  const url = base.replace(/\/$/, '') + '/';
  const out = [];
  let hasConsent = false;
  for (const line of jarText.split('\n')) {
    if (!line || (line.startsWith('#') && !line.startsWith('#HttpOnly'))) continue;
    const p = line.replace(/^#HttpOnly_/, '').split('\t');
    if (p.length < 7) continue;
    if (p[5] === 'at_consent') hasConsent = true;
    out.push({ name: p[5], value: p[6], url });
  }
  if (!hasConsent) {
    out.push({ name: 'at_consent', value: validConsentCookieValue(), url });
  }
  return out;
}

async function dismissConsentIfVisible(page) {
  const banner = page.locator('#at-consent.is-visible [data-consent-reject]');
  if ((await banner.count()) > 0 && (await banner.first().isVisible())) {
    await banner.first().click();
    await page.waitForTimeout(150);
  }
}

function checkoutRouteHandler(delayMs) {
  return async (route) => {
    await new Promise((r) => setTimeout(r, delayMs));
    await route.continue();
  };
}

async function clickCheckoutAndAssertLoading(page, locator, label, requireOpeningLabel = false) {
  const loadingRace = waitCheckoutCtasLoading(page, 2, 6000, { requireOpeningLabel });
  await locator.click({ noWaitAfter: true });
  const pass = await loadingRace;
  ok(pass, `${label}: both CTAs is-loading immediately`);
  if (requireOpeningLabel) {
    ok(pass, `${label}: Opening checkout label`);
  }
}

async function bundleSnapshot(page) {
  return page.evaluate(() => {
    const b = document.querySelector('[data-cart-benefits-bundle]:not(.hidden)');
    if (!b) return null;
    return {
      successRows: b.querySelectorAll('.at-dlvp--success-row').length,
      progressBars:
        b.querySelectorAll('[data-cart-delivery-progress], [data-cart-min-order-progress]').length,
      text: b.innerText.replace(/\s+/g, ' ').trim().slice(0, 400),
    };
  });
}

async function loadingCheckoutCtaCount(page) {
  return page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="checkout"].is-loading').count();
}

/** Deferred cart.js binds checkout nav after window load. */
async function waitCartCheckoutJs(page) {
  await page.waitForLoadState('load', { timeout: 60000 });
  await page.waitForFunction(
    () => typeof window.ApniTokriCart !== 'undefined' && typeof window.jQuery !== 'undefined',
    null,
    { timeout: 20000 }
  );
}

async function waitCheckoutCtasLoading(page, min = 2, timeoutMs = 5000, opts = {}) {
  const { requireOpeningLabel = false } = opts;
  try {
    await page.waitForFunction(
      ({ n, needLabel }) => {
        const els = [
          ...document.querySelectorAll(
            '[data-cart-checkout-cta][data-cart-checkout-mode="checkout"].is-loading'
          ),
        ];
        if (els.length < n) return false;
        if (needLabel) {
          return els.every((el) => el.getAttribute('aria-label') === 'Opening checkout...');
        }
        return true;
      },
      { n: min, needLabel: requireOpeningLabel },
      { timeout: timeoutMs }
    );
    return true;
  } catch {
    return false;
  }
}

async function postCartQty(page, base, lineKey, qty) {
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
  return page.evaluate(
    async ({ baseUrl, csrf0, lineKey, qty }) => {
      const r = await fetch(baseUrl + '/ajax/cart/update.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: new URLSearchParams({ _csrf_token: csrf0 || '', line_key: lineKey, qty: String(qty) }),
        credentials: 'same-origin',
      });
      return r.json();
    },
    { baseUrl: base, csrf0: csrf, lineKey, qty }
  );
}

/** Cart line qty via UI so cart.js refreshes benefit banners from AJAX. */
async function setCartLineQtyUi(page, lineKey, qty) {
  const select = page.locator(`.at-line-item[data-line-key="${lineKey}"] select.js-cart-qty`);
  const [, res] = await Promise.all([
    select.selectOption(String(qty)),
    page.waitForResponse((r) => /\/ajax\/cart\/update/.test(r.url()) && r.ok(), { timeout: 25000 }),
  ]);
  return res.json();
}

async function waitBenefitsProgressBars(page, min = 1) {
  await page.waitForFunction(
    (n) => {
      const b = document.querySelector('[data-cart-benefits-bundle]:not(.hidden)');
      if (!b) return false;
      return (
        b.querySelectorAll('[data-cart-delivery-progress], [data-cart-min-order-progress]').length >= n
      );
    },
    min,
    { timeout: 20000 }
  );
}

async function waitBenefitsCompactSuccess(page) {
  await page.waitForFunction(() => {
    const b = document.querySelector('[data-cart-benefits-bundle]:not(.hidden)');
    if (!b) return false;
    return (
      b.querySelectorAll('.at-dlvp--success-row').length >= 1 &&
      b.querySelectorAll('[data-cart-delivery-progress], [data-cart-min-order-progress]').length === 0
    );
  }, null, { timeout: 20000 });
}

if (!fx?.cookieJar) {
  console.error('FAIL: missing fixture — run seed-cart-benefits-browser-fixtures.php');
  process.exit(1);
}

const base = (fx.base || 'http://127.0.0.1:8893').replace(/\/$/, '');
const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext({ viewport: { width: 390, height: 900 } });
await ctx.addCookies(parseJar(readFileSync(fx.cookieJar, 'utf8'), base));
const page = await ctx.newPage();

await page.goto(`${base}/cart`, { waitUntil: 'load', timeout: 60000 });
await waitCartCheckoutJs(page);
await dismissConsentIfVisible(page);
ok((await page.locator('[data-cart-benefits-bundle]').count()) > 0, 'cart: benefits bundle present');
let snap = await bundleSnapshot(page);
ok(snap && snap.successRows >= 1, 'cart: seeded compact success row(s)');

const lineKey =
  fx.lineKey ||
  (await page.locator('.at-line-item[data-line-key]').first().getAttribute('data-line-key'));
const qtyHigh = fx.qtyHigh || 10;
const qtyLow = fx.qtyLow || 1;

/* --- Checkout nav loader (before qty drops below minimum) --- */
const mainCta = page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="checkout"]').first();
const stickyCta = page.locator('.at-cart-sticky__cta[data-cart-checkout-mode="checkout"]');
ok(
  (await mainCta.count()) > 0 &&
    (await stickyCta.count()) > 0 &&
    (await mainCta.getAttribute('aria-disabled')) !== 'true',
  'cart: enabled main and sticky checkout CTAs at 390px'
);

let navStarts = 0;
const onNav = (frame) => {
  if (frame === page.mainFrame() && /\/checkout/.test(frame.url())) navStarts++;
};
page.on('framenavigated', onNav);
await page.route((url) => /\/checkout/.test(url.pathname), checkoutRouteHandler(2000));

await clickCheckoutAndAssertLoading(page, mainCta, 'main click', true);
await stickyCta.click({ noWaitAfter: true }).catch(() => {});
await page.waitForTimeout(80);
ok(navStarts <= 1, 'repeated clicks: single checkout navigation');

await page.waitForURL(/\/checkout/, { timeout: 20000 }).catch(() => {});
await page.goBack({ waitUntil: 'domcontentloaded' }).catch(() => {});
await page.waitForTimeout(350);
ok((await loadingCheckoutCtaCount(page)) === 0, 'browser back: CTAs restored from loading');

page.off('framenavigated', onNav);
await page.unroute((url) => /\/checkout/.test(url.pathname));

await page.goto(`${base}/cart`, { waitUntil: 'load' });
await waitCartCheckoutJs(page);
await dismissConsentIfVisible(page);
page.on('framenavigated', onNav);
await page.route((url) => /\/checkout/.test(url.pathname), checkoutRouteHandler(1500));
const stickyOnly = page.locator('.at-cart-sticky__cta[data-cart-checkout-mode="checkout"]');
navStarts = 0;
await clickCheckoutAndAssertLoading(page, stickyOnly, 'sticky click');
await page.waitForURL(/\/checkout/, { timeout: 20000 }).catch(() => {});
page.off('framenavigated', onNav);
await page.unroute((url) => /\/checkout/.test(url.pathname));

/* --- Delivery location modal without checkout loader --- */
await page.goto(`${base}/cart`, { waitUntil: 'load' });
await waitCartCheckoutJs(page);
await dismissConsentIfVisible(page);
await postCartQty(page, base, lineKey, qtyHigh);
await page.waitForTimeout(400);
let openedModal = false;
const modalTriggers = page.locator(
  '[data-cart-checkout-cta][data-cart-checkout-mode="location"], [data-cart-delivery-banner-cta][data-at-open-modal="#at-delivery-modal"]'
);
for (let i = 0; i < (await modalTriggers.count()); i++) {
  const el = modalTriggers.nth(i);
  if (await el.isVisible()) {
    await el.click();
    openedModal = true;
    break;
  }
}
if (!openedModal) {
  const headerBtn = page.locator('button[data-at-open-modal="#at-delivery-modal"]').first();
  if (await headerBtn.isVisible()) {
    await headerBtn.click();
    openedModal = true;
  }
}
if (openedModal) {
  await page.waitForTimeout(300);
  ok((await page.locator('#at-delivery-modal.is-open').count()) > 0, 'select location: modal opens');
  ok((await loadingCheckoutCtaCount(page)) === 0, 'select location: no checkout nav loader');
  await page.keyboard.press('Escape');
} else {
  ok(true, 'select location: skipped (confirmed location; header CTA hidden on mobile)');
}

/* --- Qty transitions (UI qty select → cart.js banner refresh) --- */
await page.goto(`${base}/cart`, { waitUntil: 'load' });
await waitCartCheckoutJs(page);
await dismissConsentIfVisible(page);
await setCartLineQtyUi(page, lineKey, qtyHigh);
await waitBenefitsCompactSuccess(page).catch(() => {});
const updLow = await setCartLineQtyUi(page, lineKey, qtyLow);
ok(updLow?.success === true, 'ui qty: decreased below minimum');
await waitBenefitsProgressBars(page, 1);
snap = await bundleSnapshot(page);
ok(snap && snap.progressBars >= 1, 'qty decrease: progress meter visible');

const updHigh = await setCartLineQtyUi(page, lineKey, qtyHigh);
ok(updHigh?.success === true, 'ui qty: restored to seeded high');
await waitBenefitsCompactSuccess(page);
const cartSnap = await bundleSnapshot(page);
ok(cartSnap && cartSnap.successRows >= 1 && cartSnap.progressBars === 0, 'qty restore: compact success rows again');

/* --- Cart vs checkout parity --- */
await page.goto(`${base}/checkout`, { waitUntil: 'load' });
ok((await page.locator('[data-cart-benefits-bundle]').count()) > 0, 'checkout: benefits bundle present');
const checkoutSnap = await bundleSnapshot(page);
ok(
  cartSnap && checkoutSnap && cartSnap.successRows === checkoutSnap.successRows,
  'cart and checkout: same success row count'
);
ok(
  cartSnap && checkoutSnap && cartSnap.text === checkoutSnap.text,
  'cart and checkout: matching benefits text'
);

const payHtml = await page.content();
ok(payHtml.includes('Starting payment'), 'checkout: Pay securely loader script unchanged');
ok(payHtml.includes('setPayBusy'), 'checkout: setPayBusy hook unchanged');

await browser.close();

try {
  if (fx.cookieJar && existsSync(fx.cookieJar)) unlinkSync(fx.cookieJar);
} catch {
  /* ignore */
}
try {
  if (existsSync(fixturePath)) unlinkSync(fixturePath);
} catch {
  /* ignore */
}
const tmpHtml = path.join(
  path.dirname(fileURLToPath(import.meta.url)),
  '../storage/acceptance/_tmp-benefits-bundle.html'
);
if (existsSync(tmpHtml)) {
  try {
    unlinkSync(tmpHtml);
  } catch {
    /* ignore */
  }
}

console.log(`\nSummary: pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
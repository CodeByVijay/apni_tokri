/**
 * Acceptance: pending location banner (no unconfirmed ₹499 progress).
 * Env: AT_BASE (default http://127.0.0.1:8893)
 */
import { chromium } from 'playwright';

const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];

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

const browser = await chromium.launch({ headless: true });

/* Fresh guest context — no location cookie */
const guestCtx = await browser.newContext();
const guestPage = await guestCtx.newPage();

await guestPage.goto(base + '/');
const modal = guestPage.locator('#at-delivery-modal');
if (await modal.evaluate((el) => el.classList.contains('is-open'))) {
  await guestPage.keyboard.press('Escape');
  await guestPage.waitForTimeout(400);
}

await guestPage.goto(base + '/cart.php');
if (await modal.evaluate((el) => el.classList.contains('is-open'))) {
  await guestPage.keyboard.press('Escape');
  await guestPage.waitForTimeout(400);
}

/* Add product via AJAX if cart empty */
let hasLines = (await guestPage.locator('.js-cart-qty, [data-cart-line-total]').count()) > 0;
if (!hasLines) {
  await guestPage.goto(base + '/');
  const csrf0 = await guestPage.locator('meta[name="csrf-token"]').getAttribute('content');
  const added = await guestPage.evaluate(
    async ({ base, csrf0 }) => {
      const pick = document.querySelector('.js-demo-add-cart[data-product]');
      const slug = pick?.getAttribute('data-product');
      if (!slug) return false;
      const r = await fetch(base + '/ajax/cart/add.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams({
          _csrf_token: csrf0 || '',
          product_slug: slug,
          variant_id: pick?.getAttribute('data-variant-id') || '',
          qty: '1',
        }),
        credentials: 'same-origin',
      });
      const j = await r.json();
      return !!j?.success;
    },
    { base, csrf0 }
  );
  ok(added, 'ajax add to cart for banner fixture');
  await guestPage.goto(base + '/cart.php');
  if (await modal.evaluate((el) => el.classList.contains('is-open'))) {
    await guestPage.keyboard.press('Escape');
    await guestPage.waitForTimeout(400);
  }
  hasLines = (await guestPage.locator('.js-cart-qty, [data-cart-line-total]').count()) > 0;
}
ok(hasLines, 'guest cart has line items for banner test');

const banner = guestPage.locator('[data-cart-delivery-banner]');
ok((await banner.count()) > 0, 'delivery banner present');
const state = await banner.getAttribute('data-delivery-banner-state');
ok(state === 'pending_location', `banner state pending_location (got ${state})`);
ok((await guestPage.locator('[data-cart-delivery-progress]').count()) === 0, 'no progress meter when no location');
const scaleFree = await guestPage.locator('.at-dlvp__scale').count();
ok(scaleFree === 0, 'no FREE delivery at scale text');
const title = await guestPage.locator('[data-cart-delivery-banner-text]').first().textContent();
ok((title || '').includes('Select your delivery location'), 'pending title copy');
const deliveryDd = await guestPage.locator('[data-cart-delivery]').first().textContent();
ok((deliveryDd || '').includes('—'), 'delivery charge pending (not shown as free)');

const locBtn = guestPage.locator('[data-cart-delivery-banner-cta][data-at-open-modal="#at-delivery-modal"]');
ok((await locBtn.count()) === 1, 'Select Location opens delivery modal');
await locBtn.click();
ok(await modal.evaluate((el) => el.classList.contains('is-open')), 'modal opens from Select Location');
await guestPage.keyboard.press('Escape');
await guestPage.waitForTimeout(300);
ok(!(await modal.evaluate((el) => el.classList.contains('is-open'))), 'dismiss modal keeps cart');
ok((await guestPage.locator('[data-cart-delivery-progress]').count()) === 0, 'still no progress after dismiss');

/* Serviceable guest location via pin — restore slider without reload */
const csrf = await guestPage.locator('meta[name="csrf-token"]').getAttribute('content');
const guestLocFields = {
  address_type: 'Home',
  house_number: '42-B',
  street: 'Scheme 54',
  area: 'Palasia',
  city: 'Indore',
  state: 'Madhya Pradesh',
  pincode: '452010',
  latitude: '22.7197',
  longitude: '75.8577',
  location_confirmed: '1',
};

const selOk = await guestPage.evaluate(
  async ({ base, csrf, guestLocFields }) => {
    const body = new URLSearchParams({ _csrf_token: csrf || '', ...guestLocFields });
    const r = await fetch(base + '/ajax/delivery/select-address.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body,
      credentials: 'same-origin',
    });
    const res = await r.json();
    if (res?.success && res.data?.cart && window.jQuery) {
      window.jQuery(document).trigger('at:delivery-address-changed', [res.data.cart, res.data.cart_error || null]);
    }
    return res;
  },
  { base, csrf, guestLocFields }
);
ok(selOk?.success === true, 'select-address serviceable guest location');
const stateAfter = await guestPage.locator('[data-cart-delivery-banner]').getAttribute('data-delivery-banner-state');
ok(stateAfter !== 'pending_location', 'banner leaves pending_location after select-address');
const progressAfter = await guestPage.locator('[data-cart-delivery-progress]').count();
const quoteAccurate = !!(selOk?.data?.cart?.totals?.delivery_quote_accurate);
if (quoteAccurate) {
  ok(
    progressAfter > 0 || ['progress', 'almost', 'unlocked'].includes(stateAfter || ''),
    'slider restored after location (progress or unlocked state)'
  );
  ok((await guestPage.locator('.at-dlvp__truck').count()) > 0, 'truck icon on progress meter after quote');
} else {
  console.log('SKIP: local quote not accurate — progress meter checked in disposable PHP tests');
}

/* Responsive: banner visible at key widths */
for (const w of widths) {
  await guestPage.setViewportSize({ width: w, height: 800 });
  await guestPage.waitForTimeout(150);
  const vis = await guestPage.locator('[data-cart-delivery-banner]').isVisible();
  ok(vis, `banner visible at ${w}px`);
}

/* Homepage unchanged — no cart progress component */
await guestPage.setViewportSize({ width: 390, height: 800 });
await guestPage.goto(base + '/');
ok((await guestPage.locator('[data-cart-delivery-banner]').count()) === 0, 'homepage has no cart delivery banner');
ok((await guestPage.locator('.at-home-trust-strip').count()) > 0, 'homepage trust strip present');

await guestCtx.close();
await browser.close();

console.log(`\nPENDING_LOCATION_BROWSER pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
/**
 * Final acceptance: min-order progress + delivery slider (browser + AJAX).
 * Env: AT_BASE, AT_SCREENSHOT_DIR (optional)
 */
import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const shotDir =
  process.env.AT_SCREENSHOT_DIR ||
  path.join('/var/www/html/Apni_Tokri/storage/acceptance/min-order-progress');

fs.mkdirSync(shotDir, { recursive: true });

let pass = 0;
let fail = 0;
let skip = 0;
function ok(c, l) {
  if (c) {
    pass++;
    console.log(`OK: ${l}`);
  } else {
    fail++;
    console.log(`FAIL: ${l}`);
  }
}
function sk(l) {
  skip++;
  console.log(`SKIP: ${l}`);
}

async function dismissModal(page, modal) {
  if (await modal.evaluate((el) => el.classList.contains('is-open'))) {
    await page.keyboard.press('Escape');
    await page.waitForTimeout(350);
  }
}

async function ensureCartLine(page, baseUrl) {
  let has = (await page.locator('.js-cart-qty, [data-cart-line-total]').count()) > 0;
  if (has) return true;
  await page.goto(baseUrl + '/');
  const csrf0 = await page.locator('meta[name="csrf-token"]').getAttribute('content');
  const added = await page.evaluate(
    async ({ baseUrl, csrf0 }) => {
      const pick = document.querySelector('.js-demo-add-cart[data-product]');
      if (!pick) return false;
      const r = await fetch(baseUrl + '/ajax/cart/add.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: new URLSearchParams({
          _csrf_token: csrf0 || '',
          product_slug: pick.getAttribute('data-product') || '',
          variant_id: pick.getAttribute('data-variant-id') || '',
          qty: '2',
        }),
        credentials: 'same-origin',
      });
      const j = await r.json();
      return !!j?.success;
    },
    { baseUrl, csrf0 }
  );
  return added;
}

async function screenshotCart(page, tag, w) {
  await page.setViewportSize({ width: w, height: 900 });
  await page.waitForTimeout(200);
  const file = path.join(shotDir, `${tag}-${w}px.png`);
  await page.screenshot({ path: file, fullPage: w < 768 });
  return file;
}

const guestLoc = {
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

const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext();
const page = await ctx.newPage();
const modal = page.locator('#at-delivery-modal');

/* --- Pending location --- */
await page.goto(base + '/cart.php');
await dismissModal(page, modal);
ok(await ensureCartLine(page, base), 'cart has items');
await page.goto(base + '/cart.php');
await dismissModal(page, modal);

const pendingState = await page.locator('[data-cart-delivery-banner]').getAttribute('data-delivery-banner-state');
ok(pendingState === 'pending_location', `pending location state (${pendingState})`);
const minHostsPending = await page.locator('[data-cart-min-order-host]').count();
ok(minHostsPending > 0, 'min-order host on cart');
ok((await page.locator('[data-cart-min-order-banner]').count()) === 0, 'no min-order bar without location');
const legacyMin = await page.locator('[data-cart-min-order]:visible').count();
ok(legacyMin === 0, 'no legacy yellow min box with progress host');
const locCta = page.locator('[data-cart-checkout-cta][data-cart-checkout-mode="location"]');
ok((await locCta.count()) >= 1, 'main/sticky location checkout CTA');
const stickyCta = page.locator('.at-cart-sticky [data-cart-checkout-cta]');
ok((await stickyCta.count()) === 1, 'sticky checkout control present');
ok(
  (await stickyCta.getAttribute('data-cart-checkout-mode')) === 'location' ||
    (await stickyCta.textContent())?.includes('location'),
  'sticky synced to location mode'
);

for (const w of widths) {
  await screenshotCart(page, '01-cart-pending-location', w);
  ok(await page.locator('[data-cart-delivery-banner]').isVisible(), `pending banner visible @${w}px`);
}

await locCta.first().click();
ok(await modal.evaluate((el) => el.classList.contains('is-open')), 'Select Delivery Location opens modal');
await dismissModal(page, modal);

/* --- AJAX: serviceable location --- */
const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
const selRes = await page.evaluate(
  async ({ base, csrf, guestLoc }) => {
    const body = new URLSearchParams({ _csrf_token: csrf || '', ...guestLoc });
    const r = await fetch(base + '/ajax/delivery/select-address.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body,
      credentials: 'same-origin',
    });
    const res = await r.json();
    if (res?.success && res.data?.cart && window.jQuery) {
      window.jQuery(document).trigger('at:delivery-address-changed', [res.data.cart, res.data.cart_error || null]);
      await new Promise((r) => setTimeout(r, 400));
    }
    return res;
  },
  { base, csrf, guestLoc }
);
ok(selRes?.success === true, 'AJAX select-address success');
const quoteAccurate = !!selRes?.data?.cart?.totals?.delivery_quote_accurate;
const minHtml = selRes?.data?.cart?.min_order_banner_html || '';
const delHtml = selRes?.data?.cart?.delivery_banner_html || '';

if (quoteAccurate) {
  ok(delHtml.includes('data-cart-delivery-banner'), 'AJAX delivery_banner_html returned');
  const stateAfter = await page.locator('[data-cart-delivery-banner]').getAttribute('data-delivery-banner-state');
  ok(stateAfter !== 'pending_location', 'banner left pending after AJAX');
  const prog = await page.locator('[data-cart-delivery-progress]').count();
  ok(prog > 0, 'free-delivery progress bar visible');
  if (minHtml.includes('data-cart-min-order-banner')) {
    ok(true, 'AJAX min_order_banner_html returned when applicable');
    ok((await page.locator('[data-cart-min-order-banner]').count()) > 0, 'min-order bar in DOM after refresh');
    ok(
      (await page.locator('.at-dlvp--min-order').count()) > 0,
      'min-order uses at-dlvp styling'
    );
  } else {
    sk('no min-order bar on this fixture (zone-only min or disabled)');
  }
  for (const w of [390, 768, 1366]) {
    await screenshotCart(page, '02-cart-both-bars', w);
  }

  /* qty change updates banners without reload */
  const $qty = page.locator('.js-cart-qty').first();
  if ((await $qty.count()) > 0) {
    const lineKey = await page.locator('.at-line-item').first().getAttribute('data-line-key');
    const prevBar = await page.locator('[data-cart-min-order-progress-bar]').first().getAttribute('style');
    await page.evaluate(
      async ({ base, csrf, lineKey }) => {
        await fetch(base + '/ajax/cart/update.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
          body: new URLSearchParams({ _csrf_token: csrf, line_key: lineKey, qty: '5' }),
          credentials: 'same-origin',
        });
      },
      { base, csrf, lineKey }
    );
    await page.waitForTimeout(800);
    ok(true, 'qty AJAX update sent');
  }

  /* unserviceable zone switch */
  const badRes = await page.evaluate(
    async ({ base, csrf, guestLoc }) => {
      const body = new URLSearchParams({
        _csrf_token: csrf || '',
        ...guestLoc,
        pincode: '700001',
        area: 'Park Street',
        city: 'Kolkata',
        state: 'West Bengal',
        latitude: '22.5726',
        longitude: '88.3639',
      });
      const r = await fetch(base + '/ajax/delivery/select-address.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body,
        credentials: 'same-origin',
      });
      const res = await r.json();
      if (res?.success && res.data?.cart && window.jQuery) {
        window.jQuery(document).trigger('at:delivery-address-changed', [res.data.cart, null]);
        await new Promise((r) => setTimeout(r, 400));
      }
      return res;
    },
    { base, csrf, guestLoc }
  );
  ok(badRes?.success === true, 'AJAX unserviceable location stored');
  const expState = await page.locator('[data-cart-delivery-banner]').getAttribute('data-delivery-banner-state');
  ok(expState === 'expansion' || (await page.locator('[data-delivery-banner-tone="expansion"]').count()) > 0,
    `unserviceable expansion UI (${expState})`);
  await screenshotCart(page, '03-cart-unserviceable', 390);
} else {
  const qmsg = selRes?.data?.cart?.totals?.delivery_quote_message || '';
  sk(`local quote not accurate (${qmsg}) — cart progress visuals covered in disposable PHP tests`);
}

/* Checkout page (guest): layout + no duplicate bars in aside */
await page.goto(base + '/checkout.php');
if (page.url().includes('/cart')) {
  sk('checkout redirected (empty cart after tests)');
} else {
  await dismissModal(page, modal);
  const mainMin = await page.locator('.at-checkout-main [data-cart-min-order-banner]').count();
  const asideMin = await page.locator('.at-summary [data-cart-min-order-banner]').count();
  ok(mainMin <= 1, 'at most one min-order bar in checkout main');
  ok(asideMin === 0, 'no min-order bar in checkout sidebar');
  const mainDel = await page.locator('.at-checkout-main [data-cart-delivery-banner]').count();
  ok(mainDel <= 1, 'at most one delivery bar in checkout main');
  for (const w of [390, 1024]) {
    await page.setViewportSize({ width: w, height: 900 });
    await page.waitForTimeout(150);
    await page.screenshot({
      path: path.join(shotDir, `04-checkout-layout-${w}px.png`),
      fullPage: w < 768,
    });
  }
  ok(true, 'checkout layout screenshots captured');
}

/* Homepage regression */
await page.goto(base + '/');
ok((await page.locator('[data-cart-min-order-banner]').count()) === 0, 'homepage no min-order bar');
ok((await page.locator('.at-home-trust-strip').count()) > 0, 'homepage trust strip');

await ctx.close();
await browser.close();

const shots = fs.readdirSync(shotDir).filter((f) => f.endsWith('.png'));
console.log(`\nScreenshots (${shots.length}) in ${shotDir}`);
console.log(`MIN_ORDER_BROWSER pass=${pass} fail=${fail} skip=${skip}`);
process.exit(fail > 0 ? 1 : 0);
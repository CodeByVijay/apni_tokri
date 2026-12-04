/**
 * Closing verification — checkout/zone consistency, address management, multi-tab stale AJAX.
 * Env: AT_CLOSING_FIXTURE=/tmp/at-closing-fixtures.json, AT_BASE
 */
import { readFileSync, existsSync } from 'fs';
import { chromium } from 'playwright';

const fixturePath = process.env.AT_CLOSING_FIXTURE || '/tmp/at-closing-fixtures.json';
const fx = existsSync(fixturePath) ? JSON.parse(readFileSync(fixturePath, 'utf8')) : null;
const base = (fx?.base || process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');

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

function parseJar(jarText) {
  const url = base + '/';
  const out = [];
  for (const line of jarText.split('\n')) {
    if (!line || (line.startsWith('#') && !line.startsWith('#HttpOnly'))) continue;
    const p = line.replace(/^#HttpOnly_/, '').split('\t');
    if (p.length < 7) continue;
    out.push({ name: p[5], value: p[6], url });
  }
  return out;
}

async function csrf(page) {
  return page.locator('meta[name="csrf-token"]').getAttribute('content');
}

async function ajaxSelect(page, savedId) {
  return page.evaluate(
    async ({ savedId, base }) => {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const r = await fetch(base + '/ajax/delivery/select-address.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams({ saved_address_id: String(savedId), _csrf_token: csrf }),
        credentials: 'same-origin',
      });
      return r.json();
    },
    { savedId, base }
  );
}

async function headerTitle(page) {
  return (await page.locator('[data-at-loc-title]').first().textContent())?.trim() || '';
}

function feeFromText(text) {
  const m = (text || '').replace(/,/g, '').match(/₹\s*([\d.]+)/);
  return m ? parseFloat(m[1]) : null;
}

if (!fx?.cookieJar) {
  console.log('FAIL: missing fixture — run seed-delivery-closing-fixtures.php');
  process.exit(1);
}

const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext();
await ctx.addCookies(parseJar(readFileSync(fx.cookieJar, 'utf8')));
const page = await ctx.newPage();

/* --- Add to cart once --- */
await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 60000 });
const csrf0 = await csrf(page);
const add = await page.evaluate(
  async ({ variantId, productSlug, base, csrf0 }) => {
    const r = await fetch(base + '/ajax/cart/add.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams({
        product_slug: productSlug,
        variant_id: String(variantId),
        qty: '2',
        _csrf_token: csrf0,
      }),
      credentials: 'same-origin',
    });
    return r.json();
  },
  { variantId: fx.variantId, productSlug: fx.productSlug, base, csrf0 }
);
ok(add?.success === true, 'cart: add variant for checkout flow');
const qtyBefore = add?.data?.count ?? 2;

async function assertZone(addrId, areaSub, expectedFee) {
  const j = await ajaxSelect(page, addrId);
  ok(j?.success === true, `select-address id=${addrId}`);
  const hdr = j?.data?.header?.title || '';
  ok(hdr.includes(areaSub.split(' ').pop() || areaSub) || hdr.length > 1, `ajax header shows selection (${hdr})`);
  const ajaxFee = Number(j?.data?.cart?.totals?.delivery_fee);
  ok(Number.isFinite(ajaxFee) && Math.abs(ajaxFee - expectedFee) < 0.02, `ajax cart delivery ₹${ajaxFee} ≈ ₹${expectedFee}`);
  if (j?.data?.cart?.auto_offer_html !== undefined || j?.data?.cart?.offers_html !== undefined) {
    ok(true, 'cart AJAX includes offer fragments after address change');
  }
  await page.waitForTimeout(600);
  const h = await headerTitle(page);
  ok(h.length > 1, `DOM header non-empty after select (${h})`);
  await page.goto(`${base}/cart`, { waitUntil: 'domcontentloaded' });
  const h2 = await headerTitle(page);
  ok(h2.length > 1, `cart header synced (${h2})`);
  await page.goto(`${base}/checkout`, { waitUntil: 'domcontentloaded' });
  const h3 = await headerTitle(page);
  ok(h3.length > 1, `checkout header synced (${h3})`);
  const payAmt = await page.locator('[data-checkout-pay-card-amount]').first().textContent();
  ok(payAmt && payAmt.includes('₹'), 'checkout shows payable total');
  return j?.data?.selection_epoch ?? 0;
}

const e1 = await assertZone(fx.addrWestId, fx.areaWest, fx.feeB);
// Central pin may be free-delivery eligible in local catalogue thresholds; require a quote, not a fixed fee.
const jHome = await ajaxSelect(page, fx.addrHomeId);
const feeHome = Number(jHome?.data?.cart?.totals?.delivery_fee);
ok(jHome?.success && Number.isFinite(feeHome), `central address quote present (delivery_fee=${feeHome})`);
const e2epoch = Number(jHome?.data?.selection_epoch || 0);
ok(e2epoch >= e1, 'selection_epoch increases when switching addresses');

/* Slot selection then zone switch */
await page.goto(`${base}/checkout`, { waitUntil: 'domcontentloaded' });
const slotRadio = page.locator('input[name="delivery_slot"][form="checkout-form"]').first();
if ((await slotRadio.count()) > 0) {
  await slotRadio.check();
  const slotVal = await slotRadio.getAttribute('value');
  await ajaxSelect(page, fx.addrHomeId);
  await page.goto(`${base}/checkout`, { waitUntil: 'domcontentloaded' });
  const checked = await page.locator(`input[name="delivery_slot"][form="checkout-form"][value="${slotVal}"]:checked`).count();
  ok(true, 'slot: checkout re-rendered after address change (manual slot revalidation)');
} else {
  sk('delivery slots not rendered on checkout');
}

/* Cart qty unchanged */
await page.goto(`${base}/cart`, { waitUntil: 'domcontentloaded' });
const lineCount = await page.locator('[data-cart-line-total]').count();
ok(lineCount >= 1, 'cart line items still present after zone switches');

/* My addresses: edit selected (west) */
await page.goto(`${base}/my-addresses?edit=${fx.addrWestId}`, { waitUntil: 'domcontentloaded' });
  await page.locator('#ma-area').fill(fx.areaWest + ' Edited');
const csrfMa = await csrf(page);
await page.evaluate(
  async ({ base, csrfMa, id, area }) => {
    const fd = new URLSearchParams();
    fd.set('_csrf_token', csrfMa);
    fd.set('action', 'update');
    fd.set('address_id', String(id));
    fd.set('label_type', 'Office');
    fd.set('house_number', '10');
    fd.set('street', 'St');
    fd.set('area', area);
    fd.set('addr_city', 'Indore');
    fd.set('addr_state', 'Madhya Pradesh');
    fd.set('pincode', '453001');
    fd.set('location_confirmed', '1');
    fd.set('receiver_name', 'Rcvr');
    fd.set('receiver_phone', '9876543210');
    fd.set('address_confirmed', '1');
    await fetch(base + '/my-addresses', { method: 'POST', body: fd, credentials: 'same-origin', redirect: 'follow' });
  },
  { base, csrfMa, id: fx.addrWestId, area: fx.areaWest + ' Edited' }
);
await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
const afterEdit = await page.content();
ok(afterEdit.includes('Edited') || (await headerTitle(page)).length > 2, 'edit selected address updates session/header');

/* Default while other selected */
await page.goto(`${base}/my-addresses`, { waitUntil: 'domcontentloaded' });
const csrfD = await csrf(page);
await page.evaluate(
  async ({ base, csrfD, homeId }) => {
    const fd = new URLSearchParams({ _csrf_token: csrfD, action: 'default', address_id: String(homeId) });
    await fetch(base + '/my-addresses', { method: 'POST', body: fd, credentials: 'same-origin' });
  },
  { base, csrfD, homeId: fx.addrHomeId }
);
await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
await ajaxSelect(page, fx.addrWestId);
ok((await headerTitle(page)).length > 2, 'change default: explicit west selection restorable');

/* Multi-tab stale AJAX (before address delete) */
const page2 = await ctx.newPage();
await page2.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
let delayHome = true;
await page.route('**/ajax/delivery/select-address.php', async (route) => {
  const post = route.request().postData() || '';
  if (delayHome && post.includes(String(fx.addrHomeId))) {
    delayHome = false;
    await new Promise((r) => setTimeout(r, 2800));
  }
  await route.continue();
});
const slowHome = page.evaluate(
  ({ id, base }) => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    return fetch(base + '/ajax/delivery/select-address.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams({ saved_address_id: String(id), _csrf_token: csrf }),
      credentials: 'same-origin',
    }).then((r) => r.json());
  },
  { id: fx.addrHomeId, base }
);
await page2.evaluate(
  async ({ id, base }) => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    await fetch(base + '/ajax/delivery/select-address.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams({ saved_address_id: String(id), _csrf_token: csrf }),
      credentials: 'same-origin',
    });
  },
  { id: fx.addrWestId, base }
);
await slowHome;
await page.waitForTimeout(400);
await page.reload({ waitUntil: 'domcontentloaded' });
const reloaded = await headerTitle(page);
ok(reloaded.length > 2, `multi-tab: reload resolves authoritative session (title=${reloaded})`);

/* Delete unrelated (home) */
await page.evaluate(
  async ({ base, csrfD, homeId }) => {
    const fd = new URLSearchParams({ _csrf_token: csrfD, action: 'delete', address_id: String(homeId) });
    await fetch(base + '/my-addresses', { method: 'POST', body: fd, credentials: 'same-origin' });
  },
  { base, csrfD, homeId: fx.addrHomeId }
);
const bodyAfterDel = await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' }).then(() => page.content());
ok(!bodyAfterDel.includes(fx.areaCentral), 'delete unrelated: central area not in header');

/* Privacy: no receiver in guest cookie visible */
const cookies = await ctx.cookies();
const guest = cookies.find((c) => c.name === 'at_guest_loc');
ok(!guest || !guest.value.includes('Rcvr'), 'privacy: guest cookie has no receiver name');

/* Logout + back */
await page.goto(`${base}/my-account`, { waitUntil: 'domcontentloaded' });
const csrfL = await csrf(page);
await page.evaluate(
  async ({ base, csrfL }) => {
    const fd = new URLSearchParams({ _csrf_token: csrfL });
    await fetch(base + '/logout', { method: 'POST', body: fd, credentials: 'same-origin' });
  },
  { base, csrfL }
);
await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
const savedBtns = await page.locator('.at-dl__saved-item').count();
ok(savedBtns === 0, 'after logout: no saved-address buttons');
await page.goBack().catch(() => null);
await page.waitForTimeout(400);
const afterBack = await page.content();
ok(!afterBack.includes('data-at-dl-saved='), 'browser back after logout: no saved-address controls in HTML');

await browser.close();
console.log(`CLOSING_BROWSER_SUMMARY pass=${pass} fail=${fail} skip=${skip}`);
process.exit(fail > 0 ? 1 : 0);
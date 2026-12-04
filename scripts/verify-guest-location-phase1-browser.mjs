/**
 * Phase 1 delivery location — browser acceptance (Playwright / Chromium).
 * Env: AT_BASE (default http://127.0.0.1:8893)
 */
import { chromium } from 'playwright';

const base = process.env.AT_BASE || 'http://127.0.0.1:8893';
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const storefrontPaths = [
  ['/', 'home'],
  ['/shop', 'shop'],
  ['/category/vegetables', 'category'],
  ['/search?q=tomato', 'search'],
  ['/product/fresh-red-tomatoes', 'pdp'],
];

let pass = 0;
let fail = 0;
let skip = 0;

function ok(cond, label) {
  if (cond) {
    pass += 1;
    console.log(`OK: ${label}`);
  } else {
    fail += 1;
    console.log(`FAIL: ${label}`);
  }
}

function sk(label) {
  skip += 1;
  console.log(`SKIP: ${label}`);
}

function consentCookieValue() {
  const payload = { v: 1, t: Math.floor(Date.now() / 1000), a: false, m: false };
  const json = JSON.stringify(payload);
  const b64 = Buffer.from(json, 'utf8').toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  return b64;
}

async function waitForDeliveryModal(page, timeout = 12000) {
  const modal = page.locator('#at-delivery-modal');
  await modal.waitFor({ state: 'attached', timeout });
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (await modal.evaluate((el) => el.classList.contains('is-open'))) {
      return modal;
    }
    await page.waitForTimeout(120);
  }
  throw new Error('delivery modal did not open');
}

async function assertModalClosed(page) {
  const modal = page.locator('#at-delivery-modal');
  ok(!(await modal.evaluate((el) => el.classList.contains('is-open'))), 'modal closed');
}

async function openDeliveryFromHeader(page) {
  await page.evaluate(() => {
    const el = document.querySelector('[data-at-open-modal="#at-delivery-modal"]');
    if (el && el instanceof HTMLElement) {
      el.click();
    }
  });
  await page.waitForTimeout(350);
}

async function freshGuestContext(browser) {
  const ctx = await browser.newContext();
  await ctx.addCookies([
    {
      name: 'at_consent',
      value: consentCookieValue(),
      url: base.endsWith('/') ? base : `${base}/`,
    },
  ]);
  return ctx;
}

const browser = await chromium.launch({ headless: true });

/* --- Auto-open on eligible pages (fresh guest) --- */
{
  const ctx = await freshGuestContext(browser);
  for (const [path, name] of storefrontPaths) {
    const page = await ctx.newPage();
    await page.setViewportSize({ width: 390, height: 900 });
    let geoCalls = 0;
    await page.addInitScript(() => {
      if (!navigator.geolocation) return;
      const orig = navigator.geolocation.getCurrentPosition.bind(navigator.geolocation);
      navigator.geolocation.getCurrentPosition = (...args) => {
        window.__atGeoCalls = (window.__atGeoCalls || 0) + 1;
        orig(...args);
      };
    });
    try {
      await page.goto(`${base}${path}`, { waitUntil: 'domcontentloaded', timeout: 45000 });
      await waitForDeliveryModal(page);
      ok(true, `${name}: auto-open delivery modal for fresh guest`);
      geoCalls = await page.evaluate(() => window.__atGeoCalls || 0);
      ok(geoCalls === 0, `${name}: no automatic geolocation prompt on load`);
      const cfg = await page.locator('#at-dl-config').textContent();
      ok(cfg && cfg.includes('"autoOpen":true'), `${name}: autoOpen true in config`);
      const gpsCount = await page.locator('[data-at-dl-gps]').count();
      if (cfg && cfg.includes('"gpsEnabled":false')) {
        ok(gpsCount === 0, `${name}: GPS action hidden when gpsEnabled false`);
      } else if (gpsCount > 0) {
        ok(true, `${name}: GPS action visible when gpsEnabled true`);
      } else {
        sk(`${name}: GPS config/state unclear`);
      }
    } catch (e) {
      ok(false, `${name}: auto-open (${e.message})`);
    }
    await page.close();
  }
  await ctx.close();
}

/* --- Cart / checkout must not auto-open --- */
for (const [path, label] of [
  ['/cart', 'cart'],
  ['/checkout', 'checkout'],
]) {
  const ctx = await freshGuestContext(browser);
  const page = await ctx.newPage();
  await page.goto(`${base}${path}`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await page.waitForTimeout(800);
  const open = await page.locator('#at-delivery-modal').evaluate((el) => el.classList.contains('is-open'));
  ok(!open, `${label}: no auto-open`);
  const cfg = await page.locator('#at-dl-config').textContent();
  ok(cfg && cfg.includes('"autoOpen":false'), `${label}: autoOpen false in config`);
  await ctx.close();
}

/* --- Dismiss: close, backdrop, escape — no repeat same tab --- */
{
  const ctx = await freshGuestContext(browser);
  const page = await ctx.newPage();
  await page.setViewportSize({ width: 390, height: 900 });
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await waitForDeliveryModal(page);
  await page.locator('#at-delivery-modal [data-at-modal-close]').first().click();
  await page.waitForTimeout(400);
  await assertModalClosed(page);
  await page.goto(`${base}/category/vegetables`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await page.waitForTimeout(800);
  const reopen = await page.locator('#at-delivery-modal').evaluate((el) => el.classList.contains('is-open'));
  ok(!reopen, 'no auto-open after dismiss on same-tab navigation');
  await openDeliveryFromHeader(page);
  await page.waitForTimeout(400);
  ok(await page.locator('#at-delivery-modal').evaluate((el) => el.classList.contains('is-open')), 'manual header open works after dismiss');
  await page.keyboard.press('Escape');
  await page.waitForTimeout(300);
  await assertModalClosed(page);
  await openDeliveryFromHeader(page);
  await page.waitForTimeout(300);
  const box = await page.locator('#at-delivery-modal').boundingBox();
  if (box) {
    await page.mouse.click(box.x + 4, box.y + 4);
    await page.waitForTimeout(300);
    await assertModalClosed(page);
    ok(true, 'backdrop click dismisses modal');
  } else {
    sk('backdrop click (no bounding box)');
  }
  await ctx.close();
}

/* --- Manual selection updates header --- */
{
  const ctx = await freshGuestContext(browser);
  const page = await ctx.newPage();
  await page.setViewportSize({ width: 390, height: 900 });
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await waitForDeliveryModal(page);
  await page.locator('[data-at-dl-manual]').first().click();
  await page.locator('#at-dl-house').fill('9');
  await page.locator('#at-dl-area').fill('Browser Accept Area');
  await page.locator('#at-dl-pincode').fill('452010');
  await page.locator('[data-at-dl-save]').click();
  await page.waitForTimeout(1200);
  const title = await page.locator('[data-at-loc-title]').first().textContent();
  ok((title || '').includes('Browser Accept Area'), 'header title updates after manual save');
  await assertModalClosed(page);
  const cookies = await ctx.cookies(base);
  const guest = cookies.find((c) => c.name === 'at_guest_loc');
  ok(!!guest && guest.value.length < 4096, 'at_guest_loc cookie set after save');
  ok(!!guest && !guest.value.includes('Browser Accept Area'), 'cookie does not store area label in plain text');
  await ctx.close();
}

/* --- Consent banner interaction then auto-open --- */
{
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  const banner = page.locator('#at-consent');
  if ((await banner.count()) > 0 && (await banner.isVisible().catch(() => false))) {
    const accept = page.locator('[data-consent-accept]').first();
    if ((await accept.count()) > 0) {
      await accept.click();
      await page.waitForTimeout(600);
      await waitForDeliveryModal(page, 8000);
      ok(true, 'delivery modal opens after consent accept');
    } else {
      sk('consent banner visible but no accept control');
    }
  } else {
    sk('consent banner not shown (already consented or disabled)');
  }
  await ctx.close();
}

/* --- Responsive: open, scroll step, close, body scroll --- */
for (const w of widths) {
  const ctx = await freshGuestContext(browser);
  const page = await ctx.newPage();
  await page.setViewportSize({ width: w, height: 900 });
  try {
    await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await openDeliveryFromHeader(page);
    await page.waitForTimeout(400);
    const step = page.locator('.at-dl__step.is-active').first();
    ok((await step.count()) > 0, `responsive ${w}px: modal step visible`);
    await step.evaluate((el) => {
      el.scrollTop = Math.min(120, el.scrollHeight);
    });
    await page.locator('#at-delivery-modal [data-at-modal-close]').first().click();
    await page.waitForTimeout(250);
    const bodyLock = await page.evaluate(() => document.body.style.overflow === 'hidden' || document.documentElement.classList.contains('at-modal-open'));
    ok(!bodyLock, `responsive ${w}px: body scroll restored after close`);
  } catch (e) {
    ok(false, `responsive ${w}px: ${e.message}`);
  }
  await ctx.close();
}

/* --- Logged-in customer: no auto-open --- */
{
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  await page.goto(`${base}/login`, { waitUntil: 'domcontentloaded', timeout: 45000 }).catch(() => null);
  sk('logged-in auto-open skip (OTP login not automated in Phase 1 acceptance)');
  await ctx.close();
}

await browser.close();

console.log(`P1_BROWSER_SUMMARY pass=${pass} fail=${fail} skip=${skip}`);
process.exit(fail > 0 ? 1 : 0);
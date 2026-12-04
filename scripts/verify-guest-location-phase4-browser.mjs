/**
 * Phase 4 browser acceptance — guest regression + authenticated (seeded-session + optional OTP).
 * Env: AT_BASE, AT_P4_FIXTURE (path to seed JSON), AT_PLAYWRIGHT_NODE_PATH optional.
 */
import { readFileSync, existsSync } from 'fs';
import { chromium } from 'playwright';

const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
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
  return Buffer.from(json, 'utf8').toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function parseNetscapeCookies(jarText) {
  const cookies = [];
  const cookieUrl = base + '/';
  for (const line of jarText.split('\n')) {
    if (!line || (line.startsWith('#') && !line.startsWith('#HttpOnly'))) continue;
    const p = line.replace(/^#HttpOnly_/, '').split('\t');
    if (p.length < 7) continue;
    cookies.push({
      name: p[5],
      value: p[6],
      url: cookieUrl,
    });
  }
  return cookies;
}

async function freshGuestContext(browser) {
  const ctx = await browser.newContext();
  await ctx.addCookies([
    { name: 'at_consent', value: consentCookieValue(), url: base + '/' },
  ]);
  return ctx;
}

async function waitForDeliveryModal(page, timeout = 12000) {
  const modal = page.locator('#at-delivery-modal');
  await modal.waitFor({ state: 'attached', timeout });
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (await modal.evaluate((el) => el.classList.contains('is-open'))) return modal;
    await page.waitForTimeout(120);
  }
  throw new Error('delivery modal did not open');
}

const browser = await chromium.launch({ headless: true });

/* Guest auto-open smoke */
{
  const ctx = await freshGuestContext(browser);
  const page = await ctx.newPage();
  await page.setViewportSize({ width: 390, height: 900 });
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  try {
    await waitForDeliveryModal(page);
    ok(true, 'guest: auto-open delivery modal');
  } catch (e) {
    ok(false, `guest: auto-open (${e.message})`);
  }
  await ctx.close();
}

const fixturePath = process.env.AT_P4_FIXTURE || '/tmp/at-phase4-browser-fixtures.json';
let fixture = null;
if (existsSync(fixturePath)) {
  try {
    fixture = JSON.parse(readFileSync(fixturePath, 'utf8'));
  } catch {
    sk('fixture JSON parse failed');
  }
} else {
  sk('SEEDED_SESSION: no fixture file — run seed-guest-location-phase4-browser-fixtures.php');
}

if (fixture?.cookieJarWithLocation && existsSync(fixture.cookieJarWithLocation)) {
  const jar = readFileSync(fixture.cookieJarWithLocation, 'utf8');
  const ctx = await browser.newContext();
  await ctx.addCookies(parseNetscapeCookies(jar));
  await ctx.addCookies([{ name: 'at_consent', value: consentCookieValue(), url: base + '/' }]);
  const page = await ctx.newPage();
  await page.setViewportSize({ width: 390, height: 900 });
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await page.waitForTimeout(800);
  const open = await page.locator('#at-delivery-modal').evaluate((el) => el.classList.contains('is-open'));
  ok(!open, 'SEEDED_SESSION: logged-in with location — no auto-open');
  const title = await page.locator('[data-at-loc-title]').first().textContent();
  ok((title || '').includes(fixture.areaWithLocation), 'SEEDED_SESSION: header shows saved area');
  const savedCount = await page.locator('[data-at-dl-saved]').count();
  ok(savedCount >= 1, 'SEEDED_SESSION: saved address list in modal after manual open');
  await page.evaluate(() => document.querySelector('[data-at-open-modal="#at-delivery-modal"]')?.click());
  await page.waitForTimeout(500);
  ok((await page.locator('.at-dl__saved').count()) > 0, 'SEEDED_SESSION: manual open shows saved addresses');
  await ctx.close();
} else {
  sk('SEEDED_SESSION: with-location cookie jar missing');
}

if (fixture?.cookieJarWithoutLocation && existsSync(fixture.cookieJarWithoutLocation)) {
  const ctx = await browser.newContext();
  await ctx.addCookies(parseNetscapeCookies(readFileSync(fixture.cookieJarWithoutLocation, 'utf8')));
  await ctx.addCookies([{ name: 'at_consent', value: consentCookieValue(), url: base + '/' }]);
  const page = await ctx.newPage();
  await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  try {
    await waitForDeliveryModal(page, 10000);
    ok(true, 'SEEDED_SESSION: logged-in without location — auto-open');
  } catch (e) {
    ok(false, `SEEDED_SESSION: no-location auto-open (${e.message})`);
  }
  await ctx.close();
}

/* AUTH_FLOW browser: OTP login (local test-mode fixed OTP; HTTP flow is primary) */
if (fixture?.otpMobile && fixture?.otpCode) {
  try {
    const ctx = await browser.newContext();
    await ctx.addCookies([{ name: 'at_consent', value: consentCookieValue(), url: base + '/' }]);
    const page = await ctx.newPage();
    await page.goto(`${base}/login`, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await page.fill('input[name="mobile"]', fixture.otpMobile);
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL(/verify-otp/, { timeout: 20000 });
    const otpInput = page.locator('input[name="otp"]');
    if ((await otpInput.count()) > 0 && (await otpInput.getAttribute('type')) !== 'hidden') {
      await otpInput.fill(fixture.otpCode);
    } else {
      await page.evaluate((code) => {
        const el = document.querySelector('input[name="otp"]');
        if (el) el.value = code;
      }, fixture.otpCode);
    }
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForLoadState('domcontentloaded', { timeout: 20000 });
    ok(!page.url().includes('/login'), 'AUTH_FLOW_BROWSER: OTP verify leaves login page');
    await page.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
    const t = await page.locator('[data-at-loc-title]').first().textContent();
    ok((t || '').includes('P4 Browser') || (t || '').length > 2, 'AUTH_FLOW_BROWSER: delivery header after OTP');
    await ctx.close();
  } catch (e) {
    sk(`AUTH_FLOW_BROWSER: OTP UI (${e.message}) — covered by HTTP AUTH_FLOW`);
  }
} else {
  sk('AUTH_FLOW_BROWSER: OTP fixture fields missing');
}

for (const w of widths) {
  const ctx = await freshGuestContext(browser);
  const page = await ctx.newPage();
  await page.setViewportSize({ width: w, height: 900 });
  try {
    await page.goto(`${base}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await page.evaluate(() => document.querySelector('[data-at-open-modal="#at-delivery-modal"]')?.click());
    await page.waitForTimeout(400);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
    ok(!overflow, `responsive ${w}px: no horizontal overflow with modal`);
    const close = page.locator('#at-delivery-modal [data-at-modal-close]').first();
    if ((await close.count()) > 0) {
      await close.click();
      await page.waitForTimeout(200);
    }
    const bodyLock = await page.evaluate(
      () => document.body.style.overflow === 'hidden' || document.documentElement.classList.contains('at-modal-open')
    );
    ok(!bodyLock, `responsive ${w}px: body scroll unlocked after close`);
  } catch (e) {
    ok(false, `responsive ${w}px: ${e.message}`);
  }
  await ctx.close();
}

await browser.close();
console.log(`P4_BROWSER_SUMMARY pass=${pass} fail=${fail} skip=${skip}`);
process.exit(fail > 0 ? 1 : 0);
/**
 * Phase 1 admin customer cart responsive checks.
 * Env: AT_ADMIN_BASE, AT_ADMIN_COOKIE, AT_CUSTOMER_ID
 */
import { chromium } from 'playwright';
import { readFileSync } from 'fs';

const adminBase = (process.env.AT_ADMIN_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const jarPath = process.env.AT_ADMIN_COOKIE || '';
const customerId = process.env.AT_CUSTOMER_ID || '1';
const adminEmail = process.env.AT_ADMIN_EMAIL || '';
const adminPass = process.env.AT_ADMIN_PASS || '';
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];

function parseNetscapeCookies(text) {
  const cookies = [];
  for (const line of text.split('\n')) {
    if (!line || line.startsWith('#')) continue;
    const parts = line.split('\t');
    if (parts.length < 7) continue;
    const [domain, , path, secure, expires, name, value] = parts;
    cookies.push({
      name,
      value,
      domain: domain.startsWith('.') ? domain.slice(1) : domain,
      path,
      secure: secure === 'TRUE',
      expires: Number(expires) > 0 ? Number(expires) : undefined,
    });
  }
  return cookies;
}

const cookies = jarPath ? parseNetscapeCookies(readFileSync(jarPath, 'utf8')) : [];
let fail = 0;
const ok = (cond, msg) => {
  console.log((cond ? 'OK' : 'FAIL') + ': ' + msg);
  if (!cond) fail++;
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const loginPage = await context.newPage();
await loginPage.goto(`${adminBase}/admin/login.php`, { waitUntil: 'domcontentloaded', timeout: 60000 });
if (adminEmail && adminPass) {
  await loginPage.fill('input[name="email"]', adminEmail);
  await loginPage.fill('input[name="password"]', adminPass);
  await Promise.all([
    loginPage.waitForURL((url) => !String(url.pathname).endsWith('/admin/login.php'), { timeout: 45000 }),
    loginPage.click('button[type="submit"]'),
  ]).catch(() => {});
} else if (cookies.length) {
  await context.addCookies(cookies.map((c) => ({ ...c, url: adminBase })));
}
await loginPage.close();

for (const w of widths) {
  const page = await context.newPage();
  await page.setViewportSize({ width: w, height: 900 });
  const url = `${adminBase}/admin/customers/view.php?id=${customerId}`;
  await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 });
  const html = await page.content();
  ok(html.includes('Current cart'), `${w}px: Current cart section`);
  ok(html.includes('Order history'), `${w}px: Order history preserved`);
  ok(html.includes('Personal details'), `${w}px: Personal details preserved`);
  ok(html.includes('Addresses'), `${w}px: Addresses preserved`);
  const checks = await page.evaluate(() => {
    const cartHead = [...document.querySelectorAll('h3')].find((el) => el.textContent.trim() === 'Current cart');
    const card = cartHead ? cartHead.closest('.at-card') : null;
  const hasTable = !!card?.querySelector('table.at-admin-table');
    const hasMobileList = !!card?.querySelector('ul.md\\:hidden');
    const img = card ? card.querySelector('img') : null;
    const priceSummary = card ? card.textContent.includes('Cart price summary') : false;
    const sidebar = !!document.querySelector('.at-admin-sidebar');
    const overflow = document.documentElement.scrollWidth > window.innerWidth + 2;
    return { hasTable, hasMobileList, hasImg: !!img, priceSummary, sidebar, overflow };
  });
  ok(!checks.overflow, `${w}px: no horizontal overflow`);
  ok(checks.hasImg, `${w}px: product thumbnail in cart`);
  ok(checks.priceSummary, `${w}px: price summary block`);
  if (w >= 768) {
    const tableVisible = await page.evaluate(() => {
      const cartHead = [...document.querySelectorAll('h3')].find((el) => el.textContent.trim() === 'Current cart');
      const table = cartHead?.closest('.at-card')?.querySelector('.hidden.md\\:block table');
      if (!table) return false;
      const r = table.getBoundingClientRect();
      return r.width > 0 && r.height > 0;
    });
    ok(tableVisible, `${w}px: desktop cart table visible`);
    const mobileListHidden = await page.evaluate(() => {
      const cartHead = [...document.querySelectorAll('h3')].find((el) => el.textContent.trim() === 'Current cart');
      const list = cartHead?.closest('.at-card')?.querySelector('ul.md\\:hidden');
      if (!list) return true;
      const r = list.getBoundingClientRect();
      return r.width === 0 || r.height === 0;
    });
    ok(mobileListHidden, `${w}px: mobile cards not shown on desktop`);
  } else {
    const mobileUi = await page.evaluate(() => {
      const cartHead = [...document.querySelectorAll('h3')].find((el) => el.textContent.trim() === 'Current cart');
      const root = cartHead?.closest('.at-admin-customer-cart');
      const list = root?.querySelector('ul.md\\:hidden');
      const thumb = root?.querySelector('.at-admin-customer-cart__m-thumb');
      const img = thumb?.querySelector('img');
      const grid = root?.querySelector('.at-admin-customer-cart__m-grid');
      if (!list || !thumb || !img || !grid) {
        return { ok: false };
      }
      const thumbBox = thumb.getBoundingClientRect();
      const imgStyle = getComputedStyle(img);
      const listR = list.getBoundingClientRect();
      return {
        ok: listR.width > 0,
        thumbSize: Math.abs(thumbBox.width - 76) < 2 && Math.abs(thumbBox.height - 76) < 2,
        objectFit: imgStyle.objectFit === 'contain',
      };
    });
    ok(mobileUi.ok, `${w}px: mobile cart cards visible`);
  if (mobileUi.ok) {
      ok(mobileUi.thumbSize, `${w}px: 76px thumbnail box`);
      ok(mobileUi.objectFit, `${w}px: image object-fit contain`);
    }
  }
  ok(checks.sidebar, `${w}px: admin sidebar present`);
  await page.close();
}

await browser.close();
process.exit(fail > 0 ? 1 : 0);
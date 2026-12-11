/**
 * Phase 2 admin customer cart activity responsive checks.
 * Env: AT_ADMIN_BASE, AT_ADMIN_COOKIE, AT_CUSTOMER_ID, AT_ADMIN_EMAIL, AT_ADMIN_PASS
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
  ok(html.includes('Current cart'), `${w}px: Current cart section unchanged`);
  ok(html.includes('Cart activity'), `${w}px: Cart activity section present`);
  ok(html.includes('Order history'), `${w}px: Order history after activity`);

  const idx = await page.evaluate(() => {
    const textOf = (el) => (el ? el.textContent || '' : '');
    const current = [...document.querySelectorAll('summary, h3')].find(
      (el) => textOf(el).trim().startsWith('Current cart') || textOf(el).trim() === 'Current cart',
    );
    const activity = [...document.querySelectorAll('summary')].find((el) => textOf(el).includes('Cart activity'));
    const history = [...document.querySelectorAll('h3')].find((el) => textOf(el).trim() === 'Order history');
    const pos = (node) => {
      if (!node) return -1;
      const all = [...document.body.querySelectorAll('*')];
      return all.indexOf(node.closest('.at-card, details, div') || node);
    };
    return { current: pos(current), activity: pos(activity), history: pos(history) };
  });
  ok(idx.current >= 0 && idx.activity > idx.current, `${w}px: activity below Current cart`);
  ok(idx.history > idx.activity, `${w}px: Order history below Cart activity`);

  const activityChecks = await page.evaluate(() => {
    const summary = [...document.querySelectorAll('summary')].find((el) =>
      (el.textContent || '').includes('Cart activity'),
    );
    const details = summary?.closest('details');
    const openByDefault = details?.hasAttribute('open');
    const thumb = details?.querySelector('.at-admin-customer-cart__m-thumb img');
    const thumbBox = details?.querySelector('.at-admin-customer-cart__m-thumb');
    let thumbSizeOk = true;
    let objectFitOk = true;
    if (thumb && thumbBox && window.innerWidth < 768) {
      const r = thumbBox.getBoundingClientRect();
      thumbSizeOk = Math.abs(r.width - 76) < 2 && Math.abs(r.height - 76) < 2;
      objectFitOk = getComputedStyle(thumb).objectFit === 'contain';
    }
    const overflow = document.documentElement.scrollWidth > window.innerWidth + 2;
    return { openByDefault, hasDetails: !!details, overflow, thumbSizeOk, objectFitOk, hasThumbOrEmpty: !!details };
  });
  ok(!activityChecks.openByDefault, `${w}px: Cart activity collapsed by default`);
  ok(!activityChecks.overflow, `${w}px: no horizontal overflow`);
  if (w < 768 && activityChecks.hasDetails) {
    const hasEvents = html.includes('at-admin-customer-cart__m-card');
    if (hasEvents) {
      ok(activityChecks.thumbSizeOk, `${w}px: activity 76px thumbnail`);
      ok(activityChecks.objectFitOk, `${w}px: activity object-fit contain`);
    }
  }

  if (html.includes('Load more activity')) {
    const beforeUrl = page.url();
    await page.click('a[href*="activity_before_id="]');
    await page.waitForLoadState('networkidle');
    ok(page.url() !== beforeUrl, `${w}px: Load more navigates with activity_before`);
    ok((await page.content()).includes('Cart activity'), `${w}px: activity after pagination`);
  }

  await page.close();
}

await browser.close();
process.exit(fail > 0 ? 1 : 0);
/**
 * Order-details status presentation — browser acceptance at standard viewports.
 *
 * Local: php8.3 scripts/seed-order-detail-status-fixtures.php
 *        AT_ORDER_STATUS_FIXTURE=/tmp/at-order-status-fixtures.json node scripts/verify-order-detail-status-presentation.mjs
 *
 * Production smoke (cancelled reference order):
 *   AT_BASE=https://veggietokri.com AT_PROD_ORDER=VT-261204-59F49A AT_PROD_MOBILE=9999955555 AT_PROD_OTP=123456 node scripts/verify-order-detail-status-presentation.mjs
 */
import { readFileSync, existsSync, unlinkSync, rmSync } from 'fs';
import path from 'path';
import { fileURLToPath, pathToFileURL } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const pwMod = await import(
  pathToFileURL(path.join(root, 'storage/acceptance-tools/node_modules/playwright/index.js')).href
);
const chromium = pwMod.chromium || pwMod.default?.chromium;

const fixturePath = process.env.AT_ORDER_STATUS_FIXTURE || '/tmp/at-order-status-fixtures.json';
const prodOnly = Boolean(process.env.AT_PROD_ORDER);
let fx = null;
if (!prodOnly && existsSync(fixturePath) && fixturePath !== '/dev/null') {
  fx = JSON.parse(readFileSync(fixturePath, 'utf8'));
}
const base = (process.env.AT_BASE || fx?.base || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const shotDir = process.env.AT_ORDER_STATUS_SHOTS || '/tmp/at-order-status-shots';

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

async function prodLogin(context, page) {
  const mobile = process.env.AT_PROD_MOBILE || '9999955555';
  const otp = process.env.AT_PROD_OTP || '123456';
  await page.goto(`${base}/login`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.fill('input[name="mobile"]', mobile);
  await page.getByRole('button', { name: /send otp/i }).click();
  await page.waitForURL(/verify-otp/, { timeout: 30000 });
  const digits = page.locator('input[aria-label^="Digit"]');
  const n = await digits.count();
  if (n >= 6) {
    for (let i = 0; i < 6; i++) await digits.nth(i).fill(otp[i]);
  } else {
    await page.locator('input[name="otp"]').fill(otp);
  }
  await page.getByRole('button', { name: /verify/i }).click();
  await page.waitForLoadState('domcontentloaded', { timeout: 60000 });
}

async function assertOrderDetail(page, label, expectations) {
  const header = page.locator('.at-order-detail__header');
  const badges = page.locator('.at-order-detail__badges--header');
  const orderPill = badges.locator('.at-status').first();
  const payBadge = badges.locator('.at-order-detail__pay-badge');

  const pillVisible = await orderPill.evaluate((el) => {
    const s = window.getComputedStyle(el);
    return s.display !== 'none' && s.visibility !== 'hidden' && el.offsetParent !== null;
  }).catch(() => false);
  ok(pillVisible, `${label}: order status pill visible`);

  const pillText = ((await orderPill.textContent()) || '').trim();
  if (expectations.orderStatusRe) {
    ok(expectations.orderStatusRe.test(pillText), `${label}: order pill "${pillText}"`);
  }

  if (expectations.paymentRe) {
    const payText = ((await payBadge.textContent()) || '').trim();
    ok(expectations.paymentRe.test(payText), `${label}: payment chip "${payText}"`);
  }

  const headerHtml = (await header.innerHTML().catch(() => '')) || '';
  const hasExpectedDelivery = /Expected delivery:/i.test(headerHtml);
  ok(hasExpectedDelivery === !!expectations.expectHeaderDelivery, `${label}: header expected delivery ${expectations.expectHeaderDelivery ? 'shown' : 'hidden'}`);

  const statusCard = page.locator('.at-order-status-card');
  const cardText = ((await statusCard.textContent()) || '');
  if (expectations.expectCardSchedule !== undefined) {
    const hasScheduled = /Scheduled delivery|Expected by/i.test(cardText);
    ok(
      hasScheduled === expectations.expectCardSchedule,
      `${label}: status card schedule ${expectations.expectCardSchedule ? 'present' : 'absent'}`
    );
  }

  const retry = page.locator('[data-at-retry-payment], .at-order-retry-pay__btn');
  ok((await retry.count()) === (expectations.retryCount ?? 0), `${label}: retry/pay CTA count ${expectations.retryCount ?? 0}`);

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 2);
  ok(overflow, `${label}: no horizontal overflow`);
}

async function runWidths(context, orderId, label, expectations, capture) {
  for (const w of widths) {
    const page = await context.newPage({ viewport: { width: w, height: 900 } });
    await page.goto(`${base}/order-details?id=${encodeURIComponent(orderId)}`, {
      waitUntil: 'domcontentloaded',
      timeout: 90000,
    });
    await assertOrderDetail(page, `${label} @${w}px`, expectations);
    if (capture && w === 390) {
      await page.screenshot({ path: `${shotDir}/${capture}.png`, fullPage: false });
    }
    await page.close();
  }
}

try {
  rmSync(shotDir, { recursive: true, force: true });
} catch {
  /* ignore */
}

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();

if (!prodOnly && fx?.cookieJar && existsSync(fx.cookieJar)) {
  await context.addCookies(parseJar(readFileSync(fx.cookieJar, 'utf8')));
  const o = fx.orders;
  await runWidths(context, o.cancelled_pending, 'cancelled+pending', {
    orderStatusRe: /cancelled/i,
    paymentRe: /^Payment:\s*Pending$/i,
    expectHeaderDelivery: false,
    expectCardSchedule: false,
    retryCount: 0,
  }, 'cancelled-pending-390');
  await runWidths(context, o.cancelled_paid, 'cancelled+paid', {
    orderStatusRe: /cancelled/i,
    paymentRe: /^Payment:\s*Paid$/i,
    expectHeaderDelivery: false,
    expectCardSchedule: false,
    retryCount: 0,
  }, null);
  await runWidths(context, o.confirmed, 'confirmed+paid', {
    orderStatusRe: /confirmed/i,
    paymentRe: /^Payment:\s*Paid$/i,
    expectHeaderDelivery: true,
    expectCardSchedule: true,
    retryCount: 0,
  }, null);
  await runWidths(context, o.pending_payment, 'pending_payment', {
    orderStatusRe: /pending/i,
    paymentRe: /^Payment:\s*Pending$/i,
    expectHeaderDelivery: true,
    retryCount: 1,
  }, null);
  await runWidths(context, o.payment_failed, 'payment_failed', {
    orderStatusRe: /failed/i,
    paymentRe: /^Payment:\s*Failed$/i,
    expectHeaderDelivery: true,
    retryCount: 1,
  }, null);

  const page = await context.newPage();
  await page.goto(`${base}/my-orders`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  const listText = (await page.content()) || '';
  ok(/cancelled/i.test(listText), 'my-orders lists cancelled status');
  await page.close();
} else if (prodOnly) {
  const page = await context.newPage();
  await prodLogin(context, page);
  await page.close();
  await runWidths(context, process.env.AT_PROD_ORDER, 'prod cancelled ref', {
    orderStatusRe: /cancelled/i,
    paymentRe: /^Payment:/i,
    expectHeaderDelivery: false,
    expectCardSchedule: false,
    retryCount: 0,
  }, 'prod-cancelled-390');
} else {
  console.log('FAIL: no fixtures — run seed-order-detail-status-fixtures.php or set AT_PROD_ORDER');
  fail++;
}

await browser.close();

if (existsSync(shotDir)) {
  try {
    rmSync(shotDir, { recursive: true, force: true });
  } catch {
    /* ignore */
  }
}

console.log(`\nOrder status presentation: ${pass} ok, ${fail} fail`);
process.exit(fail > 0 ? 1 : 0);
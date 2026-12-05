/**
 * Subscription payment page — responsive layout + simulate flows (no real gateway).
 *
 * php8.3 scripts/seed-subscription-payment-layout-fixture.php
 * AT_SUB_PAY_FIXTURE=/tmp/at-subscription-payment-layout-fixture.json node scripts/verify-subscription-payment-layout.mjs
 */
import { readFileSync, existsSync, rmSync } from 'fs';
import path from 'path';
import { fileURLToPath, pathToFileURL } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const pwPath = path.join(root, 'storage/acceptance-tools/node_modules/playwright/index.js');
if (!existsSync(pwPath)) {
  console.error('Playwright missing at', pwPath);
  process.exit(2);
}
const pwMod = await import(pathToFileURL(pwPath).href);
const chromium = pwMod.chromium || pwMod.default?.chromium;

const fixturePath =
  process.env.AT_SUB_PAY_FIXTURE || '/tmp/at-subscription-payment-layout-fixture.json';
const fx = JSON.parse(readFileSync(fixturePath, 'utf8'));
const base = String(fx.base).replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1280, 1440, 1920];
const shotDir = process.env.AT_SUB_PAY_SHOTS || '/tmp/at-subscription-payment-layout-shots';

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

async function login(page) {
  await page.goto(`${base}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.fill('input[name="mobile"]', fx.mobile);
  await page.getByRole('button', { name: /send otp/i }).click();
  await page.waitForURL(/verify-otp/, { timeout: 30000 });
  const digits = page.locator('input[aria-label^="Digit"]');
  const n = await digits.count();
  const otp = String(fx.otp);
  if (n >= 6) {
    for (let i = 0; i < 6; i++) await digits.nth(i).fill(otp[i]);
  } else {
    await page.locator('input[name="otp"]').fill(otp);
  }
  await page.getByRole('button', { name: /verify/i }).click();
  await page.waitForLoadState('domcontentloaded', { timeout: 60000 });
}

async function assertLayout(page, w) {
  const card = page.locator('.at-payment-page .at-card').first();
  const payCard = page.locator('.at-checkout-pay__card').first();
  ok((await card.count()) === 1, `${w}px: payment card present`);
  ok((await payCard.count()) === 1, `${w}px: checkout pay summary present`);

  const overflow = await page.evaluate(() => {
    const doc = document.documentElement;
    const main = document.querySelector('main') || document.body;
    const cardEl = document.querySelector('.at-payment-page .at-card');
  const overflows = {
      docX: doc.scrollWidth > doc.clientWidth + 1,
      mainX: main.scrollWidth > main.clientWidth + 1,
      cardClip: cardEl
        ? cardEl.scrollWidth > cardEl.clientWidth + 1
        : false,
    };
    const amount = document.querySelector('.at-checkout-pay__amount');
    const deliveries = document.querySelector('.at-checkout-pay__row:nth-child(2) .at-checkout-pay__value');
    const amountBox = amount?.getBoundingClientRect();
    const cardBox = cardEl?.getBoundingClientRect();
    overflows.amountVisible =
      !!amountBox &&
      !!cardBox &&
      amountBox.right <= cardBox.right + 1 &&
      amountBox.left >= cardBox.left - 1;
    overflows.deliveriesVisible = deliveries ? deliveries.textContent.trim().length > 0 : false;
    return overflows;
  });

  ok(!overflow.docX, `${w}px: no document horizontal overflow`);
  ok(!overflow.mainX, `${w}px: no main horizontal overflow`);
  ok(!overflow.cardClip, `${w}px: card content not wider than card`);
  ok(overflow.amountVisible, `${w}px: amount due visible in card`);
  ok(overflow.deliveriesVisible, `${w}px: deliveries value present`);

  if (process.env.AT_SUB_PAY_SHOTS) {
    await page.screenshot({ path: path.join(shotDir, `sub-pay-${w}.png`), fullPage: true });
  }
}

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
const page = await context.newPage();

try {
  await login(page);
  await page.goto(fx.payment_url, { waitUntil: 'networkidle', timeout: 90000 });
  ok(page.url().includes('/subscription-payment'), 'landed on subscription payment');

  for (const w of widths) {
    await page.setViewportSize({ width: w, height: w < 768 ? 844 : 900 });
    await page.goto(fx.payment_url, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await assertLayout(page, w);
  }

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(fx.payment_url, { waitUntil: 'domcontentloaded', timeout: 60000 });
  const failBtn = page.locator('#at-pay-simulate button[data-outcome="fail"]');
  const simWrap = page.locator('#at-pay-simulate');
  if ((await simWrap.count()) > 0) {
    await failBtn.click();
    await page.waitForURL(/failed=1/, { timeout: 30000 });
    ok(page.url().includes('failed=1'), 'simulate failure redirects with failed=1');
    ok((await page.locator('.at-alert--warning').count()) > 0, 'failure warning shown');

    await page.goto(fx.payment_url, { waitUntil: 'domcontentloaded', timeout: 60000 });
    page.once('dialog', (d) => d.accept());
    await page.locator('#at-pay-simulate button[data-outcome="success"]').click();
    await page.waitForURL(/subscription-details/, { timeout: 45000 });
    ok(page.url().includes('/subscription-details'), 'simulate success redirects to subscription details');
  } else {
    ok(false, 'simulate controls present (gateway mode — skip simulate flow)');
  }
} finally {
  await browser.close();
  if (process.env.AT_SUB_PAY_SHOTS && existsSync(shotDir)) {
    rmSync(shotDir, { recursive: true, force: true });
    console.log('Cleaned screenshot dir');
  }
}

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
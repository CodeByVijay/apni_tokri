/**
 * Subscription plan editor — responsive + live smart pricing + delivery policies.
 *
 * Env: AT_PLAN_EDITOR_FIXTURE, AT_ADMIN_BASE, AT_ADMIN_EMAIL, AT_ADMIN_PASS
 */
import { readFileSync, existsSync } from 'fs';
import path from 'path';
import { fileURLToPath, pathToFileURL } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const pwPath = path.join(root, 'storage/acceptance-tools/node_modules/playwright/index.js');
if (!existsSync(pwPath)) {
  console.error('SKIP: Playwright missing at', pwPath);
  process.exit(2);
}
const pwMod = await import(pathToFileURL(pwPath).href);
const chromium = pwMod.chromium || pwMod.default?.chromium;

const fixturePath =
  process.env.AT_PLAN_EDITOR_FIXTURE || '/tmp/at-subscription-plan-editor-browser-fixture.json';
const fx = JSON.parse(readFileSync(fixturePath, 'utf8'));
const adminBase = String(process.env.AT_ADMIN_BASE || fx.base || 'http://localhost/veggie_tokri').replace(/\/$/, '');
const email = process.env.AT_ADMIN_EMAIL || 'admin@apnitokri.local';
const pass = process.env.AT_ADMIN_PASS || 'Admin12345';
const planId = Number(fx.plan_id);
const widths = [320, 360, 390, 430, 768, 1024, 1280, 1440, 1920];

let pass = 0;
let fail = 0;
const ok = (c, l) => {
  if (c) {
    pass++;
    console.log(`OK: ${l}`);
  } else {
    fail++;
    console.log(`FAIL: ${l}`);
  }
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const loginPage = await context.newPage();
await loginPage.goto(`${adminBase}/admin/login.php`, { waitUntil: 'domcontentloaded', timeout: 60000 });
await loginPage.fill('input[name="email"]', email);
await loginPage.fill('input[name="password"]', pass);
await Promise.all([
  loginPage.waitForURL((url) => !String(url.pathname).endsWith('/admin/login.php'), { timeout: 45000 }),
  loginPage.click('button[type="submit"]'),
]).catch(() => {});
await loginPage.close();

const editUrl = `${adminBase}/admin/subscriptions/plan-edit.php?id=${planId}`;
ok(planId !== 6, 'fixture plan id is not 6');

for (const w of widths) {
  const page = await context.newPage();
  await page.setViewportSize({ width: w, height: w < 768 ? 860 : 980 });
  await page.goto(editUrl, { waitUntil: 'networkidle', timeout: 90000 });
  ok(page.url().includes('plan-edit.php'), `${w}px: plan editor loads`);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
  ok(!overflow, `${w}px: no horizontal overflow`);
  ok((await page.locator('[data-sp-financial-panel]').count()) > 0, `${w}px: financial panel present`);
  ok((await page.locator('[data-sp-mode-help]').count()) > 0, `${w}px: delivery mode help`);

  await page.fill('#sp-price', '1099');
  await page.fill('#sp-allowance', '200');
  await page.waitForFunction(() => {
    const el = document.querySelector('[data-sp-fin="estimated_profit_inr"]');
    return el && el.textContent && el.textContent !== '—' && !el.textContent.includes('0.00');
  }, { timeout: 15000 });
  const profit = await page.locator('[data-sp-fin="estimated_profit_inr"]').innerText();
  ok(profit !== '—', `${w}px: live AJAX updates profit (${profit.trim()})`);

  await page.selectOption('#sp-delivery-mode', 'collected_upfront');
  await page.waitForTimeout(150);
  const methodVisible = await page.locator('[data-sp-delivery-group="method"]').isVisible();
  ok(methodVisible, `${w}px: upfront shows charge method group`);
  const modeHelp = await page.locator('[data-sp-mode-help]').innerText();
  ok(modeHelp.includes('subscrib'), `${w}px: upfront help text`);

  await page.selectOption('#sp-delivery-method', 'fixed_per_delivery');
  await page.fill('#sp-delivery-fixed', '30');
  const fixedVisible = await page.locator('[data-sp-delivery-group="fixed"]').isVisible();
  ok(fixedVisible, `${w}px: fixed charge inputs visible`);

  await page.selectOption('#sp-delivery-method', 'zone_deterministic');
  const zoneNote = await page.locator('[data-sp-delivery-group="zone-note"]').isVisible();
  ok(zoneNote, `${w}px: zone note visible`);

  await page.selectOption('#sp-delivery-mode', 'deduct_from_allowance');
  await page.selectOption('#sp-delivery-method', 'fixed_per_delivery');
  const deductVisible = await page.locator('[data-sp-delivery-group="deduct"]').isVisible();
  ok(deductVisible, `${w}px: deduct summary visible`);

  await page.selectOption('#sp-delivery-mode', 'included_in_plan');
  const methodHidden = !(await page.locator('[data-sp-delivery-group="method"]').isVisible());
  ok(methodHidden, `${w}px: included hides charge method`);

  if (w === 1024) {
    await page.selectOption('#sp-frequency', 'custom_interval');
    await page.fill('#sp-interval', '3');
    await page.fill('#sp-calendar', '30');
    await page.fill('#sp-delivery-count', '7');
    await page.waitForFunction(() => {
      const chips = document.querySelectorAll('.at-sub-plan-schedule-chip');
      return chips.length === 7 && chips[0].textContent.includes('Dec');
    }, { timeout: 15000 });
    const chipTexts = await page.locator('.at-sub-plan-schedule-chip').allTextContents();
    ok(chipTexts.length === 7, `${w}px: custom 3-day interval shows 7 sample chips`);
    ok(chipTexts[0] !== chipTexts[1], `${w}px: chips are not consecutive daily dates`);
    const freqMeta = await page.locator('[data-sp-schedule-frequency]').innerText();
    ok(/every 3 days/i.test(freqMeta), `${w}px: schedule meta shows every 3 days`);
    const summaryFreq = await page.locator('[data-sp-summary-frequency]').innerText();
    ok(/every 3 days/i.test(summaryFreq), `${w}px: plan summary frequency updates live`);

    await page.fill('#sp-calendar', '7');
    await page.waitForFunction(() => {
      const warn = document.getElementById('sp-config-warnings');
      return warn && !warn.hidden && warn.textContent.includes('19');
    }, { timeout: 15000 });
    ok(true, `${w}px: validity conflict warning for 7 deliveries / 3-day gap`);
    await page.fill('#sp-compare', '1200');
    await page.fill('#sp-price', '1099');
    await page.waitForTimeout(100);
    const cmpWarn = await page.locator('#sp-compare-alert').isVisible();
    ok(cmpWarn, `${w}px: invalid original price shows warning`);
    const previewCmp = await page.locator('[data-sp-preview-compare]').isVisible();
    ok(!previewCmp, `${w}px: preview hides invalid compare-at`);
    await page.click('#sp-compare-clear');
    await page.waitForTimeout(100);
    ok(!(await page.locator('#sp-compare-alert').isVisible()), `${w}px: remove original price clears warning`);
    await page.fill('#sp-compare', '1500');
    await page.fill('#sp-price', '1099');
    await page.waitForTimeout(100);
    ok(await page.locator('[data-sp-preview-compare]').isVisible(), `${w}px: valid compare-at strike-through in preview`);
    ok(await page.locator('[data-sp-fin-hero="estimated_profit_inr"]').isVisible(), `${w}px: profit hero KPI visible`);
  }

  const allowanceBeforeRec = await page.inputValue('#sp-allowance');
  await page.fill('#sp-smart-manual-ratio', '50');
  await page.waitForTimeout(400);
  await page.click('[data-sp-apply-recommended-price]');
  await page.waitForTimeout(400);
  const priceAfterRec = await page.inputValue('#sp-price');
  const allowanceAfterPriceRec = await page.inputValue('#sp-allowance');
  ok(priceAfterRec !== '' && Number(priceAfterRec) > 0, `${w}px: apply recommended price sets field`);
  ok(allowanceAfterPriceRec === allowanceBeforeRec, `${w}px: recommended price does not change allowance`);

  await page.click('[data-sp-apply-recommended-allowance]');
  await page.waitForTimeout(400);
  const allowanceAfter = await page.inputValue('#sp-allowance');
  ok(allowanceAfter !== '' && allowanceAfter !== allowanceBeforeRec, `${w}px: apply recommended allowance changes field`);

  await page.close();
}

const savePage = await context.newPage();
await savePage.setViewportSize({ width: 1024, height: 900 });
await savePage.goto(editUrl, { waitUntil: 'networkidle', timeout: 90000 });
await savePage.fill('#sp-price', String(fx.save_price));
await savePage.fill('#sp-allowance', String(fx.save_allowance));
await savePage.selectOption('#sp-delivery-mode', 'deduct_from_allowance');
await savePage.selectOption('#sp-delivery-method', 'fixed_per_delivery');
await savePage.fill('#sp-delivery-fixed', '25');
const saveBtn = savePage.locator('[data-sp-save-btn]').first();
await Promise.all([
  savePage.waitForNavigation({ waitUntil: 'networkidle', timeout: 60000 }).catch(() => {}),
  saveBtn.click(),
]);
await savePage.goto(editUrl, { waitUntil: 'networkidle', timeout: 90000 });
await savePage.fill('#sp-compare', String(Number(fx.save_price) + 200));
await savePage.fill('#sp-price', String(Number(fx.save_price) - 50));
const rejectResponse = savePage.waitForNavigation({ timeout: 30000 }).catch(() => null);
await savePage.locator('[data-sp-save-btn]').first().click();
await rejectResponse;
ok(String(savePage.url()).includes('plan-edit.php'), 'invalid compare-at blocked on save (stays on editor)');
const cmpAlert = await savePage.locator('#sp-compare-alert').isVisible();
ok(cmpAlert, 'server-blocked save shows compare-at warning');

const reloadedPrice = await savePage.inputValue('#sp-price');
const reloadedAllowance = await savePage.inputValue('#sp-allowance');
const reloadedMode = await savePage.inputValue('#sp-delivery-mode');
ok(Number(reloadedPrice) === Number(fx.save_price), 'reload preserves saved price');
ok(Number(reloadedAllowance) === Number(fx.save_allowance), 'reload preserves saved allowance');
ok(reloadedMode === 'deduct_from_allowance', 'reload preserves delivery policy');
await savePage.close();

await browser.close();
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
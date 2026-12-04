/**
 * Playwright: payment ineligible views on disposable-backed dev server.
 * Env: APNI_PAY_BROWSER_BASE (e.g. http://127.0.0.1:19893), APNI_PAY_BROWSER_ORDER (cancelled order no)
 */
import { pathToFileURL } from 'url';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.dirname(__dirname);
const pwPath = path.join(root, 'storage/acceptance-tools/node_modules/playwright/index.js');

let chromium;
try {
  const pwMod = await import(pathToFileURL(pwPath).href);
  chromium = pwMod.chromium || pwMod.default?.chromium;
} catch {
  console.error('FAIL: Playwright not installed under storage/acceptance-tools');
  process.exit(2);
}
if (!chromium) {
  console.error('FAIL: Playwright chromium not available');
  process.exit(2);
}

const base = (process.env.APNI_PAY_BROWSER_BASE || '').replace(/\/$/, '');
const cancelledOrder = process.env.APNI_PAY_BROWSER_ORDER || '';
const sessionName = process.env.APNI_PAY_BROWSER_SESS_NAME || 'APNI_TOKRI_SESSID';
const sessionId = process.env.APNI_PAY_BROWSER_SESS || '';
if (base === '' || cancelledOrder === '' || sessionId === '') {
  console.error('FAIL: set APNI_PAY_BROWSER_BASE, APNI_PAY_BROWSER_ORDER, APNI_PAY_BROWSER_SESS');
  process.exit(2);
}

let fail = 0;
const ok = (cond, msg) => {
  console.log(`${cond ? 'OK' : 'FAIL'}: ${msg}`);
  if (!cond) fail += 1;
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
await context.addCookies([
  { name: sessionName, value: sessionId, url: base + '/' },
]);
const page = await context.newPage();
await page.goto(`${base}/payment.php?order=${encodeURIComponent(cancelledOrder)}`, { waitUntil: 'domcontentloaded' });
const body = await page.locator('body').innerText();
ok(
  body.includes('This order has been cancelled') || body.includes('Payment is no longer available'),
  'browser: cancelled order messaging'
);
ok(!body.includes('at-pay-simulate'), 'browser: no simulate pay control');
ok(!body.includes('at-razorpay-pay'), 'browser: no razorpay pay control');
await browser.close();

console.log(fail === 0 ? '\nPayment lifecycle browser checks passed.' : `\n${fail} browser failure(s).`);
process.exit(fail === 0 ? 0 : 1);
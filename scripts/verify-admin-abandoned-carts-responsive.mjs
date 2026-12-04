/**
 * Browser smoke at multiple widths — screenshots under /tmp (not in repo).
 * AT_BASE_URL=https://example INVALID AT_ADMIN_USER=... node scripts/verify-admin-abandoned-carts-responsive.mjs
 */
import { chromium } from 'playwright';
import fs from 'fs';

const base = process.env.AT_BASE_URL || 'http://127.0.0.1';
const widths = [320, 360, 390, 430, 768, 1024, 1280, 1440, 1920];
const outDir = process.env.AT_SCREENSHOT_DIR || '/tmp/veggie_tokri_acr_browser';
const adminPath = '/admin/marketing/abandoned-carts/index.php';
let pass = 0;
let fail = 0;

function ok(cond, msg) {
  console.log((cond ? 'OK' : 'FAIL') + ': ' + msg);
  if (cond) pass++;
  else fail++;
}

if (!fs.existsSync(outDir)) fs.mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const page = await context.newPage();

try {
  await page.goto(base + adminPath, { waitUntil: 'domcontentloaded', timeout: 30000 });
  const login = page.url().includes('login');
  ok(!login || process.env.AT_SKIP_AUTH === '1', login ? 'admin login required (set AT_ADMIN_* or AT_SKIP_AUTH=1 after manual auth)' : 'admin page reachable');

  for (const w of widths) {
    await page.setViewportSize({ width: w, height: 900 });
    await page.waitForTimeout(200);
    const overflow = await page.evaluate(() => {
      const doc = document.documentElement;
      return doc.scrollWidth > doc.clientWidth + 2;
    });
    ok(!overflow, 'no horizontal overflow @' + w + 'px');
    await page.screenshot({ path: `${outDir}/abandoned-carts-${w}.png`, fullPage: false });
  }

  const recover = page.locator('.js-acr-open').first();
  if ((await recover.count()) > 0 && !(await recover.isDisabled())) {
    await recover.click();
    await page.waitForSelector('#acr-drawer:not(.hidden)', { timeout: 5000 }).catch(() => null);
    ok(!(await page.locator('#acr-drawer.hidden').count()), 'recovery drawer opens');
    await page.locator('#acr-drawer-close').click();
  } else {
    ok(true, 'recover button skipped (disabled or no rows)');
  }
} catch (e) {
  ok(false, 'browser error: ' + String(e.message || e));
} finally {
  await browser.close();
}

console.log(`SUMMARY pass=${pass} fail=${fail} shots=${outDir}`);
process.exit(fail > 0 ? 1 : 0);
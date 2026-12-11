import { chromium } from 'playwright';
import { existsSync, mkdirSync, readFileSync } from 'fs';

const adminBase = (process.env.AT_ADMIN_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const jar = process.env.AT_ADMIN_COOKIE || '';
const out = process.env.AT_ADMIN_OUT || '/tmp/at-admin-p5b';
const editId = process.env.AT_ADMIN_EDIT_ID || '';
const orderId = process.env.AT_ADMIN_ORDER_ID || '';
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const fails = [];
let checks = 0;

if (!existsSync(jar)) {
  console.error('Missing AT_ADMIN_COOKIE');
  process.exit(2);
}
mkdirSync(out, { recursive: true });

function cookiesFromNetscape(text) {
  const outC = [];
  for (const line of text.split('\n')) {
    if (!line || line[0] === '#') continue;
    const p = line.split('\t');
    if (p.length < 7) continue;
    outC.push({ name: p[5], value: p[6], domain: p[0].replace(/^\./, ''), path: p[2], url: adminBase });
  }
  return outC;
}

const paths = [
  ['/admin/offers/index.php', 'offers-list'],
  ['/admin/offers/edit.php', 'offers-create'],
];
if (editId) paths.push([`/admin/offers/edit.php?id=${editId}`, 'offers-edit']);
if (orderId) {
  paths.push([`/admin/orders/view.php?id=${orderId}`, 'order-details']);
  paths.push([`/admin/orders/invoice.php?order_id=${orderId}`, 'invoice-preview']);
}

const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext();
await ctx.addCookies(cookiesFromNetscape(readFileSync(jar, 'utf8')));

for (const w of widths) {
  for (const [path, label] of paths) {
    const page = await ctx.newPage();
    await page.setViewportSize({ width: w, height: 900 });
    try {
      await page.goto(`${adminBase}${path}`, { waitUntil: 'domcontentloaded', timeout: 45000 });
      checks++;
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
      if (overflow) fails.push(`${label}@${w}: horizontal overflow`);
      await page.screenshot({ path: `${out}/${label}-${w}.png`, fullPage: true });
      if (w <= 430) {
        const toggle = page.locator('[data-admin-sidebar-toggle], .admin-sidebar-toggle, button[aria-label*="menu" i]').first();
        if ((await toggle.count()) > 0) {
          await toggle.click({ force: true });
          checks++;
          await page.waitForTimeout(300);
          await page.screenshot({ path: `${out}/${label}-${w}-sidebar-open.png`, fullPage: true });
        }
      }
    } catch (e) {
      fails.push(`${label}@${w}: ${e.message}`);
    }
    await page.close();
  }
}

await ctx.close();
await browser.close();
console.log(`ADMIN_RESPONSIVE_CHECKS=${checks} FAILURES=${fails.length} shots=${paths.length * widths.length}+`);
for (const f of fails) console.log('FAIL', f);
process.exit(fails.length > 0 ? 1 : 0);
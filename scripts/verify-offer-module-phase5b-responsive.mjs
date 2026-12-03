/**
 * Phase 5B responsive screenshots + scroll smoke (headless Chromium).
 * Env: AT_BASE (default http://127.0.0.1:8893), AT_OUT dir, AT_ADMIN_COOKIE jar optional
 */
import { chromium } from 'playwright';
import { existsSync, mkdirSync, readFileSync, rmSync } from 'fs';

const base = process.env.AT_BASE || 'http://127.0.0.1:8893';
const outDir = process.env.AT_OUT || '/tmp/at-p5b-responsive';
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const adminBase = process.env.AT_ADMIN_BASE || 'http://127.0.0.1:8891';
const failures = [];
let checks = 0;

if (existsSync(outDir)) rmSync(outDir, { recursive: true, force: true });
mkdirSync(outDir, { recursive: true });

function parseNetscapeCookies(text) {
  const cookies = [];
  for (const line of text.split('\n')) {
    if (!line || line.startsWith('#')) continue;
    const p = line.split('\t');
    if (p.length < 7) continue;
    cookies.push({ name: p[5], value: p[6], domain: p[0].replace(/^\./, ''), path: p[2] });
  }
  return cookies;
}

async function assertNoOverflow(page, label) {
  checks++;
  const overflow = await page.evaluate(() => {
    const de = document.documentElement;
    return de.scrollWidth > de.clientWidth + 2;
  });
  if (overflow) failures.push(`${label}: horizontal overflow`);
}

async function shot(page, path, label) {
  await assertNoOverflow(page, label);
  await page.screenshot({ path: `${outDir}/${path}`, fullPage: true });
}

const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext();
const storefrontPages = [
  ['/', 'home'],
  ['/shop', 'shop'],
  ['/category/fresh-vegetables', 'category'],
  ['/search?q=tomato', 'search'],
  ['/product/fresh-red-tomatoes', 'pdp'],
  ['/cart', 'cart'],
  ['/checkout', 'checkout'],
];

for (const w of widths) {
  for (const [path, name] of storefrontPages) {
    const page = await ctx.newPage();
    await page.setViewportSize({ width: w, height: 900 });
    try {
      await page.goto(`${base}${path}`, { waitUntil: 'domcontentloaded', timeout: 35000 });
      await shot(page, `sf-${name}-${w}.png`, `${name}@${w}`);
      if (name === 'home') {
        const slider = page.locator('.at-hero, .swiper, [data-delivery-slider]');
        checks++;
        if ((await slider.count()) > 0) {
          await page.mouse.wheel(0, 400);
        }
      }
      if (name === 'pdp') {
        const bottomNav = page.locator('.at-bottom-nav, nav.at-mobile-nav');
        if ((await bottomNav.count()) > 0 && w <= 430) {
          checks++;
          const addBtn = page.locator('button:has-text("Add to Cart"), .at-btn--add-cart').first();
          if ((await addBtn.count()) > 0) {
            const box = await addBtn.boundingBox();
            const navBox = await bottomNav.first().boundingBox();
            if (box && navBox && box.y + box.height > navBox.y + 4) {
              failures.push(`bottom-nav may overlap add-to-cart @${w}`);
            }
          }
        }
      }
    } catch (e) {
      failures.push(`${name}@${w}: ${e.message}`);
    }
    await page.close();
  }
}

const adminJar = process.env.AT_ADMIN_COOKIE;
if (adminJar && existsSync(adminJar)) {
  const ac = await browser.newContext();
  await ac.addCookies(parseNetscapeCookies(readFileSync(adminJar, 'utf8')).map((c) => ({ ...c, url: adminBase })));
  const adminPaths = [
    ['/admin/offers/index.php', 'offers-list'],
    ['/admin/offers/edit.php', 'offers-create'],
    ['/admin/orders/index.php', 'orders'],
  ];
  for (const w of [768, 1024, 1366]) {
    for (const [path, name] of adminPaths) {
      const page = await ac.newPage();
      await page.setViewportSize({ width: w, height: 900 });
      try {
        await page.goto(`${adminBase}${path}`, { waitUntil: 'domcontentloaded', timeout: 35000 });
        await shot(page, `adm-${name}-${w}.png`, `admin-${name}@${w}`);
      } catch (e) {
        failures.push(`admin-${name}@${w}: ${e.message}`);
      }
      await page.close();
    }
  }
  await ac.close();
}

await ctx.close();
await browser.close();

console.log(`RESPONSIVE_CHECKS=${checks} FAILURES=${failures.length}`);
for (const f of failures) console.log('FAIL', f);
process.exit(failures.length > 0 ? 1 : 0);
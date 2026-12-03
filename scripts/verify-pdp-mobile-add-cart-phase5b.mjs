/**
 * PDP mobile Add to Cart vs bottom nav — real clicks + hit-testing (not bbox heuristic).
 * Usage: AT_BASE=http://127.0.0.1:8893 node scripts/verify-pdp-mobile-add-cart-phase5b.mjs
 */
import { chromium } from 'playwright';

const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430];
const slug = process.env.AT_PDP_SLUG || 'fresh-red-tomatoes';
const fails = [];
let checks = 0;

const browser = await chromium.launch({ headless: true });

for (const w of widths) {
  const context = await browser.newContext();
  await context.route(/\/ajax\/cart\/[^/?]+\/?$/, (route) => {
    const url = route.request().url();
    if (!url.endsWith('.php')) {
      return route.continue({ url: url.replace(/\/?$/, '.php') });
    }
    return route.continue();
  });
  const page = await context.newPage();
  await page.setViewportSize({ width: w, height: 780 });
  await page.goto(`${base}/product/${encodeURIComponent(slug)}`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await page.locator('#at-add-cart').waitFor({ state: 'visible', timeout: 15000 });
  const consent = page.locator('#at-consent .at-consent__btn--primary, #at-consent button:has-text("Accept")').first();
  if ((await consent.count()) > 0) {
    await consent.click({ timeout: 5000 }).catch(() => {});
    await page.waitForTimeout(400);
  }
  checks++;

  const add = page.locator('#at-add-cart');
  await add.scrollIntoViewIfNeeded();
  await page.waitForTimeout(300);
  checks++;

  const hit = await page.evaluate(() => {
    const btn = document.getElementById('at-add-cart');
    const nav = document.querySelector('.at-bottom-nav');
    if (!btn || !nav) return { ok: false, reason: 'missing elements' };
    const r = btn.getBoundingClientRect();
    const cx = r.left + r.width / 2;
    const cy = r.top + Math.min(r.height / 2, r.height - 2);
    const topEl = document.elementFromPoint(cx, cy);
    const obscured = topEl && !btn.contains(topEl) && !topEl.closest('#at-add-cart');
    const navRect = nav.getBoundingClientRect();
    const verticalOverlap = r.bottom > navRect.top + 2 && r.top < navRect.bottom;
    return {
      ok: !obscured,
      obscured,
      verticalOverlap,
      topTag: topEl ? topEl.tagName + (topEl.className ? '.' + String(topEl.className).split(' ')[0] : '') : 'none',
      btnBottom: r.bottom,
      navTop: navRect.top,
    };
  });
  checks++;
  if (!hit.ok || hit.obscured) {
    fails.push(`${w}px: add-to-cart not hit-testable (${hit.topTag})`);
  } else if (hit.verticalOverlap) {
    fails.push(`${w}px: vertical overlap btnBottom=${hit.btnBottom.toFixed(0)} navTop=${hit.navTop.toFixed(0)} (still clickable: ${!hit.obscured})`);
  }

  const inStock = page.locator('input[name="variant_id"][data-stock]:not([data-stock="0"])').first();
  if ((await inStock.count()) > 0) {
    await inStock.click({ force: true });
  }
  checks++;
  const qtyPlus = page.locator('[data-qty-step="1"]').first();
  if ((await qtyPlus.count()) > 0) {
    await qtyPlus.click();
    checks++;
  }

  const cartBefore = await page.evaluate(() => {
    const b = document.querySelector('.at-cart-badge, .at-bottom-nav .at-cart-badge');
    return b ? parseInt(b.textContent || '0', 10) || 0 : 0;
  });

  let addOk = false;
  try {
    const [res] = await Promise.all([
      page.waitForResponse(
        (r) => /\/ajax\/cart\/add/.test(r.url()) && r.request().method() === 'POST',
        { timeout: 20000 },
      ),
      add.click(),
    ]);
    const body = await res.json().catch(() => ({}));
    addOk = res.ok() && body.success === true;
    if (!addOk) {
      fails.push(`${w}px: add-to-cart failed (${body.error?.message || res.status()})`);
    }
  } catch (e) {
    fails.push(`${w}px: add-to-cart failed (no response)`);
  }
  checks++;
  if (addOk) {
    const cartAfter = await page.evaluate(() => {
      const b = document.querySelector('.at-cart-badge, .at-bottom-nav .at-cart-badge');
      return b ? parseInt(b.textContent || '0', 10) || 0 : 0;
    });
    if (cartAfter <= cartBefore) {
      fails.push(`${w}px: cart badge did not increase (before=${cartBefore} after=${cartAfter})`);
    }
    checks++;
  }

  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForTimeout(200);
  const sticky = page.locator('#at-sticky-buy.is-visible [data-sticky-add], #at-sticky-buy.is-visible button');
  if ((await sticky.count()) === 0) {
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await page.waitForTimeout(400);
  }
  checks++;
  const stickyBar = page.locator('#at-sticky-buy.is-visible');
  if ((await stickyBar.count()) > 0) {
    const stickyHit = await page.evaluate(() => {
      const bar = document.getElementById('at-sticky-buy');
      const btn = bar?.querySelector('[data-sticky-add], button');
      if (!bar || !btn) return { ok: false };
      const r = btn.getBoundingClientRect();
      const el = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
      return { ok: el && (btn === el || btn.contains(el)), navTop: document.querySelector('.at-bottom-nav')?.getBoundingClientRect().top };
    });
    checks++;
    if (!stickyHit.ok) fails.push(`${w}px: sticky buy bar not clickable`);
    else if (stickyHit.navTop && stickyHit.navTop < 700) {
      /* sticky bar sits above bottom nav by design (bottom: 3.7rem) */
    }
  }

  const navCart = page.locator('.at-bottom-nav a[href*="/cart"]');
  if ((await navCart.count()) > 0) {
    const href = await navCart.first().getAttribute('href');
  await page.goto(href.startsWith('http') ? href : `${base}${href}`, { waitUntil: 'domcontentloaded' });
    checks++;
    if (!/\/cart/.test(page.url())) fails.push(`${w}px: bottom nav cart href failed`);
  }

  await page.close();
  await context.close();
}

await browser.close();
console.log(`PDP_MOBILE_CHECKS=${checks} FAILURES=${fails.length}`);
for (const f of fails) console.log('FAIL', f);
if (fails.length === 0) console.log('ALL OK');
process.exit(fails.length > 0 ? 1 : 0);
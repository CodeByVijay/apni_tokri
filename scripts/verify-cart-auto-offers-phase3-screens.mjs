/**
 * Phase 3 viewport screenshots (cart + checkout). Requires cookie jar from acceptance PHP.
 * Env: AT_P3_BASE, AT_P3_COOKIE_JAR, AT_P3_OUT
 */
import { chromium } from 'playwright';
import { readFileSync } from 'fs';

const base = process.env.AT_P3_BASE || 'http://127.0.0.1:8893';
const jarPath = process.env.AT_P3_COOKIE_JAR;
const outDir = process.env.AT_P3_OUT || '/tmp';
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

const jar = jarPath ? readFileSync(jarPath, 'utf8') : '';
const cookies = jar ? parseNetscapeCookies(jar) : [];

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
if (cookies.length) {
  await context.addCookies(
    cookies.map((c) => ({
      ...c,
      url: base,
    }))
  );
}

for (const w of widths) {
  const page = await context.newPage();
  await page.setViewportSize({ width: w, height: 900 });
  await page.goto(`${base}/cart`, { waitUntil: 'networkidle', timeout: 45000 });
  await page.screenshot({ path: `${outDir}/cart-${w}.png`, fullPage: true });
  await page.goto(`${base}/checkout`, { waitUntil: 'networkidle', timeout: 45000 });
  await page.screenshot({ path: `${outDir}/checkout-${w}.png`, fullPage: true });
  await page.close();
  console.log(`shot ${w}px`);
}

await browser.close();
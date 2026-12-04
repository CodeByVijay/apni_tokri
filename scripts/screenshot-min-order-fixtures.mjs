import { chromium } from 'playwright';
import fs from 'fs';
import path from 'path';

const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const fixturePath =
  process.env.AT_FIXTURE_HTML ||
  '/var/www/html/Apni_Tokri/storage/acceptance/min-order-progress/fixtures/states.html';
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const shotDir =
  process.env.AT_SCREENSHOT_DIR ||
  '/var/www/html/Apni_Tokri/storage/acceptance/min-order-progress';

const sections = [
  'pending-location',
  'below-minimum',
  'min-exact',
  'above-minimum',
  'free-unlocked',
  'unserviceable',
];

let html = fs.readFileSync(fixturePath, 'utf8');
html = html.replace('href="/assets/', `href="${base}/assets/`);
const browser = await chromium.launch({ headless: true });
const page = await browser.newPage();
await page.setContent(html, { waitUntil: 'networkidle' });

for (const id of sections) {
  for (const w of widths) {
    await page.setViewportSize({ width: w, height: 900 });
    const el = page.locator('#' + id);
    await el.scrollIntoViewIfNeeded();
    await page.waitForTimeout(100);
    await el.screenshot({
      path: path.join(shotDir, `fixture-${id}-${w}px.png`),
    });
  }
}

await browser.close();
console.log('Fixture screenshots written for', sections.length, 'states ×', widths.length, 'widths');
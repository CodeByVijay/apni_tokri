/**
 * Measure benefits bundle pixel heights from disposable fixture HTML.
 */
import { createRequire } from 'module';
import path from 'path';
import { fileURLToPath } from 'url';
import fs from 'fs';

const require = createRequire(
  path.join(path.dirname(fileURLToPath(import.meta.url)), '../storage/acceptance-tools/package.json')
);
const { chromium } = require('playwright');

const fixture = path.join(path.dirname(fileURLToPath(import.meta.url)), '../storage/acceptance/_tmp-benefits-bundle.html');
if (!fs.existsSync(fixture)) {
  console.error('Missing fixture. Run render-benefits-bundle-fixture.php first.');
  process.exit(2);
}

const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const url = 'file://' + fixture;
const browser = await chromium.launch({ headless: true });
const page = await browser.newPage();
const heights = {};

for (const w of widths) {
  await page.setViewportSize({ width: w, height: 900 });
  await page.goto(url);
  heights[w] = await page.evaluate(() => {
    const el = document.querySelector('[data-cart-benefits-bundle]');
    return el ? Math.round(el.getBoundingClientRect().height) : null;
  });
}

const check = await page.evaluate(() => ({
  successRows: document.querySelectorAll('.at-dlvp--success-row').length,
  bars: document.querySelectorAll('[data-cart-delivery-progress],[data-cart-min-order-progress]').length,
}));

await browser.close();
console.log(JSON.stringify({ heights, check }, null, 2));
fs.unlinkSync(fixture);
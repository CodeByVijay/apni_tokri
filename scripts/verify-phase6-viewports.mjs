/**
 * Phase 6 responsive smoke: no horizontal overflow on key pages.
 */
import path from 'path';
import { fileURLToPath, pathToFileURL } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const pwMod = await import(pathToFileURL(path.join(root, 'storage/acceptance-tools/node_modules/playwright/index.js')).href);
const chromium = pwMod.chromium || pwMod.default?.chromium;
const base = (process.env.AT_BASE || 'http://127.0.0.1:8893').replace(/\/$/, '');
const widths = [320, 360, 390, 430, 768, 1024, 1366, 1440, 1920];
const paths = ['/', '/product/fresh-red-tomatoes', '/cart', '/checkout'];

let pass = 0;
let fail = 0;
function ok(c, l) {
  if (c) {
    pass++;
    console.log('OK:', l);
  } else {
    fail++;
    console.log('FAIL:', l);
  }
}

const browser = await chromium.launch({ headless: true });
for (const w of widths) {
  const page = await browser.newPage({ viewport: { width: w, height: 900 } });
  for (const p of paths) {
    await page.goto(base + p, { waitUntil: 'domcontentloaded', timeout: 60000 }).catch(() => null);
    const overflow = await page.evaluate(() => {
      const doc = document.documentElement;
      return doc.scrollWidth > doc.clientWidth + 2;
    });
    ok(!overflow, `${w}px ${p} no horizontal overflow`);
  }
  await page.close();
}
await browser.close();
console.log(`\nViewports: ${pass} ok, ${fail} fail`);
process.exit(fail > 0 ? 1 : 0);
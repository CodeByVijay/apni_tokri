import assert from 'node:assert/strict';
import { mkdirSync } from 'node:fs';
import path from 'node:path';
import { chromium } from '../storage/acceptance-tools/node_modules/playwright/index.mjs';

const origin = process.env.AI_TEST_ORIGIN;
const local = origin && ['127.0.0.1', 'localhost'].includes(new URL(origin).hostname);
assert(local, 'AI_TEST_ORIGIN must point to an isolated local acceptance storefront.');
const screenshotDir = process.env.AI_TEST_SCREENSHOTS || 'storage/acceptance-screenshots/ai-support';
const adminEmail = process.env.AI_TEST_ADMIN_EMAIL;
const adminPassword = process.env.AI_TEST_ADMIN_PASSWORD;
const loginPath = '/admin/login.php';
const adminPath = '/admin/ai-support/index.php';
const fixtureAssets = process.env.AI_TEST_CDN_CACHE;
const viewports = [[320, 568], [360, 800], [390, 844], [412, 915], [768, 1024], [1024, 768], [1366, 768], [1920, 1080]];
const evidenceWidths = new Set([390, 768, 1366, 1920]);
const adminTabs = ['settings', 'knowledge', 'history', 'usage'];
const browser = await chromium.launch({
  executablePath: process.env.AI_TEST_CHROME,
  args: ['--no-sandbox'],
});
mkdirSync(screenshotDir, { recursive: true });

async function browserContext(options) {
  const context = await browser.newContext(options);
  if (fixtureAssets) {
    await context.route('**/*', (route) => {
      const url = new URL(route.request().url());
      if (url.origin === new URL(origin).origin) return route.continue();
      const cdn = {
        'https://code.jquery.com/jquery-3.7.1.min.js': 'jquery.js',
        'https://cdn.tailwindcss.com/': 'tailwind.js',
      }[url.href];
      return cdn ? route.fulfill({
        path: path.join(fixtureAssets, cdn),
        contentType: 'text/javascript',
        headers: { 'Access-Control-Allow-Origin': '*' },
      }) : route.abort();
    });
  }

  return context;
}

async function load(page, pathname) {
  const response = await page.goto(origin + pathname, { waitUntil: 'domcontentloaded' });
  assert.equal(response.status(), 200, pathname);
}

async function dismissConsent(page) {
  const consent = page.locator('[data-consent-reject]').first();
  await page.locator('[data-ai-launch]').waitFor({ state: 'attached' });
  if (await consent.isVisible()) await consent.click();
  const delivery = page.locator('#at-delivery-modal.is-open [data-at-modal-close]');
  try {
    await delivery.waitFor({ state: 'visible', timeout: 600 });
  } catch (error) {
    if (error.name !== 'TimeoutError') throw error;
    return;
  }
  await delivery.click();
}

async function geometry(panel, height) {
  const box = await panel.evaluate((root) => {
    const rect = (selector) => root.querySelector(selector).getBoundingClientRect().toJSON();
    const viewport = root.getBoundingClientRect().toJSON();
    const scroll = root.querySelector('[data-ai-scroll]');
    return { viewport, header: rect('.at-ai-head'), close: rect('[data-ai-close]'), input: rect('[data-ai-form] input'), send: rect('[data-ai-form] [type=submit]'),
      viewportWidth: window.innerWidth, width: scroll.clientWidth, scrollWidth: scroll.scrollWidth };
  });
  const edge = Math.min(box.viewport.right, box.viewportWidth);
  assert(box.viewport.left >= -1 && box.viewport.right <= box.viewportWidth + 1);
  assert(box.viewport.top >= -1 && box.viewport.bottom <= height + 1);
  assert(box.close.right <= edge + 1 && box.input.right <= edge + 1 && box.send.right <= edge + 1, JSON.stringify(box));
  assert(box.send.bottom <= height + 1 && box.input.bottom <= height + 1, JSON.stringify(box));
  assert(box.scrollWidth <= box.width + 1, JSON.stringify(box));
}

async function positionWithoutOverlap(page, locator) {
  const launcher = page.locator('[data-ai-launch]');
  if (!(await locator.isVisible())) return;
  await page.waitForFunction((selector) => {
    const dock = document.querySelector('[data-ai-launch]').getBoundingClientRect();
    const element = document.querySelector(selector);
    const rect = element.getBoundingClientRect();
    return rect.top >= window.innerHeight || dock.bottom <= rect.top + 1
      || dock.right <= rect.left + 1 || dock.left >= rect.right - 1;
  }, await locator.evaluate(el => {
    if (el.id) return '#' + el.id;
    if (el.hasAttribute('data-at-cart-sticky')) return '[data-at-cart-sticky]';
    return '.' + el.classList[0];
  }));
  assert(await launcher.isVisible());
}

async function login(context) {
  assert(adminEmail && adminPassword, 'Set the isolated fixture admin credentials.');
  const page = await context.newPage();
  await load(page, loginPath + '?next=' + encodeURIComponent(adminPath));
  await page.locator('[name=email]').fill(adminEmail);
  await page.locator('[name=password]').fill(adminPassword);
  await Promise.all([page.waitForURL(url => url.pathname === adminPath), page.locator('button[type=submit]').click()]);
  await page.locator('[name=provider]').waitFor();
  await page.close();
}

async function chatAtWidth(width, height) {
  const mobile = width < 600;
  const context = await browserContext({ viewport: { width, height }, isMobile: width < 1100, hasTouch: width < 1100 });
  const page = await context.newPage();
  const jsErrors = [];
  page.on('pageerror', error => jsErrors.push(error.message));
  try {
    await load(page, '/');
    const launcher = page.locator('[data-ai-launch]');
    const panel = page.locator('[data-ai-panel=floating]');
    const scroll = panel.locator('[data-ai-scroll]');
    const sendButton = panel.getByRole('button', { name: 'Send', exact: true });
    const input = panel.getByRole('textbox', { name: 'Your message' });
    await launcher.waitFor();
    const consent = page.locator('.at-consent__card');
    if (await consent.isVisible()) await positionWithoutOverlap(page, consent);
    await dismissConsent(page);
    await positionWithoutOverlap(page, page.locator('.at-bottom-nav'));
    await page.evaluate(() => window.scrollTo({ top: 240, behavior: 'instant' }));
    await page.waitForFunction(() => window.scrollY > 0);
    const beforeOpenY = await page.evaluate(() => window.scrollY);
    if (mobile) await launcher.tap();
    else await launcher.click();
    await geometry(panel, height);
    assert.equal(await panel.evaluate(el => el.classList.contains('is-modal')), mobile);
    if (mobile) {
      assert.equal(await panel.getAttribute('aria-modal'), 'true');
      await page.evaluate(() => window.scrollTo({ top: 1200, behavior: 'instant' }));
      assert(await page.evaluate(() => window.scrollY < 100), 'Background scroll must be locked.');
    }
    if (width <= 1024) {
      await input.focus();
      // Chromium desktop cannot show an OS keyboard. Drive its visual viewport resize with
      // the input focused to exercise the overlay-keyboard path without changing its layout viewport.
      const shrunk = height - 250;
      await page.evaluate(h => {
        Object.defineProperty(visualViewport, 'height', { configurable: true, value: h });
        visualViewport.dispatchEvent(new Event('resize'));
      }, shrunk);
      await page.waitForFunction(h => document.querySelector('[data-ai-panel=floating]').getBoundingClientRect().bottom <= h + 1, shrunk);
      await input.fill('Find vegetables');
      await geometry(panel, shrunk);
      if (width === 390) await page.screenshot({ path: path.join(screenshotDir, 'storefront-390-keyboard-simulated.png') });
      await page.evaluate(() => {
        delete visualViewport.height;
        visualViewport.dispatchEvent(new Event('resize'));
      });
    } else {
      await input.fill('Find vegetables');
    }
    await panel.getByRole('button', { name: 'Minimize chat' }).click();
    await launcher.waitFor();
    if (mobile) assert(Math.abs(await page.evaluate(() => window.scrollY) - beforeOpenY) <= 2, 'Minimize must restore background scroll.');

    await launcher.click();
    assert.equal(await input.inputValue(), 'Find vegetables', 'Minimize should preserve the typed draft.');
    const response = page.waitForResponse(res => res.url().endsWith('/ajax/ai-support/message') && res.request().method() === 'POST');
    await sendButton.click();
    assert.equal((await response).status(), 200);
    const product = panel.locator('.at-ai-product').filter({ hasText: 'Farm Tomatoes' });
    await product.waitFor();
    assert.match(await product.locator('.at-ai-product-price').innerText(), /₹39(?:\.00)?/);
    assert.equal(await product.locator('.at-ai-stock').innerText(), 'Available');
    assert.match(await product.getByRole('link', { name: 'View product' }).getAttribute('href'), /\/product\/farm-tomatoes/);
    const quantity = product.getByRole('spinbutton', { name: 'Quantity for Farm Tomatoes' });
    assert.equal(await quantity.inputValue(), '1');
    await quantity.fill('2');
    assert.equal(await quantity.inputValue(), '2');
    const pack = product.getByRole('combobox');
    if (await pack.count()) assert.equal(await pack.getByRole('option', { name: '1 kg', exact: true }).count(), 0);
    assert(await product.getByRole('button', { name: 'Add to cart' }).isEnabled());
    await geometry(panel, height);
    await scroll.evaluate(el => { el.scrollTop = 0; });
    await page.screenshot({ path: path.join(screenshotDir, `storefront-${width}x${height}.png`) });

    await input.fill('Where do you deliver?');
    await input.press('Enter');
    await panel.getByText(/Checkout calculates the fee/).waitFor();
    await scroll.evaluate(el => { el.scrollTop = el.scrollHeight; });
    const scrolling = await scroll.evaluate(el => ({ content: el.scrollHeight, visible: el.clientHeight, position: el.scrollTop }));
    assert(scrolling.content > scrolling.visible && scrolling.position > 0, JSON.stringify(scrolling));
    await geometry(panel, height);

    await input.fill('Unrelated fixture question');
    await sendButton.click();
    await panel.getByRole('link', { name: 'Contact support', exact: true }).waitFor();
    assert.match(await panel.locator('.at-ai-bubble').last().innerText(), /(?:contact our team|support team can help)/);
    await geometry(panel, height);
    if (width === 390) await page.screenshot({ path: path.join(screenshotDir, 'storefront-390-fallback.png') });

    await input.fill('Discard this draft');
    await panel.getByRole('button', { name: 'Close chat' }).click();
    assert(await panel.isHidden());
    assert.equal(await page.locator('html').evaluate(el => el.classList.contains('at-ai-page-locked')), false);
    await launcher.click();
    assert.equal(await input.inputValue(), '');
    const questions = await panel.locator('.is-customer .at-ai-bubble').allTextContents();
    await page.keyboard.press('Escape');
    assert(await panel.isHidden());

    for (const route of ['/contact', '/support']) {
      await load(page, route);
      const open = page.getByRole('button', { name: 'Chat with AI Assistant' });
      assert.equal(await page.locator('[data-ai-panel]').count(), 1);
      assert(await panel.isHidden());
      await open.click();
      await panel.locator('.is-customer .at-ai-bubble').last().waitFor();
      assert.deepEqual(await panel.locator('.is-customer .at-ai-bubble').allTextContents(), questions);
      await geometry(panel, height);
      assert.equal(await open.getAttribute('aria-controls'), await panel.getAttribute('id'));
      await panel.getByRole('button', { name: 'Close chat' }).click();
      assert(await panel.isHidden());
      assert(await open.evaluate(el => document.activeElement === el));
      if (evidenceWidths.has(width)) await page.screenshot({ path: path.join(screenshotDir, `${route.slice(1)}-${width}x${height}.png`) });
    }
    await launcher.click();
    await panel.locator('.is-customer .at-ai-bubble').last().waitFor();
    await panel.getByRole('button', { name: 'Clear conversation' }).click();
    await panel.getByRole('button', { name: 'Find vegetables' }).waitFor();
    assert.equal(await panel.locator('.at-ai-bubble').count(), 0);
    assert.deepEqual(jsErrors, [], 'Unexpected JavaScript errors in storefront');
  } finally {
    await context.close();
  }
}

async function adminAtWidth(context, width, height) {
  const page = await context.newPage();
  await page.setViewportSize({ width, height });
  try {
    for (const tab of adminTabs) {
      await load(page, adminPath + '?tab=' + tab);
      const area = page.locator('.at-admin-ai');
      await area.waitFor();
      const result = await area.evaluate(el => ({
        x: el.getBoundingClientRect().right,
        page: window.innerWidth,
        grid: el.clientWidth,
        overflow: el.scrollWidth,
        tables: Array.from(el.querySelectorAll('.at-admin-ai__table-wrap'), table => table.scrollWidth - table.clientWidth),
      }));
      assert(result.x <= result.page + 1 && result.overflow <= result.grid + 1, JSON.stringify(result));
      assert(result.tables.every(pixels => pixels <= 1), `Unexpected horizontal admin table overflow in ${tab}`);
      if (tab === 'settings') {
        assert(await area.getByRole('button', { name: 'Save settings' }).isVisible());
        assert.equal(await area.locator('[name=api_key]').inputValue(), '');
      }
      if (evidenceWidths.has(width)) {
        await page.screenshot({ path: path.join(screenshotDir, `admin-${tab}-${width}x${height}.png`) });
      }
    }
  } finally {
    await page.close();
  }
}

try {
  const admin = await browserContext();
  await login(admin);
  for (const [width, height] of viewports) {
    await chatAtWidth(width, height);
    await adminAtWidth(admin, width, height);
    console.log(`PASS ${width} × ${height} · storefront, Contact, admin configuration, knowledge, history and usage`);
  }
  await admin.close();
} finally {
  await browser.close();
}

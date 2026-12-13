import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import vm from 'node:vm';

const consentSource = readFileSync(new URL('../assets/js/meta-consent.js', import.meta.url), 'utf8');
const eventSource = readFileSync(new URL('../assets/js/meta-events.js', import.meta.url), 'utf8');

function browser(config = {}, initialCookie = '') {
    const handlers = {};
    const scripts = [];
    const requests = [];
    const events = [];
    const classes = { add() {}, remove() {} };
    let cookie = initialCookie;
    let reloads = 0;
    const document = {
        head: { appendChild(script) { scripts.push(script.src); } },
        createElement() { return {}; },
        get cookie() { return cookie; },
        set cookie(value) { cookie = value.split(';')[0]; },
        getElementById(id) {
            return id === 'at-consent' ? { hidden: true, classList: classes } : null;
        },
        querySelector() { return null; },
        addEventListener(name, callback) { (handlers[name] ||= []).push(callback); },
        dispatchEvent(event) { (handlers[event.type] || []).forEach(callback => callback(event)); },
    };
    const window = {
        __AT_META__: { configured: true, pixelId: '1681995776719108', currency: 'INR', ...config },
        AT_BASE: '',
        fbq(...args) { events.push(args); },
        addEventListener() {},
        localStorage: { setItem() {} },
        location: { reload() { reloads++; } },
    };
    const context = vm.createContext({
        window, document, location: { protocol: 'https:' }, requestAnimationFrame(callback) { callback(); },
        btoa, atob, escape, unescape, Date,
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
        fetch(path, options) {
            requests.push([path, options.body]);
            return Promise.resolve({ ok: true, json: () => ({
                success: true, data: { account_accepted: options.body === 'marketing=1' },
            }) });
        },
    });
    vm.runInContext(consentSource, context);
    vm.runInContext(eventSource, context);
    return {
        window, scripts, requests, events,
        dispatch(name, detail) { document.dispatchEvent({ type: name, detail }); },
        reloads: () => reloads,
        choose(action) {
            document.dispatchEvent({ type: 'click', target: {
                closest: () => ({ hasAttribute: name => name === 'data-consent-' + action }),
            } });
        },
        selectVariant() {
            document.dispatchEvent({ type: 'change', target: {
                matches: () => true, checked: true, dataset: { metaContentId: 'v12', price: '34.50' },
            } });
        },
    };
}

const stored = (marketing, analytics) => 'at_consent=' + Buffer.from(JSON.stringify({
    v: 2, t: Math.floor(Date.now() / 1000), a: analytics, m: marketing,
})).toString('base64url');

const guest = browser({ consent: { version: 2 }, ga4: 'G-TEST' });
guest.window.ATMeta.track('Purchase', {}, { eventID: 'blocked' });
assert.deepEqual(guest.events, []);
assert.deepEqual(guest.scripts, []);
guest.choose('accept');
assert.equal(guest.events.filter(event => event[1] === 'PageView').length, 1);
assert.equal(guest.scripts.length, 1);
guest.selectVariant();
assert.equal(guest.events.at(-1)[1], 'ViewContent');
assert.equal(guest.events.at(-1)[2].content_ids[0], 'v12');
assert.equal(guest.events.at(-1)[2].value, 34.5);
guest.dispatch('at:meta:event', { name: 'AddToCart', params: { content_ids: ['v12'] } });
assert.equal(guest.events.at(-1)[1], 'AddToCart');
guest.choose('reject');
assert.deepEqual(guest.events.at(-1), ['consent', 'revoke']);
assert.equal(guest.window['ga-disable-G-TEST'], true);
guest.choose('accept');
assert.deepEqual(guest.events.at(-1), ['consent', 'grant']);
assert.equal(guest.events.filter(event => event[1] === 'PageView').length, 1);

const checkout = browser({ consent: { version: 2 }, events: [
    { name: 'InitiateCheckout', params: { content_ids: ['v12'] } },
    { name: 'Purchase', params: { value: 34.5 }, options: { eventID: 'vtpo_fixture' } },
] }, stored(true, false));
assert.deepEqual(checkout.events.find(event => event[0] === 'init'), ['init', '1681995776719108']);
assert.deepEqual(checkout.events.filter(event => event[0] === 'track').map(event => event[1]), ['PageView', 'InitiateCheckout', 'Purchase']);
assert.equal(checkout.events.at(-1)[3].eventID, 'vtpo_fixture');

const account = browser({ consent: { version: 2, account: true, accountAccepted: false } }, stored(true, true));
assert.deepEqual(account.events, []);
account.choose('accept');
assert.deepEqual(account.events, []);
await new Promise(resolve => setImmediate(resolve));
assert.equal(account.requests[0][1], 'marketing=1');
assert.equal(account.events.at(-1)[1], 'PageView');
account.choose('reject');
assert.deepEqual(account.events.at(-1), ['consent', 'revoke']);
await new Promise(resolve => setImmediate(resolve));
assert.equal(account.requests[1][1], 'marketing=0');

const google = browser({ configured: false, consent: { version: 2 }, gtm: 'GTM-TEST' }, stored(false, true));
assert.deepEqual(google.scripts, []);
google.choose('accept');
assert.ok(google.scripts[0].includes('GTM-TEST'));
google.choose('reject');
assert.equal(google.reloads(), 1);

console.log('PASS Website browser funnel, marketing consent, deduplication ID and Google tag gates');

const partnerScript = new URL('../../veggie_tokri_partner_hub/assets/js/meta-tracking.js', import.meta.url);
if (existsSync(partnerScript)) {
    const source = readFileSync(partnerScript, 'utf8');
    const id = '1881998369507184';
    function partner(origin, pageView, registration) {
        const events = [];
        vm.runInNewContext(source, {
            location: { origin },
            document: { currentScript: { dataset: { metaPixel: id, metaView: pageView, metaRegistration: registration } } },
            window: { fbq(...args) { events.push(args); } },
        });
        return events;
    }
    const origin = 'https://partner.veggietokri.com';
    assert.deepEqual(partner('https://veggietokri.com', '1', 'vtph_fixture'), []);
    const visit = partner(origin, '1', '');
    assert.deepEqual(visit.find(event => event[0] === 'init'), ['init', id]);
    assert.deepEqual(visit.at(-1), ['trackSingle', id, 'PageView']);
    const registration = partner(origin, '0', 'vtph_fixture');
    assert.equal(registration.at(-1)[2], 'CompleteRegistration');
    assert.equal(registration.at(-1)[4].eventID, 'vtph_fixture');
    console.log('PASS Partner Hub PageView, CompleteRegistration, event ID and cross-host isolation');
}

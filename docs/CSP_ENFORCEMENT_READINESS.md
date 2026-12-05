# CSP enforcement readiness (local / staging)

**Production:** `security.csp.enforce` remains **`false`** until owner approval. Headers are **Report-Only** (`includes/security.php`, `includes/config.example.php`).

## Enable locally

In `includes/config.local.php` (not committed):

```php
'security' => [
    'csp' => [
        'enabled' => true,
        'enforce' => true,
    ],
],
```

## Violation triage

1. Open browser DevTools → Console while exercising flows below.
2. Or temporarily add `Content-Security-Policy-Report-Only` report-uri if using a collector (optional).

## Required flows (no policy weakening)

| Flow | script-src / connect-src / frame-src |
|------|--------------------------------------|
| Storefront home, PLP, PDP | Tailwind CDN, self |
| OTP login + verify | self |
| Cart + checkout | self, quote AJAX |
| Razorpay checkout | `checkout.razorpay.com`, `api.razorpay.com`, frames |
| Cashfree checkout | `*.cashfree.com`, SDK |
| Google Maps / Places (if enabled) | `*.googleapis.com`, `*.gstatic.com` |
| Admin product edit + Smart Pricing | self, admin AJAX |
| Label print / Bluetooth UI | self (inline nonces for allowed `<script nonce=…>`) |
| CMS preview | self |

## Architecture notes

- Nonces: `Security::cspNonce()` / `cspNonceAttr()` — use on any **new** inline scripts.
- Deliberately **no** `'unsafe-inline'` on `script-src` (see `includes/security.php`).
- `style-src` keeps `'unsafe-inline'` for Tailwind runtime + `style=` attributes.

## Staging sign-off

- [ ] Zero unexpected **enforcing** violations on checklist flows
- [ ] Payment sandbox E2E on staging with `enforce => true`
- [ ] Owner approves production `enforce => true`
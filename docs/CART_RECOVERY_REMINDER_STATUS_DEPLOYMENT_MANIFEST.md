# Cart recovery reminder status + marketing compliance — deployment manifest

## Summary
Fixes reminder lifecycle (queued vs sent vs failed), admin drawer messaging, mandatory unsubscribe for cart recovery email, and send-time revalidation. **No schema migration.**

---

## `smtp_accepted` semantics (post-fix)
| Status | Role |
|--------|------|
| `queued` | Pending — blocks duplicate email sends until queue is terminal |
| `smtp_accepted` | **Transitional only** — set while queue is `processing`; blocks duplicates; **does not** count toward successful-send cooldown |
| `sent` | Successful transport (SMTP accepted by handler) — counts toward cooldown |
| `failed` / `cancelled` | Do not count toward success limits; failed email may use drawer **Retry** |

`reconcileCustomer()` promotes `smtp_accepted` + queue `sent` → `sent`, and aligns failed/cancelled with the queue.

---

## Marketing / unsubscribe (cart recovery email)
- `CustomerMarketingPreferences::requireMarketingUnsubscribeUrl()` — ensures token + **canonical** `business.website_url`
- Enqueue **aborts** if unsubscribe URL cannot be built (no silent `null` in payload)
- Worker **re-resolves** unsubscribe at send time; permanent fail `missing_unsubscribe` if absent
- `CartRecoveryEmailCompliance` injects body + plain-text unsubscribe; `List-Unsubscribe` headers unchanged in `NotificationQueueService::sendEmail`
- Public page: `marketing-unsubscribe.php` (no login)

**Production job #99 note:** `list_unsubscribe: null` in stored payload indicates enqueue-time `unsubscribeUrl()` returned null (typically missing/empty `unsubscribe_token` on prefs row before token repair). Headers/body opt-out were not guaranteed on that send. Post-deploy sends are blocked without a valid link.

---

## Runtime files (deploy together)
- `includes/bootstrap.php`
- `includes/commerce/cart_recovery_reminder_policy.php`
- `includes/commerce/cart_recovery_email_compliance.php` **(new)**
- `includes/commerce/customer_marketing_preferences.php`
- `includes/commerce/cart_recovery_send.php`
- `includes/commerce/cart_recovery_renderer.php` *(unchanged logic; uses extras unsubscribe)*
- `includes/commerce/abandoned_cart_eligibility.php`
- `includes/commerce/cart_recovery_attribution.php`
- `includes/commerce/cart_recovery_template_selector.php`
- `includes/notifications/queue_service.php`
- `includes/admin/cart_recovery_admin.php`
- `includes/admin/abandoned_cart_list_read.php`
- `admin/ajax/cart-recovery.php`
- `includes/partials/admin/customer-cart-recovery-shortcut.php`
- `includes/partials/admin/abandoned-cart-list.php`
- `includes/partials/admin/abandoned-cart-recovery-drawer.php`
- `assets/js/admin-cart-recovery.js`
- `scripts/test-cart-recovery-reminder-status.php` **(new)**
- `scripts/test-cart-recovery-phase3-final-acceptance.php`
- `scripts/test-cart-recovery-phase3-acceptance.php`

---

## Prerequisites
- `business.website_url` set in Admin → Settings (HTTPS canonical domain)
- `cron/process_notification_queue.php` on schedule
- Cart recovery migration **1.55** applied

---

## Post-deploy tests (no real marketing mail)
```bash
php scripts/run-in-disposable-db.php scripts/test-cart-recovery-reminder-status.php
php scripts/run-in-disposable-db.php scripts/test-cart-recovery-phase3-final-acceptance.php
php scripts/run-in-disposable-db.php scripts/test-cart-recovery-phase3-acceptance.php
```

Expected: all pass (final acceptance **27** assertions).

---

## SMTP / deliverability diagnostics (read-only)
- App records queue `sent` when SMTP session accepts the message — **not** inbox placement.
- Cart recovery jobs: **no** `delivery_email_logs` rows (that table is order-email oriented).
- DNS (Dec 2026 check): SPF `~all` on `veggietokri.com`, DMARC `p=none`, DKIM TXT present on `default._domainkey` — verify alignment with live `From:` host in Admin → SMTP.

---

## Owner verification (manual)
1. Customer detail → **Send email** drawer: history shows status labels; cooldown shows “Next reminder available at …”
2. After a **failed** reminder: **Retry email** on history row (reuses queue + coupon)
3. Confirm `business.website_url` is `https://veggietokri.com` (or canonical production URL)

No commit/push from engineering — owner deploys file set above.
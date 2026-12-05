# Original 18-lock security audit (canonical numbering)

**Source:** `docs/PENTEST_REPORT_2026-11-14.md` Phase 12 matrix **T-01–T-18** (project’s pre-AT-SEC launch lock set).  
**Re-audit:** 2026-12-05 after local remediation.  
**Statuses:** PASS | FAIL | PARTIAL | NOT APPLICABLE | NOT VERIFIED

| Lock | ID | Control | Status | Evidence (post-remediation) |
|------|-----|---------|--------|-----------------------------|
| **1** | T-01 | Unauthenticated access blocked on `/admin/*` | **PASS** | `AdminGuard`; prod 302 to login |
| **2** | T-02 | Unauthenticated blocked on `/admin/ajax/*` | **PASS** | `admin/_init.php` |
| **3** | T-03 | Admin login brute-force throttling | **PASS** | `AdminLoginSecurity` |
| **4** | T-04 | Session fixation / logout invalidation | **PASS** | `AppSession::regenerate()` |
| **5** | T-05 | Customer order IDOR | **PASS** | `test-idor-extended.php` |
| **6** | T-06 | Invoice download IDOR | **PASS** | `InvoiceService::forCustomer` |
| **7** | T-07 | Forged payment webhook rejected | **PASS** | HMAC gates on webhooks |
| **8** | T-08 | Payment amount tampering rejected | **PASS** | `completePayment()` tolerance |
| **9** | T-09 | Webhook replay / duplicate handling | **PASS** | `payment_webhook_events` |
| **10** | T-10 | Fake client payment verify rejected | **PASS** | CSRF + auth + ownership |
| **11** | T-11 | Simulate payment blocked in production | **PASS** | `allowsSimulatedPaymentEndpoint()` |
| **12** | T-12 | Return URL cannot mark paid alone | **PASS** | Server-side gateway sync |
| **13** | T-13 | Checkout client totals ignored | **PASS** | `CartService::totals` |
| **14** | T-14 | Duplicate checkout submit deduped | **PASS** | Idempotency + nonce |
| **15** | T-15 | Foreign `address_id` rejected | **PASS** | `CustomerService::address()` |
| **16** | T-16 | Refund over-cap rejected | **PASS** | Refund services (code) |
| **17** | T-17 | Invalid customer cancel transition | **PASS** | Cancel eligibility |
| **18** | T-18 | Admin status jump to `delivered` without payment | **PASS** | `transitionViolation()` + paid gate `admin_orders.php` L100–101 |

**Related (not in locks 1–18):** T-38 customer idle timeout → **PASS** after `CustomerAuth` session lifetime; T-36 CSP enforce → **PARTIAL** (Report-Only on production).
# Subscription Phase 6 — carried-forward acceptance checklist

These items were **not** completed in Phase 4. Do not mark them done until evidence exists.

- [x] Full `scripts/test-subscription-phase2.php` completion (2026-12-05: **PASS 18** — root cause: infinite `summarizePlan` allowance recheck; fixed in `smart_pricing.php`)
- [ ] Live or sandbox Razorpay and Cashfree payment and refund end-to-end
- [ ] Complete financial concurrency matrix beyond the Phase 3 allowance-capture and cancellation-approve fixtures
- [x] Admin within-budget substitution (`adminApplyWithinAllowance` + `test-subscription-phase6-admin-substitution.php`) — rescheduling when no stock remains **open**
- [ ] Accounting approval of `docs/SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md` before any GST tax invoice
- [ ] Authenticated browser coverage at 320, 360, 390, 430, 768, 1024, 1280, 1440, and 1920px for subscription purchase, payment, and dashboard interactions
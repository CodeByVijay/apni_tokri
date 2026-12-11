# Carry-forward unused allowance — compatibility note

**Approved Phase 3 policy:** unused daily **product allowance expires** each delivery day. Monetary rollover is **not** implemented and will not be added for new plans.

## Historical behaviour

| Layer | Behaviour |
|-------|-----------|
| **Purchased snapshots** | `basket_rules_json.unused_allowance_policy` may be `carry_forward` for plans sold before Phase 3. **Purchased terms are not rewritten.** |
| **Runtime basket math** | Always per-day: `remaining_allowance_inr = max(0, net_daily_allowance − selected_total)`. No balance carries to the next delivery. |
| **Storefront / subscribe copy** | May still say “carries forward within rules” when the snapshot advertises `carry_forward`. |

## Compatibility issue (reported separately)

If existing subscribers were sold plans with **carry_forward** wording, they were **never** given extra rupees on subsequent days. This is a **marketing vs implementation** gap, not a silent change to purchased financial terms.

**Mitigation in Phase 3:**

- New plan saves **reject** `carry_forward` (`SubscriptionPlanRepository::save` + validator).
- Normalization coerces `carry_forward` → `expire` for **new** plan ids only.
- `SubscriptionAllowancePolicy::advertisesCarryForward()` flags snapshots for support/messaging.

**Recommended owner actions (not automated):**

1. Identify active subscriptions with `carry_forward` in snapshot.
2. Send clarification that unused allowance expires daily unless a future policy change is approved and contracted.
3. Optionally retire the carry_forward option from the admin UI for edits (legacy values remain readable in JSON).
# Subscription Phase 3 — GST / accounting decision (pending owner approval)

**Status:** Draft for store owner and accountant sign-off. **No tax invoices or credit notes are issued automatically** until this document is approved and rates/rules are wired from verified configuration.

## Required tax classification (India GST context)

| Flow | Proposed treatment | Evidence source | Issuance today |
|------|-------------------|-----------------|----------------|
| Subscription plan purchase (prepaid N deliveries) | Advance / bundle consideration for future supply of vegetables (B2C retail). Whether each delivery is a separate supply at fulfilment vs single composite supply at purchase must be confirmed with your CA. | `subscription_payments` captured amount + immutable `plan_snapshot_json` / `checkout_pricing` | Preview only via `SubscriptionInvoiceService::purchaseInvoicePreview`; PDF disabled |
| Per-delivery fulfilment (prepaid) | No additional revenue at order generation when funded by subscription allowance (`order_source=subscription`). | Existing `InvoiceService` exclusion for subscription-sourced orders | No duplicate revenue in current code |
| Additional product payment above daily allowance | Separate retail sale for the incremental product value on that delivery day. | `subscription_allowance_payments` captured amount + basket `funding_source=additional_paid` | Receipt metadata preview only; no GST invoice |
| Delivery fees embedded in subscription checkout | Part of subscription purchase snapshot (`delivery_charges_total_inr`); do not re-charge at fulfilment. | Plan snapshot at purchase | N/A |
| Subscription cancellation refund | Refund against original subscription payment; credit note rules depend on whether a tax invoice was issued for the purchase. | `payment_refunds` linked to `subscription_payment_id`; pro-rata from `SubscriptionTerminationRefundCalculator` | Refund queued; success only with gateway evidence |

## Questions for accountant (must answer before PDF GST invoices)

1. **HSN/SAC** for fresh vegetables vs subscription bundle invoice line items.
2. **Place of supply** when delivery address varies per subscription (intra-state vs inter-state IGST).
3. **Time of supply** for prepaid multi-delivery plans — invoice at payment vs at each delivery.
4. **Credit note** numbering and linkage when partial refunds are issued after some deliveries fulfilled.
5. **Additional allowance payments** — same GST rate as storefront vegetable sales or distinct?

## Safe technical behaviour until approval

- Preserve captured gateway amounts; never invent tax rates in PDFs.
- Keep `invoice_document_id` on `subscription_payments` unused for auto-issuance.
- Subscription purchase and additional-payment records remain auditable separately.

## Approval

- [ ] Owner / accountant reviewed  
- [ ] GST rates and SAC/HSN confirmed from live product master  
- [ ] Legal invoice template approved for subscription purchase  
- [ ] Legal invoice / bill of supply approved for additional payments  
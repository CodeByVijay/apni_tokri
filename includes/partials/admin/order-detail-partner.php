<?php

declare(strict_types=1);

/**
 * Partner Attribution & Commission card on Admin Order Details.
 * Only rendered for partner-attributed orders when viewer has partner permissions.
 *
 * @var array<string, mixed> $order
 */
if (!class_exists('PartnerPerformanceService') || !PartnerPerformanceService::tablesReady()) {
    return;
}
if (!Permission::can('partners.orders.view') && !Permission::can('partners.accounts.view') && !Permission::can('partners.commissions.view')) {
    return;
}
$pOrderId = (int) ($order['id'] ?? 0);
$pDetail = PartnerPerformanceService::orderPartnerDetail($pOrderId);
if ($pDetail === null) {
    return;
}

$pCreatorId = (int) ($pDetail['creator_id'] ?? 0);
$pAppRef = PartnerAdminService::formatAppRef($pCreatorId, isset($pDetail['application_ref']) ? (string) $pDetail['application_ref'] : null);
$pSource = ucfirst((string) ($pDetail['attribution_source'] ?? ''));
$pCode = (string) ($pDetail['attribution_source'] === 'coupon'
    ? ($pDetail['coupon_code_snapshot'] ?? '—')
    : ($pDetail['referral_code_snapshot'] ?? '—'));

$subtotal = (float) ($order['subtotal'] ?? 0);
$discount = (float) ($order['discount_total'] ?? 0);
$delivery = (float) ($order['delivery_fee'] ?? 0);
$grandTotal = (float) ($order['grand_total'] ?? 0);
$payStatus = strtolower((string) ($order['payment_status'] ?? ''));
$ordStatus = strtolower((string) ($order['status'] ?? ''));
$hasComm = !empty($pDetail['commission_id']);
?>
<section class="at-admin-card mb-4">
    <div class="at-admin-card__head flex items-center justify-between gap-2">
        <h3 class="font-bold">Partner Attribution &amp; Commission</h3>
        <span class="at-status at-status--info"><?= Security::escape($pSource) ?></span>
    </div>
    <div class="at-admin-card__body space-y-4 text-sm">
        <?php if (!empty($pDetail['review_required'])): ?>
            <div class="at-alert at-alert--warn">
                <strong>Refund Review Required:</strong> <?= Security::escape((string) ($pDetail['review_note'] ?? 'Manual commission review needed due to partial refund.')) ?>
            </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div>
                <span class="at-muted block text-xs">Partner</span>
                <?php if (Permission::can('partners.accounts.view')): ?>
                    <a class="underline font-bold" href="<?= Security::escape(url_base() . '/admin/partners/view.php?id=' . $pCreatorId) ?>">
                        <?= Security::escape((string) $pDetail['partner_name']) ?>
                    </a>
                <?php else: ?>
                    <strong><?= Security::escape((string) $pDetail['partner_name']) ?></strong>
                <?php endif; ?>
            </div>
            <div><span class="at-muted block text-xs">Application Ref</span><strong class="font-mono"><?= Security::escape($pAppRef) ?></strong></div>
            <div><span class="at-muted block text-xs">Attribution Method</span><strong><?= Security::escape($pSource) ?></strong></div>
            <div><span class="at-muted block text-xs">Code / Referral Snapshot</span><strong class="font-mono"><?= Security::escape($pCode) ?></strong></div>

            <div><span class="at-muted block text-xs">Product Subtotal</span><strong>₹<?= number_format($subtotal, 2) ?></strong></div>
            <div><span class="at-muted block text-xs">Applicable Discounts</span><strong>₹<?= number_format($discount, 2) ?></strong></div>
            <div><span class="at-muted block text-xs">Delivery Charges</span><strong>₹<?= number_format($delivery, 2) ?></strong></div>
            <div><span class="at-muted block text-xs">Customer Order Total</span><strong>₹<?= number_format($grandTotal, 2) ?></strong></div>
        </div>

        <div class="border-t border-black/10 pt-3">
            <?php if ($hasComm):
                $origP = (int) $pDetail['commission_paise'];
                $revP = (int) ($pDetail['reversed_paise'] ?? 0);
                $netP = max(0, $origP - $revP);
                $eligP = (int) $pDetail['eligible_amount_paise'];
            ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <div><span class="at-muted block text-xs">Eligible Commission Amount</span><strong>₹<?= PartnerCommissionService::paiseToInr($eligP) ?></strong></div>
                    <div><span class="at-muted block text-xs">Historical Rate</span><strong><?= number_format((float) $pDetail['rate_percent'], 2) ?>%</strong></div>
                    <div><span class="at-muted block text-xs">Original Commission</span><strong>₹<?= PartnerCommissionService::paiseToInr($origP) ?></strong></div>
                    <div><span class="at-muted block text-xs">Refund / Reversal Adjustment</span><strong>₹<?= PartnerCommissionService::paiseToInr($revP) ?></strong></div>
                    <div><span class="at-muted block text-xs">Net Commission</span><strong>₹<?= PartnerCommissionService::paiseToInr($netP) ?></strong></div>
                    <div><span class="at-muted block text-xs">Commission Status</span><?= admin_status_badge((string) $pDetail['commission_status']) ?></div>
                    <div><span class="at-muted block text-xs">Hold Period</span><strong><?= (int) ($pDetail['holding_days'] ?? 0) ?> days</strong></div>
                    <div><span class="at-muted block text-xs">Expected Release (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst(isset($pDetail['holding_ends_at']) ? (string) $pDetail['holding_ends_at'] : null)) ?></strong></div>
                </div>
            <?php elseif ($ordStatus === 'cancelled'): ?>
                <p class="at-muted">Order is cancelled — no commission earned.</p>
            <?php elseif ($payStatus !== 'paid'): ?>
                <p class="at-muted">Payment is not verified/paid yet (status: <strong><?= Security::escape(ucfirst($payStatus ?: 'pending')) ?></strong>) — no commission recorded.</p>
            <?php else: ?>
                <p class="at-muted">Order is paid, but no commission record was created (commissions may have been disabled or rate unconfigured when payment was captured).</p>
            <?php endif; ?>
        </div>
    </div>
</section>

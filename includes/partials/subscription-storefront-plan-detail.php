<?php

declare(strict_types=1);

/**
 * Plan detail modal — answers customer questions about the plan.
 *
 * @var array<string, mixed> $plan  — from SubscriptionCheckoutService::storefrontPlanDetail()
 * @var string $base                — url_base()
 */
$planId    = (int) ($plan['id'] ?? 0);
$price     = (float) ($plan['price'] ?? 0);
$count     = (int) ($plan['delivery_count'] ?? 0);
$net       = (float) ($plan['daily_allowance_inr'] ?? 0);
$gross     = (float) ($plan['gross_daily_allowance_inr'] ?? 0);
$potential = (float) ($plan['potential_product_allowance_inr'] ?? 0);
$mode      = (string) ($plan['delivery_policy_mode'] ?? 'included_in_plan');
$calDays   = (int) ($plan['calendar_duration_days'] ?? 0);
$unused    = (string) ($plan['unused_allowance_policy'] ?? 'expire');
$freqCustomer = (string) ($plan['frequency_customer'] ?? $plan['frequency_label'] ?? 'Daily');

$maxSkips       = (int) ($plan['max_skips'] ?? 0);
$skipCutoff     = (int) ($plan['skip_cutoff_hours'] ?? 18);
$pauseAllowed   = !empty($plan['pause_allowed']);
$cutoffHours    = (int) ($plan['selection_cutoff_hours'] ?? 18);

$deliveryCharge = $plan['delivery_charge_per_delivery'] ?? null;
$zoneBasedCharge = !empty($plan['delivery_charge_is_zone_based']);

$sampleDates = (array) ($plan['sample_dates'] ?? []);
?>
<div class="at-modal-backdrop" id="at-plan-detail-<?= $planId ?>" aria-hidden="true" role="dialog" aria-label="<?= Security::escape((string) $plan['name']) ?> — Plan Details">
    <div class="at-modal at-sub-detail-modal">
        <div class="at-modal__header">
            <h3 class="at-modal__title"><?= Security::escape((string) $plan['name']) ?></h3>
            <button type="button" class="at-close" data-at-modal-close aria-label="Close">&times;</button>
        </div>
        <div class="at-modal__body">

            <section class="at-sub-detail__section">
                <h4>What will I receive?</h4>
                <p><?= $count ?> deliveries of fresh vegetables, with a vegetable budget of <?= Security::escape(catalogue_format_price($net)) ?> per basket.</p>
                <p>Your total vegetable budget across all <?= $count ?> deliveries is up to <?= Security::escape(catalogue_format_price($potential)) ?>.</p>
                <p class="at-sub-detail__note">The vegetable budget is the value of produce you can select per delivery. It is not cash and cannot be withdrawn.</p>
            </section>

            <section class="at-sub-detail__section">
                <h4>When will I receive my vegetables?</h4>
                <p>Deliveries happen <strong><?= Security::escape($freqCustomer) ?></strong>. Your plan is valid for <?= $calDays ?> days from the start date.</p>
                <?php if ($sampleDates !== []): ?>
                    <p class="at-sub-detail__label">Illustrative schedule starting <?= Security::escape($sampleDates[0]['label']) ?>:</p>
                    <ol class="at-sub-detail__dates">
                        <?php foreach ($sampleDates as $i => $d): ?>
                            <li><span class="at-sub-detail__date-num"><?= $i + 1 ?></span> <?= Security::escape($d['label']) ?></li>
                        <?php endforeach; ?>
                    </ol>
                    <p class="at-sub-detail__note">Actual dates are confirmed after purchase and address verification.</p>
                <?php endif; ?>
            </section>

            <section class="at-sub-detail__section">
                <h4>Do I need to order every day?</h4>
                <p>No. We prepare your basket automatically for each delivery. You do not need to place an order every day.</p>
            </section>

            <section class="at-sub-detail__section">
                <h4>Can I customise my basket?</h4>
                <p>Yes. You can change the vegetables in any upcoming basket before the daily cutoff (<?= $cutoffHours ?> hours before delivery). If you do not customise, we prepare a standard selection for you.</p>
            </section>

            <section class="at-sub-detail__section">
                <h4>What if I want additional vegetables?</h4>
                <?php if (!empty($plan['over_allowance_requires_approval'])): ?>
                    <p>If your basket exceeds your <?= Security::escape(catalogue_format_price($net)) ?> daily vegetable budget, the additional amount requires approval and may be billed separately.</p>
                <?php else: ?>
                    <p>You can add items beyond your daily vegetable budget. Any amount over <?= Security::escape(catalogue_format_price($net)) ?> will be charged separately.</p>
                <?php endif; ?>
            </section>

            <section class="at-sub-detail__section">
                <h4>Can I skip a delivery?</h4>
                <?php if ($maxSkips > 0): ?>
                    <p>Yes. You can skip up to <?= $maxSkips ?> <?= $maxSkips === 1 ? 'delivery' : 'deliveries' ?> during your subscription. Skip requests must be placed at least <?= $skipCutoff ?> hours before the scheduled delivery.</p>
                <?php else: ?>
                    <p>Skipping is not available on this plan.</p>
                <?php endif; ?>
            </section>

            <section class="at-sub-detail__section">
                <h4>Can I pause my subscription?</h4>
                <?php if ($pauseAllowed): ?>
                    <p>Yes. You can pause your subscription. Remaining deliveries will resume when you unpause.</p>
                <?php else: ?>
                    <p>Pausing is not available on this plan.</p>
                <?php endif; ?>
            </section>

            <section class="at-sub-detail__section">
                <h4>Are there extra delivery charges?</h4>
                <?php if ($mode === 'included_in_plan'): ?>
                    <p>No. All <?= $count ?> deliveries are included in the subscription price of <?= Security::escape(catalogue_format_price($price)) ?>. There are no extra delivery charges.</p>
                <?php elseif ($mode === 'collected_upfront'): ?>
                    <?php if ($deliveryCharge !== null && $deliveryCharge > 0): ?>
                        <p>A delivery charge of <?= Security::escape(catalogue_format_price($deliveryCharge)) ?> per basket is added at checkout for all <?= $count ?> deliveries (<?= Security::escape(catalogue_format_price($deliveryCharge * $count)) ?> total). This is paid once along with the plan price.</p>
                    <?php elseif ($zoneBasedCharge): ?>
                        <p>Delivery charges are calculated at checkout based on your delivery address. The total is added to the plan price as a one-time payment.</p>
                    <?php else: ?>
                        <p>No extra delivery charges for your scheduled subscription deliveries.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($deliveryCharge !== null && $deliveryCharge > 0): ?>
                        <p>A delivery charge of <?= Security::escape(catalogue_format_price($deliveryCharge)) ?> is deducted from your <?= Security::escape(catalogue_format_price($gross)) ?> daily allowance each delivery. After deduction, your available vegetable budget is <?= Security::escape(catalogue_format_price($net)) ?>.</p>
                    <?php else: ?>
                        <p>Delivery charges are deducted from your daily allowance. The remaining amount is your available vegetable budget.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

            <section class="at-sub-detail__section">
                <h4>What happens to unused daily vegetable budget?</h4>
                <?php if ($unused === 'carry_forward'): ?>
                    <p>Unused vegetable budget from a delivery carries forward within the plan period, subject to plan rules.</p>
                <?php else: ?>
                    <p>Unused vegetable budget from a delivery does not roll over to the next day. Each basket has its own independent budget of <?= Security::escape(catalogue_format_price($net)) ?>.</p>
                <?php endif; ?>
            </section>

            <section class="at-sub-detail__section">
                <h4>Can I cancel my subscription?</h4>
                <?php
                $subTermsUrl = CmsPageService::publicPageUrl('subscription-terms');
                ?>
                <?php if ($subTermsUrl !== null): ?>
                    <p>Cancellation is subject to the <a href="<?= Security::escape($subTermsUrl) ?>">subscription terms</a>. Contact us if you need to cancel.</p>
                <?php else: ?>
                    <p>Contact the store to request a cancellation. Cancellation rules apply as per the subscription terms.</p>
                <?php endif; ?>
            </section>

            <div class="at-sub-detail__footer">
                <a href="<?= Security::escape($base) ?>/subscribe?plan=<?= $planId ?>" class="at-btn at-btn--primary at-btn--block">Subscribe now — <?= Security::escape(catalogue_format_price($price)) ?></a>
                <?php if ($subTermsUrl !== null): ?>
                    <p class="at-sub-detail__terms"><a href="<?= Security::escape($subTermsUrl) ?>">Read subscription terms</a></p>
                <?php else: ?>
                    <p class="at-sub-detail__terms at-muted">Subscription terms are not published yet. Contact the store for details.</p>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

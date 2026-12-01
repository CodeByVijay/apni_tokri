<?php

declare(strict_types=1);

/**
 * Shared pricing review table body rows (product Cost tab + central Review Prices).
 *
 * @var array<int, array<string, mixed>> $reviewRows
 * @var 'product'|'central' $reviewContext
 * @var callable(float|string|null): string $reviewMoney
 * @var callable(float|string|null): string $reviewPct
 * @var array<string, mixed> $reviewQueryBase defaults []
 * @var int $reviewPage defaults 1
 * @var int $reviewPerPage defaults 25
 */

$reviewQueryBase = $reviewQueryBase ?? [];
$reviewPage = (int) ($reviewPage ?? 1);
$reviewPerPage = (int) ($reviewPerPage ?? 25);
$isCentral = $reviewContext === 'central';
$decideField = $isCentral ? 'review_action' : 'action';
$acceptValue = $isCentral ? 'decide_accept' : 'review_decide_accept';
$rejectValue = $isCentral ? 'decide_reject' : 'review_decide_reject';
$undoValue = $isCentral ? 'decide_undo' : 'review_decide_undo';
$customValue = $isCentral ? 'custom' : 'review_custom';

foreach ($reviewRows as $pr):
    $prSid = (int) $pr['id'];
    $prStatus = (string) $pr['status'];
    $prIsConfig = $prStatus === 'needs_configuration';
    $prIsApplied = $prStatus === 'applied';
    $prPublishable = in_array($prStatus, ['accepted', 'custom'], true);
    $prApprovedSale = PricingReview::approvedPrice($pr);
    $prPubPreview = $prApprovedSale !== null && $prApprovedSale > 0
        ? PricingReview::publicationPair($prApprovedSale, isset($pr['total_cost']) ? (float) $pr['total_cost'] : null)
        : null;
    $prReviewable = in_array($prStatus, ['pending', 'accepted', 'rejected', 'custom'], true);
    $prSnap = json_decode((string) ($pr['result_json'] ?? ''), true);
    $prSnap = is_array($prSnap) ? $prSnap : [];
    $prDiff = null;
    if ($pr['suggested_price'] !== null && $pr['current_price'] !== null) {
        $prDiff = (float) $pr['suggested_price'] - (float) $pr['current_price'];
    }
    $prDirection = $prDiff === null ? '' : (abs($prDiff) <= 0.004 ? 'unchanged' : ($prDiff > 0 ? 'increase' : 'decrease'));
    $rowFormId = 'at-review-row-' . $prSid;
    $detailId = 'at-pricing-detail-' . $prSid;
    $prLabel = trim((string) ($pr['product_name'] ?? '') . ' – ' . (string) ($pr['variant_name'] ?? ''), ' –');
    $prPrimaryIsUndo = $prStatus === 'accepted';
    $prMenuUndo = $prStatus !== 'pending' && !$prPrimaryIsUndo;
    ?>
    <tr class="at-pricing-review-row" data-review-row="<?= $prSid ?>">
        <td data-label="Select" class="at-pricing-cell--check">
            <?php if ($prReviewable): ?>
                <input type="checkbox" name="ids[]" value="<?= $prSid ?>" class="at-focusable" form="at-review-bulk-form"
                       aria-label="Select <?= Security::escape($prLabel) ?>"
                       data-at-review-check
                       data-direction="<?= Security::escape($prDirection) ?>"
                       data-status="<?= Security::escape($prStatus) ?>"
                       data-publishable="<?= $prPublishable ? '1' : '0' ?>"
                       data-custom="<?= $prStatus === 'custom' ? '1' : '0' ?>"
                       data-below-target="<?= (int) ($pr['below_target'] ?? 0) === 1 ? '1' : '0' ?>"
                       data-label="<?= Security::escape($prLabel) ?>">
            <?php endif; ?>
            <?php if ($isCentral): ?>
                <form method="post" id="<?= Security::escape($rowFormId) ?>" class="sr-only">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="suggestion_id" value="<?= $prSid ?>">
                    <?php foreach ($reviewQueryBase as $qk => $qv): ?>
                        <input type="hidden" name="<?= Security::escape((string) $qk) ?>" value="<?= Security::escape((string) $qv) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="page" value="<?= $reviewPage ?>">
                    <input type="hidden" name="per_page" value="<?= $reviewPerPage ?>">
                </form>
            <?php endif; ?>
        </td>
        <td data-label="<?= $isCentral ? 'Product' : 'Pack size' ?>" class="at-pricing-cell--ident">
            <div class="at-pricing-ident">
                <?php if ($isCentral): ?>
                    <a class="at-pricing-ident__product" title="<?= Security::escape((string) $pr['product_name']) ?>" href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $pr['product_id'] ?>#pricing"><?= Security::escape((string) $pr['product_name']) ?></a>
                <?php endif; ?>
                <div class="at-pricing-ident__meta">
                    <?php if ((string) ($pr['variant_name'] ?? '') !== ''): ?>
                        <span class="at-pricing-ident__variant<?= $isCentral ? '' : ' is-lead' ?>"><?= Security::escape((string) $pr['variant_name']) ?></span>
                    <?php endif; ?>
                    <span class="at-status <?= admin_status_class(str_replace('_', ' ', $prStatus)) ?>"><?= Security::escape(PricingReview::STATUSES[$prStatus] ?? $prStatus) ?></span>
                    <?php if ((int) ($pr['below_target'] ?? 0) === 1): ?>
                        <span class="at-status at-status--warn"><?= $isCentral ? 'Below target margin' : 'Below target' ?></span>
                    <?php endif; ?>
                </div>
                <?php if ($isCentral && trim((string) ($pr['sku'] ?? '')) !== ''): ?>
                    <span class="at-pricing-ident__sku"><?= Security::escape((string) $pr['sku']) ?></span>
                <?php endif; ?>
                <?php if ($prIsConfig): ?>
                    <p class="at-pricing-ident__note is-error"><?= Security::escape((string) ($pr['error_text'] ?? 'Configuration incomplete.')) ?></p>
                <?php endif; ?>
            </div>
        </td>
        <td data-label="Current price" class="at-pricing-cell--num at-pricing-cell--cur">
            <span class="at-pricing-money"><?= $reviewMoney($pr['current_price']) ?></span>
            <?php if ($pr['sale_price'] !== null && (float) $pr['sale_price'] > 0 && (float) $pr['sale_price'] < (float) $pr['regular_price']): ?>
                <span class="at-pricing-sub">on sale</span>
                <?php if ($isCentral): ?><span class="at-pricing-sub">regular <?= $reviewMoney($pr['regular_price']) ?></span><?php endif; ?>
            <?php endif; ?>
        </td>
        <td data-label="Total cost" class="at-pricing-cell--num at-pricing-cell--cost"><span class="at-pricing-money"><?= $reviewMoney($pr['total_cost']) ?></span></td>
        <td data-label="Suggested price" class="at-pricing-cell--num at-pricing-cell--sugg">
            <?php if ($prStatus === 'custom' && $pr['custom_price'] !== null): ?>
                <span class="at-pricing-money"><?= $reviewMoney($pr['custom_price']) ?></span>
                <span class="at-pricing-sub">custom · suggested <?= $reviewMoney($pr['suggested_price']) ?></span>
            <?php elseif ($isCentral && $prIsApplied && $pr['applied_price'] !== null): ?>
                <span class="at-pricing-money"><?= $reviewMoney($pr['applied_price']) ?></span>
                <span class="at-pricing-sub">applied</span>
            <?php else: ?>
                <span class="at-pricing-money"><?= $reviewMoney($pr['suggested_price']) ?></span>
            <?php endif; ?>
            <?php if ($prPubPreview !== null && !$prIsApplied && !$prIsConfig): ?>
                <span class="at-pricing-sub">sale <?= $reviewMoney($prPubPreview['sale_price']) ?> · regular <?= $reviewMoney($prPubPreview['regular_price']) ?></span>
                <span class="at-pricing-sub">markup <?= $reviewPct($prPubPreview['markup_pct']) ?><?= $prPubPreview['margin_pct'] !== null ? ' · margin ' . $reviewPct($prPubPreview['margin_pct']) : '' ?></span>
            <?php endif; ?>
        </td>
        <td data-label="Target margin" class="at-pricing-cell--num at-pricing-cell--margin"><span class="at-pricing-money"><?= $reviewPct($pr['target_margin_pct']) ?></span></td>
        <td data-label="Difference" class="at-pricing-cell--num at-pricing-cell--diff">
            <?php if ($prDiff !== null): ?>
                <?php if (abs($prDiff) <= 0.004): ?>
                    <span class="at-pricing-diff at-pricing-diff--flat">No change</span>
                <?php elseif ($prDiff > 0): ?>
                    <span class="at-pricing-diff at-pricing-diff--up"><span aria-hidden="true">▲</span> +₹<?= number_format(abs($prDiff), 2) ?><span class="sr-only"> increase</span></span>
                <?php else: ?>
                    <span class="at-pricing-diff at-pricing-diff--down"><span aria-hidden="true">▼</span> −₹<?= number_format(abs($prDiff), 2) ?><span class="sr-only"> decrease</span></span>
                <?php endif; ?>
            <?php else: ?><span class="at-pricing-diff at-pricing-diff--flat">—</span><?php endif; ?>
        </td>
        <td data-label="" class="at-pricing-cell--actions">
            <?php if ($prIsApplied): ?>
                <span class="at-pricing-ident__note" title="<?= Security::escape((string) ($pr['applied_at'] ?? '')) ?>">Published <?= Security::escape(substr((string) ($pr['applied_at'] ?? ''), 0, 10)) ?></span>
            <?php elseif ($prStatus === 'needs_recalculation'): ?>
                <span class="at-pricing-ident__note">Inputs changed — recalculate, then review again.</span>
            <?php elseif ($prIsConfig): ?>
                <?php if ($isCentral): ?>
                    <a class="at-btn at-btn--sm at-btn--secondary at-focusable" href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $pr['product_id'] ?>#pricing">Fix configuration</a>
                <?php else: ?>
                    <span class="at-pricing-ident__note">Fix configuration above, then recalculate.</span>
                <?php endif; ?>
            <?php elseif ($prReviewable): ?>
                <div class="at-pricing-actions">
                    <?php if ($prPrimaryIsUndo): ?>
                        <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-pricing-actions__main at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($undoValue) ?>">Undo</button>
                    <?php else: ?>
                        <button type="submit" class="at-btn at-btn--sm at-btn--primary at-pricing-actions__main at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($acceptValue) ?>">Accept</button>
                    <?php endif; ?>
                    <details class="at-pricing-menu" data-at-pricing-menu>
                        <summary class="at-btn at-btn--sm at-btn--secondary at-pricing-menu__btn at-focusable" aria-label="More actions for <?= Security::escape($prLabel) ?>">More <?= at_icon('chevron-down', 'w-4 h-4') ?></summary>
                        <div class="at-pricing-menu__panel" role="group" aria-label="More actions">
                            <?php if ($prStatus !== 'rejected'): ?>
                                <button type="submit" class="at-pricing-menu__item at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                        name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($rejectValue) ?>">Reject — keep current price</button>
                            <?php endif; ?>
                            <?php if ($prMenuUndo): ?>
                                <button type="submit" class="at-pricing-menu__item at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                        name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($undoValue) ?>">Undo decision</button>
                            <?php endif; ?>
                            <button type="button" class="at-pricing-menu__item at-focusable" data-at-pricing-detail-toggle
                                    data-target="<?= Security::escape($detailId) ?>" data-panel="custom"
                                    aria-expanded="false" aria-controls="<?= Security::escape($detailId) ?>-custom">Set custom price…</button>
                            <?php if ($prSnap !== []): ?>
                                <button type="button" class="at-pricing-menu__item at-focusable" data-at-pricing-detail-toggle
                                        data-target="<?= Security::escape($detailId) ?>" data-panel="breakdown"
                                        aria-expanded="false" aria-controls="<?= Security::escape($detailId) ?>-breakdown">View cost breakdown</button>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
            <?php endif; ?>
        </td>
    </tr>
    <?php if ($prSnap !== [] || $prReviewable): ?>
    <tr class="at-pricing-review-detail" id="<?= Security::escape($detailId) ?>" hidden>
        <td colspan="8" class="at-pricing-review-detail__cell">
            <div class="at-pricing-detail">
                <?php if ($prSnap !== []): ?>
                    <section class="at-pricing-panelbox" id="<?= Security::escape($detailId) ?>-breakdown" data-at-pricing-detail-section="breakdown" aria-label="Cost breakdown">
                        <header class="at-pricing-panelbox__head">
                            <h3>Cost breakdown <span class="at-pricing-panelbox__for"><?= Security::escape($prLabel) ?></span></h3>
                            <button type="button" class="at-pricing-panelbox__close at-focusable" data-at-pricing-detail-close data-target="<?= Security::escape($detailId) ?>" aria-label="Close cost breakdown">×</button>
                        </header>
                        <div class="at-pricing-panelbox__body">
                            <?php
                            $previewSale = $prApprovedSale;
                            if ($previewSale === null && isset($pr['suggested_price'])) {
                                $previewSale = (float) $pr['suggested_price'];
                            }
                            PricingDisplay::renderBreakdownPanel(
                                $prSnap,
                                $reviewMoney,
                                (string) ($pr['rounding_mode'] ?? ''),
                                isset($pr['total_cost']) ? (float) $pr['total_cost'] : null,
                                isset($pr['target_margin_pct']) ? (float) $pr['target_margin_pct'] : null,
                                isset($pr['suggested_price']) ? (float) $pr['suggested_price'] : null,
                                $previewSale
                            );
                            ?>
                            <p class="at-pricing-panelbox__foot">Calculated <?= Security::escape((string) ($pr['calculated_at'] ?? '')) ?></p>
                        </div>
                    </section>
                <?php endif; ?>
                <?php if ($prReviewable && !$prIsApplied && !$prIsConfig): ?>
                    <section class="at-pricing-panelbox at-pricing-panelbox--narrow" id="<?= Security::escape($detailId) ?>-custom" data-at-custom-box data-at-pricing-detail-section="custom" aria-label="Custom price">
                        <header class="at-pricing-panelbox__head">
                            <h3>Custom price <span class="at-pricing-panelbox__for"><?= Security::escape($prLabel) ?></span></h3>
                            <button type="button" class="at-pricing-panelbox__close at-focusable" data-at-pricing-detail-close data-target="<?= Security::escape($detailId) ?>" aria-label="Close custom price">×</button>
                        </header>
                        <div class="at-pricing-panelbox__body">
                            <div class="at-pricing-custom">
                                <label class="at-label" for="pr_custom_price_<?= $prSid ?>">Selling price (₹)</label>
                                <div class="at-pricing-custom__row">
                                    <input id="pr_custom_price_<?= $prSid ?>" name="custom_price" type="number" step="0.01" min="0.01" inputmode="decimal"
                                           class="at-input at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                           data-at-custom-input
                                           data-cost="<?= Security::escape((string) ($pr['total_cost'] ?? '0')) ?>"
                                           data-target="<?= Security::escape((string) ($pr['target_margin_pct'] ?? '0')) ?>"
                                           data-current="<?= Security::escape((string) ($pr['current_price'] ?? '0')) ?>"
                                           data-suggested="<?= Security::escape((string) ($pr['suggested_price'] ?? '0')) ?>"
                                           value="<?= $prStatus === 'custom' && $pr['custom_price'] !== null ? Security::escape(number_format((float) $pr['custom_price'], 2, '.', '')) : '' ?>">
                                    <button type="submit" class="at-btn at-btn--sm at-btn--primary at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                            name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($customValue) ?>">Save custom price</button>
                                </div>
                                <p class="at-pricing-custom__preview" data-at-custom-preview>Enter a price to preview profit and margin.</p>
                                <div class="at-pricing-custom__confirm" data-at-custom-confirm hidden>
                                    <label class="at-pricing-check">
                                        <input type="checkbox" name="confirm_below_target" value="1" class="at-focusable" form="<?= Security::escape($rowFormId) ?>">
                                        <span>I confirm this price is below the target margin</span>
                                    </label>
                                    <input name="custom_reason" class="at-input at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                           aria-label="Reason for below-target price"
                                           placeholder="Reason (required below target)" maxlength="255"
                                           value="<?= Security::escape((string) ($pr['custom_reason'] ?? '')) ?>">
                                </div>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>
            </div>
        </td>
    </tr>
    <?php endif;
endforeach;
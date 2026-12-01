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
$saleValue = $isCentral ? 'sale_resolution' : 'review_sale_resolution';

foreach ($reviewRows as $pr):
    $prSid = (int) $pr['id'];
    $prStatus = (string) $pr['status'];
    $prIsConfig = $prStatus === 'needs_configuration';
    $prIsApplied = $prStatus === 'applied';
    $prConflict = !$prIsConfig && PricingReview::isSaleConflict($pr);
    $prResolution = (string) ($pr['sale_resolution'] ?? '');
    $prPublishable = in_array($prStatus, ['accepted', 'custom'], true) && !($prConflict && $prResolution !== 'regular');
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
    ?>
    <tr class="at-pricing-review-row" data-review-row="<?= $prSid ?>">
        <td data-label="Select" class="at-pricing-review-cell--check">
            <?php if ($prReviewable): ?>
                <input type="checkbox" name="ids[]" value="<?= $prSid ?>" class="at-focusable" form="at-review-bulk-form"
                       data-at-review-check
                       data-direction="<?= Security::escape($prDirection) ?>"
                       data-status="<?= Security::escape($prStatus) ?>"
                       data-publishable="<?= $prPublishable ? '1' : '0' ?>"
                       data-custom="<?= $prStatus === 'custom' ? '1' : '0' ?>"
                       data-below-target="<?= (int) ($pr['below_target'] ?? 0) === 1 ? '1' : '0' ?>"
                       data-conflict="<?= ($prConflict && $prResolution !== 'regular') ? '1' : '0' ?>"
                       data-label="<?= Security::escape(trim((string) ($pr['product_name'] ?? '') . ' – ' . (string) ($pr['variant_name'] ?? ''), ' –')) ?>">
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
        <td data-label="<?= $isCentral ? 'Product' : 'Pack' ?>" class="<?= $isCentral ? 'at-cell-block at-pricing-review-cell--identity' : 'at-pricing-review-cell--identity' ?>">
            <?php if ($isCentral): ?>
                <div class="at-review-ident at-pricing-review-ident">
                    <a class="at-pricing-review-ident__product" href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $pr['product_id'] ?>#pricing"><?= Security::escape((string) $pr['product_name']) ?></a>
                    <?php if ((string) ($pr['variant_name'] ?? '') !== ''): ?>
                        <div class="at-pricing-review-ident__variant"><?= Security::escape((string) $pr['variant_name']) ?></div>
                    <?php endif; ?>
                    <?php if (trim((string) ($pr['sku'] ?? '')) !== ''): ?>
                        <div class="at-pricing-review-ident__sku at-muted"><?= Security::escape((string) $pr['sku']) ?></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <span class="at-pricing-review-ident__variant"><?= Security::escape((string) $pr['variant_name']) ?></span>
            <?php endif; ?>
            <div class="at-pricing-review-badges">
                <span class="at-status <?= admin_status_class(str_replace('_', ' ', $prStatus)) ?>"><?= Security::escape(PricingReview::STATUSES[$prStatus] ?? $prStatus) ?></span>
                <?php if ((int) ($pr['below_target'] ?? 0) === 1): ?>
                    <span class="at-status at-status--warn"><?= $isCentral ? 'Below target margin' : 'Below target' ?></span>
                <?php endif; ?>
            </div>
            <?php if ($prIsConfig): ?>
                <p class="at-pricing-review-config-err"><?= Security::escape((string) ($pr['error_text'] ?? 'Configuration incomplete.')) ?></p>
            <?php endif; ?>
        </td>
        <td data-label="<?= $isCentral ? 'Current price' : 'Current' ?>" class="text-right at-num">
            <?= $reviewMoney($pr['current_price']) ?>
            <?php if ($pr['sale_price'] !== null && (float) $pr['sale_price'] > 0 && (float) $pr['sale_price'] < (float) $pr['regular_price']): ?>
                <div class="text-xs at-muted"><?= $isCentral ? 'regular ' . $reviewMoney($pr['regular_price']) . ', on sale' : 'on sale' ?></div>
            <?php endif; ?>
        </td>
        <td data-label="<?= $isCentral ? 'Total cost' : 'Cost' ?>" class="text-right at-num"><?= $reviewMoney($pr['total_cost']) ?></td>
        <td data-label="<?= $isCentral ? 'Suggested price' : 'Suggested' ?>" class="text-right at-num at-pricing-suggested">
            <?php if ($prStatus === 'custom' && $pr['custom_price'] !== null): ?>
                <?= $reviewMoney($pr['custom_price']) ?>
                <div class="text-xs at-muted font-normal">custom · suggested <?= $reviewMoney($pr['suggested_price']) ?></div>
            <?php elseif ($isCentral && $prIsApplied && $pr['applied_price'] !== null): ?>
                <?= $reviewMoney($pr['applied_price']) ?>
                <div class="text-xs at-muted font-normal">applied</div>
            <?php else: ?>
                <?= $reviewMoney($pr['suggested_price']) ?>
            <?php endif; ?>
        </td>
        <td data-label="<?= $isCentral ? 'Target margin' : 'Margin' ?>" class="text-right at-num"><?= $reviewPct($pr['target_margin_pct']) ?></td>
        <td data-label="Difference" class="text-right at-num">
            <?php if ($prDiff !== null): ?>
                <?php if (abs($prDiff) <= 0.004): ?>
                    <span class="at-pricing-diff--flat">No change</span>
                <?php elseif ($prDiff > 0): ?>
                    <span class="at-pricing-diff--up">₹<?= number_format(abs($prDiff), 2) ?></span>
                <?php else: ?>
                    <span class="at-pricing-diff--down">₹<?= number_format(abs($prDiff), 2) ?></span>
                <?php endif; ?>
            <?php else: ?>—<?php endif; ?>
        </td>
        <td data-label="Actions" class="is-actions at-pricing-review-cell--actions">
            <?php if ($prIsApplied): ?>
                <span class="text-xs at-muted">Published <?= Security::escape((string) ($pr['applied_at'] ?? '')) ?></span>
            <?php elseif ($prStatus === 'needs_recalculation'): ?>
                <span class="at-pricing-review-inline-note">Inputs changed — recalculate, then review again.</span>
            <?php elseif ($prIsConfig): ?>
                <?php if ($isCentral): ?>
                    <a class="at-btn at-btn--sm at-btn--secondary at-focusable" href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $pr['product_id'] ?>#pricing">Fix configuration</a>
                <?php else: ?>
                    <span class="at-pricing-review-inline-note">Fix configuration above and recalculate.</span>
                <?php endif; ?>
            <?php elseif ($prReviewable): ?>
                <div class="at-pricing-row-actions">
                    <?php if ($prStatus !== 'accepted'): ?>
                        <button type="submit" class="at-btn at-btn--sm at-btn--primary at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($acceptValue) ?>">Accept</button>
                    <?php endif; ?>
                    <?php if ($prStatus !== 'rejected'): ?>
                        <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($rejectValue) ?>">Reject</button>
                    <?php endif; ?>
                    <?php if ($prStatus !== 'pending'): ?>
                        <button type="submit" class="at-btn at-btn--sm at-btn--ghost at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($undoValue) ?>">Undo</button>
                    <?php endif; ?>
                    <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-pricing-detail-toggle
                            data-target="<?= Security::escape($detailId) ?>" data-panel="custom"
                            aria-expanded="false" aria-controls="<?= Security::escape($detailId) ?>-custom">Custom price</button>
                    <?php if ($prSnap !== []): ?>
                        <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-pricing-detail-toggle
                                data-target="<?= Security::escape($detailId) ?>" data-panel="breakdown"
                                aria-expanded="false" aria-controls="<?= Security::escape($detailId) ?>-breakdown">Breakdown</button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </td>
    </tr>
    <?php if ($prSnap !== [] || $prReviewable): ?>
    <tr class="at-pricing-review-detail" id="<?= Security::escape($detailId) ?>" hidden>
        <td colspan="8" class="at-pricing-review-detail__cell">
            <div class="at-pricing-review-detail__inner">
                <?php if ($prSnap !== []): ?>
                    <details class="at-pricing-detail-fold" id="<?= Security::escape($detailId) ?>-breakdown" data-at-pricing-detail-section="breakdown">
                        <summary class="at-pricing-detail-fold__summary">Cost breakdown</summary>
                        <div class="at-pricing-detail-fold__body">
                            <?php
                            PricingDisplay::renderBreakdownPanel(
                                $prSnap,
                                $reviewMoney,
                                (string) ($pr['rounding_mode'] ?? ''),
                                isset($pr['total_cost']) ? (float) $pr['total_cost'] : null
                            );
                            ?>
                            <p class="at-muted text-xs m-0">Calculated <?= Security::escape((string) ($pr['calculated_at'] ?? '')) ?></p>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if ($prReviewable && !$prIsApplied && !$prIsConfig): ?>
                    <details class="at-pricing-detail-fold" id="<?= Security::escape($detailId) ?>-custom" data-at-custom-box data-at-pricing-detail-section="custom">
                        <summary class="at-pricing-detail-fold__summary">Custom price</summary>
                        <div class="at-pricing-detail-fold__body">
                            <div class="at-pricing-custom-form">
                                <label class="at-label" for="pr_custom_price_<?= $prSid ?>">Selling price (₹)</label>
                                <div class="at-pricing-custom-form__row">
                                    <input id="pr_custom_price_<?= $prSid ?>" name="custom_price" type="number" step="0.01" min="0.01" inputmode="decimal"
                                           class="at-input at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                           data-at-custom-input
                                           data-cost="<?= Security::escape((string) ($pr['total_cost'] ?? '0')) ?>"
                                           data-target="<?= Security::escape((string) ($pr['target_margin_pct'] ?? '0')) ?>"
                                           data-current="<?= Security::escape((string) ($pr['current_price'] ?? '0')) ?>"
                                           data-suggested="<?= Security::escape((string) ($pr['suggested_price'] ?? '0')) ?>"
                                           value="<?= $prStatus === 'custom' && $pr['custom_price'] !== null ? Security::escape(number_format((float) $pr['custom_price'], 2, '.', '')) : '' ?>">
                                    <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                            name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($customValue) ?>">Save custom</button>
                                </div>
                                <p class="text-xs at-muted m-0" data-at-custom-preview>Enter a price to preview profit and margin.</p>
                                <div data-at-custom-confirm hidden>
                                    <label class="flex items-center gap-2 text-xs">
                                        <input type="checkbox" name="confirm_below_target" value="1" class="at-focusable" form="<?= Security::escape($rowFormId) ?>">
                                        Confirm below-target-margin price
                                    </label>
                                    <input name="custom_reason" class="at-input at-focusable mt-1" style="max-width:18rem" form="<?= Security::escape($rowFormId) ?>"
                                           placeholder="Reason (required below target)" maxlength="255"
                                           value="<?= Security::escape((string) ($pr['custom_reason'] ?? '')) ?>">
                                </div>
                            </div>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if ($prConflict && $prReviewable): ?>
                    <div class="at-pricing-sale-conflict">
                        <p class="m-0">Suggested price is at or above the regular price while a sale is active.</p>
                        <label class="flex items-center gap-1">
                            <input type="radio" name="sale_resolution" value="regular" form="<?= Security::escape($rowFormId) ?>"<?= $prResolution === 'regular' ? ' checked' : '' ?>>
                            Update regular price and end the sale
                        </label>
                        <label class="flex items-center gap-1">
                            <input type="radio" name="sale_resolution" value="skip" form="<?= Security::escape($rowFormId) ?>"<?= $prResolution === 'skip' ? ' checked' : '' ?>>
                            Skip this variant when saving
                        </label>
                        <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="<?= Security::escape($rowFormId) ?>"
                                name="<?= Security::escape($decideField) ?>" value="<?= Security::escape($saleValue) ?>">Save choice</button>
                    </div>
                <?php endif; ?>
            </div>
        </td>
    </tr>
    <?php endif;
endforeach;
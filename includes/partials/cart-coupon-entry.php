<?php

declare(strict_types=1);

/**
 * Coupon entry + applied state, shared by cart and checkout.
 * JS hooks (cart.js) are unchanged: #at-coupon-form, #coupon_code, [data-at-coupon-apply],
 * [data-at-coupon-remove], [data-at-coupon-feedback], [data-at-coupon-another], data-applied-code.
 *
 * @var array<string, mixed> $totals
 */
$cpnApplied = catalogue_cart_coupon_applied($totals);
$cpnCode = $cpnApplied ? trim((string) $totals['coupon_code']) : '';
$cpnDiscount = $cpnApplied ? (float) ($totals['coupon_discount'] ?? 0) : 0.0;
$cpnDraft = $cpnApplied ? '' : (string) ($totals['coupon_code'] ?? '');
?>
<form id="at-coupon-form" class="at-cpn" novalidate<?= $cpnApplied ? ' data-applied-code="' . Security::escape($cpnCode) . '"' : '' ?>>
    <?= Csrf::field() ?>
    <div class="at-cpn__applied<?= $cpnApplied ? '' : ' hidden' ?>" data-at-coupon-applied role="status">
        <span class="at-cpn__applied-icon" aria-hidden="true"><?= at_icon('check-circle', 'w-6 h-6') ?></span>
        <div class="at-cpn__applied-main">
            <p class="at-cpn__applied-title">
                <span class="at-cpn__applied-code" data-at-coupon-applied-code><?= Security::escape($cpnCode) ?></span>
                <span class="at-cpn__applied-badge">Applied</span>
            </p>
            <p class="at-cpn__applied-save<?= $cpnDiscount > 0 ? '' : ' hidden' ?>" data-at-coupon-applied-save-wrap>You saved <strong data-at-coupon-applied-save><?= $cpnDiscount > 0 ? Security::escape(catalogue_format_price($cpnDiscount)) : '' ?></strong> with this coupon</p>
        </div>
        <button type="button" id="at-coupon-remove" class="at-cpn__remove at-focusable" data-at-coupon-remove>Remove</button>
    </div>
    <details class="at-cpn__box at-coupon-another" data-at-coupon-another>
        <summary class="at-cpn__summary at-focusable" data-at-coupon-another-summary>
            <span class="at-cpn__icon" aria-hidden="true"><?= at_icon('tag', 'w-5 h-5') ?></span>
            <span class="at-cpn__text">
                <span class="at-cpn__title" data-at-coupon-head-label><?= $cpnApplied ? 'Have another coupon?' : 'Have a coupon code?' ?></span>
                <span class="at-cpn__sub" data-at-coupon-head-sub><?= $cpnApplied ? 'Replace it with a different code' : 'Apply a code and save more on your order' ?></span>
            </span>
            <span class="at-cpn__chev" aria-hidden="true"><?= at_icon('chevron-down', 'w-5 h-5') ?></span>
        </summary>
        <div class="at-cpn__panel">
            <label class="at-cpn__label" for="coupon_code">Coupon code</label>
            <div class="at-cpn__row">
                <input id="coupon_code" name="coupon_code" class="at-input at-cpn__input at-focusable" placeholder="Enter coupon code" value="<?= Security::escape($cpnDraft) ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" enterkeyhint="go">
                <button type="submit" id="at-coupon-apply" class="at-btn at-btn--primary at-cpn__apply at-focusable" data-at-coupon-apply>Apply</button>
            </div>
            <p id="at-coupon-feedback" class="at-cpn__feedback hidden" data-at-coupon-feedback role="alert"></p>
        </div>
    </details>
</form>

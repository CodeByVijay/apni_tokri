<?php

declare(strict_types=1);

/**
 * Compact automatic-offer messaging (cart and checkout). Coupons stay in cart-offers.php.
 *
 * @var array<string, mixed>|null $autoOfferCtx from CartAutomaticOfferService::forCart
 */
$autoOfferCtx = $autoOfferCtx ?? CartAutomaticOfferService::forCart(
    CartService::currentPricingLines(),
    CustomerAuth::id(),
    $totals ?? CartService::totals()
);
if (empty($autoOfferCtx['render'])) {
    return;
}
$applied = $autoOfferCtx['applied'] ?? null;
$unlock = $autoOfferCtx['unlock'] ?? null;
$notice = trim((string) ($autoOfferCtx['notice'] ?? ''));
$autoOfferCountdownInBlock = !empty($autoOfferCountdownInBlock);
$appliedCountdownUnix = 0;
if ($autoOfferCountdownInBlock && is_array($applied)) {
    $appliedCountdownUnix = (int) ($applied['countdown_end_unix'] ?? 0);
}
$showAppliedCountdown = $appliedCountdownUnix > 0;
?>
<div class="at-cart-auto-offer" data-cart-auto-offer-wrap>
    <?php if (is_array($applied)): ?>
        <div class="at-cart-auto-offer__block at-cart-auto-offer__block--applied" data-cart-auto-applied role="status">
            <p class="at-cart-auto-offer__title"><?= Security::escape($applied['name']) ?> applied!</p>
            <p class="at-cart-auto-offer__save">You saved <strong><?= Security::escape(catalogue_format_price((float) $applied['amount'])) ?></strong> with this offer.</p>
            <?php if ($autoOfferCountdownInBlock): ?>
                <div data-cart-auto-applied-countdown-wrap class="<?= $showAppliedCountdown ? '' : 'hidden' ?>"<?= $showAppliedCountdown ? '' : ' hidden' ?>>
                    <?php
                    $countdownEndUnix = $showAppliedCountdown ? $appliedCountdownUnix : 0;
                    $countdownForceShell = true;
                    $countdownContext = 'cart-applied';
                    $countdownOfferId = (int) ($applied['offer_id'] ?? 0);
                    $countdownPricingRefresh = true;
                    require APNI_TOKRI_ROOT . '/includes/partials/offer-countdown.php';
                    unset($countdownForceShell, $countdownContext, $countdownOfferId, $countdownPricingRefresh);
                    ?>
                </div>
            <?php endif; ?>
            <p class="at-cart-auto-offer__foot">Automatically applied. No coupon code required.</p>
            <?php if (empty($applied['stack_with_coupons'])): ?>
                <p class="at-cart-auto-offer__note">Cannot be combined with coupon codes while this offer applies.</p>
            <?php endif; ?>
            <?php if ($notice !== ''): ?>
                <p class="at-cart-auto-offer__note at-cart-auto-offer__note--warn" data-cart-auto-notice><?= Security::escape($notice) ?></p>
            <?php endif; ?>
        </div>
    <?php elseif (is_array($unlock)): ?>
        <div class="at-cart-auto-offer__block at-cart-auto-offer__block--unlock" data-cart-auto-unlock role="status">
            <p class="at-cart-auto-offer__title"><?= Security::escape((string) ($unlock['headline'] ?? '')) ?></p>
            <?php if (!empty($unlock['login_only'])): ?>
                <p class="at-cart-auto-offer__msg">
                    <a class="at-cart-auto-offer__login at-focusable" href="<?= Security::escape(url_base()) ?>/account/login.php">Sign in</a>
                    to check first-order eligibility for <?= Security::escape((string) ($unlock['name'] ?? 'this offer')) ?>.
                </p>
            <?php else: ?>
                <p class="at-cart-auto-offer__msg">Add <strong><?= Security::escape((string) ($unlock['shortfall_display'] ?? '')) ?></strong> more in products to unlock this offer.</p>
            <?php endif; ?>
            <?php
            $scopeLine = trim((string) ($unlock['scope_line'] ?? ''));
            if ($scopeLine !== ''):
                ?>
                <p class="at-cart-auto-offer__scope"><?= Security::escape($scopeLine) ?></p>
            <?php endif; ?>
            <?php if (empty($unlock['login_only']) && (float) ($unlock['min'] ?? 0) > 0): ?>
                <div class="at-cart-auto-offer__progress" aria-hidden="true">
                    <div class="at-cart-auto-offer__progress-track">
                        <div class="at-cart-auto-offer__progress-fill" style="width: <?= Security::escape(number_format((float) ($unlock['progress_pct'] ?? 0), 1, '.', '')) ?>%;"></div>
                    </div>
                    <p class="at-cart-auto-offer__progress-label tabular-nums">
                        <span><?= Security::escape((string) ($unlock['merch_display'] ?? '')) ?></span>
                        <span class="at-cart-auto-offer__progress-sep">/</span>
                        <span><?= Security::escape((string) ($unlock['min_display'] ?? '')) ?></span>
                    </p>
                </div>
                <p class="at-cart-auto-offer__fine">Offer minimum is based on item totals after product discounts — not delivery charges or the order minimum.</p>
            <?php endif; ?>
            <?php if (!empty($unlock['needs_login']) && empty($unlock['login_only'])): ?>
                <p class="at-cart-auto-offer__fine">
                    <a class="at-cart-auto-offer__login at-focusable" href="<?= Security::escape(url_base()) ?>/account/login.php">Sign in</a>
                    to check first-order eligibility.
                </p>
            <?php endif; ?>
            <p class="at-cart-auto-offer__fine">The best eligible automatic offer applies at checkout — adding items may change which offer wins.</p>
        </div>
    <?php endif; ?>
</div>
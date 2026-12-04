<?php

declare(strict_types=1);

/**
 * Shared promotional offer card (home, category, product list).
 *
 * @var array<string, mixed> $offer
 * @var string|null $offerDealContext 'home'|'category'|'product' — hides a CTA that would link to the current page
 */
$offer = $offer ?? [];
$offerDealContext = $offerDealContext ?? 'home';
$hasTimer = !empty($offer['countdown_end_unix']);
$scope = (string) ($offer['scope'] ?? 'store');
$ctaUrl = isset($offer['cta_url']) ? (string) $offer['cta_url'] : '';
if (($offerDealContext === 'category' && $scope === 'category') || ($offerDealContext === 'product' && $scope === 'product')) {
    $ctaUrl = '';
}
$badge = $hasTimer ? 'Limited time' : 'Automatic offer';
$applyLine = trim((string) ($offer['apply_line'] ?? $offer['description'] ?? ''));
$conditions = trim((string) ($offer['conditions_line'] ?? ''));
$validity = trim((string) ($offer['validity_line'] ?? ''));
$foot = trim((string) ($offer['foot_line'] ?? ''));
?>
<article class="at-offer-deal<?= $hasTimer ? '' : ' at-offer-deal--no-timer' ?>">
    <div class="at-offer-deal__info">
        <span class="at-offer-deal__badge"><?= Security::escape($badge) ?></span>
        <p class="at-offer-deal__headline"><?= Security::escape((string) ($offer['headline'] ?? '')) ?></p>
        <p class="at-offer-deal__name"><?= Security::escape((string) ($offer['name'] ?? '')) ?></p>
        <?php if ($applyLine !== ''): ?>
            <p class="at-offer-deal__desc"><?= Security::escape($applyLine) ?></p>
        <?php endif; ?>
        <?php if ($conditions !== ''): ?>
            <p class="at-offer-deal__meta"><?= Security::escape($conditions) ?></p>
        <?php endif; ?>
        <?php if ($validity !== ''): ?>
            <p class="at-offer-deal__meta at-offer-deal__meta--light"><?= Security::escape($validity) ?></p>
        <?php endif; ?>
        <?php if ($foot !== ''): ?>
            <p class="at-offer-deal__fine"><?= Security::escape($foot) ?></p>
        <?php endif; ?>
        <?php if (!empty($offer['needs_login'])): ?>
            <p class="at-offer-deal__fine">
                <a class="at-offer-deal__login at-focusable" href="<?= Security::escape(url_base()) ?>/account/login.php">Sign in</a>
                to check first-order eligibility.
            </p>
        <?php endif; ?>
        <?php if ($ctaUrl !== ''): ?>
            <a href="<?= Security::escape($ctaUrl) ?>" class="at-offer-deal__cta at-focusable">Shop this offer <?= at_icon('arrow-right', 'w-4 h-4') ?></a>
        <?php endif; ?>
    </div>
    <?php if ($hasTimer): ?>
        <div class="at-offer-deal__timer">
            <?php
            $countdownEndUnix = (int) $offer['countdown_end_unix'];
            $countdownContext = 'deal-home';
            $countdownOfferId = (int) ($offer['offer_id'] ?? 0);
            require APNI_TOKRI_ROOT . '/includes/partials/offer-countdown.php';
            unset($countdownContext, $countdownOfferId);
            ?>
        </div>
    <?php endif; ?>
</article>
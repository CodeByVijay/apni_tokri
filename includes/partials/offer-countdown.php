<?php

declare(strict_types=1);

/** @var int $countdownEndUnix server-side expiry (Asia/Kolkata → unix) */
/** @var bool $countdownForceShell when true, emit hidden shell for client-driven PDP updates */
/** @var string $countdownContext cart-applied|cart-summary|checkout-summary|pdp|deal-home */
/** @var int $countdownOfferId authoritative offer id for expiry dedupe */
/** @var bool $countdownPricingRefresh when true, expiry triggers cart/checkout quote refresh */
$countdownForceShell = !empty($countdownForceShell);
$countdownContext = trim((string) ($countdownContext ?? ''));
$countdownOfferId = (int) ($countdownOfferId ?? 0);
$countdownPricingRefresh = !empty($countdownPricingRefresh);
if ($countdownEndUnix <= 0 && !$countdownForceShell) {
    return;
}
$countdownHidden = $countdownEndUnix <= 0;
?>
<div class="at-offer-countdown<?= $countdownHidden ? ' hidden' : '' ?>" data-at-offer-countdown data-countdown-end="<?= (int) $countdownEndUnix ?>"<?= $countdownContext !== '' ? ' data-countdown-context="' . Security::escape($countdownContext) . '"' : '' ?><?= $countdownOfferId > 0 ? ' data-countdown-offer-id="' . $countdownOfferId . '"' : '' ?><?= $countdownPricingRefresh ? ' data-countdown-pricing-refresh="1"' : '' ?> role="status" aria-label="Offer countdown"<?= $countdownHidden ? ' hidden' : '' ?>>
    <span class="at-offer-countdown__head">Offer ends in</span>
    <span class="at-offer-countdown__sr" data-at-offer-countdown-value aria-live="polite"></span>
    <div class="at-offer-countdown__units" aria-hidden="true">
        <span class="at-offer-countdown__unit">
            <span class="at-offer-countdown__num" data-at-offer-countdown-days>00</span>
            <span class="at-offer-countdown__lbl">Days</span>
        </span>
        <span class="at-offer-countdown__unit">
            <span class="at-offer-countdown__num" data-at-offer-countdown-hours>00</span>
            <span class="at-offer-countdown__lbl">Hours</span>
        </span>
        <span class="at-offer-countdown__unit">
            <span class="at-offer-countdown__num" data-at-offer-countdown-mins>00</span>
            <span class="at-offer-countdown__lbl">Minutes</span>
        </span>
        <span class="at-offer-countdown__unit">
            <span class="at-offer-countdown__num" data-at-offer-countdown-secs>00</span>
            <span class="at-offer-countdown__lbl">Seconds</span>
        </span>
    </div>
</div>

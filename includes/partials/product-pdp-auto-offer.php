<?php

declare(strict_types=1);

/**
 * @var array{pdp: ?array<string, mixed>, hint: ?string} $pdpOfferBundle
 * @var array<string, array{pdp: ?array, hint: ?string}> $pdpOfferMap
 */
$pdpOfferBundle = $pdpOfferBundle ?? ['pdp' => null, 'hint' => null];
$pdpOfferMap = $pdpOfferMap ?? [];
$pdp = $pdpOfferBundle['pdp'] ?? null;
$hint = $pdpOfferBundle['hint'] ?? null;
$hasBlock = $pdp !== null || ($hint !== null && $hint !== '');
if (!$hasBlock) {
    return;
}
$pdpCountdownUnix = $pdp !== null && isset($pdp['countdown_end_unix']) ? (int) $pdp['countdown_end_unix'] : 0;
$pdpShowCountdown = $pdpCountdownUnix > 0;
?>
<div class="at-pdp-auto-offer" id="at-pdp-auto-offer" data-pdp-offer-map="<?= Security::escape(json_encode($pdpOfferMap, JSON_THROW_ON_ERROR)) ?>"<?= ($pdp === null && ($hint === null || $hint === '')) ? ' hidden' : '' ?>>
    <?php if ($pdp !== null): ?>
        <p class="at-pdp-auto-offer__headline" data-pdp-offer-headline><?= Security::escape((string) ($pdp['headline'] ?? '')) ?></p>
        <?php if (trim((string) ($pdp['conditions'] ?? '')) !== ''): ?>
            <p class="at-pdp-auto-offer__line" data-pdp-offer-conditions><?= Security::escape((string) $pdp['conditions']) ?></p>
        <?php else: ?>
            <p class="at-pdp-auto-offer__line" data-pdp-offer-conditions hidden></p>
        <?php endif; ?>
        <div data-pdp-offer-countdown-wrap class="<?= $pdpShowCountdown ? '' : 'hidden' ?>"<?= $pdpShowCountdown ? '' : ' hidden' ?>>
            <?php
            $countdownEndUnix = $pdpShowCountdown ? $pdpCountdownUnix : 0;
            $countdownForceShell = true;
            $countdownContext = 'pdp';
            $countdownOfferId = (int) ($pdp['offer_id'] ?? 0);
            require APNI_TOKRI_ROOT . '/includes/partials/offer-countdown.php';
            unset($countdownForceShell, $countdownContext, $countdownOfferId);
            ?>
        </div>
        <?php if (!$pdpShowCountdown && trim((string) ($pdp['validity'] ?? '')) !== ''): ?>
            <p class="at-pdp-auto-offer__line at-pdp-auto-offer__line--muted" data-pdp-offer-validity><?= Security::escape((string) $pdp['validity']) ?></p>
        <?php else: ?>
            <p class="at-pdp-auto-offer__line at-pdp-auto-offer__line--muted" data-pdp-offer-validity hidden></p>
        <?php endif; ?>
        <p class="at-pdp-auto-offer__foot" data-pdp-offer-foot><?= Security::escape((string) ($pdp['foot'] ?? '')) ?></p>
    <?php else: ?>
        <p class="at-pdp-auto-offer__headline" data-pdp-offer-headline hidden></p>
        <p class="at-pdp-auto-offer__line" data-pdp-offer-conditions hidden></p>
        <div data-pdp-offer-countdown-wrap hidden>
            <?php
            $countdownEndUnix = 0;
            $countdownForceShell = true;
            require APNI_TOKRI_ROOT . '/includes/partials/offer-countdown.php';
            unset($countdownForceShell);
            ?>
        </div>
        <p class="at-pdp-auto-offer__line at-pdp-auto-offer__line--muted" data-pdp-offer-validity hidden></p>
        <p class="at-pdp-auto-offer__foot" data-pdp-offer-foot hidden></p>
    <?php endif; ?>
    <p class="at-pdp-auto-offer__hint text-xs at-muted" data-pdp-offer-hint<?= $hint === null || $hint === '' ? ' hidden' : '' ?>><?= $hint !== null && $hint !== '' ? Security::escape($hint) : '' ?></p>
</div>
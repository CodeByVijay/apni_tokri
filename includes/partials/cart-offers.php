<?php

declare(strict_types=1);

/**
 * Cart "Available offers" (server-rendered; all eligibility comes from CouponOfferService).
 *
 * @var list<array<string, mixed>> $offers
 */
$offers = $offers ?? [];
if ($offers === []) {
    echo '<section id="at-offers" data-at-offers hidden></section>';

    return;
}
// Directly shown: only offers usable on this cart (applied first, then highest real saving).
// CouponOfferService already ranks them; the rest live in the "View all offers" modal.
$eligibleOffers = array_values(array_filter($offers, static function (array $o): bool {
    return !empty($o['eligible']);
}));
$preview = array_slice($eligibleOffers, 0, 3);
$eligibleCount = count($eligibleOffers);
$hasMore = count($offers) > 1;

$card = static function (array $o, bool $compact, int $idx = 0): string {
    $applied = !empty($o['applied']);
    $eligible = !empty($o['eligible']);
    $best = !empty($o['best']) && !$applied;
    $state = $applied ? 'is-applied' : ($eligible ? 'is-eligible' : 'is-locked');
    $cls = 'at-vo-card ' . $state . ($best ? ' is-best' : '') . ($compact ? ' at-vo-card--row' : '');
    $code = Security::escape((string) $o['code']);
    ob_start();
    ?>
    <article class="<?= $cls ?>" data-offer-code="<?= $code ?>">
        <div class="at-vo-card__top">
            <p class="at-vo-card__value"><?= Security::escape((string) $o['headline']) ?></p>
            <?php if ($applied): ?>
                <span class="at-vo-card__badge at-vo-card__badge--applied"><?= at_icon('check', 'w-3 h-3') ?>Applied</span>
            <?php elseif ($best): ?>
                <span class="at-vo-card__badge">Best savings</span>
            <?php endif; ?>
        </div>
        <p class="at-vo-card__code-row"><span class="at-vo-card__code"><?= $code ?></span></p>
        <p class="at-vo-card__desc"><?= Security::escape((string) $o['description']) ?></p>
        <?php
        $facts = [];
        if ($o['min_order'] !== null) {
            $facts[] = 'Min order ' . catalogue_format_price((float) $o['min_order']);
        }
        if ($o['max_discount'] !== null) {
            $facts[] = 'Up to ' . catalogue_format_price((float) $o['max_discount']) . ' off';
        }
        foreach ((array) ($o['tags'] ?? []) as $tag) {
            $facts[] = (string) $tag;
        }
        ?>
        <?php if ($facts !== []): ?>
            <ul class="at-vo-card__facts">
                <?php foreach ($facts as $fact): ?><li><?= Security::escape($fact) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <div class="at-vo-card__foot">
            <?php if ($eligible): ?>
                <p class="at-vo-card__save"><?= at_icon('check-circle', 'w-4 h-4') ?><span>You save <strong><?= Security::escape(catalogue_format_price((float) $o['discount'])) ?></strong> on this cart</span></p>
            <?php else: ?>
                <p class="at-vo-card__hint"><?= at_icon('info', 'w-4 h-4') ?><span><?= Security::escape((string) $o['hint']) ?></span></p>
            <?php endif; ?>
            <?php if ($applied): ?>
                <span class="at-btn at-vo-card__btn at-vo-card__btn--applied" role="img" aria-label="Coupon <?= $code ?> applied"><?= at_icon('check', 'w-4 h-4') ?>APPLIED</span>
            <?php elseif ($eligible): ?>
                <button type="button" class="at-btn at-btn--primary at-vo-card__btn at-focusable" data-at-offer-apply data-code="<?= $code ?>" aria-label="Apply coupon <?= $code ?>">Apply</button>
            <?php else: ?>
                <button type="button" class="at-btn at-btn--ghost at-vo-card__btn" disabled aria-disabled="true">Locked</button>
            <?php endif; ?>
        </div>
    </article>
    <?php

    return (string) ob_get_clean();
};
?>
<section id="at-offers" class="at-vo" data-at-offers aria-labelledby="at-offers-title">
    <div class="at-vo__head">
        <h2 id="at-offers-title" class="at-vo__title"><span class="at-vo__title-icon" aria-hidden="true"><?= at_icon('tag', 'w-4 h-4') ?></span>Available offers<?php if ($eligibleCount > 0): ?> <span class="at-vo__count"><?= (int) $eligibleCount ?> <?= $eligibleCount === 1 ? 'offer' : 'offers' ?> for you</span><?php endif; ?></h2>
        <?php if ($hasMore): ?>
            <button type="button" class="at-vo__all at-focusable" data-at-offers-open aria-haspopup="dialog" aria-controls="at-offers-sheet">View all offers (<?= count($offers) ?>)</button>
        <?php endif; ?>
    </div>
    <?php if ($preview === []): ?>
        <div class="at-vo__empty"><span class="at-vo__empty-icon" aria-hidden="true"><?= at_icon('tag', 'w-5 h-5') ?></span><div><p class="at-vo__empty-title">No offers apply to this cart yet</p><p class="at-vo__empty-sub">Open all offers to see what you can unlock by adding more items.</p></div></div>
    <?php else: ?>
    <div class="at-vo__grid" role="list" style="--vo-cols-2:<?= min(2, count($preview)) ?>;--vo-cols-3:<?= min(3, count($preview)) ?>">
        <?php foreach ($preview as $i => $o): ?>
            <div role="listitem" class="at-vo__cell"><?= $card($o, false, $i) ?></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($hasMore): ?>
        <div id="at-offers-sheet" class="at-modal-backdrop at-offers-sheet" data-at-offers-sheet role="dialog" aria-modal="true" aria-labelledby="at-offers-sheet-title" aria-hidden="true">
            <div class="at-modal at-offers-modal">
                <div class="at-modal__header at-offers-modal__header">
                    <div class="min-w-0">
                        <h3 id="at-offers-sheet-title" class="at-modal__title">Available offers</h3>
                        <p class="at-offers-modal__sub">Choose an offer and save more on your order.</p>
                    </div>
                    <button type="button" class="at-close at-focusable" data-at-offers-close aria-label="Close offers">×</button>
                </div>
                <p class="at-offers-modal__feedback hidden" data-at-offers-sheet-feedback role="alert"></p>
                <div class="at-modal__body at-offers-sheet__list">
                    <?php foreach ($offers as $o): ?>
                        <?= $card($o, true) ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</section>

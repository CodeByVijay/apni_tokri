<?php

declare(strict_types=1);

$svPromo = class_exists('PartnerStorefrontVisibility') ? PartnerStorefrontVisibility::getConfig() : [];
if (empty($svPromo['show_homepage'])) {
    return;
}
?>
<section class="at-section at-section--white" id="partner-program" aria-labelledby="at-partner-promo-title">
    <div class="at-container">
        <div class="at-card p-6 sm:p-8 flex flex-col md:flex-row md:items-center md:justify-between gap-6 border border-[var(--at-line)] bg-[var(--at-cream,#faf7f2)]">
            <div class="max-w-2xl space-y-2">
                <span class="at-eyebrow"><?= Security::escape((string) ($svPromo['footer_title'] ?: 'Partner Program')) ?></span>
                <h2 id="at-partner-promo-title" class="text-xl sm:text-2xl font-bold text-[var(--at-ink)]">
                    <?= Security::escape((string) $svPromo['home_heading']) ?>
                </h2>
                <p class="text-sm sm:text-base text-[var(--at-muted)] leading-relaxed">
                    <?= Security::escape((string) $svPromo['home_description']) ?>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-3 shrink-0">
                <a href="<?= Security::escape((string) $svPromo['portal_url']) ?>"
                   target="_blank" rel="noopener noreferrer"
                   class="at-btn at-btn--primary at-focusable">
                    <?= Security::escape((string) $svPromo['home_primary_cta']) ?>
                </a>
                <?php if (!empty($svPromo['home_show_secondary']) && (string) ($svPromo['login_url'] ?? '') !== ''): ?>
                    <a href="<?= Security::escape((string) $svPromo['login_url']) ?>"
                       target="_blank" rel="noopener noreferrer"
                       class="at-btn at-btn--outline at-focusable">
                        <?= Security::escape((string) $svPromo['home_secondary_cta']) ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

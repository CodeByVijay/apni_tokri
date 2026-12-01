<?php

declare(strict_types=1);

/**
 * Shared bulk-decision toolbar for the pricing review table.
 *
 * @var 'product'|'central' $bulkContext
 * @var int  $bulkPending     suggestions still waiting for a decision
 * @var int  $bulkReady       accepted / custom suggestions ready to publish
 * @var bool $bulkCanPublish  pricing.publish permission
 */
$bulkContext = $bulkContext ?? 'product';
$bulkPending = (int) ($bulkPending ?? 0);
$bulkReady = (int) ($bulkReady ?? 0);
$bulkCanPublish = (bool) ($bulkCanPublish ?? false);
$isCentralBar = $bulkContext === 'central';
?>
<div class="at-pricing-bulk">
    <div class="at-pricing-bulk__status">
        <label class="at-pricing-check">
            <input type="checkbox" class="at-focusable" data-at-review-check-all>
            <span><?= $isCentralBar ? 'Select all on this page' : 'Select all' ?></span>
        </label>
        <span class="at-pricing-chip" data-at-review-count role="status" aria-live="polite">0 selected</span>
        <span class="at-pricing-chip"><?= $bulkPending ?> pending</span>
        <span class="at-pricing-chip<?= $bulkReady > 0 ? ' at-pricing-chip--ok' : '' ?>"><?= $bulkReady ?> ready to save</span>
    </div>
    <div class="at-pricing-bulk__actions">
        <div class="at-pricing-bulk__group" role="group" aria-label="Decide on selected prices">
            <button type="submit" form="at-review-bulk-form" name="bulk_action" value="accept" class="at-btn at-btn--sm at-btn--secondary at-focusable" data-at-bulk-submit="accept" disabled>Accept selected</button>
            <button type="submit" form="at-review-bulk-form" name="bulk_action" value="reject" class="at-btn at-btn--sm at-btn--secondary at-focusable" data-at-bulk-submit="reject" disabled>Reject selected</button>
            <button type="submit" form="at-review-bulk-form" name="bulk_action" value="undo" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-bulk-submit="undo" disabled>Clear decisions</button>
        </div>
        <?php if ($bulkCanPublish): ?>
            <button type="button" class="at-btn at-btn--primary at-pricing-bulk__save at-focusable" data-at-review-save disabled aria-describedby="at-review-save-hint"><?= $isCentralBar ? 'Save selected prices…' : 'Save prices…' ?></button>
        <?php endif; ?>
    </div>
    <?php if ($bulkCanPublish): ?>
        <p class="at-pricing-bulk__hint text-xs at-muted m-0" id="at-review-save-hint" data-at-review-save-hint data-ready="<?= (int) $bulkReady ?>" role="status" aria-live="polite"></p>
    <?php endif; ?>
    <p class="at-pricing-bulk__note">
        <?= $isCentralBar
            ? 'Bulk actions apply only to the rows you ticked. Accepting never changes live prices — use Save selected prices to publish accepted and custom prices.'
            : 'Saving prices updates only the selling prices of the variants you select — product details, stock and other settings are never touched. This is independent of the Save product button.' ?>
    </p>
</div>

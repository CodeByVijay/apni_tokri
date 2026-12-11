<?php

declare(strict_types=1);

/** @var array<string, mixed> $totals from order confirmation view */
$offerName = trim((string) ($totals['offer_name'] ?? ''));
$offerAmount = (float) ($totals['offer_discount'] ?? 0);
if ($offerAmount <= 0 || $offerName === '') {
    return;
}
?>
<div class="at-order-offer-applied mt-4 text-left px-3 py-3 rounded-lg border border-[var(--at-green-100)] bg-[var(--at-green-50)]" role="status">
    <p class="text-sm font-extrabold text-[var(--at-green-dark)] m-0">Automatic offer applied</p>
    <p class="text-sm font-semibold text-[var(--at-ink)] mt-1 m-0"><?= Security::escape($offerName) ?></p>
    <p class="text-sm text-[var(--at-ink-2)] mt-1 m-0">You saved <strong><?= Security::escape(catalogue_format_price($offerAmount)) ?></strong>.</p>
</div>
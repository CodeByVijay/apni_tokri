<?php

declare(strict_types=1);

/**
 * Discount rows for order summary / invoice (uses persisted snapshot).
 *
 * @var array<string, mixed> $orderRow Raw orders row or pricing context with discount_total + snapshot cols
 * @var array<string, mixed>|null $discountPresentation from OrderDiscountAttribution::presentation
 */
$discountPresentation = $discountPresentation ?? OrderDiscountAttribution::presentation($orderRow ?? []);
$lines = $discountPresentation['lines'] ?? [];
if ($lines === []) {
    return;
}
?>
<?php foreach ($lines as $line): ?>
    <div class="is-saving">
        <dt><?= Security::escape((string) ($line['label'] ?? 'Discount')) ?></dt>
        <dd>−<?= Security::escape(catalogue_format_price((float) ($line['amount'] ?? 0))) ?></dd>
    </div>
<?php endforeach; ?>
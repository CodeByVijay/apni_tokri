<?php

declare(strict_types=1);

/**
 * Shared pricing review table header (product Cost tab + central Review Prices).
 *
 * @var 'product'|'central' $reviewContext
 */
$reviewContext = $reviewContext ?? 'product';
?>
<thead><tr>
    <th scope="col" class="at-pricing-cell--check"><span class="sr-only">Select</span></th>
    <th scope="col" class="at-pricing-cell--ident"><?= $reviewContext === 'central' ? 'Product / variant' : 'Pack size' ?></th>
    <th scope="col" class="at-pricing-cell--num">Current price</th>
    <th scope="col" class="at-pricing-cell--num">Total cost</th>
    <th scope="col" class="at-pricing-cell--num at-pricing-cell--sugg">Suggested price</th>
    <th scope="col" class="at-pricing-cell--num">Target margin</th>
    <th scope="col" class="at-pricing-cell--num">Difference</th>
    <th scope="col" class="at-pricing-cell--actions">Actions</th>
</tr></thead>

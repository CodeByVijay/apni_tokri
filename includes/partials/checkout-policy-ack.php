<?php

declare(strict_types=1);

/**
 * Grocery checkout policy acknowledgement (implicit consent on place order).
 *
 * @var string|null $checkoutTermsUrl
 * @var string|null $checkoutRefundUrl
 * @var string|null $checkoutShippingUrl
 * @var string $checkoutPolicyAckClass extra CSS classes on the <p>
 */
$checkoutPolicyAckClass = trim((string) ($checkoutPolicyAckClass ?? ''));
?>
<p class="at-checkout-policy-note<?= $checkoutPolicyAckClass !== '' ? ' ' . Security::escape($checkoutPolicyAckClass) : '' ?>">
    By placing your order, you agree to our
    <?php if ($checkoutTermsUrl !== null): ?><a class="at-checkout-policy-note__link" href="<?= Security::escape($checkoutTermsUrl) ?>">Terms &amp; Conditions</a><?php else: ?>Terms &amp; Conditions<?php endif; ?>,
    <?php if ($checkoutRefundUrl !== null): ?><a class="at-checkout-policy-note__link" href="<?= Security::escape($checkoutRefundUrl) ?>">Refund Policy</a><?php else: ?>Refund Policy<?php endif; ?>
    and
    <?php if ($checkoutShippingUrl !== null): ?><a class="at-checkout-policy-note__link" href="<?= Security::escape($checkoutShippingUrl) ?>">Delivery Policy</a><?php else: ?>Delivery Policy<?php endif; ?>.
</p>
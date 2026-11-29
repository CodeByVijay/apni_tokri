<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

function msgOk(bool $cond, string $label): void
{
    echo ($cond ? 'OK' : 'FAIL') . ': ' . $label . "\n";
    if (!$cond) {
        exit(1);
    }
}

$noPincode = static function (string $s): bool {
    return stripos($s, 'pincode') === false;
};

msgOk($noPincode(DeliveryCustomerMessages::generalUnavailableMessage()), 'general message has no pincode word');
msgOk($noPincode(DeliveryCustomerMessages::cartUnavailableMessage()), 'cart message has no pincode word');
msgOk($noPincode(DeliveryCustomerMessages::checkoutUnavailableMessage()), 'checkout message has no pincode word');
msgOk(DeliveryCustomerMessages::isCoverageFailureCode('outside_zone'), 'outside_zone is coverage');
msgOk(DeliveryCustomerMessages::isExpansionCoverageMessage(DeliveryCustomerMessages::cartUnavailableMessage()), 'cart copy classified as expansion');
msgOk(
    DeliveryCustomerMessages::quoteFailureMessage('outside_zone', 'legacy', 'checkout') === DeliveryCustomerMessages::checkoutUnavailableMessage(),
    'quoteFailure maps checkout surface'
);
echo "ALL OK\n";
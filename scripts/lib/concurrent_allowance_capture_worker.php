<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
$dayId = (int) ($argv[1] ?? 0);
$amount = (float) ($argv[2] ?? 0);
$idem = (string) ($argv[3] ?? '');
$r = SubscriptionAllowancePaymentService::completePayment($dayId, $amount, 'simulate', 'sim_' . $idem, 'ord_' . $idem, $idem);
echo json_encode($r, JSON_UNESCAPED_UNICODE);
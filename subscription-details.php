<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

if (!CustomerService::isLoggedIn()) {
    header('Location: ' . url_base() . '/login', true, 302);
    exit;
}

$subNumber = isset($_GET['sub']) && is_string($_GET['sub']) ? trim($_GET['sub']) : '';
$base = url_base();
$customerId = CustomerAuth::id();

if ($subNumber === '' || $customerId === null || !CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
    header('Location: ' . $base . '/my-subscriptions', true, 302);
    exit;
}

$sub = CustomerSubscriptionRepository::findByNumberForCustomer($subNumber, $customerId);
if ($sub !== null) {
    SubscriptionCreditScheduleService::resolveSubscription((int) $sub['id']);
    $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subNumber, $customerId);
}
if ($sub === null) {
    layout_public_start(['pageTitle' => 'Subscription details — Veggie Tokri', 'activeNav' => 'account']);
    $emptyTitle = 'Subscription not found';
    $emptyMessage = 'We could not find this subscription on your account.';
    $emptyActionHref = $base . '/my-subscriptions';
    $emptyActionLabel = 'My subscriptions';
    require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
    layout_public_end();
    exit;
}

$snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
$name = (string) ($snapshot['name'] ?? 'Subscription');
$status = (string) $sub['status'];
$allowance = SubscriptionBasketService::dailyAllowance($snapshot);
$skipPolicy = is_array($snapshot['skip_pause_policy_json'] ?? null) ? $snapshot['skip_pause_policy_json'] : [];
$skipsUsed = SubscriptionLifecycleService::countSkips((int) $sub['id']);
$notifications = CustomerNotificationService::unreadForCustomer($customerId);
$dayCredits = SubscriptionRefundService::creditsForCustomer($customerId);
$isActive = $status === 'active';
$isPaused = $status === 'paused';
$isCompleted = $status === 'completed';
$purchasedTotal = SubscriptionCreditScheduleService::purchasedCredits($sub);
$deliveredCount = SubscriptionCreditScheduleService::deliveredCount($sub);
$remainingCredits = (int) ($sub['deliveries_remaining'] ?? 0);
$phase3Ready = SubscriptionPhase3Schema::phase3Ready();
$cancelRequest = $phase3Ready
    ? SubscriptionCancellationService::latestForSubscription((int) $sub['id'], $customerId)
    : null;
$subscriptionPaymentId = 0;
if ($phase3Ready && Install::isSchemaReady()) {
    $pst = Database::pdo()->prepare(
        "SELECT id FROM subscription_payments WHERE customer_subscription_id = ? AND status = 'captured' ORDER BY id DESC LIMIT 1"
    );
    $pst->execute([(int) $sub['id']]);
    $subscriptionPaymentId = (int) ($pst->fetchColumn() ?: 0);
}
$pauseRow = SubscriptionCreditScheduleService::currentPauseRow((int) $sub['id']);
$showCalendar = $isActive || $isPaused || $isCompleted;
$days = $showCalendar ? CustomerSubscriptionRepository::deliveryDays((int) $sub['id']) : [];
$tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
$today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$statusLabel = SubscriptionCustomerPresentation::subscriptionStatusLabel($status);
$progressPct = $purchasedTotal > 0 ? (int) min(100, round(($deliveredCount / $purchasedTotal) * 100)) : 0;

$dayPayloads = [];
if ($showCalendar) {
    foreach ($days as $day) {
        SubscriptionBasketService::backfillDayCutoff($day, $snapshot);
        $dayFresh = SubscriptionBasketRepository::dayByIdForSubscription((int) $day['id'], (int) $sub['id']) ?? $day;
        $locked = SubscriptionCutoff::isLocked($dayFresh);
        $dayStatus = (string) ($dayFresh['status'] ?? 'scheduled');
        $basket = null;
        $items = [];
        $skippedMenu = [];
        if ($isActive && $dayStatus === 'scheduled') {
            $basketResult = SubscriptionBasketService::ensureSuggestedBasket($sub, $dayFresh, $snapshot);
            $basket = $basketResult['basket'] ?? null;
            $items = $basketResult['items'] ?? [];
            $skippedMenu = $basketResult['skipped'] ?? [];
        } else {
            $basket = SubscriptionBasketRepository::basketByDayId((int) $dayFresh['id']);
            if ($basket !== null) {
                $items = SubscriptionBasketRepository::basketItems((int) $basket['id']);
            }
        }
        $basketRowStatus = $basket ? (string) $basket['status'] : '';
        $liveBasket = SubscriptionCustomerPresentation::isLiveBasketStatus($basketRowStatus);
        if (!$liveBasket) {
            $items = [];
            $basketRowStatus = '';
        }
        $orderNumber = '';
        $genOrderId = (int) ($dayFresh['generated_order_id'] ?? 0);
        if ($genOrderId > 0) {
            Install::ensureConnection();
            $on = Database::pdo()->prepare('SELECT order_number FROM orders WHERE id = ? LIMIT 1');
            $on->execute([$genOrderId]);
            $orderNumber = (string) ($on->fetchColumn() ?: '');
        }
        $total = ($liveBasket && $basket) ? (float) $basket['total_inr'] : 0.0;
        $allowanceSummary = null;
        $allowancePayment = null;
        if ($phase3Ready && $liveBasket && $basket !== null && $items !== []) {
            $allowanceSummary = SubscriptionAllowancePolicy::allowanceSummary($snapshot, $items);
            $allowancePayment = SubscriptionAllowancePaymentService::latestForDay((int) $dayFresh['id']);
        } elseif ($phase3Ready && $liveBasket && $basket !== null) {
            $allowanceSummary = SubscriptionAllowancePolicy::allowanceSummary($snapshot, []);
            $allowancePayment = SubscriptionAllowancePaymentService::latestForDay((int) $dayFresh['id']);
        }
        $state = SubscriptionCustomerPresentation::deliveryState($dayFresh, $locked, $basketRowStatus, $items !== []);
        $date = (string) $dayFresh['delivery_date'];
        $skipBlock = $isActive ? SubscriptionLifecycleService::customerSkipBlockReason($sub, $dayFresh, $skipPolicy, $skipsUsed) : 'This subscription is not active.';
        $canRestore = $isActive && $dayStatus === 'skipped' && !$locked && $date >= $today;
        $restoreHint = '';
        if ($dayStatus === 'skipped' && !$canRestore) {
            $restoreHint = !$isActive
                ? 'Restore is available only while your subscription is active.'
                : 'This delivery can no longer be restored because its selection deadline has passed.';
        }
        $dayPayloads[] = [
            'id' => (int) $dayFresh['id'],
            'date' => $date,
            'date_label' => SubscriptionCustomerPresentation::formatDeliveryDate($date),
            'index' => (int) $dayFresh['day_index'],
            'day_status' => $dayStatus,
            'locked' => $locked,
            'eligible' => $isActive && $dayStatus === 'scheduled' && !$locked,
            'cutoff' => (string) ($dayFresh['selection_cutoff_at'] ?? ''),
            'cutoff_label' => SubscriptionCustomerPresentation::formatCutoff((string) ($dayFresh['selection_cutoff_at'] ?? '')),
            'basket_status' => (string) ($dayFresh['basket_status'] ?? 'none'),
            'basket_row_status' => $basketRowStatus,
            'state' => $state,
            'order_number' => $orderNumber,
            'substitutions' => $isActive ? SubscriptionSubstitutionService::pendingForDay((int) $dayFresh['id'], $customerId) : [],
            'total' => $total,
            'allowance_summary' => $allowanceSummary,
            'allowance_payment' => $allowancePayment,
            'items' => $items,
            'skipped_menu' => $skippedMenu,
            'can_skip' => $skipBlock === null,
            'skip_hint' => $dayStatus === 'scheduled' ? (string) ($skipBlock ?? '') : '',
            'can_restore' => $canRestore,
            'restore_hint' => $restoreHint,
            'can_accept' => $isActive && !$locked && $dayStatus === 'scheduled' && $basketRowStatus === 'suggested' && $items !== [],
            'can_confirm_saved' => $isActive && !$locked && $dayStatus === 'scheduled' && $basketRowStatus === 'draft' && $items !== [],
        ];
    }
}

$variantIds = [];
foreach ($dayPayloads as $dp) {
    foreach ($dp['items'] as $it) {
        $variantIds[] = (int) ($it['variant_id'] ?? 0);
    }
}
$imageMap = SubscriptionCustomerPresentation::imagesForVariants($variantIds);
$catalogue = $isActive ? SubscriptionCustomerPresentation::pickerCatalogue() : [];

$nextDelivery = null;
foreach ($dayPayloads as $dp) {
    if ($dp['day_status'] === 'scheduled' && $dp['date'] >= $today) {
        if ($nextDelivery === null || $dp['date'] < $nextDelivery['date']) {
            $nextDelivery = $dp;
        }
    }
}
$horizonRaw = (string) ($sub['calendar_end_date'] ?? '');
$horizonLabel = $horizonRaw !== '' ? SubscriptionCustomerPresentation::formatDeliveryDate($horizonRaw) : '';
$horizonNote = 'This is the latest date currently on your schedule, not an expiry.';
if (!empty($skipPolicy['pause_allowed'])) {
    $horizonNote .= ' Skipping a delivery or pausing can move later dates when your plan allows it.';
} else {
    $horizonNote .= ' Skipping a delivery can add a later date when your plan allows it.';
}

$clientDays = [];
foreach ($dayPayloads as $dp) {
    $clientItems = [];
    foreach ($dp['items'] as $it) {
        $clientItems[] = [
            'variant_id' => (int) $it['variant_id'],
            'qty' => (float) $it['qty'],
        ];
    }
    $clientDays[] = [
        'id' => $dp['id'],
        'label' => $dp['date_label'],
        'items' => $clientItems,
    ];
}

$variantLabel = static function (int $variantId): string {
    static $cache = [];
    if ($variantId <= 0) {
        return 'item';
    }
    if (isset($cache[$variantId])) {
        return $cache[$variantId];
    }
    Install::ensureConnection();
    $stmt = Database::pdo()->prepare(
        'SELECT p.name AS product_name, v.name AS variant_name
         FROM product_variants v INNER JOIN products p ON p.id = v.product_id WHERE v.id = ? LIMIT 1'
    );
    $stmt->execute([$variantId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $cache[$variantId] = $row
        ? ((string) $row['product_name'] . ' — ' . (string) $row['variant_name'])
        : 'item';

    return $cache[$variantId];
};

layout_public_start(['pageTitle' => $name . ' — Veggie Tokri', 'activeNav' => 'account']);
$accountActive = 'subscriptions';
$accountTitle = $name;
$accountSub = $statusLabel . ' · ' . $subNumber;
require APNI_TOKRI_ROOT . '/includes/partials/account-shell-start.php';
?>
<link rel="stylesheet" href="<?= Security::escape(asset_url('assets/css/subscription-detail.css')) ?>">
<?php if ($status === 'pending_payment' || $status === 'payment_failed'): ?>
    <div class="at-alert at-alert--info">Your deliveries appear here after payment activates the subscription.</div>
<?php else: ?>
<div class="at-subdash" id="at-subdash">
    <div id="at-sub-alert" class="at-subdash__alert" role="status" hidden></div>
    <?php if ($isCompleted): ?>
        <div class="at-alert at-alert--info">This subscription is complete. Every purchased delivery has been fulfilled.</div>
    <?php endif; ?>

    <section class="at-subdash__overview" aria-label="Subscription overview">
        <article class="at-card at-subdash__stat at-subdash__stat--wide">
            <dt>Plan</dt>
            <dd><?= Security::escape($name) ?></dd>
            <p class="at-subdash__note"><?= Security::escape($subNumber) ?> · <?= Security::escape($statusLabel) ?></p>
        </article>
        <article class="at-card at-subdash__stat">
            <dt>Daily allowance</dt>
            <dd><?= Security::escape(catalogue_format_price($allowance)) ?></dd>
        </article>
        <article class="at-card at-subdash__stat">
            <dt>Purchased deliveries</dt>
            <dd><?= (int) $purchasedTotal ?></dd>
        </article>
        <article class="at-card at-subdash__stat">
            <dt>Completed</dt>
            <dd><?= (int) $deliveredCount ?></dd>
        </article>
        <article class="at-card at-subdash__stat">
            <dt>Remaining credits</dt>
            <dd><?= (int) $remainingCredits ?></dd>
        </article>
        <article class="at-card at-subdash__stat at-subdash__stat--wide">
            <dt>Delivery progress</dt>
            <dd><?= (int) $deliveredCount ?> of <?= (int) $purchasedTotal ?> completed</dd>
            <div class="at-subdash__meter" aria-hidden="true"><span style="width: <?= (int) $progressPct ?>%"></span></div>
        </article>
        <article class="at-card at-subdash__stat">
            <dt>Next delivery</dt>
            <dd><?= $nextDelivery ? Security::escape($nextDelivery['date_label']) : 'None scheduled' ?></dd>
        </article>
        <?php if ($horizonLabel !== ''): ?>
        <article class="at-card at-subdash__stat">
            <dt>Schedule horizon</dt>
            <dd><?= Security::escape($horizonLabel) ?></dd>
            <p class="at-subdash__note"><?= Security::escape($horizonNote) ?></p>
        </article>
        <?php endif; ?>
    </section>

    <?php if ($dayCredits !== []): ?>
        <div class="at-alert at-alert--info text-sm">
            <div class="min-w-0">
                <p class="font-semibold mb-1">Delivery credits and refunds</p>
                <ul class="space-y-1">
                    <?php foreach ($dayCredits as $cr): ?>
                        <li><?= Security::escape(SubscriptionCustomerPresentation::formatDeliveryDate((string) ($cr['delivery_date'] ?? ''))) ?> — <?= Security::escape(SubscriptionRefundService::publicRefundStatusLabel($cr)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($phase3Ready && ($isActive || $isPaused || $isCompleted || $status === 'cancelled')): ?>
        <section class="at-card" id="at-sub-phase3-account">
            <div class="at-card__body">
                <h2 class="at-h3">Subscription options</h2>
                <?php if ($subscriptionPaymentId > 0): ?>
                    <?php $invPreview = SubscriptionInvoiceService::purchaseInvoicePreview($subscriptionPaymentId); ?>
                    <?php if (!empty($invPreview['ok'])): ?>
                        <p class="text-sm mt-2">
                            Purchase record: <?= Security::escape(catalogue_format_price((float) ($invPreview['document']['total_paid_inr'] ?? 0))) ?>
                            paid · <?= Security::escape((string) ($invPreview['document']['captured_at'] ?? '')) ?>
                            <span class="at-muted">(formal tax invoice pending accounting approval)</span>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($cancelRequest !== null):
                    $crStatus = (string) ($cancelRequest['status'] ?? '');
                    ?>
                    <div class="at-alert at-alert--info text-sm mt-3">
                        <p class="font-semibold">Cancellation status: <?= Security::escape(ucfirst(str_replace('_', ' ', $crStatus))) ?></p>
                        <?php if ($crStatus === 'requested'): ?>
                            <p class="mt-1">We are reviewing your request<?php if ((float) ($cancelRequest['estimated_refund_inr'] ?? 0) > 0): ?> · estimated refund <?= Security::escape(catalogue_format_price((float) $cancelRequest['estimated_refund_inr'])) ?><?php endif; ?>.</p>
                        <?php elseif ($crStatus === 'approved'): ?>
                            <p class="mt-1">Approved refund <?= Security::escape(catalogue_format_price((float) ($cancelRequest['approved_refund_inr'] ?? 0))) ?> — follow refund status below.</p>
                        <?php elseif ($crStatus === 'rejected'): ?>
                            <p class="mt-1"><?= Security::escape((string) ($cancelRequest['admin_note'] ?? 'Your subscription remains active.')) ?></p>
                        <?php endif; ?>
                    </div>
                <?php elseif ($isActive && !SubscriptionCancellationService::hasOpenRequest((int) $sub['id'])): ?>
                    <p class="text-sm at-muted mt-2">Request cancellation. Refunds use your original payment and unused delivery credits.</p>
                    <button type="button" class="at-btn at-btn--secondary at-focusable mt-3" id="at-sub-cancel-request">Request cancellation</button>
                <?php endif; ?>
                <?php if ($isActive || $isCompleted): ?>
                    <p class="text-sm at-muted mt-3">Renewal starts a new subscription at current plan pricing (manual payment, not auto-renew).</p>
                    <button type="button" class="at-btn at-btn--primary at-focusable mt-2" id="at-sub-renew">Renew this plan</button>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($notifications !== []): ?>
        <div class="at-alert at-alert--warning text-sm">
            <div class="min-w-0">
                <?php foreach ($notifications as $n): ?>
                    <p class="mb-1"><strong><?= Security::escape((string) $n['title']) ?></strong> — <?= Security::escape((string) $n['body']) ?></p>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($isPaused): ?>
        <div class="at-card">
            <div class="at-card__body flex flex-wrap items-center justify-between gap-3">
                <div class="text-sm min-w-0">
                    <p>Your subscription is paused. Pausing does not use a delivery credit.</p>
                    <?php if ($pauseRow):
                        $ps = (string) ($pauseRow['pause_start_date'] ?? substr((string) ($pauseRow['paused_at'] ?? ''), 0, 10));
                        $ro = (string) ($pauseRow['resume_on_date'] ?? '');
                        ?>
                        <p class="at-muted mt-1">
                            <?php if ($ps !== ''): ?>From <strong><?= Security::escape(SubscriptionCustomerPresentation::formatDeliveryDate($ps)) ?></strong><?php endif; ?>
                            <?php if ($ro !== ''): ?> until <strong><?= Security::escape(SubscriptionCustomerPresentation::formatDeliveryDate($ro)) ?></strong><?php endif; ?>.
                        </p>
                    <?php endif; ?>
                </div>
                <button type="button" class="at-btn at-btn--primary at-focusable" id="at-sub-resume"><?= at_icon('play', 'w-4 h-4') ?> Resume now</button>
            </div>
        </div>
    <?php elseif ($pauseRow && (string) ($pauseRow['status'] ?? '') === 'pending'): ?>
        <div class="at-alert at-alert--info text-sm">
            Pause scheduled from <?= Security::escape(SubscriptionCustomerPresentation::formatDeliveryDate((string) ($pauseRow['pause_start_date'] ?? ''))) ?>
            until <?= Security::escape(SubscriptionCustomerPresentation::formatDeliveryDate((string) ($pauseRow['resume_on_date'] ?? ''))) ?>.
        </div>
    <?php elseif (!empty($skipPolicy['pause_allowed']) && $isActive): ?>
        <div class="at-card" id="at-pause-form">
            <div class="at-card__body">
                <h2 class="at-h3">Pause subscription</h2>
                <p class="text-sm at-muted mt-1">Choose when to pause and when deliveries should start again (up to <?= (int) SubscriptionCreditScheduleService::MAX_PAUSE_CALENDAR_DAYS ?> days). Credits stay on your plan.</p>
                <div class="flex flex-wrap gap-3 mt-3">
                    <div><label class="at-label" for="at-pause-start">Pause from</label>
                        <input type="date" class="at-input at-focusable" id="at-pause-start" name="pause_start_date"></div>
                    <div><label class="at-label" for="at-pause-resume">Resume on</label>
                        <input type="date" class="at-input at-focusable" id="at-pause-resume" name="resume_on_date"></div>
                </div>
                <button type="button" class="at-btn at-btn--secondary at-focusable mt-4" id="at-sub-pause"><?= at_icon('pause', 'w-4 h-4') ?> Schedule pause</button>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($dayPayloads !== []): ?>
        <section aria-label="Delivery calendar">
            <h2 class="at-h3">Delivery calendar</h2>
            <div class="at-subdash__dates">
                <?php foreach ($dayPayloads as $dp): ?>
                    <button type="button" class="at-subdash__date at-focusable<?= $dp['day_status'] === 'skipped' ? ' is-skipped' : '' ?><?= $dp['day_status'] === 'delivered' ? ' is-done' : '' ?>" data-action="jump" data-day="<?= (int) $dp['id'] ?>">
                        <strong><?= Security::escape($dp['date_label']) ?></strong>
                        <span><?= Security::escape($dp['state']['label']) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php
    $eligible = array_values(array_filter($dayPayloads, static fn (array $dp): bool => !empty($dp['eligible'])));
    if ($isActive && $eligible !== []):
    ?>
        <p class="text-sm at-muted mb-3">Your basket is prepared by our team. No daily selection is required.</p>
        <details class="at-card" id="at-sub-customize">
            <summary class="at-card__body cursor-pointer font-semibold">Customize basket</summary>
            <div class="at-card__body pt-0">
                <h2 class="at-h3">Optional customization</h2>
                <p class="text-sm at-muted mt-1">Change vegetables only when you want to. If you do nothing, we confirm the prepared basket at the deadline.</p>
                <p class="text-sm font-semibold mt-3" id="at-sub-count">0 deliveries selected</p>
                <div class="flex flex-wrap gap-2 mt-2">
                    <button type="button" class="at-btn at-btn--ghost at-btn--sm at-focusable" id="at-sub-all">Select all eligible dates</button>
                    <button type="button" class="at-btn at-btn--ghost at-btn--sm at-focusable" id="at-sub-clear">Clear selection</button>
                </div>
                <div class="at-subdash__picks" id="at-day-picks">
                    <?php foreach ($eligible as $dp): ?>
                        <label class="at-subdash__pick">
                            <input type="checkbox" class="at-multi-day" value="<?= (int) $dp['id'] ?>" data-label="<?= Security::escape($dp['date_label']) ?>">
                            <?= Security::escape($dp['date_label']) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="at-label mt-4" for="at-sub-search">Search vegetables</label>
                <input type="search" class="at-input at-focusable at-subdash__search" id="at-sub-search" placeholder="Search by name" autocomplete="off">
                <div id="at-sub-results" class="at-subdash__results"></div>
                <div id="at-sub-selected" class="at-subdash__selected"></div>
                <p class="text-sm mt-3" id="at-sub-value"></p>
                <div id="at-sub-additional-pay" class="at-subdash__actions" hidden>
                    <p class="text-sm w-full" id="at-sub-additional-note"></p>
                    <button type="button" class="at-btn at-btn--primary at-focusable" id="at-sub-pay-additional" hidden>Pay additional amount</button>
                    <p class="text-sm at-muted w-full" id="at-sub-additional-status" hidden></p>
                </div>
                <div class="at-subdash__actions">
                    <button type="button" class="at-btn at-btn--secondary at-focusable" id="at-sub-save">Save basket draft</button>
                    <button type="button" class="at-btn at-btn--primary at-focusable" id="at-sub-confirm">Confirm basket</button>
                </div>
            </div>
        </details>
    <?php endif; ?>

    <?php foreach ($dayPayloads as $dp):
        $summary = is_array($dp['allowance_summary'] ?? null) ? $dp['allowance_summary'] : null;
        $remain = $summary !== null
            ? (float) ($summary['remaining_allowance_inr'] ?? 0)
            : max(0, round($allowance - (float) $dp['total'], 2));
        $additionalPay = $summary !== null ? (float) ($summary['additional_payment_inr'] ?? 0) : 0.0;
        $payRow = is_array($dp['allowance_payment'] ?? null) ? $dp['allowance_payment'] : null;
        $payStatus = $payRow ? (string) ($payRow['status'] ?? '') : '';
        $selectedVal = $summary !== null
            ? (float) ($summary['selected_products_inr'] ?? (float) $dp['total'])
            : (float) $dp['total'];
        $allowPct = $allowance > 0 ? (int) min(100, round(($selectedVal / $allowance) * 100)) : 0;
        ?>
        <section class="at-card at-subdash__card" id="delivery-<?= (int) $dp['id'] ?>" data-day-card="<?= (int) $dp['id'] ?>">
            <div class="at-card__body">
                <div class="at-subdash__card-head">
                    <div class="min-w-0">
                        <h2 class="at-subdash__when"><?= Security::escape($dp['date_label']) ?></h2>
                        <p class="at-subdash__meta at-muted">
                            <?php if ($dp['cutoff_label'] !== ''): ?>Choose by <?= Security::escape($dp['cutoff_label']) ?><?php else: ?>Selection time not set<?php endif; ?>
                        </p>
                    </div>
                    <span class="at-status at-status--<?= Security::escape($dp['state']['tone']) ?>" data-state-label><?= Security::escape($dp['state']['label']) ?></span>
                </div>
                <dl class="at-subdash__facts">
                    <div><dt>Selected value</dt><dd><?= Security::escape(catalogue_format_price($selectedVal)) ?></dd></div>
                    <div><dt>Daily allowance</dt><dd><?= Security::escape(catalogue_format_price($allowance)) ?></dd></div>
                    <div><dt>Remaining allowance</dt><dd><?= Security::escape(catalogue_format_price($remain)) ?></dd></div>
                    <?php if ($phase3Ready && $additionalPay > 0.01): ?>
                        <div><dt>Additional payable</dt><dd><?= Security::escape(catalogue_format_price($additionalPay)) ?></dd></div>
                        <div><dt>Additional payment</dt><dd><?= Security::escape($payStatus === 'captured' ? 'Paid' : ($payStatus !== '' ? ucfirst($payStatus) : 'Required before confirm')) ?></dd></div>
                    <?php endif; ?>
                    <div>
                        <dt>Allowance used</dt>
                        <dd><?= (int) $allowPct ?>%</dd>
                        <div class="at-subdash__meter" aria-hidden="true"><span style="width: <?= (int) $allowPct ?>%"></span></div>
                    </div>
                </dl>
                <?php if ($dp['order_number'] !== ''): ?>
                    <p class="text-sm mt-3"><a href="<?= Security::escape($base . '/order?id=' . rawurlencode($dp['order_number'])) ?>">View order <?= Security::escape($dp['order_number']) ?></a></p>
                <?php endif; ?>

                <?php if ($dp['substitutions'] !== []): ?>
                    <div class="at-alert at-alert--warning text-sm mt-3 flex-col">
                        <p><strong>Please approve a replacement</strong></p>
                        <p class="at-muted">We will not swap a vegetable unless you agree.</p>
                        <ul class="mt-2 space-y-2">
                            <?php foreach ($dp['substitutions'] as $subRow): ?>
                                <?php if ((string) $subRow['status'] !== 'pending_customer') {
                                    continue;
                                } ?>
                                <li class="grid gap-2">
                                    <span>Replace <?= Security::escape($variantLabel((int) $subRow['original_variant_id'])) ?> with <?= Security::escape($variantLabel((int) $subRow['proposed_variant_id'])) ?>
                                        <?php if ((float) $subRow['price_difference_inr'] > 0.01): ?>
                                            (<?= catalogue_format_price((float) $subRow['price_difference_inr']) ?> extra)
                                        <?php else: ?>
                                            (no extra charge)
                                        <?php endif; ?>
                                    </span>
                                    <span class="at-subdash__actions">
                                        <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable at-sub-partial" data-decision="reject" data-id="<?= (int) $subRow['id'] ?>">Deliver without this item</button>
                                        <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable at-sub-cancel-day" data-id="<?= (int) $subRow['id'] ?>">Cancel this delivery</button>
                                        <button type="button" class="at-btn at-btn--primary at-btn--sm at-focusable at-sub-approve" data-decision="approve" data-id="<?= (int) $subRow['id'] ?>">Approve<?= (float) $subRow['price_difference_inr'] > 0.01 ? ' and pay ' . catalogue_format_price((float) $subRow['price_difference_inr']) : '' ?></button>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if ($dp['items'] !== []): ?>
                    <ul class="at-subdash__items">
                        <?php foreach ($dp['items'] as $it):
                            $vid = (int) ($it['variant_id'] ?? 0);
                            $img = $imageMap[$vid] ?? '';
                            ?>
                            <li class="at-subdash__item">
                                <?php if ($img !== ''): ?>
                                    <img class="at-subdash__thumb" src="<?= Security::escape($img) ?>" alt="">
                                <?php else: ?>
                                    <span class="at-subdash__thumb at-subdash__thumb--empty" aria-hidden="true">VT</span>
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <p class="at-subdash__item-name"><?= Security::escape((string) $it['product_name']) ?></p>
                                    <p class="at-subdash__item-meta"><?= Security::escape((string) $it['variant_name']) ?> · Qty <?= Security::escape(rtrim(rtrim((string) $it['qty'], '0'), '.')) ?> · <?= Security::escape(catalogue_format_price((float) $it['unit_price_inr'])) ?></p>
                                </div>
                                <strong class="at-subdash__item-price"><?= Security::escape(catalogue_format_price((float) $it['line_total_inr'])) ?></strong>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php elseif ($dp['day_status'] === 'skipped'): ?>
                    <p class="text-sm mt-3">This delivery was skipped. Your delivery credit was not used.</p>
                <?php elseif ($dp['state']['key'] === 'closed'): ?>
                    <p class="text-sm at-muted mt-3">The selection deadline for this delivery has passed.</p>
                <?php else: ?>
                    <p class="text-sm mt-3">Your basket is empty. Choose fresh vegetables for this delivery.</p>
                <?php endif; ?>

                <?php if (!empty($dp['skipped_menu']) && $dp['items'] === []): ?>
                    <div class="at-alert at-alert--info text-sm mt-3">
                        <p>Some usual items are unavailable today, so there is no suggested basket yet.</p>
                        <ul class="mt-2 space-y-1">
                            <?php foreach ($dp['skipped_menu'] as $skip): ?>
                                <li><?= Security::escape((string) ($skip['product_name'] ?? '') . ' — ' . ($skip['variant_name'] ?? '')) ?>
                                    <span class="at-muted">(<?= Security::escape(SubscriptionCustomerPresentation::menuSkipReason((string) ($skip['reason'] ?? ''))) ?>)</span></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if ($phase3Ready && $dp['eligible'] && $additionalPay > 0.01 && $payStatus !== 'captured'): ?>
                    <div class="at-subdash__actions mt-3">
                        <button type="button" class="at-btn at-btn--primary at-focusable at-sub-pay-day"
                                data-day="<?= (int) $dp['id'] ?>"
                                data-amount="<?= Security::escape((string) $additionalPay) ?>">
                            Pay <?= Security::escape(catalogue_format_price($additionalPay)) ?> additional
                        </button>
                        <?php if ($payStatus === 'pending' || $payStatus === 'created'): ?>
                            <p class="text-sm at-muted">Payment in progress — complete checkout or save your basket and pay again.</p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="at-subdash__actions">
                    <?php if ($dp['can_accept']): ?>
                        <button type="button" class="at-btn at-btn--primary at-focusable" data-action="accept" data-day="<?= (int) $dp['id'] ?>">Accept suggested basket</button>
                    <?php endif; ?>
                    <?php if ($dp['can_confirm_saved']): ?>
                        <button type="button" class="at-btn at-btn--primary at-focusable" data-action="confirm-saved" data-day="<?= (int) $dp['id'] ?>">Confirm basket</button>
                    <?php endif; ?>
                    <?php if ($dp['eligible']): ?>
                        <button type="button" class="at-btn at-btn--secondary at-focusable" data-action="customize" data-day="<?= (int) $dp['id'] ?>">Customize basket</button>
                    <?php endif; ?>
                    <?php if ($dp['can_skip']): ?>
                        <button type="button" class="at-btn at-btn--secondary at-focusable" data-action="skip" data-day="<?= (int) $dp['id'] ?>" data-label="<?= Security::escape($dp['date_label']) ?>"><?= at_icon('skip', 'w-4 h-4') ?> Skip delivery</button>
                    <?php endif; ?>
                    <?php if ($dp['can_restore']): ?>
                        <button type="button" class="at-btn at-btn--primary at-focusable" data-action="restore" data-day="<?= (int) $dp['id'] ?>" data-label="<?= Security::escape($dp['date_label']) ?>">Restore delivery</button>
                    <?php endif; ?>
                </div>
                <?php if ($dp['skip_hint'] !== '' && !$dp['can_skip'] && $dp['day_status'] === 'scheduled' && !$dp['locked']): ?>
                    <p class="text-sm at-muted mt-2"><?= Security::escape($dp['skip_hint']) ?></p>
                <?php endif; ?>
                <?php if ($dp['restore_hint'] !== ''): ?>
                    <p class="text-sm at-muted mt-2"><?= Security::escape($dp['restore_hint']) ?></p>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>

<div id="at-skip-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-skip-title">
        <div class="at-modal__header"><h2 id="at-skip-title" class="at-modal__title">Skip this delivery?</h2></div>
        <div class="at-modal__body">
            <p id="at-skip-date" class="font-semibold"></p>
            <p class="text-sm mt-2">Your delivery credit will not be deducted. Your remaining delivery will be rescheduled according to your subscription rules.</p>
        </div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Keep delivery</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="skip">Yes, skip delivery</button>
        </div>
    </div>
</div>
<div id="at-restore-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-restore-title">
        <div class="at-modal__header"><h2 id="at-restore-title" class="at-modal__title">Restore this delivery?</h2></div>
        <div class="at-modal__body">
            <p id="at-restore-date" class="font-semibold"></p>
            <p class="text-sm mt-2">The selected delivery will be restored to the schedule if it is still available.</p>
        </div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Cancel</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="restore">Restore delivery</button>
        </div>
    </div>
</div>
<div id="at-sub-confirm-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-confirm-title">
        <div class="at-modal__header"><h2 id="at-confirm-title" class="at-modal__title">Confirm these baskets?</h2></div>
        <div class="at-modal__body">
            <p id="at-sub-confirm-note" class="text-sm"></p>
            <ul id="at-sub-confirm-dates" class="at-subdash-modal__dates text-sm"></ul>
        </div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Go back</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="basket">Confirm basket</button>
        </div>
    </div>
</div>
<div id="at-pause-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-pause-title">
        <div class="at-modal__header"><h2 id="at-pause-title" class="at-modal__title">Schedule this pause?</h2></div>
        <div class="at-modal__body"><p id="at-pause-summary" class="text-sm"></p></div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Cancel</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="pause">Schedule pause</button>
        </div>
    </div>
</div>
<div id="at-resume-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-resume-title">
        <div class="at-modal__header"><h2 id="at-resume-title" class="at-modal__title">Resume deliveries now?</h2></div>
        <div class="at-modal__body"><p class="text-sm">Upcoming deliveries return to your schedule. Credits already used stay used.</p></div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Keep paused</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="resume">Resume now</button>
        </div>
    </div>
</div>
<div id="at-cancel-sub-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-cancel-sub-title">
        <div class="at-modal__header"><h2 id="at-cancel-sub-title" class="at-modal__title">Cancel subscription?</h2></div>
        <div class="at-modal__body">
            <p class="text-sm">This requests cancellation. An admin approves before your subscription ends and any refund is issued.</p>
            <p class="text-sm mt-2" id="at-cancel-sub-estimate"></p>
            <label class="at-label mt-3" for="at-cancel-sub-reason">Reason (optional)</label>
            <textarea class="at-input at-focusable" id="at-cancel-sub-reason" rows="3" maxlength="2000"></textarea>
        </div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Keep subscription</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="cancel-sub">Submit request</button>
        </div>
    </div>
</div>
<div id="at-cancel-day-modal" class="at-modal-backdrop" aria-hidden="true">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-cancel-day-title">
        <div class="at-modal__header"><h2 id="at-cancel-day-title" class="at-modal__title">Cancel this delivery?</h2></div>
        <div class="at-modal__body"><p class="text-sm">This delivery will be cancelled under your plan rules.</p></div>
        <div class="at-modal__footer at-subdash-modal__footer">
            <button type="button" class="at-btn at-btn--secondary" data-dismiss>Keep delivery</button>
            <button type="button" class="at-btn at-btn--primary" data-confirm="cancel-day">Cancel this delivery</button>
        </div>
    </div>
</div>

<?php
$payGateway = PaymentGatewayConfig::useSimulatedCheckout() ? 'simulate' : PaymentGatewayConfig::activeGateway();
$cashfreeSandbox = PaymentGatewayConfig::usesSandboxPayments();
$profile = CustomerService::profile();
?>
<?php if ($phase3Ready && $payGateway === 'razorpay'): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<?php elseif ($phase3Ready && $payGateway === 'cashfree'): ?>
<script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>
<?php endif; ?>
<script <?= Security::cspNonceAttr() ?>>
window.AT_SUB_DASH = <?= json_encode([
    'csrf' => Csrf::token(),
    'basketUrl' => $base . '/ajax/subscription/basket.php',
    'lifecycleUrl' => $base . '/ajax/subscription/lifecycle.php',
    'substitutionUrl' => $base . '/ajax/subscription/substitution.php',
    'allowancePaymentUrl' => $base . '/ajax/subscription/allowance-payment.php',
    'cancellationUrl' => $base . '/ajax/subscription/cancellation.php',
    'renewalUrl' => $base . '/ajax/subscription/renewal.php',
    'verifyUrl' => $base . '/ajax/payment/verify.php',
    'simulateUrl' => $base . '/ajax/payment/simulate.php',
    'base' => $base,
    'subscriptionNumber' => $subNumber,
    'allowance' => $allowance,
    'phase3' => $phase3Ready,
    'gateway' => $payGateway,
    'cashfreeMode' => $cashfreeSandbox ? 'sandbox' : 'production',
    'customerName' => (string) ($profile['name'] ?? $profile['full_name'] ?? ''),
    'customerMobile' => (string) ($profile['mobile'] ?? ''),
    'catalogue' => $catalogue,
    'days' => $clientDays,
], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script <?= Security::cspNonceAttr() ?> src="<?= Security::escape(asset_url('assets/js/subscription-detail.js')) ?>"></script>
<?php endif; ?>
<?php
require APNI_TOKRI_ROOT . '/includes/partials/account-shell-end.php';
layout_public_end();

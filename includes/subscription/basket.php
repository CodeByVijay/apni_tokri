<?php

declare(strict_types=1);

final class SubscriptionBasketRepository
{
    /** @return array<string, mixed>|null */
    public static function dayByIdForSubscription(int $dayId, int $subscriptionId): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM subscription_delivery_days WHERE id = ? AND customer_subscription_id = ? LIMIT 1'
        );
        $stmt->execute([$dayId, $subscriptionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    public static function basketByDayId(int $dayId): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM subscription_delivery_baskets WHERE subscription_delivery_day_id = ? LIMIT 1'
        );
        $stmt->execute([$dayId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public static function basketItems(int $basketId): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM subscription_delivery_basket_items WHERE basket_id = ? ORDER BY sort_order, id'
        );
        $stmt->execute([$basketId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

final class SubscriptionBasketService
{
    /**
     * @return array{ok: bool, basket?: array<string, mixed>, items?: list<array<string, mixed>>, skipped?: list<array<string, mixed>>, message?: string}
     */
    public static function ensureSuggestedBasket(
        array $subscriptionRow,
        array $dayRow,
        array $snapshot
    ): array {
        $dayId = (int) $dayRow['id'];
        $existing = SubscriptionBasketRepository::basketByDayId($dayId);
        if ($existing !== null) {
            return [
                'ok' => true,
                'basket' => $existing,
                'items' => SubscriptionBasketRepository::basketItems((int) $existing['id']),
                'skipped' => self::decodeGenerationSkipped($existing),
            ];
        }

        $built = self::buildSuggestedLines(
            $subscriptionRow,
            $dayRow,
            $snapshot
        );
        $lines = $built['lines'];
        $skipped = $built['skipped'];
        if ($lines === []) {
            return [
                'ok' => false,
                'message' => $skipped !== []
                    ? 'No items could be added to your suggested basket. See the skipped menu items below.'
                    : 'No menu items available for this delivery day.',
                'skipped' => $skipped,
            ];
        }

        $allowance = self::dailyAllowance($snapshot);
        $total = self::sumLines($lines);
        $skippedJson = $skipped !== [] ? json_encode($skipped, JSON_UNESCAPED_UNICODE) : null;

        return Database::transaction(static function () use ($dayId, $lines, $allowance, $total, $subscriptionRow, $dayRow, $skipped, $skippedJson): array {
            $pdo = Database::pdo();
            if (self::generationSkippedColumnReady()) {
                $pdo->prepare(
                    'INSERT INTO subscription_delivery_baskets
                     (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr, generation_skipped_json)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$dayId, 'suggested', 'suggested', $allowance, $total, $skippedJson]);
            } else {
                $pdo->prepare(
                    'INSERT INTO subscription_delivery_baskets
                     (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([$dayId, 'suggested', 'suggested', $allowance, $total]);
            }
            $basketId = (int) $pdo->lastInsertId();
            self::insertItems($pdo, $basketId, $lines);
            $pdo->prepare(
                'UPDATE subscription_delivery_days SET basket_status = ?, updated_at = NOW() WHERE id = ?'
            )->execute(['suggested', $dayId]);

            SubscriptionAudit::log(
                (int) $subscriptionRow['id'],
                (string) $dayRow['delivery_date'],
                'system',
                null,
                'suggested_basket_generated',
                ['total_inr' => $total, 'line_count' => count($lines), 'skipped' => $skipped]
            );

            $basket = SubscriptionBasketRepository::basketByDayId($dayId);

            return [
                'ok' => true,
                'basket' => $basket,
                'items' => SubscriptionBasketRepository::basketItems($basketId),
                'skipped' => $skipped,
            ];
        });
    }

    /**
     * Save each requested day in its own transaction so a failed date does not roll back dates that passed validation.
     *
     * @param array<int|string, array{lines?: list<array{variant_id: int, qty: float}>}> $requestedDays
     * @return array{ok: bool, message?: string, succeeded?: list<array<string, mixed>>, failed?: list<array<string, mixed>>}
     */
    public static function saveCustomerDays(
        int $customerId,
        string $subscriptionNumber,
        array $requestedDays,
        bool $confirm
    ): array {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null || (string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'This subscription is not active.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $subId = (int) $sub['id'];
        $succeeded = [];
        $failed = [];

        foreach ($requestedDays as $dayId => $payload) {
            $dayId = (int) $dayId;
            $linesIn = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
            try {
                $succeeded[] = self::saveOneCustomerDay($customerId, $subId, $snapshot, $dayId, $linesIn, $confirm);
            } catch (Throwable $e) {
                $date = '';
                $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, $subId);
                if ($day !== null) {
                    $date = (string) $day['delivery_date'];
                }
                $failed[] = [
                    'day_id' => $dayId,
                    'date' => $date,
                    'date_label' => $date !== '' ? SubscriptionCustomerPresentation::formatDeliveryDate($date) : '',
                    'message' => self::customerBasketMessage($e),
                ];
            }
        }

        $message = self::summarizeCustomerSave($succeeded, $failed, $confirm);
        if ($succeeded === []) {
            return ['ok' => false, 'message' => $message, 'succeeded' => [], 'failed' => $failed];
        }

        return ['ok' => true, 'message' => $message, 'succeeded' => $succeeded, 'failed' => $failed];
    }

    /**
     * @param list<array{variant_id: int, qty: float}> $linesIn
     * @param array<string, mixed> $snapshot
     * @return array{day_id: int, date: string, date_label: string, total: float}
     */
    private static function saveOneCustomerDay(
        int $customerId,
        int $subId,
        array $snapshot,
        int $dayId,
        array $linesIn,
        bool $confirm
    ): array {
        return Database::transaction(static function () use ($customerId, $subId, $snapshot, $dayId, $linesIn, $confirm): array {
            $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, $subId);
            if ($day === null || (string) ($day['status'] ?? '') !== 'scheduled') {
                throw new RuntimeException('We could not find that delivery on your schedule.');
            }
            if (SubscriptionCutoff::isLocked($day)) {
                throw new RuntimeException('The selection deadline for this delivery has passed.');
            }
            $basket = SubscriptionBasketRepository::basketByDayId($dayId);
            $allowance = self::dailyAllowance($snapshot);
            $phase3 = SubscriptionPhase3Schema::basketFundingReady();
            if ($phase3 && $basket !== null) {
                $priorItems = SubscriptionBasketRepository::basketItems((int) $basket['id']);
                $priorTotal = (float) ($basket['total_inr'] ?? 0);
                $priorStatus = (string) ($basket['status'] ?? '');
                if ($priorItems !== [] && $priorTotal <= $allowance + 0.01
                    && in_array($priorStatus, ['suggested', 'draft', 'confirmed'], true)) {
                    SubscriptionPrepaidBasketFallback::captureIfEligible(
                        $subId,
                        (string) $day['delivery_date'],
                        $dayId,
                        $priorItems,
                        $priorTotal,
                        $allowance
                    );
                }
            }

            $normalized = self::normalizeCustomerLines($linesIn, $snapshot, $customerId);
            if (!$normalized['ok']) {
                throw new RuntimeException((string) ($normalized['message'] ?? 'Please update your basket.'));
            }
            $lines = $normalized['lines'];
            $total = self::sumLines($lines);
            $split = $phase3
                ? SubscriptionAllowancePolicy::splitLinesByAllowance($allowance, $lines)
                : ['covered' => $lines, 'additional' => [], 'additional_inr' => 0.0];
            $additionalInr = (float) $split['additional_inr'];
            if ($phase3 && $additionalInr > 0.01) {
                $openPay = SubscriptionAllowancePaymentService::latestForDay($dayId);
                if ($openPay !== null && in_array((string) ($openPay['status'] ?? ''), ['created', 'pending'], true)) {
                    $lockedAdditional = round((float) ($openPay['amount_inr'] ?? 0), 2);
                    if (abs($lockedAdditional - $additionalInr) > 0.05) {
                        throw new RuntimeException(
                            'Additional payment is in progress. Update your basket and start payment again, or complete the open payment first.'
                        );
                    }
                }
            }
            if (!$phase3 && $total > $allowance + 0.01) {
                $excess = round($total - $allowance, 2);
                throw new RuntimeException(
                    'Your basket exceeds your available allowance by ' . catalogue_format_price($excess) . '. Please update your selection.'
                );
            }
            if ($confirm && $additionalInr > 0.01) {
                $paid = self::additionalPaymentCapturedForDay($dayId);
                if (!$paid) {
                    $fallback = SubscriptionPrepaidBasketFallback::loadForDay($subId, $dayId);
                    if ($fallback === null) {
                        throw new RuntimeException(
                            'Pay the additional ' . catalogue_format_price($additionalInr)
                            . ' to confirm your full basket. Your prepaid selection can still confirm at the deadline.'
                        );
                    }
                    $fallbackNorm = self::normalizeCustomerLines(
                        SubscriptionPrepaidBasketFallback::auditItemsToCustomerLines($fallback['items']),
                        $snapshot,
                        $customerId
                    );
                    if (!$fallbackNorm['ok']) {
                        throw new RuntimeException('Your prepaid basket could not be confirmed. Please contact support.');
                    }
                    $lines = $fallbackNorm['lines'];
                    $total = self::sumLines($lines);
                    $split = SubscriptionAllowancePolicy::splitLinesByAllowance($allowance, $lines);
                    $additionalInr = (float) $split['additional_inr'];
                    if ($additionalInr > 0.01) {
                        throw new RuntimeException('Your prepaid basket could not be confirmed. Please contact support.');
                    }
                }
            }
            $linesToStore = $phase3 ? array_merge($split['covered'], $split['additional']) : $lines;
            $coveredTotal = $phase3
                ? round(array_sum(array_map(static fn (array $l): float => (float) ($l['line_total_inr'] ?? 0), $split['covered'])), 2)
                : round(min($total, $allowance), 2);

            $basket = SubscriptionBasketRepository::basketByDayId($dayId);
            $pdo = Database::pdo();
            if ($basket === null || (string) ($basket['status'] ?? '') === 'cancelled') {
                if ($basket !== null) {
                    $pdo->prepare('DELETE FROM subscription_delivery_baskets WHERE id = ? AND status = \'cancelled\'')
                        ->execute([(int) $basket['id']]);
                }
                if ($phase3 && self::basketPhase3ColumnsReady()) {
                    $pdo->prepare(
                        'INSERT INTO subscription_delivery_baskets
                         (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr,
                          covered_total_inr, additional_pending_inr, confirmed_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $dayId,
                        'custom',
                        $confirm ? 'confirmed' : 'draft',
                        $allowance,
                        $total,
                        $coveredTotal,
                        $additionalInr,
                        $confirm ? date('Y-m-d H:i:s') : null,
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO subscription_delivery_baskets
                         (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr, confirmed_at)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $dayId,
                        'custom',
                        $confirm ? 'confirmed' : 'draft',
                        $allowance,
                        $total,
                        $confirm ? date('Y-m-d H:i:s') : null,
                    ]);
                }
                $basketId = (int) $pdo->lastInsertId();
            } else {
                if ((string) $basket['status'] === 'confirmed' && !$confirm) {
                    throw new RuntimeException('This basket is already confirmed, so it cannot be saved as a draft.');
                }
                $basketId = (int) $basket['id'];
                $pdo->prepare('DELETE FROM subscription_delivery_basket_items WHERE basket_id = ?')->execute([$basketId]);
                if ($phase3 && self::basketPhase3ColumnsReady()) {
                    $pdo->prepare(
                        'UPDATE subscription_delivery_baskets SET source_type = ?, status = ?, allowance_inr = ?, total_inr = ?,
                         covered_total_inr = ?, additional_pending_inr = ?, confirmed_at = ?, updated_at = NOW() WHERE id = ?'
                    )->execute([
                        'custom',
                        $confirm ? 'confirmed' : 'draft',
                        $allowance,
                        $total,
                        $coveredTotal,
                        $additionalInr,
                        $confirm ? date('Y-m-d H:i:s') : null,
                        $basketId,
                    ]);
                } else {
                    $pdo->prepare(
                        'UPDATE subscription_delivery_baskets SET source_type = ?, status = ?, allowance_inr = ?, total_inr = ?,
                         confirmed_at = ?, updated_at = NOW() WHERE id = ?'
                    )->execute([
                        'custom',
                        $confirm ? 'confirmed' : 'draft',
                        $allowance,
                        $total,
                        $confirm ? date('Y-m-d H:i:s') : null,
                        $basketId,
                    ]);
                }
            }
            self::insertItems($pdo, $basketId, $linesToStore);
            $pdo->prepare(
                'UPDATE subscription_delivery_days SET basket_status = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$confirm ? 'confirmed' : 'custom', $dayId]);

            SubscriptionAudit::log(
                $subId,
                (string) $day['delivery_date'],
                'customer',
                $customerId,
                $confirm ? 'basket_confirmed' : 'basket_customized',
                ['total_inr' => $total, 'allowance_inr' => $allowance, 'lines' => count($lines)]
            );

            $date = (string) $day['delivery_date'];

            return [
                'day_id' => $dayId,
                'date' => $date,
                'date_label' => SubscriptionCustomerPresentation::formatDeliveryDate($date),
                'total' => $total,
            ];
        });
    }

    /**
     * @param list<array<string, mixed>> $succeeded
     * @param list<array<string, mixed>> $failed
     */
    private static function summarizeCustomerSave(array $succeeded, array $failed, bool $confirm): string
    {
        $parts = [];
        $count = count($succeeded);
        if ($count === 1) {
            $label = (string) ($succeeded[0]['date_label'] ?? 'this delivery');
            $parts[] = $confirm
                ? 'Your basket for ' . $label . ' has been confirmed.'
                : 'Your basket draft has been saved.';
        } elseif ($count > 1) {
            $parts[] = $confirm
                ? 'Your baskets for ' . $count . ' deliveries have been confirmed.'
                : 'Your basket drafts for ' . $count . ' deliveries have been saved.';
        }
        foreach ($failed as $fail) {
            $label = (string) ($fail['date_label'] ?? '');
            $why = (string) ($fail['message'] ?? 'Please update your selection.');
            $parts[] = ($label !== '' ? $label . ': ' : '') . $why;
        }
        if ($parts === []) {
            return 'Please choose a delivery and try again.';
        }

        return implode(' ', $parts);
    }

    private static function customerBasketMessage(Throwable $e): string
    {
        $message = $e->getMessage();
        $sqlState = $e instanceof PDOException ? (string) $e->getCode() : '';
        if ($sqlState === '40001' || str_contains($message, 'Deadlock') || str_contains($message, 'Lock wait timeout')
            || str_contains($message, 'SQLSTATE') || str_contains($message, 'PDO')) {
            return 'We couldn\'t complete your request. Please try again.';
        }
        if (str_contains($message, 'not available')
            || str_contains($message, 'Insufficient stock')
            || str_contains($message, 'exceeds available stock')
            || str_contains($message, 'Out of stock')) {
            return 'Some selected products are no longer available. Please update your basket.';
        }
        if (str_contains($message, 'Too many line items')) {
            return 'This selection has more products than your plan allows. Please remove an item.';
        }
        if (str_contains($message, 'Duplicate items')) {
            return 'Each product can only appear once in your basket.';
        }
        if ($message === '') {
            return 'We couldn\'t complete your request. Please try again.';
        }

        return $message;
    }

    /** @return array{ok: bool, message?: string} */
    public static function acceptSuggested(int $customerId, string $subscriptionNumber, int $dayId): array
    {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null || (string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'This subscription is not active.'];
        }
        $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, (int) $sub['id']);
        if ($day === null) {
            return ['ok' => false, 'message' => 'We could not find that delivery on your schedule.'];
        }
        if ((string) ($day['status'] ?? '') !== 'scheduled') {
            return ['ok' => false, 'message' => 'This delivery can no longer be changed.'];
        }
        if (SubscriptionCutoff::isLocked($day)) {
            return ['ok' => false, 'message' => 'The selection deadline for this delivery has passed.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $gen = self::ensureSuggestedBasket($sub, $day, $snapshot);
        if (!$gen['ok']) {
            return ['ok' => false, 'message' => 'There isn\'t a suggested basket to accept for this delivery. Choose vegetables yourself.'];
        }
        $basketStatus = (string) (($gen['basket']['status'] ?? '') ?: '');
        if ($basketStatus === 'cancelled') {
            return ['ok' => false, 'message' => 'There isn\'t a suggested basket to accept for this delivery. Choose vegetables yourself.'];
        }
        $items = $gen['items'] ?? [];
        if ($items === [] || $basketStatus !== 'suggested') {
            return ['ok' => false, 'message' => 'There isn\'t a suggested basket to accept for this delivery. Choose vegetables yourself.'];
        }
        $lines = [];
        foreach ($items as $it) {
            $lines[] = [
                'variant_id' => (int) $it['variant_id'],
                'qty' => (float) $it['qty'],
            ];
        }

        return self::saveCustomerDays($customerId, $subscriptionNumber, [
            $dayId => ['lines' => $lines],
        ], true);
    }

    /** @return array{ok: bool, message?: string, carry_forward_date?: string} */
    public static function adminOverrideDay(
        int $adminId,
        int $subscriptionId,
        int $dayId,
        array $lines,
        bool $confirm,
        string $reason = '',
        ?array $beforeItems = null
    ): array {
        return self::adminOverrideDayWithAudit($adminId, $subscriptionId, $dayId, $lines, $confirm, $reason, $beforeItems);
    }

    /**
     * @param list<array<string, mixed>>|null $beforeItems
     * @param list<array{variant_id: int, qty: float}> $lines
     * @return array{ok: bool, message?: string}
     */
    public static function adminOverrideDayWithAudit(
        int $adminId,
        int $subscriptionId,
        int $dayId,
        array $lines,
        bool $confirm,
        string $reason = '',
        ?array $beforeItems = null
    ): array {
        $sub = CustomerSubscriptionRepository::findById($subscriptionId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'Subscription not found.'];
        }
        $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, $subscriptionId);
        if ($day === null) {
            return ['ok' => false, 'message' => 'Day not found.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $normalized = self::normalizeCustomerLines($lines, $snapshot, (int) $sub['customer_id']);
        if (!$normalized['ok']) {
            return ['ok' => false, 'message' => $normalized['message'] ?? 'Invalid lines.'];
        }
        $total = self::sumLines($normalized['lines']);
        $allowance = self::dailyAllowance($snapshot);
        if ($total > $allowance + 0.01 && empty($snapshot['basket_rules_json']['over_allowance_requires_approval'])) {
            return ['ok' => false, 'message' => 'Over allowance.'];
        }

        try {
            Database::transaction(static function () use (
                $dayId,
                $subscriptionId,
                $day,
                $normalized,
                $total,
                $allowance,
                $confirm,
                $adminId,
                $reason,
                $beforeItems,
                $sub
            ): void {
                $pdo = Database::pdo();
                $basket = SubscriptionBasketRepository::basketByDayId($dayId);
                $beforeSnapshot = [
                    'items' => $beforeItems ?? ($basket ? SubscriptionBasketRepository::basketItems((int) $basket['id']) : []),
                    'status' => $basket ? (string) $basket['status'] : 'none',
                    'total_inr' => $basket ? (float) $basket['total_inr'] : 0,
                ];
                if ($basket === null) {
                    $pdo->prepare(
                        'INSERT INTO subscription_delivery_baskets
                         (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr, confirmed_at)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $dayId,
                        'custom',
                        $confirm ? 'confirmed' : 'draft',
                        $allowance,
                        $total,
                        $confirm ? date('Y-m-d H:i:s') : null,
                    ]);
                    $basketId = (int) $pdo->lastInsertId();
                } else {
                    $basketId = (int) $basket['id'];
                    $pdo->prepare('DELETE FROM subscription_delivery_basket_items WHERE basket_id = ?')->execute([$basketId]);
                    $pdo->prepare(
                        'UPDATE subscription_delivery_baskets SET total_inr = ?, status = ?, confirmed_at = ?, updated_at = NOW() WHERE id = ?'
                    )->execute([$total, $confirm ? 'confirmed' : 'draft', $confirm ? date('Y-m-d H:i:s') : null, $basketId]);
                }
                self::insertItems($pdo, $basketId, $normalized['lines']);
                $pdo->prepare(
                    'UPDATE subscription_delivery_days SET basket_status = ?, updated_at = NOW() WHERE id = ?'
                )->execute([$confirm ? 'confirmed' : 'custom', $dayId]);
                SubscriptionAudit::log(
                    $subscriptionId,
                    (string) $day['delivery_date'],
                    'admin',
                    $adminId,
                    'admin_basket_override',
                    [
                        'reason' => $reason,
                        'before' => $beforeSnapshot,
                        'after' => [
                            'total_inr' => $total,
                            'lines' => count($normalized['lines']),
                            'status' => $confirm ? 'confirmed' : 'draft',
                        ],
                        'confirmed' => $confirm,
                    ]
                );
            });

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{lines: list<array<string, mixed>>, skipped: list<array{product_name: string, variant_name: string, reason: string}>}
     */
    public static function buildSuggestedLines(array $subscriptionRow, array $dayRow, array $snapshot): array
    {
        $deliveryDate = (string) $dayRow['delivery_date'];
        $dayIndex = (int) $dayRow['day_index'];
        $subContext = CustomerSubscriptionRepository::rowForMenuResolution($subscriptionRow);
        $planId = isset($subContext['subscription_plan_id']) ? (int) $subContext['subscription_plan_id'] : 0;
        $createdAt = isset($subContext['created_at']) ? (string) $subContext['created_at'] : '';
        $menuLines = SubscriptionMenuRepository::resolveMenuLines(
            $deliveryDate,
            $dayIndex,
            $planId > 0 ? $planId : null,
            $createdAt !== '' ? $createdAt : null
        );
        if ($menuLines === []) {
            return ['lines' => [], 'skipped' => []];
        }

        $avoid = SubscriptionPreferenceRepository::avoidedVariantIds((int) $subscriptionRow['customer_id']);
        $allowance = self::dailyAllowance($snapshot);
        $maxItems = max(1, (int) ($snapshot['basket_rules_json']['max_line_items'] ?? 10));
        $rotationSeed = (int) $subscriptionRow['id'] + $dayIndex;
        $skipped = [];

        $pool = [];
        foreach ($menuLines as $ml) {
            $skipReason = self::suggestionSkipReason($ml, $avoid);
            if ($skipReason !== null) {
                $skipped[] = self::skippedEntry($ml, $skipReason);
                continue;
            }
            $pool[] = $ml;
        }
        if ($pool === []) {
            return ['lines' => [], 'skipped' => $skipped];
        }

        usort($pool, static function ($a, $b): int {
            return ((int) $a['sort_order']) <=> ((int) $b['sort_order']);
        });
        $start = $rotationSeed % count($pool);
        $ordered = array_merge(array_slice($pool, $start), array_slice($pool, 0, $start));

        $out = [];
        $spent = 0.0;
        foreach ($ordered as $ml) {
            if (count($out) >= $maxItems) {
                break;
            }
            $unitPrice = round((float) $ml['unit_price_inr'], 2);
            if ($unitPrice <= 0) {
                $skipped[] = self::skippedEntry($ml, 'Invalid menu price');
                continue;
            }
            $defaultQty = (float) $ml['default_qty'];
            $maxQty = isset($ml['max_qty']) && $ml['max_qty'] !== null ? (float) $ml['max_qty'] : $defaultQty;
            $stockCap = (int) ($ml['stock_qty'] ?? 0);
            $qty = min($defaultQty, $maxQty, (float) $stockCap);
            if ($qty <= 0) {
                $skipped[] = self::skippedEntry($ml, 'Insufficient stock for the suggested quantity');
                continue;
            }
            $lineTotal = round($qty * $unitPrice, 2);
            if ($spent + $lineTotal > $allowance + 0.01) {
                $affordable = floor(($allowance - $spent) / $unitPrice * 1000) / 1000;
                if ($affordable <= 0) {
                    $skipped[] = self::skippedEntry($ml, 'Would exceed your daily allowance');
                    break;
                }
                $qty = min($qty, $affordable);
                $lineTotal = round($qty * $unitPrice, 2);
            }
            if ($lineTotal <= 0) {
                $skipped[] = self::skippedEntry($ml, 'Would exceed your daily allowance');
                continue;
            }
            $out[] = self::lineFromMenu($ml, $qty, $unitPrice, $lineTotal);
            $spent += $lineTotal;
            if ($spent >= $allowance - 0.01) {
                break;
            }
        }

        return ['lines' => $out, 'skipped' => $skipped];
    }

    /**
     * Pack quantities for preparation. One basket row per delivery, so a replacement basket
     * is not added on top of the original menu. Skipped and cancelled days are excluded.
     * Weight is summed only when product_variants.weight_kg is stored.
     *
     * @return list<array<string, mixed>>
     */
    public static function preparationRequirements(string $fromDate, string $toDate): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "SELECT i.variant_id, i.product_name, i.variant_name, i.unit_label,
                    v.weight_kg, v.stock_qty,
                    SUM(CASE WHEN b.status = 'confirmed' AND (d.fulfilment_status IS NULL OR d.fulfilment_status <> 'generated') THEN i.qty ELSE 0 END) AS confirmed_qty,
                    SUM(CASE WHEN b.status IN ('suggested', 'draft') THEN i.qty ELSE 0 END) AS forecast_qty,
                    SUM(CASE WHEN b.status = 'confirmed' AND (d.fulfilment_status IS NULL OR d.fulfilment_status <> 'generated') AND v.weight_kg IS NOT NULL THEN i.qty * v.weight_kg ELSE 0 END) AS confirmed_kg,
                    SUM(CASE WHEN b.status IN ('suggested', 'draft') AND v.weight_kg IS NOT NULL THEN i.qty * v.weight_kg ELSE 0 END) AS forecast_kg,
                    SUM(CASE WHEN v.weight_kg IS NULL THEN i.qty ELSE 0 END) AS qty_without_weight
             FROM subscription_delivery_basket_items i
             INNER JOIN subscription_delivery_baskets b ON b.id = i.basket_id
             INNER JOIN subscription_delivery_days d ON d.id = b.subscription_delivery_day_id
             INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
             LEFT JOIN product_variants v ON v.id = i.variant_id
             WHERE d.delivery_date BETWEEN ? AND ?
               AND d.status NOT IN ('skipped', 'cancelled', 'skipped_carry_forward', 'cancelled_exception')
               AND cs.status NOT IN ('cancelled', 'pending_payment', 'payment_failed')
               AND b.status IN ('confirmed', 'suggested', 'draft')
             GROUP BY i.variant_id, i.product_name, i.variant_name, i.unit_label, v.weight_kg, v.stock_qty
             ORDER BY i.product_name, i.variant_name"
        );
        $stmt->execute([$fromDate, $toDate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $held = [];
        $holdStmt = Database::pdo()->prepare(
            "SELECT r.variant_id, SUM(r.qty) AS held_qty
             FROM subscription_stock_reservations r
             INNER JOIN subscription_delivery_days d ON d.id = r.subscription_delivery_day_id
             WHERE r.status = 'held' AND d.delivery_date BETWEEN ? AND ?
             GROUP BY r.variant_id"
        );
        $holdStmt->execute([$fromDate, $toDate]);
        foreach ($holdStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $hold) {
            $held[(int) $hold['variant_id']] = (float) $hold['held_qty'];
        }
        foreach ($rows as &$row) {
            $vid = (int) ($row['variant_id'] ?? 0);
            $row['held_qty'] = $held[$vid] ?? 0;
            $stock = $row['stock_qty'] === null ? null : (float) $row['stock_qty'];
            $row['stock_recorded'] = $stock !== null;
            $confirmed = (float) $row['confirmed_qty'];
            $row['additional_packs'] = $stock === null ? null : max(0, $confirmed - $stock);
        }
        unset($row);

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public static function plannedQuantityReport(string $fromDate, string $toDate): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT d.delivery_date, i.variant_id, i.product_name, i.variant_name, i.unit_label,
                    SUM(i.qty) AS total_qty, SUM(i.line_total_inr) AS total_inr
             FROM subscription_delivery_basket_items i
             INNER JOIN subscription_delivery_baskets b ON b.id = i.basket_id
             INNER JOIN subscription_delivery_days d ON d.id = b.subscription_delivery_day_id
             WHERE d.delivery_date BETWEEN ? AND ?
               AND b.status IN (\'confirmed\', \'suggested\', \'draft\')
             GROUP BY d.delivery_date, i.variant_id, i.product_name, i.variant_name, i.unit_label
             ORDER BY d.delivery_date, i.product_name'
        );
        $stmt->execute([$fromDate, $toDate]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<string, mixed> $snapshot */
    public static function dailyAllowance(array $snapshot): float
    {
        return SubscriptionDeliveryPolicyService::netProductAllowance($snapshot);
    }

    /** @param list<array<string, mixed>> $lines */
    public static function sumLines(array $lines): float
    {
        $t = 0.0;
        foreach ($lines as $l) {
            $t += (float) ($l['line_total_inr'] ?? 0);
        }

        return round($t, 2);
    }

    /**
     * @param list<array{variant_id: int, qty: float}> $raw
     * @return array{ok: bool, lines?: list<array<string, mixed>>, message?: string}
     */
    private static function normalizeCustomerLines(array $raw, array $snapshot, int $customerId): array
    {
        $maxItems = max(1, (int) ($snapshot['basket_rules_json']['max_line_items'] ?? 10));
        if (count($raw) > $maxItems) {
            return ['ok' => false, 'message' => 'Too many line items for this plan.'];
        }

        $lines = [];
        $seen = [];
        foreach ($raw as $row) {
            $vid = (int) ($row['variant_id'] ?? 0);
            $qty = (float) ($row['qty'] ?? 0);
            if ($vid <= 0 || $qty <= 0) {
                continue;
            }
            if (isset($seen[$vid])) {
                return ['ok' => false, 'message' => 'Duplicate items are not allowed.'];
            }
            $seen[$vid] = true;
            $priced = self::priceVariantLine($vid, $qty, $customerId);
            if (!$priced['ok']) {
                return $priced;
            }
            $lines[] = $priced['line'];
        }

        return ['ok' => true, 'lines' => $lines];
    }

    /**
     * @return array{ok: bool, line?: array<string, mixed>, message?: string}
     */
    private static function priceVariantLine(int $variantId, float $qty, int $customerId): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT v.id, v.name AS variant_name, v.price, v.sale_price, v.stock_qty, v.is_active,
                    p.name AS product_name, p.status AS product_status
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.id = ? LIMIT 1'
        );
        $stmt->execute([$variantId]);
        $v = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$v || !(int) $v['is_active'] || (string) $v['product_status'] !== 'published') {
            return ['ok' => false, 'message' => 'Product is not available.'];
        }
        $stock = (int) $v['stock_qty'];
        if ($stock <= 0) {
            return ['ok' => false, 'message' => 'Insufficient stock for ' . ($v['variant_name'] ?? 'item') . '.'];
        }
        if ($qty > $stock) {
            return ['ok' => false, 'message' => 'Requested quantity exceeds available stock.'];
        }

        $menuPrice = self::menuUnitPriceForVariant($variantId);
        $unit = $menuPrice ?? round((float) ($v['sale_price'] ?? $v['price']), 2);
        if ($unit <= 0) {
            return ['ok' => false, 'message' => 'Invalid item price.'];
        }
        $lineTotal = round($qty * $unit, 2);

        return [
            'ok' => true,
            'line' => [
                'variant_id' => $variantId,
                'product_name' => (string) $v['product_name'],
                'variant_name' => (string) $v['variant_name'],
                'unit_label' => 'unit',
                'qty' => $qty,
                'unit_price_inr' => $unit,
                'line_total_inr' => $lineTotal,
            ],
        ];
    }

    private static function menuUnitPriceForVariant(int $variantId): ?float
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT unit_price_inr FROM subscription_menu_template_items WHERE variant_id = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$variantId]);
        $p = $stmt->fetchColumn();
        if ($p === false) {
            return null;
        }

        return round((float) $p, 2);
    }

    /** @param array<string, mixed> $ml */
    private static function skippedEntry(array $ml, string $reason): array
    {
        return [
            'product_name' => (string) ($ml['product_name'] ?? ''),
            'variant_name' => (string) ($ml['variant_name'] ?? ''),
            'reason' => $reason,
        ];
    }

    /** @param list<int> $avoid */
    private static function suggestionSkipReason(array $ml, array $avoid): ?string
    {
        $vid = (int) ($ml['variant_id'] ?? 0);
        if ($vid > 0 && in_array($vid, $avoid, true)) {
            return 'On your avoid list';
        }
        if (empty($ml['include_in_rotation'])) {
            return 'Not included in rotation';
        }
        if (empty($ml['variant_active'])) {
            return 'Variant is inactive';
        }
        if ((string) ($ml['product_status'] ?? '') !== 'published') {
            return 'Product is not published';
        }
        if ((int) ($ml['stock_qty'] ?? 0) <= 0) {
            return 'Out of stock';
        }

        return null;
    }

    /** @param array<string, mixed> $basketRow */
    private static function decodeGenerationSkipped(array $basketRow): array
    {
        $raw = $basketRow['generation_skipped_json'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function generationSkippedColumnReady(): bool
    {
        if (!Install::isSchemaReady()) {
            return false;
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
            );
            $stmt->execute(['subscription_delivery_baskets', 'generation_skipped_json']);

            return (int) $stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @param array<string, mixed> $ml */
    private static function lineFromMenu(array $ml, float $qty, float $unitPrice, float $lineTotal): array
    {
        return [
            'variant_id' => (int) $ml['variant_id'],
            'product_name' => (string) $ml['product_name'],
            'variant_name' => (string) $ml['variant_name'],
            'unit_label' => (string) ($ml['unit_label'] ?? 'kg'),
            'qty' => $qty,
            'unit_price_inr' => $unitPrice,
            'line_total_inr' => $lineTotal,
        ];
    }

    /** @param list<array<string, mixed>> $lines */
    public static function additionalPaymentCapturedForDayPublic(int $dayId): bool
    {
        return self::additionalPaymentCapturedForDay($dayId);
    }

    private static function additionalPaymentCapturedForDay(int $dayId): bool
    {
        if (!SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return false;
        }
        $st = Database::pdo()->prepare(
            "SELECT id FROM subscription_allowance_payments WHERE subscription_delivery_day_id = ? AND status = 'captured' LIMIT 1"
        );
        $st->execute([$dayId]);

        return $st->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /**
     * At cutoff: confirm subscription-covered selection when optional additional payment was not captured.
     *
     * @return array{ok: bool, total_inr?: float, message?: string}
     */
    public static function revertToPrepaidEligibleBasket(
        int $subscriptionId,
        int $dayId,
        int $basketId,
        array $snapshot,
        int $customerId
    ): array {
        if (!SubscriptionPhase3Schema::basketFundingReady()) {
            return ['ok' => false, 'message' => 'Phase 3 basket funding not ready.'];
        }
        $allowance = self::dailyAllowance($snapshot);
        $pdo = Database::pdo();
        $fallback = SubscriptionPrepaidBasketFallback::loadForDay($subscriptionId, $dayId);
        if ($fallback !== null) {
            $normalized = self::normalizeCustomerLines(
                SubscriptionPrepaidBasketFallback::auditItemsToCustomerLines($fallback['items']),
                $snapshot,
                $customerId
            );
            if (!$normalized['ok']) {
                return ['ok' => false, 'message' => 'Prepaid fallback invalid.'];
            }
            $lines = $normalized['lines'];
        } else {
            $items = SubscriptionBasketRepository::basketItems($basketId);
            $split = SubscriptionAllowancePolicy::splitLinesByAllowance($allowance, $items);
            if ($split['covered'] === []) {
                return ['ok' => false, 'message' => 'No prepaid lines to confirm.'];
            }
            $lines = $split['covered'];
        }
        $total = self::sumLines($lines);
        if ($total > $allowance + 0.01) {
            return ['ok' => false, 'message' => 'Prepaid basket exceeds allowance.'];
        }
        $split = SubscriptionAllowancePolicy::splitLinesByAllowance($allowance, $lines);
        $linesToStore = array_merge($split['covered'], $split['additional']);
        $coveredTotal = round(array_sum(array_map(
            static fn (array $l): float => (float) ($l['line_total_inr'] ?? 0),
            $split['covered']
        )), 2);
        $pdo->prepare('DELETE FROM subscription_delivery_basket_items WHERE basket_id = ?')->execute([$basketId]);
        self::insertItems($pdo, $basketId, $linesToStore);
        if (self::basketPhase3ColumnsReady()) {
            $pdo->prepare(
                'UPDATE subscription_delivery_baskets SET total_inr = ?, covered_total_inr = ?, additional_pending_inr = 0, updated_at = NOW() WHERE id = ?'
            )->execute([$total, $coveredTotal, $basketId]);
        } else {
            $pdo->prepare('UPDATE subscription_delivery_baskets SET total_inr = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$total, $basketId]);
        }
        SubscriptionAudit::log(
            $subscriptionId,
            null,
            'system',
            null,
            'prepaid_basket_restored_at_cutoff',
            ['day_id' => $dayId, 'basket_id' => $basketId, 'total_inr' => $total]
        );

        return ['ok' => true, 'total_inr' => $total];
    }

    private static function basketPhase3ColumnsReady(): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        if (!Install::isSchemaReady()) {
            return $ready = false;
        }
        $db = Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute([$db, 'subscription_delivery_baskets', 'covered_total_inr']);

        return $ready = (int) $st->fetchColumn() > 0;
    }

    private static function insertItems(PDO $pdo, int $basketId, array $lines): void
    {
        $withFunding = SubscriptionPhase3Schema::basketFundingReady();
        if ($withFunding) {
            $ins = $pdo->prepare(
                'INSERT INTO subscription_delivery_basket_items
                 (basket_id, variant_id, product_name, variant_name, unit_label, qty, unit_price_inr, line_total_inr, funding_source, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO subscription_delivery_basket_items
                 (basket_id, variant_id, product_name, variant_name, unit_label, qty, unit_price_inr, line_total_inr, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
        }
        $sort = 0;
        foreach ($lines as $l) {
            if ($withFunding) {
                $ins->execute([
                    $basketId,
                    (int) $l['variant_id'],
                    (string) $l['product_name'],
                    (string) $l['variant_name'],
                    (string) $l['unit_label'],
                    (float) $l['qty'],
                    (float) $l['unit_price_inr'],
                    (float) $l['line_total_inr'],
                    (string) ($l['funding_source'] ?? 'subscription'),
                    $sort++,
                ]);
            } else {
                $ins->execute([
                    $basketId,
                    (int) $l['variant_id'],
                    (string) $l['product_name'],
                    (string) $l['variant_name'],
                    (string) $l['unit_label'],
                    (float) $l['qty'],
                    (float) $l['unit_price_inr'],
                    (float) $l['line_total_inr'],
                    $sort++,
                ]);
            }
        }
    }

    public static function backfillDayCutoff(array $dayRow, array $snapshot): void
    {
        if (!empty($dayRow['selection_cutoff_at'])) {
            return;
        }
        $hours = SubscriptionCutoff::cutoffHoursFromSnapshot($snapshot);
        $cutoff = SubscriptionCutoff::cutoffDateTime((string) $dayRow['delivery_date'], $hours)->format('Y-m-d H:i:s');
        Database::pdo()->prepare(
            'UPDATE subscription_delivery_days SET selection_cutoff_at = ?, basket_status = IF(basket_status = \'\', \'none\', basket_status) WHERE id = ?'
        )->execute([$cutoff, (int) $dayRow['id']]);
    }
}

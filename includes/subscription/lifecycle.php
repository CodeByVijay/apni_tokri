<?php

declare(strict_types=1);

final class SubscriptionLifecycleService
{
    /** @return array{ok: bool, message?: string, carry_forward_date?: string} */
    public static function skipDeliveryDay(int $customerId, string $subscriptionNumber, int $dayId): array
    {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'We could not find this delivery on your subscription.'];
        }
        if ((string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'This subscription is not active.'];
        }
        SubscriptionCreditScheduleService::resolveSubscription((int) $sub['id']);
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'We could not find this delivery on your subscription.'];
        }
        if ((string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'This subscription is not active.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $policy = is_array($snapshot['skip_pause_policy_json'] ?? null) ? $snapshot['skip_pause_policy_json'] : [];
        $subId = (int) $sub['id'];

        try {
            return Database::transaction(static function () use ($customerId, $subId, $dayId, $snapshot, $policy, $sub): array {
                $pdo = Database::pdo();
                $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, $subId);
                if ($day === null) {
                    throw new RuntimeException('We could not find this delivery on your subscription.');
                }
                $pdo->prepare('SELECT id FROM subscription_skips WHERE subscription_delivery_day_id = ? FOR UPDATE')
                    ->execute([$dayId]);
                $chkEarly = $pdo->prepare('SELECT id FROM subscription_skips WHERE subscription_delivery_day_id = ?');
                $chkEarly->execute([$dayId]);
                if ($chkEarly->fetchColumn()) {
                    return ['ok' => true, 'message' => 'This delivery is already skipped. Your delivery credit is safe.', 'carry_forward_date' => ''];
                }
                $used = self::countSkips($subId);
                $block = self::customerSkipBlockReason($sub, $day, $policy, $used);
                if ($block !== null) {
                    throw new RuntimeException($block);
                }

                self::prepareSkippedDay($dayId, $day, $pdo);

                $carryForwardId = null;
                $carryDate = null;
                $cf = SubscriptionCreditScheduleService::appendNextScheduledDay($sub, $snapshot, $pdo);
                if ($cf !== null) {
                    $carryDate = $cf['date'];
                    $carryForwardId = $cf['id'];
                } else {
                    SubscriptionCreditScheduleService::ensureScheduleCoversRemainingCredits($subId, $pdo);
                    $subFresh = CustomerSubscriptionRepository::findById($subId) ?? $sub;
                    $cf2 = SubscriptionCreditScheduleService::appendNextScheduledDay($subFresh, $snapshot, $pdo);
                    if ($cf2 !== null) {
                        $carryDate = $cf2['date'];
                        $carryForwardId = $cf2['id'];
                    }
                }

                $pdo->prepare('UPDATE subscription_delivery_days SET status = ?, basket_status = ?, updated_at = NOW() WHERE id = ?')
                    ->execute(['skipped', 'none', $dayId]);
                $pdo->prepare(
                    'INSERT INTO subscription_skips (customer_subscription_id, subscription_delivery_day_id, carry_forward_day_id)
                     VALUES (?, ?, ?)'
                )->execute([$subId, $dayId, $carryForwardId]);

                SubscriptionAudit::log(
                    $subId,
                    (string) $day['delivery_date'],
                    'customer',
                    $customerId,
                    'delivery_skipped',
                    [
                        'carry_forward_date' => $carryDate,
                        'skips_used' => $used + 1,
                        'deliveries_remaining' => (int) $sub['deliveries_remaining'],
                    ]
                );

                return ['ok' => true, 'carry_forward_date' => $carryDate ?? ''];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => self::customerLifecycleMessage($e)];
        }
    }

    /**
     * Why a scheduled delivery cannot be skipped, or null when the customer may skip it.
     * Mirrors the checks inside skipDeliveryDay. Does not lock rows.
     *
     * @param array<string, mixed> $sub
     * @param array<string, mixed> $day
     * @param array<string, mixed> $policy
     */
    public static function customerSkipBlockReason(array $sub, array $day, array $policy, ?int $skipsUsed = null): ?string
    {
        if ((string) ($sub['status'] ?? '') !== 'active') {
            return 'This subscription is not active.';
        }
        $status = (string) ($day['status'] ?? '');
        if ($status !== 'scheduled') {
            return match ($status) {
                'skipped' => 'This delivery is already skipped.',
                'delivered' => 'This delivery has already been delivered.',
                'cancelled' => 'This delivery has been cancelled.',
                default => 'This delivery cannot be skipped.',
            };
        }
        if (!empty($day['generated_order_id'])) {
            return 'This delivery can no longer be skipped because an order has already been created.';
        }
        $skipHours = max(1, (int) ($policy['skip_cutoff_hours'] ?? 18));
        if (!self::beforeSkipCutoff((string) ($day['delivery_date'] ?? ''), $skipHours)) {
            return 'The skip deadline for this delivery has passed.';
        }
        $maxSkips = (int) ($policy['max_skips'] ?? 0);
        $used = $skipsUsed ?? self::countSkips((int) ($sub['id'] ?? 0));
        if ($maxSkips > 0 && $used >= $maxSkips) {
            return 'You have used all the skips included in this plan.';
        }

        return null;
    }

    /**
     * Put a skipped delivery back on the schedule when that is still safe.
     * Does not create credits, duplicate deliveries, or charges.
     *
     * @return array{ok: bool, message?: string, already_restored?: bool, date?: string}
     */
    public static function restoreDeliveryDay(int $customerId, string $subscriptionNumber, int $dayId): array
    {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'We could not find this delivery on your subscription.'];
        }
        if ((string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Restore is available only while your subscription is active.'];
        }

        try {
            return Database::transaction(static function () use ($customerId, $sub, $dayId): array {
                $pdo = Database::pdo();
                $subId = (int) $sub['id'];
                $locked = $pdo->prepare('SELECT * FROM customer_subscriptions WHERE id = ? AND customer_id = ? FOR UPDATE');
                $locked->execute([$subId, $customerId]);
                $subRow = $locked->fetch(PDO::FETCH_ASSOC);
                if (!$subRow) {
                    throw new RuntimeException('We could not find this delivery on your subscription.');
                }
                if ((string) $subRow['status'] !== 'active') {
                    throw new RuntimeException('Restore is available only while your subscription is active.');
                }

                $skipStmt = $pdo->prepare('SELECT * FROM subscription_skips WHERE subscription_delivery_day_id = ? FOR UPDATE');
                $skipStmt->execute([$dayId]);
                $skip = $skipStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                $dayStmt = $pdo->prepare(
                    'SELECT * FROM subscription_delivery_days WHERE id = ? AND customer_subscription_id = ? FOR UPDATE'
                );
                $dayStmt->execute([$dayId, $subId]);
                $day = $dayStmt->fetch(PDO::FETCH_ASSOC);
                if (!$day) {
                    throw new RuntimeException('We could not find this delivery on your subscription.');
                }

                $remainingBefore = (int) $subRow['deliveries_remaining'];
                $purchasedBefore = SubscriptionCreditScheduleService::purchasedCredits($subRow);
                $scheduledBefore = SubscriptionCreditScheduleService::countScheduledDays($subId, $pdo);

                if ((string) $day['status'] === 'scheduled' && $skip === null) {
                    return [
                        'ok' => true,
                        'already_restored' => true,
                        'date' => (string) $day['delivery_date'],
                        'message' => 'Your delivery has been restored successfully.',
                    ];
                }
                if ((string) $day['status'] !== 'skipped' || $skip === null || (int) $skip['customer_subscription_id'] !== $subId) {
                    throw new RuntimeException(self::restoreStatusMessage((string) $day['status']));
                }
                if (SubscriptionCutoff::isLocked($day)) {
                    throw new RuntimeException('This delivery can no longer be restored because its selection deadline has passed.');
                }
                $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
                $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
                if ((string) $day['delivery_date'] < $today) {
                    throw new RuntimeException('This delivery can no longer be restored because its delivery date has passed.');
                }
                self::assertRestoreNotInPause($pdo, $subId, (string) $day['delivery_date']);
                self::assertDayNotCommitted($pdo, $day, 'This delivery can no longer be restored because fulfilment has already started.');

                $slot = SubscriptionSlotService::resolveForDay($day, (string) $day['delivery_date']);
                if (empty($slot['ok'])) {
                    throw new RuntimeException('This delivery can no longer be restored because no delivery slot is available for that date.');
                }

                $carryId = (int) ($skip['carry_forward_day_id'] ?? 0);
                $removeCarry = false;
                if ($carryId > 0) {
                    $carryStmt = $pdo->prepare(
                        'SELECT * FROM subscription_delivery_days WHERE id = ? AND customer_subscription_id = ? FOR UPDATE'
                    );
                    $carryStmt->execute([$carryId, $subId]);
                    $carry = $carryStmt->fetch(PDO::FETCH_ASSOC);
                    if ($carry) {
                        self::assertCarryForwardReversible($pdo, $carry, (int) $skip['id']);
                        $removeCarry = true;
                    }
                } elseif ($scheduledBefore >= $remainingBefore) {
                    throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                }

                if ($removeCarry) {
                    $deleted = $pdo->prepare(
                        'DELETE FROM subscription_delivery_days
                         WHERE id = ? AND customer_subscription_id = ? AND status = \'scheduled\' AND generated_order_id IS NULL'
                    );
                    $deleted->execute([$carryId, $subId]);
                    if ($deleted->rowCount() !== 1) {
                        throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                    }
                }

                $pdo->prepare('DELETE FROM subscription_skips WHERE id = ? AND subscription_delivery_day_id = ?')
                    ->execute([(int) $skip['id'], $dayId]);

                $pdo->prepare(
                    'DELETE FROM subscription_delivery_baskets WHERE subscription_delivery_day_id = ? AND status = \'cancelled\''
                )->execute([$dayId]);

                $restored = $pdo->prepare(
                    'UPDATE subscription_delivery_days
                     SET status = \'scheduled\', basket_status = \'none\', fulfilment_status = \'none\', updated_at = NOW()
                     WHERE id = ? AND customer_subscription_id = ? AND status = \'skipped\''
                );
                $restored->execute([$dayId, $subId]);
                if ($restored->rowCount() !== 1) {
                    throw new RuntimeException('This delivery is not skipped.');
                }

                $pdo->prepare(
                    'UPDATE subscription_fulfilment_events
                     SET error_message = \'Skip restored by customer\', updated_at = NOW()
                     WHERE subscription_delivery_day_id = ? AND status = \'failed\' AND error_message = \'Delivery day skipped\''
                )->execute([$dayId]);

                if ($removeCarry) {
                    $maxStmt = $pdo->prepare('SELECT MAX(delivery_date) FROM subscription_delivery_days WHERE customer_subscription_id = ?');
                    $maxStmt->execute([$subId]);
                    $maxDate = (string) ($maxStmt->fetchColumn() ?: '');
                    if ($maxDate !== '') {
                        $pdo->prepare('UPDATE customer_subscriptions SET calendar_end_date = ?, updated_at = NOW() WHERE id = ?')
                            ->execute([$maxDate, $subId]);
                    }
                }

                $remStmt = $pdo->prepare('SELECT deliveries_remaining, price_paid, plan_snapshot_json FROM customer_subscriptions WHERE id = ?');
                $remStmt->execute([$subId]);
                $afterSub = $remStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                if ((int) ($afterSub['deliveries_remaining'] ?? -1) !== $remainingBefore) {
                    throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                }
                if (abs((float) ($afterSub['price_paid'] ?? 0) - (float) $subRow['price_paid']) > 0.001) {
                    throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                }
                $purchasedAfter = SubscriptionCreditScheduleService::purchasedCredits($afterSub);
                if ($purchasedAfter !== $purchasedBefore) {
                    throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                }
                $scheduledAfter = SubscriptionCreditScheduleService::countScheduledDays($subId, $pdo);
                if ($scheduledAfter > $scheduledBefore && $scheduledAfter > $remainingBefore) {
                    throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                }
                if ($scheduledAfter > $scheduledBefore + 1) {
                    throw new RuntimeException('This delivery can no longer be restored because the replacement delivery cannot safely be reversed.');
                }

                SubscriptionAudit::log(
                    $subId,
                    (string) $day['delivery_date'],
                    'customer',
                    $customerId,
                    'delivery_restored',
                    [
                        'removed_carry_forward_day_id' => $removeCarry ? $carryId : null,
                        'deliveries_remaining' => $remainingBefore,
                        'scheduled_before' => $scheduledBefore,
                        'scheduled_after' => $scheduledAfter,
                    ]
                );

                return [
                    'ok' => true,
                    'date' => (string) $day['delivery_date'],
                    'message' => 'Your delivery has been restored successfully.',
                ];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => self::customerLifecycleMessage($e)];
        }
    }

    private static function restoreStatusMessage(string $status): string
    {
        return match ($status) {
            'delivered' => 'This delivery has already been delivered.',
            'cancelled' => 'This delivery has been cancelled.',
            'scheduled' => 'This delivery is already on your schedule.',
            default => 'This delivery is not skipped.',
        };
    }

    private static function assertRestoreNotInPause(PDO $pdo, int $subId, string $deliveryDate): void
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM subscription_pauses
             WHERE customer_subscription_id = ? AND status IN ('open', 'pending')
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$subId]);
        $pause = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pause) {
            return;
        }
        $start = (string) ($pause['pause_start_date'] ?? '');
        if ($start === '' && !empty($pause['paused_at'])) {
            $start = substr((string) $pause['paused_at'], 0, 10);
        }
        $resume = (string) ($pause['resume_on_date'] ?? '');
        if ($start !== '' && $deliveryDate >= $start && ($resume === '' || $deliveryDate < $resume)) {
            throw new RuntimeException('This delivery falls during a pause, so it cannot be restored yet.');
        }
    }

    /** @param array<string, mixed> $day */
    private static function assertDayNotCommitted(PDO $pdo, array $day, string $message): void
    {
        if (!empty($day['generated_order_id'])) {
            throw new RuntimeException($message);
        }
        $fulfil = (string) ($day['fulfilment_status'] ?? 'none');
        if (in_array($fulfil, ['delivered', 'generated', 'awaiting_substitution', 'cancelled'], true)) {
            throw new RuntimeException($message);
        }
        $dayId = (int) $day['id'];
        $res = $pdo->prepare(
            "SELECT COUNT(*) FROM subscription_stock_reservations
             WHERE subscription_delivery_day_id = ? AND status IN ('held', 'deducted')"
        );
        $res->execute([$dayId]);
        if ((int) $res->fetchColumn() > 0) {
            throw new RuntimeException($message);
        }
        $order = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE subscription_delivery_day_id = ?');
        $order->execute([$dayId]);
        if ((int) $order->fetchColumn() > 0) {
            throw new RuntimeException($message);
        }
        $ent = $pdo->prepare('SELECT COUNT(*) FROM subscription_delivery_entitlement_events WHERE subscription_delivery_day_id = ?');
        $ent->execute([$dayId]);
        if ((int) $ent->fetchColumn() > 0) {
            throw new RuntimeException($message);
        }
    }

    /** @param array<string, mixed> $carry */
    private static function assertCarryForwardReversible(PDO $pdo, array $carry, int $skipId): void
    {
        $blocked = 'This delivery can no longer be restored because the replacement delivery cannot safely be reversed.';
        if ((string) ($carry['status'] ?? '') !== 'scheduled') {
            throw new RuntimeException($blocked);
        }
        self::assertDayNotCommitted($pdo, $carry, $blocked);
        $fulfil = (string) ($carry['fulfilment_status'] ?? 'none');
        if (!in_array($fulfil, ['none', '', 'failed'], true)) {
            throw new RuntimeException($blocked);
        }
        $basket = SubscriptionBasketRepository::basketByDayId((int) $carry['id']);
        if ($basket !== null) {
            $bStatus = (string) ($basket['status'] ?? '');
            $source = (string) ($basket['source_type'] ?? '');
            $systemSuggestion = $bStatus === 'suggested' && $source === 'suggested';
            if (!$systemSuggestion) {
                throw new RuntimeException($blocked);
            }
        }
        $auto = $pdo->prepare('SELECT COUNT(*) FROM subscription_auto_confirm_events WHERE subscription_delivery_day_id = ?');
        $auto->execute([(int) $carry['id']]);
        if ((int) $auto->fetchColumn() > 0) {
            throw new RuntimeException($blocked);
        }
        $subs = $pdo->prepare(
            "SELECT COUNT(*) FROM subscription_basket_substitutions
             WHERE subscription_delivery_day_id = ? AND status = 'pending_customer'"
        );
        $subs->execute([(int) $carry['id']]);
        if ((int) $subs->fetchColumn() > 0) {
            throw new RuntimeException($blocked);
        }
        $credits = $pdo->prepare('SELECT COUNT(*) FROM subscription_day_credits WHERE subscription_delivery_day_id = ?');
        $credits->execute([(int) $carry['id']]);
        if ((int) $credits->fetchColumn() > 0) {
            throw new RuntimeException($blocked);
        }
        $others = $pdo->prepare('SELECT COUNT(*) FROM subscription_skips WHERE carry_forward_day_id = ? AND id <> ?');
        $others->execute([(int) $carry['id'], $skipId]);
        if ((int) $others->fetchColumn() > 0) {
            throw new RuntimeException($blocked);
        }
    }

    private static function customerLifecycleMessage(Throwable $e): string
    {
        $message = $e->getMessage();
        $sqlState = $e instanceof PDOException ? (string) $e->getCode() : '';
        if ($sqlState === '40001' || str_contains($message, 'Deadlock') || str_contains($message, 'Lock wait timeout')) {
            return 'We couldn\'t complete your request. Please try again.';
        }
        if ($message === '' || str_contains($message, 'SQLSTATE') || str_contains($message, 'PDO')) {
            return 'We couldn\'t complete your request. Please try again.';
        }

        return $message;
    }

    /**
     * Release holds and block fulfilment for a skipped day (keeps audit/history rows).
     *
     * @param array<string, mixed> $dayRow
     */
    public static function prepareSkippedDay(int $dayId, array $dayRow, PDO $pdo): void
    {
        SubscriptionInventoryReserveService::releaseDay($dayId, $pdo);
        $basket = SubscriptionBasketRepository::basketByDayId($dayId);
        if ($basket !== null && empty($dayRow['generated_order_id'])) {
            $pdo->prepare(
                "UPDATE subscription_delivery_baskets SET status = 'cancelled', updated_at = NOW() WHERE id = ?"
            )->execute([(int) $basket['id']]);
            $pdo->prepare(
                "UPDATE subscription_delivery_days SET basket_status = 'none', updated_at = NOW() WHERE id = ?"
            )->execute([$dayId]);
        }
        $pdo->prepare(
            "UPDATE subscription_fulfilment_events SET status = 'failed', error_message = 'Delivery day skipped', updated_at = NOW()
             WHERE subscription_delivery_day_id = ? AND status <> 'completed'"
        )->execute([$dayId]);
        $pdo->prepare(
            "UPDATE subscription_basket_substitutions SET status = 'rejected', rejection_resolution = 'skip_day'
             WHERE subscription_delivery_day_id = ? AND status = 'pending_customer'"
        )->execute([$dayId]);
    }

    /** @return array{ok: bool, message?: string} */
    public static function pause(int $customerId, string $subscriptionNumber, string $note = ''): array
    {
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
        $resumeDefault = (new DateTimeImmutable('now', $tz))->modify('+7 days')->format('Y-m-d');

        return self::pauseWithDates($customerId, $subscriptionNumber, $today, $resumeDefault, $note);
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public static function pauseWithDates(
        int $customerId,
        string $subscriptionNumber,
        string $pauseStartYmd,
        string $resumeOnYmd,
        string $note = ''
    ): array {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null || (string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Only active subscriptions can be paused.'];
        }
        SubscriptionCreditScheduleService::resolveSubscription((int) $sub['id']);
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null || (string) $sub['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Only active subscriptions can be paused.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $policy = is_array($snapshot['skip_pause_policy_json'] ?? null) ? $snapshot['skip_pause_policy_json'] : [];
        if (empty($policy['pause_allowed'])) {
            return ['ok' => false, 'message' => 'Pause is not enabled on your plan.'];
        }

        $valid = self::validatePauseDates($sub, $pauseStartYmd, $resumeOnYmd);
        if (!$valid['ok']) {
            return ['ok' => false, 'message' => $valid['message'] ?? 'Invalid pause dates.'];
        }

        $subId = (int) $sub['id'];
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
        $immediatePause = $pauseStartYmd <= $today;
        try {
            Database::transaction(static function () use ($subId, $customerId, $note, $pauseStartYmd, $resumeOnYmd): void {
                $pdo = Database::pdo();
                $open = $pdo->prepare(
                    "SELECT id FROM subscription_pauses WHERE customer_subscription_id = ? AND status IN ('open', 'pending') LIMIT 1 FOR UPDATE"
                );
                $open->execute([$subId]);
                if ($open->fetchColumn()) {
                    throw new RuntimeException('A pause is already scheduled or active.');
                }

                $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
                $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
                $pausedAt = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
                $phase = $pauseStartYmd > $today ? 'pending' : 'open';

                if (SubscriptionCreditScheduleService::pauseColumnsReady($pdo)) {
                    $pdo->prepare(
                        'INSERT INTO subscription_pauses (customer_subscription_id, pause_start_date, resume_on_date, paused_at, status, note)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $subId,
                        $pauseStartYmd,
                        $resumeOnYmd,
                        $pausedAt,
                        $phase,
                        trim($note) !== '' ? trim($note) : null,
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO subscription_pauses (customer_subscription_id, paused_at, status, note) VALUES (?, ?, ?, ?)'
                    )->execute([$subId, $pausedAt, $phase, trim($note) !== '' ? trim($note) : null]);
                }

                if ($phase === 'open') {
                    $pdo->prepare('UPDATE customer_subscriptions SET status = ?, updated_at = NOW() WHERE id = ?')
                        ->execute(['paused', $subId]);
                    self::releasePauseWindowInventory($subId, $pauseStartYmd, $resumeOnYmd, $pdo);
                }

                SubscriptionAudit::log($subId, null, 'customer', $customerId, 'subscription_pause_scheduled', [
                    'pause_start_date' => $pauseStartYmd,
                    'resume_on_date' => $resumeOnYmd,
                    'phase' => $phase,
                ]);
            });

            if ($immediatePause) {
                try {
                    PushEventBridge::subscriptionPaused($subId);
                } catch (Throwable $pushEx) {
                    error_log('SubscriptionLifecycle::pause push');
                }
            }

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $sub
     * @return array{ok: bool, message?: string}
     */
    public static function validatePauseDates(array $sub, string $pauseStartYmd, string $resumeOnYmd): array
    {
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $start = DateTimeImmutable::createFromFormat('Y-m-d', $pauseStartYmd, $tz);
        $resume = DateTimeImmutable::createFromFormat('Y-m-d', $resumeOnYmd, $tz);
        if (!$start || !$resume) {
            return ['ok' => false, 'message' => 'Invalid date format.'];
        }
        if ($resume <= $start) {
            return ['ok' => false, 'message' => 'Resume date must be after pause start date.'];
        }
        $span = (int) $start->diff($resume)->days;
        if ($span > SubscriptionCreditScheduleService::MAX_PAUSE_CALENDAR_DAYS) {
            return [
                'ok' => false,
                'message' => 'Pause cannot exceed ' . SubscriptionCreditScheduleService::MAX_PAUSE_CALENDAR_DAYS . ' consecutive calendar days.',
            ];
        }
        $subStart = (string) ($sub['start_date'] ?? '');
        if ($subStart !== '' && $pauseStartYmd < $subStart) {
            return ['ok' => false, 'message' => 'Pause cannot start before your subscription start date.'];
        }
        $subId = (int) $sub['id'];
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM subscription_delivery_days
             WHERE customer_subscription_id = ? AND status IN ('scheduled','skipped','delivered') AND delivery_date >= ?"
        );
        $stmt->execute([$subId, $pauseStartYmd]);
        if ((int) $stmt->fetchColumn() === 0) {
            return ['ok' => false, 'message' => 'Pause start must fall within your delivery schedule.'];
        }

        return ['ok' => true];
    }

    /** @return array{ok: bool, message?: string} */
    public static function resume(int $customerId, string $subscriptionNumber): array
    {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null || (string) $sub['status'] !== 'paused') {
            return ['ok' => false, 'message' => 'Subscription is not paused.'];
        }

        return self::closePauseAndResume((int) $sub['id'], $customerId, 'customer', false);
    }

    /**
     * Lazy pause/resume resolution (no dedicated cron).
     */
    public static function resolvePauseAndResumeForSubscription(int $subId, PDO $pdo): void
    {
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');

        $stmt = $pdo->prepare(
            "SELECT * FROM subscription_pauses WHERE customer_subscription_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$subId]);
        $pending = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($pending) {
            $start = self::pauseStartDateFromRow($pending);
            if ($start !== '' && $start <= $today) {
                $pdo->prepare("UPDATE subscription_pauses SET status = 'open' WHERE id = ?")->execute([(int) $pending['id']]);
                $pdo->prepare('UPDATE customer_subscriptions SET status = ?, updated_at = NOW() WHERE id = ?')
                    ->execute(['paused', $subId]);
                $resumeOn = self::resumeOnDateFromRow($pending);
                if ($resumeOn !== '') {
                    self::releasePauseWindowInventory($subId, $start, $resumeOn, $pdo);
                }
            }
        }

        $stmt2 = $pdo->prepare(
            "SELECT * FROM subscription_pauses WHERE customer_subscription_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $stmt2->execute([$subId]);
        $open = $stmt2->fetch(PDO::FETCH_ASSOC);
        if (!$open) {
            return;
        }
        $resumeOn = self::resumeOnDateFromRow($open);
        if ($resumeOn === '' || $today < $resumeOn) {
            return;
        }
        self::finishPauseResume($subId, $open, $pdo, null, 'system', true);
    }

    /**
     * @param array<string, mixed> $pauseRow
     */
    private static function finishPauseResume(
        int $subId,
        array $pauseRow,
        PDO $pdo,
        ?int $actorId,
        string $actorType,
        bool $automatic
    ): void {
        $sub = CustomerSubscriptionRepository::findById($subId);
        if ($sub === null) {
            return;
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $pauseStart = self::pauseStartDateFromRow($pauseRow);
        if ($pauseStart === '') {
            $pausedAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $pauseRow['paused_at'], $tz)
                ?: new DateTimeImmutable((string) $pauseRow['paused_at'], $tz);
            $pauseStart = $pausedAt->format('Y-m-d');
        }
        $resumedAt = new DateTimeImmutable('now', $tz);
        $resumeOn = self::resumeOnDateFromRow($pauseRow);
        if ($automatic && $resumeOn !== '') {
            $resumedAt = DateTimeImmutable::createFromFormat('Y-m-d', $resumeOn, $tz) ?: $resumedAt;
        }
        $shiftDays = max(1, (int) DateTimeImmutable::createFromFormat('Y-m-d', $pauseStart, $tz)->diff($resumedAt)->days);

        self::shiftFutureScheduledDays($subId, $pauseStart, $shiftDays, $snapshot, $pdo);

        $subFresh = CustomerSubscriptionRepository::findById($subId);
        if ($subFresh !== null) {
            $maxStmt = $pdo->prepare('SELECT MAX(delivery_date) FROM subscription_delivery_days WHERE customer_subscription_id = ?');
            $maxStmt->execute([$subId]);
            $maxDate = (string) ($maxStmt->fetchColumn() ?: '');
            if ($maxDate !== '') {
                SubscriptionCreditScheduleService::touchCalendarEndDate($subId, $maxDate, $pdo);
            }
            $pdo->prepare('UPDATE customer_subscriptions SET status = ?, updated_at = NOW() WHERE id = ?')
                ->execute(['active', $subId]);
        }

        $pdo->prepare(
            'UPDATE subscription_pauses SET status = ?, resumed_at = ? WHERE id = ?'
        )->execute(['closed', $resumedAt->format('Y-m-d H:i:s'), (int) $pauseRow['id']]);

        SubscriptionAudit::log($subId, null, $actorType, $actorId, $automatic ? 'subscription_auto_resumed' : 'subscription_resumed', [
            'pause_start_date' => $pauseStart,
            'resume_on_date' => $resumeOn,
            'shift_days' => $shiftDays,
            'deliveries_remaining' => (int) ($subFresh['deliveries_remaining'] ?? 0),
        ]);

        SubscriptionCreditScheduleService::ensureScheduleCoversRemainingCredits($subId, $pdo);
    }

    /** @return array{ok: bool, message?: string} */
    private static function closePauseAndResume(int $subId, ?int $customerId, string $actorType, bool $automatic): array
    {
        try {
            Database::transaction(static function () use ($subId, $customerId, $actorType, $automatic): void {
                $pdo = Database::pdo();
                $stmt = $pdo->prepare(
                    "SELECT * FROM subscription_pauses WHERE customer_subscription_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1 FOR UPDATE"
                );
                $stmt->execute([$subId]);
                $pause = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$pause) {
                    throw new RuntimeException('Pause record not found.');
                }
                self::finishPauseResume($subId, $pause, $pdo, $customerId, $actorType, $automatic);
            });

            try {
                PushEventBridge::subscriptionResumed($subId);
            } catch (Throwable $pushEx) {
                error_log('SubscriptionLifecycle::resume push');
            }

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** @param array<string, mixed> $pauseRow */
    private static function pauseStartDateFromRow(array $pauseRow): string
    {
        if (!empty($pauseRow['pause_start_date'])) {
            return (string) $pauseRow['pause_start_date'];
        }
        $raw = (string) ($pauseRow['paused_at'] ?? '');

        return $raw !== '' ? substr($raw, 0, 10) : '';
    }

    /** @param array<string, mixed> $pauseRow */
    private static function resumeOnDateFromRow(array $pauseRow): string
    {
        if (!empty($pauseRow['resume_on_date'])) {
            return (string) $pauseRow['resume_on_date'];
        }

        return '';
    }

    private static function releasePauseWindowInventory(int $subId, string $pauseStart, string $resumeOn, PDO $pdo): void
    {
        $stmt = $pdo->prepare(
            "SELECT id FROM subscription_delivery_days
             WHERE customer_subscription_id = ? AND status = 'scheduled'
               AND delivery_date >= ? AND delivery_date < ?"
        );
        $stmt->execute([$subId, $pauseStart, $resumeOn]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $dayId) {
            SubscriptionInventoryReserveService::releaseDay((int) $dayId, $pdo);
        }
    }

    public static function countSkips(int $subscriptionId): int
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM subscription_skips WHERE customer_subscription_id = ?');
        $stmt->execute([$subscriptionId]);

        return (int) $stmt->fetchColumn();
    }

    private static function beforeSkipCutoff(string $deliveryDateYmd, int $skipCutoffHours): bool
    {
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $now = new DateTimeImmutable('now', $tz);
        $cutoff = SubscriptionCutoff::cutoffDateTime($deliveryDateYmd, $skipCutoffHours);

        return $now < $cutoff;
    }

    private static function shiftFutureScheduledDays(
        int $subId,
        string $pausedFromYmd,
        int $shiftDays,
        array $snapshot,
        PDO $pdo
    ): void {
        $stmt = $pdo->prepare(
            'SELECT id, delivery_date FROM subscription_delivery_days
             WHERE customer_subscription_id = ? AND status = ? AND delivery_date >= ?
             ORDER BY delivery_date ASC'
        );
        $stmt->execute([$subId, 'scheduled', $pausedFromYmd]);
        $days = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($days === []) {
            return;
        }
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $cutoffHours = SubscriptionCutoff::cutoffHoursFromSnapshot($snapshot);
        $subRow = CustomerSubscriptionRepository::findById($subId);
        $snapshot['_schedule_anchor_date'] = (string) (($subRow['start_date'] ?? null) ?: $pausedFromYmd);

        $maxStmt = $pdo->prepare('SELECT MAX(delivery_date) FROM subscription_delivery_days WHERE customer_subscription_id = ?');
        $maxStmt->execute([$subId]);
        $maxExisting = (string) ($maxStmt->fetchColumn() ?: $pausedFromYmd);
        $cursor = (new DateTimeImmutable($maxExisting, $tz))->modify('+' . max(1, $shiftDays) . ' days');

        $used = $pdo->prepare('SELECT id FROM subscription_delivery_days WHERE customer_subscription_id = ? AND delivery_date = ? LIMIT 1');
        foreach ($days as $d) {
            do {
                $candidate = $cursor->format('Y-m-d');
                $used->execute([$subId, $candidate]);
                $taken = $used->fetchColumn();
                if ($taken && (int) $taken !== (int) $d['id']) {
                    $cursor = $cursor->modify('+1 day');
                    continue;
                }
                if (!SubscriptionScheduleGenerator::isDeliveryDateOnFrequency(
                    $candidate,
                    (string) $snapshot['_schedule_anchor_date'],
                    (string) ($snapshot['frequency_type'] ?? 'daily'),
                    is_array($snapshot['frequency_config'] ?? null) ? $snapshot['frequency_config'] : null
                )) {
                    $cursor = $cursor->modify('+1 day');
                    continue;
                }
                break;
            } while (true);
            $newCutoff = SubscriptionCutoff::cutoffDateTime($candidate, $cutoffHours)->format('Y-m-d H:i:s');
            $pdo->prepare(
                'UPDATE subscription_delivery_days SET delivery_date = ?, selection_cutoff_at = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$candidate, $newCutoff, (int) $d['id']]);
            $cursor = $cursor->modify('+1 day');
        }
    }

    /**
     * Admin override with audit trail and customer notification.
     *
     * @param list<array{variant_id: int, qty: float}> $lines
     * @return array{ok: bool, message?: string}
     */
    public static function adminOverrideBasket(
        int $adminId,
        int $subscriptionId,
        int $dayId,
        array $lines,
        string $reason
    ): array {
        if (!AdminAuth::check() || $adminId !== AdminAuth::id()) {
            return ['ok' => false, 'message' => 'Unauthorized.'];
        }
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'message' => 'Reason is required.'];
        }

        $sub = CustomerSubscriptionRepository::findById($subscriptionId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'Subscription not found.'];
        }
        $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, $subscriptionId);
        if ($day === null) {
            return ['ok' => false, 'message' => 'Delivery day not found.'];
        }

        $beforeBasket = SubscriptionBasketRepository::basketByDayId($dayId);
        $beforeItems = $beforeBasket ? SubscriptionBasketRepository::basketItems((int) $beforeBasket['id']) : [];

        $result = SubscriptionBasketService::adminOverrideDayWithAudit(
            $adminId,
            $subscriptionId,
            $dayId,
            $lines,
            true,
            $reason,
            $beforeItems
        );
        if (!$result['ok']) {
            return $result;
        }

        CustomerNotificationService::notify(
            (int) $sub['customer_id'],
            'Subscription basket updated',
            'Our team updated your basket for delivery on ' . ($day['delivery_date'] ?? '') . '. Reason: ' . $reason,
            [
                'subscription_number' => (string) $sub['subscription_number'],
                'delivery_date' => (string) $day['delivery_date'],
                'admin_override' => true,
            ]
        );

        return ['ok' => true];
    }
}

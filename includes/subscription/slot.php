<?php

declare(strict_types=1);

final class SubscriptionSlotService
{
    private static float $releasedAt = 0.0;

    /** @var array<string, float|null> */
    private static array $distanceCache = [];

    public static function validatePreferredSlug(string $slug): ?string
    {
        if (!DeliveryConfig::slotsEnabled()) {
            return $slug === '' || $slug === 'auto' ? null : 'Delivery slots are not enabled.';
        }
        if ($slug === '' || $slug === 'auto') {
            return 'Choose a delivery slot.';
        }
        if (self::activeRow($slug) === null) {
            return 'Invalid delivery slot.';
        }

        return null;
    }

    /** @return array<string, mixed>|null active delivery_slots row, regardless of weekday or date */
    public static function activeRow(string $slug): ?array
    {
        if (!Install::isSchemaReady() || $slug === '') {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT * FROM delivery_slots WHERE slug = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$slug]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Actual delivery dates of a plan as activation will generate them for a start date (default: tomorrow).
     *
     * @param array<string, mixed> $planRow
     * @return list<string> Y-m-d
     */
    public static function scheduleDates(array $planRow, ?string $startYmd = null): array
    {
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $start = $startYmd !== null && $startYmd !== ''
            ? $startYmd
            : (new DateTimeImmutable('now', $tz))->modify('+1 day')->format('Y-m-d');
        $gen = SubscriptionScheduleGenerator::generateDeliveryDates($planRow, $start);

        return $gen['ok'] ? array_values($gen['dates'] ?? []) : [];
    }

    /**
     * Booked units per date for one slot in a single pass: paid orders + live checkout holds
     * (same rules as DeliverySlotReservationService::usedUnits), deliveries already planned by active
     * subscriptions, and recent unpaid subscription purchases (held while payment is pending).
     * Read-only; the caller releases expired holds once beforehand.
     *
     * @param list<string> $dates
     * @return array<string, int>
     */
    private static function usedByDate(PDO $pdo, array $slotRow, array $dates): array
    {
        $slotId = (int) $slotRow['id'];
        $used = array_fill_keys($dates, 0);
        if ($dates === []) {
            return $used;
        }
        $in = implode(',', array_fill(0, count($dates), '?'));
        $queries = [
            ['SELECT o.delivery_date AS d, COUNT(*) AS c FROM orders o WHERE o.delivery_slot_id = ? AND o.delivery_date IN (' . $in . ') AND '
                . DeliverySlotReservationService::paidOrderConsumesCapacitySql('o') . ' GROUP BY o.delivery_date', array_merge([$slotId], $dates)],
            ["SELECT delivery_date AS d, COUNT(*) AS c FROM subscription_delivery_days WHERE preferred_delivery_slot_id = ? AND delivery_date IN ($in)
              AND status = 'scheduled' AND generated_order_id IS NULL GROUP BY delivery_date", array_merge([$slotId], $dates)],
        ];
        if (DeliverySlotReservationService::tableReady()) {
            $queries[] = ["SELECT delivery_date AS d, COUNT(*) AS c FROM delivery_slot_reservations WHERE delivery_slot_id = ? AND status = ?
              AND expires_at > NOW() AND delivery_date IN ($in) GROUP BY delivery_date", array_merge([$slotId, DeliverySlotReservationService::STATUS_HELD], $dates)];
        }
        foreach ($queries as [$sql, $params]) {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $used[(string) $r['d']] += (int) $r['c'];
            }
        }
        $st = $pdo->prepare(
            "SELECT plan_snapshot_json FROM customer_subscriptions
             WHERE status = 'pending_payment' AND preferred_delivery_slot_slug = ?
             AND created_at > DATE_SUB(NOW(), INTERVAL " . (int) DeliverySlotReservationService::DEFAULT_HOLD_MINUTES . ' MINUTE)'
        );
        $st->execute([(string) $slotRow['slug']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $snap = json_decode((string) $json, true);
            foreach ((array) ($snap['checkout_context']['schedule_dates'] ?? []) as $d) {
                if (isset($used[(string) $d])) {
                    $used[(string) $d]++;
                }
            }
        }

        return $used;
    }

    /** Friendly name for a recurring slot: admin label, or a time-of-day name when the label is a relative day word. */
    public static function displayName(array $row): string
    {
        $label = trim((string) ($row['label'] ?? ''));
        if ($label !== '' && !preg_match('/\b(today|tomorrow|same[ -]?day|next[ -]?day)\b/i', $label)) {
            return $label;
        }
        $h = (int) substr((string) ($row['start_time'] ?? '00'), 0, 2);

        return $h < 12 ? 'Morning' : ($h < 17 ? 'Afternoon' : ($h < 21 ? 'Evening' : 'Night'));
    }

    /**
     * Reason a recurring slot cannot serve the whole schedule, or null when it can.
     *
     * @param array<string, mixed> $row
     * @param list<string> $dates
     * @param array<string, mixed> $ctx ['distance_km' => ?float, 'provider_error' => ?string]
     * @return array{reason: ?string, min_remaining: int}
     */
    private static function evaluate(PDO $pdo, array $row, array $dates, array $ctx): array
    {
        $min = (int) ($row['capacity'] ?? 0);
        if ($dates === []) {
            return ['reason' => 'Your delivery schedule could not be calculated.', 'min_remaining' => 0];
        }
        $max = $row['max_distance_km'] ?? null;
        if ($max !== null && $max !== '' && ($ctx['distance_km'] ?? null) !== null && (float) $ctx['distance_km'] > (float) $max) {
            return ['reason' => 'Not available for your delivery area.', 'min_remaining' => 0];
        }
        $bad = [];
        foreach ($dates as $d) {
            if (!DeliverySlotService::isWeekdayAllowed($row, $d)) {
                $bad[(new DateTimeImmutable($d))->format('N')] = (new DateTimeImmutable($d))->format('l') . 's';
            }
        }
        if ($bad !== []) {
            ksort($bad);

            return ['reason' => 'Not offered on ' . implode(', ', $bad) . ', which are part of this plan.', 'min_remaining' => 0];
        }
        if (!DeliverySlotService::isBeforeCutoff($row, $ctx['now'] ?? DeliveryConfig::now(), $dates[0])) {
            return ['reason' => 'Too late to start with this time window on ' . (new DateTimeImmutable($dates[0]))->format('D, j M') . '.', 'min_remaining' => 0];
        }
        $usedBy = self::usedByDate($pdo, $row, $dates);
        foreach ($dates as $d) {
            $remaining = (int) ($row['capacity'] ?? 0) - ($usedBy[$d] ?? 0);
            $min = min($min, $remaining);
            if ($remaining <= 0) {
                return ['reason' => 'Fully booked on ' . (new DateTimeImmutable($d))->format('D, j M') . '.', 'min_remaining' => 0];
            }
        }
        if (!empty($ctx['provider_error'])) {
            return ['reason' => (string) $ctx['provider_error'], 'min_remaining' => 0];
        }

        return ['reason' => null, 'min_remaining' => $min];
    }

    /** Only slots restricted to non-manual providers, or stores using road providers, can fail the provider rule. */
    private static function providerCheckNeeded(array $row): bool
    {
        $allowed = json_decode((string) ($row['allowed_provider_slugs_json'] ?? ''), true);
        $manualOnly = !is_array($allowed) || $allowed === [] || $allowed === ['manual'];
        $store = DeliveryConfig::store();

        return !$manualOnly || ((string) ($store['default_distance_mode'] ?? 'haversine') === 'road' && (string) ($store['road_distance_provider'] ?? 'none') !== 'none');
    }

    /**
     * Recurring time windows for a plan schedule. Admin slot records that share the same start and end time are
     * one window: the customer sees a single card, backed by the first applicable record.
     *
     * @param array<string, mixed> $planRow
     * @param array<string, mixed> $address
     * @param list<string> $dates actual schedule dates (see scheduleDates())
     * @return list<array<string, mixed>>
     */
    public static function optionsForPlan(array $planRow, array $address, array $dates, ?DateTimeImmutable $now = null, bool $stopAtFirstAvailable = false): array
    {
        if (!DeliveryConfig::slotsEnabled() || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        if (microtime(true) - self::$releasedAt > 2.0) {
            DeliverySlotReservationService::releaseExpiredHolds($pdo);
            self::$releasedAt = microtime(true);
        }
        $zoneKey = (string) ($address['id'] ?? '') . '|' . (string) ($address['latitude'] ?? '') . '|' . (string) ($address['longitude'] ?? '') . '|' . (string) ($address['pincode'] ?? '');
        if (!array_key_exists($zoneKey, self::$distanceCache)) {
            $zone = DeliveryQuoteService::quoteForCheckout($address, [], 'auto');
            self::$distanceCache[$zoneKey] = !empty($zone['ok']) && isset($zone['distance_km']) ? (float) $zone['distance_km'] : null;
        }
        $distance = self::$distanceCache[$zoneKey];
        $providerCache = [];
        $groups = [];
        $rows = $pdo->query('SELECT * FROM delivery_slots WHERE is_active = 1 ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $ctx = ['distance_km' => $distance, 'now' => $now];
            if ($dates !== [] && self::providerCheckNeeded($row)) {
                $sig = (string) ($row['allowed_provider_slugs_json'] ?? '');
                if (!array_key_exists($sig, $providerCache)) {
                    $q = DeliveryQuoteService::quoteForCheckout($address, [], (string) $row['slug'], null, null, null, $dates[0]);
                    $providerCache[$sig] = empty($q['ok']) && (string) ($q['failure_code'] ?? '') === 'provider_unavailable'
                        ? (string) ($q['message'] ?? 'Not available for your address.') : null;
                }
                $ctx['provider_error'] = $providerCache[$sig];
            }
            $ev = self::evaluate($pdo, $row, $dates, $ctx);
            $key = substr((string) $row['start_time'], 0, 5) . '-' . substr((string) $row['end_time'], 0, 5);
            $opt = [
                'id' => (int) $row['id'],
                'slug' => (string) $row['slug'],
                'members' => [(string) $row['slug']],
                'name' => self::displayName($row),
                'time_range' => DeliverySlotDisplay::formatWindowRange((string) ($row['start_time'] ?? ''), (string) ($row['end_time'] ?? '')) ?? (string) ($row['window_label'] ?? ''),
                'available' => $ev['reason'] === null,
                'reason' => $ev['reason'],
                'limited' => $ev['reason'] === null && $ev['min_remaining'] <= 5,
            ];
            if ($stopAtFirstAvailable && $opt['available']) {
                return [$opt];
            }
            if (!isset($groups[$key])) {
                $groups[$key] = $opt;
            } else {
                $groups[$key]['members'][] = $opt['slug'];
                if (!$groups[$key]['available'] && $opt['available']) {
                    $opt['members'] = $groups[$key]['members'];
                    $groups[$key] = $opt;
                }
            }
        }

        return array_values($groups);
    }

    /**
     * Server-side validation of the chosen recurring window against the real schedule. Never substitutes a
     * different time window; only a duplicate record of the same window may back the choice.
     *
     * @param array<string, mixed> $planRow
     * @param array<string, mixed> $address
     * @param list<string> $dates
     * @return array{ok: bool, message?: string, option?: array<string, mixed>}
     */
    public static function validateSelection(array $planRow, array $address, string $slug, array $dates): array
    {
        if (!DeliveryConfig::slotsEnabled()) {
            return ['ok' => true];
        }
        $err = self::validatePreferredSlug(trim($slug));
        if ($err !== null) {
            return ['ok' => false, 'message' => $slug === '' || $slug === 'auto' ? 'Choose your preferred delivery time.' : $err];
        }
        foreach (self::optionsForPlan($planRow, $address, $dates) as $opt) {
            if (in_array($slug, $opt['members'], true)) {
                return $opt['available']
                    ? ['ok' => true, 'option' => $opt]
                    : ['ok' => false, 'message' => $opt['name'] . ' (' . $opt['time_range'] . '): ' . $opt['reason']];
            }
        }

        return ['ok' => false, 'message' => 'Invalid delivery slot.'];
    }

    /**
     * Resolve preferred slot for a subscription delivery date (Stage 8 capacity rules).
     *
     * @return array{ok: bool, slot?: array<string, mixed>, unavailable?: bool, message?: string}
     */
    public static function resolveForDay(array $dayRow, string $deliveryDate): array
    {
        if (!DeliveryConfig::slotsEnabled()) {
            return ['ok' => true, 'slot' => ['slug' => 'auto', 'id' => null, 'delivery_date' => $deliveryDate]];
        }
        $slug = (string) ($dayRow['preferred_delivery_slot_slug'] ?? '');
        if ($slug === '') {
            $slug = (string) ($dayRow['subscription_preferred_slug'] ?? '');
        }
        if ($slug === '') {
            $fallback = DeliverySlotService::firstBookableForDate($deliveryDate);

            return $fallback !== null
                ? ['ok' => true, 'slot' => $fallback]
                : ['ok' => false, 'message' => 'No bookable slot.'];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT * FROM delivery_slots WHERE slug = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$slug]);
        $slotRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$slotRow) {
            return ['ok' => false, 'unavailable' => true, 'message' => 'Preferred slot no longer exists.'];
        }
        $err = DeliverySlotService::assertBookable($slotRow, $deliveryDate);
        if ($err !== null) {
            return ['ok' => false, 'unavailable' => true, 'message' => $err];
        }

        return [
            'ok' => true,
            'slot' => [
                'id' => (int) $slotRow['id'],
                'slug' => (string) $slotRow['slug'],
                'label' => (string) $slotRow['label'],
                'window' => DeliverySlotDisplay::formatWindowRange(
                    (string) ($slotRow['start_time'] ?? ''),
                    (string) ($slotRow['end_time'] ?? '')
                ) ?? (string) $slotRow['window_label'],
                'delivery_date' => $deliveryDate,
                'row' => $slotRow,
            ],
        ];
    }

    public static function applyPreferredToDay(int $dayId, string $slug, int $customerId): array
    {
        $err = self::validatePreferredSlug($slug);
        if ($err !== null) {
            return ['ok' => false, 'message' => $err];
        }
        try {
            return Database::transaction(static function () use ($dayId, $slug, $customerId): array {
                $pdo = Database::pdo();
                $stmt = $pdo->prepare(
                    'SELECT d.*, cs.customer_id, cs.preferred_delivery_slot_slug AS sub_slug, cs.plan_snapshot_json
                     FROM subscription_delivery_days d
                     INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
                     WHERE d.id = ? FOR UPDATE'
                );
                $stmt->execute([$dayId]);
                $day = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$day || (int) $day['customer_id'] !== $customerId) {
                    return ['ok' => false, 'message' => 'Day not found.'];
                }
                if ((string) $day['basket_status'] === 'confirmed' && SubscriptionCutoff::isLocked($day)) {
                    return ['ok' => false, 'message' => 'Cutoff passed — slot cannot be changed.'];
                }
                if (!empty($day['generated_order_id'])) {
                    return ['ok' => false, 'message' => 'Order already generated for this day.'];
                }
                $slotRow = self::activeRow($slug);
                if ($slotRow === null) {
                    return ['ok' => false, 'message' => 'Invalid delivery slot.'];
                }
                $bookErr = DeliverySlotService::assertBookable($slotRow, (string) $day['delivery_date']);
                if ($bookErr !== null) {
                    return ['ok' => false, 'message' => $bookErr];
                }
                $slotId = (int) $slotRow['id'];
                $snapshot = json_encode([
                    'slug' => $slug,
                    'slot_id' => $slotId,
                    'set_at' => date('c'),
                ], JSON_UNESCAPED_UNICODE);
                $pdo->prepare(
                    'UPDATE subscription_delivery_days SET preferred_delivery_slot_slug = ?, preferred_delivery_slot_id = ?,
                     slot_snapshot_json = ?, updated_at = NOW() WHERE id = ?'
                )->execute([$slug, $slotId, $snapshot, $dayId]);

                return ['ok' => true];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not save slot.'];
        }
    }

    /** Whether the recurring window can still serve a same-day first delivery (weekday, cutoff and prep time). */
    public static function firstDayStillBookable(string $slug, string $dateYmd): bool
    {
        $row = self::activeRow($slug);

        return $row !== null
            && DeliverySlotService::isWeekdayAllowed($row, $dateYmd)
            && DeliverySlotService::isBeforeCutoff($row, DeliveryConfig::now(), $dateYmd);
    }

    public static function stampDaysFromSubscription(int $subId, string $slug): void
    {
        if ($slug === '' || !Install::isSchemaReady()) {
            return;
        }
        Install::ensureConnection();
        $slotRow = self::activeRow($slug);
        $slotId = $slotRow !== null ? (int) $slotRow['id'] : null;
        $snapshot = json_encode(['slug' => $slug, 'slot_id' => $slotId, 'source' => 'subscription_checkout'], JSON_UNESCAPED_UNICODE);
        Database::pdo()->prepare(
            'UPDATE subscription_delivery_days SET preferred_delivery_slot_slug = ?, preferred_delivery_slot_id = ?,
             slot_snapshot_json = ? WHERE customer_subscription_id = ? AND generated_order_id IS NULL'
        )->execute([$slug, $slotId, $snapshot, $subId]);
    }
}

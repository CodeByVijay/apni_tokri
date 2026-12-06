<?php

declare(strict_types=1);

/**
 * Subscription start-date eligibility and server-side schedule generation (presentation of existing
 * schedule generator; no pricing or billing logic).
 */
final class SubscriptionStartDateService
{
    public const DEFAULT_WINDOW_DAYS = 7;

    /** Latest selectable start, in days from today. Configurable through the existing settings store. */
    public static function windowDays(): int
    {
        $v = (int) (AppSettings::get('subscription.start_window_days', (string) self::DEFAULT_WINDOW_DAYS) ?? self::DEFAULT_WINDOW_DAYS);

        return max(1, min(60, $v > 0 ? $v : self::DEFAULT_WINDOW_DAYS));
    }

    private static function now(?DateTimeImmutable $now): DateTimeImmutable
    {
        return $now ?? new DateTimeImmutable('now', new DateTimeZone(SubscriptionScheduleGenerator::TZ));
    }

    /**
     * Every day from today to today + window, with eligibility. Today is listed only when it is eligible.
     * A start date is eligible when it is itself a delivery day of the plan (first generated date), the
     * schedule fits the plan, and (with slots on) at least one recurring time window can serve it.
     *
     * @param array<string, mixed> $planRow
     * @param array<string, mixed> $address
     * @return list<array<string, mixed>>
     */
    public static function candidates(array $planRow, array $address, ?DateTimeImmutable $now = null): array
    {
        $now = self::now($now);
        $out = [];
        $slotsOn = DeliveryConfig::slotsEnabled();
        for ($i = 0; $i <= self::windowDays(); $i++) {
            $d = $now->modify('+' . $i . ' days');
            $ymd = $d->format('Y-m-d');
            $dates = SubscriptionSlotService::scheduleDates($planRow, $ymd);
            $reason = null;
            if ($dates === []) {
                $reason = 'This start date does not fit the plan.';
            } elseif ($dates[0] !== $ymd) {
                $reason = 'No delivery on ' . $d->format('l') . 's for this plan.';
            } elseif ($slotsOn) {
                $any = false;
                foreach (SubscriptionSlotService::optionsForPlan($planRow, $address, $dates, $now, true) as $opt) {
                    if ($opt['available']) {
                        $any = true;
                        break;
                    }
                }
                if (!$any) {
                    $reason = 'No delivery time is available when starting this day.';
                }
            } elseif ($i === 0) {
                $reason = 'Same-day start is not available.';
            }
            if ($i === 0 && $reason !== null) {
                continue;
            }
            $out[] = [
                'ymd' => $ymd,
                'weekday' => $d->format('D'),
                'day' => $d->format('j M'),
                'eligible' => $reason === null,
                'reason' => $reason,
                'first' => $dates[0] ?? null,
                'final' => $dates !== [] ? $dates[count($dates) - 1] : null,
            ];
        }

        return $out;
    }

    public static function earliest(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if ($c['eligible']) {
                return (string) $c['ymd'];
            }
        }

        return null;
    }

    /**
     * Validate a client-submitted start date and generate the schedule on the server.
     *
     * @param array<string, mixed> $planRow
     * @param array<string, mixed> $address
     * @return array{ok: bool, message?: string, start?: string, dates?: list<string>}
     */
    public static function resolve(array $planRow, array $address, string $startYmd, ?DateTimeImmutable $now = null): array
    {
        $startYmd = trim($startYmd);
        $now = self::now($now);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $startYmd, new DateTimeZone(SubscriptionScheduleGenerator::TZ));
        if ($dt === false || $dt->format('Y-m-d') !== $startYmd) {
            return ['ok' => false, 'message' => 'Choose a valid start date.'];
        }
        $today = $now->format('Y-m-d');
        if ($startYmd < $today) {
            return ['ok' => false, 'message' => 'That start date has already passed. Choose another date.'];
        }
        if ($startYmd > $now->modify('+' . self::windowDays() . ' days')->format('Y-m-d')) {
            return ['ok' => false, 'message' => 'You can start within the next ' . self::windowDays() . ' days.'];
        }
        foreach (self::candidates($planRow, $address, $now) as $c) {
            if ($c['ymd'] === $startYmd) {
                if (!$c['eligible']) {
                    return ['ok' => false, 'message' => (string) $c['reason']];
                }

                return ['ok' => true, 'start' => $startYmd, 'dates' => SubscriptionSlotService::scheduleDates($planRow, $startYmd)];
            }
        }

        return ['ok' => false, 'message' => 'Same-day start is not available.'];
    }
}

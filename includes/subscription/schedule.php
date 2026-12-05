<?php

declare(strict_types=1);

final class SubscriptionScheduleGenerator
{
    public const TZ = 'Asia/Kolkata';

    /**
     * @param array<string, mixed> $plan
     * @return array{ok: bool, dates?: list<string>, message?: string}
     */
    public static function generateDeliveryDates(array $plan, string $startDateYmd): array
    {
        $calendarDays = (int) ($plan['calendar_duration_days'] ?? 0);
        $deliveryCount = (int) ($plan['delivery_count'] ?? 0);
        if ($calendarDays < 1 || $deliveryCount < 1) {
            return ['ok' => false, 'message' => 'Calendar duration and delivery count must be at least 1.'];
        }

        $start = DateTimeImmutable::createFromFormat('Y-m-d', $startDateYmd, new DateTimeZone(self::TZ));
        if (!$start) {
            return ['ok' => false, 'message' => 'Invalid start date.'];
        }
        $windowEnd = $start->modify('+' . ($calendarDays - 1) . ' days');

        $frequency = (string) ($plan['frequency_type'] ?? 'daily');
        $config = is_array($plan['frequency_config'] ?? null)
            ? $plan['frequency_config']
            : self::decodeJson($plan['frequency_config'] ?? null);

        $candidates = self::candidateDates($start, $windowEnd, $frequency, $config);
        if (count($candidates) < $deliveryCount) {
            return [
                'ok' => false,
                'message' => 'Frequency cannot fit ' . $deliveryCount . ' deliveries within ' . $calendarDays . ' calendar days.',
            ];
        }

        $dates = array_slice($candidates, 0, $deliveryCount);

        return ['ok' => true, 'dates' => $dates];
    }

    /**
     * Customer- and admin-facing label for plan frequency.
     *
     * @param array<string, mixed>|null $config
     */
    public static function frequencyDisplayLabel(string $frequency, ?array $config): string
    {
        $config = $config ?? [];
        if ($frequency === 'alternate') {
            return 'Every alternate day';
        }
        if ($frequency === 'weekdays') {
            $allowed = array_map('intval', (array) ($config['weekdays'] ?? [1, 2, 3, 4, 5, 6]));
            sort($allowed);
            $names = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
            $picked = [];
            foreach ($allowed as $dow) {
                if ($dow >= 1 && $dow <= 7) {
                    $picked[] = $names[$dow - 1];
                }
            }

            return $picked !== [] ? implode(', ', $picked) : 'Selected weekdays';
        }
        if ($frequency === 'custom_interval') {
            $n = max(1, (int) ($config['interval_days'] ?? 1));
            if ($n === 1) {
                return 'Daily';
            }
            if ($n === 2) {
                return 'Every alternate day';
            }

            return 'Every ' . $n . ' days';
        }

        return 'Daily';
    }

    public static function formatSampleDate(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $ymd, new DateTimeZone(self::TZ));
        if (!$dt) {
            return $ymd;
        }

        return $dt->format('j M Y');
    }

    /**
     * Minimum plan validity (calendar days) required to schedule all deliveries from a start date.
     *
     * @param array<string, mixed> $plan
     */
    public static function minimumCalendarDaysForDeliveries(array $plan): int
    {
        $deliveryCount = max(1, (int) ($plan['delivery_count'] ?? 1));
        $frequency = (string) ($plan['frequency_type'] ?? 'daily');
        $config = is_array($plan['frequency_config'] ?? null)
            ? $plan['frequency_config']
            : self::decodeJson($plan['frequency_config'] ?? null);

        if ($frequency === 'daily') {
            return $deliveryCount;
        }
        if ($frequency === 'alternate') {
            return ($deliveryCount - 1) * 2 + 1;
        }
        if ($frequency === 'custom_interval') {
            $n = max(1, (int) ($config['interval_days'] ?? 1));

            return ($deliveryCount - 1) * $n + 1;
        }
        if ($frequency === 'weekdays') {
            $probe = $plan;
            $sampleStart = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->modify('+1 day')->format('Y-m-d');
            for ($cal = 1; $cal <= 3660; $cal++) {
                $probe['calendar_duration_days'] = $cal;
                $gen = self::generateDeliveryDates($probe, $sampleStart);
                if ($gen['ok']) {
                    return $cal;
                }
            }
        }

        return max(1, (int) ($plan['calendar_duration_days'] ?? 1));
    }

    /**
     * @param array<string, mixed> $post Admin plan form fields
     * @return array{ok: bool, preview?: array<string, mixed>}
     */
    public static function adminPreviewFromForm(array $post, ?int $planId = null): array
    {
        $merged = array_merge($post, ['id' => max(0, (int) ($planId ?? 0))]);
        $normalized = SubscriptionPlanValidator::normalizeInput($merged);
        $sampleStart = trim((string) ($post['sample_start'] ?? ''));
        if ($sampleStart === ''
            || !DateTimeImmutable::createFromFormat('Y-m-d', $sampleStart, new DateTimeZone(self::TZ))) {
            $sampleStart = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->modify('+1 day')->format('Y-m-d');
        }

        return ['ok' => true, 'preview' => self::buildAdminPreview($normalized, $sampleStart)];
    }

    /**
     * @param array<string, mixed> $plan Normalized plan row
     * @return array<string, mixed>
     */
    public static function buildAdminPreview(array $plan, string $sampleStartYmd): array
    {
        $deliveryCount = max(1, (int) ($plan['delivery_count'] ?? 1));
        $calendarDays = max(1, (int) ($plan['calendar_duration_days'] ?? 1));
        $frequency = (string) ($plan['frequency_type'] ?? 'daily');
        $config = is_array($plan['frequency_config'] ?? null) ? $plan['frequency_config'] : [];
        $frequencyLabel = self::frequencyDisplayLabel($frequency, $config);
        $recommendedCalendarDays = self::minimumCalendarDaysForDeliveries($plan);

        $tz = new DateTimeZone(self::TZ);
        $start = DateTimeImmutable::createFromFormat('Y-m-d', $sampleStartYmd, $tz);
        if (!$start) {
            return [
                'sample_start' => $sampleStartYmd,
                'frequency_label' => $frequencyLabel,
                'delivery_count' => $deliveryCount,
                'dates' => [],
                'schedule_ok' => false,
                'warning' => 'Invalid sample start date.',
                'recommended_calendar_days' => $recommendedCalendarDays,
                'schedule_duration_days' => null,
                'candidates_in_window' => 0,
            ];
        }
        $windowEnd = $start->modify('+' . ($calendarDays - 1) . ' days');
        $candidates = self::candidateDates($start, $windowEnd, $frequency, $config);
        $dates = array_slice($candidates, 0, $deliveryCount);
        $scheduleOk = count($candidates) >= $deliveryCount;

        $warning = null;
        if (!$scheduleOk) {
            $warning = 'This frequency can fit about ' . count($candidates) . ' deliveries in '
                . $calendarDays . ' validity days, but the plan asks for ' . $deliveryCount . '.';
            if ($recommendedCalendarDays > $calendarDays) {
                $warning .= ' Increase plan validity to at least ' . $recommendedCalendarDays . ' days.';
            }
        }

        $scheduleDuration = null;
        if ($dates !== []) {
            $first = DateTimeImmutable::createFromFormat('Y-m-d', $dates[0], $tz);
            $last = DateTimeImmutable::createFromFormat('Y-m-d', $dates[array_key_last($dates)], $tz);
            if ($first && $last) {
                $scheduleDuration = (int) $first->diff($last)->days + 1;
            }
        }

        $formatted = [];
        foreach ($dates as $ymd) {
            $formatted[] = ['ymd' => $ymd, 'label' => self::formatSampleDate($ymd)];
        }

        return [
            'sample_start' => $sampleStartYmd,
            'sample_start_label' => self::formatSampleDate($sampleStartYmd),
            'sample_end_label' => $dates !== [] ? self::formatSampleDate($dates[array_key_last($dates)]) : null,
            'frequency_label' => $frequencyLabel,
            'delivery_count' => $deliveryCount,
            'calendar_duration_days' => $calendarDays,
            'dates' => $formatted,
            'schedule_ok' => $scheduleOk,
            'warning' => $warning,
            'recommended_calendar_days' => $recommendedCalendarDays,
            'schedule_duration_days' => $scheduleDuration,
            'candidates_in_window' => count($candidates),
        ];
    }

    /**
     * Next delivery date on plan frequency after $afterYmd, ignoring calendar window limits.
     *
     * @param array<string, mixed> $plan
     * @param list<string> $excludeYmd
     */
    public static function nextDeliveryDateAfter(array $plan, string $afterYmd, array $excludeYmd = []): ?string
    {
        $tz = new DateTimeZone(self::TZ);
        $cursor = DateTimeImmutable::createFromFormat('Y-m-d', $afterYmd, $tz);
        if (!$cursor) {
            return null;
        }
        $exclude = array_flip($excludeYmd);
        $frequency = (string) ($plan['frequency_type'] ?? 'daily');
        $config = is_array($plan['frequency_config'] ?? null)
            ? $plan['frequency_config']
            : self::decodeJson($plan['frequency_config'] ?? null);
        $planStart = (string) ($plan['_schedule_anchor_date'] ?? $afterYmd);
        $maxSteps = 800;
        for ($i = 0; $i < $maxSteps; $i++) {
            $ymd = $cursor->format('Y-m-d');
            if (self::isDeliveryDateOnFrequency($ymd, $planStart, $frequency, $config) && !isset($exclude[$ymd])) {
                return $ymd;
            }
            $cursor = $cursor->modify('+1 day');
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $config
     */
    public static function isDeliveryDateOnFrequency(
        string $dateYmd,
        string $planStartYmd,
        string $frequency,
        ?array $config
    ): bool {
        $tz = new DateTimeZone(self::TZ);
        $date = DateTimeImmutable::createFromFormat('Y-m-d', $dateYmd, $tz);
        $start = DateTimeImmutable::createFromFormat('Y-m-d', $planStartYmd, $tz);
        if (!$date || !$start || $date < $start) {
            return false;
        }
        if ($frequency === 'daily') {
            return true;
        }
        if ($frequency === 'alternate') {
            $days = (int) $start->diff($date)->days;

            return $days % 2 === 0;
        }
        if ($frequency === 'weekdays') {
            $allowed = array_map('intval', (array) ($config['weekdays'] ?? [1, 2, 3, 4, 5, 6, 7]));
            $dow = (int) $date->format('N');

            return in_array($dow, $allowed, true);
        }
        if ($frequency === 'custom_interval') {
            $n = max(1, (int) ($config['interval_days'] ?? 1));
            $days = (int) $start->diff($date)->days;

            return $days % $n === 0;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{ok: bool, errors?: list<string>}
     */
    public static function validatePlanSchedule(array $plan): array
    {
        $errors = [];
        $calendarDays = (int) ($plan['calendar_duration_days'] ?? 0);
        $deliveryCount = (int) ($plan['delivery_count'] ?? 0);
        if ($calendarDays < 1) {
            $errors[] = 'Calendar duration must be at least 1 day.';
        }
        if ($deliveryCount < 1) {
            $errors[] = 'Delivery count must be at least 1.';
        }
        $freq = (string) ($plan['frequency_type'] ?? '');
        if (!in_array($freq, ['daily', 'alternate', 'weekdays', 'custom_interval'], true)) {
            $errors[] = 'Invalid frequency type.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $sampleStart = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->modify('+1 day')->format('Y-m-d');
        $gen = self::generateDeliveryDates($plan, $sampleStart);
        if (!$gen['ok']) {
            $errors[] = $gen['message'] ?? 'Schedule generation failed.';

            return ['ok' => false, 'errors' => $errors];
        }
        if (count($gen['dates'] ?? []) !== $deliveryCount) {
            $errors[] = 'Generated schedule count does not match delivery count.';

            return ['ok' => false, 'errors' => $errors];
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed>|null $config
     * @return list<string> Y-m-d
     */
    private static function candidateDates(
        DateTimeImmutable $start,
        DateTimeImmutable $windowEnd,
        string $frequency,
        ?array $config
    ): array {
        $out = [];
        $current = $start;
        if ($frequency === 'daily') {
            while ($current <= $windowEnd) {
                $out[] = $current->format('Y-m-d');
                $current = $current->modify('+1 day');
            }

            return $out;
        }
        if ($frequency === 'alternate') {
            while ($current <= $windowEnd) {
                $out[] = $current->format('Y-m-d');
                $current = $current->modify('+2 days');
            }

            return $out;
        }
        if ($frequency === 'weekdays') {
            $allowed = array_map('intval', (array) ($config['weekdays'] ?? [1, 2, 3, 4, 5, 6, 7]));
            while ($current <= $windowEnd) {
                $dow = (int) $current->format('N');
                if (in_array($dow, $allowed, true)) {
                    $out[] = $current->format('Y-m-d');
                }
                $current = $current->modify('+1 day');
            }

            return $out;
        }
        if ($frequency === 'custom_interval') {
            $n = max(1, (int) ($config['interval_days'] ?? 1));
            while ($current <= $windowEnd) {
                $out[] = $current->format('Y-m-d');
                $current = $current->modify('+' . $n . ' days');
            }

            return $out;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function decodeJson($raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $d = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($d) ? $d : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

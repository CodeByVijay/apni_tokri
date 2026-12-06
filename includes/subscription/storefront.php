<?php

declare(strict_types=1);

/**
 * Customer-facing presentation data for subscription plan cards and the plan page.
 * Presentation only: every amount comes from existing plan data and
 * SubscriptionDeliveryPolicyService::buildCheckoutPricing(); no billing logic lives here.
 */
final class SubscriptionStorefrontService
{
    public static function slugFor(array $plan): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', (string) ($plan['name'] ?? '')), '-'));
        $slug = trim(substr($slug, 0, 60), '-');

        return ($slug !== '' ? $slug . '-' : 'plan-') . (int) ($plan['id'] ?? 0);
    }

    public static function planIdFromSlug(string $slug): int
    {
        return preg_match('/(?:^|-)(\d+)$/', $slug, $m) ? (int) $m[1] : 0;
    }

    public static function planUrl(array $plan): string
    {
        return url_base() . '/subscriptions/' . rawurlencode(self::slugFor($plan));
    }

    /**
     * Published plans, enriched for storefront display.
     *
     * @return list<array<string, mixed>>
     */
    public static function publishedPlans(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        $rows = SubscriptionPlanRepository::activeForStorefront();
        $plans = [];
        foreach ($rows as $row) {
            $detail = SubscriptionCheckoutService::storefrontPlanDetail($row);
            if ($detail !== null) {
                $plans[] = self::enrich($detail, $row);
            }
        }

        return self::annotateCollection($plans);
    }

    /**
     * One published plan by id, with the rest of the published plans for comparison.
     *
     * @return array{plan: array<string, mixed>, plans: list<array<string, mixed>>}|null
     */
    public static function publishedPlanWithPeers(int $planId): ?array
    {
        if ($planId <= 0) {
            return null;
        }
        foreach (self::publishedPlans() as $plan) {
            if ((int) $plan['id'] === $planId) {
                return ['plan' => $plan, 'plans' => self::publishedPlans()];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $card from storefrontPlanDetail()
     * @param array<string, mixed> $row  subscription_plans row
     * @return array<string, mixed>
     */
    private static function enrich(array $card, array $row): array
    {
        $price = (float) $card['price'];
        $count = max(1, (int) $card['delivery_count']);
        $gross = (float) $card['gross_daily_allowance_inr'];
        $net = (float) $card['daily_allowance_inr'];
        $mode = (string) $card['delivery_policy_mode'];
        $perCharge = $card['delivery_charge_per_delivery'];
        $zone = !empty($card['delivery_charge_is_zone_based']);
        $fmt = static fn (float $v): string => catalogue_format_price($v);

        $card['slug'] = self::slugFor($card);
        $card['url'] = self::planUrl($card);
        $card['price_per_delivery'] = round($price / $count, 2);

        $pricing = null;
        if ($mode === SubscriptionDeliveryPolicyService::MODE_INCLUDED || !$zone) {
            $built = SubscriptionDeliveryPolicyService::buildCheckoutPricing($row, []);
            $pricing = !empty($built['ok']) ? (array) $built['pricing'] : null;
        }
        $card['pricing'] = $pricing;
        $card['payable_now'] = $pricing !== null ? (float) $pricing['total_payable_inr'] : null;
        $card['delivery_total_upfront'] = ($pricing !== null && $mode === SubscriptionDeliveryPolicyService::MODE_UPFRONT)
            ? (float) $pricing['delivery_charges_total_inr'] : 0.0;

        $deductZone = $mode === SubscriptionDeliveryPolicyService::MODE_DEDUCT && $zone;
        $card['allowance_per_basket'] = $deductZone ? $gross : $net;
        $allowance = $card['allowance_per_basket'];
        $approval = !empty($card['over_allowance_requires_approval']);

        if ($allowance > 0) {
            $card['veg_line'] = 'Vegetables worth up to ' . $fmt($allowance) . ' per basket are covered by your plan fee';
            $card['extra_line'] = ($approval
                ? 'Anything above ' . $fmt($allowance) . ' per basket needs your approval and is paid separately'
                : 'Anything above ' . $fmt($allowance) . ' per basket is paid separately');
            $card['veg_included'] = true;
        } else {
            $card['veg_line'] = 'Vegetables are not included in the plan fee';
            $card['extra_line'] = 'Vegetables in each basket are charged separately';
            $card['veg_included'] = false;
        }

        if ($mode === SubscriptionDeliveryPolicyService::MODE_INCLUDED) {
            $card['delivery_line'] = 'Delivery charges included in the plan fee';
            $card['delivery_short'] = 'Delivery included';
        } elseif ($mode === SubscriptionDeliveryPolicyService::MODE_UPFRONT) {
            if ($zone) {
                $card['delivery_line'] = 'Delivery charges for all ' . $count . ' deliveries are calculated for your address and added at checkout';
                $card['delivery_short'] = 'Delivery added at checkout';
            } elseif ((float) $perCharge > 0) {
                $card['delivery_line'] = $fmt((float) $perCharge) . ' per delivery (' . $fmt((float) $perCharge * $count) . ' in total) added at checkout';
                $card['delivery_short'] = '+ ' . $fmt((float) $perCharge * $count) . ' delivery at checkout';
            } else {
                $card['delivery_line'] = 'No separate delivery charge';
                $card['delivery_short'] = 'No delivery charge';
            }
        } else {
            if ($zone) {
                $card['delivery_line'] = 'The delivery charge for each basket is taken from your ' . $fmt($gross) . ' allowance, based on your address';
                $card['delivery_short'] = 'Delivery taken from allowance';
            } elseif ((float) $perCharge > 0) {
                $card['delivery_line'] = $fmt((float) $perCharge) . ' delivery charge per basket is taken from your ' . $fmt($gross) . ' allowance, leaving ' . $fmt($net) . ' for vegetables';
                $card['delivery_short'] = 'Delivery taken from allowance';
            } else {
                $card['delivery_line'] = 'No delivery charge is taken from your allowance';
                $card['delivery_short'] = 'No delivery charge';
            }
        }

        $card['payment_line'] = 'One-time prepaid payment for ' . $count . ' ' . ($count === 1 ? 'delivery' : 'deliveries') . ' — not a recurring charge';

        return $card;
    }

    /**
     * Collection-level annotations: tagline and an objectively verified "lowest price per delivery" marker.
     *
     * @param list<array<string, mixed>> $plans
     * @return list<array<string, mixed>>
     */
    private static function annotateCollection(array $plans): array
    {
        $n = count($plans);
        $counts = array_map(static fn (array $p): int => (int) $p['delivery_count'], $plans);
        $min = $n ? min($counts) : 0;
        $max = $n ? max($counts) : 0;

        foreach ($plans as $i => $p) {
            $dc = (int) $p['delivery_count'];
            if ($n === 1 || $min === $max) {
                $tag = 'Fresh vegetables on your schedule.';
            } elseif ($dc === $min) {
                $tag = 'Try a simpler kitchen routine.';
            } elseif ($dc === $max) {
                $tag = 'Plan ahead for ' . (int) $p['calendar_duration_days'] . ' days of cooking.';
            } else {
                $tag = 'Keep your everyday cooking sorted.';
            }
            $plans[$i]['tagline'] = $tag;
            $plans[$i]['badge'] = null;
        }

        if ($n >= 2) {
            $same = static function (string $key) use ($plans): bool {
                return count(array_unique(array_map(static fn (array $p) => (string) ($p[$key] ?? ''), $plans))) === 1;
            };
            $comparable = $same('allowance_per_basket') && $same('delivery_policy_mode') && $same('delivery_short') && $same('frequency_customer');
            if ($comparable) {
                $ppd = array_map(static fn (array $p): float => (float) $p['price_per_delivery'], $plans);
                $lowest = min($ppd);
                $winners = array_keys(array_filter($ppd, static fn (float $v): bool => abs($v - $lowest) < 0.005));
                if (count($winners) === 1) {
                    $plans[$winners[0]]['badge'] = 'Lowest price per delivery';
                }
            }
        }

        return $plans;
    }

    /**
     * Delivery schedule preview from the existing generator. Dates are illustrative.
     *
     * @param array<string, mixed> $plan
     * @return array{first: list<array<string, mixed>>, all: list<array<string, mixed>>, start: ?string, end: ?string}
     */
    public static function schedulePreview(array $plan, int $previewCount = 4): array
    {
        $all = array_values((array) ($plan['sample_dates'] ?? []));
        $fmt = static function (string $ymd): string {
            return (new DateTimeImmutable($ymd, new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format('D, j M Y');
        };

        return [
            'first' => array_slice($all, 0, $previewCount),
            'all' => $all,
            'start' => $all !== [] ? $fmt((string) $all[0]['ymd']) : null,
            'end' => $all !== [] ? $fmt((string) $all[count($all) - 1]['ymd']) : null,
        ];
    }
}

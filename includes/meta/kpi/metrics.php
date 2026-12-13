<?php

declare(strict_types=1);

final class MarketingKpiMetrics
{
    public const SOURCES = [
        'meta' => 'Locally published Meta Insights',
        'funnel' => 'Phase 2 consented website session observations',
        'payment' => 'First verified production storefront capture per order',
        'attribution' => 'Verified storefront captures with Phase 2 website attribution',
        'cross' => 'Compatible Meta spend and matched first-party captured orders',
        'delivery' => 'Phase 2 consented delivery and serviceability checks',
    ];

    /** Readable labels and formula inputs are also the public metric catalogue. */
    public static function definitions(): array
    {
        $defs = [];
        $add = static function (string $source, string $id, string $label, string $unit, ?string $numerator = null,
            ?string $denominator = null, int $factor = 1, string $operation = 'divide') use (&$defs): void {
            $formula = $denominator === null ? $label . ' from the selected source and scope'
                : ($operation === 'subtract' ? "$numerator - $denominator"
                    : ($operation === 'drop' ? "($denominator - $numerator) / $denominator × 100"
                        : "$numerator / $denominator" . ($factor === 1 ? '' : " × $factor")));
            $defs[$id] = ['id' => $id, 'label' => $label, 'source' => $source, 'unit' => $unit,
                'formula' => $formula, 'numerator_metric' => $numerator ?? $id, 'denominator_metric' => $denominator,
                'factor' => $factor, 'operation' => $operation];
        };
        foreach ([
            'spend' => 'Advertisement spend', 'impressions' => 'Impressions', 'reach' => 'Reach',
            'all_clicks' => 'All clicks', 'link_clicks' => 'Link clicks', 'outbound_clicks' => 'Outbound clicks',
            'landing_page_views' => 'Landing page views', 'meta_add_to_cart' => 'Meta Add to Cart',
            'meta_initiate_checkout' => 'Meta Initiate Checkout', 'meta_purchases' => 'Meta-reported purchases',
            'meta_purchase_value' => 'Meta-reported purchase value',
            'video_plays' => 'Video plays', 'video_p25' => 'Video views at 25%', 'video_p50' => 'Video views at 50%',
            'video_p75' => 'Video views at 75%', 'video_p95' => 'Video views at 95%', 'video_p100' => 'Video views at 100%',
            'video_thruplays' => 'Video ThruPlays',
        ] as $id => $label) {
            $add('meta', $id, $label, in_array($id, ['spend','meta_purchase_value'], true) ? 'currency' : 'count');
        }
        $add('meta', 'meta_reported_roas', 'Meta-reported ROAS for a native daily total', 'times');
        foreach ([
            ['frequency','Frequency','times','impressions','reach',1],
            ['link_ctr','Link click-through rate','percent','link_clicks','impressions',100],
            ['all_click_ctr','All-click click-through rate','percent','all_clicks','impressions',100],
            ['link_cpc','Cost per link click','currency','spend','link_clicks',1],
            ['cpm','Cost per thousand impressions','currency','spend','impressions',1000],
            ['cost_per_landing_page_view','Cost per landing page view','currency','spend','landing_page_views',1],
            ['landing_page_view_rate','Landing page views per link click','percent','landing_page_views','link_clicks',100],
            ['meta_cost_per_add_to_cart','Cost per Meta Add to Cart','currency','spend','meta_add_to_cart',1],
            ['meta_cost_per_initiate_checkout','Cost per Meta Initiate Checkout','currency','spend','meta_initiate_checkout',1],
            ['meta_cost_per_purchase','Cost per Meta-reported purchase','currency','spend','meta_purchases',1],
            ['meta_roas','ROAS from Meta-reported purchase value','times','meta_purchase_value','spend',1],
        ] as $definition) {
            $add('meta', ...$definition);
        }
        $add('funnel', 'observed_visitors', 'Observed visitors', 'count');
        $add('funnel', 'website_sessions', 'Observed website sessions', 'count');
        $prior = 'website_sessions';
        foreach (self::STAGES as $event => $label) {
            $id = self::sessionMetric($event);
            $add('funnel', $id, "Observed $label sessions", 'count');
            $add('funnel', 'strict_' . $id, "Sequential $label sessions", 'count');
            $add('funnel', $event . '_stage_conversion', "$label stage conversion", 'percent', 'strict_' . $id, $prior, 100);
            $add('funnel', $event . '_stage_abandonment', "$label stage abandonment", 'percent', 'strict_' . $id, $prior, 100, 'drop');
            $prior = 'strict_' . $id;
        }
        $add('funnel', 'session_conversion_rate', 'Sequential session conversion rate', 'percent', 'strict_paid_sessions', 'website_sessions', 100);
        foreach ([
            'paid_orders' => 'Verified paid orders', 'purchasing_customers' => 'Purchasing customers',
            'new_purchasing_customers' => 'New purchasing customers', 'returning_purchasing_customers' => 'Returning purchasing customers',
            'gross_paid_value' => 'Gross captured value', 'confirmed_refunds' => 'Confirmed refunds on included captures',
        ] as $id => $label) {
            $add('payment', $id, $label, in_array($id,['gross_paid_value','confirmed_refunds'], true) ? 'currency' : 'count');
        }
        $add('payment', 'average_order_value', 'Gross average order value', 'currency', 'gross_paid_value', 'paid_orders');
        foreach ([
            'attributed_paid_orders' => 'Website-attributed verified paid orders',
            'attributed_gross_paid_value' => 'Website-attributed gross captured value',
            'attributed_confirmed_refunds' => 'Confirmed refunds on website-attributed captures',
            'attributed_new_customers' => 'New purchasing customers with an attributed first order',
            'attributed_returning_customers' => 'Returning purchasing customers with an attributed order',
            'unmatched_paid_orders' => 'Paid-tagged orders with unmatched or conflicting Meta IDs',
        ] as $id => $label) {
            $add('attribution', $id, $label, in_array($id,['attributed_gross_paid_value','attributed_confirmed_refunds'], true) ? 'currency' : 'count');
        }
        $add('attribution', 'attributed_net_revenue', 'Refund-adjusted website-attributed revenue', 'currency',
            'attributed_gross_paid_value', 'attributed_confirmed_refunds', 1, 'subtract');
        $add('cross', 'website_cpa', 'Website-attributed cost per paid order', 'currency', 'spend', 'attributed_paid_orders');
        $add('cross', 'website_gross_roas', 'Website-attributed gross ROAS', 'times', 'attributed_gross_paid_value', 'spend');
        $add('cross', 'website_net_roas', 'Website-attributed refund-adjusted ROAS', 'times', 'attributed_net_revenue', 'spend');
        $add('cross', 'blended_cac', 'Blended cost per new attributed customer', 'currency', 'spend', 'attributed_new_customers');
        foreach (['serviceable_only' => 'Sessions with only serviceable outcomes',
            'non_serviceable_only' => 'Sessions with only non-serviceable outcomes',
            'mixed_serviceability' => 'Sessions with both serviceability outcomes',
            'serviceability_checked' => 'Sessions with a recorded serviceability outcome'] as $id => $label) {
            $add('delivery', $id, $label, 'count');
        }
        return $defs;
    }

    public const STAGES = [
        'product_view' => 'product view', 'add_to_cart' => 'add to cart', 'checkout_started' => 'checkout',
        'delivery_quote_displayed' => 'delivery quote', 'payment_initiated' => 'payment initiation', 'paid_session' => 'paid',
    ];

    public static function sessionMetric(string $event): string
    {
        return $event === 'paid_session' ? 'paid_sessions' : $event . '_sessions';
    }

    public static function value($value, string $state = 'available', ?string $reason = null): array
    {
        $number = is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
        if ($state === 'available') {
            $state = match (true) {
                $number === null => 'calculation_unavailable',
                $number == 0 => 'actual_zero',
                default => 'available',
            };
        }
        return ['value' => $number, 'state' => $state, 'reason' => $reason, 'is_zero' => $number !== null && $number == 0];
    }

    public static function calculate(array $defs, array $facts, array $contexts, array $range): array
    {
        $metrics = [];
        foreach ($defs as $id => $def) {
            $source = $def['source'];
            $context = $contexts[$source];
            $state = $context['state'];
            $reason = $context['reason'];
            $numerator = $def['numerator_metric'];
            $denominator = $def['denominator_metric'];
            $left = $denominator === null ? null : ($metrics[$numerator]['value'] ?? null);
            $right = $denominator === null ? null : ($metrics[$denominator]['value'] ?? null);
            if ($denominator === null) {
                $result = $facts[$id] ?? self::value(null, $state, $reason);
            } elseif (isset($facts[$id])) {
                $result = $facts[$id];
            } elseif (!in_array($state, ['available','partial_data','stale_data'], true)) {
                $result = self::value(null, $state, $reason);
            } elseif ($left === null || $right === null) {
                $missing = $left === null ? $numerator : $denominator;
                $result = self::value(null, $metrics[$missing]['state'] ?? 'calculation_unavailable',
                    $metrics[$missing]['reason'] ?? 'missing_formula_input');
            } elseif (!($metrics[$numerator]['complete'] ?? false) || !($metrics[$denominator]['complete'] ?? false)) {
                $result = self::value(null, 'partial_data', 'incomplete_formula_inputs');
            } elseif ($right <= 0 && $def['operation'] !== 'subtract') {
                $result = self::value(null, 'calculation_unavailable', 'zero_denominator');
            } else {
                $value = match ($def['operation']) {
                    'subtract' => $left - $right,
                    'drop' => ($right - $left) / $right * $def['factor'],
                    default => $left / $right * $def['factor'],
                };
                $small = $def['unit'] === 'percent' && $right < 2 && $right > 0;
                $result = self::value($value, $small ? 'insufficient_sample' : $state, $small ? 'one_denominator_observation' : $reason);
            }
            $metrics[$id] = $result + [
                'complete' => $result['value'] !== null,
                'numerator' => $denominator === null ? $result['value'] : $left, 'denominator' => $right,
                'source' => $source, 'unit' => $def['unit'],
                'currency' => $def['unit'] === 'currency' ? $context['currency'] : null,
                'attribution_basis' => $context['attribution_basis'], 'freshness_utc' => $context['freshness_utc'],
                'period' => ['from' => $range['from'], 'to' => $range['to'], 'timezone' => $context['timezone']],
                'limitations' => $context['limitations'],
            ];
        }
        return $metrics;
    }

    public static function compare(array $current, array $previous): array
    {
        $result = [];
        foreach ($current as $key => $item) {
            $result[$key] = self::comparison($item, $previous[$key]);
        }
        return $result;
    }

    public static function comparison(array $item, array $prior): array
    {
        $a = $item['value'];
        $b = $prior['value'];
        $state = match (true) {
            $b === null => 'previous_unavailable',
            $a === null => 'current_unavailable',
            ($item['currency'] ?? null) !== ($prior['currency'] ?? null) => 'incompatible_scope',
            $b == 0 => 'previous_zero',
            $item['state'] === 'insufficient_sample' || $prior['state'] === 'insufficient_sample' => 'insufficient_sample',
            in_array($item['state'], ['partial_data','stale_data'], true) ||
                in_array($prior['state'], ['partial_data','stale_data'], true) => 'provisional',
            default => 'available',
        };
        return ['state' => $state, 'current' => $a, 'previous' => $b,
            'absolute_change' => $a !== null && $b !== null && $state !== 'incompatible_scope' ? round($a - $b, 6) : null,
            'percent_change' => in_array($state, ['available','provisional','insufficient_sample'], true)
                ? round(100 * ($a - $b) / abs($b), 6) : null];
    }
}

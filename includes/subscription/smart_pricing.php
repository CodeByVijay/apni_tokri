<?php

declare(strict_types=1);

/**
 * Admin Smart Subscription Pricing — reuses PricingCalculator cost data where available.
 */
final class SubscriptionSmartPricingService
{
    /**
     * @param array<string, mixed> $planNormalized from SubscriptionPlanValidator::normalizeInput
     * @return array<string, mixed>
     */
    public static function summarizePlan(array $planNormalized, bool $allowAllowanceRecheck = true): array
    {
        $payment = is_array($planNormalized['payment_rules_json'] ?? null) ? $planNormalized['payment_rules_json'] : [];
        $smart = is_array($payment['smart_pricing'] ?? null) ? $payment['smart_pricing'] : [];
        $policy = is_array($payment['delivery_policy'] ?? null) ? $payment['delivery_policy'] : SubscriptionDeliveryPolicyService::normalizeFromInput([]);

        $planPrice = round((float) ($planNormalized['price'] ?? 0), 2);
        $deliveries = max(1, (int) ($planNormalized['delivery_count'] ?? 1));
        $grossDaily = round((float) ($planNormalized['basket_rules_json']['daily_allowance_inr'] ?? 0), 2);

        $previewCustomer = SubscriptionDeliveryPolicyService::previewPerDeliveryCustomerCharge($policy);
        $perDeliveryCustomer = $previewCustomer ?? 0.0;
        $netDaily = $grossDaily;
        if (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_DEDUCT) {
            $netDaily = round($grossDaily - $perDeliveryCustomer, 2);
        }

        $targetMarginPct = self::floatOrNull($smart['target_margin_pct'] ?? null) ?? 20.0;
        $gatewayPct = self::floatOrNull($smart['gateway_fee_pct'] ?? null) ?? 2.0;
        $packagingPerDelivery = self::floatOrNull($smart['packaging_per_delivery_inr'] ?? null) ?? 10.0;
        $wastagePct = self::floatOrNull($smart['wastage_pct_of_product_cost'] ?? null) ?? 0.0;
        $deliveryExpensePer = self::floatOrNull($smart['delivery_expense_per_delivery_inr'] ?? null);
        if ($deliveryExpensePer === null || $deliveryExpensePer <= 0) {
            $deliveryExpensePer = (float) ($policy['estimated_delivery_expense_inr'] ?? 0);
        }
        $manualProductCostRatio = self::floatOrNull($smart['manual_product_cost_ratio_pct'] ?? null);

        $costSignals = self::resolveProductCostSignals($planNormalized, $netDaily, $manualProductCostRatio, $deliveries);
        $productCostPerDelivery = $costSignals['cost_per_delivery_inr'];
        $productCostTotal = round($productCostPerDelivery * $deliveries, 2);
        $packagingTotal = round($packagingPerDelivery * $deliveries, 2);
        $deliveryExpenseTotal = round($deliveryExpensePer * $deliveries, 2);
        $wastageTotal = round($productCostTotal * max(0.0, $wastagePct) / 100, 2);

        $deliveryFeesCollected = 0.0;
        if (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_UPFRONT) {
            $deliveryFeesCollected = round($perDeliveryCustomer * $deliveries, 2);
        }
        $customerPayment = $planPrice;
        if (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_UPFRONT) {
            $customerPayment = round($planPrice + $deliveryFeesCollected, 2);
        }

        $gatewayCharges = round($customerPayment * max(0.0, $gatewayPct) / 100, 2);
        $nonPctExpenses = $productCostTotal + $packagingTotal + $deliveryExpenseTotal + $wastageTotal;
        $totalExpenses = round($nonPctExpenses + $gatewayCharges, 2);
        $profit = round($customerPayment - $totalExpenses, 2);
        $marginPct = $customerPayment > 0 ? round(($profit / $customerPayment) * 100, 4) : null;

        $denom = 1.0 - (max(0.0, $gatewayPct) / 100) - (max(0.0, $targetMarginPct) / 100);
        $recommendedPlanPrice = null;
        if ($denom > 0.0001 && ($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_INCLUDED) {
            $recommendedPlanPrice = round($nonPctExpenses / $denom, 2);
        } elseif ($denom > 0.0001 && ($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_UPFRONT) {
            $recommendedPlanPrice = round(max(0.0, ($nonPctExpenses / $denom) - $deliveryFeesCollected), 2);
        } elseif ($denom > 0.0001 && ($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_DEDUCT) {
            $recommendedPlanPrice = round($nonPctExpenses / $denom, 2);
        }

        $warnings = $costSignals['warnings'];
        if ($profit < -0.01) {
            $warnings[] = 'Estimated loss at the current plan price.';
        } elseif ($marginPct !== null && $marginPct + 0.01 < $targetMarginPct) {
            $warnings[] = 'Target margin is not achieved with current inputs.';
        }
        if (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_DEDUCT && $netDaily <= 0) {
            $warnings[] = 'Invalid allowance deduction — net daily allowance is not positive.';
        }
        if ($deliveryExpensePer > $grossDaily * 0.25 && $grossDaily > 0) {
            $warnings[] = 'Delivery expense is high relative to gross daily allowance.';
        }
        if ($deliveryExpensePer <= 0 && (float) ($policy['estimated_delivery_expense_inr'] ?? 0) <= 0) {
            $warnings[] = 'Delivery expense is not set — enter your estimated delivery cost per basket.';
        }
        if ($previewCustomer === null && ($policy['mode'] ?? '') !== SubscriptionDeliveryPolicyService::MODE_INCLUDED) {
            $warnings[] = 'Zone-based customer delivery fees are quoted at checkout from the customer address.';
        }

        $recommendedWhole = $recommendedPlanPrice !== null
            ? (int) ceil(max(0.0, $recommendedPlanPrice))
            : null;
        $recommendedMaxNetDaily = self::recommendedMaxNetDailyAllowance(
            $customerPayment,
            $deliveries,
            $packagingPerDelivery,
            $deliveryExpensePer,
            $wastagePct,
            $gatewayPct,
            $targetMarginPct,
            $manualProductCostRatio,
            $costSignals
        );
        $allowanceRecheck = null;
        if ($allowAllowanceRecheck && $recommendedMaxNetDaily !== null && $manualProductCostRatio !== null && $manualProductCostRatio > 0) {
            $grossForRec = $grossDaily;
            if (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_DEDUCT
                && ($policy['charge_method'] ?? '') === SubscriptionDeliveryPolicyService::CHARGE_FIXED) {
                $grossForRec = round($recommendedMaxNetDaily + (float) ($policy['fixed_charge_inr'] ?? 0), 2);
            } elseif (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_DEDUCT) {
                $grossForRec = $recommendedMaxNetDaily;
            } else {
                $grossForRec = $recommendedMaxNetDaily;
            }
            $recheckNorm = array_replace_recursive($planNormalized, [
                'basket_rules_json' => array_merge(
                    is_array($planNormalized['basket_rules_json'] ?? null) ? $planNormalized['basket_rules_json'] : [],
                    ['daily_allowance_inr' => $grossForRec]
                ),
            ]);
            $recheck = self::summarizePlan($recheckNorm, false);
            $allowanceRecheck = [
                'gross_daily_allowance_inr' => $grossForRec,
                'estimated_margin_pct' => $recheck['totals']['estimated_margin_pct'] ?? null,
            ];
        }

        return [
            'inputs' => [
                'plan_price_inr' => $planPrice,
                'deliveries' => $deliveries,
                'gross_daily_allowance_inr' => $grossDaily,
                'net_daily_product_allowance_inr' => $netDaily,
                'target_margin_pct' => $targetMarginPct,
                'gateway_fee_pct' => $gatewayPct,
                'product_cost_method' => $costSignals['method'],
            ],
            'totals' => [
                'total_potential_product_allowance_inr' => round($grossDaily * $deliveries, 2),
                'total_estimated_product_cost_inr' => $productCostTotal,
                'total_packaging_inr' => $packagingTotal,
                'total_delivery_expense_inr' => $deliveryExpenseTotal,
                'total_wastage_inr' => $wastageTotal,
                'gateway_charges_inr' => $gatewayCharges,
                'total_estimated_expenses_inr' => $totalExpenses,
                'customer_payment_inr' => $customerPayment,
                'estimated_profit_inr' => $profit,
                'estimated_margin_pct' => $marginPct,
                'recommended_plan_price_inr' => $recommendedPlanPrice,
                'recommended_plan_price_whole_inr' => $recommendedWhole,
                'recommended_max_net_daily_allowance_inr' => $recommendedMaxNetDaily,
                'break_even_plan_price_inr' => $denom > 0.0001 ? round($nonPctExpenses / (1.0 - max(0.0, $gatewayPct) / 100), 2) : null,
                'menu_day1_cost_inr' => $costSignals['menu_day1_cost_inr'] ?? null,
                'menu_subscription_cost_note' => $costSignals['menu_subscription_cost_note'] ?? null,
                'customer_delivery_per_delivery_inr' => $previewCustomer,
                'customer_delivery_charges_total_inr' => $deliveryFeesCollected,
            ],
            'warnings' => array_values(array_unique(array_merge($warnings, $costSignals['warnings']))),
            'missing_cost_coverage' => $costSignals['missing'],
            'cost_method_label' => self::costMethodLabel((string) $costSignals['method']),
            'recommendations' => [
                'plan_price_available' => $recommendedWhole !== null && $recommendedWhole > 0,
                'daily_allowance_available' => $recommendedMaxNetDaily !== null && $recommendedMaxNetDaily > 0,
                'daily_allowance_requires_manual_ratio' => $manualProductCostRatio === null || $manualProductCostRatio <= 0,
                'allowance_recheck' => $allowanceRecheck,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $post Admin form fields
     * @return array{ok: bool, summary?: array<string, mixed>, errors?: list<string>}
     */
    public static function adminPreviewFromForm(array $post, ?int $planId = null): array
    {
        $merged = array_merge($post, ['id' => max(0, (int) ($planId ?? 0))]);
        $normalized = SubscriptionPlanValidator::normalizeInput($merged);
        $policyErrors = SubscriptionDeliveryPolicyService::validatePolicy($normalized);
        $summary = self::summarizePlan($normalized);
        if ($policyErrors !== []) {
            $summary['warnings'] = array_values(array_unique(array_merge($summary['warnings'], $policyErrors)));
        }

        return ['ok' => true, 'summary' => $summary];
    }

    /**
     * @return array{method: string, cost_per_delivery_inr: float, warnings: list<string>, missing: list<string>, menu_day1_cost_inr: ?float, menu_subscription_cost_note: ?string}
     */
    private static function resolveProductCostSignals(
        array $planNormalized,
        float $netDaily,
        ?float $manualRatio,
        int $deliveries
    ): array {
        $warnings = [];
        $missing = [];
        $planId = (int) ($planNormalized['id'] ?? 0);
        $menuDay1 = self::menuPlanCostPerDelivery($planId);
        $menuNote = $menuDay1 !== null
            ? 'Day-1 menu cost (₹' . number_format($menuDay1, 2) . ') is one sample day only — not a full subscription cost.'
            : null;

        if ($manualRatio !== null && $manualRatio > 0) {
            $manualPer = round($netDaily * ($manualRatio / 100), 2);
            $extraWarnings = ['Using your product cost ratio for estimates.'];
            if ($planId > 0 && $menuDay1 !== null && $menuDay1 > $manualPer + 0.01) {
                $extraWarnings[] = 'Day-1 menu cost is higher than the ratio estimate — review before relying on margin.';
            }

            return [
                'method' => 'manual_ratio',
                'cost_per_delivery_inr' => $manualPer,
                'warnings' => $extraWarnings,
                'missing' => ['ingredient_costs'],
                'menu_day1_cost_inr' => $menuDay1,
                'menu_subscription_cost_note' => $menuNote,
            ];
        }

        if ($menuDay1 !== null) {
            $conservative = self::conservativeAllowanceCostPerDelivery($netDaily);
            $use = max($menuDay1, $conservative ?? 0.0);

            return [
                'method' => 'menu_and_conservative_allowance',
                'cost_per_delivery_inr' => round($use, 2),
                'warnings' => $conservative !== null && $conservative > $menuDay1 + 0.01
                    ? ['Conservative full-allowance cost exceeds day-1 menu — customization may reduce margin.']
                    : [$menuNote ?? 'Menu-based estimate uses day 1 only.'],
                'missing' => [],
                'menu_day1_cost_inr' => $menuDay1,
                'menu_subscription_cost_note' => $menuNote,
            ];
        }

        $conservative = self::conservativeAllowanceCostPerDelivery($netDaily);
        if ($conservative !== null) {
            return [
                'method' => 'conservative_allowance',
                'cost_per_delivery_inr' => round($conservative, 2),
                'warnings' => ['Using conservative full-allowance product cost — menu costing is incomplete.'],
                'missing' => ['admin_menu_cost'],
                'menu_day1_cost_inr' => null,
                'menu_subscription_cost_note' => null,
            ];
        }

        $missing[] = 'product_cost';
        $warnings[] = 'Some products have incomplete cost details. Enter a product cost ratio to estimate margin.';

        return [
            'method' => 'missing',
            'cost_per_delivery_inr' => 0.0,
            'warnings' => $warnings,
            'missing' => $missing,
            'menu_day1_cost_inr' => null,
            'menu_subscription_cost_note' => null,
        ];
    }

    private static function costMethodLabel(string $method): string
    {
        return match ($method) {
            'manual_ratio' => 'Manual product cost ratio',
            'menu_and_conservative_allowance' => 'Day-1 menu plus conservative allowance',
            'conservative_allowance' => 'Conservative full allowance',
            default => 'Cost data missing',
        };
    }

    private static function recommendedMaxNetDailyAllowance(
        float $customerPayment,
        int $deliveries,
        float $packagingPerDelivery,
        float $deliveryExpensePer,
        float $wastagePct,
        float $gatewayPct,
        float $targetMarginPct,
        ?float $manualRatio,
        array $costSignals
    ): ?float {
        if ($customerPayment <= 0 || $deliveries <= 0) {
            return null;
        }
        if ($manualRatio === null || $manualRatio <= 0) {
            return null;
        }
        $ratio = $manualRatio;
        $ratioFrac = $ratio / 100;
        $fixedPerDelivery = $packagingPerDelivery + $deliveryExpensePer;
        $fixedTotal = $fixedPerDelivery * $deliveries;
        $targetProfit = $customerPayment * ($targetMarginPct / 100);
        $allowedProductCost = $customerPayment - $targetProfit - ($customerPayment * $gatewayPct / 100) - $fixedTotal;
        if ($allowedProductCost <= 0 || $ratioFrac <= 0) {
            return null;
        }
        $wasteMult = 1.0 + max(0.0, $wastagePct) / 100;
        $maxNet = $allowedProductCost / ($deliveries * $ratioFrac * $wasteMult);

        return $maxNet > 0 ? round(floor($maxNet * 100) / 100, 2) : null;
    }

    private static function menuPlanCostPerDelivery(int $planId): ?float
    {
        if ($planId <= 0 || !Install::isSchemaReady()) {
            return null;
        }
        try {
            $template = SubscriptionMenuPlanService::findPlanTemplate($planId, 1, null);
            if ($template === null) {
                return null;
            }
            $stmt = Database::pdo()->prepare(
                'SELECT variant_id, default_qty FROM subscription_menu_template_items WHERE menu_template_id = ?'
            );
            $stmt->execute([(int) $template['id']]);
            $lines = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($lines === []) {
                return null;
            }
            $total = 0.0;
            $missing = 0;
            foreach ($lines as $line) {
                $vid = (int) ($line['variant_id'] ?? 0);
                $qty = (float) ($line['default_qty'] ?? 0);
                if ($vid <= 0 || $qty <= 0) {
                    continue;
                }
                $calc = PricingCalculator::forVariant($vid);
                if (($calc['status'] ?? '') !== 'ok' || !isset($calc['total_cost'])) {
                    ++$missing;
                    continue;
                }
                $total += (float) $calc['total_cost'] * $qty;
            }
            if ($missing > 0 && $total <= 0) {
                return null;
            }

            return round($total, 2);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @var array<string, ?float> */
    private static array $conservativeAllowanceCostCache = [];

    private static function conservativeAllowanceCostPerDelivery(float $netDaily): ?float
    {
        if ($netDaily <= 0 || !Install::isSchemaReady()) {
            return null;
        }
        $cacheKey = number_format($netDaily, 2, '.', '');
        if (array_key_exists($cacheKey, self::$conservativeAllowanceCostCache)) {
            return self::$conservativeAllowanceCostCache[$cacheKey];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $rows = $pdo->query(
            "SELECT v.id, v.price, v.sale_price
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.is_active = 1 AND p.status = 'published' AND v.stock_qty > 0
             ORDER BY v.id ASC LIMIT 32"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            self::$conservativeAllowanceCostCache[$cacheKey] = null;

            return null;
        }
        $bestRatio = null;
        foreach ($rows as $row) {
            $price = (float) ($row['sale_price'] ?? 0) > 0 ? (float) $row['sale_price'] : (float) ($row['price'] ?? 0);
            if ($price <= 0) {
                continue;
            }
            $calc = PricingCalculator::forVariant((int) $row['id']);
            if (($calc['status'] ?? '') !== 'ok' || !isset($calc['total_cost']) || $price <= 0) {
                continue;
            }
            $ratio = (float) $calc['total_cost'] / $price;
            if ($ratio <= 0 || $ratio > 1.5) {
                continue;
            }
            if ($bestRatio === null || $ratio > $bestRatio) {
                $bestRatio = $ratio;
            }
        }
        if ($bestRatio === null) {
            self::$conservativeAllowanceCostCache[$cacheKey] = null;

            return null;
        }
        $cost = round($netDaily * $bestRatio, 2);
        self::$conservativeAllowanceCostCache[$cacheKey] = $cost;

        return $cost;
    }

    private static function floatOrNull(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $f = (float) $v;

        return is_finite($f) ? $f : null;
    }

    /**
     * @param array<string, mixed> $input POST fields
     * @return array<string, mixed>
     */
    public static function normalizeSmartPricingInput(array $input): array
    {
        return [
            'target_margin_pct' => max(0, min(90, (float) ($input['smart_target_margin_pct'] ?? 20))),
            'gateway_fee_pct' => max(0, min(50, (float) ($input['smart_gateway_fee_pct'] ?? 2))),
            'packaging_per_delivery_inr' => max(0, (float) ($input['smart_packaging_per_delivery_inr'] ?? 10)),
            'wastage_pct_of_product_cost' => max(0, min(100, (float) ($input['smart_wastage_pct'] ?? 0))),
            'delivery_expense_per_delivery_inr' => max(0, (float) ($input['smart_delivery_expense_inr'] ?? 0)),
            'manual_product_cost_ratio_pct' => ($input['smart_manual_cost_ratio_pct'] ?? '') === ''
                ? null
                : max(0, min(100, (float) $input['smart_manual_cost_ratio_pct'])),
        ];
    }
}
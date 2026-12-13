<?php

declare(strict_types=1);

final class MarketingFinanceCalculations
{
    public const FACTS = [
        'gross_product_sales'=>['Order/items','Recorded product subtotal before order-level discounts'],
        'discounts'=>['Order/items','Recorded total order discount, allocated by line value in item views'],
        'coupon_discount'=>['Order','Recorded coupon component of total discount'],
        'offer_discount'=>['Order','Recorded offer component of total discount'],
        'net_product_before_refunds'=>['Order/items','Gross product sales − discounts'],
        'confirmed_refunds'=>['Verified capture','Cumulative confirmed refunds for selected captures'],
        'allocated_product_refunds'=>['Refund requests','Item allocations with completed linked refunds'],
        'unallocated_refunds'=>['Verified capture, allocated product refunds','Confirmed refunds − evidenced product allocations'],
        'captured_revenue'=>['Verified capture','Gross captured amount after discounts, including charged delivery'],
        'refund_adjusted_revenue'=>['Verified capture','Captured revenue − confirmed refunds'],
        'net_product_sales'=>['Orders and refund allocations','Discounted product sales − evidenced product refunds; full reconciled refund yields zero'],
        'historical_product_cost'=>['Historical Smart Pricing snapshot','Recorded total for lines whose quantity matches the recorded quantity'],
        'known_product_cost'=>['Historical Smart Pricing snapshot','Sum of recorded product costs available in the selection'],
        'raw_material_cost'=>['Historical Smart Pricing snapshot','Snapshot raw material cost per pack × snapshot quantity'],
        'processing_labour_cost'=>['Historical Smart Pricing snapshot','Snapshot processing and labour cost per pack × snapshot quantity'],
        'packaging_cost'=>['Historical Smart Pricing snapshot','Snapshot packaging cost per pack × snapshot quantity'],
        'preparation_cost'=>['Historical Smart Pricing snapshot','Snapshot preparation cost per pack × snapshot quantity'],
        'other_product_cost'=>['Historical Smart Pricing snapshot','Other snapshot cost per pack × snapshot quantity'],
        'delivery_charged'=>['Order','Delivery amount charged to the customer before refunds'],
        'delivery_retained'=>['Order and confirmed refunds','Delivery charge retained after refunds when allocatable'],
        'delivery_expense'=>['Reconciled expense evidence','Latest imported actual net delivery expense for each order'],
        'gateway_charges'=>['Reconciled expense evidence','Latest imported actual net gateway settlement charges for each order'],
        'partner_commissions'=>['Partner commission ledger','Recorded commission less reversals, excluding cancelled commissions'],
        'partner_reversals'=>['Partner commission ledger','Recorded commission reversal amounts'],
        'contribution_before_ads'=>['Verified capture, historical costs and expenses','Refund-adjusted revenue − product cost − actual delivery expense − gateway expense − net Partner commission'],
    ];

    public const DERIVED = [
        'gross_product_profit'=>['INR','Net product sales − historical product cost'],
        'gross_product_margin'=>['percent','Gross product profit / net product sales × 100'],
        'net_delivery_subsidy'=>['INR','Actual delivery expense − retained customer-paid delivery'],
        'ad_spend'=>['INR','Compatible published Meta spend at the exact account/entity and period'],
        'contribution_after_ads'=>['INR','Contribution before ads − compatible ad spend'],
        'contribution_margin'=>['percent','Contribution after ads / refund-adjusted revenue × 100'],
        'contribution_margin_before_ads'=>['percent','Contribution before ads / refund-adjusted revenue × 100'],
        'average_customer_revenue'=>['INR','Refund-adjusted revenue for known customers / distinct purchasing customers'],
        'first_order_contribution'=>['INR','Contribution before ads summed over first verified orders'],
        'repeat_order_contribution'=>['INR','Contribution before ads summed over subsequent verified orders'],
        'verified_cac'=>['INR','Verified acquisition-only spend / customers with first verified order'],
        'blended_cac'=>['INR','All compatible ad spend / customers with first verified order'],
        'break_even_cac'=>['INR','Contribution on first orders / new customers'],
        'break_even_cpa'=>['INR','Contribution before ads / verified paid orders'],
        'break_even_roas'=>['times','Refund-adjusted revenue / positive contribution before ads'],
        'max_affordable_ad_spend'=>['INR','Max(0, contribution before ads) for the observed period'],
        'max_spend_at_target_margin'=>['INR','Max(0, contribution before ads − refund-adjusted revenue × target margin / 100)'],
        'required_orders'=>['orders','Ceiling(ad spend / positive contribution per order)'],
        'required_revenue'=>['INR','Ad spend / positive pre-ad contribution margin fraction, rounded up to paise'],
        'target_contribution_margin'=>['percent','Administrator what-if target applied to refund-adjusted revenue'],
        'discount_revenue_effect'=>['INR','Negative recorded order discount, at unchanged volume and costs'],
        'delivery_subsidy_contribution_effect'=>['INR','Retained delivery charges − actual delivery expense'],
        'observed_lifetime_revenue'=>['INR','Net captured revenue over the cohort observation horizon'],
        'observed_lifetime_contribution'=>['INR','Contribution before ads over the cohort observation horizon'],
        'repeat_purchase_rate'=>['percent','Acquired customers with two or more orders / observed cohort customers × 100'],
        'purchase_frequency'=>['orders_per_customer','Verified cohort orders / distinct cohort customers'],
        'blended_payback_day'=>['days','First elapsed cohort day when cumulative completed contribution covers compatible blended spend'],
        'verified_payback_day'=>['days','First elapsed cohort day covering verified acquisition-only spend'],
    ];

    public static function definitions(): array
    {
        $data = [];
        foreach (self::FACTS as $key=>[$source,$formula]) {
            $data[$key] = ['unit'=>'INR','source'=>$source,'formula'=>$formula];
        }
        foreach (self::DERIVED as $key=>[$unit,$formula]) {
            $data[$key] = ['unit'=>$unit,'source'=>$key === 'ad_spend' ? 'Meta Insights' : 'Financial calculation','formula'=>$formula];
        }
        return $data;
    }

    public static function metric(?float $value, ?string $reason = null, ?string $state = null, array $coverage = []): array
    {
        return ['value'=>$value, 'state'=>$state ?? ($value === null ? 'unavailable' : ($value == 0 ? 'actual_zero' : 'available')),
            'reason'=>$reason, 'coverage'=>$coverage, 'is_zero'=>$value !== null && $value == 0];
    }

    public static function ratio(?float $left, ?float $right, float $factor = 1.0): ?float
    {
        return $left !== null && $right !== null && $right > 0.0 ? $left/$right*$factor : null;
    }

    public static function breakEven(?float $preAds, ?float $netRevenue, int $orders, ?float $adSpend, ?float $first,
        int $newCustomers, ?float $target): array
    {
        $perOrder = self::ratio($preAds,(float) $orders);
        $margin = self::ratio($preAds,$netRevenue);
        $result = [
            'break_even_cac'=>self::ratio($first,(float) $newCustomers),
            'break_even_cpa'=>$perOrder,
            'break_even_roas'=>self::ratio($netRevenue,$preAds),
            'max_affordable_ad_spend'=>$preAds === null ? null : max(0,$preAds),
            'max_spend_at_target_margin'=>$preAds === null || $netRevenue === null || $target === null
                ? null : max(0,$preAds-$netRevenue*$target/100),
            'required_orders'=>self::ratio($adSpend,$perOrder),
            'required_revenue'=>self::ratio($adSpend,$margin),
            'target_contribution_margin'=>$target,
        ];
        $result['break_even_cac'] = $result['break_even_cac'] === null ? null : max(0,$result['break_even_cac']);
        $result['break_even_cpa'] = $perOrder === null ? null : max(0,$perOrder);
        foreach (['required_orders'=>1,'required_revenue'=>100] as $key=>$scale) {
            if ($result[$key] !== null) {
                $result[$key] = ceil(round($result[$key]*$scale,9))/$scale;
            }
        }
        return $result;
    }

    public static function number($value, string $field, float $min = 0, float $max = 1000000000): float
    {
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < $min || (float) $value > $max) {
            throw new InvalidArgumentException("Invalid $field.");
        }
        return (float) $value;
    }

    public static function simulate(array $inputs): array
    {
        if ($inputs === [] || array_diff(array_keys($inputs),['conservative','expected','optimistic']) !== []) {
            throw new InvalidArgumentException('Provide one or more conservative, expected, or optimistic scenarios.');
        }
        $result = [];
        foreach ($inputs as $name=>$input) {
            if (!is_array($input)) {
                throw new InvalidArgumentException('Each scenario needs an assumptions object.');
            }
            $budget = self::number($input['ad_budget'] ?? null,'ad_budget');
            $rate = isset($input['conversion_rate_pct']) ? self::number($input['conversion_rate_pct'],'conversion_rate_pct',0,100) : null;
            $visits = isset($input['expected_sessions']) ? self::number($input['expected_sessions'],'expected_sessions') : null;
            $orders = isset($input['expected_orders']) ? self::number($input['expected_orders'],'expected_orders')
                : ($rate !== null && $visits !== null ? (float) floor($visits*$rate/100) : null);
            if ($orders === null || floor($orders) !== $orders) {
                throw new InvalidArgumentException('Provide whole expected orders or sessions and a conversion rate.');
            }
            $aov = self::number($input['gross_product_aov'] ?? null,'gross_product_aov');
            $productMargin = self::number($input['product_margin_pct'] ?? null,'product_margin_pct',-100,100);
            $delivery = self::number($input['delivery_expense_per_order'] ?? null,'delivery_expense_per_order');
            $discount = self::number($input['discount_per_order'] ?? null,'discount_per_order',0,$aov);
            $gateway = self::number($input['gateway_charge_per_order'] ?? null,'gateway_charge_per_order');
            $deliveryCharged = self::number($input['delivery_charged_per_order'] ?? 0,'delivery_charged_per_order');
            $partner = self::number($input['partner_commission_per_order'] ?? 0,'partner_commission_per_order');
            $target = isset($input['target_margin_pct']) ? self::number($input['target_margin_pct'],'target_margin_pct',0,100) : null;
            $assumedCac = isset($input['expected_cac']) ? self::number($input['expected_cac'],'expected_cac') : null;
            $new = isset($input['expected_new_customers']) ? self::number($input['expected_new_customers'],'expected_new_customers',0,$orders)
                : ($assumedCac !== null && $assumedCac>0 ? min($orders,floor($budget/$assumedCac)) : null);
            if ($new !== null && floor($new) !== $new) {
                throw new InvalidArgumentException('Expected new customers must be a whole count.');
            }
            $revenue = $orders*($aov-$discount+$deliveryCharged);
            $cogs = $orders*$aov*(1-$productMargin/100);
            $expense = $cogs+$orders*($delivery+$gateway+$partner);
            $before = $revenue-$expense;
            $result[$name] = ['kind'=>'simulation','inputs'=>$input,'expected_orders'=>$orders,'expected_new_customers'=>$new,
                'customer_count_basis'=>isset($input['expected_new_customers']) ? 'assumed_count' : ($new === null ? 'not_supplied' : 'implied_by_assumed_cac'),
                'amounts'=>['revenue'=>$revenue,'product_cost'=>$cogs,'discounts'=>$orders*$discount,'delivery_expense'=>$orders*$delivery,
                    'gateway_charges'=>$orders*$gateway,'partner_commissions'=>$orders*$partner,'ad_budget'=>$budget,
                    'expenses_before_ads'=>$expense,'expenses_after_ads'=>$expense+$budget,'contribution_before_ads'=>$before,
                    'contribution_after_ads'=>$before-$budget,'expected_roas'=>self::ratio($revenue,$budget),
                    'expected_acquisition_cost'=>self::ratio($budget,$new),
                    'contribution_margin'=>self::ratio($before-$budget,$revenue,100)],
                'break_even'=>self::breakEven($before,$revenue,(int) $orders,$budget,$new === null || $orders == 0 ? null : $before/$orders * $new,(int) $new,$target)];
        }
        return ['kind'=>'simulation','currency'=>'INR','scenarios'=>$result,'basis'=>'administrator_assumptions'];
    }
}

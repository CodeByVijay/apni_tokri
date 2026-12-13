<?php

declare(strict_types=1);

require_once __DIR__ . '/reports.php';

final class MarketingPartnerAcquisition
{
    public static function report(array $input,bool $canViewCommissions,?DateTimeImmutable $now=null): array
    {
        if (array_diff(array_keys($input),['report','period','from','to','observation_days']) !== []) {
            throw new InvalidArgumentException('Partner Acquisition supports business-wide registration and capture dates only.');
        }
        $now ??= new DateTimeImmutable('now');
        $range = MarketingKpis::periods($input,$now)['current'];
        if ($range['includes_today']) {
            // Affiliate lifecycle and payment evidence are recorded to the second.
            $end = $now->modify('+1 second');
            $range['utc_end'] = $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $range['payment_end'] = $end->setTimezone(new DateTimeZone('+05:30'))->format('Y-m-d H:i:s');
        }
        $days = filter_var($input['observation_days'] ?? 30,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>180]]);
        if ($days === false) {
            throw new InvalidArgumentException('Choose a Partner observation window of 1–180 days.');
        }
        return Database::transaction(static function () use ($range,$days,$canViewCommissions): array {
            $tables = array_column(MarketingKpis::select("SELECT TABLE_NAME AS table_name FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('partner_creators','partner_order_attributions')"),'table_name');
            $hasAccounts = in_array('partner_creators',$tables,true);
            $hasCredits = in_array('partner_order_attributions',$tables,true);
            $funnel = $hasAccounts ? self::funnel($range,$days,$hasCredits) : self::unavailableFunnel();
            $commerce = $hasCredits ? MarketingFinanceReports::partnerGeneratedOrders($range) : null;
            $sourceMetrics = $commerce['metrics'] ?? [];
            $metrics = [
                'verified_paid_orders'=>$commerce === null ? self::missing('partner_attribution_schema_unavailable') :
                    MarketingKpiMetrics::value($commerce['sample']['paid_orders'],$range['includes_today'] ? 'partial_data' : 'available'),
                'gross_captured_revenue'=>$sourceMetrics['captured_revenue'] ?? self::missing('partner_attribution_schema_unavailable'),
                'confirmed_refunds'=>$sourceMetrics['confirmed_refunds'] ?? self::missing('partner_attribution_schema_unavailable'),
                'net_revenue'=>$sourceMetrics['refund_adjusted_revenue'] ?? self::missing('partner_attribution_schema_unavailable'),
            ];
            foreach (['partner_commissions','partner_reversals','contribution_before_ads'] as $id) {
                $metrics[$id] = $canViewCommissions
                    ? ($sourceMetrics[$id] ?? self::missing('partner_attribution_schema_unavailable'))
                    : self::missing('partner_commissions_permission_required','restricted');
            }
            $metrics['contribution_after_ads'] = self::missing('partner_recruitment_spend_unavailable');
            if ($range['includes_today']) {
                foreach ($metrics as &$metric) {
                    if ($metric['value'] !== null && in_array($metric['state'],['available','actual_zero'],true)) {
                        $metric['state'] = 'partial_data';
                        $metric['reason'] = 'current_day_open';
                    }
                }
                unset($metric);
            }
            return [
                'objective'=>'partner_acquisition','scope'=>'business','currency'=>MarketingKpiWebsite::WEBSITE_CURRENCY,
                'period'=>array_intersect_key($range,
                    array_flip(['from','to','timezone','includes_today','as_of_utc'])),
                'funnel'=>$funnel+['observation_days'=>$days,'cohort_basis'=>'partner_registration_date',
                    'activation_basis'=>'first_program_access_effective_at_approval'],
                'generated_orders'=>['basis'=>'verified_storefront_capture_with_partner_referral_or_coupon_credit',
                    'date_basis'=>'payment_capture_date','metrics'=>$metrics],
                'recruitment_attribution'=>[
                    'partner_portal_visits'=>self::missing('partner_recruitment_traffic_not_instrumented'),
                    'registration_started'=>self::missing('partner_registration_start_not_instrumented'),
                    'registration_conversion_rate'=>self::missing('partner_recruitment_traffic_not_instrumented'),
                    'cost_per_registration'=>self::missing('partner_recruitment_spend_unavailable'),
                    'cost_per_approved_partner'=>self::missing('partner_recruitment_spend_unavailable'),
                    'cost_per_active_partner'=>self::missing('partner_recruitment_spend_unavailable'),
                ],
                'sources'=>['partner_accounts'=>$hasAccounts,'partner_order_attribution'=>$hasCredits,
                    'contribution_visible'=>$canViewCommissions],
            ];
        });
    }

    private static function funnel(array $range,int $days,bool $hasCredits): array
    {
        $utc = new DateTimeZone('UTC');
        $paymentZone = new DateTimeZone('+05:30');
        $asOf = new DateTimeImmutable($range['as_of_utc'],$utc);
        // Bound the capture read even when the administrator selects an old cohort.
        $cohortEnd = new DateTimeImmutable($range['utc_end'],$utc);
        $limit = min($asOf->modify('+1 second'),$cohortEnd->modify("+$days days"))->setTimezone($paymentZone)->format('Y-m-d H:i:s');
        $sql = $hasCredits ? WebsiteReports::paidCte() . ', ' : 'WITH ';
        $args = $hasCredits ? [$range['payment_start'],$limit] : [];
        $sql .= "registered AS (
            SELECT id,created_at,status,approved_at,DATE_ADD(created_at,INTERVAL ? DAY) AS observation_end
            FROM partner_creators WHERE created_at>=? AND created_at<?
        ), lifecycle AS (
            SELECT r.*,CASE WHEN approved_at>=created_at AND approved_at<=observation_end AND approved_at<=? THEN approved_at END AS activation,
                (approved_at<created_at OR (approved_at IS NULL AND status IN ('active','suspended'))) AS unknown_activation
            FROM registered r
        )";
        array_push($args,$days,$range['utc_start'],$range['utc_end'],$range['as_of_utc']);
        $firstOrder = 'NULL';
        if ($hasCredits) {
            $sql .= ", first_credited AS (
                SELECT l.id,MIN(paid.captured_at) AS first_capture FROM lifecycle l
                JOIN partner_order_attributions credit ON credit.creator_id=l.id
                JOIN paid ON paid.order_id=credit.order_id
                WHERE paid.captured_at>=CONVERT_TZ(l.activation,'+00:00','+05:30')
                    AND paid.captured_at<CONVERT_TZ(l.observation_end,'+00:00','+05:30')
                GROUP BY l.id
            )";
            $firstOrder = 'COUNT(f.id)';
        }
        $sql .= " SELECT COUNT(*) AS registered,COUNT(l.activation) AS approved,COUNT(CASE WHEN l.status='active' THEN 1 END) AS currently_active,
            COUNT(CASE WHEN l.unknown_activation THEN 1 END) AS unknown_activation,
            COUNT(CASE WHEN l.observation_end<=? THEN 1 END) AS matured,$firstOrder AS ordered FROM lifecycle l"
            . ($hasCredits ? ' LEFT JOIN first_credited f ON f.id=l.id' : '');
        $args[] = $range['as_of_utc'];
        $row = MarketingKpis::select($sql,$args)[0];
        $registered = (int) $row['registered'];
        $matured = (int) $row['matured'];
        $unknown = (int) $row['unknown_activation'];
        $partialReason = $unknown>0 ? 'some_activation_timestamps_unavailable' :
            ($matured<$registered || $range['includes_today'] ? 'cohort_followup_open' : null);
        $approved = MarketingKpiMetrics::value($row['approved'],$partialReason === null ? 'available' : 'partial_data',$partialReason);
        $ordered = $hasCredits ? MarketingKpiMetrics::value($row['ordered'],$partialReason === null ? 'available' : 'partial_data',$partialReason) :
            self::missing('partner_attribution_schema_unavailable');
        $rate = MarketingFinanceCalculations::ratio($approved['value'],(float) $registered,100);
        $activationToOrder = $hasCredits ? MarketingKpiMetrics::value(
            MarketingFinanceCalculations::ratio($ordered['value'],$approved['value'],100),
            $partialReason === null ? 'available' : 'partial_data',$partialReason) : self::missing('partner_attribution_schema_unavailable');
        return [
            'registrations'=>MarketingKpiMetrics::value($registered,$range['includes_today'] ? 'partial_data' : 'available',
                $range['includes_today'] ? 'current_day_open' : null),
            'approvals'=>$approved,'activations'=>$approved,
            'currently_active'=>MarketingKpiMetrics::value($row['currently_active']),
            'first_credited_order'=>$ordered,'matured_registrations'=>$matured,'unknown_activation_count'=>$unknown,
            'registration_to_activation_rate'=>MarketingKpiMetrics::value($rate,$partialReason === null ? 'available' : 'partial_data',$partialReason),
            'activation_to_first_order_rate'=>$activationToOrder,
        ];
    }

    private static function unavailableFunnel(): array
    {
        return array_fill_keys(['registrations','approvals','activations','currently_active','first_credited_order',
            'registration_to_activation_rate','activation_to_first_order_rate'],self::missing('partner_accounts_schema_unavailable')) +
            ['matured_registrations'=>null,'unknown_activation_count'=>null];
    }

    private static function missing(string $reason,string $state='calculation_unavailable'): array
    {
        return MarketingKpiMetrics::value(null,$state,$reason);
    }
}

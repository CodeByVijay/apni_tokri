<?php

declare(strict_types=1);

final class MarketingFinanceData
{
    public const COMPONENTS = [
        'raw_material_cost'=>'raw_material_cost_per_pack', 'processing_labour_cost'=>'processing_cost_per_pack',
        'packaging_cost'=>'packaging_cost_per_pack', 'preparation_cost'=>'prep_cost_per_pack',
        'other_product_cost'=>'other_cost_per_pack',
    ];

    public static function source(array $range, ?array $scope, string $view): array
    {
        return $scope === null
            ? [WebsiteReports::paidCte(), [$range['payment_start'], $range['payment_end']], 'paid', 'TRUE']
            : [...MarketingKpiWebsite::attributionCte($range, $scope, $view), 'classified', 'f.matched AND f.selected'];
    }

    /** Build a capture-scoped read model. All cost fields remain nullable. */
    public static function facts(array $range, ?array $scope, string $view, array $filters, ?array $cohort = null): array
    {
        [$sql, $params, $from, $qualifies] = self::source($range,$scope,$view);
        $criteria = $qualifies;
        $entryJoin = '';
        $age = 'NULL';
        $entryTime = 'NULL';
        if ($cohort !== null) {
            $sql .= ", entries AS (SELECT f.customer_id, f.captured_at AS first_capture FROM $from f
                WHERE f.customer_type='new' AND $qualifies AND f.captured_at >= ? AND f.captured_at < ?)";
            array_push($params,$cohort['from'],$cohort['to']);
            $entryJoin = 'JOIN entries e ON e.customer_id=f.customer_id';
            // Repeat orders belong to the customer cohort, independent of their later marketing touch.
            $criteria = 'f.captured_at >= e.first_capture AND f.captured_at < DATE_ADD(e.first_capture, INTERVAL ? DAY)';
            $params[] = $cohort['days'];
            $age = 'TIMESTAMPDIFF(DAY,e.first_capture,f.captured_at)';
            $entryTime = 'e.first_capture';
        }
        foreach (['order_id'=>'f.order_id','customer_type'=>'f.customer_type','zone_id'=>'o.delivery_zone_id'] as $name=>$column) {
            if (isset($filters[$name])) {
                $criteria .= " AND $column = ?";
                $params[] = $filters[$name];
            }
        }
        if (!empty($filters['partner_generated'])) {
            $criteria .= ' AND EXISTS (SELECT 1 FROM partner_order_attributions credited WHERE credited.order_id=f.order_id)';
        }

        $snapshot = OrderCostSnapshotService::tableReady();
        $expense = MarketingExpenseEvidence::ready();
        $partner = PartnerCommissionService::tablesReady();
        $snapshotJoin = $snapshot ? 'LEFT JOIN order_item_cost_snapshots s ON s.order_item_id=i.id AND s.order_id=i.order_id' : '';
        $usable = $snapshot ? "s.quantity=i.quantity AND s.cost_status='available'" : 'FALSE';
        $cost = $snapshot ? "CASE WHEN $usable THEN s.total_cost END" : 'NULL';
        $product = $snapshot ? 'COALESCE(s.product_id, v.product_id)' : 'v.product_id';
        $variant = $snapshot ? 'COALESCE(s.variant_id, i.variant_id)' : 'i.variant_id';
        $snapshotId = $snapshot ? 's.id' : 'NULL';
        $costMismatch = $snapshot ? '(s.id IS NOT NULL AND s.quantity <> i.quantity)' : 'FALSE';
        $components = [];
        $totalComponents = [];
        foreach (self::COMPONENTS as $alias => $field) {
            $val = $snapshot ? "CASE WHEN $usable THEN s.$field * s.quantity END" : 'NULL';
            $components[] = "$val AS $alias";
            $totalComponents[] = "IF(COUNT(l.$alias)=COUNT(l.line_id) AND COUNT(l.line_id)>0,SUM(l.$alias),NULL) AS $alias";
        }
        $expenseJoin = $expense ? "LEFT JOIN marketing_order_expense_evidence de ON de.id=(
                SELECT x.id FROM marketing_order_expense_evidence x WHERE x.order_id=o.id AND x.expense_kind='delivery' ORDER BY x.id DESC LIMIT 1)
            LEFT JOIN marketing_order_expense_evidence ge ON ge.id=(
                SELECT x.id FROM marketing_order_expense_evidence x WHERE x.order_id=o.id AND x.expense_kind='gateway' ORDER BY x.id DESC LIMIT 1)" : '';
        $deliveryCost = $expense ? 'de.amount_inr' : 'NULL';
        $gatewayCost = $expense ? 'ge.amount_inr' : 'NULL';
        $expenseAt = $expense ? "NULLIF(GREATEST(COALESCE(de.recorded_at_utc,'1000-01-01 00:00:00'),COALESCE(ge.recorded_at_utc,'1000-01-01 00:00:00')),'1000-01-01 00:00:00')" : 'NULL';
        $partnerJoin = $partner ? 'LEFT JOIN partner_order_attributions pa ON pa.order_id=o.id LEFT JOIN partner_commissions pc ON pc.order_id=o.id' : '';
        $commission = $partner ? "CASE WHEN pc.id IS NULL AND pa.order_id IS NULL THEN 0
            WHEN pc.review_required=1 OR pc.id IS NULL THEN NULL WHEN pc.status='cancelled' THEN 0
            ELSE GREATEST(0,pc.commission_paise - pc.reversed_paise)/100 END" : 'NULL';
        $partnerReview = $partner ? '(pc.review_required=1 OR (pa.order_id IS NOT NULL AND pc.id IS NULL))' : 'FALSE';
        $reversal = $partner ? 'COALESCE(pc.reversed_paise,0)/100' : 'NULL';
        $componentSelect = implode(",\n", $components);
        $componentSum = implode(",\n", $totalComponents);
        $terminalStatuses = "'" . implode("','", RefundCompletionService::terminalSuccessGatewayStatuses()) . "'";
        $sql .= ", eligible AS (
            SELECT f.order_id,f.id AS payment_id,f.customer_id,f.customer_type,f.captured_at,f.amount AS captured,
                f.amount_refunded_inr AS refunds,o.status AS order_status,o.order_number,o.subtotal AS gross_product_sales,
                o.discount_total AS discounts,o.coupon_discount,o.offer_discount,o.delivery_fee AS delivery_charged,
                o.grand_total,o.delivery_zone_id, $age AS cohort_age, $entryTime AS first_capture,
                CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(o.delivery_snapshot_json,'$.distance_km')),'null') AS DECIMAL(12,4)) AS snapshot_distance_km,
                CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(o.delivery_snapshot_json,'$.free_delivery_threshold')),'null') AS DECIMAL(12,2)) AS snapshot_free_threshold,
                $deliveryCost AS delivery_expense, $gatewayCost AS gateway_charges, $expenseAt AS expense_freshness,
                $commission AS partner_commissions, $reversal AS partner_reversals, COALESCE($partnerReview,FALSE) AS partner_review
            FROM $from f JOIN orders o ON o.id=f.order_id $entryJoin $expenseJoin $partnerJoin
            WHERE o.currency='INR' AND $criteria
        ), completed_requests AS (
            SELECT pr.refund_request_id, e.order_id, SUM(pr.amount_inr) AS verified
            FROM eligible e JOIN payment_refunds pr ON pr.payment_id=e.payment_id AND pr.completed_at IS NOT NULL
                AND LOWER(pr.gateway_status) IN ($terminalStatuses)
            JOIN refund_requests rr ON rr.id=pr.refund_request_id AND rr.order_id=e.order_id AND rr.status='refunded'
            GROUP BY pr.refund_request_id,e.order_id
        ), request_lines AS (
            SELECT c.refund_request_id,c.order_id, SUM(r.amount_inr) AS allocated, c.verified,
                SUM(i.order_id <> c.order_id OR r.amount_inr < 0) AS invalid
            FROM completed_requests c JOIN refund_request_items r ON r.refund_request_id=c.refund_request_id
            JOIN order_items i ON i.id=r.order_item_id GROUP BY c.refund_request_id,c.order_id,c.verified
        ), line_refunds AS (
            SELECT r.order_item_id,SUM(r.amount_inr) AS item_refund
            FROM request_lines q JOIN refund_request_items r ON r.refund_request_id=q.refund_request_id
            WHERE q.allocated<=q.verified AND q.invalid=0 GROUP BY r.order_item_id
        ), line_base AS (
            SELECT e.order_id,i.id AS line_id,i.line_total AS line_sales,i.quantity,i.product_name,i.variant_name,
                $product AS product_id, $variant AS variant_id, $snapshotId AS snapshot_id,
                $costMismatch AS quantity_mismatch, $cost AS historical_product_cost,
                $componentSelect, COALESCE(r.item_refund,0) AS documented_refund,
                SUM(i.line_total) OVER (PARTITION BY e.order_id ORDER BY i.id) AS running_sales,
                SUM(i.line_total) OVER (PARTITION BY e.order_id) AS total_line_sales,
                MIN(i.line_total) OVER (PARTITION BY e.order_id) AS smallest_line
            FROM eligible e JOIN order_items i ON i.order_id=e.order_id $snapshotJoin
            LEFT JOIN product_variants v ON v.id=i.variant_id LEFT JOIN line_refunds r ON r.order_item_id=i.id
        ), line_allocated AS (
            SELECT l.*, CASE
                WHEN e.discounts=0 AND l.smallest_line>=0 AND l.total_line_sales=e.gross_product_sales THEN 0
                WHEN l.smallest_line>=0 AND l.total_line_sales=e.gross_product_sales AND l.total_line_sales>0
                    AND e.discounts BETWEEN 0 AND e.gross_product_sales THEN
                    ROUND(e.discounts*l.running_sales/l.total_line_sales,2) -
                    ROUND(e.discounts*(l.running_sales-l.line_sales)/l.total_line_sales,2)
                END AS line_discount
            FROM line_base l JOIN eligible e ON e.order_id=l.order_id
        ), line_totals AS (
            SELECT e.order_id, COUNT(l.line_id) AS item_lines, COUNT(l.snapshot_id) AS snapshots_found,
                COALESCE(SUM(l.quantity_mismatch),0) AS quantity_mismatch_lines,
                COUNT(l.historical_product_cost) AS costed_lines, SUM(l.historical_product_cost) AS known_product_cost,
                IF(COUNT(l.historical_product_cost)=COUNT(l.line_id) AND COUNT(l.line_id)>0,SUM(l.historical_product_cost),NULL) AS historical_product_cost,
                SUM(l.quantity) AS units, SUM(l.documented_refund) AS item_refunds, SUM(l.line_sales) AS line_sales,
                COALESCE(SUM(l.documented_refund>l.line_sales-l.line_discount OR l.line_discount IS NULL),0) AS invalid_lines,
                $componentSum
            FROM eligible e LEFT JOIN line_allocated l ON l.order_id=e.order_id GROUP BY e.order_id
        ), reconciled AS (
            SELECT e.*, t.item_lines,t.snapshots_found,t.costed_lines,t.quantity_mismatch_lines,t.known_product_cost,t.historical_product_cost,t.units,
                t.raw_material_cost,t.processing_labour_cost,t.packaging_cost,t.preparation_cost,t.other_product_cost,
                e.captured-e.refunds AS refund_adjusted_revenue,
                IF(t.item_lines>0 AND t.line_sales=e.gross_product_sales AND t.invalid_lines=0 AND t.item_refunds<=e.refunds,t.item_refunds,0) AS allocated_product_refunds,
                (e.grand_total=e.captured AND e.gross_product_sales-e.discounts+e.delivery_charged=e.captured
                    AND e.discounts BETWEEN 0 AND e.gross_product_sales AND e.delivery_charged>=0
                    AND e.refunds BETWEEN 0 AND e.captured AND (t.item_lines=0 OR (t.line_sales=e.gross_product_sales AND t.invalid_lines=0))) AS reconciled,
                (e.refunds=e.captured AND e.captured>0) AS fully_refunded
            FROM eligible e JOIN line_totals t ON t.order_id=e.order_id
        ), order_values AS (
            SELECT r.*, refunds-allocated_product_refunds AS unallocated_refunds, gross_product_sales-discounts AS net_product_before_refunds,
                CASE WHEN reconciled AND fully_refunded THEN 0
                     WHEN reconciled AND refunds=allocated_product_refunds THEN gross_product_sales-discounts-allocated_product_refunds END AS net_product_sales,
                CASE WHEN reconciled AND fully_refunded THEN 0 WHEN reconciled AND refunds=allocated_product_refunds THEN delivery_charged END AS delivery_retained,
                CASE WHEN reconciled THEN refund_adjusted_revenue-historical_product_cost-delivery_expense-gateway_charges-partner_commissions END AS contribution_before_ads
            FROM reconciled r
        ), product_values AS (
            SELECT l.*, v.customer_type, v.captured_at,
                CASE WHEN v.reconciled AND v.fully_refunded THEN 0
                    WHEN v.reconciled AND v.unallocated_refunds=0 THEN l.line_sales-l.line_discount-l.documented_refund END AS line_net_sales,
                CASE WHEN v.reconciled THEN l.documented_refund END AS confirmed_line_refunds
            FROM line_allocated l JOIN order_values v ON v.order_id=l.order_id
        )";
        return [$sql,$params,['expense_evidence'=>$expense,'cost_snapshots'=>$snapshot,'partner_ledger'=>$partner]];
    }
}

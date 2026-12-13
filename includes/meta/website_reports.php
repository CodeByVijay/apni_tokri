<?php

declare(strict_types=1);

/** Read-only website reporting. All bounded ranges are inclusive dates in the application timezone. */
final class WebsiteReports
{
    private const DIMENSIONS = [
        'source' => '$.source', 'medium' => '$.medium', 'campaign' => '$.tags.utm_campaign',
        'utm_id' => '$.tags.utm_id', 'campaign_id' => '$.tags.campaign_id', 'adset_id' => '$.tags.adset_id', 'ad_id' => '$.tags.ad_id',
        'landing_path' => '$.landing_path', 'platform' => '$.tags.site_source_name', 'placement' => '$.tags.placement',
    ];

    public static function range(string $from, string $to): array
    {
        $zone = new DateTimeZone((string) (App::config()['app']['timezone'] ?? 'Asia/Kolkata'));
        $a = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $b = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
        if (!$a || !$b || $a->format('Y-m-d') !== $from || $b->format('Y-m-d') !== $to
            || $a->diff($b)->invert || $a->diff($b)->days >= 90) {
            throw new InvalidArgumentException('Choose a date range of 1–90 days.');
        }
        $end = $b->modify('+1 day');
        $days = $a->diff($end)->days;
        $utc = new DateTimeZone('UTC');
        // Database::connect uses +05:30. Legacy captured_at is stored in that connection's clock.
        $paymentZone = new DateTimeZone('+05:30');
        return [
            'from' => $from, 'to' => $to, 'timezone' => $zone->getName(),
            'utc_start' => $a->setTimezone($utc)->format('Y-m-d H:i:s'),
            'utc_end' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
            'payment_start' => $a->setTimezone($paymentZone)->format('Y-m-d H:i:s'),
            'payment_end' => $end->setTimezone($paymentZone)->format('Y-m-d H:i:s'),
            'previous_from' => $a->modify('-' . $days . ' days')->format('Y-m-d'),
            'previous_to' => $a->modify('-1 day')->format('Y-m-d'),
        ];
    }

    private static function select(string $sql, array $params = []): array
    {
        $query = Database::pdo()->prepare($sql);
        $query->execute($params);
        return $query->fetchAll();
    }

    private static function captureCondition(string $alias): string
    {
        return "$alias.gateway IN ('cashfree','razorpay') AND $alias.status IN ('captured','refunded','partially_refunded')
            AND $alias.captured_at IS NOT NULL AND $alias.currency = 'INR' AND $alias.gateway_payment_id <> ''
            AND JSON_UNQUOTE(JSON_EXTRACT($alias.metadata_json, '$.payment_environment')) = 'production'";
    }

    /** Strict session cohort. Events must occur in stage order in the originating session. */
    public static function funnel(array $range): array
    {
        $stages = ['eligible_sessions','product_view','add_to_cart','checkout_started','delivery_quote_displayed','payment_initiated','paid_session'];
        $cte = "WITH cohort AS (
                    SELECT id, visitor_id, started_at FROM website_visits WHERE started_at >= ? AND started_at < ?
                )";
        $previous = 'cohort';
        $prior = '0';
        foreach (array_slice($stages, 1, -1) as $stage) {
            $cte .= ", $stage AS (
                SELECT s.*, (SELECT MIN(e.id) FROM website_funnel_events e
                    WHERE e.visit_id = s.id AND e.event_name = '$stage' AND e.id > $prior) AS stage_$stage
                FROM $previous s
            )";
            $previous = $stage;
            $prior = 'stage_' . $stage;
        }
        $condition = self::captureCondition('p');
        $cte .= ", complete AS (
            SELECT s.*, EXISTS (
                SELECT 1 FROM website_order_attribution a
                JOIN orders o ON o.id = a.order_id AND o.order_source = 'storefront'
                JOIN payments p ON p.order_id = o.id AND $condition
                JOIN website_funnel_events e ON e.visit_id = a.visit_id AND e.order_id = a.order_id
                    AND e.event_name = 'payment_initiated' AND e.id >= s.stage_payment_initiated
                WHERE a.visit_id = s.id
                    AND p.captured_at >= CONVERT_TZ(e.occurred_at, '+00:00', '+05:30')
                    AND p.captured_at < CONVERT_TZ(s.started_at + INTERVAL 7 DAY, '+00:00', '+05:30')
            ) AS paid_session FROM $previous s
        )";
        $select = ['COUNT(*) AS eligible_sessions', 'COUNT(DISTINCT visitor_id) AS unique_visitors'];
        foreach (array_slice($stages, 1, -1) as $stage) {
            $select[] = "COUNT(stage_$stage) AS $stage";
        }
        $select[] = 'COALESCE(SUM(paid_session), 0) AS paid_session';
        $counts = self::select($cte . ' SELECT ' . implode(',', $select) . ' FROM complete',
            [$range['utc_start'], $range['utc_end']])[0];
        $eligible = (int) $counts['eligible_sessions'];
        $funnel = [];
        $prior = null;
        foreach ($stages as $stage) {
            $count = $eligible > 0 ? (int) $counts[$stage] : null;
            $rate = $prior > 0 ? round(100 * $count / $prior, 2) : null;
            $funnel[] = ['stage' => $stage, 'count' => $count, 'rate' => $rate,
                'drop' => $prior > 0 ? round(100 * ($prior - $count) / $prior, 2) : null];
            $prior = $count;
        }
        $observed = self::select(
            "SELECT e.event_name, COUNT(DISTINCT e.visit_id) AS sessions, COUNT(DISTINCT v.visitor_id) AS visitors
             FROM website_visits v JOIN website_funnel_events e ON e.visit_id = v.id
             WHERE v.started_at >= ? AND v.started_at < ?
             AND e.event_name IN ('product_view','add_to_cart','checkout_started','delivery_quote_displayed','payment_initiated')
             GROUP BY e.event_name", [$range['utc_start'], $range['utc_end']]
        );
        return ['status' => $eligible > 0 ? 'partial' : 'unavailable',
            'reason' => $eligible > 0 ? 'consented_observations' : 'no_eligible_sessions',
            'unique_visitors' => $eligible > 0 ? (int) $counts['unique_visitors'] : null,
            'eligible_sessions' => $eligible ?: null, 'funnel' => $funnel, 'observed_stages' => $observed,
            'overall_conversion_rate' => $eligible > 0 ? round(100 * (int) $counts['paid_session'] / $eligible, 2) : null,
            'followup_complete' => strtotime($range['utc_end'] . ' UTC') + 7 * 86400 <= time()];
    }

    /** One verified capture selected per storefront order. */
    public static function paidCte(): string
    {
        $eligible = self::captureCondition('p');
        $prior = self::captureCondition('old_pay');
        return "WITH captures AS (
            SELECT p.id, p.order_id, o.customer_id, p.captured_at, p.amount, p.amount_refunded_inr,
                   o.status AS order_status, ROW_NUMBER() OVER (PARTITION BY p.order_id ORDER BY p.captured_at, p.id) AS row_rank
            FROM payments p JOIN orders o ON o.id = p.order_id AND o.order_source = 'storefront'
            WHERE $eligible AND p.captured_at >= ? AND p.captured_at < ?
        ), paid AS (
            SELECT c.*, CASE WHEN c.customer_id IS NULL THEN NULL WHEN EXISTS (
                SELECT 1 FROM orders older JOIN payments old_pay ON old_pay.order_id = older.id AND $prior
                WHERE older.customer_id = c.customer_id AND older.order_source = 'storefront'
                    AND (old_pay.captured_at < c.captured_at OR (old_pay.captured_at = c.captured_at AND old_pay.id < c.id))
            ) THEN 'returning' ELSE 'new' END AS customer_type
            FROM captures c WHERE row_rank = 1 AND NOT EXISTS (
                SELECT 1 FROM payments old_pay WHERE old_pay.order_id = c.order_id AND $prior
                    AND (old_pay.captured_at < c.captured_at OR (old_pay.captured_at = c.captured_at AND old_pay.id < c.id))
            )
        )";
    }

    private static function paidFilters(array $filters): array
    {
        $clauses = [];
        $values = [];
        foreach (self::DIMENSIONS as $name => $path) {
            if (!array_key_exists($name, $filters) || $filters[$name] === '') {
                continue;
            }
            $value = $filters[$name];
            if (!is_string($value) || strlen($value) > 180 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Invalid attribution filter.');
            }
            $clauses[] = "JSON_UNQUOTE(JSON_EXTRACT(a.last_touch, '$path')) = ?";
            $values[] = $value;
        }
        foreach (['product_id', 'variant_id'] as $id) {
            if (!isset($filters[$id])) {
                continue;
            }
            $value = filter_var($filters[$id], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value === false) {
                throw new InvalidArgumentException('Invalid product or variant ID.');
            }
            $column = $id === 'product_id' ? 'pv.product_id' : 'oi.variant_id';
            $clauses[] = "EXISTS (SELECT 1 FROM order_items oi LEFT JOIN product_variants pv ON pv.id = oi.variant_id
                WHERE oi.order_id = f.order_id AND $column = ?)";
            $values[] = $value;
        }
        foreach (['device_category' => ['webview','tablet','mobile','desktop'], 'customer_type' => ['new','returning']] as $key => $allowed) {
            if (!isset($filters[$key])) {
                continue;
            }
            if (!in_array($filters[$key], $allowed, true)) {
                throw new InvalidArgumentException('Invalid device or customer filter.');
            }
            $clauses[] = ($key === 'device_category' ? 'v.' : 'f.') . "$key = ?";
            $values[] = $filters[$key];
        }
        return [$clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses), $values];
    }

    private static function offset(int $page, int $limit): int
    {
        if ($page < 1 || $page > 100 || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Invalid report pagination.');
        }
        return ($page - 1) * $limit;
    }

    public static function paidOrders(array $range, array $filters, int $page, int $limit): array
    {
        [$where, $values] = self::paidFilters($filters);
        $params = [$range['payment_start'], $range['payment_end'], ...$values];
        $base = ' FROM paid f LEFT JOIN website_order_attribution a ON a.order_id = f.order_id
            LEFT JOIN website_visits v ON v.id = a.visit_id' . $where;
        $identified = "JSON_TYPE(JSON_EXTRACT(a.last_touch, '$.source')) = 'STRING'
            AND JSON_TYPE(JSON_EXTRACT(a.last_touch, '$.medium')) = 'STRING'";
        $totals = self::select(self::paidCte() . " SELECT COUNT(*) AS paid_orders,
            COUNT(DISTINCT f.customer_id) AS purchasing_customers, COUNT(a.order_id) AS observed_orders,
            COUNT(CASE WHEN $identified THEN 1 END) AS attributed_orders,
            COUNT(a.last_touch) - COUNT(CASE WHEN $identified THEN 1 END) AS partial_attribution_orders,
            COALESCE(SUM(f.amount),0) AS gross_paid_inr,
            COALESCE(SUM(f.amount_refunded_inr),0) AS confirmed_refund_inr,
            COALESCE(SUM(f.order_status = 'cancelled'),0) AS cancelled_orders" . $base, $params)[0];
        $offset = self::offset($page, $limit);
        $rows = self::select(self::paidCte() . " SELECT f.order_id, CONVERT_TZ(f.captured_at, '+05:30', '+00:00') AS paid_at_utc,
            f.customer_type, f.order_status, f.amount AS gross_paid_inr, f.amount_refunded_inr AS confirmed_refund_inr,
            a.first_touch, a.last_touch, a.current_touch, v.device_category,
            CASE WHEN $identified THEN 'attributed' WHEN a.last_touch IS NOT NULL THEN 'partial_attribution'
                WHEN COALESCE(a.marketing_observed, 0) = 0 THEN 'unknown' ELSE 'no_eligible_touch' END AS attribution_status"
            . $base . " ORDER BY f.captured_at DESC, f.order_id DESC LIMIT $limit OFFSET $offset", $params);
        foreach ($rows as &$row) {
            foreach (['first_touch','last_touch','current_touch'] as $key) {
                $row[$key] = json_decode((string) ($row[$key] ?? ''), true);
            }
        }
        unset($row);
        $comparison = self::range($range['previous_from'], $range['previous_to']);
        $previous = self::select(self::paidCte() . " SELECT COUNT(*) AS paid_orders,
            COUNT(CASE WHEN $identified THEN 1 END) AS attributed_orders, COALESCE(SUM(f.amount),0) AS gross_paid_inr" . $base,
            [$comparison['payment_start'], $comparison['payment_end'], ...$values])[0];
        return ['status' => 'partial', 'reason' => 'consent_and_verified_capture_coverage',
            'totals' => $totals, 'previous' => $previous, 'page' => $page, 'page_size' => $limit, 'rows' => $rows];
    }

    public static function acquisition(array $range, array $filters): array
    {
        [$where, $values] = self::paidFilters($filters);
        $data = self::select(self::paidCte() . ", customers AS (
                SELECT f.customer_id, MAX(f.customer_type = 'new') AS first_purchase, COUNT(*) AS orders
                FROM paid f LEFT JOIN website_order_attribution a ON a.order_id = f.order_id
                LEFT JOIN website_visits v ON v.id = a.visit_id $where
                GROUP BY f.customer_id
            )
            SELECT COALESCE(SUM(CASE WHEN customer_id IS NOT NULL AND first_purchase = 1 THEN 1 ELSE 0 END),0) AS new_customers,
                   COALESCE(SUM(CASE WHEN customer_id IS NOT NULL AND first_purchase = 0 THEN 1 ELSE 0 END),0) AS returning_customers,
                   COALESCE(SUM(CASE WHEN customer_id IS NULL THEN orders ELSE 0 END),0) AS orders_without_customer
            FROM customers", [$range['payment_start'], $range['payment_end'], ...$values]);
        return ['status' => 'partial', 'totals' => $data[0]];
    }

    public static function products(array $range, array $filters, int $page, int $limit, array $itemIds = []): array
    {
        $by = ($filters['group_by'] ?? 'product') === 'variant' ? 'variant_id' : 'product_id';
        $offset = self::offset($page, $limit);
        $id = null;
        if (isset($filters[$by])) {
            $id = filter_var($filters[$by], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new InvalidArgumentException('Invalid product or variant ID.');
            }
        }
        $itemIds = $id !== null ? [$id] : ProductRepository::normalizePositiveIntIds($itemIds);
        $idCondition = $itemIds === [] ? '' : ' WHERE ids.item_id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ')';
        $purchaseColumn = $by === 'variant_id' ? 'i.variant_id' : 'pv.product_id';
        $historicalProduct = $by === 'variant_id' ? 'IF(COUNT(DISTINCT product_id) = 1, MIN(product_id), NULL)' : 'NULL';
        $variantJoin = $by === 'variant_id' ? 'LEFT JOIN product_variants v ON v.id = ids.item_id' : 'LEFT JOIN product_variants v ON FALSE';
        $productId = $by === 'variant_id' ? 'COALESCE(v.product_id, a.historical_product_id)' : 'ids.item_id';
        $rows = self::select(self::paidCte() . ", activity AS (
            SELECT $by AS item_id,
                $historicalProduct AS historical_product_id,
                COUNT(DISTINCT CASE WHEN event_name = 'product_view' THEN visit_id END) AS viewing_sessions,
                COUNT(DISTINCT CASE WHEN event_name = 'add_to_cart' THEN visit_id END) AS cart_sessions,
                COUNT(DISTINCT CASE WHEN event_name = 'add_to_cart' AND EXISTS (
                    SELECT 1 FROM website_funnel_events seen WHERE seen.visit_id = ev.visit_id
                        AND seen.event_name = 'product_view' AND seen.$by = ev.$by AND seen.id < ev.id
                        AND seen.occurred_at >= ? AND seen.occurred_at < ?
                ) THEN visit_id END) AS viewers_that_added,
                COUNT(DISTINCT CASE WHEN event_name = 'variant_selection' THEN visit_id END) AS selection_sessions,
                SUM(event_name = 'product_unavailable' OR event_name = 'insufficient_stock') AS unavailable_events
            FROM website_funnel_events ev WHERE occurred_at >= ? AND occurred_at < ? AND $by IS NOT NULL
              AND event_name IN ('product_view','add_to_cart','variant_selection','product_unavailable','insufficient_stock')
            GROUP BY $by
        ), purchased AS (
            SELECT $purchaseColumn AS item_id, COUNT(DISTINCT f.order_id) AS paid_orders, SUM(i.quantity) AS paid_units
            FROM paid f JOIN order_items i ON i.order_id = f.order_id
            LEFT JOIN product_variants pv ON pv.id = i.variant_id
            WHERE $purchaseColumn IS NOT NULL GROUP BY $purchaseColumn
        ), ids AS (SELECT item_id FROM activity UNION SELECT item_id FROM purchased)
        SELECT ids.item_id, COALESCE(a.viewing_sessions,0) AS viewing_sessions, COALESCE(a.cart_sessions,0) AS cart_sessions,
            COALESCE(a.viewers_that_added,0) AS viewers_that_added,
            ROUND(100 * a.viewers_that_added / NULLIF(a.viewing_sessions,0),2) AS view_to_cart_rate,
            COALESCE(a.selection_sessions,0) AS selection_sessions, COALESCE(a.unavailable_events,0) AS unavailable_events,
            COALESCE(p.paid_orders,0) AS paid_orders, COALESCE(p.paid_units,0) AS paid_units,
            $productId AS product_id, catalog.id AS catalog_product_id, catalog.category_id, catalog.name AS product_name,
            catalog.status AS product_status, v.name AS variant_label, v.is_active AS variant_active, v.stock_qty AS variant_stock,
            EXISTS (SELECT 1 FROM product_variants stock WHERE stock.product_id = catalog.id
                AND stock.is_active = 1 AND stock.stock_qty > 0) AS in_stock
        FROM ids LEFT JOIN activity a ON a.item_id = ids.item_id LEFT JOIN purchased p ON p.item_id = ids.item_id
        $variantJoin LEFT JOIN products catalog ON catalog.id = $productId"
        . $idCondition . " ORDER BY viewing_sessions DESC, ids.item_id LIMIT $limit OFFSET $offset",
            [$range['payment_start'], $range['payment_end'], $range['utc_start'], $range['utc_end'], $range['utc_start'], $range['utc_end'], ...$itemIds]);
        $images = ProductRepository::thumbnailsByProductIds(array_column($rows, 'catalog_product_id'));
        foreach ($rows as &$row) {
            $variant = $by === 'variant_id';
            $row['product_id'] = $row['product_id'] === null ? null : (int) $row['product_id'];
            $row['variant_id'] = $variant ? (int) $row['item_id'] : null;
            $row['thumbnail_url'] = $images[(int) $row['catalog_product_id']] ?? null;
            $row['availability_status'] = match (true) {
                $row['catalog_product_id'] === null, $variant && $row['variant_active'] === null => 'deleted_or_unknown',
                !ProductRepository::isPubliclyVisibleRow(['status' => $row['product_status'], 'category_id' => $row['category_id']]),
                $variant && !(bool) $row['variant_active'] => 'unavailable',
                !(bool) ($variant ? $row['variant_stock'] > 0 : $row['in_stock']) => 'out_of_stock',
                default => 'available',
            };
            unset($row['catalog_product_id'], $row['category_id'], $row['variant_active'], $row['variant_stock'], $row['in_stock']);
        }
        unset($row);
        return ['status' => $rows === [] ? 'unavailable' : 'partial', 'unit' => $by, 'rows' => $rows,
            'page' => $page, 'page_size' => $limit];
    }

    public static function diagnostics(array $range, string $type): array
    {
        $events = match ($type) {
            'delivery' => ['delivery_serviceability_checked','delivery_not_serviceable','delivery_quote_displayed','minimum_order_not_met'],
            'checkout' => ['checkout_validation_failure','coupon_applied','coupon_rejected','otp_request_failure','otp_verification_failure','insufficient_stock','product_unavailable'],
            'payment' => ['payment_initiated','payment_failed','payment_cancelled','order_cancelled','confirmed_refund'],
            default => throw new InvalidArgumentException('Unknown diagnostic report.'),
        };
        $marks = implode(',', array_fill(0, count($events), '?'));
        $rows = self::select("SELECT event_name, reason, COUNT(*) AS event_count, COUNT(DISTINCT visit_id) AS sessions
            FROM website_funnel_events WHERE occurred_at >= ? AND occurred_at < ? AND event_name IN ($marks)
            GROUP BY event_name, reason ORDER BY event_name, reason", [$range['utc_start'], $range['utc_end'], ...$events]);
        $cohort = (int) self::select('SELECT COUNT(*) AS eligible FROM website_visits
            WHERE started_at >= ? AND started_at < ?', [$range['utc_start'], $range['utc_end']])[0]['eligible'];
        $response = ['status' => $rows !== [] || $cohort > 0 ? 'partial' : 'unavailable',
            'events' => $rows, 'eligible_sessions_started' => $cohort ?: null,
            'total_observed_events' => $rows !== [] || $cohort > 0 ? array_sum(array_column($rows, 'event_count')) : null];
        if ($type === 'delivery') {
            $eligible = self::captureCondition('p');
            $response['quote_outcomes'] = self::select("SELECT q.zone_id, q.band_min_m, q.band_max_m, q.amount_paise AS fee_paise,
                q.free_delivery, q.minimum_met, COUNT(*) AS quotes, AVG(q.cart_value_paise) AS mean_cart_value_paise,
                MIN(q.cart_value_paise) AS min_cart_value_paise, MAX(q.cart_value_paise) AS max_cart_value_paise,
                COUNT(DISTINCT q.visit_id) AS quote_sessions,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM website_funnel_events e
                    WHERE e.visit_id = q.visit_id AND e.event_name = 'payment_initiated' AND e.id > q.id
                      AND e.occurred_at < q.occurred_at + INTERVAL 7 DAY) THEN q.visit_id END) AS progressed_sessions,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM website_order_attribution a
                    JOIN payments p ON p.order_id = a.order_id AND $eligible
                    WHERE a.visit_id = q.visit_id AND a.created_at >= q.occurred_at
                      AND p.captured_at < CONVERT_TZ(q.occurred_at + INTERVAL 7 DAY, '+00:00', '+05:30')
                      AND p.captured_at >= CONVERT_TZ(q.occurred_at, '+00:00', '+05:30')) THEN q.visit_id END) AS paid_sessions
                FROM website_funnel_events q WHERE event_name = 'delivery_quote_displayed' AND occurred_at >= ? AND occurred_at < ?
                GROUP BY q.zone_id,q.band_min_m,q.band_max_m,q.amount_paise,q.free_delivery,q.minimum_met
                ORDER BY quotes DESC, q.zone_id, q.amount_paise LIMIT 100", [$range['utc_start'], $range['utc_end']]);
            $response['paid_orders_after_quote'] = (int) self::select(
                "SELECT COUNT(DISTINCT a.order_id) AS orders_after_quote FROM website_order_attribution a
                 JOIN payments p ON p.order_id = a.order_id AND $eligible
                 WHERE p.captured_at >= ? AND p.captured_at < ?
                 AND EXISTS (SELECT 1 FROM website_funnel_events q WHERE q.visit_id = a.visit_id
                    AND q.event_name = 'delivery_quote_displayed' AND q.occurred_at <= a.created_at
                    AND p.captured_at < CONVERT_TZ(q.occurred_at + INTERVAL 7 DAY, '+00:00', '+05:30'))",
                [$range['payment_start'], $range['payment_end']]
            )[0]['orders_after_quote'];
        }
        return $response;
    }

    public static function landingPages(array $range, int $page, int $limit, array $paths = []): array
    {
        $offset = self::offset($page, $limit);
        $condition = $paths === [] ? '' : ' AND landing_path IN (' . implode(',', array_fill(0, count($paths), '?')) . ')';
        $rows = self::select("SELECT landing_path, COUNT(*) AS eligible_sessions, COUNT(DISTINCT visitor_id) AS visitors
            FROM website_visits WHERE started_at >= ? AND started_at < ? $condition
            GROUP BY landing_path ORDER BY eligible_sessions DESC, landing_path LIMIT $limit OFFSET $offset",
            [$range['utc_start'], $range['utc_end'], ...$paths]);
        return ['status' => $rows === [] ? 'unavailable' : 'partial', 'rows' => $rows, 'page' => $page, 'page_size' => $limit];
    }
}

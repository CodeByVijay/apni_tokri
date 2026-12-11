<?php

declare(strict_types=1);

final class AdminOrderService
{
    public const PER_PAGE = 20;

    /** @var list<int> */
    public const PER_PAGE_OPTIONS = [20, 50, 100];

    /**
     * Explicit admin-driven transition map (current status => allowed targets).
     * Refund statuses are never targets — orders.status becomes refunded /
     * partially_refunded only inside RefundCompletionService after verified
     * refund processing. pending_payment exits only via cancellation or payment
     * failure; pending_payment -> confirmed happens solely in
     * PaymentService::completePayment after gateway-verified capture.
     *
     * @var array<string, list<string>>
     */
    private const ADMIN_TRANSITIONS = [
        OrderStatus::PENDING_PAYMENT => [OrderStatus::CANCELLED, OrderStatus::PAYMENT_FAILED],
        OrderStatus::PAYMENT_FAILED => [OrderStatus::CANCELLED],
        OrderStatus::CONFIRMED => [
            OrderStatus::ACCEPTED, OrderStatus::PREPARING, OrderStatus::READY,
            OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERED,
            OrderStatus::DELIVERY_EXCEPTION, OrderStatus::CANCELLED,
        ],
        OrderStatus::ACCEPTED => [
            OrderStatus::PREPARING, OrderStatus::READY, OrderStatus::OUT_FOR_DELIVERY,
            OrderStatus::DELIVERED, OrderStatus::DELIVERY_EXCEPTION, OrderStatus::CANCELLED,
        ],
        OrderStatus::PREPARING => [
            OrderStatus::READY, OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERED,
            OrderStatus::DELIVERY_EXCEPTION, OrderStatus::CANCELLED,
        ],
        OrderStatus::READY => [
            OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERED,
            OrderStatus::DELIVERY_EXCEPTION, OrderStatus::CANCELLED,
        ],
        OrderStatus::OUT_FOR_DELIVERY => [
            OrderStatus::DELIVERED, OrderStatus::DELIVERY_EXCEPTION, OrderStatus::CANCELLED,
        ],
        OrderStatus::DELIVERY_EXCEPTION => [
            OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERED, OrderStatus::CANCELLED,
        ],
        OrderStatus::DELIVERED => [],
        OrderStatus::CANCELLED => [],
        OrderStatus::PARTIALLY_REFUNDED => [],
        OrderStatus::REFUNDED => [],
    ];

    /** Statuses an admin is ever allowed to assign manually (targets). */
    public static function adminUpdatableStatuses(): array
    {
        return [
            OrderStatus::CONFIRMED,
            OrderStatus::ACCEPTED,
            OrderStatus::PREPARING,
            OrderStatus::READY,
            OrderStatus::OUT_FOR_DELIVERY,
            OrderStatus::DELIVERED,
            OrderStatus::CANCELLED,
            OrderStatus::DELIVERY_EXCEPTION,
            OrderStatus::PAYMENT_FAILED,
        ];
    }

    /**
     * Targets reachable from $currentStatus under ADMIN_TRANSITIONS.
     * Unknown/legacy current statuses may only be cancelled.
     *
     * @return list<string>
     */
    public static function allowedTargetsFor(string $currentStatus): array
    {
        $currentStatus = strtolower(trim($currentStatus));

        return self::ADMIN_TRANSITIONS[$currentStatus] ?? [OrderStatus::CANCELLED];
    }

    /**
     * Transition validation error, or null when the move is allowed.
     * Delivered additionally requires a verified paid payment_status —
     * offline-paid orders already carry payment_status='paid'.
     */
    public static function transitionViolation(string $fromStatus, string $toStatus, string $paymentStatus): ?string
    {
        $fromStatus = strtolower(trim($fromStatus));
        $toStatus = strtolower(trim($toStatus));
        $paymentStatus = strtolower(trim($paymentStatus));
        if (in_array($toStatus, [OrderStatus::REFUNDED, OrderStatus::PARTIALLY_REFUNDED], true)) {
            return 'Refund status is set automatically by verified refund processing and cannot be set manually.';
        }
        if (!in_array($toStatus, self::allowedTargetsFor($fromStatus), true)) {
            return 'Cannot move an order from "'
                . self::statusLabel($fromStatus) . '" to "' . self::statusLabel($toStatus) . '".';
        }
        if ($toStatus === OrderStatus::DELIVERED && $paymentStatus !== PaymentStatus::PAID) {
            return 'Delivered requires a verified paid order; record/verify payment first.';
        }

        return null;
    }

    /** @return array<string, string> */
    public static function refundFacetLabels(): array
    {
        return [
            '' => 'All orders',
            'cancelled' => 'Cancelled',
            'refund_approval' => 'Refund approval required',
            'refund_processing' => 'Refund processing',
            'refund_failed' => 'Refund failed',
            'refunded' => 'Refunded',
        ];
    }

    /**
     * @return array{sql: string, params: list<mixed>}|null
     */
    private static function refundFacetWhere(string $facet): ?array
    {
        $facet = trim($facet);
        if ($facet === '') {
            return null;
        }
        $req = [RefundStatus::REQUESTED, RefundStatus::UNDER_REVIEW];
        $proc = [RefundStatus::PROCESSING, RefundStatus::REFUND_INITIATED, RefundStatus::APPROVED];
        switch ($facet) {
            case 'cancelled':
                return ['sql' => 'o.status = ?', 'params' => [OrderStatus::CANCELLED]];
            case 'refund_approval':
                return [
                    'sql' => "EXISTS (SELECT 1 FROM refund_requests rr WHERE rr.order_id = o.id AND rr.status IN ('"
                        . implode("','", $req) . "'))",
                    'params' => [],
                ];
            case 'refund_processing':
                return [
                    'sql' => "EXISTS (SELECT 1 FROM refund_requests rr WHERE rr.order_id = o.id AND rr.status IN ('"
                        . implode("','", $proc) . "'))",
                    'params' => [],
                ];
            case 'refund_failed':
                return [
                    'sql' => "EXISTS (SELECT 1 FROM refund_requests rr WHERE rr.order_id = o.id AND rr.status = ?)",
                    'params' => [RefundStatus::REFUND_FAILED],
                ];
            case 'refunded':
                return [
                    'sql' => "EXISTS (SELECT 1 FROM refund_requests rr WHERE rr.order_id = o.id AND rr.status = ?)",
                    'params' => [RefundStatus::REFUNDED],
                ];
            default:
                return null;
        }
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function searchForAdmin(
        string $query,
        int $page = 1,
        int $perPage = 20,
        string $sortColumn = 'created_at',
        string $sortDirection = 'desc',
        string $refundFacet = '',
        string $orderSource = '',
        int $partnerId = 0
    ): array {
        if (!Install::isSchemaReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $where = ['1=1'];
        $params = [];
        $q = trim($query);
        if ($q !== '') {
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $statusLike = '%' . AdminServerList::escapeLike(str_replace(' ', '_', strtolower($q))) . '%';
            $where[] = '(o.order_number LIKE ? OR c.name LIKE ? OR c.mobile LIKE ? OR o.status LIKE ? OR o.status LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $statusLike;
        }
        $facet = self::refundFacetWhere($refundFacet);
        if ($facet !== null) {
            $where[] = $facet['sql'];
            foreach ($facet['params'] as $fp) {
                $params[] = $fp;
            }
        }
        $partnerReady = class_exists('PartnerPerformanceService') && PartnerPerformanceService::tablesReady($pdo);
        $partnerJoin = '';
        if ($partnerReady && (in_array($orderSource, ['direct', 'partner'], true) || $partnerId > 0)) {
            $partnerJoin = ' LEFT JOIN partner_order_attributions poa_f ON poa_f.order_id = o.id ';
            if ($orderSource === 'partner') {
                $where[] = 'poa_f.order_id IS NOT NULL';
            } elseif ($orderSource === 'direct') {
                $where[] = 'poa_f.order_id IS NULL';
            }
            if ($partnerId > 0) {
                $where[] = 'poa_f.creator_id = ?';
                $params[] = $partnerId;
            }
        }
        $whereSql = implode(' AND ', $where);
        $sortMap = [
            'created_at' => 'o.created_at',
            'placed_at' => 'COALESCE(o.placed_at, o.created_at)',
            'order_number' => 'o.order_number',
            'grand_total' => 'o.grand_total',
            'status' => 'o.status',
            'id' => 'o.id',
        ];
        $orderSql = AdminServerList::orderBySql($sortColumn, $sortDirection, $sortMap, 'created_at');
        $from = ' FROM orders o LEFT JOIN customers c ON c.id = o.customer_id' . $partnerJoin . ' WHERE ' . $whereSql;
        $countStmt = $pdo->prepare('SELECT COUNT(*)' . $from);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->prepare(
            'SELECT o.id, o.order_number, o.status, o.payment_status, o.grand_total,
                    o.placed_at, o.created_at,
                    c.name AS customer_name, c.mobile AS customer_mobile' . $from
            . ' ORDER BY ' . $orderSql . ', o.id DESC LIMIT ? OFFSET ?'
        );
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p);
        }
        $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $orderIds = array_values(array_filter(array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rawRows)));
        $refundSummaries = RefundRequestService::adminOrderListRefundSummaries($orderIds);
        $canPartnerView = Permission::can('partners.orders.view') || Permission::can('partners.accounts.view') || Permission::can('partners.commissions.view');
        $partnerSummaries = ($partnerReady && $canPartnerView)
            ? PartnerPerformanceService::batchOrderPartnerSummaries($orderIds)
            : [];
        $canPartnerProfile = Permission::can('partners.accounts.view');
        $partnerViewBase = url_base() . '/admin/partners/view.php?id=';
        $rows = [];
        $base = url_base() . '/admin/orders/view.php?id=';
        foreach ($rawRows as $row) {
            $customer = trim((string) ($row['customer_name'] ?? ''));
            $mobile = trim((string) ($row['customer_mobile'] ?? ''));
            if ($customer === '' && $mobile === '') {
                $customerLabel = 'Guest';
            } elseif ($customer !== '' && $mobile !== '') {
                $customerLabel = $customer . ' · ' . $mobile;
            } else {
                $customerLabel = $customer !== '' ? $customer : $mobile;
            }
            $statusLabel = self::statusLabel((string) ($row['status'] ?? ''));
            $oid = (int) ($row['id'] ?? 0);
            $refundLine = '';
            if (isset($refundSummaries[$oid])) {
                $sum = $refundSummaries[$oid];
                $lbl = (string) ($sum['label'] ?? '');
                if ($lbl !== '') {
                    $statusLabel = $lbl;
                }
                $rn = (string) ($sum['request_number'] ?? '');
                $amt = isset($sum['amount']) ? catalogue_format_price((float) $sum['amount']) : '';
                if ($rn !== '' && $amt !== '') {
                    $refundLine = $rn . ' · ' . $amt;
                }
            }
            $sourceHtml = '<span class="at-muted text-xs">Direct</span>';
            if (isset($partnerSummaries[$oid])) {
                $ps = $partnerSummaries[$oid];
                $pName = Security::escape((string) ($ps['partner_name'] ?? 'Partner'));
                $pLink = $canPartnerProfile
                    ? '<a class="underline font-semibold" href="' . Security::escape($partnerViewBase . (int) $ps['creator_id']) . '">' . $pName . '</a>'
                    : '<strong>' . $pName . '</strong>';
                $meth = ucfirst((string) ($ps['attribution_source'] ?? ''));
                $commInfo = '';
                if ($ps['commission_paise'] !== null) {
                    $netP = max(0, (int) $ps['commission_paise'] - (int) ($ps['reversed_paise'] ?? 0));
                    $commInfo = '<br><span class="text-xs at-muted">₹' . Security::escape(PartnerCommissionService::paiseToInr($netP))
                        . ' · ' . Security::escape(ucwords(str_replace('_', ' ', (string) ($ps['commission_status'] ?? '')))) . '</span>';
                }
                $sourceHtml = '<span class="text-xs"><span class="font-semibold">Partner</span> (' . Security::escape($meth) . ')<br>' . $pLink . $commInfo . '</span>';
            }
            $rows[] = [
                'id' => (string) ($row['order_number'] ?? ''),
                'customer' => $customerLabel,
                'source' => $sourceHtml,
                'status' => $statusLabel,
                'refund' => $refundLine !== '' ? $refundLine : '—',
                'total' => catalogue_format_price((float) ($row['grand_total'] ?? 0)),
                'actions' => admin_action_edit_link($base . $oid, 'View order'),
            ];
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function listForAdmin(int $page = 1): array
    {
        $result = self::searchForAdmin('', $page, self::PER_PAGE);

        return ['rows' => $result['rows'], 'total' => $result['total']];
    }

    /** @return array<string, mixed>|null */
    public static function findById(int $orderId): ?array
    {
        if ($orderId <= 0 || !Install::isSchemaReady()) {
            return null;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT o.*, c.name AS customer_name, c.mobile AS customer_mobile, c.email AS customer_email,
                    a.label AS address_label, a.line1, a.line2, a.city, a.state, a.pincode
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             LEFT JOIN customer_addresses a ON a.id = o.customer_address_id
             WHERE o.id = ? LIMIT 1'
        );
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return null;
        }

        $itemsStmt = $pdo->prepare(
            'SELECT oi.id AS order_item_id, oi.variant_id, oi.product_name, oi.variant_name, oi.sku,
                    oi.quantity, oi.unit_price, oi.line_total,
                    pv.product_id,
                    (SELECT pi.file_path FROM product_images pi
                     INNER JOIN product_variants pv2 ON pv2.product_id = pi.product_id
                     WHERE pv2.id = oi.variant_id
                     ORDER BY pi.is_primary DESC, pi.sort_order ASC, pi.id ASC LIMIT 1) AS image_path
             FROM order_items oi
             LEFT JOIN product_variants pv ON pv.id = oi.variant_id
             WHERE oi.order_id = ? ORDER BY oi.id ASC'
        );
        $itemsStmt->execute([$orderId]);
        $items = [];
        foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $items[] = [
                'order_item_id' => (int) ($it['order_item_id'] ?? 0),
                'variant_id' => isset($it['variant_id']) ? (int) $it['variant_id'] : null,
                'product_id' => isset($it['product_id']) ? (int) $it['product_id'] : null,
                'name' => (string) $it['product_name'],
                'variant' => (string) $it['variant_name'],
                'sku' => trim((string) ($it['sku'] ?? '')),
                'qty' => (int) $it['quantity'],
                'unit_price' => (float) $it['unit_price'],
                'line_total' => (float) $it['line_total'],
                'image' => (string) ($it['image_path'] ?? '') !== '' ? asset_url((string) $it['image_path']) : '',
            ];
        }

        $histStmt = $pdo->prepare(
            'SELECT h.status, h.note, h.created_at, h.admin_user_id, u.name AS admin_name
             FROM order_status_history h
             LEFT JOIN admin_users u ON u.id = h.admin_user_id
             WHERE h.order_id = ?
             ORDER BY h.created_at ASC, h.id ASC'
        );
        $histStmt->execute([$orderId]);
        $history = $histStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $deliveryId = null;
        $dStmt = $pdo->prepare('SELECT id FROM deliveries WHERE order_id = ? ORDER BY id DESC LIMIT 1');
        $dStmt->execute([$orderId]);
        $deliveryId = (int) ($dStmt->fetchColumn() ?: 0);
        if ($deliveryId <= 0) {
            $deliveryId = null;
        }

        $addressParts = array_filter([
            (string) ($order['line1'] ?? ''),
            (string) ($order['line2'] ?? ''),
            trim((string) ($order['city'] ?? '') . ', ' . (string) ($order['state'] ?? '')),
            (string) ($order['pincode'] ?? ''),
        ]);
        $addressLine = $addressParts !== [] ? implode(' — ', $addressParts) : '—';
        // Prefer the immutable order snapshot over the live (possibly later-edited) address row.
        $snapAddr = DeliveryAddressSnapshot::forOrder($order, $pdo);
        if ($snapAddr !== null && empty($snapAddr['legacy_order'])) {
            $snapLine = trim(AddressInput::fullAddress($snapAddr));
            if ($snapLine !== '') {
                $addressLine = $snapLine;
                $order['address_label'] = (string) ($snapAddr['label'] ?? $order['address_label'] ?? '');
            }
        }

        $deliverySlotId = isset($order['delivery_slot_id']) ? (int) $order['delivery_slot_id'] : 0;
        $slotResolved = DeliverySlotDisplay::resolveForOrder($order, $pdo);
        $deliverySlotLabel = (string) ($slotResolved['display_line'] ?? $slotResolved['label'] ?? '');
        $deliverySlotWindow = '';
        $deliverySlotTimes = (string) ($slotResolved['time_range'] ?? '');

        $base = [
            'id' => $orderId,
            'order_number' => (string) ($order['order_number'] ?? ''),
            'status' => (string) ($order['status'] ?? ''),
            'payment_status' => (string) ($order['payment_status'] ?? ''),
            'order_source' => (string) ($order['order_source'] ?? ''),
            'customer_name' => (string) ($order['customer_name'] ?? ''),
            'customer_mobile' => (string) ($order['customer_mobile'] ?? ''),
            'customer_email' => (string) ($order['customer_email'] ?? ''),
            'address_line' => $addressLine,
            'address_label' => (string) ($order['address_label'] ?? ''),
            'delivery_slot' => (string) ($order['delivery_slot'] ?? ''),
            'delivery_slot_id' => $deliverySlotId > 0 ? $deliverySlotId : null,
            'delivery_slot_label' => $deliverySlotLabel,
            'delivery_slot_window' => $deliverySlotWindow,
            'delivery_slot_times' => $deliverySlotTimes,
            'delivery_date' => (string) ($order['delivery_date'] ?? ''),
            'delivery_fee' => (float) ($order['delivery_fee'] ?? 0),
            'subtotal' => (float) ($order['subtotal'] ?? 0),
            'discount_total' => (float) ($order['discount_total'] ?? 0),
            'grand_total' => (float) ($order['grand_total'] ?? 0),
            'coupon_code' => $order['coupon_code'] ?? null,
            'placed_at' => (string) ($order['placed_at'] ?? $order['created_at'] ?? ''),
            'items' => $items,
            'history' => $history,
            'delivery_id' => $deliveryId,
        ];

        return AdminOrderDetailService::enrich($order, $base);
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public static function updateStatus(int $orderId, string $status, string $note): array
    {
        if ($orderId <= 0 || !Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Order not found.'];
        }
        $status = strtolower(trim($status));
        if ($status === '' || !in_array($status, OrderStatus::all(), true)) {
            return ['ok' => false, 'message' => 'Choose a valid order status.'];
        }
        $note = trim($note);
        if ($note === '') {
            $note = 'Status updated by admin';
        }

        Install::ensureConnection();
        $pdo = Database::pdo();
        $previous = '';
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare(
                'SELECT id, status, payment_status, order_number, order_source FROM orders WHERE id = ? LIMIT 1 FOR UPDATE'
            );
            $lock->execute([$orderId]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $pdo->rollBack();

                return ['ok' => false, 'message' => 'Order not found.'];
            }
            $previous = (string) ($row['status'] ?? '');
            if ($previous === $status && $note === 'Status updated by admin') {
                $pdo->rollBack();

                return ['ok' => false, 'message' => 'Status is already set to that value.'];
            }
            if ($previous !== $status) {
                $violation = self::transitionViolation(
                    $previous,
                    $status,
                    (string) ($row['payment_status'] ?? '')
                );
                if ($violation !== null) {
                    $pdo->rollBack();

                    return ['ok' => false, 'message' => $violation];
                }
            }
            $pdo->prepare('UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$status, $orderId]);
            $adminId = AdminAuth::id();
            $pdo->prepare(
                'INSERT INTO order_status_history (order_id, status, note, admin_user_id) VALUES (?, ?, ?, ?)'
            )->execute([$orderId, $status, $note, $adminId]);
            if (class_exists('PartnerCommissionService')) {
                if ($status === OrderStatus::DELIVERED) {
                    PartnerCommissionService::onOrderDelivered($pdo, $orderId);
                } elseif ($status === OrderStatus::CANCELLED) {
                    PartnerCommissionService::onOrderCancelled($pdo, $orderId);
                }
            }
            if (
                $status === OrderStatus::CANCELLED
                && $previous !== OrderStatus::CANCELLED
            ) {
                if (!OrderCancellationService::restoreInventoryForCancelledOrder($orderId, 'Order cancelled')) {
                    throw new RuntimeException('Could not restore inventory for cancelled order.');
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('AdminOrderService::updateStatus');

            return ['ok' => false, 'message' => 'Could not update order status.'];
        }

        if (Install::isSchemaReady() && AdminAuth::check()) {
            AuditLog::write('order.status_update', 'orders', (string) $orderId, [
                'from' => $previous,
                'to' => $status,
            ]);
        }

        if (Install::isSchemaReady()) {
            try {
                InvoiceService::syncForOrder($orderId);
            } catch (Throwable $e) {
                error_log('AdminOrderService::updateStatus invoice sync: ' . get_class($e));
            }
        }

        if ($previous !== $status && $status === OrderStatus::DELIVERED) {
            InvoiceEmailService::trySendWhenOrderDelivered($orderId);
        }

        if ($previous !== $status) {
            NotificationDispatcher::orderStatusChanged($orderId, $previous, $status);
        }

        if (
            $previous !== $status
            && $status === OrderStatus::CANCELLED
            && $previous !== OrderStatus::CANCELLED
        ) {
            OrderCancellationService::afterAdminMarkedCancelled($orderId, AdminAuth::id(), $note);
        }

        return ['ok' => true, 'message' => 'Order status updated.'];
    }

    public static function statusLabel(string $status): string
    {
        return ucwords(str_replace('_', ' ', $status));
    }
}

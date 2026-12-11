<?php

declare(strict_types=1);

/**
 * Admin automatic offers: validation, pickers, listing helpers, storefront preview (read-only).
 * Single target_id + scope model unchanged — no schema migration.
 */
final class OfferAdminService
{
    public const CUSTOMERS_ALL = 'all';
    public const CUSTOMERS_SELECTED = 'selected';

  private const SCOPES = ['store', 'category', 'product', 'variant', 'first_order'];

  private const STATUS_ACTIVE = 'active';
    private const STATUS_INACTIVE = 'inactive';
    private const STATUS_SCHEDULED = 'scheduled';
    private const STATUS_EXPIRED = 'expired';

    /**
     * @return array{total: int, active: int, scheduled: int, inactive: int, expired: int}
     */
    public static function countByStatus(): array
    {
        if (!Install::isSchemaReady()) {
            return ['total' => 0, 'active' => 0, 'scheduled' => 0, 'inactive' => 0, 'expired' => 0];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM offers')->fetchColumn();
        $inactive = (int) $pdo->query('SELECT COUNT(*) FROM offers WHERE is_active = 0')->fetchColumn();
        $scheduled = (int) $pdo->query(
            'SELECT COUNT(*) FROM offers WHERE is_active = 1 AND starts_at IS NOT NULL AND starts_at > NOW()'
        )->fetchColumn();
        $expired = (int) $pdo->query(
            'SELECT COUNT(*) FROM offers WHERE is_active = 1 AND ends_at IS NOT NULL AND ends_at < NOW()'
        )->fetchColumn();
        $active = (int) $pdo->query(
            'SELECT COUNT(*) FROM offers WHERE is_active = 1
             AND (starts_at IS NULL OR starts_at <= NOW())
             AND (ends_at IS NULL OR ends_at >= NOW())'
        )->fetchColumn();

        return [
            'total' => $total,
            'active' => $active,
            'scheduled' => $scheduled,
            'inactive' => $inactive,
            'expired' => $expired,
        ];
    }

    /** Live / scheduled / expired / inactive for one row (Asia/Kolkata DB timestamps). */
    public static function rowStatus(array $row): string
    {
        if (empty($row['is_active'])) {
            return self::STATUS_INACTIVE;
        }
        $now = time();
        if (!empty($row['starts_at'])) {
            $st = strtotime((string) $row['starts_at']);
            if ($st !== false && $st > $now) {
                return self::STATUS_SCHEDULED;
            }
        }
        if (!empty($row['ends_at'])) {
            $en = strtotime((string) $row['ends_at']);
            if ($en !== false && $en < $now) {
                return self::STATUS_EXPIRED;
            }
        }

        return self::STATUS_ACTIVE;
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_SCHEDULED => 'Scheduled',
            self::STATUS_EXPIRED => 'Expired',
            self::STATUS_INACTIVE => 'Inactive',
            default => 'Active',
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array{label: string, ok: bool, warning: ?string}
     */
    public static function targetSummary(array $row): array
    {
        $scope = (string) ($row['scope'] ?? 'store');
        $targetId = isset($row['target_id']) ? (int) $row['target_id'] : 0;
        if ($scope === 'store') {
            return ['label' => 'All products', 'ok' => true, 'warning' => null];
        }
        if ($scope === 'first_order') {
            return ['label' => 'First paid order', 'ok' => true, 'warning' => null];
        }
        if ($targetId <= 0) {
            return ['label' => '— (target missing)', 'ok' => false, 'warning' => 'Select a target for this scope.'];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        if ($scope === 'category') {
            $stmt = $pdo->prepare('SELECT name, status FROM categories WHERE id = ? LIMIT 1');
            $stmt->execute([$targetId]);
            $cat = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$cat) {
                return ['label' => 'Unknown category #' . $targetId, 'ok' => false, 'warning' => 'Category no longer exists.'];
            }
            $warn = ($cat['status'] ?? '') !== 'published' ? 'Category is not published.' : null;

            return ['label' => (string) $cat['name'], 'ok' => $warn === null, 'warning' => $warn];
        }
        if ($scope === 'product') {
            $stmt = $pdo->prepare('SELECT name, status FROM products WHERE id = ? LIMIT 1');
            $stmt->execute([$targetId]);
            $prod = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$prod) {
                return ['label' => 'Unknown product #' . $targetId, 'ok' => false, 'warning' => 'Product not found.'];
            }
            $warn = ($prod['status'] ?? '') !== 'published' ? 'Product is not published.' : null;

            return ['label' => (string) $prod['name'], 'ok' => $warn === null, 'warning' => $warn];
        }
        if ($scope === 'variant') {
            $stmt = $pdo->prepare(
                'SELECT v.name AS variant_name, v.is_active, p.name AS product_name
                 FROM product_variants v INNER JOIN products p ON p.id = v.product_id
                 WHERE v.id = ? LIMIT 1'
            );
            $stmt->execute([$targetId]);
            $v = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$v) {
                return ['label' => 'Unknown pack #' . $targetId, 'ok' => false, 'warning' => 'Pack size not found.'];
            }
            $label = (string) $v['product_name'] . ' — ' . (string) $v['variant_name'];
            $warn = empty($v['is_active']) ? 'This pack is inactive.' : null;

            return ['label' => $label, 'ok' => $warn === null, 'warning' => $warn];
        }

        return ['label' => '—', 'ok' => true, 'warning' => null];
    }

    /**
     * @return list<array{id: int, name: string, sku: string, is_active: bool}>
     */
    public static function variantProductId(int $variantId): ?int
    {
        if ($variantId <= 0) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT product_id FROM product_variants WHERE id = ? LIMIT 1');
        $stmt->execute([$variantId]);
        $pid = $stmt->fetchColumn();

        return $pid !== false ? (int) $pid : null;
    }

    /**
     * @return list<array{
     *   id: int, name: string, sku: string, is_active: bool, selectable: bool,
     *   selling_price: string, availability: string, unavailable_reason: string
     * }>
     */
    public static function variantsForProduct(int $productId, string $q = ''): array
    {
        if ($productId <= 0) {
            return [];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $params = [$productId];
        $where = 'v.product_id = ?';
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $where .= ' AND (v.name LIKE ? OR v.sku LIKE ?)';
            array_push($params, $like, $like);
        }
        $stmt = $pdo->prepare(
            "SELECT v.id, v.name, v.sku, v.is_active, v.price, v.sale_price, v.stock_qty,
                    p.status AS product_status
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE {$where}
             ORDER BY v.is_active DESC, v.sort_order, v.id
             LIMIT 50"
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $variantActive = !empty($r['is_active']);
            $published = (string) ($r['product_status'] ?? '') === 'published';
            $prices = catalogue_variant_prices($r);
            $selling = round((float) ($prices['display'] ?? 0), 2);
            $stock = (int) ($r['stock_qty'] ?? 0);
            $availability = $stock > 0 ? $stock . ' in stock' : 'Out of stock';
            $reason = '';
            if (!$variantActive) {
                $reason = 'Inactive pack — choose an active pack size';
            } elseif (!$published) {
                $reason = 'Product not published — pack unavailable for offers';
            }

            $out[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'sku' => (string) ($r['sku'] ?? ''),
                'is_active' => $variantActive,
                'selectable' => $variantActive && $published,
                'selling_price' => $selling > 0 ? number_format($selling, 2, '.', '') : '',
                'availability' => $availability,
                'unavailable_reason' => $reason,
            ];
        }

        return $out;
    }

    /** @return list<int> */
    public static function assignedCustomerIds(int $offerId): array
    {
        if ($offerId <= 0) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT customer_id FROM offer_customer_assignments WHERE offer_id = ?');
        $stmt->execute([$offerId]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ids[] = (int) $r['customer_id'];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{
     *   ok: bool, errors: array<string, string>, data: array<string, mixed>,
     *   customer_ids: list<int>, variant_product_id: int|null
     * }
     */
    public static function validateInput(array $post, ?int $offerId): array
    {
        Install::ensureConnection();
        $pdo = Database::pdo();
        $errors = [];

        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = 'Offer name is required.';
        } elseif (mb_strlen($name) > 191) {
            $errors['name'] = 'Name must be 191 characters or fewer.';
        }

        $scope = (string) ($post['scope'] ?? 'store');
        if (!in_array($scope, self::SCOPES, true)) {
            $scope = 'store';
        }

        $targetId = null;
        $variantProductId = isset($post['variant_product_id']) && $post['variant_product_id'] !== ''
            ? (int) $post['variant_product_id'] : null;

        if ($scope === 'store' || $scope === 'first_order') {
            $targetId = null;
        } elseif (in_array($scope, ['category', 'product', 'variant'], true)) {
            $tid = trim((string) ($post['target_id'] ?? ''));
            if ($tid === '' || !ctype_digit($tid) || (int) $tid <= 0) {
                $errors['target_id'] = match ($scope) {
                    'category' => 'Select a category.',
                    'product' => 'Select a product.',
                    default => 'Select a pack size.',
                };
            } else {
                $targetId = (int) $tid;
                if ($scope === 'category') {
                    $stmt = $pdo->prepare("SELECT id FROM categories WHERE id = ? AND status = 'published' LIMIT 1");
                    $stmt->execute([$targetId]);
                    if (!$stmt->fetchColumn()) {
                        $errors['target_id'] = 'Choose a published category.';
                    }
                } elseif ($scope === 'product') {
                    $stmt = $pdo->prepare("SELECT id FROM products WHERE id = ? AND status = 'published' LIMIT 1");
                    $stmt->execute([$targetId]);
                    if (!$stmt->fetchColumn()) {
                        $errors['target_id'] = 'Choose a published product.';
                    }
                } else {
                    $stmt = $pdo->prepare(
                        'SELECT v.id, v.product_id, v.is_active, p.status
                         FROM product_variants v INNER JOIN products p ON p.id = v.product_id
                         WHERE v.id = ? LIMIT 1'
                    );
                    $stmt->execute([$targetId]);
                    $vr = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$vr) {
                        $errors['target_id'] = 'That pack size was not found. Choose another.';
                    } else {
                        if (empty($vr['is_active'])) {
                            $errors['target_id'] = 'That pack size is inactive. Choose an active pack.';
                        } elseif (($vr['status'] ?? '') !== 'published') {
                            $errors['target_id'] = 'The product for this pack is not published.';
                        }
                        if ($variantProductId !== null && $variantProductId > 0
                            && (int) $vr['product_id'] !== $variantProductId) {
                            $errors['target_id'] = 'Pack size does not belong to the selected product.';
                        }
                    }
                }
            }
        }

        $type = (string) ($post['discount_type'] ?? '') === 'fixed' ? 'fixed' : 'percent';
        $valueRaw = trim((string) ($post['discount_value'] ?? ''));
        $value = 0.0;
        if ($valueRaw === '' || !is_numeric($valueRaw) || (float) $valueRaw <= 0) {
            $errors['discount_value'] = 'Enter a discount greater than 0.';
        } else {
            $value = round((float) $valueRaw, 2);
            if ($type === 'percent' && $value > 100) {
                $errors['discount_value'] = 'Percentage cannot exceed 100.';
            }
        }

        $min = self::optionalMoney($post, 'min_cart_value', 'Minimum cart', $errors);
        $maxDiscount = $type === 'percent'
            ? self::optionalMoney($post, 'max_discount', 'Maximum discount', $errors)
            : null;

        $window = OfferStorefront::parseAdminWindow($post);
        if (!$window['ok']) {
            foreach ($window['errors'] ?? [] as $k => $msg) {
                $errors[$k] = $msg;
            }
        }

        $priorityRaw = trim((string) ($post['priority'] ?? '0'));
        $priority = 0;
        if ($priorityRaw !== '' && !preg_match('/^-?\d{1,6}$/', $priorityRaw)) {
            $errors['priority'] = 'Priority must be a whole number.';
        } elseif ($priorityRaw !== '') {
            $priority = (int) $priorityRaw;
        }

        $custMode = (string) ($post['customer_mode'] ?? self::CUSTOMERS_ALL);
        if (!in_array($custMode, [self::CUSTOMERS_ALL, self::CUSTOMERS_SELECTED], true)) {
            $custMode = self::CUSTOMERS_ALL;
        }
        $customerIds = [];
        if ($custMode === self::CUSTOMERS_SELECTED) {
            $requested = self::idList($post['customer_ids'] ?? []);
            $customerIds = self::existingCustomerIds($requested);
            if ($customerIds === []) {
                $errors['customer_ids'] = 'Select at least one active customer, or choose “All customers”.';
            } elseif (count($customerIds) !== count(array_unique($requested))) {
                $errors['customer_ids'] = 'Some selected customers are missing or inactive. Remove them and try again.';
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'data' => [
                'name' => $name,
                'scope' => $scope,
                'target_id' => $targetId,
                'discount_type' => $type,
                'discount_value' => $value,
                'min_cart_value' => $min,
                'max_discount' => $maxDiscount,
                'starts_at' => $window['starts_at'] ?? null,
                'ends_at' => $window['ends_at'] ?? null,
                'priority' => $priority,
                'stack_with_coupons' => !empty($post['stack_with_coupons']) ? 1 : 0,
                'is_active' => !empty($post['is_active']) ? 1 : 0,
            ],
            'customer_ids' => $customerIds,
            'variant_product_id' => $variantProductId,
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, errors: array<string, string>, id?: int, message?: string}
     */
    public static function save(?int $offerId, array $post): array
    {
        $v = self::validateInput($post, $offerId);
        if (!$v['ok']) {
            return ['ok' => false, 'errors' => $v['errors']];
        }
        try {
            $id = OfferRepository::save($offerId, $v['data'], $v['customer_ids']);
        } catch (Throwable $e) {
            error_log('OfferAdminService::save: ' . $e->getMessage());

            return ['ok' => false, 'errors' => [], 'message' => 'Could not save offer.'];
        }

        return ['ok' => true, 'errors' => [], 'id' => $id];
    }

    /**
     * Customer-facing preview lines (does not persist or affect storefront).
     *
     * @param array<string, mixed> $state normalized form state
     * @return array<string, mixed>
     */
    public static function previewPayload(array $state): array
    {
        $scope = (string) ($state['scope'] ?? 'store');
        $type = (string) ($state['discount_type'] ?? 'percent');
        $value = (float) ($state['discount_value'] ?? 0);
        $headline = $type === 'percent'
            ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . '% OFF'
            : catalogue_format_price($value) . ' OFF';

        $row = [
            'id' => 0,
            'name' => (string) ($state['name'] ?? 'Special offer'),
            'scope' => $scope,
            'target_id' => $state['target_id'] ?? null,
            'discount_type' => $type,
            'discount_value' => $value,
            'max_discount' => $state['max_discount'] ?? null,
            'ends_at' => $state['ends_at'] ?? null,
        ];
        $target = self::targetSummary($row);
        $applyLabel = match ($scope) {
            'store' => 'All products in cart',
            'first_order' => 'All products — first paid order only',
            'category' => 'Products in: ' . $target['label'],
            'product' => $target['label'] . ' — all pack sizes',
            'variant' => $target['label'],
            default => 'Cart items',
        };

        $exampleFull = 500.0;
        $exampleEligible = in_array($scope, ['category', 'product', 'variant'], true) ? 300.0 : 500.0;
        $offerRow = [
            'discount_type' => $type,
            'discount_value' => $value,
            'max_discount' => $state['max_discount'] ?? null,
        ];
        $disc = PromotionService::discountFromRow($offerRow, $exampleEligible);
        $minRaw = $state['min_cart_value'] ?? null;
        $min = $minRaw !== null && $minRaw !== '' ? (float) $minRaw : null;
        $maxRaw = $state['max_discount'] ?? null;

        return [
            'name' => (string) ($state['name'] ?? 'Special offer'),
            'headline' => $headline,
            'apply_label' => $applyLabel,
            'target_ok' => $target['ok'],
            'target_warning' => $target['warning'],
            'min_cart' => $min,
            'max_discount' => $type === 'percent' && $maxRaw !== null && $maxRaw !== ''
                ? (float) $maxRaw : null,
            'auto_applied' => true,
            'stack_coupons' => !empty($state['stack_with_coupons']),
            'example_full_subtotal' => $exampleFull,
            'example_eligible_subtotal' => $exampleEligible,
            'example_discount' => $disc,
            'min_cart_note' => 'Minimum cart uses the whole cart value (all items), not only eligible products.',
        ];
    }

    /** @param array<string, mixed> $post */
    private static function optionalMoney(array $post, string $key, string $label, array &$errors): ?float
    {
        $raw = trim((string) ($post[$key] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (!is_numeric($raw) || (float) $raw < 0) {
            $errors[$key] = $label . ' must be a positive amount or blank.';

            return null;
        }

        return round((float) $raw, 2);
    }

    /** @param mixed $raw @return list<int> */
    private static function idList($raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/\s*,\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $out = [];
        foreach ((array) $raw as $v) {
            if ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0) {
                $out[(int) $v] = (int) $v;
            }
        }

        return array_values($out);
    }

    /** @param list<int> $ids @return list<int> */
    private static function existingCustomerIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $pdo = Database::pdo();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id FROM customers WHERE id IN ({$place}) AND is_active = 1");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $out[] = (int) $id;
        }

        return $out;
    }
}
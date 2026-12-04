<?php

declare(strict_types=1);

/** Storefront presentation for automatic offers (`offers` table) — eligibility remains PromotionService. */
final class OfferStorefront
{
    public const DISPLAY_TZ = ReportDateRange::TIMEZONE;

    /** @var list<array<string, mixed>>|null */
    private static ?array $visibleRowsCache = null;

    /** @var int|null */
    private static ?int $visibleRowsCustomerKey = null;

    /** @var array<string, array{product_id: int, category_id: int}>|null slug -> ids */
    private static ?array $slugIdCache = null;

    /** @var array<int, list<array<string, mixed>>>|null */
    private static ?array $productCardByProductId = null;

    /** @var array<int, list<array<string, mixed>>>|null */
    private static ?array $productCardByCategoryId = null;

    /** @var array<int, list<array<string, mixed>>>|null */
    private static ?array $productCardByVariantId = null;

    /** @var list<array<string, mixed>>|null */
    private static ?array $globalCardRows = null;

    public static function resetProductCardIndex(): void
    {
        self::$visibleRowsCache = null;
        self::$visibleRowsCustomerKey = null;
        self::$slugIdCache = null;
        self::$productCardByProductId = null;
        self::$productCardByCategoryId = null;
        self::$productCardByVariantId = null;
        self::$globalCardRows = null;
    }

    /** Warm product-card lookups for the current request (no-op if already loaded). */
    public static function beginProductCardContext(?int $customerId = null): void
    {
        self::visibleRows($customerId);
        self::ensureProductCardIndex($customerId);
    }

    public static function productCardContextReady(): bool
    {
        return self::$productCardByProductId !== null;
    }

    /** Unix seconds for client countdown, or null when open-ended. */
    public static function endsAtToUnix(?string $endsAt): ?int
    {
        if ($endsAt === null || trim($endsAt) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable(trim($endsAt), new DateTimeZone(self::DISPLAY_TZ));
        } catch (Throwable $e) {
            return null;
        }

        return $dt->getTimestamp();
    }

    /**
     * Rows safe to advertise on the storefront (privacy + valid targets).
     *
     * @return list<array<string, mixed>>
     */
    public static function visibleRows(?int $customerId = null): array
    {
        if (self::$visibleRowsCache !== null && self::$visibleRowsCustomerKey === ($customerId ?? 0)) {
            return self::$visibleRowsCache;
        }
        if (!CommerceGateway::useDatabase()) {
            self::$visibleRowsCache = [];
            self::$visibleRowsCustomerKey = $customerId ?? 0;

            return [];
        }
        $out = [];
        foreach (PromotionService::activeOffers($customerId) as $row) {
            if (self::isStorefrontAdvertisable($row)) {
                $out[] = $row;
            }
        }
        self::$visibleRowsCache = $out;
        self::$visibleRowsCustomerKey = $customerId ?? 0;

        return $out;
    }

    /** @param array<string, mixed> $row */
    public static function isStorefrontAdvertisable(array $row): bool
    {
        $summary = OfferAdminService::targetSummary($row);

        return !empty($summary['ok']);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function cardFromRow(array $row, ?int $customerId = null): ?array
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0 || !self::isStorefrontAdvertisable($row)) {
            return null;
        }
        $type = (string) ($row['discount_type'] ?? 'percent');
        $val = (float) ($row['discount_value'] ?? 0);
        $headline = $type === 'percent'
            ? 'Extra ' . rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') . '% OFF'
            : 'Extra ' . catalogue_format_price($val) . ' OFF';
        $scope = (string) ($row['scope'] ?? 'store');
        $target = OfferAdminService::targetSummary($row);
        $applyLine = self::applyLineForScope($scope, $target['label']);
        $conditions = self::conditionsLine($row);
        $validity = self::validityLine($row);
        $foot = self::footLine($row, $customerId);
        $unix = self::endsAtToUnix(isset($row['ends_at']) ? (string) $row['ends_at'] : null);
        $needsLogin = $scope === 'first_order' && $customerId === null;

        return [
            'offer_id' => $id,
            'name' => (string) ($row['name'] ?? 'Offer'),
            'headline' => $headline,
            'description' => $applyLine,
            'apply_line' => $applyLine,
            'conditions_line' => $conditions,
            'validity_line' => $validity,
            'foot_line' => $foot,
            'scope' => $scope,
            'target_id' => isset($row['target_id']) ? (int) $row['target_id'] : null,
            'countdown_end_unix' => $unix,
            'cta_url' => self::ctaUrl($row),
            'needs_login' => $needsLogin,
            'stack_coupons' => !empty($row['stack_with_coupons']),
        ];
    }

    private static function applyLineForScope(string $scope, string $targetLabel): string
    {
        return match ($scope) {
            'store' => 'All products in your cart',
            'first_order' => 'All products — first paid order only',
            'category' => $targetLabel,
            'product' => $targetLabel . ' — all pack sizes',
            'variant' => $targetLabel,
            default => $targetLabel,
        };
    }

    /** @param array<string, mixed> $row */
    private static function conditionsLine(array $row): string
    {
        $parts = [];
        $min = $row['min_cart_value'] ?? null;
        if ($min !== null && $min !== '' && (float) $min > 0) {
            $parts[] = 'Minimum shopping ' . catalogue_format_price((float) $min);
        }
        $type = (string) ($row['discount_type'] ?? 'percent');
        $max = $row['max_discount'] ?? null;
        if ($type === 'percent' && $max !== null && $max !== '' && (float) $max > 0) {
            $parts[] = 'Save up to ' . catalogue_format_price((float) $max);
        }

        return implode(' · ', $parts);
    }

    /** @param array<string, mixed> $row */
    private static function validityLine(array $row): string
    {
        if (empty($row['ends_at'])) {
            return '';
        }
        try {
            $dt = new DateTimeImmutable((string) $row['ends_at'], new DateTimeZone(self::DISPLAY_TZ));

            return 'Valid till ' . $dt->format('j M Y, g:i A') . ' (IST)';
        } catch (Throwable $e) {
            return '';
        }
    }

    /** @param array<string, mixed> $row */
    private static function footLine(array $row, ?int $customerId): string
    {
        $parts = ['Automatically applied in cart. No coupon code required.'];
        if ((string) ($row['scope'] ?? '') === 'first_order' && $customerId === null) {
            $parts[] = 'Sign in to check first-order eligibility.';
        }
        if (empty($row['stack_with_coupons'])) {
            $parts[] = 'Cannot be combined with coupon codes while this offer applies.';
        } else {
            $parts[] = 'May combine with eligible coupon codes.';
        }
        $parts[] = 'Only the best eligible automatic offer applies per cart.';

        return implode(' ', $parts);
    }

    /** Presentation-only link for "Shop this offer"; null when no sensible destination. */
    private static function ctaUrl(array $row): ?string
    {
        $scope = (string) ($row['scope'] ?? 'store');
        $target = isset($row['target_id']) ? (int) $row['target_id'] : 0;
        try {
            if ($scope === 'category' && $target > 0) {
                $cat = CategoryRepository::find($target);
                if ($cat !== null && !empty($cat['slug'])) {
                    return catalogue_category_url($cat);
                }

                return null;
            }
            if ($scope === 'product' && $target > 0) {
                $prod = ProductRepository::find($target);
                if ($prod !== null && !empty($prod['slug']) && ($prod['status'] ?? '') === 'published') {
                    return catalogue_product_url($prod);
                }

                return null;
            }
            if ($scope === 'variant' && $target > 0) {
                Install::ensureConnection();
                $stmt = Database::pdo()->prepare(
                    'SELECT p.slug, p.status FROM product_variants v
                     INNER JOIN products p ON p.id = v.product_id
                     WHERE v.id = ? AND v.is_active = 1 LIMIT 1'
                );
                $stmt->execute([$target]);
                $vr = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($vr && ($vr['status'] ?? '') === 'published' && !empty($vr['slug'])) {
                    return catalogue_product_url($vr) . '?variant_id=' . rawurlencode((string) $target);
                }

                return null;
            }
            if ($scope === 'store' || $scope === 'first_order') {
                $primary = catalogue_primary_category_url();

                return $primary !== '' ? $primary : null;
            }
        } catch (Throwable $e) {
            return null;
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function activeCards(?int $customerId = null, int $limit = 12): array
    {
        $out = [];
        foreach (self::visibleRows($customerId) as $row) {
            $card = self::cardFromRow($row, $customerId);
            if ($card !== null) {
                $out[] = $card;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function forProduct(int $productId, int $categoryId, ?int $customerId = null): array
    {
        $out = [];
        foreach (self::visibleRows($customerId) as $row) {
            if (self::rowAppliesToProduct($row, $productId, $categoryId)) {
                $card = self::cardFromRow($row, $customerId);
                if ($card !== null) {
                    $out[] = $card;
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function forCategory(int $categoryId, ?int $customerId = null): array
    {
        $out = [];
        foreach (self::visibleRows($customerId) as $row) {
            if (self::rowAppliesToCategory($row, $categoryId)) {
                $card = self::cardFromRow($row, $customerId);
                if ($card !== null) {
                    $out[] = $card;
                }
            }
        }

        return $out;
    }

    /**
     * Primary automatic-offer card for one variant on the product detail page.
     *
     * @return array{pdp: ?array<string, mixed>, hint: ?string}
     */
    public static function pdpForVariant(int $productId, int $categoryId, int $variantId, ?int $customerId = null): array
    {
        $applicable = [];
        foreach (self::visibleRows($customerId) as $row) {
            if (self::rowAppliesToVariantSelection($row, $productId, $categoryId, $variantId)) {
                $applicable[] = $row;
            }
        }
        $chosen = self::pickRowForVariantDisplay($applicable, $variantId);
        $pdp = $chosen !== null ? self::compactPdpCard($chosen, $customerId) : null;
        $hint = null;
        if ($pdp === null) {
            $hint = self::otherPackOfferHint($productId, $categoryId, $variantId, $customerId);
        } else {
            $packHint = self::otherPackOfferHint($productId, $categoryId, $variantId, $customerId);
            if ($packHint !== null) {
                $hint = $packHint;
            } elseif (self::hasOtherPackOffer($productId, $categoryId, $variantId, $customerId)) {
                $hint = 'Another pack size may have a different offer.';
            }
        }

        return ['pdp' => $pdp, 'hint' => $hint];
    }

    /**
     * Pick the most specific applicable offer for display (does not change cart selection math).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private static function pickRowForVariantDisplay(array $rows, int $variantId): ?array
    {
        if ($rows === []) {
            return null;
        }
        $scopeOrder = ['variant' => 0, 'product' => 1, 'category' => 2, 'first_order' => 3, 'store' => 4];
        $best = null;
        $bestRank = 99;
        foreach ($rows as $row) {
            $scope = (string) ($row['scope'] ?? 'store');
            if ($scope === 'variant' && (int) ($row['target_id'] ?? 0) !== $variantId) {
                continue;
            }
            $rank = $scopeOrder[$scope] ?? 5;
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $best = $row;
            }
        }

        return $best;
    }

    /**
     * Client-safe map of variant_id => compact PDP lines (current customer visibility only).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pdpVariantClientMap(int $productId, int $categoryId, array $variantIds, ?int $customerId = null): array
    {
        $map = [];
        foreach ($variantIds as $vidRaw) {
            $vid = (int) $vidRaw;
            if ($vid <= 0) {
                continue;
            }
            $bundle = self::pdpForVariant($productId, $categoryId, $vid, $customerId);
            if ($bundle['pdp'] !== null || $bundle['hint'] !== null) {
                $map[(string) $vid] = [
                    'pdp' => $bundle['pdp'],
                    'hint' => $bundle['hint'],
                ];
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function compactPdpCard(array $row, ?int $customerId): array
    {
        $card = self::cardFromRow($row, $customerId);
        if ($card === null) {
            return [];
        }

        $unix = isset($card['countdown_end_unix']) ? (int) $card['countdown_end_unix'] : 0;
        $timedUnix = $unix > time() ? $unix : null;

        return [
            'headline' => $card['headline'],
            'conditions' => $card['conditions_line'],
            'validity' => $timedUnix !== null ? '' : $card['validity_line'],
            'foot' => $card['foot_line'],
            'needs_login' => $card['needs_login'],
            'countdown_end_unix' => $timedUnix,
            'offer_id' => (int) ($card['offer_id'] ?? 0) ?: null,
        ];
    }

    private static function hasOtherPackOffer(int $productId, int $categoryId, int $variantId, ?int $customerId): bool
    {
        foreach (self::visibleRows($customerId) as $row) {
            $scope = (string) ($row['scope'] ?? '');
            if ($scope !== 'variant') {
                continue;
            }
            $tid = (int) ($row['target_id'] ?? 0);
            if ($tid > 0 && $tid !== $variantId && OfferAdminService::variantProductId($tid) === $productId) {
                return true;
            }
        }

        return false;
    }

    private static function otherPackOfferHint(int $productId, int $categoryId, int $variantId, ?int $customerId): ?string
    {
        foreach (self::visibleRows($customerId) as $row) {
            if ((string) ($row['scope'] ?? '') !== 'variant') {
                continue;
            }
            $tid = (int) ($row['target_id'] ?? 0);
            if ($tid <= 0 || $tid === $variantId || OfferAdminService::variantProductId($tid) !== $productId) {
                continue;
            }
            $target = OfferAdminService::targetSummary($row);
            $type = (string) ($row['discount_type'] ?? 'percent');
            $val = (float) ($row['discount_value'] ?? 0);
            $headline = $type === 'percent'
                ? rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') . '% OFF'
                : catalogue_format_price($val) . ' OFF';

            return 'Offer on ' . self::variantPackLabel($tid) . ' pack — ' . self::headlineFromRow($row);
        }

        return null;
    }

    private static function variantPackLabel(int $variantId): string
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT name FROM product_variants WHERE id = ? LIMIT 1');
        $stmt->execute([$variantId]);
        $name = $stmt->fetchColumn();

        return $name !== false ? (string) $name : 'selected pack';
    }

    /**
     * Compact badge for product cards (distinct from sale discount badge).
     *
     * @return array{headline: string, pack_hint: ?string}|null
     */
    public static function productCardBadge(array $catalogueProduct, ?int $variantId, ?int $customerId = null): ?array
    {
        if (!CommerceGateway::useDatabase()) {
            return null;
        }
        $ids = self::catalogueProductIds($catalogueProduct);
        if ($ids === null) {
            return null;
        }
        self::ensureProductCardIndex($customerId);
        $productId = $ids['product_id'];
        $categoryId = $ids['category_id'];
        $best = self::pickProductCardOffer($productId, $categoryId, $variantId, $customerId);

        return $best;
    }

    /**
     * @return array{
     *   headline: string,
     *   pack_hint: ?string,
     *   qualifier: string,
     *   conditional: bool,
     *   limited_time: bool,
     *   show_headline_on_image: bool,
     * }|null
     */
    private static function pickProductCardOffer(int $productId, int $categoryId, ?int $variantId, ?int $customerId = null): ?array
    {
        if (self::$productCardByProductId === null) {
            return null;
        }
        $candidates = [];
        foreach (self::$globalCardRows ?? [] as $row) {
            $candidates[] = $row;
        }
        foreach (self::$productCardByCategoryId[$categoryId] ?? [] as $row) {
            $candidates[] = $row;
        }
        foreach (self::$productCardByProductId[$productId] ?? [] as $row) {
            $candidates[] = $row;
        }
        if ($variantId !== null && $variantId > 0) {
            foreach (self::$productCardByVariantId[$variantId] ?? [] as $row) {
                $candidates[] = $row;
            }
        }
        if ($candidates === []) {
            return null;
        }
        $seen = [];
        $unique = [];
        foreach ($candidates as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $unique[] = $row;
        }
        $bestRow = null;
        $bestVal = 0.0;
        foreach ($unique as $row) {
            if ($variantId !== null && $variantId > 0
                && (string) ($row['scope'] ?? '') === 'variant'
                && (int) ($row['target_id'] ?? 0) !== $variantId) {
                continue;
            }
            $val = (float) ($row['discount_value'] ?? 0);
            $type = (string) ($row['discount_type'] ?? 'percent');
            $score = $type === 'percent' ? $val * 10 : $val;
            if ($score >= $bestVal) {
                $bestVal = $score;
                $bestRow = $row;
            }
        }
        if ($bestRow === null) {
            foreach ($unique as $row) {
                if ((string) ($row['scope'] ?? '') === 'variant' && $variantId !== null
                    && (int) ($row['target_id'] ?? 0) !== $variantId) {
                    $pack = self::variantPackLabel((int) $row['target_id']);

                    return [
                        'headline' => '',
                        'pack_hint' => 'Offer on ' . $pack . ' pack',
                        'qualifier' => '',
                        'conditional' => true,
                        'limited_time' => false,
                        'show_headline_on_image' => false,
                    ];
                }
            }

            return null;
        }
        $scope = (string) ($bestRow['scope'] ?? '');
        $packHint = null;
        if ($scope === 'variant' && $variantId !== null && (int) ($bestRow['target_id'] ?? 0) === $variantId) {
            $packHint = 'Offer on ' . self::variantPackLabel($variantId) . ' pack';
        }
        $headline = self::headlineFromRow($bestRow);
        $qualifier = self::productCardQualifierLine($bestRow, $customerId);
        $conditional = $qualifier !== '' || $headline === '';
        $unix = self::endsAtToUnix(isset($bestRow['ends_at']) ? (string) $bestRow['ends_at'] : null);
        $limitedTime = $unix !== null && $unix > time();
        $offerId = (int) ($bestRow['id'] ?? 0);

        return [
            'headline' => $headline,
            'pack_hint' => $packHint,
            'qualifier' => $qualifier,
            'conditional' => $conditional,
            'limited_time' => $limitedTime,
            'limited_ends_unix' => $limitedTime && $unix !== null ? $unix : null,
            'offer_id' => $offerId > 0 ? $offerId : null,
            'show_headline_on_image' => !$conditional && $headline !== '',
        ];
    }

    /** @param array<string, mixed> $row */
    private static function productCardQualifierLine(array $row, ?int $customerId): string
    {
        $parts = [];
        $min = (float) ($row['min_cart_value'] ?? 0);
        if ($min > 0) {
            $parts[] = 'Min cart ' . catalogue_format_price($min);
        }
        if ((string) ($row['scope'] ?? '') === 'first_order') {
            $parts[] = 'First paid order only';
            if ($customerId === null) {
                $parts[] = 'Sign in to check eligibility';
            }
        }

        return implode(' · ', $parts);
    }

    /** @param array<string, mixed> $row */
    private static function headlineFromRow(array $row): string
    {
        $type = (string) ($row['discount_type'] ?? 'percent');
        $val = (float) ($row['discount_value'] ?? 0);

        return $type === 'percent'
            ? 'Extra ' . rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') . '% OFF'
            : 'Extra ' . catalogue_format_price($val) . ' OFF';
    }

  private static function ensureProductCardIndex(?int $customerId): void
    {
        if (self::$productCardByProductId !== null) {
            return;
        }
        self::$productCardByProductId = [];
        self::$productCardByCategoryId = [];
        self::$productCardByVariantId = [];
        self::$globalCardRows = [];
        foreach (self::visibleRows($customerId) as $row) {
            $scope = (string) ($row['scope'] ?? 'store');
            if ($scope === 'store' || $scope === 'first_order') {
                self::$globalCardRows[] = $row;
                continue;
            }
            if ($scope === 'category') {
                $cid = (int) ($row['target_id'] ?? 0);
                if ($cid > 0) {
                    self::$productCardByCategoryId[$cid][] = $row;
                }
                continue;
            }
            if ($scope === 'product') {
                $pid = (int) ($row['target_id'] ?? 0);
                if ($pid > 0) {
                    self::$productCardByProductId[$pid][] = $row;
                }
                continue;
            }
            if ($scope === 'variant') {
                $vid = (int) ($row['target_id'] ?? 0);
                if ($vid > 0) {
                    self::$productCardByVariantId[$vid][] = $row;
                    $pid = OfferAdminService::variantProductId($vid);
                    if ($pid !== null && $pid > 0) {
                        self::$productCardByProductId[$pid][] = $row;
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $catalogueProduct
     * @return array{product_id: int, category_id: int}|null
     */
    public static function catalogueProductIds(array $catalogueProduct): ?array
    {
        $slug = trim((string) ($catalogueProduct['slug'] ?? ''));
        if ($slug === '' || !Install::isSchemaReady()) {
            return null;
        }
        if (self::$slugIdCache !== null && isset(self::$slugIdCache[$slug])) {
            return self::$slugIdCache[$slug];
        }
        if (self::$slugIdCache === null) {
            self::$slugIdCache = [];
        }
        $row = ProductRepository::findBySlug($slug, true);
        if ($row === null) {
            return null;
        }
        $ids = [
            'product_id' => (int) $row['id'],
            'category_id' => (int) ($row['category_id'] ?? 0),
        ];
        self::$slugIdCache[$slug] = $ids;

        return $ids;
    }

    /** @param array<string, mixed> $row */
    public static function rowAppliesToProduct(array $row, int $productId, int $categoryId): bool
    {
        $scope = (string) ($row['scope'] ?? 'store');
        $target = isset($row['target_id']) ? (int) $row['target_id'] : 0;
        if ($scope === 'store' || $scope === 'first_order') {
            return true;
        }
        if ($scope === 'product' && $target > 0) {
            return $productId === $target;
        }
        if ($scope === 'category' && $target > 0) {
            return $categoryId === $target;
        }
        if ($scope === 'variant' && $target > 0) {
            return OfferAdminService::variantProductId($target) === $productId;
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    public static function rowAppliesToCategory(array $row, int $categoryId): bool
    {
        $scope = (string) ($row['scope'] ?? 'store');
        $target = isset($row['target_id']) ? (int) $row['target_id'] : 0;
        if ($scope === 'store' || $scope === 'first_order') {
            return true;
        }
        if ($scope === 'category' && $target > 0) {
            return $categoryId === $target;
        }
        if ($scope === 'product' || $scope === 'variant') {
            return false;
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    public static function rowAppliesToVariantSelection(array $row, int $productId, int $categoryId, int $variantId): bool
    {
        $scope = (string) ($row['scope'] ?? 'store');
        $target = isset($row['target_id']) ? (int) $row['target_id'] : 0;
        if ($scope === 'variant') {
            return $target === $variantId;
        }

        return self::rowAppliesToProduct($row, $productId, $categoryId);
    }

    public static function datetimeLocalFromDb(?string $mysql): string
    {
        if ($mysql === null || trim($mysql) === '') {
            return '';
        }
        try {
            $dt = new DateTimeImmutable(trim($mysql), new DateTimeZone(self::DISPLAY_TZ));

            return $dt->format('Y-m-d\TH:i');
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * @return array{ok: bool, starts_at: ?string, ends_at: ?string, errors?: array<string, string>}
     */
    public static function parseAdminWindow(array $post): array
    {
        $errors = [];
        $starts = self::parseAdminField($post, 'starts_at', 'Start date', $errors);
        $ends = self::parseAdminField($post, 'ends_at', 'Expiry date', $errors);
        if ($starts !== null && $ends !== null) {
            try {
                $tz = new DateTimeZone(self::DISPLAY_TZ);
                $s = new DateTimeImmutable($starts, $tz);
                $e = new DateTimeImmutable($ends, $tz);
                if ($e <= $s) {
                    $errors['ends_at'] = 'Expiry must be later than start (Asia/Kolkata).';
                }
            } catch (Throwable $e) {
                $errors['ends_at'] = 'Expiry must be later than start (Asia/Kolkata).';
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        return ['ok' => true, 'starts_at' => $starts, 'ends_at' => $ends];
    }

    /** @param array<string, mixed> $post */
    private static function parseAdminField(array $post, string $key, string $label, array &$errors): ?string
    {
        $raw = trim((string) ($post[$key] ?? ''));
        if ($raw === '') {
            return null;
        }
        try {
            $tz = new DateTimeZone(self::DISPLAY_TZ);
            $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $raw, $tz);
            if ($dt === false) {
                $errors[$key] = $label . ' is not valid.';

                return null;
            }

            return $dt->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            $errors[$key] = $label . ' is not valid.';

            return null;
        }
    }
}
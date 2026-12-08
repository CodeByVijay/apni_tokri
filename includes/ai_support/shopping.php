<?php

declare(strict_types=1);

final class AiSupportShopping
{
    public static function intent(string $message): string
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(cart|basket|tokri)\b|कार्ट|टोकरी/u', $text)) {
            foreach ([
                'remove' => '/\b(?:remove|delete|hata|hatao|hata\s+do|nikal)\b|हटा|निकाल/u',
                'double' => '/\b(?:double|twice|dugna|doguna)\b|दोगुना|दुगुना/u',
                'add' => '/\b(?:add|daal|dal)\b|डाल|जोड़/u',
                'update' => '/\b(?:quantity|qty|badha|change|update|increase|decrease)\b|मात्रा|बढ़ा|बदल/u',
            ] as $action => $pattern) {
                if (preg_match($pattern, $text)) {
                    return $action;
                }
            }

            return 'cart';
        }
        if (preg_match('/\b(?:delivery|deliver|pincode|shipping|coverage)\b|डिलीवरी|पिनकोड/u', $text)) {
            return 'delivery';
        }
        if (preg_match('/\b(?:checkout|pay now)\b|चेकआउट/u', $text)) {
            return 'checkout';
        }
        if (preg_match('/\b(?:offers?|discounts?|coupons?)\b|ऑफ़र|छूट/u', $text)) {
            return 'offers';
        }

        return '';
    }

    public static function stage(string $owner, string $intent, array $context, string $message): ?array
    {
        $lines = self::lines();
        $changes = [];
        $selected = $context['slugs'] ?? [];
        if ($intent === 'add') {
            $cards = AiSupportPublicData::bySlugs($selected);
            $both = preg_match('/\b(?:both|dono)\b|दोनों/iu', $message);
            if ($both && count($cards) !== 2) {
                return null;
            }
            $weight = self::packWeight($message);
            foreach ($cards as $card) {
                $available = array_filter($card['packs'], static fn ($p) => $p['available']);
                if ($weight !== null) {
                    $available = array_filter($available, static fn ($p) =>
                        abs(($p['weight_kg'] ?: self::packWeight($p['label']) ?: 0) - $weight) < 0.0001);
                    if (count($available) !== 1) {
                        continue;
                    }
                }
                $explicit = array_filter($available, static fn ($p) => $p['label'] !== ''
                    && str_contains(mb_strtolower($message), mb_strtolower($p['label'])));
                $pack = current($explicit ?: $available);
                if ($pack) {
                    $qty = preg_match('/\b([1-9][0-9]?)\s*(?:packs?|packets?|units?)\b/i', $message, $match)
                        ? (int) $match[1] : (int) ($context['quantities'][$card['slug']] ?? 1);
                    $changes[] = self::addRow($card, $pack, max($pack['minimum'], $qty));
                }
            }
            if (count($changes) !== ($both ? 2 : 1)) {
                return null;
            }
        } else {
            $matched = [];
            $requested = AiSupportKitchen::understand($message, [])['terms'];
            foreach ($lines as $line) {
                $words = preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($line['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ($words as $word) {
                    if (mb_strlen($word) >= 4 && (str_contains(mb_strtolower($message), $word)
                        || array_filter($requested, static fn ($term) => mb_strlen($term) >= 4 && str_starts_with($word, $term)))) {
                        $matched[] = $line;
                        break;
                    }
                }
            }
            if ($matched === [] && count($lines) === 1 && $intent !== 'remove') {
                $matched = $lines;
            }
            if ($matched === [] && $intent === 'double' && !preg_match('/\b(?:product|item|tomato|paneer|this|iski)\b/i', $message)) {
                $matched = $lines;
            }
            if (count($matched) !== 1 && $intent !== 'double') {
                return null;
            }
            foreach ($matched as $line) {
                $qty = $intent === 'remove' ? 0 : $line['qty'] * 2;
                if ($intent === 'update' && !preg_match('/\b([1-9][0-9]?)\s*(?:packs?|pieces?|qty|units?)?\b/i', $message, $match)) {
                    return null;
                }
                if ($intent === 'update') {
                    $qty = (int) $match[1];
                }
                if ($qty > 99) {
                    return null;
                }
                $changes[] = ['kind' => $qty === 0 ? 'remove' : 'update', 'label' => $line['name'] . ' · ' . $line['label'],
                    'line' => $line['line_key'], 'before' => $line['qty'], 'qty' => $qty, 'price' => $line['unit_price']];
            }
        }
        if ($changes === [] || count($changes) > 12) {
            return null;
        }

        return self::stageChanges($owner, $changes);
    }

    public static function stageProposal(string $owner, array $proposal): ?array
    {
        $action = $proposal['action'];
        if ($action === 'add') {
            $items = $proposal['items'];
            $cards = AiSupportPublicData::bySlugs(array_column($items, 'slug'));
            $lines = array_column(self::lines(), null, 'variant_id');
            $changes = [];
            foreach ($items as $item) {
                $card = $cards[$item['slug']] ?? null;
                $pack = $card ? current(array_filter($card['packs'], static fn ($p) => $p['variant'] === $item['variant'])) : false;
                $existing = (int) ($lines[$item['variant']]['qty'] ?? 0);
                if (!$pack || !$pack['available'] || $item['qty'] < $pack['minimum'] || $existing + $item['qty'] > $pack['maximum']
                    || InventoryService::availableQty((int) $pack['variant']) < $existing + $item['qty']) {
                    return null;
                }
                $changes[] = self::addRow($card, $pack, $item['qty']);
            }
        } else {
            $selected = $proposal['selected'];
            $lines = self::lines();
            if ($selected !== null) {
                $lines = array_values(array_filter($lines, static fn ($line) => $line['product_slug'] === $selected));
            }
            if (($action !== 'double' || $selected !== null) && count($lines) !== 1) {
                return null;
            }
            $changes = [];
            foreach ($lines as $line) {
                $qty = match ($action) {
                    'remove' => 0, 'double' => $line['qty'] * 2, 'update' => $proposal['qty'],
                    default => null,
                };
                if ($qty === null || $qty > 99 || ($qty > $line['qty']
                    && empty(CartQuantityRules::validateForVariantId((int) $line['variant_id'], $qty)['ok']))) {
                    return null;
                }
                $changes[] = ['kind' => $qty === 0 ? 'remove' : 'update', 'label' => $line['name'] . ' · ' . $line['label'],
                    'line' => $line['line_key'], 'before' => $line['qty'], 'qty' => $qty, 'price' => $line['unit_price']];
            }
        }

        return $changes === [] || count($changes) > 12 ? null : self::stageChanges($owner, $changes);
    }

    private static function stageChanges(string $owner, array $changes): ?array
    {
        $token = bin2hex(random_bytes(16));
        $actions = $_SESSION['ai_support_actions'] ?? [];
        $actions[$token] = ['owner' => $owner, 'expires' => time() + 240, 'changes' => $changes];
        $_SESSION['ai_support_actions'] = array_slice($actions, -8, null, true);

        return self::preview($owner, $token);
    }

    public static function preview(string $owner, string $token): ?array
    {
        $action = $_SESSION['ai_support_actions'][$token] ?? null;
        if ($action === null || $action['owner'] !== $owner || $action['expires'] <= time()) {
            return null;
        }

        return [
            'token' => $token,
            'review' => array_map(static fn ($line) => ['label' => $line['label'],
                'change' => $line['kind'] === 'add' ? '+' . $line['qty'] . ' · ' . catalogue_format_price($line['price']) . ' each'
                    : $line['before'] . ' → ' . $line['qty']], $action['changes']),
        ];
    }

    public static function cancel(string $owner, string $token): void
    {
        if (($_SESSION['ai_support_actions'][$token]['owner'] ?? null) === $owner) {
            unset($_SESSION['ai_support_actions'][$token]);
        }
    }

    private static function packWeight(string $text): ?float
    {
        if (!preg_match('/(?<![\p{L}\p{M}\d.])(\d+(?:\.\d+)?)\s*(kg|kilos?|kilograms?|g|gms?|grams?|किलो(?:ग्राम)?|ग्राम)(?![\p{L}\p{M}])/iu',
            $text, $match)) {
            return null;
        }

        return preg_match('/^(?:g|ग्राम)/iu', $match[2]) ? (float) $match[1] / 1000 : (float) $match[1];
    }

    private static function addRow(array $card, array $pack, int $qty): array
    {
        return ['kind' => 'add', 'label' => $card['name'] . ' · ' . $pack['label'], 'slug' => $card['slug'],
            'variant' => $pack['variant'], 'qty' => $qty, 'price' => $pack['price']];
    }

    public static function lines(): array
    {
        return array_map(static fn ($line) => array_intersect_key($line, array_flip(['line_key', 'product_slug', 'variant_id',
            'name', 'label', 'unit_price', 'qty'])), CartService::items());
    }

    public static function cart(): array
    {
        $lines = self::lines();
        $totals = $lines === [] ? [] : CartService::totals();

        return ['lines' => $lines, 'count' => array_sum(array_column($lines, 'qty')),
            'total' => (float) ($totals['total'] ?? 0), 'subtotal' => (float) ($totals['subtotal'] ?? 0),
            'quoted' => self::quoted($totals), 'delivery_fee' => (float) ($totals['delivery_fee'] ?? 0)];
    }

    private static function quoted(array $totals): bool
    {
        return !empty($totals['delivery_quote_accurate']) && !empty($totals['delivery_serviceable'])
            && trim((string) ($totals['delivery_quote_message'] ?? '')) === '';
    }

    public static function delivery(string $pincode): array
    {
        $address = CartService::cartDeliveryAddress();
        $knownPin = DeliveryContext::sessionPin();
        $result = $pincode !== '' ? DeliveryContext::forPin($pincode)
            : ($address ? DeliveryService::evaluatePincode((string) ($address['pincode'] ?? ''),
                isset($address['latitude']) ? (float) $address['latitude'] : null,
                isset($address['longitude']) ? (float) $address['longitude'] : null)
                : ($knownPin !== null ? DeliveryContext::forPin($knownPin) : null));
        // An ad-hoc postcode is coverage-only. Never attach it to a saved address or use it to quote that address.
        $canQuote = $pincode === '' && $result && !empty($result['serviceable']);
        $slots = [];
        $firstSlot = null;
        if ($canQuote && $address !== null && CustomerAuth::check() && DeliveryConfig::slotsEnabled()) {
            foreach (DeliverySlotService::checkoutWindow()['dates'] as $date) {
                foreach ($date['slots'] as $slot) {
                    if (!empty($slot['available'])) {
                        $firstSlot ??= $slot;
                        $slots[] = ['date' => $date['sub'], 'label' => trim((string) ($slot['label'] ?? '')
                            . (!empty($slot['time_range']) ? ' · ' . $slot['time_range'] : ''))];
                    }
                    if (count($slots) === 8) {
                        break 2;
                    }
                }
            }
        }

        $totals = $canQuote && self::lines() !== [] ? CartService::totals(
            null, $firstSlot['slug'] ?? null, $firstSlot['delivery_date'] ?? null
        ) : [];

        return ['coverage' => $result === null ? 'Enter a pincode to check coverage.'
            : (string) ($result['message'] ?? 'Check your delivery location at checkout.'),
            'fee' => self::quoted($totals) ? (float) $totals['delivery_fee'] : null, 'slots' => $slots,
            'slot_note' => $slots === [] ? 'Choose your delivery address at checkout to see bookable slots.' : 'Slots can change before checkout.'];
    }

    public static function offers(): array
    {
        $totals = CartService::totals();
        $public = [];
        foreach (CouponOfferService::forCurrentCart($totals) as $offer) {
            if ($offer['eligible'] && count($public) < 6) {
                $public[] = ['label' => $offer['headline'], 'detail' => $offer['description'],
                    'code' => $offer['code'], 'saving' => $offer['discount']];
            }
        }
        if ((float) ($totals['offer_discount'] ?? 0) > 0) {
            array_unshift($public, ['label' => (string) ($totals['offer_label'] ?? 'Automatic cart offer'),
                'detail' => 'Included in the current cart total.', 'code' => '', 'saving' => (float) $totals['offer_discount']]);
        }

        return $public;
    }

    public static function serializeCart(string $subject, callable $change): array
    {
        $db = Database::pdo();
        $key = hash('sha256', 'ai-cart:' . App::config()['database']['name'] . ':' . $subject);
        $claim = $db->prepare('SELECT GET_LOCK(?, 0)');
        $claim->execute([$key]);
        if ((int) $claim->fetchColumn() !== 1) {
            throw new InvalidArgumentException('Your cart is being updated. Check it before trying again.');
        }

        try {
            return $change();
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }

    public static function confirm(string $owner, string $token): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token)) {
            throw new InvalidArgumentException('This confirmation expired or was already used.');
        }
        $action = $_SESSION['ai_support_actions'][$token] ?? null;
        if ($action === null || $action['owner'] !== $owner || $action['expires'] < time()) {
            throw new InvalidArgumentException('This confirmation expired or was already used.');
        }
        unset($_SESSION['ai_support_actions'][$token]);

        return self::apply($action['changes']);
    }

    public static function direct(array $rows): array
    {
        if (!array_is_list($rows) || count($rows) < 1 || count($rows) > 3) {
            throw new InvalidArgumentException('Choose up to three products.');
        }
        $slugs = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 4 || !is_string($row['slug'] ?? null) || !is_string($row['variant'] ?? null)
                || !preg_match('/^[1-9][0-9]{0,19}$/D', $row['variant']) || !is_int($row['qty'] ?? null) || $row['qty'] < 1 || $row['qty'] > 99
                || (!is_int($row['price'] ?? null) && !is_float($row['price'] ?? null))) {
                throw new InvalidArgumentException('Choose a valid pack and quantity.');
            }
            $slugs[] = $row['slug'];
        }
        $cards = AiSupportPublicData::bySlugs($slugs);
        $changes = [];
        foreach ($rows as $row) {
            $card = $cards[$row['slug']] ?? [];
            $pack = current(array_filter($card['packs'] ?? [], static fn ($v) => $v['variant'] === $row['variant']));
            if (!$pack || !$pack['available'] || $row['price'] != $pack['price']
                || $row['qty'] < $pack['minimum'] || $row['qty'] > $pack['maximum'] || isset($changes[$row['variant']])) {
                throw new InvalidArgumentException('Price, availability or quantity changed. Refresh the product card before adding it.');
            }
            $changes[$row['variant']] = self::addRow($card, $pack, $row['qty']);
        }

        return self::apply(array_values($changes));
    }

    public static function change(string $key, int $qty, int $before): array
    {
        foreach (self::lines() as $line) {
            if ($line['line_key'] === $key && $line['qty'] === $before) {
                return self::apply([['kind' => $qty === 0 ? 'remove' : 'update', 'label' => $line['name'],
                    'line' => $key, 'before' => $before, 'qty' => $qty, 'price' => $line['unit_price']]]);
            }
        }
        throw new InvalidArgumentException('The cart has changed. Refresh it before making changes.');
    }

    private static function apply(array $changes): array
    {
        $variantIds = array_values(array_unique(array_column($changes, 'variant')));
        if ($variantIds === []) {
            return self::applyCurrent($changes);
        }

        return Database::transaction(static function (PDO $db) use ($changes, $variantIds): array {
            // Keep the verified pack price stable through the existing cart write.
            $lock = $db->prepare('SELECT id FROM product_variants WHERE id IN ('
                . implode(',', array_fill(0, count($variantIds), '?')) . ') ORDER BY id FOR UPDATE');
            $lock->execute($variantIds);
            $lock->fetchAll(PDO::FETCH_COLUMN);

            return self::applyCurrent($changes);
        });
    }

    private static function applyCurrent(array $changes): array
    {
        $lines = array_column(self::lines(), null, 'line_key');
        $cards = AiSupportPublicData::bySlugs(array_column($changes, 'slug'));
        foreach ($changes as $change) {
            if ($change['kind'] === 'add') {
                $pack = current(array_filter($cards[$change['slug']]['packs'] ?? [], static fn ($v) => $v['variant'] === $change['variant']));
                $existing = (int) ($lines[$change['variant']]['qty'] ?? 0);
                if (!$pack || !$pack['available'] || $pack['price'] != $change['price']
                    || $change['qty'] < $pack['minimum'] || $existing + $change['qty'] > $pack['maximum']) {
                    throw new InvalidArgumentException('A selected pack changed or exceeds the allowed cart quantity. Review the items again.');
                }
            } else {
                $line = $lines[$change['line']] ?? null;
                if ($line === null || $line['qty'] !== $change['before'] || $line['unit_price'] != $change['price']) {
                    throw new InvalidArgumentException('The cart has changed. Review it before confirming.');
                }
            }
        }
        $done = [];
        $errors = [];
        $analytics = [];
        foreach ($changes as $change) {
            $result = match ($change['kind']) {
                'add' => CartService::add($change['slug'], $change['variant'], $change['qty']),
                'remove' => CartService::remove($change['line']),
                'update' => CartService::updateQty($change['line'], $change['qty']),
            };
            if (!empty($result['ok'])) {
                $done[] = $change['label'];
                if ($change['kind'] === 'add') {
                    $event = MetaPixel::addToCartPayload($change['slug'], $change['variant'], $change['qty']);
                    if ($event) {
                        $analytics[] = $event;
                    }
                }
            } else {
                $errors[] = $change['label'] . ' · ' . (string) ($result['message'] ?? 'Could not update this item.');
            }
        }

        return ['cart' => self::cart(), 'done' => $done, 'errors' => $errors, 'analytics' => $analytics];
    }
}

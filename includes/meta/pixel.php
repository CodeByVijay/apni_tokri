<?php

declare(strict_types=1);

/** Builds consent-gated storefront events and the public tracking settings. */
final class MetaPixel
{
    public const CURRENCY = 'INR';
    private static array $events = [];
    private static bool $privatePage = false;

    public static function disablePageTracking(): void
    {
        self::$privatePage = true;
    }

    public static function configured(): bool
    {
        $canonicalHost = strtolower((string) parse_url(App::baseUrl(), PHP_URL_HOST));
        $requestHost = strtolower((string) parse_url('https://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
        return !self::$privatePage && Security::isHttps() && $canonicalHost !== '' && $requestHost === $canonicalHost
            && MetaAdsSettings::pixelReady();
    }

    public static function browserAllowedNow(): bool
    {
        return self::configured() && MetaConsent::browserMarketingAllowed();
    }

    private static function queueEvent(string $name, array $params, ?array $options = null): void
    {
        if (self::browserAllowedNow()) {
            self::$events[] = ['name' => $name, 'params' => $params, 'options' => $options];
        }
    }

    public static function queueViewContent(array $product, ?array $variant): void
    {
        $id = self::contentId($product, $variant);
        $params = ['content_ids' => [$id], 'content_type' => 'product', 'currency' => self::CURRENCY];
        if ($variant !== null) {
            $price = catalogue_variant_prices($variant)['display'];
            if ($price > 0) {
                $params['value'] = round((float) $price, 2);
            }
        }
        self::queueEvent('ViewContent', $params);
    }

    public static function queueInitiateCheckout(array $items, array $totals): void
    {
        if (!self::browserAllowedNow() || $items === []) {
            return;
        }
        $contents = [];
        $basket = [];
        foreach ($items as $item) {
            $id = self::orderItemContentId($item);
            $quantity = (int) ($item['qty'] ?? 0);
            if ($id !== '' && $quantity > 0) {
                $contents[] = ['id' => $id, 'quantity' => $quantity, 'item_price' => (float) $item['unit_price']];
                $basket[$id] = $quantity;
            }
        }
        if ($basket === []) {
            return;
        }
        ksort($basket);
        $signature = hash('sha256', json_encode($basket, JSON_THROW_ON_ERROR));
        $last = $_SESSION['meta_checkout_view'] ?? [];
        if (($last['signature'] ?? '') === $signature && ($last['until'] ?? 0) > time()) {
            return;
        }
        $_SESSION['meta_checkout_view'] = ['signature' => $signature, 'until' => time() + 1800];
        self::queueEvent('InitiateCheckout', [
            'content_ids' => array_column($contents, 'id'),
            'content_type' => 'product',
            'contents' => $contents,
            'num_items' => array_sum($basket),
            'value' => round((float) ($totals['total'] ?? 0), 2),
            'currency' => self::CURRENCY,
        ]);
    }

    public static function queuePurchaseIfEligible(string $orderNumber, int $customerId): void
    {
        $purchase = MetaCapi::claimBrowserPurchase($orderNumber, $customerId);
        if ($purchase !== null) {
            self::queueEvent('Purchase', $purchase, ['eventID' => self::purchaseEventId($orderNumber)]);
        }
    }

    public static function purchaseEventId(string $orderNumber): string
    {
        return 'vtpo_' . substr(hash('sha256', 'vt-purchase|' . strtolower(trim($orderNumber))), 0, 27);
    }

    public static function addToCartPayload(array $result): ?array
    {
        if (!self::browserAllowedNow() || empty($result['added_qty']) || empty($result['variant_id'])) {
            return null;
        }
        $quantity = (int) $result['added_qty'];
        $price = (float) $result['unit_price'];
        $id = self::orderItemContentId($result);
        return [
            'content_ids' => [$id],
            'content_type' => 'product',
            'contents' => [['id' => $id, 'quantity' => $quantity, 'item_price' => $price]],
            'num_items' => $quantity,
            'currency' => self::CURRENCY,
            'value' => round($price * $quantity, 2),
        ];
    }

    /** Use immutable variant IDs throughout the funnel and future catalogue. */
    public static function contentId(array $product, ?array $variant): string
    {
        return $variant !== null ? self::orderItemContentId(['variant_id' => $variant['id'] ?? null])
            : 'p_' . (string) ($product['slug'] ?? '');
    }

    public static function orderItemContentId(array $item): string
    {
        $id = trim((string) ($item['variant_id'] ?? ''));
        return $id !== '' && $id !== '0' ? 'v' . $id : '';
    }

    public static function clientConfig(): array
    {
        $configured = self::configured();
        $gtm = !self::$privatePage && SeoAdminCenter::gtmEnabled() ? SeoAdminCenter::gtmContainerId() : null;

        return [
            'configured' => $configured,
            'currency' => self::CURRENCY,
            'pixelId' => $configured ? MetaAdsSettings::browserPixelId() : null,
            'consent' => MetaConsent::clientConfig(),
            'events' => self::$events,
            'gtm' => $gtm,
            'ga4' => !$gtm && !self::$privatePage ? SeoAdminCenter::ga4MeasurementId() : null,
        ];
    }

    public static function renderBootstrap(): void
    {
        echo '<script ' . Security::cspNonceAttr() . '>window.__AT_META__ = '
            . json_encode(self::clientConfig(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . ';</script>' . "\n";
        foreach (['meta-consent.js', 'meta-events.js'] as $script) {
            echo '<script defer src="' . Security::escape(asset_url('assets/js/' . $script)) . '"></script>' . "\n";
        }
    }
}

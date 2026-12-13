<?php

declare(strict_types=1);

/** Consent-scoped first-party measurements. Commerce calls are best effort and local. */
final class WebsiteAnalytics
{
    public const COOKIE = 'at_web_visit';
    private const IDLE = 1800;
    private static ?bool $ready = null;
    private static bool $pageRecorded = false;
    private static ?array $visitor = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            Database::pdo()->query('SELECT first_touch FROM website_order_attribution LIMIT 0');
            Database::pdo()->query('SELECT event_name FROM website_funnel_events LIMIT 0');
            return self::$ready = true;
        } catch (Throwable $e) {
            return self::$ready = false;
        }
    }

    /** Authentication is handled by the store. The cookie only resolves an opaque measurement record. */
    private static function cookieId(): ?string
    {
        $id = $_COOKIE[self::COOKIE] ?? null;
        return is_string($id) && preg_match('/^[0-9a-f]{32}$/D', $id) ? $id : null;
    }

    private static function writeCookie(?string $id): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE, $id ?? '', [
                'expires' => $id === null ? 1 : time() + WebsiteAnalyticsSettings::days('analytics_days') * 86400,
                'path' => url_base() ?: '/', 'secure' => Security::isHttps(), 'httponly' => true, 'samesite' => 'Lax',
            ]);
        }
        if ($id === null) {
            unset($_COOKIE[self::COOKIE]);
        } else {
            $_COOKIE[self::COOKIE] = $id;
        }
    }

    public static function resetIdentity(): void
    {
        try {
            self::$visitor = null;
            unset($_SESSION['website_journey']);
            if (self::cookieId() !== null) {
                self::writeCookie(null);
            }
        } catch (Throwable $e) {
            // Identity rotation is advisory to the browser. Ownership is checked at lookup.
        }
    }

    /** Bind an eligible guest journey to the first verified account in that browser. */
    public static function onLogin(int $customerId): void
    {
        if (self::cookieId() === null) {
            return;
        }
        try {
            self::$visitor = null;
            self::visitor($customerId, false);
        } catch (Throwable $e) {
            self::resetIdentity();
        }
    }

    private static function visitor(?int $account, bool $create): ?array
    {
        if (self::$visitor !== null && self::$visitor['account_id'] === $account) {
            return self::$visitor;
        }
        if (!self::ready() || (AppEnvironment::isProduction() && !Security::isHttps())) {
            return null;
        }

        $pdo = Database::pdo();
        $id = self::cookieId();
        if ($id !== null) {
            $stmt = $pdo->prepare('SELECT id, account_id, marketing_touches, marketing_revision FROM website_visitors WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row) {
                $owner = $row['account_id'] === null ? null : (int) $row['account_id'];
                if ($owner === null && $account !== null) {
                    $bind = $pdo->prepare('UPDATE website_visitors SET account_id = ? WHERE id = ? AND account_id IS NULL');
                    $bind->execute([$account, $id]);
                    if ($bind->rowCount() === 1) {
                        $owner = $account;
                    } else {
                        $stmt->execute([$id]);
                        $bound = $stmt->fetch();
                        if (!$bound) {
                            self::resetIdentity();
                            return null;
                        }
                        $owner = (int) $bound['account_id'];
                    }
                }
                if ($owner === $account) {
                    $row['account_id'] = $owner;
                    return self::$visitor = $row;
                }
            }
            self::resetIdentity();
        }
        if (!$create || headers_sent()) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO website_visitors (id, account_id, last_seen_at) VALUES (?, ?, UTC_TIMESTAMP(6))')
            ->execute([$id, $account]);
        self::writeCookie($id);
        return self::$visitor = ['id' => $id, 'account_id' => $account, 'marketing_touches' => null, 'marketing_revision' => 0];
    }

    public static function consentChanged(bool $force = false): void
    {
        if (self::cookieId() === null) {
            return;
        }
        $state = MetaConsent::state();
        if ($state['analytics'] && $state['marketing']) {
            return;
        }
        try {
            $visitor = self::visitor(CustomerAuth::id(), false);
            if ($visitor === null) {
                return;
            }
            $last = $_SESSION['website_journey']['privacy'] ?? null;
            $privacy = (int) $state['analytics'] . ':' . (int) $state['marketing'];
            if (!$force && $last === $privacy) {
                return;
            }
            $id = $visitor['id'];
            Database::transaction(static function (PDO $pdo) use ($id, $state): void {
                if (!$state['marketing']) {
                    $pdo->prepare('UPDATE website_visitors SET marketing_touches = NULL, oldest_touch_at = NULL, marketing_revision = marketing_revision + 1 WHERE id = ?')->execute([$id]);
                    $pdo->prepare('UPDATE website_order_attribution SET marketing_observed = 0, first_touch = NULL, last_touch = NULL, current_touch = NULL
                        WHERE visitor_id = ?')->execute([$id]);
                }
                if (!$state['analytics']) {
                    $pdo->prepare('DELETE FROM website_visits WHERE visitor_id = ?')->execute([$id]);
                }
                if (!$state['analytics'] && !$state['marketing']) {
                    $pdo->prepare('DELETE FROM website_visitors WHERE id = ?')->execute([$id]);
                }
            });
            self::$visitor = null;
            if (!$state['marketing']) {
                unset($_SESSION['website_journey']['current']);
            }
            if (!$state['analytics']) {
                unset($_SESSION['website_journey']['visit_id']);
            }
            if (!$state['analytics'] && !$state['marketing']) {
                self::resetIdentity();
                return;
            }
            $_SESSION['website_journey']['privacy'] = $privacy;
        } catch (Throwable $e) {
            self::$visitor = null;
            error_log('Website analytics could not reconcile browser preferences.');
        }
    }

    private static function context(?string $landing = null, ?string $landingUrl = null): ?array
    {
        $state = MetaConsent::state();
        $analytics = $state['analytics'] && WebsiteAnalyticsSettings::enabled('analytics_enabled');
        $marketing = $state['marketing'] && WebsiteAnalyticsSettings::enabled('attribution_enabled');
        if (self::cookieId() !== null) {
            self::consentChanged();
        }
        if (!$analytics && !$marketing) {
            return null;
        }
        $visitor = self::visitor(CustomerAuth::id(), true);
        if ($visitor === null) {
            return null;
        }
        $id = $visitor['id'];
        $pdo = Database::pdo();
        $now = time();
        $journey = $_SESSION['website_journey'] ?? [];
        if (($journey['visitor'] ?? null) !== $id || ($journey['active'] ?? 0) <= $now - self::IDLE) {
            $journey = ['visitor' => $id];
        }
        if ($analytics && empty($journey['visit_id'])) {
            $pdo->prepare('INSERT INTO website_visits (visitor_id, started_at, last_seen_at, landing_path, device_category)
                VALUES (?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?, ?)')
                ->execute([$id, $landing ?? '/other', self::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))]);
            $journey['visit_id'] = (int) $pdo->lastInsertId();
            self::insertEvent($journey['visit_id'], 'website_visit', [], 'start');
            if ($landing !== null) {
                self::insertEvent($journey['visit_id'], 'landing_page_view', [], 'start');
            }
        }
        if ($marketing && $landing !== null && self::isAcquisitionPage($landing)) {
            $query = (string) (parse_url($landingUrl ?? (string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY) ?? '');
            $referrer = $landingUrl === null && WebsiteAnalyticsSettings::enabled('referrer_enabled')
                ? WebsiteAttribution::referrerDomain((string) ($_SERVER['HTTP_REFERER'] ?? ''),
                    (string) parse_url(App::baseUrl(), PHP_URL_HOST)) : null;
            $touch = WebsiteAttribution::capture($query, $landing, $referrer);
            if ($touch !== null) {
                $touches = json_decode((string) ($visitor['marketing_touches'] ?? ''), true) ?: [];
                $updated = WebsiteAttribution::updateTouches($touches, $touch, $now, WebsiteAnalyticsSettings::days('attribution_days'));
                if ($updated !== $touches) {
                    $visitor['marketing_touches'] = json_encode($updated, JSON_THROW_ON_ERROR);
                    $write = $pdo->prepare('UPDATE website_visitors SET marketing_touches = ?, oldest_touch_at = ?
                        WHERE id = ? AND marketing_revision = ?');
                    $write->execute([$visitor['marketing_touches'], gmdate('Y-m-d H:i:s', $updated[0]['at']), $id,
                        $visitor['marketing_revision']]);
                    if ($write->rowCount() === 0) {
                        return null;
                    }
                    self::$visitor = $visitor;
                }
                $journey['current'] = $updated[count($updated) - 1] ?? null;
            }
        }
        if (($journey['heartbeat'] ?? 0) < $now - 60) {
            $journey['heartbeat'] = $now;
            $pdo->prepare('UPDATE website_visitors SET last_seen_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$id]);
            if ($analytics && !empty($journey['visit_id'])) {
                $pdo->prepare('UPDATE website_visits SET last_seen_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$journey['visit_id']]);
            }
        }

        $journey['active'] = $now;
        $journey['privacy'] = (int) $state['analytics'] . ':' . (int) $state['marketing'];
        $_SESSION['website_journey'] = $journey;
        return ['visitor' => $visitor, 'visit_id' => $analytics ? ($journey['visit_id'] ?? null) : null,
            'current' => $marketing ? ($journey['current'] ?? null) : null, 'marketing' => $marketing];
    }

    public static function browserEnabled(): bool
    {
        try {
            return (self::cookieId() !== null || WebsiteAnalyticsSettings::enabled('analytics_enabled')
                || WebsiteAnalyticsSettings::enabled('attribution_enabled')) && self::ready();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Allow a visitor who opts in on the landing page to capture that same-origin arrival. */
    public static function consentedLanding(string $url): void
    {
        try {
            $host = parse_url(App::baseUrl(), PHP_URL_HOST);
            if (!$host || strcasecmp($host, (string) parse_url($url, PHP_URL_HOST)) !== 0) {
                return;
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            $base = url_base();
            if ($base !== '' && str_starts_with($path, $base . '/')) {
                $path = substr($path, strlen($base));
            }
            $path = preg_replace('/\.php$/', '', $path);
            if ($path === '/index') {
                $path = '/';
            }
            if (!preg_match('~^/(?:[a-z0-9_-]+(?:/[a-z0-9_-]{1,120})?)?$~iD', $path)
                || !self::isAcquisitionPage($path)) {
                return;
            }
            self::context($path, $url);
        } catch (Throwable $e) {
            error_log('Website landing consent could not be recorded.');
        }
    }

    private static function device(string $ua): ?string
    {
        $ua = substr($ua, 0, 512);
        return match (true) {
            (bool) preg_match('/\bwv\)|; wv\b/i', $ua) => 'webview',
            (bool) preg_match('/iPad|Tablet|Android(?!.*Mobile)/i', $ua) => 'tablet',
            (bool) preg_match('/Mobile|iPhone|Android/i', $ua) => 'mobile',
            (bool) preg_match('/Windows NT|Macintosh|X11/i', $ua) => 'desktop',
            default => null,
        };
    }

    private static function isAcquisitionPage(string $path): bool
    {
        return $path === '/' || in_array($path, ['/shop', '/search'], true)
            || str_starts_with($path, '/product/') || str_starts_with($path, '/category/')
            || str_starts_with($path, '/page/');
    }

    public static function page(?string $canonical = null, ?array $product = null): void
    {
        if (self::$pageRecorded || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            return;
        }
        self::$pageRecorded = true;
        try {
            $route = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            $path = match ($route) {
                'index.php' => '/', 'shop.php' => '/shop', 'search.php' => '/search',
                'cart.php' => '/cart', 'checkout.php' => '/checkout', 'login.php' => '/login',
                'verify-otp.php' => '/verify-otp',
                'product.php', 'category.php', 'page.php' => (string) $canonical,
                default => '',
            };
            if (!preg_match('~^/(?:[a-z0-9_-]+(?:/[a-z0-9_-]{1,120})?)?$~iD', $path)) {
                return;
            }
            $ctx = self::context($path);
            $visit = $ctx['visit_id'] ?? null;
            if ($visit === null) {
                return;
            }
            if ($route === 'product.php' && !empty($product['product_id'])) {
                self::insertEvent($visit, 'product_view', $product, ($product['product_id'] ?? '') . ':' . ($product['variant_id'] ?? ''));
            }
            if ($route === 'cart.php') {
                self::insertEvent($visit, 'cart_view', [], 'view');
            }
            if ($route === 'checkout.php') {
                self::insertEvent($visit, 'checkout_started', [], 'start');
            }
        } catch (Throwable $e) {
            error_log('Website page analytics could not be recorded.');
        }
    }

    public static function event(string $name, array $details = [], ?string $dedupe = null, bool $diagnostic = false): void
    {
        try {
            if (!WebsiteAnalyticsSettings::enabled('analytics_enabled')
                || ($diagnostic && !WebsiteAnalyticsSettings::enabled('diagnostics_enabled')) || !MetaConsent::analyticsAllowed()) {
                return;
            }
            $visit = self::context()['visit_id'] ?? null;
            if ($visit !== null && $dedupe === null) {
                $count = (int) ($_SESSION['website_journey']['event_count'] ?? 0);
                if ($count >= 300) {
                    return;
                }
                $_SESSION['website_journey']['event_count'] = $count + 1;
            }
            if (!isset($details['product_id']) && !empty($details['variant_id']) && $visit !== null) {
                $lookup = Database::pdo()->prepare('SELECT product_id FROM product_variants WHERE id = ?');
                $lookup->execute([$details['variant_id']]);
                $details['product_id'] = $lookup->fetchColumn() ?: null;
            }
            if ($visit !== null) {
                self::insertEvent($visit, $name, $details, $dedupe);
            }
        } catch (Throwable $e) {
            error_log('Website event could not be recorded.');
        }
    }

    private static function insertEvent(int $id, string $name, array $details, ?string $dedupe): void
    {
        $values = [$id, $name, $dedupe === null ? null : substr(hash('sha256', $dedupe), 0, 32)];
        foreach (['product_id','variant_id','order_id','quantity','amount_paise','cart_value_paise','zone_id',
            'free_delivery','minimum_met','serviceable'] as $field) {
            $values[] = isset($details[$field]) ? max(0, (int) $details[$field]) : null;
        }
        foreach (['band_min_m', 'band_max_m'] as $field) {
            $values[] = is_numeric($details[$field] ?? null) ? (float) $details[$field] : null;
        }
        $reason = $details['reason'] ?? null;
        $values[] = is_string($reason) && preg_match('/^[a-z_]{1,40}$/D', $reason) ? $reason : null;
        Database::pdo()->prepare('INSERT INTO website_funnel_events
            (visit_id,event_name,occurred_at,dedupe_key,product_id,variant_id,order_id,quantity,amount_paise,cart_value_paise,
             zone_id,free_delivery,minimum_met,serviceable,band_min_m,band_max_m,reason) VALUES (?,?,UTC_TIMESTAMP(6),?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE id = id')->execute($values);
    }

    public static function productVariant(int $product, int $variant): void
    {
        try {
            if (!WebsiteAnalyticsSettings::enabled('analytics_enabled') || !MetaConsent::analyticsAllowed()
                || ($visit = self::context()['visit_id'] ?? null) === null) {
                return;
            }
            $stmt = Database::pdo()->prepare("SELECT 1 FROM website_funnel_events e
                JOIN product_variants v ON v.product_id = e.product_id
                JOIN products p ON p.id = v.product_id
                WHERE e.visit_id = ? AND e.event_name = 'product_view' AND e.product_id = ?
                  AND v.id = ? AND v.is_active = 1 AND p.status = 'published' LIMIT 1");
            $stmt->execute([$visit, $product, $variant]);
            if ($stmt->fetchColumn()) {
                self::insertEvent($visit, 'variant_selection', ['product_id' => $product, 'variant_id' => $variant], "$product:$variant");
            }
        } catch (Throwable $e) {
            error_log('Website variant selection could not be recorded.');
        }
    }

    public static function cartMutation(array $result): void
    {
        if (isset($result['website_event'])) {
            [$name, $details, $diagnostic] = $result['website_event'];
            self::event($name, $details, null, $diagnostic);
        }
    }

    public static function delivery(array $totals): void
    {
        if (!empty($totals['delivery_quote_accurate']) && !empty($totals['delivery_serviceable'])) {
            $fee = self::paise($totals['delivery_fee'] ?? null);
            $total = self::paise($totals['total'] ?? null);
            $data = [
                'amount_paise' => $fee, 'cart_value_paise' => $total !== null ? max(0, $total - ($fee ?? 0)) : null,
                'zone_id' => $totals['website_zone_id'] ?? null, 'free_delivery' => $totals['free_delivery_eligible'] ?? null,
                'band_min_m' => $totals['website_band_min_m'] ?? null, 'band_max_m' => $totals['website_band_max_m'] ?? null,
                'minimum_met' => empty($totals['min_order_enabled']) || !empty($totals['min_order_met']), 'serviceable' => true,
            ];
            self::event('delivery_quote_displayed', $data, implode(':', $data));
            if (!$data['minimum_met']) {
                self::event('minimum_order_not_met', $data, implode(':', $data), true);
            }
        } elseif (DeliveryCustomerMessages::isCoverageFailureCode((string) ($totals['delivery_quote_failure_code'] ?? ''))) {
            self::event('delivery_not_serviceable', ['serviceable' => false], 'quote', true);
        }
    }

    public static function paise($amount): ?int
    {
        return is_numeric($amount) && is_finite((float) $amount) && $amount >= 0
            ? (int) round((float) $amount * 100) : null;
    }

    /** Invoked once after the order creation transaction commits. An existing snapshot is immutable. */
    public static function snapshot(int $orderId): void
    {
        try {
            $ctx = self::context();
            if ($ctx === null || (!$ctx['marketing'] && $ctx['visit_id'] === null)) {
                return;
            }
            $touches = $ctx['marketing'] ? WebsiteAttribution::updateTouches(
                json_decode((string) ($ctx['visitor']['marketing_touches'] ?? ''), true) ?: [],
                null, time(), WebsiteAnalyticsSettings::days('attribution_days')
            ) : [];
            $last = $touches[count($touches) - 1] ?? null;
            $current = $ctx['current'];
            if ($current !== null && ($current['at'] ?? 0) < time() - WebsiteAnalyticsSettings::days('attribution_days') * 86400) {
                $current = null;
            }
            $payload = [];
            foreach ([$touches[0] ?? null, $last, $current] as $touch) {
                $payload[] = $touch === null ? null : json_encode(WebsiteAttribution::forOrder($touch), JSON_THROW_ON_ERROR);
            }
            Database::pdo()->prepare('INSERT INTO website_order_attribution
                (order_id,visitor_id,visit_id,created_at,marketing_observed,first_touch,last_touch,current_touch)
                SELECT ?, id, ?, UTC_TIMESTAMP(6), ?, ?, ?, ? FROM website_visitors
                WHERE id = ? AND marketing_revision = ? ON DUPLICATE KEY UPDATE order_id = website_order_attribution.order_id')
                ->execute([$orderId, $ctx['visit_id'], (int) $ctx['marketing'], ...$payload, $ctx['visitor']['id'],
                    $ctx['visitor']['marketing_revision']]);
        } catch (Throwable $e) {
            error_log('Website order attribution could not be saved.');
        }
    }

    /** Record only a signed gateway outcome matching an existing storefront attempt. */
    public static function gatewayDiagnostic(string $gateway, string $reference, string $event): void
    {
        try {
            if ($reference === '' || !WebsiteAnalyticsSettings::enabled('diagnostics_enabled') || !self::ready()) {
                return;
            }
            $match = $gateway === 'cashfree' ? 'o.order_number' : 'p.gateway_order_id';
            $stmt = Database::pdo()->prepare("SELECT p.id, p.order_id FROM payments p
                JOIN orders o ON o.id = p.order_id AND o.order_source = 'storefront'
                WHERE p.gateway = ? AND $match = ? ORDER BY p.id DESC LIMIT 1");
            $stmt->execute([$gateway, $reference]);
            $payment = $stmt->fetch();
            if ($payment) {
                self::orderEvent($event, (int) $payment['order_id'], (int) $payment['id'], true);
            }
        } catch (Throwable $e) {
            error_log('Website gateway diagnostic could not be recorded.');
        }
    }

    public static function orderEvent(string $event, int $orderId, int $recordId, bool $diagnostic = false): void
    {
        try {
            if (!WebsiteAnalyticsSettings::enabled('analytics_enabled') || !self::ready()
                || ($diagnostic && !WebsiteAnalyticsSettings::enabled('diagnostics_enabled'))) {
                return;
            }
            $stmt = Database::pdo()->prepare('SELECT visit_id FROM website_order_attribution WHERE order_id = ?');
            $stmt->execute([$orderId]);
            $id = (int) $stmt->fetchColumn();
            if ($id > 0) {
                self::insertEvent($id, $event, ['order_id' => $orderId], "$orderId:$recordId");
            }
        } catch (Throwable $e) {
            error_log('Website order event could not be recorded.');
        }
    }
}

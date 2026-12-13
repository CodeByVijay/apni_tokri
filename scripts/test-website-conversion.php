<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/website_reports.php';
require_once __DIR__ . '/lib/test_script_safety.php';
TestScriptSafety::assertDisposableDatabaseOrAbort();
$pdo = Database::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== AppEnvironment::databaseName()) {
    throw new RuntimeException('Fixture database mismatch.');
}

function websiteCheck(bool $pass, string $label): void
{
    if (!$pass) {
        throw new RuntimeException('FAIL ' . $label);
    }
    $GLOBALS['checks']++;
    $GLOBALS['messages'][] = $label;
}

function websiteConsent(bool $analytics, bool $marketing): void
{
    $_COOKIE[MetaConsent::COOKIE_NAME] = rtrim(strtr(base64_encode(json_encode([
        'v' => MetaConsent::POLICY_VERSION, 't' => time(), 'a' => $analytics, 'm' => $marketing,
    ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
}

function websiteNextRequest(): void
{
    $class = new ReflectionClass(WebsiteAnalytics::class);
    $class->getProperty('visitor')->setValue(null, null);
    $class->getProperty('pageRecorded')->setValue(null, false);
}

function websiteOrder(int $customer, string $number): int
{
    $pdo = Database::pdo();
    $pdo->prepare("INSERT INTO orders (order_number, customer_id, order_source, status, payment_status, subtotal, grand_total)
        VALUES (?, ?, 'storefront', 'confirmed', 'paid', 200, 200)")->execute([$number, $customer]);
    return (int) $pdo->lastInsertId();
}

function websiteCapture(int $order, string $time, string $suffix, float $refund = 0): void
{
    Database::pdo()->prepare("INSERT INTO payments (order_id,gateway,idempotency_key,gateway_payment_id,currency,amount,
        amount_refunded_inr,metadata_json,status,captured_at) VALUES (?,'cashfree',?,?,'INR',200,?,
        JSON_OBJECT('payment_environment','production'),'captured',?)")
        ->execute([$order, 'idem-website-' . $suffix, 'paid-website-' . $suffix, $refund, $time]);
}

$messages = [];
$checks = 0;
websiteCheck(WebsiteAnalytics::ready() && !WebsiteAnalyticsSettings::enabled('analytics_enabled'), 'clean installer has disabled website schema');
$tagged = 'utm_source=fb&utm_medium=paid_social&utm_campaign=winter&utm_content=clip&utm_term=meal&utm_id=42'
    . '&campaign_id=123456789012345&adset_id=3456&ad_id=4567&site_source_name=ig&placement=story&fbclid=ABCdef012345&ref=TESTREF';
websiteCheck(count(WebsiteAttribution::parameters($tagged)) === 12, 'bounded UTM and Meta dynamic parameters');
websiteCheck(WebsiteAttribution::parameters('utm_source=first&utm_source[]=second&ad_id=%7B%7Bad.id%7D%7D&fbclid=x&utm_term='
    . rawurlencode('customer@example.test') . '&utm_campaign=' . str_repeat('x', 81)) === [], 'reject duplicate, arrays, macros, contacts and oversized parameters');
$redirect = SeoRedirectPath::safeTrackingQueryForRedirect('/product/old?' . $tagged . '&q=private');
websiteCheck(str_contains($redirect, 'ref=TESTREF') && str_contains($redirect, 'ad_id=4567')
    && str_contains($redirect, 'fbclid=ABCdef012345') && !str_contains($redirect, 'private'), 'SEO preserves supported tags and partner referral only');
$first = WebsiteAttribution::capture('utm_source=fb', '/', null);
$last = WebsiteAttribution::capture('utm_source=ig', '/shop', null);
$time = time();
$touches = WebsiteAttribution::updateTouches([], $first, $time - 40 * 86400, 90);
$touches = WebsiteAttribution::updateTouches($touches, $last, $time - 600, 90);
websiteCheck(WebsiteAttribution::updateTouches($touches, null, $time, 90) === $touches, 'direct visit preserves first and latest non-direct touch');
websiteCheck(count(WebsiteAttribution::updateTouches($touches, null, $time, 30)) === 1, 'touch expiry uses configured window');
websiteCheck(!array_key_exists('click_id_hash', WebsiteAttribution::forOrder(WebsiteAttribution::capture($tagged, '/shop', null))['tags']),
    'durable snapshot excludes click identifier');

$settings = ['analytics_enabled'=>'1','attribution_enabled'=>'1','diagnostics_enabled'=>'1',
    'referrer_enabled'=>'0','attribution_days'=>'30','event_days'=>'90','analytics_days'=>'180'];
websiteCheck(WebsiteAnalyticsSettings::save($settings), 'valid dynamic settings saved');
websiteCheck(!WebsiteAnalyticsSettings::save(array_replace($settings, ['analytics_days'=>'15'])), 'inconsistent retention rejected');
$pdo->exec("INSERT INTO customers (mobile,name,is_active) VALUES ('9700077140','Website fixture',1),('9700077141','Second fixture',1)");
$customer = (int) $pdo->lastInsertId();
$other = $customer + 1;
$variant = $pdo->query('SELECT id, product_id, price FROM product_variants WHERE is_active=1 ORDER BY id LIMIT 1')->fetch();
$variantId = (int) $variant['id'];
$productId = (int) $variant['product_id'];
$slug = (string) $pdo->query('SELECT slug FROM products WHERE id=' . $productId)->fetchColumn();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/?' . $tagged;

websiteConsent(false, false);
WebsiteAnalytics::page();
websiteCheck((int) $pdo->query('SELECT COUNT(*) FROM website_visitors')->fetchColumn() === 0, 'no visitor written without consent');
websiteConsent(true, true);
websiteNextRequest();
WebsiteAnalytics::page();
$id = $_COOKIE[WebsiteAnalytics::COOKIE];
$visit = (int) $_SESSION['website_journey']['visit_id'];
websiteCheck($visit > 0 && strlen($id) === 32, 'eligible visit starts with opaque visitor cookie');
$_SERVER['SCRIPT_NAME'] = '/product.php';
$_SERVER['REQUEST_URI'] = '/product/' . $slug;
websiteNextRequest();
WebsiteAnalytics::page('/product/' . $slug, ['product_id'=>$productId,'variant_id'=>$variantId]);
websiteNextRequest();
WebsiteAnalytics::page('/product/' . $slug, ['product_id'=>$productId,'variant_id'=>$variantId]);
WebsiteAnalytics::productVariant($productId, $variantId);
WebsiteAnalytics::productVariant($productId, $variantId);
WebsiteAnalytics::productVariant($productId, $variantId + 100000);
websiteCheck((int) $pdo->query("SELECT COUNT(*) FROM website_funnel_events WHERE event_name='product_view'")->fetchColumn() === 1,
    'duplicate views counted once for this product and variant');
websiteCheck((int) $pdo->query("SELECT COUNT(*) FROM website_funnel_events WHERE event_name='variant_selection'")->fetchColumn() === 1,
    'variant selection deduplicates and requires real catalogue relationship');
$add = CartService::add($slug, (string) $variantId, 1);
websiteCheck(!empty($add['ok']), 'real guest cart mutation accepted');
$before = (int) $pdo->query("SELECT COUNT(*) FROM website_funnel_events WHERE event_name='add_to_cart'")->fetchColumn();
CartService::add($slug, (string) $variantId, -1);
websiteCheck($before === 1 && (int) $pdo->query("SELECT COUNT(*) FROM website_funnel_events WHERE event_name='add_to_cart'")->fetchColumn() === 1,
    'successful adds use real quantity; rejected adds are not conversion events');
AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
AppSettings::set('sms.test.fixed_otp', '112233');
$mobile = (string) $pdo->query('SELECT mobile FROM customers WHERE id=' . $customer)->fetchColumn();
CustomerAuth::issueOtp($mobile);
$otp = CustomerAuth::verifyOtpWithRegistration($mobile, '112233', []);
websiteCheck(!empty($otp['ok']), 'real OTP service verifies returning test customer without an SMS send');
websiteCheck(CustomerAuth::id() === $customer && $_COOKIE[WebsiteAnalytics::COOKIE] === $id
    && (int) $_SESSION['website_journey']['visit_id'] === $visit, 'authenticated session regeneration preserves the same eligible journey');
$_SERVER['SCRIPT_NAME'] = '/checkout.php';
$_SERVER['REQUEST_URI'] = '/checkout';
websiteNextRequest();
WebsiteAnalytics::page();
websiteNextRequest();
WebsiteAnalytics::page();
WebsiteAnalytics::delivery(['delivery_quote_accurate'=>true,'delivery_serviceable'=>true,'delivery_fee'=>30,'total'=>200,'free_delivery_eligible'=>false,
    'website_zone_id'=>1,'website_band_min_m'=>0,'website_band_max_m'=>1500,'min_order_enabled'=>true,'min_order_met'=>true]);
WebsiteAnalytics::event('coupon_rejected', ['reason' => 'coupon_invalid'], 'fixture', true);
$order = websiteOrder($customer, 'WEBTRACK-FIXTURE-1');
WebsiteAnalytics::snapshot($order);
WebsiteAnalytics::orderEvent('payment_initiated', $order, 1);
WebsiteAnalytics::orderEvent('payment_initiated', $order, 1);
WebsiteAnalytics::orderEvent('payment_failed', $order, 1, true);
websiteCapture($order, date('Y-m-d H:i:s', time() + 2), 'first', 10);
$a = $pdo->query('SELECT last_touch FROM website_order_attribution WHERE order_id=' . $order)->fetchColumn();
$_SERVER['SCRIPT_NAME'] = '/shop.php';
$_SERVER['REQUEST_URI'] = '/shop?utm_source=ig&utm_medium=paid';
websiteNextRequest();
WebsiteAnalytics::page();
WebsiteAnalytics::snapshot($order);
websiteCheck($a === $pdo->query('SELECT last_touch FROM website_order_attribution WHERE order_id=' . $order)->fetchColumn()
    && (json_decode($a, true)['source'] ?? null) === 'fb', 'new campaign and duplicate snapshot do not rewrite original attribution');
websiteCheck((int) $pdo->query("SELECT COUNT(*) FROM website_funnel_events WHERE event_name='checkout_started'")->fetchColumn() === 1,
    'checkout refresh keeps one stage per visit');
websiteCheck((int) $pdo->query("SELECT COUNT(*) FROM website_funnel_events WHERE event_name='payment_initiated'")->fetchColumn() === 1,
    'gateway return and repeated payment initiation use original visit and unique payment ID');

$_SESSION['website_journey']['active'] = time() - 1900;
$_SERVER['REQUEST_URI'] = '/shop';
websiteNextRequest();
WebsiteAnalytics::page();
$visit2 = (int) $_SESSION['website_journey']['visit_id'];
websiteCheck($visit2 !== $visit && $_COOKIE[WebsiteAnalytics::COOKIE] === $id && empty($_SESSION['website_journey']['current']),
    'returning visitor starts a new direct session without overwriting prior paid touch');
WebsiteAnalytics::event('checkout_started', [], 'fixture');
$second = websiteOrder($customer, 'WEBTRACK-FIXTURE-2');
WebsiteAnalytics::snapshot($second);
websiteCapture($second, date('Y-m-d H:i:s', time() + 4), 'second');
WebsiteAnalytics::orderEvent('order_cancelled', $second, $second, true);
$pdo->exec("UPDATE orders SET status='cancelled' WHERE id=" . $second);
WebsiteAnalytics::orderEvent('confirmed_refund', $order, $order, true);

$date = date('Y-m-d');
$range = WebsiteReports::range($date, $date);
$funnel = WebsiteReports::funnel($range);
websiteCheck($funnel['eligible_sessions'] === 2 && $funnel['unique_visitors'] === 1, 'cohort distinguishes two sessions and one visitor');
websiteCheck(array_column($funnel['funnel'], 'count') === [2,1,1,1,1,1,1] && $funnel['overall_conversion_rate'] === 50.0,
    'hand-counted sequential cohort progression and 50 percent overall conversion');
$orders = WebsiteReports::paidOrders($range, [], 1, 25);
websiteCheck((int) $orders['totals']['paid_orders'] === 2 && (int) $orders['totals']['purchasing_customers'] === 1
    && (float) $orders['totals']['gross_paid_inr'] === 400.0 && (float) $orders['totals']['confirmed_refund_inr'] === 10.0
    && (int) $orders['totals']['cancelled_orders'] === 1, 'two captured orders, one purchasing customer, refunds and cancellation reported separately');
websiteCheck((int) WebsiteReports::paidOrders($range, ['source'=>'fb'], 1, 25)['totals']['paid_orders'] === 1
    && (int) WebsiteReports::paidOrders($range, ['source'=>'ig'], 1, 25)['totals']['paid_orders'] === 1,
    'last non-direct order attribution filters and distinct order revenue');
websiteCheck((int) WebsiteReports::acquisition($range, [])['totals']['new_customers'] === 1,
    'new/returning customer counts remain non-overlapping');
$pdo->prepare("UPDATE website_order_attribution SET last_touch = JSON_OBJECT('tags',JSON_OBJECT('ad_id','12345'))
    WHERE order_id = ?")->execute([$order]);
$partial = WebsiteReports::paidOrders($range, [], 1, 25);
websiteCheck((int) $partial['totals']['partial_attribution_orders'] === 1
    && (int) $partial['totals']['attributed_orders'] === 1, 'a valid ad tag without source or medium is partial attribution');
$pdo->prepare('UPDATE website_order_attribution SET last_touch = ? WHERE order_id = ?')->execute([$a, $order]);
$products = WebsiteReports::products($range, [], 1, 25);
websiteCheck((float) $products['rows'][0]['view_to_cart_rate'] === 100.0, 'known product cohort converts to cart at 100 percent');
websiteCheck($products['status'] === 'partial'
    && WebsiteReports::diagnostics($range, 'delivery')['quote_outcomes'][0]['fee_paise'] === 3000,
    'product and delivery reporting use actual recorded facts and amounts');
websiteCheck(count(WebsiteReports::diagnostics($range, 'payment')['events']) >= 3
    && WebsiteReports::landingPages($range, 1, 25)['status'] === 'partial', 'diagnostics and landing reports operate');
$prior = WebsiteReports::range($range['previous_from'], $range['previous_to']);
websiteCheck(WebsiteReports::funnel($prior)['eligible_sessions'] === null
    && (int) WebsiteReports::paidOrders($prior, [], 1, 25)['totals']['paid_orders'] === 0,
    'empty cohort is unavailable; verified payment query can observe zero');
websiteCheck($prior['utc_end'] === $range['utc_start'], 'report timezone uses contiguous exclusive date boundaries');
$pdo->exec('UPDATE website_visits SET started_at = started_at - INTERVAL 1 DAY WHERE id=' . $visit);
$crossDate = WebsiteReports::funnel($prior);
websiteCheck($crossDate['eligible_sessions'] === 1 && $crossDate['funnel'][6]['count'] === 1,
    'cohort includes later-dated purchase inside follow-up window');
$pdo->exec('UPDATE website_visits SET started_at = started_at + INTERVAL 1 DAY WHERE id=' . $visit);


websiteConsent(true, false);
WebsiteAnalytics::consentChanged(true);
websiteCheck($pdo->query('SELECT last_touch FROM website_order_attribution WHERE order_id=' . $order)->fetchColumn() === null
    && (int) $pdo->query('SELECT COUNT(*) FROM website_visits')->fetchColumn() === 2, 'marketing withdrawal redacts touches while analytics consent remains');
websiteConsent(false, false);
WebsiteAnalytics::consentChanged(true);
websiteCheck((int) $pdo->query('SELECT COUNT(*) FROM website_visits')->fetchColumn() === 0
    && (int) $pdo->query('SELECT COUNT(*) FROM website_funnel_events')->fetchColumn() === 0, 'analytics withdrawal erases linked sessions and events');
websiteCheck((int) WebsiteReports::paidOrders($range, [], 1, 25)['totals']['paid_orders'] === 2, 'withdrawal preserves real order/payment accounting');

websiteConsent(true, true);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/';
websiteNextRequest();
WebsiteAnalytics::page();
$oldIdentity = $_COOKIE[WebsiteAnalytics::COOKIE];
CustomerAuth::loginById($other);
websiteNextRequest();
WebsiteAnalytics::page();
websiteCheck($_COOKIE[WebsiteAnalytics::COOKIE] !== $oldIdentity, 'direct account switching rotates the measurement identity');
CustomerAuth::logout();
websiteCheck(!isset($_COOKIE[WebsiteAnalytics::COOKIE]), 'logout clears the measurement cookie');
$pdo->exec('RENAME TABLE website_funnel_events TO website_funnel_events_fixture_hold');
try {
    $cart = CartService::add($slug, (string) $variantId, 1);
    websiteCheck(!empty($cart['ok']) && CustomerAuth::id() === null, 'real cart operation succeeds during analytics storage failure');
} finally {
    $pdo->exec('RENAME TABLE website_funnel_events_fixture_hold TO website_funnel_events');
}

foreach ($messages as $message) {
    echo "PASS $message\n";
}
echo "PASS $checks website conversion checks\n";

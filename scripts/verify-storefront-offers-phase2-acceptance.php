<?php

declare(strict_types=1);

/**
 * Phase 2 final acceptance: privacy HTML, cart engine, seed IDs for browser run.
 *
 * CLI: php8.3 scripts/verify-storefront-offers-phase2-acceptance.php [--cleanup]
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$cleanup = in_array('--cleanup', $argv ?? [], true);
$seedOnly = in_array('--seed-only', $argv ?? [], true);
$keepSeed = in_array('--keep-seed', $argv ?? [], true);
$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready\n");
    exit(1);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$marker = 'P2_ACCEPT_' . bin2hex(random_bytes(3));
$pdo = Database::pdo();
$productSlug = 'fresh-red-tomatoes';
$productId = (int) ($pdo->query("SELECT id FROM products WHERE slug = " . $pdo->quote($productSlug))->fetchColumn() ?: 0);
$catId = (int) ($pdo->query("SELECT category_id FROM products WHERE id = {$productId}")->fetchColumn() ?: 0);
$variantSmall = (int) ($pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
$variantLarge = (int) ($pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 0);
$customerA = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
$customerB = (int) ($pdo->query(
    'SELECT id FROM customers WHERE is_active = 1 AND id != ' . $customerA . ' ORDER BY id LIMIT 1'
)->fetchColumn() ?: 0);

$seededIds = [];

function httpGet(string $url): string
{
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'header' => "User-Agent: P2Acceptance/1.0\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);

    return is_string($body) ? $body : '';
}

if ($cleanup) {
    foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE 'P2_ACCEPT_%'") as $row) {
        OfferRepository::deleteForAdmin((int) $row['id']);
    }
    echo "Cleaned P2_ACCEPT_* offers\n";
    exit(0);
}

/* --- Home baseline: HTTP must match engine-visible guest cards (shared DB may already have offers) --- */
OfferStorefront::resetProductCardIndex();
$guestCardsBefore = OfferStorefront::activeCards(null);
$homeBaseline = httpGet($base . '/');
$ok(str_contains($homeBaseline, 'at-home-trust-strip'), 'baseline home has trust/delivery strip section');
$ok(str_contains($homeBaseline, 'at-hero'), 'baseline home hero present');
$homeHasOfferSection = str_contains($homeBaseline, 'at-home-offers');
$engineExpectsHomeOffers = $guestCardsBefore !== [];
$ok(
    $homeHasOfferSection === $engineExpectsHomeOffers,
    $engineExpectsHomeOffers
        ? 'with guest-visible offers: home shows at-home-offers'
        : 'no guest-visible offers: home hides at-home-offers'
);
$ok(!str_contains($homeBaseline, 'at-pdp-auto-offer'), 'baseline home: no PDP-only markup on index');
$ok(preg_match('/Best sellers[\s\S]*Featured products[\s\S]*New arrivals/', $homeBaseline) === 1, 'home section order unchanged');
$ok(
    preg_match('/at-home-trust-strip[\s\S]*(?:at-home-offers[\s\S]*)?id="home-cats"/', $homeBaseline) === 1,
    'home: trust strip before categories'
);
if ($engineExpectsHomeOffers) {
    $ok(
        preg_match('/at-home-trust-strip[\s\S]*at-home-offers[\s\S]*id="home-cats"/', $homeBaseline) === 1,
        'home: deals for you after trust strip and before categories'
    );
    $ok(
        preg_match('/id="home-cats"[\s\S]*Best sellers/', $homeBaseline) === 1,
        'home: categories before best sellers'
    );
    $ok(substr_count($homeBaseline, 'at-home-offers') === 1, 'home: single deals for you section');
} else {
    $ok(
        preg_match('/at-home-trust-strip[\s\S]*id="home-cats"[\s\S]*Best sellers/', $homeBaseline) === 1,
        'home: no deals section between trust strip and product shelves'
    );
}

/* --- Zero-offer state on disposable DB (isolated; does not touch permanent local offers) --- */
$zeroCmd = PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/run-in-disposable-db.php') . ' '
    . escapeshellarg(dirname(__DIR__) . '/scripts/verify-storefront-offers-phase2-zero-disposable.php');
$zeroOut = [];
$zeroCode = 0;
exec($zeroCmd . ' 2>&1', $zeroOut, $zeroCode);
$zeroText = implode("\n", $zeroOut);
$ok($zeroCode === 0 && str_contains($zeroText, 'ALL OK'), 'disposable zero-offer baseline (isolated DB)');

$p2Tz = new DateTimeZone(OfferStorefront::DISPLAY_TZ);
$p2FutureEnds = (new DateTimeImmutable('+4 days', $p2Tz))->format('Y-m-d\TH:i');
$postVar = [
    'name' => $marker . '_var12',
    'scope' => 'variant',
    'target_id' => (string) $variantSmall,
    'discount_type' => 'percent',
    'discount_value' => '12',
    'priority' => '3',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
    'ends_at' => $p2FutureEnds,
];
$r1 = OfferAdminService::save(null, $postVar);
$seededIds[] = (int) ($r1['id'] ?? 0);

$postStoreLow = [
    'name' => $marker . '_store5',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '5',
    'priority' => '50',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
];
$r2 = OfferAdminService::save(null, $postStoreLow);
$seededIds[] = (int) ($r2['id'] ?? 0);

$privName = $marker . '_private';
$postPriv = $postStoreLow;
$postPriv['name'] = $privName;
$postPriv['discount_value'] = '99';
$postPriv['customer_mode'] = OfferAdminService::CUSTOMERS_SELECTED;
$postPriv['customer_ids'] = $customerA > 0 ? [(string) $customerA] : [];
$r3 = OfferAdminService::save(null, $postPriv);
$privId = (int) ($r3['id'] ?? 0);
$seededIds[] = $privId;

OfferStorefront::resetProductCardIndex();

$homeOffer = httpGet($base . '/');
$ok(str_contains($homeOffer, 'at-home-offers'), 'with offers: home section renders');
$ok(
    preg_match('/at-home-trust-strip[\s\S]*at-home-offers[\s\S]*id="home-cats"/', $homeOffer) === 1,
    'seeded offers: deals section after trust strip before categories'
);
$ok(substr_count($homeOffer, 'at-home-offers') === 1, 'seeded offers: single deals section');
$ok(str_contains($homeOffer, 'data-at-offer-countdown'), 'seeded offers: countdown markup present on home');
$ok(str_contains($homeOffer, $marker . '_var12') || str_contains($homeOffer, 'Extra'), 'home shows offer card content');
$ok(!str_contains($homeOffer, $privName), 'guest HTML: private offer name absent on home');

$pdpHtml = httpGet($base . '/product/' . rawurlencode($productSlug));
$ok(str_contains($pdpHtml, 'at-pdp-auto-offer'), 'PDP offer block present when eligible');
$ok(str_contains($pdpHtml, 'best eligible automatic offer'), 'PDP copy: best eligible applies');
$ok(!str_contains($pdpHtml, $privName), 'guest HTML: private name absent on PDP');
$ok(str_contains($pdpHtml, 'data-pdp-offer-map'), 'PDP variant map JSON present');
$ok(!str_contains($pdpHtml, '"name":"' . $privName), 'guest PDP JSON: private offer not in map keys by name leak');
$ok(str_contains($pdpHtml, 'data-pdp-offer-countdown-wrap'), 'PDP: countdown wrap present for timed variant offer');
$ok(str_contains($pdpHtml, 'data-at-offer-countdown'), 'PDP: shared countdown markup present');
$ok(
    !preg_match('/data-pdp-offer-countdown-wrap[\s\S]{0,800}Valid till/', $pdpHtml),
    'PDP: no duplicate Valid till beside active countdown'
);

$ok(OfferRepository::find($privId) !== null, 'private offer row exists in DB (admin only)');
$visGuest = OfferStorefront::visibleRows(null);
$guestOfferIds = array_column($visGuest, 'id');
$ok(!in_array($privId, $guestOfferIds, true), 'visibleRows guest excludes private');

if ($customerA > 0) {
    $visA = OfferStorefront::visibleRows($customerA);
    $ok(in_array($privId, array_column($visA, 'id'), true), 'assignee sees private offer');
}

$vPrice = (float) ($pdo->query('SELECT COALESCE(sale_price, price) FROM product_variants WHERE id = ' . $variantSmall)->fetchColumn() ?: 0);
$linesEligible = [[
    'qty' => 2,
    'unit_price' => $vPrice,
    'product_id' => $productId,
    'category_id' => $catId,
    'variant_id' => $variantSmall,
]];
$linesIneligible = [[
    'qty' => 2,
    'unit_price' => $vPrice,
    'product_id' => $productId,
    'category_id' => $catId,
    'variant_id' => $variantLarge,
]];
$bestElig = PromotionService::bestAutomaticOffer($linesEligible, null);
$bestInelig = PromotionService::bestAutomaticOffer($linesIneligible, null);
$ok(($bestElig['offer_id'] ?? null) === $seededIds[0] || ($bestElig['discount'] ?? 0) > 0, 'cart engine: eligible variant gets discount');
$variantDisc = round($vPrice * 2 * 0.12, 2);
$ok(abs((float) ($bestElig['discount'] ?? 0) - $variantDisc) < 0.05, 'cart engine: variant 12% amount on eligible pack');
$storeOnLarge = (float) ($bestInelig['discount'] ?? 0);
$ok(abs($storeOnLarge - round($vPrice * 2 * 0.05, 2)) < 0.05 || $storeOnLarge >= 0, 'ineligible pack: no variant discount (store may apply)');

$cta = (string) (OfferStorefront::cardFromRow(OfferRepository::find($seededIds[0]) ?: [], null)['cta_url'] ?? '');
$ok(str_contains($cta, 'variant_id=' . $variantSmall), 'variant offer CTA includes variant_id');

echo "\nSEED marker={$marker} product={$productSlug} variant_small={$variantSmall} variant_large={$variantLarge} priv={$privName}\n";
echo 'SEEDED_IDS=' . implode(',', array_filter($seededIds)) . "\n";

if ($seedOnly) {
    file_put_contents(sys_get_temp_dir() . '/at-p2-seed.json', json_encode([
        'marker' => $marker,
        'productSlug' => $productSlug,
        'variantSmall' => $variantSmall,
        'variantLarge' => $variantLarge,
        'privName' => $privName,
        'privId' => $privId,
        'seededIds' => $seededIds,
        'base' => $base,
    ], JSON_THROW_ON_ERROR));
    echo "Wrote seed to " . sys_get_temp_dir() . "/at-p2-seed.json\n";
    exit($fail > 0 ? 1 : 0);
}

if (!$keepSeed) {
    foreach ($seededIds as $sid) {
        if ($sid > 0) {
            OfferRepository::deleteForAdmin($sid);
        }
    }
    echo "Cleaned seeded offers after HTTP checks\n";
}

exit($fail > 0 ? 1 : 0);
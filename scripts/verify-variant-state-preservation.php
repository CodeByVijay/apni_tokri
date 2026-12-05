<?php

declare(strict_types=1);

/**
 * Variant availability (product_variants.is_active) preservation — real admin HTTP workflow.
 *
 * Creates ONE throwaway product (3 variants: 2 active, 1 inactive), drives the real admin
 * product-edit form (browser-style form serialisation: no variant availability field is ever
 * posted, exactly like the live admin UI) and asserts after every save path that
 *   - active variants stay active, the inactive variant stays inactive,
 *   - stock / SKU / name are untouched,
 *   - the storefront PDP still offers exactly the active variants with the DB-correct price.
 * The throwaway product is removed at the end. Never run against production.
 *
 * CLI: APNI_TOKRI_VERIFY_BASE_URL=... APNI_TOKRI_VERIFY_ADMIN_EMAIL=... APNI_TOKRI_VERIFY_ADMIN_PASS=... \
 *      php8.3 scripts/verify-variant-state-preservation.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/catalogue/product_admin_save.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (str_contains(strtolower($dbName), 'prod')) {
    fwrite(STDERR, "ABORT: refusing to run on a production-like database.\n");
    exit(2);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: ''));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: '');
$httpEnabled = $email !== '' && $pass !== '' && function_exists('curl_init');

// ---------------------------------------------------------------------------------------------
// Part A — repository / form-parser contract (no HTTP)
// ---------------------------------------------------------------------------------------------
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, $email !== '' ? $email : 'admin@apnitokri.local', 'Super Admin');

$tag = bin2hex(random_bytes(3));
$catId = (int) ($pdo->query("SELECT id FROM categories WHERE status = 'published' ORDER BY id LIMIT 1")->fetchColumn() ?: 1);
$prod = ProductRepository::saveGeneral(null, [
    'name' => 'ZZ Variant State Probe ' . $tag,
    'slug' => 'zz-variant-state-probe-' . $tag,
    'category_id' => $catId,
    'status' => 'published',
    'product_type' => 'cut',
]);
$pid = (int) ($prod['id'] ?? 0);
if ($pid <= 0) {
    echo "FAIL: could not create probe product\n";
    exit(1);
}
$slug = 'zz-variant-state-probe-' . $tag;

$cleanup = static function () use ($pdo, $pid): void {
    try {
        foreach (['price_suggestions', 'product_ingredients', 'product_variant_costing', 'product_attributes'] as $t) {
            try {
                $pdo->exec('DELETE FROM ' . $t . ' WHERE product_id = ' . (int) $pid);
            } catch (Throwable) {
            }
        }
        $pdo->exec('DELETE FROM product_variants WHERE product_id = ' . (int) $pid);
        $pdo->exec('DELETE FROM products WHERE id = ' . (int) $pid);
        CatalogueGateway::reset();
    } catch (Throwable $e) {
        fwrite(STDERR, 'cleanup warning: ' . $e->getMessage() . PHP_EOL);
    }
};

$res = ProductRepository::saveVariants($pid, [
    ['id' => '', 'name' => '100 g', 'sku' => 'ZZVS-' . $tag . '-A', 'price' => '30', 'stock_qty' => 11, 'is_active' => 1],
    ['id' => '', 'name' => '250 g', 'sku' => 'ZZVS-' . $tag . '-B', 'price' => '60', 'sale_price' => '55', 'stock_qty' => 12, 'is_active' => 1],
    ['id' => '', 'name' => '500 g', 'sku' => 'ZZVS-' . $tag . '-C', 'price' => '110', 'stock_qty' => 13, 'is_active' => 0],
], false);
$ok(!empty($res['ok']), 'probe variants created (2 active, 1 explicitly inactive)');

$snapshot = static function () use ($pdo, $pid): array {
    $st = $pdo->prepare('SELECT id, name, sku, stock_qty, is_active, price, sale_price FROM product_variants WHERE product_id = ? ORDER BY sort_order, id');
    $st->execute([$pid]);

    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$base0 = $snapshot();
[$vA, $vB, $vC] = array_map(static fn (array $r): int => (int) $r['id'], $base0);
$expectActive = [$vA => 1, $vB => 1, $vC => 0];

$stateOk = static function (string $label) use ($snapshot, $base0, $expectActive, $ok): void {
    $now = $snapshot();
    $active = [];
    $stable = true;
    foreach ($now as $i => $r) {
        $active[(int) $r['id']] = (int) $r['is_active'];
        foreach (['name', 'sku', 'stock_qty'] as $k) {
            if ((string) $r[$k] !== (string) ($base0[$i][$k] ?? '')) {
                $stable = false;
            }
        }
    }
    $ok($active === $expectActive, $label . ': is_active unchanged (' . json_encode($active) . ')');
    $ok($stable, $label . ': name / SKU / stock unchanged');
};

// Repository contract: missing key never flips an existing variant.
$rowsNoActive = [];
foreach ($snapshot() as $r) {
    $rowsNoActive[] = ['id' => (string) $r['id'], 'name' => $r['name'], 'sku' => $r['sku'], 'price' => $r['price'], 'sale_price' => (string) ($r['sale_price'] ?? ''), 'stock_qty' => $r['stock_qty']];
}
ProductRepository::saveVariants($pid, $rowsNoActive, true);
$stateOk('repository save with is_active omitted');

// Admin form parser: existing ids omit is_active, new rows default to active (existing behaviour).
$parsed = ProductAdminForm::variantRowsFromPost([
    'variant_name' => ['100 g', 'New pack'],
    'variant_id' => [(string) $vA, ''],
    'variant_price' => ['30', '10'],
    'variant_stock' => ['11', '5'],
]);
$ok(!array_key_exists('is_active', $parsed[0]), 'form parser: existing variant row carries no is_active');
$ok(($parsed[1]['is_active'] ?? null) === 1, 'form parser: new variant row defaults to active');
$forRepo = ProductAdminForm::variantRowsForRepository($parsed);
$ok(!array_key_exists('is_active', $forRepo[0]) && ($forRepo[1]['is_active'] ?? null) === 1, 'variantRowsForRepository keeps the same contract');

// Explicit values are still honoured.
$explicit = $rowsNoActive;
$explicit[0]['is_active'] = 0;
$explicit[2]['is_active'] = 1;
ProductRepository::saveVariants($pid, $explicit, true);
$tmp = $snapshot();
$ok((int) $tmp[0]['is_active'] === 0 && (int) $tmp[2]['is_active'] === 1, 'explicit is_active 0/1 is still honoured');
$explicit[0]['is_active'] = 1;
$explicit[2]['is_active'] = 0;
ProductRepository::saveVariants($pid, $explicit, true);
$stateOk('restore baseline after explicit toggle');

if (!$httpEnabled) {
    echo "SKIP: set APNI_TOKRI_VERIFY_ADMIN_EMAIL / APNI_TOKRI_VERIFY_ADMIN_PASS for the HTTP admin workflow\n";
    $cleanup();
    echo ($fail === 0 ? 'VARIANT STATE (repository) OK' : "FAILURES: $fail") . PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}

// ---------------------------------------------------------------------------------------------
// Part B — real admin HTTP workflow
// ---------------------------------------------------------------------------------------------
$cookie = tempnam(sys_get_temp_dir(), 'atvs');
$csrfField = Csrf::fieldName();
$req = static function (string $url, ?string $body = null) use ($cookie): array {
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false];
    if ($body !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $out = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $out];
};
$csrfIn = static function (string $html) use ($csrfField): string {
    return preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $html, $m) ? $m[1] : '';
};

$login = $req($base . '/admin/login');
$req($base . '/admin/login', http_build_query([$csrfField => $csrfIn($login['body']), 'email' => $email, 'password' => $pass]));

/** Browser-style serialisation of a form: list of [name, value] pairs. */
$serialize = static function (string $html, string $formId): array {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $pairs = [];
    foreach ($xp->query('//form[@id="' . $formId . '"]//input|//form[@id="' . $formId . '"]//select|//form[@id="' . $formId . '"]//textarea') as $el) {
        /** @var DOMElement $el */
        $name = $el->getAttribute('name');
        if ($name === '' || $el->hasAttribute('disabled')) {
            continue;
        }
        $tagName = strtolower($el->tagName);
        if ($tagName === 'input') {
            $type = strtolower($el->getAttribute('type') ?: 'text');
            if (in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)) {
                continue;
            }
            if (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) {
                continue;
            }
            $pairs[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : ($type === 'checkbox' ? 'on' : '')];
        } elseif ($tagName === 'select') {
            $val = null;
            foreach ($xp->query('.//option', $el) as $opt) {
                /** @var DOMElement $opt */
                if ($opt->hasAttribute('selected')) {
                    $val = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                }
            }
            if ($val === null) {
                $first = $xp->query('.//option', $el)->item(0);
                $val = $first instanceof DOMElement ? ($first->hasAttribute('value') ? $first->getAttribute('value') : $first->textContent) : '';
            }
            $pairs[] = [$name, $val];
        } else {
            $pairs[] = [$name, $el->textContent];
        }
    }

    return $pairs;
};
$encode = static function (array $pairs): string {
    $parts = [];
    foreach ($pairs as [$k, $v]) {
        $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
    }

    return implode('&', $parts);
};
$setPair = static function (array $pairs, string $name, string $value): array {
    $found = false;
    foreach ($pairs as &$p) {
        if ($p[0] === $name) {
            $p[1] = $value;
            $found = true;
        }
    }
    unset($p);
    if (!$found) {
        $pairs[] = [$name, $value];
    }

    return $pairs;
};
$dropPrefix = static fn (array $pairs, array $prefixes): array => array_values(array_filter(
    $pairs,
    static function (array $p) use ($prefixes): bool {
        foreach ($prefixes as $pre) {
            if (str_starts_with($p[0], $pre)) {
                return false;
            }
        }

        return true;
    }
));

$editUrl = $base . '/admin/products/edit?id=' . $pid;
$publishedSlugUrl = $base . '/product/' . rawurlencode($slug);

$assertStorefront = static function (string $label) use ($req, $publishedSlugUrl, $snapshot, $ok, $vA, $vB, $vC): void {
    CatalogueGateway::reset();
    $page = $req($publishedSlugUrl);
    $html = $page['body'];
    $rows = $snapshot();
    $firstActive = null;
    foreach ($rows as $r) {
        if ((int) $r['is_active'] === 1) {
            $firstActive = $r;
            break;
        }
    }
    $ok($page['code'] === 200, $label . ': storefront PDP HTTP 200');
    $ok(str_contains($html, 'id="variant-' . $vA . '"') && str_contains($html, 'id="variant-' . $vB . '"'), $label . ': PDP offers both active packs');
    $ok(!str_contains($html, 'id="variant-' . $vC . '"'), $label . ': PDP does not offer the inactive pack');
    if ($firstActive !== null) {
        $prices = catalogue_variant_prices($firstActive);
        $priceLabel = Security::escape(catalogue_format_price((float) $prices['display']));
        $ok(preg_match('/id="at-product-price"[^>]*>\s*' . preg_quote($priceLabel, '/') . '\s*</', $html) === 1, $label . ': PDP displays DB price ' . $priceLabel . ' (not ₹0)');
    }
};

$assertStorefront('baseline');

$fetchPairs = static function () use ($req, $editUrl, $serialize): array {
    $page = $req($editUrl);

    return ['html' => $page['body'], 'pairs' => $serialize($page['body'], 'at-product-edit-form')];
};

$f = $fetchPairs();
$ok(count($f['pairs']) > 10, 'edit form serialised (' . count($f['pairs']) . ' fields)');
if (count($f['pairs']) <= 10) {
    echo "ABORT: admin login or edit form unavailable — remaining HTTP checks would be vacuous.\n";
    @unlink($cookie);
    $cleanup();
    exit(1);
}
$ok(!array_filter($f['pairs'], static fn (array $p): bool => str_contains($p[0], 'active')), 'live admin form posts no variant availability field (as in production UI)');
$csrf = $csrfIn($f['html']);

// 1. General tab edit — scoped save_general (no costing / variants writes)
$pairs = $dropPrefix($f['pairs'], ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']);
$pairs = $setPair($pairs, 'action', ProductAdminSave::ACTION_GENERAL);
$pairs = $setPair($pairs, 'short_description', 'Probe short description ' . $tag);
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'General save redirects (HTTP ' . $r['code'] . ')');
$stateOk('General tab save');
$ok((string) $pdo->query('SELECT short_description FROM products WHERE id = ' . $pid)->fetchColumn() === 'Probe short description ' . $tag, 'General save was really applied (short description persisted)');
$assertStorefront('after General save');

// 2. Attributes tab edit
$pairs = $f['pairs'];
$pairs = $dropPrefix($pairs, ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']);
$pairs = $setPair($pairs, 'action', ProductAdminSave::ACTION_ATTRIBUTES);
$pairs[] = ['attr_label[]', 'Origin'];
$pairs[] = ['attr_value[]', 'Local farm'];
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'Attributes save redirects (HTTP ' . $r['code'] . ')');
$stateOk('Attributes tab save');
$ok((int) $pdo->query("SELECT COUNT(*) FROM product_attributes WHERE product_id = " . $pid . " AND attr_key = 'Origin'")->fetchColumn() === 1, 'Attributes save was really applied (Origin attribute persisted)');
$assertStorefront('after Attributes save');

// 3. SEO tab edit
$f = $fetchPairs();
$pairs = $dropPrefix($f['pairs'], ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']);
$pairs = $setPair($pairs, 'action', ProductAdminSave::ACTION_SEO);
$pairs = $setPair($pairs, 'meta_title', 'Probe SEO title ' . $tag);
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'SEO save redirects (HTTP ' . $r['code'] . ')');
$stateOk('SEO tab save');
$ok((string) $pdo->query('SELECT meta_title FROM products WHERE id = ' . $pid)->fetchColumn() === 'Probe SEO title ' . $tag, 'SEO save was really applied (meta title persisted)');
$assertStorefront('after SEO save');

// 4. Images tab (no image change) — scoped save_images
$f = $fetchPairs();
$pairs = $dropPrefix($f['pairs'], ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']);
$pairs = $setPair($pairs, 'action', ProductAdminSave::ACTION_IMAGES);
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'Images-tab (no-op) save redirects (HTTP ' . $r['code'] . ')');
$stateOk('Images tab / no-op save');
$assertStorefront('after Images/no-op save');

// 5. Cost & pricing — Save & calculate prices (Simple Setup)
$tomatoId = (int) ($pdo->query("SELECT id FROM raw_materials WHERE is_active = 1 AND purchase_rate > 0 ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$f = $fetchPairs();
$pairs = $dropPrefix($f['pairs'], ['ing_']);
$pairs = $setPair($pairs, 'action', 'save_pricing_calc');
$pairs = $setPair($pairs, 'pricing_save_mode', 'save_pricing_calc');
$pairs = $setPair($pairs, 'pricing_present', '1');
$pairs = $setPair($pairs, 'simple_mode', '1');
$pairs = $setPair($pairs, 'simple_material', (string) $tomatoId);
$pairs = $setPair($pairs, 'simple_wastage', '10');
foreach ([[$vA, '100', 'g'], [$vB, '250', 'g'], [$vC, '500', 'g']] as [$vid, $q, $u]) {
    $pairs = $setPair($pairs, 'vcost[' . $vid . '][qty]', $q);
    $pairs = $setPair($pairs, 'vcost[' . $vid . '][qty_unit]', $u);
    $pairs = $setPair($pairs, 'vcost[' . $vid . '][recipe_multiplier]', '1');
}
$before = $snapshot();
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'Save & calculate prices redirects (HTTP ' . $r['code'] . ')');
$stateOk('Save & calculate prices');
$ok((int) $pdo->query('SELECT COUNT(*) FROM price_suggestions WHERE product_id = ' . $pid)->fetchColumn() >= 1, 'Save & calculate really produced price suggestions');
$after = $snapshot();
$samePrices = true;
foreach ($before as $i => $b) {
    if ((string) $b['price'] !== (string) $after[$i]['price'] || (string) ($b['sale_price'] ?? '') !== (string) ($after[$i]['sale_price'] ?? '')) {
        $samePrices = false;
    }
}
$ok($samePrices, 'Save & calculate leaves live regular/sale prices untouched');
$assertStorefront('after Save & calculate');

// 6. General save while pricing panel fields are present (must not run atomic costing)
$f = $fetchPairs();
$csrf = $csrfIn($f['html']);
$pairs = $setPair($f['pairs'], 'action', ProductAdminSave::ACTION_GENERAL);
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'save_general with pricing fields in form redirects (HTTP ' . $r['code'] . ')');
$stateOk('save_general with pricing panel present');
$assertStorefront('after save_general with pricing panel');

$baselinePrices = $snapshot();
// 7. Review actions: calculate, accept all, Accept & Save All Prices
foreach (['review_calculate', 'review_accept_all', 'review_accept_publish_all'] as $act) {
    $page = $req($editUrl);
    $tok = $csrfIn($page['body']);
    $r = $req($editUrl, http_build_query([$csrfField => $tok, 'action' => $act, 'id' => (string) $pid]));
    $ok(in_array($r['code'], [200, 302, 303], true), $act . ' responded (HTTP ' . $r['code'] . ')');
    $stateOk($act);
    if ($act === 'review_accept_publish_all') {
        $changed = false;
        foreach ($snapshot() as $i => $row) {
            if ((string) $row['price'] !== (string) $baselinePrices[$i]['price'] || (string) ($row['sale_price'] ?? '') !== (string) ($baselinePrices[$i]['sale_price'] ?? '')) {
                $changed = true;
            }
        }
        $ok($changed, 'Accept & Save All Prices really published new selling prices');
    }
    $assertStorefront('after ' . $act);
}

// 8. save_general again after prices were published (must not touch variants / availability)
$f = $fetchPairs();
$pairs = $setPair($f['pairs'], 'action', ProductAdminSave::ACTION_GENERAL);
$r = $req($editUrl, $encode($pairs));
$ok(in_array($r['code'], [302, 303], true), 'save_general after publication redirects (HTTP ' . $r['code'] . ')');
$stateOk('save_general after publication');
$assertStorefront('after post-publication save');

@unlink($cookie);
$cleanup();
$gone = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE id = ' . $pid)->fetchColumn() === 0;
$ok($gone, 'throwaway probe product removed');

echo ($fail === 0 ? 'VARIANT STATE PRESERVATION OK' : "FAILURES: $fail") . PHP_EOL;
exit($fail === 0 ? 0 : 1);

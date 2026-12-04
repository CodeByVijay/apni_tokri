<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('offers');
$useDb = Install::isSchemaReady() && AdminAuth::check();
$id = isset($_GET['id']) ? (int) $_GET['id'] : null;
$offer = ($useDb && $id) ? OfferRepository::find($id) : null;
if ($useDb && $id && $offer === null) {
    http_response_code(404);
    admin_layout_start(['pageTitle' => 'Offer not found', 'activeAdminNav' => 'offers']);
    echo '<div class="at-alert at-alert--error">Offer not found.</div>';
    admin_layout_end();
    exit;
}

$errors = [];
$posted = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (!$useDb) {
        admin_flash_persistence_blocked('Offer saved (demo UI).');
        header('Location: ' . url_base() . '/admin/offers/index.php', true, 302);
        exit;
    }
    $postId = isset($_POST['id']) && $_POST['id'] !== '' ? (int) $_POST['id'] : null;
    if ($postId !== null && $id !== null && $postId !== $id) {
        $postId = $id;
    }
    $result = OfferAdminService::save($postId, $_POST);
    if ($result['ok']) {
        admin_flash_set('Offer saved.');
        header('Location: ' . url_base() . '/admin/offers/index.php', true, 302);
        exit;
    }
    $errors = $result['errors'];
    $posted = $_POST;
    admin_flash_set($result['message'] ?? 'Please fix the highlighted fields.', 'error');
}

$toLocal = static function ($v): string {
    return OfferStorefront::datetimeLocalFromDb($v !== null && $v !== '' ? (string) $v : null);
};

$f = [
    'name' => '', 'scope' => 'store', 'target_id' => '', 'variant_product_id' => '',
    'discount_type' => 'percent', 'discount_value' => '5', 'min_cart_value' => '', 'max_discount' => '',
    'priority' => '10', 'stack_with_coupons' => 0, 'is_active' => 1,
    'starts_at' => '', 'ends_at' => '',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL, 'customer_ids' => [],
];

if ($posted !== null) {
    foreach (['name', 'scope', 'discount_type', 'discount_value', 'min_cart_value', 'max_discount',
        'priority', 'starts_at', 'ends_at', 'customer_mode'] as $k) {
        $f[$k] = trim((string) ($posted[$k] ?? ''));
    }
    $f['target_id'] = trim((string) ($posted['target_id'] ?? ''));
    $f['variant_product_id'] = trim((string) ($posted['variant_product_id'] ?? ''));
    $f['is_active'] = !empty($posted['is_active']) ? 1 : 0;
    $f['stack_with_coupons'] = !empty($posted['stack_with_coupons']) ? 1 : 0;
    $f['customer_ids'] = [];
    foreach ((array) ($posted['customer_ids'] ?? []) as $cid) {
        if (ctype_digit((string) $cid)) {
            $f['customer_ids'][] = (int) $cid;
        }
    }
    $f['customer_ids'] = array_values(array_unique($f['customer_ids']));
} elseif ($offer !== null && $id) {
    $f['name'] = (string) $offer['name'];
    $f['scope'] = (string) ($offer['scope'] ?? 'store');
    $f['target_id'] = isset($offer['target_id']) && $offer['target_id'] !== null ? (string) (int) $offer['target_id'] : '';
    $f['discount_type'] = (string) ($offer['discount_type'] ?? 'percent');
    $f['discount_value'] = (string) ($offer['discount_value'] ?? '');
    $f['min_cart_value'] = $offer['min_cart_value'] !== null ? (string) $offer['min_cart_value'] : '';
    $f['max_discount'] = $offer['max_discount'] !== null ? (string) $offer['max_discount'] : '';
    $f['priority'] = (string) (int) ($offer['priority'] ?? 0);
    $f['stack_with_coupons'] = (int) ($offer['stack_with_coupons'] ?? 0);
    $f['is_active'] = (int) ($offer['is_active'] ?? 1);
    $f['starts_at'] = $toLocal($offer['starts_at'] ?? null);
    $f['ends_at'] = $toLocal($offer['ends_at'] ?? null);
    $f['customer_ids'] = OfferAdminService::assignedCustomerIds($id);
    $f['customer_mode'] = $f['customer_ids'] !== [] ? OfferAdminService::CUSTOMERS_SELECTED : OfferAdminService::CUSTOMERS_ALL;
    if ($f['scope'] === 'variant' && $f['target_id'] !== '') {
        $vp = OfferAdminService::variantProductId((int) $f['target_id']);
        $f['variant_product_id'] = $vp !== null ? (string) $vp : '';
    }
}

$existingWarning = null;
if ($offer !== null && $id) {
    $ts = OfferAdminService::targetSummary($offer);
    if (!$ts['ok'] && $ts['warning'] !== null) {
        $existingWarning = $ts['warning'];
    }
}

$categoryItems = [];
$categoryById = [];
if ($useDb) {
    foreach (CouponAdminService::categoriesForPicker() as $cat) {
        $label = $cat['parent'] !== '' ? $cat['parent'] . ' › ' . $cat['name'] : $cat['name'];
        $item = ['id' => $cat['id'], 'label' => $label, 'sub' => ''];
        $categoryItems[] = $item;
        $categoryById[$cat['id']] = $item;
    }
}
$selCategory = [];
if ($f['target_id'] !== '' && ($f['scope'] ?? '') === 'category') {
    $cid = (int) $f['target_id'];
    if (isset($categoryById[$cid])) {
        $selCategory[] = $categoryById[$cid];
    } elseif ($useDb) {
        $selCategory[] = ['id' => $cid, 'label' => 'Category #' . $cid, 'sub' => 'May be invalid'];
    }
}
$selProduct = [];
if ($useDb && $f['target_id'] !== '' && ($f['scope'] ?? '') === 'product') {
    foreach (CouponAdminService::searchProducts('', 1, [(int) $f['target_id']]) as $p) {
        $selProduct[] = ['id' => $p['id'], 'label' => $p['name'], 'sub' => $p['sku'] !== '' ? 'SKU ' . $p['sku'] : ''];
    }
    if ($selProduct === []) {
        $selProduct[] = ['id' => (int) $f['target_id'], 'label' => 'Product #' . $f['target_id'], 'sub' => 'May be invalid'];
    }
}
$selVariantProduct = [];
if ($useDb && $f['variant_product_id'] !== '') {
    foreach (CouponAdminService::searchProducts('', 1, [(int) $f['variant_product_id']]) as $p) {
        $selVariantProduct[] = ['id' => $p['id'], 'label' => $p['name'], 'sub' => $p['sku'] !== '' ? 'SKU ' . $p['sku'] : ''];
    }
}
$selVariant = [];
if ($useDb && $f['target_id'] !== '' && ($f['scope'] ?? '') === 'variant') {
    $vid = (int) $f['target_id'];
    $pid = (int) ($f['variant_product_id'] ?: 0);
    if ($pid > 0) {
        foreach (OfferAdminService::variantsForProduct($pid) as $v) {
            if ((int) $v['id'] === $vid) {
                $selVariant[] = [
                    'id' => $v['id'],
                    'label' => $v['name'],
                    'sub' => ($v['sku'] !== '' ? 'SKU ' . $v['sku'] : '') . ($v['is_active'] ? '' : ' · Inactive'),
                ];
                break;
            }
        }
    }
    if ($selVariant === []) {
        $selVariant[] = ['id' => $vid, 'label' => 'Pack #' . $vid, 'sub' => 'May be invalid'];
    }
}
$selCustomers = [];
if ($useDb && $f['customer_ids'] !== []) {
    foreach (CouponAdminService::searchCustomers('', 50, $f['customer_ids']) as $cu) {
        $selCustomers[] = [
            'id' => $cu['id'],
            'label' => $cu['name'] !== '' ? $cu['name'] : ($cu['mobile'] !== '' ? $cu['mobile'] : 'Customer #' . $cu['id']),
            'sub' => trim($cu['mobile'] . ' ' . $cu['email']),
        ];
    }
}

$previewState = [
    'name' => $f['name'],
    'scope' => $f['scope'],
    'target_id' => $f['target_id'] !== '' ? (int) $f['target_id'] : null,
    'discount_type' => $f['discount_type'],
    'discount_value' => $f['discount_value'],
    'min_cart_value' => $f['min_cart_value'],
    'max_discount' => $f['max_discount'],
    'stack_with_coupons' => $f['stack_with_coupons'],
    'ends_at' => null,
];
$preview = OfferAdminService::previewPayload($previewState);

$esc = static fn ($v): string => Security::escape((string) $v);
$jsonAttr = static fn ($v): string => Security::escape((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$err = static function (string $key) use (&$errors): string {
    return isset($errors[$key])
        ? '<p class="at-field-error" role="alert">' . Security::escape($errors[$key]) . '</p>'
        : '';
};
$inv = static function (string $key) use (&$errors): string {
    return isset($errors[$key]) ? ' is-invalid' : '';
};

$lookupUrl = url_base() . '/admin/ajax/offer-lookup.php';

admin_layout_start(['pageTitle' => $id ? 'Edit offer' : 'New offer', 'activeAdminNav' => 'offers']);
$pageHeading = $id ? 'Edit offer' : 'Create offer';
$pageDescription = 'Automatic discounts apply in the cart on top of current selling prices (including sale prices).';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>
<?php if ($existingWarning !== null): ?>
    <div class="at-alert at-alert--warning mb-4" role="status">This offer has a configuration issue: <?= $esc($existingWarning) ?> — fix the target and save.</div>
<?php endif; ?>
<form method="post" class="at-offer-form" id="at-offer-form" novalidate
      data-lookup-url="<?= $esc($lookupUrl) ?>"
      data-preview-base="<?= $esc(json_encode($preview, JSON_UNESCAPED_UNICODE)) ?>">
    <?= Csrf::field() ?>
    <?php if ($id): ?><input type="hidden" name="id" value="<?= (int) $id ?>"><?php endif; ?>

    <div class="at-offer-form__layout">
        <div class="at-offer-form__main">
            <section class="at-card">
                <div class="at-card__body">
                    <h2 class="at-card__title">Offer details</h2>
                    <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                        <div class="at-offer-form__full">
                            <label class="at-label" for="offer-name">Offer name</label>
                            <input id="offer-name" name="name" class="at-input at-focusable<?= $inv('name') ?>" required maxlength="191"
                                   placeholder="e.g. Fresh veggie special" value="<?= $esc($f['name']) ?>">
                            <p class="at-field-help">Shown to customers on the shop and in the cart when this offer applies.</p>
                            <?= $err('name') ?>
                        </div>
                    </div>
                </div>
            </section>

            <section class="at-card">
                <div class="at-card__body">
                    <h2 class="at-card__title">Apply offer to</h2>
                    <p class="at-field-help">Choose what this discount applies to. Only one category, product, or pack size per offer.</p>
                    <div class="at-offer-form__scopes mt-3">
                        <?php
                        $scopes = [
                            'store' => ['All products', 'Entire store catalogue.'],
                            'category' => ['Specific category', 'All products filed under one category.'],
                            'product' => ['Specific product', 'Every pack size of that product.'],
                            'variant' => ['Specific pack size', 'One weight or pack only.'],
                            'first_order' => ['First order only', 'Customer’s first paid order (must be logged in).'],
                        ];
                        foreach ($scopes as $val => $m): ?>
                        <label class="at-coupon-radio">
                            <input type="radio" name="scope" value="<?= $esc($val) ?>"<?= ($f['scope'] ?? '') === $val ? ' checked' : '' ?>>
                            <span><strong><?= $esc($m[0]) ?></strong><small><?= $esc($m[1]) ?></small></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="mt-4" data-show-for-scope="category" hidden>
                        <label class="at-label">Category</label>
                        <div data-at-picker data-single="1" data-input-name="target_id" data-source="static"
                             data-items="<?= $jsonAttr($categoryItems) ?>" data-selected="<?= $jsonAttr($selCategory) ?>"
                             data-placeholder="Search categories…" data-none="No category selected." data-empty="No matching categories."
                             data-hint="Pick the category this offer applies to."></div>
                        <?= $err('target_id') ?>
                    </div>
                    <div class="mt-4" data-show-for-scope="product" hidden>
                        <label class="at-label">Product</label>
                        <div data-at-picker data-single="1" data-input-name="target_id" data-source="ajax" data-type="products" data-url="<?= $esc($lookupUrl) ?>"
                             data-selected="<?= $jsonAttr($selProduct) ?>"
                             data-placeholder="Search by product name or SKU…" data-none="No product selected." data-empty="No matching products."
                             data-hint="Search and pick one product."></div>
                        <?= $err('target_id') ?>
                    </div>
                    <div class="mt-4" data-show-for-scope="variant" hidden>
                        <label class="at-label">Product (first choose product)</label>
                        <div data-at-picker data-single="1" data-input-name="variant_product_id" data-source="ajax" data-type="products" data-url="<?= $esc($lookupUrl) ?>"
                             data-selected="<?= $jsonAttr($selVariantProduct) ?>"
                             data-placeholder="Search product…" data-none="No product selected." data-empty="No matching products."
                             data-hint="Then choose the pack size below."></div>
                        <label class="at-label mt-3">Pack size / variant</label>
                        <div data-at-picker data-single="1" data-input-name="target_id" data-source="ajax" data-type="variants" data-url="<?= $esc($lookupUrl) ?>"
                             data-product-field="variant_product_id"
                             data-selected="<?= $jsonAttr($selVariant) ?>"
                             data-placeholder="Search pack sizes…" data-none="No pack selected." data-empty="Pick a product first."
                             data-empty-active="No active pack sizes available for this product."
                             data-hint="Active pack sizes for the selected product. Inactive packs are shown but cannot be selected."></div>
                        <?= $err('target_id') ?>
                    </div>
                </div>
            </section>

            <section class="at-card">
                <div class="at-card__body">
                    <h2 class="at-card__title">Discount settings</h2>
                    <p class="at-field-help">Calculated on eligible cart lines at checkout. Uses the <strong>current selling price</strong> (sale price when set), not the old regular price alone.</p>
                    <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                        <div>
                            <label class="at-label" for="offer-discount-type">Discount type</label>
                            <select id="offer-discount-type" name="discount_type" class="at-select at-focusable w-full">
                                <option value="percent"<?= $f['discount_type'] === 'percent' ? ' selected' : '' ?>>Percentage (%)</option>
                                <option value="fixed"<?= $f['discount_type'] === 'fixed' ? ' selected' : '' ?>>Fixed amount (₹)</option>
                            </select>
                        </div>
                        <div>
                            <label class="at-label" for="offer-value">Discount value</label>
                            <input id="offer-value" name="discount_value" type="number" step="0.01" min="0" class="at-input at-focusable<?= $inv('discount_value') ?>"
                                   value="<?= $esc($f['discount_value']) ?>">
                            <?= $err('discount_value') ?>
                        </div>
                        <div>
                            <label class="at-label" for="offer-min">Minimum cart value (₹)</label>
                            <input id="offer-min" name="min_cart_value" type="number" step="0.01" min="0" class="at-input at-focusable<?= $inv('min_cart_value') ?>"
                                   placeholder="No minimum" value="<?= $esc($f['min_cart_value']) ?>">
                            <p class="at-field-help">Uses the <strong>whole cart</strong> subtotal (all items), not only eligible products.</p>
                            <?= $err('min_cart_value') ?>
                        </div>
                        <div id="offer-max-discount-wrap">
                            <label class="at-label" for="offer-max">Maximum discount (₹)</label>
                            <input id="offer-max" name="max_discount" type="number" step="0.01" min="0" class="at-input at-focusable<?= $inv('max_discount') ?>"
                                   placeholder="No cap" value="<?= $esc($f['max_discount']) ?>">
                            <p class="at-field-help">Caps percentage discounts only.</p>
                            <?= $err('max_discount') ?>
                        </div>
                    </div>
                </div>
            </section>

            <section class="at-card">
                <div class="at-card__body">
                    <h2 class="at-card__title">Customer eligibility</h2>
                    <div class="at-offer-form__scopes mt-2">
                        <label class="at-coupon-radio">
                            <input type="radio" name="customer_mode" value="<?= $esc(OfferAdminService::CUSTOMERS_ALL) ?>"<?= $f['customer_mode'] === OfferAdminService::CUSTOMERS_ALL ? ' checked' : '' ?>>
                            <span><strong>All customers</strong><small>Anyone who meets the offer rules.</small></span>
                        </label>
                        <label class="at-coupon-radio">
                            <input type="radio" name="customer_mode" value="<?= $esc(OfferAdminService::CUSTOMERS_SELECTED) ?>"<?= $f['customer_mode'] === OfferAdminService::CUSTOMERS_SELECTED ? ' checked' : '' ?>>
                            <span><strong>Selected customers only</strong><small>Private offer — only assigned accounts see and receive it.</small></span>
                        </label>
                    </div>
                    <div class="mt-4" data-show-for-customers="selected" hidden>
                        <label class="at-label">Customers</label>
                        <div data-at-picker data-input-name="customer_ids[]" data-source="ajax" data-type="customers" data-url="<?= $esc($lookupUrl) ?>"
                             data-selected="<?= $jsonAttr($selCustomers) ?>"
                             data-placeholder="Search by name or mobile…" data-none="No customers selected." data-empty="No matching customers."
                             data-hint="Type at least 2 characters."></div>
                        <?= $err('customer_ids') ?>
                    </div>
                </div>
            </section>

            <section class="at-card">
                <div class="at-card__body">
                    <h2 class="at-card__title">Offer validity</h2>
                    <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                        <div>
                            <label class="at-label" for="offer-starts">Start (Asia/Kolkata)</label>
                            <input id="offer-starts" type="datetime-local" name="starts_at" class="at-input at-focusable<?= $inv('starts_at') ?>"
                                   value="<?= $esc($f['starts_at']) ?>">
                            <p class="at-field-help">Leave blank to start immediately when active.</p>
                            <?= $err('starts_at') ?>
                        </div>
                        <div>
                            <label class="at-label" for="offer-ends">Expiry (Asia/Kolkata)</label>
                            <input id="offer-ends" type="datetime-local" name="ends_at" class="at-input at-focusable<?= $inv('ends_at') ?>"
                                   value="<?= $esc($f['ends_at']) ?>">
                            <p class="at-field-help">Leave blank for no expiry.</p>
                            <?= $err('ends_at') ?>
                        </div>
                    </div>
                    <label class="flex gap-2 text-sm mt-3">
                        <input type="checkbox" name="is_active" value="1" <?= !empty($f['is_active']) ? 'checked' : '' ?>>
                        Active — allow this offer to apply when within date rules
                    </label>
                </div>
            </section>

            <details class="at-card at-offer-advanced">
                <summary class="at-card__body at-offer-advanced__summary at-focusable">Advanced settings</summary>
                <div class="at-card__body pt-0">
                    <div class="at-offer-form__grid at-offer-form__grid--2">
                        <div>
                            <label class="at-label" for="offer-priority">Priority</label>
                            <input id="offer-priority" name="priority" type="number" class="at-input at-focusable<?= $inv('priority') ?>" value="<?= $esc($f['priority']) ?>">
                            <p class="at-field-help">When two offers give the <strong>same discount amount</strong>, higher priority wins. Larger discounts always beat smaller ones.</p>
                            <?= $err('priority') ?>
                        </div>
                        <label class="flex gap-2 text-sm items-start">
                            <input type="checkbox" name="stack_with_coupons" value="1" <?= !empty($f['stack_with_coupons']) ? 'checked' : '' ?>>
                            <span><strong>Allow stacking with coupon codes</strong><span class="at-field-help block">When off, customers cannot apply a coupon while this offer is active. Coupon “stackable” checkbox does not override this.</span></span>
                        </label>
                    </div>
                </div>
            </details>

            <div class="at-offer-actions">
                <button type="submit" class="at-btn at-btn--primary at-focusable" id="at-offer-save">Save offer</button>
                <a href="<?= $esc(url_base()) ?>/admin/offers/index.php" class="at-btn at-btn--secondary at-focusable">Cancel</a>
            </div>
        </div>

        <aside class="at-offer-form__preview" aria-labelledby="at-offer-preview-title">
            <div class="at-card at-offer-preview-card">
                <div class="at-card__body">
                    <h2 id="at-offer-preview-title" class="at-card__title text-base">Customer preview</h2>
                    <p class="text-xs at-muted">Illustration only — does not change the live shop.</p>
                    <article class="at-offer-deal at-offer-deal--no-timer mt-3" data-at-offer-preview-card>
                        <div class="at-offer-deal__info">
                            <span class="at-offer-deal__badge">Special offer</span>
                            <p class="at-offer-deal__headline" data-preview-headline><?= $esc($preview['headline']) ?></p>
                            <p class="at-offer-deal__name" data-preview-name><?= $esc($preview['name']) ?></p>
                            <p class="at-offer-deal__desc text-sm" data-preview-apply><?= $esc($preview['apply_label']) ?></p>
                        </div>
                    </article>
                    <ul class="at-offer-preview__facts text-sm mt-3 space-y-1" data-preview-facts>
                        <?php if ($preview['min_cart'] !== null): ?>
                            <li>Minimum shopping: <?= $esc(catalogue_format_price((float) $preview['min_cart'])) ?> (whole cart)</li>
                        <?php endif; ?>
                        <?php if ($preview['max_discount'] !== null): ?>
                            <li>Maximum discount: <?= $esc(catalogue_format_price((float) $preview['max_discount'])) ?></li>
                        <?php endif; ?>
                        <li data-preview-auto>Automatically applied in cart. No coupon code required.</li>
                        <li data-preview-stack hidden></li>
                        <li data-preview-example class="at-muted text-xs mt-2">Example: ₹<?= (int) $preview['example_eligible_subtotal'] ?> eligible → save <?= $esc(catalogue_format_price((float) $preview['example_discount'])) ?> (cart total ₹<?= (int) $preview['example_full_subtotal'] ?> assumed).</li>
                    </ul>
                    <p class="at-offer-preview__warn text-xs text-amber-800 mt-2 hidden" data-preview-warn role="status"></p>
                </div>
            </div>
        </aside>
    </div>
</form>
<script src="<?= $esc(asset_url('assets/js/admin-offer-form.js')) ?>"></script>
<?php admin_layout_end();
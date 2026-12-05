<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/product_admin_form.php';

AdminDemoPerms::denyIfCannot('products');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$id = isset($_GET['id']) ? (int) $_GET['id'] : null;
$product = ($useDb && $id) ? ProductRepository::find($id) : null;
$variants = ($useDb && $id) ? ProductRepository::variants($id) : [];
$images = ($useDb && $id) ? ProductRepository::images($id) : [];
$attributes = ($useDb && $id) ? ProductRepository::attributes($id) : [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $action = (string) ($_POST['action'] ?? 'save');
    if ($action === 'save' && (string) ($_POST['pricing_save_mode'] ?? '') === 'save_pricing_calc') {
        $action = 'save_pricing_calc';
    }

    if (!$useDb) {
        admin_flash_persistence_blocked('Product saved (demo UI only).');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? ''), true, 302);
        exit;
    }

    $postId = isset($_POST['id']) && $_POST['id'] !== '' ? (int) $_POST['id'] : null;

    if ($action === 'delete_image' && $postId) {
        $imageId = (int) ($_POST['image_id'] ?? 0);
        ProductRepository::deleteImage($postId, $imageId);
        CatalogueGateway::reset();
        admin_flash_set('Image removed.');
        header('Location: ' . url_base() . '/admin/products/edit.php?id=' . $postId . '#images', true, 302);
        exit;
    }

    if ($action === 'upload_image' && $postId && isset($_FILES['image'])) {
        $batch = ProductImageAdminService::uploadBatch($postId, [$_FILES['image']]);
        $first = $batch['results'][0] ?? null;
        if ($first && !empty($first['ok'])) {
            admin_flash_set('Image uploaded.');
        } else {
            admin_flash_set((string) ($first['message'] ?? 'Upload failed.'), 'error');
        }
        header('Location: ' . url_base() . '/admin/products/edit.php?id=' . $postId . '#images', true, 302);
        exit;
    }

    if ($action === 'set_primary_image' && $postId) {
        $imageId = (int) ($_POST['image_id'] ?? 0);
        if (ProductImageAdminService::setPrimary($postId, $imageId)) {
            admin_flash_set('Primary image updated.');
        } else {
            admin_flash_set('Could not set primary image.', 'error');
        }
        header('Location: ' . url_base() . '/admin/products/edit.php?id=' . $postId . '#images', true, 302);
        exit;
    }

    if ($action === 'reorder_images' && $postId) {
        $ids = [];
        foreach (preg_split('/\s*,\s*/', (string) ($_POST['image_order'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if (ctype_digit($p)) {
                $ids[] = (int) $p;
            }
        }
        if (ProductImageAdminService::reorder($postId, $ids)) {
            admin_flash_set('Image order saved.');
        } else {
            admin_flash_set('Could not save image order.', 'error');
        }
        header('Location: ' . url_base() . '/admin/products/edit.php?id=' . $postId . '#images', true, 302);
        exit;
    }

    /* Smart Pricing — product-level price review actions (Phase 4).
       These never touch the main product form fields: prices are only
       published through PricingReview::publish after explicit approval. */
    if (str_starts_with($action, 'review_') && $postId) {
        $pricingTabUrl = url_base() . '/admin/products/edit.php?id=' . $postId . '#pricing';
        if (!Permission::canModule('pricing')) {
            admin_flash_set('You do not have permission to review prices.', 'error');
            header('Location: ' . $pricingTabUrl, true, 302);
            exit;
        }
        if ($action === 'review_calculate') {
            $r = PricingReview::calculateProduct($postId, (int) AdminAuth::id());
            $sum = $r['calc']['summary'] ?? ['variants' => 0, 'errors' => 0];
            $msg = (int) $sum['variants'] . ' variant(s) calculated.';
            if ((int) $sum['errors'] > 0) {
                $msg .= ' ' . (int) $sum['errors'] . ' need(s) configuration.';
            }
            admin_flash_set($msg);
        } elseif ($action === 'review_accept_all') {
            $ids = [];
            foreach (PricingReview::forProduct($postId) as $revRow) {
                if ((string) $revRow['status'] === 'pending' && $revRow['suggested_price'] !== null) {
                    $ids[] = (int) $revRow['id'];
                }
            }
            if ($ids === []) {
                admin_flash_set('No pending valid suggestions to accept.', 'error');
            } else {
                $r = PricingReview::bulkDecide($ids, 'accept', (int) AdminAuth::id());
                admin_flash_set($r['done'] . ' suggestion(s) accepted for review — not published yet. Select rows and use Save prices to publish.');
            }
        } elseif ($action === 'review_bulk') {
            $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
            $bulkAction = (string) ($_POST['bulk_action'] ?? '');
            if ($ids === [] || !in_array($bulkAction, ['accept', 'reject', 'undo'], true)) {
                admin_flash_set('Select variants and choose a valid bulk action.', 'error');
            } else {
                $r = PricingReview::bulkDecide($ids, $bulkAction, (int) AdminAuth::id());
                $suffix = $r['failed'] > 0 ? ' ' . $r['failed'] . ' skipped.' : '';
                if ($bulkAction === 'accept') {
                    admin_flash_set($r['done'] . ' suggestion(s) accepted for review — not published yet. Select rows and use Save prices to publish.' . $suffix);
                } elseif ($bulkAction === 'reject') {
                    admin_flash_set($r['done'] . ' suggestion(s) rejected — current selling prices unchanged.' . $suffix);
                } else {
                    admin_flash_set($r['done'] . ' review decision(s) cleared.' . $suffix);
                }
            }
        } elseif ($action === 'review_accept_publish_all') {
            $r = PricingReview::acceptAndPublishProduct($postId, (int) AdminAuth::id());
            $skippedNote = '';
            if (($r['skipped'] ?? []) !== []) {
                $skipParts = [];
                foreach (array_slice($r['skipped'], 0, 4) as $skipRow) {
                    $skipParts[] = (string) ($skipRow['label'] ?? 'Suggestion') . ' — ' . (string) ($skipRow['reason'] ?? 'not eligible');
                }
                $skippedNote = ' Skipped: ' . implode('; ', $skipParts);
                if (count($r['skipped']) > 4) {
                    $skippedNote .= '; plus ' . (count($r['skipped']) - 4) . ' more.';
                }
            }
            if ($r['ok']) {
                admin_flash_set((string) $r['message'] . $skippedNote);
                $pricingTabUrl = url_base() . '/admin/products/edit.php?id=' . $postId . '#variants';
            } else {
                $details = array_merge((array) ($r['errors'] ?? []), array_map(static function (array $skipRow): string {
                    return (string) ($skipRow['label'] ?? 'Suggestion') . ' — ' . (string) ($skipRow['reason'] ?? 'not eligible');
                }, array_slice((array) ($r['skipped'] ?? []), 0, 4)));
                admin_flash_set(trim((string) $r['message'] . ' ' . implode(' ', $details)), 'error');
            }
        } elseif ($action === 'review_publish') {
            $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
            $r = PricingReview::publish($ids, (int) AdminAuth::id());
            if ($r['ok']) {
                admin_flash_set('Selling prices published: ' . (string) $r['message'] . ' Check Variants & stock for regular and sale amounts.');
                $pricingTabUrl = url_base() . '/admin/products/edit.php?id=' . $postId . '#variants';
            } else {
                admin_flash_set((string) $r['message'] . ' ' . implode(' ', array_slice($r['errors'], 0, 4)), 'error');
            }
        } elseif ($action === 'review_custom' || str_starts_with($action, 'review_decide_')) {
            $sid = (int) ($_POST['suggestion_id'] ?? 0);
            if (str_starts_with($action, 'review_decide_')) {
                $decision = substr($action, strlen('review_decide_'));
            } else {
                $decision = 'custom';
            }
            $r = PricingReview::decide($sid, $decision, $_POST, (int) AdminAuth::id());
            if (!empty($r['ok'])) {
                admin_flash_set((string) ($r['message'] ?? 'Saved.'));
            } else {
                admin_flash_set(implode(' ', $r['errors'] ?? ['Action failed.']), 'error');
            }
        } else {
            admin_flash_set('Unknown review action.', 'error');
        }
        header('Location: ' . $pricingTabUrl, true, 302);
        exit;
    }

    if ($action === 'update_material_rate' && $postId) {
        $pricingTabUrl = url_base() . '/admin/products/edit.php?id=' . $postId . '#pricing';
        if (!Permission::canModule('pricing')) {
            admin_flash_set('You do not have permission to update purchase rates.', 'error');
        } else {
            $matId = (int) ($_POST['material_id'] ?? 0);
            $material = $matId > 0 ? RawMaterialRepository::find($matId) : null;
            if ($material === null) {
                admin_flash_set('Raw material not found.', 'error');
            } else {
                $save = RawMaterialRepository::save($matId, [
                    'name' => (string) $material['name'],
                    'code' => (string) $material['code'],
                    'purchase_unit' => (string) $material['purchase_unit'],
                    'purchase_rate' => (string) ($_POST['purchase_rate'] ?? ''),
                    'is_active' => (int) ($material['is_active'] ?? 0),
                ]);
                if (!empty($save['ok'])) {
                    admin_flash_set('Purchase rate updated for ' . (string) $material['name'] . ' — this rate is shared by every product using it. Affected price suggestions now need recalculation.');
                } else {
                    admin_flash_set(implode(' ', $save['errors'] ?? ['Rate update failed.']), 'error');
                }
            }
        }
        header('Location: ' . $pricingTabUrl, true, 302);
        exit;
    }

    if ($action === 'save_pricing_calc' && $postId) {
        $pricingTabUrl = url_base() . '/admin/products/edit.php?id=' . $postId . '#pricing';
        if (!Permission::canModule('pricing')) {
            admin_flash_set('You do not have permission to change pricing settings.', 'error');
            header('Location: ' . $pricingTabUrl, true, 302);
            exit;
        }
        $_POST['pricing_present'] = '1';
        $adminId = (int) (AdminAuth::id() ?? 0);
        $prep = ProductPricingAdmin::applySimpleModeToPost($postId, $_POST);
        $pricingErrors = $prep['errors'];
        if ($pricingErrors === []) {
            $save = ProductPricingAdmin::savePricingConfig($postId, $_POST, $adminId);
            if (!empty($save['ok'])) {
                $calc = PricingReview::calculateProduct($postId, $adminId);
                $sum = $calc['calc']['summary'] ?? ['variants' => 0, 'errors' => 0];
                $stored = $calc['stored'] ?? ['inserted' => 0, 'superseded' => 0, 'errors' => 0];
                $persisted = (int) ($stored['inserted'] ?? 0) + (int) ($stored['superseded'] ?? 0) + (int) ($stored['kept'] ?? 0);
                $msg = 'Costing saved (selling prices unchanged).';
                if ($persisted > 0) {
                    $msg .= ' ' . $persisted . ' suggested price row(s) ready for review — accept then Save prices to publish.';
                } elseif ((int) ($sum['variants'] ?? 0) > 0) {
                    $msg .= ' ' . (int) $sum['variants'] . ' price(s) calculated.';
                }
                if ((int) ($sum['errors'] ?? 0) > 0) {
                    $msg .= ' ' . (int) $sum['errors'] . ' pack size(s) still need attention.';
                }
                admin_flash_set($msg);
                header('Location: ' . $pricingTabUrl, true, 302);
                exit;
            }
            $pricingErrors = $save['errors'] ?? ['pricing' => 'Costing could not be saved.'];
        }
        $errors = array_merge($errors, $pricingErrors);
        $id = $postId;
        $product = ProductRepository::find($postId);
        $variants = ProductRepository::variants($postId);
        if (isset($_POST['vcost'])) {
            $pricingVariantCosts = ProductCosting::variantCostsFromPost($_POST);
        }
        if (isset($_POST['ing_material'])) {
            $pricingIngredients = ProductCosting::ingredientsFromPost($_POST);
        }
    }

    if ($action === 'save') {
        $catId = $_POST['category_id'] ?? '';
        $generalInput = [
            'name' => $_POST['name'] ?? '',
            'slug' => $_POST['slug'] ?? '',
            'slug_manual' => !empty($_POST['slug_manual']),
            'sku' => $_POST['sku'] ?? '',
            'category_id' => $catId,
            'short_description' => $_POST['short_description'] ?? '',
            'description' => $_POST['description'] ?? '',
            'product_type' => $_POST['product_type'] ?? ProductTypeRepository::defaultCode(),
            'status' => $_POST['status'] ?? 'draft',
            'is_featured' => $_POST['is_featured'] ?? null,
            'is_bestseller' => $_POST['is_bestseller'] ?? null,
            'is_new_arrival' => $_POST['is_new_arrival'] ?? null,
            'meta_title' => $_POST['meta_title'] ?? '',
            'meta_description' => $_POST['meta_description'] ?? '',
            'robots_index' => $_POST['robots_index'] ?? null,
        ];
        $variantRows = ProductAdminForm::variantRowsFromPost($_POST);
        $errors = array_merge(
            $errors,
            ProductAdminForm::validateVariantRows($variantRows),
            ProductAdminForm::validateAttributesFromPost($_POST)
        );
        $wantPricing = !empty($_POST['pricing_present']);
        $preserveVariantSelling = $wantPricing && $postId > 0 && Permission::canModule('pricing');
        $costingChanged = $wantPricing && $postId && Permission::canModule('pricing')
            && ProductPricingAdmin::postedCostingDiffersFromStored($postId, $_POST);
        $pricingErrors = [];
        if ($costingChanged) {
            $pricingErrors = ProductPricingAdmin::applySimpleModeToPost($postId, $_POST)['errors'];
        } elseif ($wantPricing && $postId && !Permission::canModule('pricing')) {
            $pricingErrors['pricing'] = 'You do not have permission to change pricing settings.';
        }
        $errors = array_merge($errors, $pricingErrors);
        $atomicUpdate = $wantPricing && $postId && Permission::canModule('pricing') && $errors === [];
        $result = ['ok' => false];
        if ($errors === []) {
            $savePost = $_POST;
            try {
                if ($atomicUpdate) {
                    $adminId = (int) (AdminAuth::id() ?? 0);
                    $persistCosting = $costingChanged;
                    Database::transaction(static function () use (
                        $postId,
                        $generalInput,
                        $variantRows,
                        $adminId,
                        $preserveVariantSelling,
                        $savePost,
                        $persistCosting
                    ): void {
                        $r = ProductRepository::saveGeneral($postId, $generalInput);
                        if (empty($r['ok'])) {
                            throw new ProductAdminSaveException(
                                $r['errors'] ?? ['form' => (string) ($r['message'] ?? 'Could not save product details.')]
                            );
                        }
                        $savedId = (int) $r['id'];
                        $vRes = ProductRepository::saveVariants(
                            $savedId,
                            ProductAdminForm::variantRowsForRepository($variantRows),
                            $preserveVariantSelling
                        );
                        if (empty($vRes['ok'])) {
                            throw new ProductAdminSaveException(
                                ['variants' => (string) ($vRes['message'] ?? 'Variant save failed.')]
                            );
                        }
                        if ($persistCosting) {
                            $save = ProductPricingAdmin::savePricingConfig($savedId, $savePost, $adminId);
                            if (empty($save['ok'])) {
                                throw new ProductAdminSaveException(
                                    $save['errors'] ?? ['pricing' => 'Cost and pricing could not be saved.']
                                );
                            }
                        }
                        ProductRepository::saveAttributes(
                            $savedId,
                            ProductIngredientSync::applyAttributesOnSave(
                                $savedId,
                                ProductAdminForm::attributesFromPost($savePost),
                                $savePost
                            )
                        );
                    });
                    $result = ['ok' => true, 'id' => $postId];
                } else {
                    $result = ProductRepository::saveGeneral($postId, $generalInput);
                }
            } catch (ProductAdminSaveException $e) {
                $errors = array_merge($errors, $e->errors);
                $result = ['ok' => false];
            } catch (Throwable $e) {
                $errorRef = strtoupper(substr(bin2hex(random_bytes(8)), 0, 8));
                error_log('admin/products/edit.php save [' . $errorRef . ']: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                $errors['form'] = 'Something went wrong while saving. Nothing was changed. Try again or contact support and quote reference '
                    . $errorRef . '.';
                $result = ['ok' => false];
            }
        }
        if (!empty($result['ok']) && $atomicUpdate) {
            CatalogueGateway::reset();
            $flash = $costingChanged
                ? 'Product details and costing saved (selling prices unchanged unless you used Save prices).'
                : 'Product details saved (costing unchanged — selling prices unchanged).';
            admin_flash_set($flash);
            header('Location: ' . url_base() . '/admin/products/edit.php?id=' . (int) $postId, true, 302);
            exit;
        }
        if (!empty($result['ok'])) {
            $savedId = (int) $result['id'];
            if ($errors === []) {
                $vRes = ProductRepository::saveVariants(
                    $savedId,
                    ProductAdminForm::variantRowsForRepository($variantRows),
                    $preserveVariantSelling
                );
                if (!$vRes['ok']) {
                    $errors['variants'] = $vRes['message'] ?? 'Variant save failed.';
                } elseif ($costingChanged && Permission::canModule('pricing')) {
                    $save = ProductPricingAdmin::savePricingConfig($savedId, $_POST, (int) (AdminAuth::id() ?? 0));
                    if (empty($save['ok'])) {
                        $errors = array_merge($errors, $save['errors'] ?? ['pricing' => 'Pricing settings could not be saved.']);
                    }
                } elseif ($wantPricing && !Permission::canModule('pricing')) {
                    $errors['pricing'] = 'You do not have permission to change pricing settings.';
                }
                if ($errors === []) {
                    ProductRepository::saveAttributes(
                        $savedId,
                        ProductIngredientSync::applyAttributesOnSave(
                            $savedId,
                            ProductAdminForm::attributesFromPost($_POST),
                            $_POST
                        )
                    );
                    CatalogueGateway::reset();
                    admin_flash_set('Product details saved successfully (variant selling prices unchanged unless you edited Price or Sale on Variants & stock).');
                    header('Location: ' . url_base() . '/admin/products/edit.php?id=' . $savedId, true, 302);
                    exit;
                }
            }
            $id = $savedId;
            $product = ProductRepository::find($savedId);
            $variants = ProductAdminForm::variantsForDisplay($_POST);
            $attributes = ProductAdminForm::attributesForDisplay($_POST);
        } elseif ($errors !== [] && $postId) {
            $id = $postId;
            $product = ProductRepository::find($postId);
            $variants = ProductAdminForm::variantsForDisplay($_POST);
            $attributes = ProductAdminForm::attributesForDisplay($_POST);
        }
        if ($errors === [] && empty($result['ok']) && !$atomicUpdate) {
            $errors = $result['errors'] ?? ['form' => $result['message'] ?? 'Save failed.'];
        }
    }
}

$defaults = [
    'name' => '',
    'slug' => '',
    'sku' => '',
    'category_id' => '',
    'short_description' => '',
    'description' => '',
    'product_type' => ProductTypeRepository::defaultCode(),
    'status' => 'draft',
    'is_featured' => 0,
    'is_bestseller' => 0,
    'is_new_arrival' => 0,
    'meta_title' => '',
    'meta_description' => '',
    'robots_index' => 1,
];
if ($product) {
    $defaults = array_merge($defaults, $product);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($errors !== []) && in_array((string) ($_POST['action'] ?? ''), ['save', 'save_pricing_calc'], true)) {
    if ($variants === [] || isset($_POST['variant_name'])) {
        $variants = ProductAdminForm::variantsForDisplay($_POST);
    }
    if ($attributes === [] || isset($_POST['attr_label'])) {
        $attributes = ProductAdminForm::attributesForDisplay($_POST);
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors !== [] && (string) ($_POST['action'] ?? '') === 'save') {
    $defaults = array_merge($defaults, ProductAdminForm::generalDefaultsFromPost($_POST));
}
$validationIssues = $errors !== [] ? ProductAdminForm::validationIssues($errors) : [];
$productTypeOptions = ProductTypeRepository::optionsForProductForm((string) ($defaults['product_type'] ?? ''));
$nextSkuHint = ($useDb && !$product) ? ProductSkuService::peekNext() : '';
$canPricing = $useDb && Permission::canModule('pricing');
$pricingProductId = $product ? (int) $product['id'] : 0;
$pricingMaterials = [];
$pricingEffective = ['charges' => [], 'wastage_pct' => ['value' => 0.0, 'source' => 'global'],
    'packaging_charge' => ['value' => 0.0, 'source' => 'global'], 'margin_pct' => ['value' => 0.0, 'source' => 'global']];
$pricingOverrides = [];
$pricingIngredients = [];
$pricingVariantCosts = [];
$pricingPackDefaults = [];
$pricingVariants = $variants;
$pricingErrors = $errors;
$pricingReviewRows = [];
$pricingCanPublish = false;
if ($canPricing) {
    $pricingMaterials = RawMaterialRepository::listAll();
    $pricingEffective = PricingCostSettings::resolveForProduct($pricingProductId);
    $pricingPackDefaults = PricingCostSettings::packDefaults();
    $prodRow = $pricingProductId > 0 ? PricingCostSettings::productOverrides($pricingProductId) : null;
    foreach (PricingCostSettings::CHARGES as $pk => $_pl) {
        $pricingOverrides[$pk . '_rate'] = $prodRow[$pk . '_rate'] ?? null;
        $pricingOverrides[$pk . '_basis'] = $prodRow[$pk . '_basis'] ?? null;
    }
    foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $pk) {
        $pricingOverrides[$pk] = $prodRow[$pk] ?? null;
    }
    $pricingIngredients = ProductCosting::ingredientsForAdmin($pricingProductId);
    $pricingVariantCosts = ProductCosting::variantCostsForAdmin($pricingProductId);
    $pricingReviewRows = $pricingProductId > 0 ? PricingReview::forProduct($pricingProductId) : [];
    $pricingCanPublish = Permission::can('pricing.publish');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors !== [] && in_array((string) ($_POST['action'] ?? ''), ['save', 'save_pricing_calc'], true)) {
        if (isset($_POST['ing_material'])) {
            $pricingIngredients = ProductCosting::ingredientsFromPost($_POST);
        }
        if (isset($_POST['vcost'])) {
            $pricingVariantCosts = ProductCosting::variantCostsFromPost($_POST);
        }
        foreach (PricingCostSettings::CHARGES as $pk => $_pl) {
            $pricingOverrides[$pk . '_rate'] = trim((string) ($_POST[$pk . '_rate'] ?? ''));
            $pricingOverrides[$pk . '_basis'] = (string) ($_POST[$pk . '_basis'] ?? '');
        }
        foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $pk) {
            $pricingOverrides[$pk] = trim((string) ($_POST[$pk] ?? ''));
        }
    }
}
if (!$useDb) {
    $variants = [
        ['id' => 0, 'name' => '500 g', 'sku' => 'VEG-TOM-500', 'price' => 35, 'sale_price' => null, 'stock_qty' => 24, 'low_stock_threshold' => 10],
        ['id' => 0, 'name' => '1 kg', 'sku' => 'VEG-TOM-1K', 'price' => 65, 'sale_price' => 59, 'stock_qty' => 8, 'low_stock_threshold' => 10],
    ];
}

admin_layout_start(['pageTitle' => $product ? 'Edit product' : 'Add product', 'activeAdminNav' => 'products']);
$breadcrumbs = [
    ['label' => 'Products', 'href' => url_base() . '/admin/products/index.php'],
    ['label' => $product ? 'Edit' : 'Add'],
];
$pageHeading = $product ? 'Edit product' : 'Add product';
$pageDescription = $useDb ? 'Published products appear on the storefront. Draft and archived products are hidden.' : 'Sign in with database admin to save live catalogue data.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

if ($validationIssues !== []) {
    require APNI_TOKRI_ROOT . '/includes/partials/admin/product-edit-validation-summary.php';
} elseif ($errors !== []) {
    echo '<div class="at-alert at-alert--error mb-4">' . Security::escape(implode(' ', $errors)) . '</div>';
}
$tabErrorCounts = [];
foreach ($validationIssues as $vi) {
    $tabErrorCounts[$vi['tab']] = 1 + (int) ($tabErrorCounts[$vi['tab']] ?? 0);
}
?>
<div class="at-product-edit mt-4" data-at-product-edit>
<div class="at-admin-tabs" data-at-product-edit-tabs>
    <button type="button" class="is-active at-focusable" data-admin-tab="general">General<?php if (!empty($tabErrorCounts['general'])): ?> <span class="at-tab-error-badge" aria-label="<?= (int) $tabErrorCounts['general'] ?> issue(s)"><?= (int) $tabErrorCounts['general'] ?></span><?php endif; ?></button>
    <button type="button" class="at-focusable" data-admin-tab="variants">Variants &amp; stock<?php if (!empty($tabErrorCounts['variants'])): ?> <span class="at-tab-error-badge" aria-label="<?= (int) $tabErrorCounts['variants'] ?> issue(s)"><?= (int) $tabErrorCounts['variants'] ?></span><?php endif; ?></button>
    <?php if ($canPricing): ?>
        <button type="button" class="at-focusable" data-admin-tab="pricing">Cost &amp; pricing<?php if (!empty($tabErrorCounts['pricing'])): ?> <span class="at-tab-error-badge" aria-label="<?= (int) $tabErrorCounts['pricing'] ?> issue(s)"><?= (int) $tabErrorCounts['pricing'] ?></span><?php endif; ?></button>
    <?php endif; ?>
    <button type="button" class="at-focusable" data-admin-tab="attributes">Attributes<?php if (!empty($tabErrorCounts['attributes'])): ?> <span class="at-tab-error-badge" aria-label="<?= (int) $tabErrorCounts['attributes'] ?> issue(s)"><?= (int) $tabErrorCounts['attributes'] ?></span><?php endif; ?></button>
    <button type="button" class="at-focusable" data-admin-tab="images">Images</button>
    <button type="button" class="at-focusable" data-admin-tab="seo">SEO<?php if (!empty($tabErrorCounts['seo'])): ?> <span class="at-tab-error-badge" aria-label="<?= (int) $tabErrorCounts['seo'] ?> issue(s)"><?= (int) $tabErrorCounts['seo'] ?></span><?php endif; ?></button>
</div>

<?php if ($canPricing && $product): ?>
<form method="post" id="at-pricing-calculate">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="review_calculate">
    <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
</form>
<form method="post" id="at-review-bulk-form">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="review_bulk" data-at-review-action-input data-publish-value="review_publish">
    <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
</form>
<form method="post" id="at-pricing-accept-all">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="review_accept_all">
    <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
</form>
<form method="post" id="at-pricing-accept-save-all">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="review_accept_publish_all">
    <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
</form>
<?php
$pricingLinkedMaterialIds = [];
foreach ($pricingIngredients as $ingShell) {
    $ingMid = (int) ($ingShell['raw_material_id'] ?? 0);
    if ($ingMid > 0) {
        $pricingLinkedMaterialIds[$ingMid] = true;
    }
}
foreach (array_keys($pricingLinkedMaterialIds) as $rateMid): ?>
    <form method="post" id="at-rate-form-<?= (int) $rateMid ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="update_material_rate">
        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
        <input type="hidden" name="material_id" value="<?= (int) $rateMid ?>">
    </form>
<?php endforeach; ?>
<?php foreach ($pricingReviewRows as $revShell): ?>
    <form method="post" id="at-review-row-<?= (int) $revShell['id'] ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
        <input type="hidden" name="suggestion_id" value="<?= (int) $revShell['id'] ?>">
    </form>
<?php endforeach; ?>
<?php endif; ?>

<form method="post" id="at-product-edit-form" class="mt-4" data-at-admin-slug data-at-admin-tabbed-form data-at-product-form data-slug-api="<?= Security::escape(url_base()) ?>/admin/ajax/slug-from-name.php"<?php if ($validationIssues !== []): ?> data-at-validation-issues="<?= Security::escape(json_encode($validationIssues, JSON_THROW_ON_ERROR)) ?>"<?php endif; ?>>
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save">
    <?php if ($product): ?><input type="hidden" name="id" value="<?= (int) $product['id'] ?>"><?php endif; ?>

    <div data-admin-panel="general">
        <div class="at-admin-card at-admin-form-grid at-admin-form-grid--2 max-w-5xl">
            <div class="at-admin-card__body space-y-3 lg:col-span-2">
                <?php
                $slugSourceId = 'name';
                $slugSourceName = 'name';
                $slugSourceLabel = 'Product name';
                $slugSourceValue = (string) $defaults['name'];
                $slugTargetId = 'slug';
                $slugTargetValue = (string) $defaults['slug'];
                $slugManualId = 'product-slug-manual';
                $slugError = $errors['slug'] ?? null;
                if (!$product) {
                    $slugSourcePlaceholder = 'e.g. Fresh Red Tomatoes';
                    $slugTargetPlaceholder = 'Auto-generated from name';
                }
                $nameError = $errors['name'] ?? null;
                require APNI_TOKRI_ROOT . '/includes/partials/admin/slug-field.php';
                if (!empty($nameError)): ?>
                    <p class="text-sm text-red-600 -mt-2"><?= Security::escape((string) $nameError) ?></p>
                <?php endif; ?>
                <div class="grid md:grid-cols-3 gap-3">
                    <div>
                        <label class="at-label" for="sku">SKU</label>
                        <input id="sku" name="sku" class="at-input at-focusable<?= ProductAdminForm::inputErrorClass($errors, 'sku') ?>" value="<?= Security::escape((string) ($defaults['sku'] ?? '')) ?>" placeholder="Leave blank to auto-assign on save" autocomplete="off"<?= !empty($errors['sku']) ? ' aria-invalid="true"' : '' ?>>
                        <?php if ($useDb && !$product && $nextSkuHint !== ''): ?>
                            <p class="text-sm at-muted mt-1">Next available: <code><?= Security::escape($nextSkuHint) ?></code>
                                <button type="button" class="at-btn at-btn--ghost at-btn--xs at-focusable ml-1" data-at-fill-sku="<?= Security::escape($nextSkuHint) ?>">Use this SKU</button>
                            </p>
                        <?php endif; ?>
                        <?php if (!empty($errors['sku'])): ?>
                            <p class="text-sm text-red-600 mt-1"><?= Security::escape((string) $errors['sku']) ?></p>
                        <?php endif; ?>
                    </div>
                    <div>
                        <label class="at-label" for="category_id">Category</label>
                        <select id="category_id" name="category_id" class="at-select at-focusable">
                            <option value="">—</option>
                            <?php if ($useDb):
                                foreach (CategoryRepository::allForAdmin() as $c):
                                    $sel = (string) ($defaults['category_id'] ?? '') === (string) $c['id'] ? ' selected' : '';
                                    ?>
                                    <option value="<?= (int) $c['id'] ?>"<?= $sel ?>><?= Security::escape((string) $c['name']) ?></option>
                                <?php endforeach;
                            endif; ?>
                        </select>
                    </div>
                    <div>
                        <label class="at-label" for="status">Status</label>
                        <select id="status" name="status" class="at-select at-focusable">
                            <?php foreach (['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'] as $val => $lab): ?>
                                <option value="<?= $val ?>"<?= ($defaults['status'] ?? '') === $val ? ' selected' : '' ?>><?= $lab ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="at-label" for="product_type">Product type</label>
                    <select id="product_type" name="product_type" class="at-select at-focusable<?= ProductAdminForm::inputErrorClass($errors, 'product_type') ?>"<?= !empty($errors['product_type']) ? ' aria-invalid="true"' : '' ?>>
                        <?php foreach ($productTypeOptions as $opt):
                            $val = (string) $opt['code'];
                            $lab = (string) $opt['name'];
                            ?>
                            <option value="<?= Security::escape($val) ?>"<?= ($defaults['product_type'] ?? '') === $val ? ' selected' : '' ?>><?= Security::escape($lab) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($useDb && ProductTypeRepository::tableReady()): ?>
                        <p class="text-sm at-muted mt-1"><a class="at-link" href="<?= Security::escape(url_base()) ?>/admin/products/product-types.php">Manage product types</a></p>
                    <?php endif; ?>
                    <?php if (!empty($errors['product_type'])): ?>
                        <p class="text-sm text-red-600 mt-1"><?= Security::escape((string) $errors['product_type']) ?></p>
                    <?php endif; ?>
                </div>
                <div class="flex flex-wrap gap-4 text-sm">
                    <label class="flex items-center gap-2"><input type="checkbox" name="is_featured" value="1"<?= !empty($defaults['is_featured']) ? ' checked' : '' ?>> Featured</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="is_bestseller" value="1"<?= !empty($defaults['is_bestseller']) ? ' checked' : '' ?>> Bestseller</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="is_new_arrival" value="1"<?= !empty($defaults['is_new_arrival']) ? ' checked' : '' ?>> New arrival</label>
                </div>
                <div>
                    <label class="at-label" for="short">Short description</label>
                    <textarea id="short" name="short_description" class="at-textarea at-focusable" rows="2"><?= Security::escape((string) ($defaults['short_description'] ?? '')) ?></textarea>
                </div>
                <div>
                    <label class="at-label" for="desc">Full description</label>
                    <textarea id="desc" name="description" class="at-textarea at-focusable" rows="4"><?= Security::escape((string) ($defaults['description'] ?? '')) ?></textarea>
                </div>
            </div>
        </div>
    </div>

    <div data-admin-panel="variants" class="hidden">
        <div class="at-admin-card">
            <div class="at-admin-card__body space-y-3">
                <p class="text-sm at-muted">Stock changes from orders use locked decrements. Manual edits here set absolute stock levels.</p>
                <p class="text-xs at-muted">Max per order defaults to <?= (int) CartQuantityRules::DEFAULT_MAX_PER_ORDER ?>; enter <strong>0</strong> for unlimited (stock still applies).</p>
                <?php if (!empty($errors['variants'])): ?>
                    <p class="text-sm text-red-600"><?= Security::escape((string) $errors['variants']) ?></p>
                <?php endif; ?>
                <p class="text-sm at-muted">Drag rows or use the arrow buttons to set display order on the product page and in checkout.</p>
                <div class="at-admin-table-wrap" data-at-product-variant-reorder>
                    <table class="at-admin-table at-admin-table--fixed at-admin-table--product-variants-reorder">
                        <thead><tr>
                            <th class="at-dslots-reorder-col-handle" scope="col"><span class="sr-only">Drag</span></th>
                            <th class="is-num at-dslots-reorder-col-seq" scope="col">#</th>
                            <th scope="col">Variant</th><th scope="col">SKU</th><th scope="col">Price (₹)</th><th scope="col">Sale</th><th scope="col">Stock</th><th scope="col">Low at</th><th scope="col">Min / order</th><th scope="col">Max / order</th>
                            <th class="at-dslots-reorder-col-move" scope="col"><span class="sr-only">Move</span></th>
                            <th class="text-right" scope="col"><span class="sr-only">Remove</span></th>
                        </tr></thead>
                        <tbody id="at-variant-rows" data-at-product-reorder-body>
                        <?php
                        if ($variants === []) {
                            $variants = [['id' => '', 'name' => '', 'sku' => '', 'price' => '', 'sale_price' => null, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'min_qty_per_order' => CartQuantityRules::DEFAULT_MIN_PER_ORDER, 'max_qty_per_order' => CartQuantityRules::DEFAULT_MAX_PER_ORDER]];
                        }
                        foreach ($variants as $variantIndex => $v) {
                            require APNI_TOKRI_ROOT . '/includes/partials/admin/product-variant-row.php';
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
                <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" data-at-add-variant>+ Add variant</button>
            </div>
        </div>
    </div>

    <?php if ($canPricing): ?>
    <div data-admin-panel="pricing" class="hidden">
        <?php
        $pricingCategoryId = (int) ($defaults['category_id'] ?? ($product['category_id'] ?? 0));
        $pricingAttributes = $attributes;
        require APNI_TOKRI_ROOT . '/includes/partials/admin/product-pricing-panel.php';
        ?>
    </div>
    <?php endif; ?>

    <div data-admin-panel="attributes" class="hidden">
        <div class="at-admin-card">
            <div class="at-admin-card__body space-y-3">
                <?php
                if ($canPricing) {
                    $ingredientLineup = ProductIngredientSync::lineupMaterialIds($pricingIngredients);
                    if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_array($_POST[ProductIngredientSync::LINEUP_POST] ?? null)) {
                        $ingredientLineup = [];
                        foreach ($_POST[ProductIngredientSync::LINEUP_POST] as $lm) {
                            $n = (int) $lm;
                            if ($n > 0 && !in_array($n, $ingredientLineup, true)) {
                                $ingredientLineup[] = $n;
                            }
                        }
                    }
                    $ingredientMaterials = $pricingMaterials;
                    $ingredientLegacy = ProductIngredientSync::legacyLinkState(
                        $pricingProductId,
                        $attributes,
                        $pricingMaterials
                    );
                    require APNI_TOKRI_ROOT . '/includes/partials/admin/product-ingredients-picker.php';
                    $attributes = ProductIngredientSync::stripIngredientsFromAttributeList($attributes);
                }
                ?>
                <p class="text-sm at-muted">Category-specific details (storage, cut size, etc.). Ingredients are managed above when pricing is enabled.</p>
                <?php if (!empty($errors['attributes'])): ?>
                    <p class="text-sm text-red-600"><?= Security::escape((string) $errors['attributes']) ?></p>
                <?php endif; ?>
                <p class="text-sm at-muted">Drag rows or use the arrow buttons. Order is saved when you save the product.</p>
                <div class="at-admin-table-wrap" data-at-product-attribute-reorder>
                    <table class="at-admin-table at-admin-table--product-attributes-reorder">
                        <thead><tr>
                            <th class="at-dslots-reorder-col-handle" scope="col"><span class="sr-only">Drag</span></th>
                            <th class="is-num at-dslots-reorder-col-seq" scope="col">#</th>
                            <th scope="col">Attribute name</th>
                            <th scope="col">Attribute value</th>
                            <th class="at-dslots-reorder-col-move" scope="col"><span class="sr-only">Move</span></th>
                            <th class="text-right" scope="col"><span class="sr-only">Remove</span></th>
                        </tr></thead>
                        <tbody id="at-attribute-rows" data-at-product-reorder-body>
                        <?php
                        if ($attributes === []) {
                            $attributes = [['attr_key' => '', 'attr_value' => '']];
                        }
                        foreach ($attributes as $attrIndex => $a) {
                            require APNI_TOKRI_ROOT . '/includes/partials/admin/product-attribute-row.php';
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
                <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" data-at-add-attribute>+ Add attribute</button>
            </div>
        </div>
    </div>

    <div data-admin-panel="seo" class="hidden">
        <div class="at-admin-seo-panel space-y-3 max-w-2xl">
            <div>
                <label class="at-label" for="meta_title">Meta title</label>
                <input id="meta_title" name="meta_title" class="at-input at-focusable<?= ProductAdminForm::inputErrorClass($errors, 'meta_title') ?>" maxlength="70" value="<?= Security::escape((string) ($defaults['meta_title'] ?? '')) ?>"<?= !empty($errors['meta_title']) ? ' aria-invalid="true"' : '' ?>>
                <?php if (!empty($errors['meta_title'])): ?>
                    <p class="text-sm text-red-600 mt-1"><?= Security::escape((string) $errors['meta_title']) ?></p>
                <?php endif; ?>
            </div>
            <div>
                <label class="at-label" for="meta_desc">Meta description</label>
                <textarea id="meta_desc" name="meta_description" class="at-textarea at-focusable<?= ProductAdminForm::inputErrorClass($errors, 'meta_description') ?>" maxlength="160" rows="2"<?= !empty($errors['meta_description']) ? ' aria-invalid="true"' : '' ?>><?= Security::escape((string) ($defaults['meta_description'] ?? '')) ?></textarea>
                <?php if (!empty($errors['meta_description'])): ?>
                    <p class="text-sm text-red-600 mt-1"><?= Security::escape((string) $errors['meta_description']) ?></p>
                <?php endif; ?>
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="robots_index" value="1"<?= !empty($defaults['robots_index']) ? ' checked' : '' ?>> Allow search indexing</label>
        </div>
    </div>
</form>

    <div id="images" data-admin-panel="images" class="hidden mt-4">
        <?php if ($useDb && $product): ?>
            <div class="at-admin-card">
                <div class="at-admin-card__body space-y-2">
                    <h3 class="font-bold">Product images</h3>
                    <?php require APNI_TOKRI_ROOT . '/includes/partials/admin/product-images-panel.php'; ?>
                </div>
            </div>
        <?php elseif ($useDb): ?>
            <div class="at-admin-card">
                <div class="at-admin-card__body">
                    <p class="text-sm at-muted">Save the product first, then upload images.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="at-admin-card">
                <div class="at-admin-card__body">
                    <p class="text-sm at-muted">Sign in with database admin to manage product images.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="flex flex-wrap gap-3 mt-6">
        <button type="submit" form="at-product-edit-form" class="at-btn at-btn--primary at-focusable" data-at-submit-once>Save product</button>
        <a href="<?= Security::escape(url_base()) ?>/admin/products/index.php" class="at-btn at-btn--ghost at-focusable">Cancel</a>
    </div>
</div>

<?php if ($canPricing && $pricingCanPublish && $product): ?>
<div id="at-review-save-modal" class="at-modal-backdrop" aria-hidden="true" role="presentation">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-review-save-title">
        <div class="at-modal__header">
            <h2 id="at-review-save-title" class="at-modal__title">Save approved prices?</h2>
            <button type="button" class="at-close at-focusable" data-at-review-save-close aria-label="Close"><span aria-hidden="true">×</span></button>
        </div>
        <div class="at-modal__body space-y-2">
            <p class="text-sm" data-at-review-save-summary></p>
            <ul class="text-sm at-muted max-h-48 overflow-y-auto list-disc pl-5 space-y-1" data-at-review-save-list></ul>
            <p class="text-sm" style="color:var(--at-danger)">These changes will update selling prices on the live website.</p>
        </div>
        <div class="at-modal__footer flex gap-2">
            <button type="button" class="at-btn at-btn--ghost at-focusable" data-at-review-save-close>Cancel</button>
            <button type="button" class="at-btn at-btn--primary at-focusable" data-at-review-save-confirm>Confirm &amp; save</button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php admin_layout_end(); ?>

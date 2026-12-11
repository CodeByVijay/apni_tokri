<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$id = isset($_GET['id']) ? (int) $_GET['id'] : null;
$material = ($useDb && $id) ? RawMaterialRepository::find($id) : null;
if ($id !== null && $useDb && $material === null) {
    admin_flash_set('Raw material not found.', 'error');
    header('Location: ' . url_base() . '/admin/pricing/raw-materials.php', true, 302);
    exit;
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if ($useDb) {
        $postId = isset($_POST['id']) && $_POST['id'] !== '' ? (int) $_POST['id'] : null;
        $result = RawMaterialRepository::save($postId, [
            'name' => $_POST['name'] ?? '',
            'code' => $_POST['code'] ?? '',
            'purchase_unit' => $_POST['purchase_unit'] ?? '',
            'purchase_rate' => $_POST['purchase_rate'] ?? '',
            'is_active' => !empty($_POST['is_active']),
        ]);
        if ($result['ok']) {
            $savedId = (int) $result['id'];
            admin_flash_set('Raw material saved.');
            header('Location: ' . url_base() . '/admin/pricing/edit.php?id=' . $savedId, true, 302);
            exit;
        }
        $errors = $result['errors'] ?? ['form' => $result['message'] ?? 'Save failed.'];
        if ($postId !== null) {
            $material = RawMaterialRepository::find($postId);
        }
    } else {
        admin_flash_persistence_blocked('Raw material saved (demo UI only).');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? ''), true, 302);
        exit;
    }
}

$defaults = [
    'name' => '',
    'code' => '',
    'purchase_unit' => 'kg',
    'purchase_rate' => '',
    'is_active' => 1,
];
if ($material) {
    $defaults = array_merge($defaults, $material);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors !== []) {
    $defaults['name'] = trim((string) ($_POST['name'] ?? ''));
    $defaults['code'] = trim((string) ($_POST['code'] ?? ''));
    $defaults['purchase_unit'] = (string) ($_POST['purchase_unit'] ?? 'kg');
    $defaults['purchase_rate'] = trim((string) ($_POST['purchase_rate'] ?? ''));
    $defaults['is_active'] = !empty($_POST['is_active']) ? 1 : 0;
}

admin_layout_start(['pageTitle' => $material ? 'Edit raw material' : 'Add raw material', 'activeAdminNav' => 'pricing']);
$pageHeading = $material ? 'Edit raw material' : 'Add raw material';
$pageDescription = 'The purchase rate is the price you pay for one purchase unit (for example, per kg).';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Raw materials', 'href' => url_base() . '/admin/pricing/raw-materials.php'],
    ['label' => $material ? 'Edit' : 'Add'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

if ($errors !== []) {
    echo '<div class="at-alert at-alert--error mb-4">' . Security::escape(implode(' ', $errors)) . '</div>';
}
?>
<span class="at-pricing-scope" hidden></span>
<?php $matErr = static function (?string $m): void { if ($m !== null && $m !== '') { echo '<p class="at-pricing-error">' . Security::escape($m) . '</p>'; } }; ?>
<form method="post" class="at-admin-card at-pricing-section at-pricing-section--form" aria-labelledby="at-mat-h">
    <?= Csrf::field() ?>
    <?php if ($material): ?><input type="hidden" name="id" value="<?= (int) $material['id'] ?>"><?php endif; ?>
    <header class="at-pricing-section__head">
        <h2 id="at-mat-h">Raw material details</h2>
        <p>The purchase rate is what you pay for one purchase unit, for example per kg.</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-grid">
            <div class="at-pricing-field">
                <label class="at-label" for="name">Raw material name</label>
                <input id="name" name="name" class="at-input at-focusable" required maxlength="191"
                       value="<?= Security::escape((string) $defaults['name']) ?>" placeholder="e.g. Onion">
                <?php $matErr($errors['name'] ?? null); ?>
            </div>
            <div class="at-pricing-field">
                <label class="at-label" for="code">Raw material code</label>
                <input id="code" name="code" class="at-input at-focusable" maxlength="64"
                       value="<?= Security::escape((string) $defaults['code']) ?>" placeholder="<?= $material ? '' : 'Leave blank to auto-generate' ?>">
                <p class="at-pricing-hint">Unique code. Letters, numbers, hyphens and underscores only.</p>
                <?php $matErr($errors['code'] ?? null); ?>
            </div>
            <div class="at-pricing-field">
                <label class="at-label" for="purchase_unit">Purchase unit</label>
                <select id="purchase_unit" name="purchase_unit" class="at-select at-focusable" required>
                    <?php foreach (RawMaterialRepository::units() as $ukey => $ulabel): ?>
                        <option value="<?= Security::escape($ukey) ?>"<?= (string) $defaults['purchase_unit'] === $ukey ? ' selected' : '' ?>><?= Security::escape($ulabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php $matErr($errors['purchase_unit'] ?? null); ?>
            </div>
            <div class="at-pricing-field">
                <label class="at-label" for="purchase_rate">Purchase rate (₹)</label>
                <input id="purchase_rate" name="purchase_rate" type="number" step="0.01" min="0" inputmode="decimal"
                       class="at-input at-focusable" required
                       value="<?= Security::escape((string) $defaults['purchase_rate']) ?>" placeholder="e.g. 42.50">
                <p class="at-pricing-hint">Cost per purchase unit selected on the left.</p>
                <?php $matErr($errors['purchase_rate'] ?? null); ?>
            </div>
        </div>
        <label class="at-pricing-switch">
            <input type="checkbox" name="is_active" value="1" class="at-focusable"<?= !empty($defaults['is_active']) ? ' checked' : '' ?>>
            <span>Active</span>
        </label>
    </div>
    <footer class="at-pricing-section__foot at-pricing-section__foot--end">
        <a href="<?= Security::escape(url_base()) ?>/admin/pricing/raw-materials.php" class="at-btn at-btn--ghost at-focusable">Cancel</a>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save</button>
    </footer>
</form>

<?php if ($material && $useDb):
    $history = RawMaterialRepository::rateHistory((int) $material['id']);
    if ($history !== []): ?>
    <section class="at-admin-card at-pricing-section" aria-labelledby="at-mat-h-hist">
        <header class="at-pricing-section__head">
            <h2 id="at-mat-h-hist">Purchase rate history</h2>
        </header>
        <div class="at-pricing-section__body">
            <div class="at-pricing-tablewrap">
                <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
                    <thead><tr>
                        <th scope="col">Date</th>
                        <th scope="col" class="at-pricing-cell--num">Previous rate</th>
                        <th scope="col" class="at-pricing-cell--num">New rate</th>
                        <th scope="col">Unit</th>
                        <th scope="col" class="is-grow">Changed by</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td data-label="Date"><?= Security::escape(admin_format_audit_datetime((string) ($h['created_at'] ?? ''))) ?></td>
                            <td data-label="Previous rate" class="at-pricing-cell--num"><?= $h['previous_rate'] !== null ? '₹' . number_format((float) $h['previous_rate'], 2) : '—' ?></td>
                            <td data-label="New rate" class="at-pricing-cell--num"><?= '₹' . number_format((float) $h['new_rate'], 2) ?></td>
                            <td data-label="Unit"><?= Security::escape(RawMaterialRepository::unitLabel((string) $h['purchase_unit'])) ?></td>
                            <td data-label="Changed by" class="is-grow"><?= Security::escape((string) ($h['admin_name'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endif; endif; ?>

<?php admin_layout_end(); ?>

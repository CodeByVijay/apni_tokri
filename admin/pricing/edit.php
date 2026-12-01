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
<form method="post" class="at-admin-card max-w-2xl">
    <div class="at-admin-card__body space-y-3">
        <?= Csrf::field() ?>
        <?php if ($material): ?><input type="hidden" name="id" value="<?= (int) $material['id'] ?>"><?php endif; ?>
        <div>
            <label class="at-label" for="name">Raw material name</label>
            <input id="name" name="name" class="at-input at-focusable" required maxlength="191"
                   value="<?= Security::escape((string) $defaults['name']) ?>" placeholder="e.g. Onion">
            <?php if (isset($errors['name'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors['name']) ?></p><?php endif; ?>
        </div>
        <div>
            <label class="at-label" for="code">Raw material code</label>
            <input id="code" name="code" class="at-input at-focusable" maxlength="64"
                   value="<?= Security::escape((string) $defaults['code']) ?>" placeholder="<?= $material ? '' : 'Leave blank to auto-generate' ?>">
            <p class="text-xs at-muted mt-1">Unique code used to identify this material. Letters, numbers, hyphens and underscores only.</p>
            <?php if (isset($errors['code'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors['code']) ?></p><?php endif; ?>
        </div>
        <div class="grid sm:grid-cols-2 gap-3">
            <div>
                <label class="at-label" for="purchase_unit">Purchase unit</label>
                <select id="purchase_unit" name="purchase_unit" class="at-select at-focusable" required>
                    <?php foreach (RawMaterialRepository::units() as $ukey => $ulabel): ?>
                        <option value="<?= Security::escape($ukey) ?>"<?= (string) $defaults['purchase_unit'] === $ukey ? ' selected' : '' ?>><?= Security::escape($ulabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['purchase_unit'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors['purchase_unit']) ?></p><?php endif; ?>
            </div>
            <div>
                <label class="at-label" for="purchase_rate">Purchase rate (₹)</label>
                <input id="purchase_rate" name="purchase_rate" type="number" step="0.01" min="0" inputmode="decimal"
                       class="at-input at-focusable" required
                       value="<?= Security::escape((string) $defaults['purchase_rate']) ?>" placeholder="e.g. 42.50">
                <p class="text-xs at-muted mt-1">Cost per purchase unit selected above.</p>
                <?php if (isset($errors['purchase_rate'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors['purchase_rate']) ?></p><?php endif; ?>
            </div>
        </div>
        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="is_active" value="1"<?= !empty($defaults['is_active']) ? ' checked' : '' ?>> Active
        </label>
        <div class="flex gap-3 pt-2">
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save</button>
            <a href="<?= Security::escape(url_base()) ?>/admin/pricing/raw-materials.php" class="at-btn at-btn--ghost at-focusable">Cancel</a>
        </div>
    </div>
</form>

<?php if ($material && $useDb):
    $history = RawMaterialRepository::rateHistory((int) $material['id']);
    if ($history !== []): ?>
    <div class="at-admin-card max-w-2xl mt-4">
        <div class="at-admin-card__body">
            <h3 class="font-bold text-sm mb-2">Purchase rate history</h3>
            <div class="at-admin-table-wrap">
                <table class="at-admin-table">
                    <thead><tr>
                        <th scope="col">Date</th>
                        <th scope="col">Previous rate</th>
                        <th scope="col">New rate</th>
                        <th scope="col">Unit</th>
                        <th scope="col">Changed by</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td data-label="Date"><?= Security::escape(admin_format_audit_datetime((string) ($h['created_at'] ?? ''))) ?></td>
                            <td data-label="Previous rate"><?= $h['previous_rate'] !== null ? '₹' . number_format((float) $h['previous_rate'], 2) : '—' ?></td>
                            <td data-label="New rate"><?= '₹' . number_format((float) $h['new_rate'], 2) ?></td>
                            <td data-label="Unit"><?= Security::escape(RawMaterialRepository::unitLabel((string) $h['purchase_unit'])) ?></td>
                            <td data-label="Changed by"><?= Security::escape((string) ($h['admin_name'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; endif; ?>

<?php admin_layout_end(); ?>

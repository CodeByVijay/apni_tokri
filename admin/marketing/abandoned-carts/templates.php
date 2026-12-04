<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';

AdminDemoPerms::denyIfCannot('marketing');
CartRecoveryTemplateSeeder::ensureDefaults();
$useDb = CartRecoverySchema::ready();
$base = url_base() . '/admin/marketing/abandoned-carts';
$errors = [];
$flash = '';

if ($useDb && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (!AdminPersistence::isAvailable()) {
        admin_flash_set('Demo mode — changes not saved.', 'error');
    } else {
        $id = (int) ($_POST['template_id'] ?? 0);
        $res = CartRecoveryTemplateRepository::save($id, $_POST);
        if (!empty($res['ok'])) {
            AuditLog::write('cart_recovery.template.save', 'cart_recovery_templates', $id, []);
            admin_flash_set('Template saved.');
            header('Location: ' . $base . '/templates.php', true, 302);
            exit;
        }
        $errors['form'] = (string) ($res['message'] ?? 'Could not save.');
    }
}

$templates = $useDb ? array_merge(
    CartRecoveryTemplateRepository::activeForChannel('email'),
    CartRecoveryTemplateRepository::activeForChannel('whatsapp')
) : [];
admin_layout_start(['pageTitle' => 'Recovery templates', 'activeAdminNav' => 'abandoned_carts']);
$pageHeading = 'Recovery templates';
$pageDescription = 'Six themes per channel. Edits are sanitized; savings and coupon templates require matching cart data at send time.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>
<p class="mb-3"><a href="<?= Security::escape($base) ?>/index.php" class="at-btn at-btn--secondary at-btn--sm at-focusable">← Abandoned carts</a></p>
<?php if (!$useDb): ?>
    <p class="at-muted">Migration 1.55 required.</p>
<?php else: foreach ($templates as $tpl):
    $id = (int) ($tpl['id'] ?? 0); ?>
    <form method="post" class="at-card mb-4">
        <?= Csrf::field() ?>
        <input type="hidden" name="template_id" value="<?= $id ?>">
        <div class="at-card__body space-y-2">
            <h3 class="font-bold m-0"><?= Security::escape((string) ($tpl['template_key'] ?? '')) ?>
                <span class="text-xs font-normal at-muted">(<?= Security::escape((string) ($tpl['channel'] ?? '')) ?>)</span></h3>
            <?php if (($tpl['channel'] ?? '') === 'email'): ?>
                <label class="at-label">Subject</label>
                <input class="at-input at-focusable" name="subject" value="<?= Security::escape((string) ($tpl['subject'] ?? '')) ?>">
                <label class="at-label">Preheader</label>
                <input class="at-input at-focusable" name="preheader" value="<?= Security::escape((string) ($tpl['preheader'] ?? '')) ?>">
                <label class="at-label">HTML body</label>
                <textarea class="at-textarea at-focusable font-mono text-xs" name="body_html" rows="6"><?= Security::escape((string) ($tpl['body_html'] ?? '')) ?></textarea>
                <label class="at-label">Plain text</label>
                <textarea class="at-textarea at-focusable text-xs" name="body_text" rows="3"><?= Security::escape((string) ($tpl['body_text'] ?? '')) ?></textarea>
            <?php else: ?>
                <label class="at-label">WhatsApp body</label>
                <textarea class="at-textarea at-focusable text-sm" name="whatsapp_body" rows="4"><?= Security::escape((string) ($tpl['whatsapp_body'] ?? '')) ?></textarea>
            <?php endif; ?>
            <label class="flex gap-2 text-sm"><input type="checkbox" name="is_active" value="1"<?= !empty($tpl['is_active']) ? ' checked' : '' ?>> Enabled</label>
            <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable"<?= AdminPersistence::isAvailable() ? '' : ' disabled' ?>>Save</button>
        </div>
    </form>
<?php endforeach; endif;
admin_layout_end();
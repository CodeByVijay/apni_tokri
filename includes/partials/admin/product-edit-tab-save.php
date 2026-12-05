<?php

declare(strict_types=1);

/** @var string $tabSaveAction ProductAdminSave::ACTION_* */
/** @var string $tabSaveLabel */
/** @var string $tabSaveId data-at-tab-save id */
/** @var bool $tabSaveDisabled */
/** @var string $tabSaveForm form attribute default at-product-edit-form */
$tabSaveForm = $tabSaveForm ?? 'at-product-edit-form';
$tabSaveDisabled = $tabSaveDisabled ?? false;
?>
<div class="at-tab-save-bar flex flex-wrap items-center gap-3 mt-4 pt-3 border-t border-neutral-200" data-at-tab-save-bar="<?= Security::escape($tabSaveId) ?>">
    <button
        type="submit"
        name="action"
        value="<?= Security::escape($tabSaveAction) ?>"
        form="<?= Security::escape($tabSaveForm) ?>"
        class="at-btn at-btn--primary at-focusable"
        data-at-tab-save="<?= Security::escape($tabSaveId) ?>"
        data-at-submit-once
        data-at-saving-label="Saving…"
        <?= $tabSaveDisabled ? ' disabled' : '' ?>
    ><?= Security::escape($tabSaveLabel) ?></button>
    <span class="text-sm at-muted hidden" data-at-tab-unsaved="<?= Security::escape($tabSaveId) ?>" aria-live="polite">Unsaved changes</span>
</div>
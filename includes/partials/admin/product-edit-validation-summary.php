<?php

declare(strict_types=1);

/**
 * Product edit — validation issue summary (expects $validationIssues list).
 */
if (($validationIssues ?? []) === []) {
    return;
}
?>
<div class="at-alert at-alert--error mb-4 at-product-edit-validation" data-at-product-edit-validation role="alert">
    <p class="font-semibold mb-2">Could not save — please fix the following:</p>
    <ul class="space-y-2 text-sm m-0 pl-0 list-none">
        <?php foreach ($validationIssues as $idx => $issue): ?>
            <li class="flex flex-wrap items-start gap-2">
                <span class="at-product-edit-validation__msg">
                    <strong><?= Security::escape((string) ($issue['tab_label'] ?? 'General')) ?>:</strong>
                    <?= Security::escape((string) ($issue['message'] ?? '')) ?>
                </span>
                <button type="button"
                        class="at-btn at-btn--xs at-btn--ghost at-focusable shrink-0"
                        data-at-validation-fix
                        data-validation-tab="<?= Security::escape((string) ($issue['tab'] ?? 'general')) ?>"
                        data-validation-anchor="<?= Security::escape((string) ($issue['anchor'] ?? '')) ?>"
                        data-validation-field="<?= Security::escape((string) ($issue['field'] ?? '')) ?>">
                    Fix issue
                </button>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
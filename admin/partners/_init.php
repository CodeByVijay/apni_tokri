<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_admin.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_step_b_admin.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_step_c_admin.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_performance.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_report_service.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_branding.php';
require_once APNI_TOKRI_ROOT . '/includes/reports/date_range.php';
require_once APNI_TOKRI_ROOT . '/includes/reports/csv_export.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

/**
 * Formats social handles/details for table display without exposing raw HTML.
 *
 * @param array<string, mixed> $row
 */
function partner_admin_social_summary(array $row): string
{
    $parts = [];
    $ig = trim((string) ($row['instagram'] ?? ''));
    $yt = trim((string) ($row['youtube'] ?? ''));
    $sd = trim((string) ($row['social_details'] ?? ''));
    if ($ig !== '') {
        $parts[] = 'IG: ' . $ig;
    }
    if ($yt !== '') {
        $parts[] = 'YT: ' . $yt;
    }
    if ($sd !== '') {
        $parts[] = $sd;
    }

    return $parts !== [] ? implode(' · ', $parts) : '—';
}

/**
 * Renders a standard notice when Partner Hub Phase 3 tables are not yet present.
 */
function partner_admin_render_schema_notice(): void
{
    echo '<div class="at-alert at-alert--warn mb-4">';
    echo '<strong>Partner Hub database tables not detected.</strong> ';
    echo 'Ensure the Partner Hub database tables and required migrations are applied.';
    echo '</div>';
}

<?php

declare(strict_types=1);

function admin_label_print_session_enabled(): bool
{
    return AdminAuth::check() && AdminDemoPerms::can('orders');
}

/** @return list<string> Admin script routes (under /admin/) that may load the printer bar + BLE session. */
function admin_label_print_allowed_routes(): array
{
    return [
        '/admin/orders/view.php',
        '/admin/invoices/view.php',
    ];
}

/**
 * Normalized admin script path from SCRIPT_NAME (handles app in a subdirectory).
 */
function admin_label_print_resolve_admin_script_route(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $pos = strpos($script, '/admin/');
    if ($pos === false) {
        return '';
    }

    return substr($script, $pos);
}

function admin_label_print_on_allowed_page(): bool
{
    return in_array(admin_label_print_resolve_admin_script_route(), admin_label_print_allowed_routes(), true);
}

function admin_label_print_ui_enabled(): bool
{
    return admin_label_print_session_enabled() && admin_label_print_on_allowed_page();
}

function admin_label_print_asset_version(): int
{
    $root = APNI_TOKRI_ROOT . '/assets/js/';
    $files = [
        'admin-label-print-ble.js',
        'admin-label-print-native.js',
        'admin-label-print-session.js',
    ];

    $v = 0;
    foreach ($files as $file) {
        $v = max($v, (int) (@filemtime($root . $file) ?: 0));
    }

    return $v;
}

function admin_label_print_render_bar(): void
{
    if (!admin_label_print_ui_enabled()) {
        return;
    }
    require APNI_TOKRI_ROOT . '/includes/partials/admin/label-printer-bar.php';
}

function admin_label_print_render_session_scripts(): void
{
    if (!admin_label_print_ui_enabled()) {
        return;
    }
    $v = admin_label_print_asset_version();
    $vQuery = $v > 0 ? '?v=' . $v : '';
    $script = static function (string $file) use ($vQuery): string {
        $url = asset_url('assets/js/' . $file);
        if ($vQuery !== '' && strpos($url, '?') === false) {
            $url .= $vQuery;
        }

        return Security::escape($url);
    };
    echo '<script defer src="' . $script('admin-label-print-ble.js') . '" ' . Security::cspNonceAttr() . '></script>';
    echo '<script defer src="' . $script('admin-label-print-native.js') . '" ' . Security::cspNonceAttr() . '></script>';
    echo '<script defer src="' . $script('admin-label-print-session.js') . '" ' . Security::cspNonceAttr() . '></script>';
}
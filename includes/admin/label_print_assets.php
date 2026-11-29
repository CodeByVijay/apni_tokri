<?php

declare(strict_types=1);

function admin_label_print_session_enabled(): bool
{
    return AdminAuth::check() && AdminDemoPerms::can('orders');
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
    if (!admin_label_print_session_enabled()) {
        return;
    }
    require APNI_TOKRI_ROOT . '/includes/partials/admin/label-printer-bar.php';
}

function admin_label_print_render_session_scripts(): void
{
    if (!admin_label_print_session_enabled()) {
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
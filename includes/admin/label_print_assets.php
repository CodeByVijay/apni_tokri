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
 * Map request path (SCRIPT_NAME or pretty REQUEST_URI) to a canonical allowed route.
 */
function admin_label_print_normalize_allowed_route(string $path): string
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    if ($path === '') {
        return '';
    }
    foreach (admin_label_print_allowed_routes() as $canonical) {
        $pretty = preg_replace('/\.php$/', '', $canonical) ?? $canonical;
        if ($path === $canonical || $path === $pretty) {
            return $canonical;
        }
    }

    return '';
}

/**
 * Normalized admin script path from SCRIPT_NAME / REQUEST_URI (handles subdirectory + pretty URLs).
 */
function admin_label_print_resolve_admin_script_route(): string
{
    $candidates = [];
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptPos = strpos($script, '/admin/');
    if ($scriptPos !== false) {
        $candidates[] = substr($script, $scriptPos);
    }
    $uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (is_string($uriPath) && $uriPath !== '') {
        $uriPath = str_replace('\\', '/', $uriPath);
        $uriPos = strpos($uriPath, '/admin/');
        if ($uriPos !== false) {
            $candidates[] = substr($uriPath, $uriPos);
        }
    }

    foreach ($candidates as $candidate) {
        $normalized = admin_label_print_normalize_allowed_route($candidate);
        if ($normalized !== '') {
            return $normalized;
        }
    }

    return '';
}

function admin_label_print_on_allowed_page(): bool
{
    return admin_label_print_resolve_admin_script_route() !== '';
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
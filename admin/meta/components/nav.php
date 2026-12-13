<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

function vt_meta_mod_icon(string $name): string
{
    $icons = [
        'layout-dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'sparkles' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/>',
        'message-square' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'megaphone' => '<path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
        'layers' => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
        'image' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
        'users' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>',
        'smartphone' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/>',
        'filter' => '<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>',
        'shopping-bag' => '<path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/>',
        'package' => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>',
        'indian-rupee' => '<path d="M6 3h12"/><path d="M6 8h12"/><path d="M6 13l8.5 8"/><path d="M6 13h3a4 4 0 0 0 0-8"/>',
        'repeat' => '<polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
        'compass' => '<circle cx="12" cy="12" r="10"/><polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"/>',
        'wand' => '<path d="M15 4V2"/><path d="M15 16v-2"/><path d="M8 9h2"/><path d="M20 9h2"/><path d="M3 21l9-9"/>',
        'trending-up' => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/>',
        'globe' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/>',
        'flask' => '<path d="M9 3h6"/><path d="M10 3v6l-5 9a2 2 0 0 0 1.7 3h10.6a2 2 0 0 0 1.7-3l-5-9V3"/>',
        'file-text' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'activity' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'database' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
        'cpu' => '<rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/>',
        'sliders' => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/>',
        'terminal' => '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>',
        'menu' => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'chevron-down' => '<polyline points="6 9 12 15 18 9"/>',
        'panel-left' => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/>',
    ];
    $body = $icons[$name] ?? '<circle cx="12" cy="12" r="8"/>';
    return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
}

/** @return list<array<string, mixed>> */
function vt_meta_mod_navigation(): array
{
    return [
        [
            'id' => 'command-center',
            'label' => 'Command Center',
            'items' => [
                ['slug' => 'overview', 'label' => 'Overview Dashboard', 'icon' => 'layout-dashboard', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?section=overview'],
                ['slug' => 'ai-action-center', 'label' => 'AI Action Center', 'icon' => 'sparkles', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=ai-action-center'],
                ['slug' => 'ask-ai', 'label' => 'Ask AI & Investigations', 'icon' => 'message-square', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=ask-ai'],
                ['slug' => 'ai-automation', 'label' => 'AI Automation & Triggers', 'icon' => 'activity', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=ai-automation'],
                ['slug' => 'ai-usage', 'label' => 'AI Usage & Costs', 'icon' => 'indian-rupee', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=ai-usage'],
            ],
        ],
        [
            'id' => 'ad-analytics',
            'label' => 'Advertisement Analytics',
            'items' => [
                ['slug' => 'campaigns', 'label' => 'Campaign Performance', 'icon' => 'megaphone', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=campaigns'],
                ['slug' => 'ad-sets', 'label' => 'Ad Set Performance', 'icon' => 'layers', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=ad-sets'],
                ['slug' => 'ads', 'label' => 'Advertisement Performance', 'icon' => 'image', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=ads'],
                ['slug' => 'audience', 'label' => 'Audience & Psychology', 'icon' => 'users', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=audience'],
                ['slug' => 'placements', 'label' => 'Platforms & Placements', 'icon' => 'smartphone', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=placements'],
            ],
        ],
        [
            'id' => 'business-intelligence',
            'label' => 'Business Intelligence',
            'items' => [
                ['slug' => 'funnel', 'label' => 'Customer Conversion Funnel', 'icon' => 'filter', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=funnel'],
                ['slug' => 'orders', 'label' => 'Attributed Orders', 'icon' => 'shopping-bag', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=orders'],
                ['slug' => 'products', 'label' => 'Product Intelligence', 'icon' => 'package', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=products'],
                ['slug' => 'profitability', 'label' => 'Marketing Profitability', 'icon' => 'indian-rupee', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=profitability'],
                ['slug' => 'retention', 'label' => 'Customer Retention', 'icon' => 'repeat', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=retention'],
                ['slug' => 'partner-acquisition', 'label' => 'Partner Acquisition', 'icon' => 'users', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=partner-acquisition'],
            ],
        ],
        [
            'id' => 'strategy-growth',
            'label' => 'Strategy & Growth',
            'items' => [
                ['slug' => 'strategy-planner', 'label' => 'AI Strategy Planner', 'icon' => 'compass', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=strategy-planner'],
                ['slug' => 'creative-intelligence', 'label' => 'Creative Intelligence', 'icon' => 'wand', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=creative-intelligence'],
                ['slug' => 'budget-forecasting', 'label' => 'Budget & Forecasting', 'icon' => 'trending-up', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=budget-forecasting'],
                ['slug' => 'market-research', 'label' => 'Market & Competitor', 'icon' => 'globe', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=market-research'],
                ['slug' => 'experiments', 'label' => 'Experiments & Learning', 'icon' => 'flask', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=experiments'],
                ['slug' => 'reports', 'label' => 'Intelligence Reports', 'icon' => 'file-text', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=reports'],
            ],
        ],
        [
            'id' => 'configuration',
            'label' => 'Configuration',
            'items' => [
                ['slug' => 'meta-connections', 'label' => 'Meta Account Connections', 'icon' => 'link', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=meta-connections'],
                ['slug' => 'pixel-capi', 'label' => 'Pixel & Conversions API', 'icon' => 'activity', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?section=pixel'],
                ['slug' => 'website-settings', 'label' => 'Website Tracking Settings', 'icon' => 'globe', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?page=website-settings'],
                ['slug' => 'catalogue-sync', 'label' => 'Product Catalogue Sync', 'icon' => 'database', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=catalogue-sync'],
                ['slug' => 'ai-providers', 'label' => 'AI Provider Management', 'icon' => 'cpu', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=ai-providers'],
                ['slug' => 'ai-settings', 'label' => 'AI & Business Settings', 'icon' => 'sliders', 'ready' => false, 'href' => url_base() . '/admin/meta/index.php?page=ai-settings'],
                ['slug' => 'diagnostics', 'label' => 'Diagnostics & Logs', 'icon' => 'terminal', 'ready' => true, 'href' => url_base() . '/admin/meta/index.php?section=status'],
            ],
        ],
    ];
}

<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @var string $activeTitle */
$descriptions = [
    'ai-action-center' => ['AI Action Center', 'Daily prioritized marketing recommendations, opportunities, and experiment tracking.', 'Available once ad analytics and AI insights are connected.'],
    'ask-ai' => ['Ask Marketing AI', 'Ask plain-English questions about your ad spend, conversion funnel, and profitability.', 'Available once ad analytics and AI insights are connected.'],
    'campaigns' => ['Campaign Performance', 'Compare campaign spend, orders, cost per order, and profitability.', 'Available once your Meta Ad Account and attribution are connected.'],
    'ad-sets' => ['Ad Set Performance', 'See which audience targeting groups deliver the best orders.', 'Available once your Meta Ad Account is connected.'],
    'ads' => ['Advertisement Performance', 'Review individual ad creatives, clicks, and order performance.', 'Available once your Meta Ad Account is connected.'],
    'audience' => ['Audience & Customer Psychology', 'Understand which age groups, devices, and times of day convert best.', 'Available once Meta audience insights are connected.'],
    'placements' => ['Platforms & Placements', 'Compare Instagram vs Facebook Feed, Reels, and Stories.', 'Available once Meta placement insights are connected.'],
    'funnel' => ['Customer Conversion Funnel', 'See where visitors drop off between landing page, cart, delivery quote, and payment.', 'Website conversion funnel tracking is coming soon.'],
    'orders' => ['Attributed Orders', 'Review website paid orders matched to your marketing campaigns.', 'Order attribution reporting is coming soon.'],
    'products' => ['Product Intelligence', 'Discover which products generate the most profitable orders from ads.', 'Available once order attribution and cost data are connected.'],
    'profitability' => ['Marketing Profitability', 'Track net sales, product cost, ad spend, gateway fees, and recorded contribution.', 'Available once attribution and profitability reporting are connected.'],
    'retention' => ['Customer Retention', 'Compare new vs repeat customers acquired from your advertisements.', 'Available once order attribution is connected.'],
    'strategy-planner' => ['AI Strategy Planner', 'Build local campaign plans, audience angles, and step-by-step Meta checklists.', 'Available once AI Provider Management is connected.'],
    'creative-intelligence' => ['Creative Intelligence', 'Get feedback on ad hooks, mobile readability, and product visibility.', 'Available once ad creatives and AI insights are connected.'],
    'budget-forecasting' => ['Budget & Forecasting', 'Track budget pacing and estimate order outcomes before scaling.', 'Available once ad spend and profitability data are connected.'],
    'market-research' => ['Market & Competitor Research', 'Review local seasonal demand and positioning opportunities.', 'Available once AI insights are connected.'],
    'experiments' => ['Experiments & Learning', 'Compare creative tests and record what works best for your store.', 'Available once attribution and AI Action Center are connected.'],
    'reports' => ['Intelligence Reports', 'Read clear weekly and monthly marketing summaries.', 'Available once ad analytics and AI insights are connected.'],
    'catalogue-sync' => ['Product Catalogue Sync', 'Keep your Meta Product Catalogue in sync with store stock and pricing.', 'Catalogue sync is coming soon.'],
];

$info = $descriptions[$activePage] ?? [$activeTitle ?? 'Marketing Intelligence', 'This section will help you manage and grow your marketing.', 'Coming soon.'];
vt_meta_mod_state_card('Coming Soon', 'neutral', $info[0], $info[1], $info[2]);

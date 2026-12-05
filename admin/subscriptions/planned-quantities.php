<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$from = isset($_GET['from']) && is_string($_GET['from']) ? $_GET['from'] : date('Y-m-d');
$to = isset($_GET['to']) && is_string($_GET['to']) ? $_GET['to'] : date('Y-m-d', strtotime('+7 days'));
$rows = Install::isSchemaReady() ? SubscriptionBasketService::preparationRequirements($from, $to) : [];

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="subscription-preparation.csv"');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, ['Product', 'Variant', 'Unit', 'Forecast packs', 'Confirmed packs', 'Confirmed kg', 'Forecast kg', 'Packs without stored weight', 'Catalogue stock', 'Reserved in range', 'Additional packs to buy']);
        foreach ($rows as $row) {
            fputcsv($out, [
                $row['product_name'],
                $row['variant_name'],
                $row['unit_label'],
                $row['forecast_qty'],
                $row['confirmed_qty'],
                (float) $row['confirmed_kg'] > 0 ? $row['confirmed_kg'] : '',
                (float) $row['forecast_kg'] > 0 ? $row['forecast_kg'] : '',
                $row['qty_without_weight'],
                $row['stock_recorded'] ? $row['stock_qty'] : '',
                $row['held_qty'],
                $row['additional_packs'] === null ? '' : $row['additional_packs'],
            ]);
        }
        fclose($out);
    }
    exit;
}

admin_layout_start(['pageTitle' => 'Preparation list', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Preparation list';
$pageDescription = 'One basket per delivery. Skipped and cancelled days are left out. Kilograms are shown only when the variant stores a weight.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<form method="get" class="flex flex-wrap gap-3 items-end mb-4">
    <div><label class="at-label">From</label><input type="date" class="at-input at-focusable" name="from" value="<?= Security::escape($from) ?>"></div>
    <div><label class="at-label">To</label><input type="date" class="at-input at-focusable" name="to" value="<?= Security::escape($to) ?>"></div>
    <button type="submit" class="at-btn at-btn--secondary at-focusable">Run</button>
    <a class="at-btn at-btn--secondary at-focusable" href="?from=<?= Security::escape($from) ?>&amp;to=<?= Security::escape($to) ?>&amp;export=csv">CSV</a>
    <button type="button" class="at-btn at-btn--secondary at-focusable" onclick="window.print()">Print</button>
</form>
<div class="at-admin-card">
    <?php if ($rows === []): ?>
        <p class="at-muted px-5 py-4">No basket lines in this range.</p>
    <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table">
                <thead>
                <tr>
                    <th>Item</th>
                    <th>Forecast packs</th>
                    <th>Confirmed packs</th>
                    <th>Weight</th>
                    <th>Stock</th>
                    <th>Reserved</th>
                    <th>Buy</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= Security::escape((string) $row['product_name'] . ' / ' . $row['variant_name']) ?><br><span class="text-xs at-muted"><?= Security::escape((string) ($row['unit_label'] ?? '')) ?></span></td>
                        <td><?= Security::escape((string) $row['forecast_qty']) ?></td>
                        <td><?= Security::escape((string) $row['confirmed_qty']) ?></td>
                        <td>
                            <?php if ((float) $row['confirmed_kg'] > 0 || (float) $row['forecast_kg'] > 0): ?>
                                <?= Security::escape(rtrim(rtrim(number_format((float) $row['confirmed_kg'], 3, '.', ''), '0'), '.')) ?> kg confirmed
                                <?php if ((float) $row['forecast_kg'] > 0): ?>
                                    · <?= Security::escape(rtrim(rtrim(number_format((float) $row['forecast_kg'], 3, '.', ''), '0'), '.')) ?> kg forecast
                                <?php endif; ?>
                            <?php else: ?>
                                Weight not stored
                            <?php endif; ?>
                            <?php if ((float) $row['qty_without_weight'] > 0 && ((float) $row['confirmed_kg'] > 0 || (float) $row['forecast_kg'] > 0)): ?>
                                <br><span class="text-xs">Some packs have no weight and are not included in the kilograms.</span>
                            <?php endif; ?>
                        </td>
                        <td><?= !empty($row['stock_recorded']) ? Security::escape((string) $row['stock_qty']) : 'Not recorded' ?></td>
                        <td><?= Security::escape((string) $row['held_qty']) ?></td>
                        <td><?= $row['additional_packs'] === null ? '—' : Security::escape((string) $row['additional_packs']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<p class="text-sm at-muted mt-3">Buy is confirmed packs still to generate, minus catalogue stock. Reserved packs are still in stock until the order is generated, so they are not subtracted again. Raw ingredient recipes are not stored on these basket lines, so they are not converted here.</p>
<?php admin_layout_end();
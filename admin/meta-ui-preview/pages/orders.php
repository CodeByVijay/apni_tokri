<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$orders = $fixtures['attributed_orders'];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('info', 'Privacy & Attribution Scope', 'Customer names and phone numbers are never displayed in this prototype. Orders are matched by anonymized session/click attribution.'); ?>

    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Attributed Website Orders</h2>
                <p class="vt-card-sub">Paid orders on Veggie Tokri matched to Meta ad clicks.</p>
            </div>
        </div>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead>
                    <tr>
                        <th>Order #</th>
                        <th>Date &amp; Time</th>
                        <th>Customer Type</th>
                        <th>Campaign</th>
                        <th>Placement</th>
                        <th>Order Value</th>
                        <th>Payment</th>
                        <th>Click-to-Order Lag</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <td><strong><?= Security::escape($o['order_no']) ?></strong></td>
                            <td><?= Security::escape($o['time']) ?></td>
                            <td><span class="vt-badge <?= $o['customer_type'] === 'New Customer' ? 'vt-badge--good' : 'vt-badge--info' ?>"><?= Security::escape($o['customer_type']) ?></span></td>
                            <td><?= Security::escape($o['campaign']) ?></td>
                            <td><?= Security::escape($o['source']) ?></td>
                            <td><strong>₹<?= number_format((int) $o['amount']) ?></strong></td>
                            <td><?= Security::escape($o['payment']) ?></td>
                            <td><?= Security::escape($o['lag']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

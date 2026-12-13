<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
$wizardSteps = [
    ['n' => 1, 'title' => 'Connect Meta Account', 'status' => 'Connected'],
    ['n' => 2, 'title' => 'Configure Pixel', 'status' => 'Connected'],
    ['n' => 3, 'title' => 'Configure Conversions API', 'status' => 'Connected'],
    ['n' => 4, 'title' => 'Verify Tracking', 'status' => 'Verified'],
    ['n' => 5, 'title' => 'Configure AI Provider', 'status' => 'Needs Review'],
    ['n' => 6, 'title' => 'Define Business Goals', 'status' => 'Pending'],
    ['n' => 7, 'title' => 'Start Marketing Analysis', 'status' => 'Ready'],
];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('info', 'Read-Only Prototype Form', 'No real Meta requests or configuration changes are permitted in this preview.'); ?>

    <section class="vt-card">
        <h2 class="vt-card-title" style="margin-bottom:10px;">Beginner-Friendly 7-Step Setup Wizard</h2>
        <div class="vt-checklist">
            <?php foreach ($wizardSteps as $ws): ?>
                <div class="vt-check-item">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <strong style="font-size:13px;"><?= (int) $ws['n'] ?>. <?= Security::escape($ws['title']) ?></strong>
                        <span class="vt-badge <?= $ws['status'] === 'Connected' || $ws['status'] === 'Verified' || $ws['status'] === 'Ready' ? 'vt-badge--good' : 'vt-badge--warn' ?>"><?= Security::escape($ws['status']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Meta Business &amp; Account IDs</h2>
                <p class="vt-card-sub">States preview: Connected · Verification Ready · Disconnected · Error · Disabled</p>
            </div>
            <span class="vt-badge vt-badge--good">Connected (Sample)</span>
        </div>
        <form data-proto-form style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;">
            <div><label class="vt-label">Business Portfolio ID</label><input type="text" class="vt-input" value="982736451092837" required></div>
            <div><label class="vt-label">Ad Account ID</label><input type="text" class="vt-input" value="act_1092837465" required></div>
            <div><label class="vt-label">Facebook Page ID</label><input type="text" class="vt-input" value="104958273645102"></div>
            <div><label class="vt-label">Instagram Account ID</label><input type="text" class="vt-input" value="178414059283746"></div>
            <div><label class="vt-label">Marketing API Read-Only Token</label><input type="password" class="vt-input" value="EAA••••••••••••••SAMPLE"></div>
            <div><label class="vt-label">API Version</label><input type="text" class="vt-input" value="v22.0"></div>
            <div><label class="vt-label">Synchronization Schedule</label><select class="vt-select"><option>Every 30 minutes</option><option>Hourly</option><option>Every 6 hours</option></select></div>
            <div style="display:flex;align-items:flex-end;gap:8px;">
                <button type="submit" class="vt-btn vt-btn--primary">Validate (Simulated)</button>
                <button type="button" class="vt-btn vt-btn--secondary" data-open-meta-manager>Test Connection</button>
            </div>
        </form>
    </section>
</div>

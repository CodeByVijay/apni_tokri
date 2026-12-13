<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

require APNI_TOKRI_ROOT . '/admin/meta/components/date_filter.php';
?>
<section class="vt-card vt-animate-in">
    <div class="vt-card-head">
        <div>
            <h2 class="vt-card-title">Strict Sequential Session Funnel</h2>
            <p class="vt-card-sub" id="vt-funnel-overall">Chronological progression within the same consented visit.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Investigate Conversion Drop (Coming Soon)</button>
    </div>
    <div class="vt-funnel-list" id="vt-funnel-bars">
        <div class="vt-card-sub">Loading funnel stages…</div>
    </div>
</section>

<section class="vt-card vt-animate-in">
    <div class="vt-card-head">
        <div>
            <h2 class="vt-card-title">Independently Observed Stage Counts</h2>
            <p class="vt-card-sub">Events observed outside the strict sequential order (e.g. quick-add). Kept separate from the sequential funnel above.</p>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead><tr><th>Stage Event</th><th>Sessions</th><th>Visitors</th></tr></thead>
            <tbody id="vt-observed-stages-body"><tr><td colspan="3">Loading…</td></tr></tbody>
        </table>
    </div>
</section>

<section class="vt-card vt-animate-in">
    <div class="vt-card-head">
        <div>
            <h2 class="vt-card-title">Delivery Quote Outcomes</h2>
            <p class="vt-card-sub">Observed progression after a delivery quote. Stopping after a quote is an observed sequence and does not prove delivery charges caused abandonment.</p>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead><tr><th>Zone</th><th>Fee</th><th>Free Delivery</th><th>Min Met</th><th>Quoted Sessions</th><th>Progressed</th><th>Paid</th></tr></thead>
            <tbody id="vt-quote-outcomes-body"><tr><td colspan="7">Loading…</td></tr></tbody>
        </table>
    </div>
</section>

<div class="vt-grid vt-grid--3">
    <section class="vt-card vt-animate-in">
        <h3 class="vt-card-title" style="margin-bottom:8px;">Delivery &amp; Serviceability Diagnostics</h3>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead><tr><th>Event</th><th>Reason</th><th>Count</th><th>Sessions</th></tr></thead>
                <tbody id="vt-diag-delivery-body"><tr><td colspan="4">Loading…</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="vt-card vt-animate-in">
        <h3 class="vt-card-title" style="margin-bottom:8px;">Checkout, Coupon, OTP &amp; Stock</h3>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead><tr><th>Event</th><th>Reason</th><th>Count</th><th>Sessions</th></tr></thead>
                <tbody id="vt-diag-checkout-body"><tr><td colspan="4">Loading…</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="vt-card vt-animate-in">
        <h3 class="vt-card-title" style="margin-bottom:8px;">Payment Diagnostics</h3>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead><tr><th>Event</th><th>Reason</th><th>Count</th><th>Sessions</th></tr></thead>
                <tbody id="vt-diag-payment-body"><tr><td colspan="4">Loading…</td></tr></tbody>
            </table>
        </div>
    </section>
</div>

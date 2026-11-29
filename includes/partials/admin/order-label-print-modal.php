<?php

declare(strict_types=1);

/** @var int $orderId */
$orderId = (int) ($orderId ?? 0);
if ($orderId <= 0) {
    return;
}
?>
<div class="at-label-print" id="at-label-print-root" hidden data-at-label-order-id="<?= (int) $orderId ?>">
    <div class="at-label-print__backdrop" data-at-label-close tabindex="-1" aria-hidden="true"></div>
    <section class="at-label-print__dialog at-card" role="dialog" aria-modal="true" aria-labelledby="at-label-print-title">
        <header class="at-label-print__head">
            <div>
                <h2 id="at-label-print-title" class="at-label-print__title">Bluetooth label printing</h2>
                <p class="at-label-print__subtitle text-sm at-muted">50×30&nbsp;mm CPCL · review queue before sending</p>
            </div>
            <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-label-close aria-label="Close">✕</button>
        </header>
        <div class="at-label-print__body">
            <div class="at-label-print__grid">
                <div class="at-label-print__panel">
                    <h3 class="at-label-print__section-title">Printer</h3>
                    <p class="text-sm at-muted mb-2" data-at-label-ble-support>Checking Web Bluetooth…</p>
                    <div class="at-label-print__conn-states" aria-live="polite">
                        <span class="at-badge" data-at-label-state>Not connected</span>
                    </div>
                    <p class="text-sm mt-2" data-at-label-device-name></p>
                    <div class="at-label-print__actions mt-3">
                        <button type="button" class="at-btn at-btn--primary at-btn--sm" data-at-label-connect>Connect printer</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-disconnect hidden>Disconnect</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-test hidden>Test print</button>
                    </div>
                    <details class="at-label-print__advanced mt-3">
                        <summary class="text-sm">BLE write channel</summary>
                        <p class="text-xs at-muted">Pick the characteristic that accepts CPCL after discovery. Preference is saved in this browser only.</p>
                        <select class="at-input at-input--sm w-full mt-2" data-at-label-char-select disabled>
                            <option value="">Connect and discover…</option>
                        </select>
                        <label class="text-xs block mt-2">DPI (after test print)
                            <input type="number" class="at-input at-input--sm w-full mt-1" data-at-label-dpi min="180" max="300" step="1" value="203">
                        </label>
                    </details>
                </div>
                <div class="at-label-print__panel">
                    <h3 class="at-label-print__section-title">Preview</h3>
                    <div class="at-label-preview" data-at-label-preview aria-label="Label preview"></div>
                </div>
            </div>
            <div class="at-label-print__panel mt-3">
                <div class="at-label-print__queue-head">
                    <h3 class="at-label-print__section-title">Print queue</h3>
                    <span class="text-sm at-muted" data-at-label-queue-summary>0 labels</span>
                </div>
                <ul class="at-label-queue" data-at-label-queue></ul>
                <div class="at-label-print__actions mt-3">
                    <button type="button" class="at-btn at-btn--primary" data-at-label-start disabled>Send to printer</button>
                    <button type="button" class="at-btn at-btn--secondary" data-at-label-cancel-queue hidden>Cancel pending</button>
                    <button type="button" class="at-btn at-btn--secondary" data-at-label-pdf>Open PDF / print sheet</button>
                </div>
            </div>
            <p class="text-xs at-muted mt-2" data-at-label-footnote>
                “Print submitted” means data was handed to the Bluetooth stack, not that the printer physically finished.
            </p>
        </div>
    </section>
</div>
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
                <p class="at-label-print__subtitle text-sm at-muted">50×30&nbsp;mm product sticker (paste in packaging window) · review queue before sending</p>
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
                    <p class="text-xs at-muted" data-at-label-device-meta></p>
                    <div class="at-alert at-alert--error text-sm mt-2 hidden" data-at-label-ble-error role="alert"></div>
                    <div class="at-label-print__actions mt-3">
                        <button type="button" class="at-btn at-btn--primary at-btn--sm" data-at-label-connect>Connect printer</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-reconnect hidden>Retry GATT</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-disconnect hidden>Disconnect</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-test hidden>Test print</button>
                    </div>
                    <details class="at-label-print__advanced mt-2">
                        <summary class="text-sm">Connection trace</summary>
                        <p class="text-xs at-muted">Includes requestDevice optionalServices, gatt.connect, getPrimaryServices / getPrimaryService(uuid), and characteristic properties.</p>
                        <div class="at-label-print__actions mt-1">
                            <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-label-ble-log-copy>Copy trace</button>
                            <span class="text-xs at-muted" data-at-label-ble-log-copy-status aria-live="polite"></span>
                        </div>
                        <pre class="at-label-ble-log text-xs mt-1" data-at-label-ble-log></pre>
                    </details>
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
                    <label class="at-label-print__option text-sm">
                        <input type="checkbox" data-at-label-show-order-number value="1">
                        Print Order Number
                    </label>
                    <p class="text-xs at-muted mt-1 mb-2" data-at-label-preview-note></p>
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
            <details class="at-label-print__panel at-label-diag mt-3" data-at-label-diag-panel open>
                <summary class="at-label-diag__summary">
                    <span class="at-label-print__section-title">Bluetooth diagnostic panel</span>
                    <span class="text-xs at-muted">Temporary · no printer connection</span>
                </summary>
                <p class="text-xs at-muted mt-2">
                    Run checks for Web Bluetooth prerequisites on this page. Does not call <code>requestDevice</code> or connect to a printer.
                </p>
                <div class="at-label-print__actions mt-2">
                    <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-diag-run>Run diagnostics</button>
                    <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-label-diag-copy disabled>Copy diagnostics</button>
                    <span class="text-xs at-muted" data-at-label-diag-copy-status aria-live="polite"></span>
                </div>
                <div class="at-admin-table-wrap mt-2">
                    <table class="at-admin-table at-admin-table--dense at-label-diag__table">
                        <thead>
                            <tr>
                                <th scope="col">Check</th>
                                <th scope="col">Value</th>
                                <th scope="col">Result</th>
                            </tr>
                        </thead>
                        <tbody data-at-label-diag-tbody>
                            <tr>
                                <td colspan="3" class="text-sm at-muted">Click <strong>Run diagnostics</strong> to populate results.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <label class="text-xs block mt-2 at-muted" for="at-label-diag-report">Full report (for support)</label>
                <textarea id="at-label-diag-report" class="at-input w-full mt-1 font-mono text-xs" rows="6" readonly
                          data-at-label-diag-report placeholder="Report appears after Run diagnostics…"></textarea>
            </details>
            <p class="text-xs at-muted mt-2" data-at-label-footnote>
                “Print submitted” means data was handed to the Bluetooth stack, not that the printer physically finished.
            </p>
        </div>
    </section>
</div>
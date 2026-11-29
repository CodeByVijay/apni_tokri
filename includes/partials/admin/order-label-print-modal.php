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
                <h2 id="at-label-print-title" class="at-label-print__title">Print product label</h2>
                <p class="at-label-print__subtitle text-sm at-muted">50×30&nbsp;mm sticker for packaging window</p>
            </div>
            <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-label-close aria-label="Close">✕</button>
        </header>
        <div class="at-label-print__body">
            <div class="at-label-print__simple">
                <div class="at-label-print__status-line" aria-live="polite">
                    <span class="at-badge" data-at-label-state>Not connected</span>
                    <span class="text-sm at-label-print__device" data-at-label-device-name></span>
                </div>
                <p class="text-sm at-alert at-alert--error hidden" data-at-label-ble-error role="alert"></p>
                <p class="text-sm at-label-print__status-msg" data-at-label-print-status></p>
                <div class="at-label-print__actions at-label-print__actions--simple">
                    <button type="button" class="at-btn at-btn--primary" data-at-label-connect>Connect printer</button>
                </div>
                <fieldset class="at-label-print__fields">
                    <legend class="at-label-print__section-title">Label details</legend>
                    <label class="at-label-print__field text-sm">
                        <span>Packed On</span>
                        <input type="date" class="at-input at-input--sm" data-at-label-packed-on required>
                    </label>
                    <label class="at-label-print__field text-sm">
                        <span>Use By</span>
                        <input type="date" class="at-input at-input--sm" data-at-label-use-by required>
                    </label>
                    <p class="text-xs at-muted" data-at-label-date-hint hidden></p>
                    <label class="at-label-print__option text-sm">
                        <input type="checkbox" data-at-label-show-order-number value="1">
                        Print Order Number
                    </label>
                </fieldset>
                <div class="at-label-preview-wrap">
                    <div class="at-label-preview" data-at-label-preview aria-label="Label preview"></div>
                    <p class="text-xs at-muted mt-1" data-at-label-preview-note></p>
                </div>
                <p class="text-sm at-muted" data-at-label-queue-summary>0 labels</p>
                <div class="at-label-print__actions at-label-print__actions--print">
                    <button type="button" class="at-btn at-btn--primary at-btn--lg" data-at-label-start disabled>Print label</button>
                    <button type="button" class="at-btn at-btn--secondary" data-at-label-pdf>PDF fallback</button>
                </div>
            </div>

            <details class="at-label-print__advanced-wrap mt-3">
                <summary class="text-sm at-label-print__advanced-toggle">Advanced diagnostics</summary>
                <div class="at-label-print__advanced-inner mt-2">
                    <p class="text-sm at-muted mb-2" data-at-label-ble-support>Checking Web Bluetooth…</p>
                    <p class="text-xs at-muted" data-at-label-device-meta></p>
                    <div class="at-label-print__actions mt-2">
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-reconnect hidden>Retry GATT</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-disconnect hidden>Disconnect</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-test hidden>Test print</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-cancel-queue hidden>Cancel pending</button>
                    </div>
                    <details class="at-label-print__advanced mt-2">
                        <summary class="text-sm">Connection trace</summary>
                        <div class="at-label-print__actions mt-1">
                            <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-label-ble-log-copy>Copy trace</button>
                            <span class="text-xs at-muted" data-at-label-ble-log-copy-status aria-live="polite"></span>
                        </div>
                        <pre class="at-label-ble-log text-xs mt-1" data-at-label-ble-log></pre>
                    </details>
                    <details class="at-label-print__advanced mt-2">
                        <summary class="text-sm">BLE write channel</summary>
                        <select class="at-input at-input--sm w-full mt-2" data-at-label-char-select disabled>
                            <option value="">Connect and discover…</option>
                        </select>
                        <label class="text-xs block mt-2">DPI
                            <input type="number" class="at-input at-input--sm w-full mt-1" data-at-label-dpi min="180" max="300" step="1" value="203">
                        </label>
                    </details>
                    <details class="at-label-print__panel at-label-diag mt-2" data-at-label-diag-panel>
                        <summary class="at-label-diag__summary">
                            <span class="text-sm font-semibold">Bluetooth diagnostic panel</span>
                        </summary>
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
                        <textarea class="at-input w-full mt-1 font-mono text-xs" rows="5" readonly
                                  data-at-label-diag-report placeholder="Report appears after Run diagnostics…"></textarea>
                    </details>
                    <ul class="at-label-queue mt-2" data-at-label-queue hidden></ul>
                </div>
            </details>
            <p class="text-xs at-muted mt-2" data-at-label-footnote>
                “Print submitted” means data was sent to Bluetooth, not that printing has finished.
            </p>
        </div>
    </section>
</div>
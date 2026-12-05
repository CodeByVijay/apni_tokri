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
            <div class="at-label-print__head-main">
                <div class="at-label-print__head-titles">
                    <h2 id="at-label-print-title" class="at-label-print__title">Print product label</h2>
                    <p class="at-label-print__subtitle text-sm at-muted">50×30&nbsp;mm sticker for packaging</p>
                </div>
                <button type="button" class="at-label-print__close at-btn at-btn--ghost at-btn--sm" data-at-label-close aria-label="Close">✕</button>
            </div>
            <div class="at-label-print__status-line" aria-live="polite">
                <span class="at-badge at-label-print__badge" data-at-label-state>Not connected</span>
                <span class="text-sm at-label-print__device" data-at-label-device-name></span>
            </div>
        </header>

        <div class="at-label-print__scroll">
            <p class="text-sm at-alert at-alert--error hidden at-label-print__ble-error" data-at-label-ble-error role="alert"></p>
            <p class="text-sm at-label-print__status-msg" data-at-label-print-status></p>

            <div class="at-label-print__layout">
                <div class="at-label-print__col at-label-print__col--config">
                    <div class="at-label-print__connect-wrap at-label-print__actions at-label-print__actions--simple">
                        <button type="button" class="at-btn at-btn--secondary" data-at-label-connect>Connect printer</button>
                    </div>

                    <fieldset class="at-label-print__fields at-label-print__card-surface">
                        <legend class="at-label-print__section-title">Label configuration</legend>
                        <label class="at-label-print__field text-sm">
                            <span>Packed On</span>
                            <input type="date" class="at-input" data-at-label-packed-on required>
                        </label>
                        <label class="at-label-print__field text-sm">
                            <span>Use By</span>
                            <input type="date" class="at-input" data-at-label-use-by required>
                        </label>
                        <p class="text-xs at-muted at-label-print__date-hint" data-at-label-date-hint hidden></p>
                        <label class="at-label-print__option text-sm">
                            <input type="checkbox" data-at-label-show-order-number value="1">
                            <span class="at-label-print__option-text">
                                <span class="at-label-print__option-label">Print Order Number</span>
                                <span class="text-xs at-muted at-label-print__option-hint">Shows the public order number on the sticker when enabled.</span>
                            </span>
                        </label>
                        <label class="at-label-print__option text-sm">
                            <input type="checkbox" data-at-label-show-customer-name value="1">
                            <span class="at-label-print__option-text">
                                <span class="at-label-print__option-label">Print Customer Name</span>
                                <span class="text-xs at-muted at-label-print__option-hint">Shows the customer name in the header when enabled and available.</span>
                            </span>
                        </label>
                    </fieldset>
                </div>

                <div class="at-label-print__col at-label-print__col--preview">
                    <div class="at-label-print__preview-panel at-label-print__card-surface">
                        <p class="at-label-print__preview-caption text-xs at-muted">50 × 30 mm • Live Preview</p>
                        <div class="at-label-preview-wrap">
                            <div class="at-label-preview" data-at-label-preview aria-label="Label preview"></div>
                        </div>
                        <p class="text-xs at-muted at-label-print__preview-note" data-at-label-preview-note></p>
                    </div>
                </div>

                <div class="at-label-print__quantity at-label-print__card-surface" aria-live="polite">
                    <span class="at-label-print__quantity-label text-xs at-muted">Print quantity</span>
                    <div class="at-label-print__qty-single" data-at-label-qty-single hidden>
                        <p class="at-label-print__qty-product text-sm" data-at-label-qty-product-name></p>
                        <div class="at-label-print__qty-stepper">
                            <button type="button" class="at-label-print__qty-btn" data-at-label-qty-dec aria-label="Decrease print quantity">−</button>
                            <input type="number" class="at-input at-label-print__qty-input" data-at-label-qty-input
                                   min="1" step="1" inputmode="numeric" pattern="[0-9]*" aria-label="Print quantity">
                            <button type="button" class="at-label-print__qty-btn" data-at-label-qty-inc aria-label="Increase print quantity">+</button>
                        </div>
                        <p class="at-label-print__qty-summary text-xs at-muted" data-at-label-qty-summary></p>
                    </div>
                    <div class="at-label-print__qty-multi" data-at-label-qty-multi hidden></div>
                    <p class="at-label-print__quantity-value text-sm" data-at-label-queue-summary hidden>0 labels</p>
                </div>
            </div>

            <details class="at-label-print__advanced-wrap">
                <summary class="text-sm at-label-print__advanced-toggle">Advanced diagnostics</summary>
                <div class="at-label-print__advanced-inner">
                    <p class="text-sm at-muted mb-2" data-at-label-ble-support>Checking Web Bluetooth…</p>
                    <p class="text-xs at-muted" data-at-label-device-meta></p>
                    <div class="at-label-print__actions mt-2">
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-reconnect hidden>Retry GATT</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-disconnect hidden>Disconnect</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-test hidden>Test print</button>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-label-cancel-queue hidden>Cancel pending</button>
                    </div>
                    <pre class="at-label-ble-log at-label-cpcl-dump text-xs mt-2" data-at-label-cpcl-dump>Label CPCL appears here after the preview loads. Test print replaces it with the diagnostic command.</pre>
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
        </div>

        <footer class="at-label-print__foot">
            <div class="at-label-print__actions at-label-print__actions--print">
                <button type="button" class="at-btn at-btn--primary at-btn--lg at-label-print__btn-print" data-at-label-start disabled>Print label</button>
                <button type="button" class="at-btn at-btn--secondary at-label-print__btn-pdf" data-at-label-pdf>PDF fallback</button>
            </div>
            <p class="text-xs at-muted at-label-print__footnote" data-at-label-footnote>
                “Print submitted” means data was sent to Bluetooth, not that printing has finished.
            </p>
        </footer>
    </section>
</div>
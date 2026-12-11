<?php

declare(strict_types=1);
?>
<div id="acr-drawer" class="hidden fixed inset-0 z-[60]" aria-hidden="true">
    <div class="absolute inset-0 bg-black/40" id="acr-drawer-backdrop"></div>
    <div class="absolute right-0 top-0 bottom-0 w-full max-w-lg bg-white shadow-xl overflow-y-auto" role="dialog" aria-labelledby="acr-drawer-title">
        <div class="p-4 border-b flex justify-between items-start gap-2">
            <div>
                <h2 id="acr-drawer-title" class="font-bold text-lg">Send recovery reminder</h2>
                <p class="text-sm at-muted m-0" id="acr-drawer-customer"></p>
            </div>
            <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" id="acr-drawer-close">Close</button>
        </div>
        <div class="p-4 space-y-4">
            <div id="acr-inline-status" class="hidden text-sm rounded-lg p-3" role="status" aria-live="polite"></div>
            <div class="text-xs space-y-1 rounded-lg bg-[var(--at-surface-2)] p-3" id="acr-recipients">
                <p class="m-0"><span class="at-muted">Email to:</span> <strong id="acr-recipient-email">—</strong></p>
                <p class="m-0"><span class="at-muted">WhatsApp:</span> <strong id="acr-recipient-mobile">—</strong></p>
            </div>
            <div class="grid sm:grid-cols-2 gap-3">
                <div>
                    <label class="at-label" for="acr-locale">Message language</label>
                    <select id="acr-locale" class="at-select at-focusable w-full">
                        <option value="en">English</option>
                        <option value="hi">Hindi</option>
                        <option value="hinglish">Hinglish</option>
                    </select>
                </div>
                <div>
                    <label class="at-label" for="acr-template">Template</label>
                    <select id="acr-template" class="at-select at-focusable w-full">
                        <option value="smart">Smart selection (recommended)</option>
                    </select>
                </div>
            </div>
            <fieldset class="space-y-2 border-0 p-0">
                <legend class="at-label font-semibold">Special coupon (optional)</legend>
                <label class="flex gap-2 text-sm"><input type="radio" name="acr-coupon-mode" value="none" checked> No coupon</label>
                <label class="flex gap-2 text-sm"><input type="radio" name="acr-coupon-mode" value="existing"> Use existing coupon</label>
                <select id="acr-coupon-existing" class="at-select at-focusable w-full" disabled>
                    <option value="">— Select coupon —</option>
                </select>
                <?php if (Permission::can('coupons.manage')): ?>
                <label class="flex gap-2 text-sm"><input type="radio" name="acr-coupon-mode" value="create"> Create exclusive coupon for this customer</label>
                <div id="acr-coupon-create" class="hidden grid sm:grid-cols-2 gap-2 pl-6 border-l-2 border-gray-200">
                    <div>
                        <label class="at-label text-xs">Discount type</label>
                        <select id="acr-discount-type" class="at-select at-focusable w-full">
                            <option value="fixed">Fixed (₹)</option>
                            <option value="percent">Percentage (%)</option>
                        </select>
                    </div>
                    <div>
                        <label class="at-label text-xs">Discount value</label>
                        <input id="acr-discount-value" class="at-input at-focusable w-full" type="number" min="1" step="0.01" value="50">
                    </div>
                    <div>
                        <label class="at-label text-xs">Minimum order (₹)</label>
                        <input id="acr-min-cart" class="at-input at-focusable w-full" type="number" min="0" step="1" placeholder="Optional">
                    </div>
                    <div>
                        <label class="at-label text-xs">Max discount (₹)</label>
                        <input id="acr-max-discount" class="at-input at-focusable w-full" type="number" min="0" step="1" placeholder="For % coupons">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="at-label text-xs">Valid until (local)</label>
                        <input id="acr-ends-at" class="at-input at-focusable w-full" type="datetime-local">
                    </div>
                </div>
                <?php endif; ?>
            </fieldset>
            <div class="at-card"><div class="at-card__body text-sm" id="acr-margin-box">
                <strong>Discount impact</strong>
                <p class="at-muted m-0 mt-1">Choose a coupon option to see estimated discount. Margin shows only when verified product costs exist.</p>
            </div></div>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="at-btn at-btn--secondary at-focusable" id="acr-refresh-preview">Update preview</button>
            </div>
            <div>
                <h3 class="font-semibold text-sm">Email preview</h3>
                <p class="text-xs at-muted" id="acr-email-subject"></p>
                <iframe id="acr-email-frame" class="w-full border rounded min-h-[200px] max-h-[320px] bg-white" title="Email preview"></iframe>
            </div>
            <div>
                <h3 class="font-semibold text-sm">WhatsApp preview</h3>
                <pre id="acr-wa-preview" class="text-xs bg-gray-50 p-3 rounded whitespace-pre-wrap max-h-40 overflow-auto"></pre>
                <p class="text-xs at-muted">Opening WhatsApp only prepares a message — it does not confirm delivery.</p>
            </div>
            <div>
                <h3 class="font-semibold text-sm">Reminder history</h3>
                <p class="text-xs at-muted m-0 mb-1" id="acr-recovery-stats"></p>
                <ul id="acr-history" class="text-xs list-none pl-0 space-y-2 at-muted"></ul>
            </div>
            <div class="flex flex-col sm:flex-row gap-2 pt-2 border-t">
                <button type="button" class="at-btn at-btn--primary at-focusable flex-1" id="acr-send-email">Send email</button>
                <button type="button" class="at-btn at-btn--secondary at-focusable flex-1" id="acr-send-whatsapp">Open WhatsApp</button>
            </div>
            <button type="button" class="hidden at-btn at-btn--ghost at-btn--sm at-focusable w-full" id="acr-wa-confirm">Mark WhatsApp sent</button>
        </div>
    </div>
</div>
<input type="hidden" id="acr-drawer-customer-id" value="">
<input type="hidden" id="acr-drawer-cart-id" value="">
<input type="hidden" id="acr-drawer-order-id" value="">
<input type="hidden" id="acr-drawer-recovery-kind" value="merchandise_cart">
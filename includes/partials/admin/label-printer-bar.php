<?php

declare(strict_types=1);

/**
 * Persistent admin label-printer status (Web Bluetooth session).
 * Rendered directly below the admin topbar (inside .at-admin-main) so it follows the sidebar width.
 * Only on /admin/orders/view.php and /admin/invoices/view.php (see admin_label_print_ui_enabled()).
 * Scripts: admin_label_print_render_session_scripts() in layout footer.
 * Hooks used by admin-label-print-session.js: data-at-session-* attributes + #at-admin-printer-bar.
 */
?>
<aside
    id="at-admin-printer-bar"
    class="at-admin-printer-bar"
    hidden
    data-at-admin-printer-bar
    data-at-printer-state="disconnected"
    aria-label="Label printer connection"
>
    <div class="at-admin-printer-bar__card">
        <span class="at-admin-printer-bar__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M7 8V4h10v4"/><rect x="3" y="8" width="18" height="9" rx="2"/><path d="M7 14h10v6H7z"/><path d="M17 11.5h.01"/></svg>
        </span>
        <span class="at-admin-printer-bar__title">Label Printer</span>
        <span class="at-admin-printer-bar__device" data-at-session-device></span>
        <span class="at-admin-printer-bar__status" aria-live="polite">
            <span class="at-admin-printer-bar__dot" aria-hidden="true"></span>
            <span class="at-admin-printer-bar__badge" data-at-session-state>Disconnected</span>
        </span>
        <div class="at-admin-printer-bar__actions">
            <button type="button" class="at-btn at-btn--primary at-btn--sm" data-at-session-connect>Connect printer</button>
            <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-session-reconnect hidden>Reconnect</button>
            <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-session-disconnect hidden>Disconnect</button>
        </div>
        <details class="at-admin-printer-bar__diag">
            <summary class="text-xs">
                <span>Reconnect details</span>
                <svg class="at-admin-printer-bar__chev" viewBox="0 0 20 20" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
            </summary>
            <p class="at-admin-printer-bar__error text-xs" data-at-session-error hidden role="alert"></p>
            <pre class="text-xs at-admin-printer-bar__diag-pre" data-at-session-diag>(no reconnect attempts yet)</pre>
        </details>
    </div>
</aside>

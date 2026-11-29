<?php

declare(strict_types=1);

/**
 * Persistent admin label-printer status (Web Bluetooth session).
 * Scripts: admin_label_print_render_session_scripts() in layout footer.
 */
?>
<aside
    id="at-admin-printer-bar"
    class="at-admin-printer-bar"
    hidden
    data-at-admin-printer-bar
    aria-label="Label printer connection"
>
    <div class="at-admin-printer-bar__inner">
        <span class="at-admin-printer-bar__title">Label printer</span>
        <span class="at-admin-printer-bar__device" data-at-session-device></span>
        <span class="at-badge at-admin-printer-bar__badge" data-at-session-state>Not connected</span>
        <p class="at-admin-printer-bar__error text-xs" data-at-session-error hidden role="alert"></p>
        <div class="at-admin-printer-bar__actions">
            <button type="button" class="at-btn at-btn--primary at-btn--sm" data-at-session-connect>Connect printer</button>
            <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-session-reconnect hidden>Reconnect</button>
            <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-session-disconnect hidden>Disconnect</button>
        </div>
    </div>
    <details class="at-admin-printer-bar__diag">
        <summary class="text-xs">Reconnect details</summary>
        <pre class="text-xs at-admin-printer-bar__diag-pre" data-at-session-diag>(no reconnect attempts yet)</pre>
    </details>
</aside>
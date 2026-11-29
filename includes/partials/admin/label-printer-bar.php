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
        <span class="at-admin-printer-bar__title text-sm">Label printer</span>
        <span class="text-sm at-admin-printer-bar__device" data-at-session-device></span>
        <span class="at-badge at-admin-printer-bar__badge" data-at-session-state>Not connected</span>
        <div class="at-admin-printer-bar__actions">
            <button type="button" class="at-btn at-btn--primary at-btn--sm" data-at-session-connect>Connect printer</button>
            <button type="button" class="at-btn at-btn--secondary at-btn--sm" data-at-session-reconnect hidden>Reconnect</button>
            <button type="button" class="at-btn at-btn--ghost at-btn--sm" data-at-session-disconnect hidden>Disconnect</button>
        </div>
    </div>
</aside>
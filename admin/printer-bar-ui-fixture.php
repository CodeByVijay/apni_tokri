<?php

declare(strict_types=1);

/**
 * Local UI fixture: real admin layout + label printer bar (loopback only, no printing).
 * ?state=connected|disconnected|reconnecting|failed  &name=...
 */
$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit('Not found');
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
$_SESSION['admin_user_id'] = 1;
$_SESSION['admin_user_email'] = 'admin@apnitokri.local';
$_SESSION['admin_user_name'] = 'Super Admin';
Permission::clearCache();

$state = (string) ($_GET['state'] ?? 'connected');
$useLiveSession = isset($_GET['session']);
ob_start();
layout_admin_start(['pageTitle' => 'Order #VT-20481', 'activeAdminNav' => 'orders']);
$html = (string) ob_get_clean();
ob_start();
require APNI_TOKRI_ROOT . '/includes/partials/admin/label-printer-bar.php';
$bar = (string) ob_get_clean();
echo str_replace('</header>', '</header>' . $bar, $html);
?>
<nav class="text-sm at-muted mb-2" aria-label="Breadcrumb">Orders / VT-20481</nav>
<div class="at-card p-4"><strong>Order details</strong><p class="text-sm at-muted">Fixture content below the printer bar.</p></div>
<script <?= Security::cspNonceAttr() ?>>
(function () {
    var state = <?= json_encode($state) ?>;
    function apply(s) {
        if (typeof s === 'string') state = s;
        var bar = document.getElementById('at-admin-printer-bar');
        if (!bar) return;
        bar.hidden = false;
        var q = function (s) { return bar.querySelector(s); };
        var badge = q('[data-at-session-state]'), dev = q('[data-at-session-device]');
        var c = q('[data-at-session-connect]'), r = q('[data-at-session-reconnect]'), d = q('[data-at-session-disconnect]');
        var err = q('[data-at-session-error]');
        dev.textContent = 'Seznik 2in1 Printer-1';
        bar.setAttribute('data-at-printer-state', state);
        var map = {
            connected: ['Connected', 0, 0, 1, false],
            disconnected: ['Disconnected', 1, 1, 0, false],
            reconnecting: ['Reconnecting…', 1, 1, 0, true],
            failed: ['Connection failed', 1, 1, 0, false]
        }[state];
        badge.textContent = map[0];
        c.hidden = !map[1]; r.hidden = !map[2]; d.hidden = !map[3];
        c.disabled = r.disabled = d.disabled = map[4];
        err.hidden = true;
        if (state === 'failed') { err.hidden = false; err.textContent = 'GATT connection failed. Turn the printer on and retry.'; }
    }
    window.__setState = apply;
    <?php if (!$useLiveSession): ?>
    window.addEventListener('load', function () { setTimeout(apply, 100); });
    <?php endif; ?>
})();
</script>
<?php
$savedScriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
$_SERVER['SCRIPT_NAME'] = '/admin/orders/view.php';
layout_admin_end();
$_SERVER['SCRIPT_NAME'] = $savedScriptName;

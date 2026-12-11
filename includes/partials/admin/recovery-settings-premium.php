<?php
declare(strict_types=1);
/**
 * Premium Cart Recovery Settings UI.
 * Expects: $rc (adminFormState), $tplCounts, $base, $useDb, $errors.
 */
$rcEnabled   = !empty($rc['recovery_enabled']);
$chEmail     = !empty($rc['recovery_channel_email']);
$chWhatsapp  = !empty($rc['recovery_channel_whatsapp']);
$smartRot    = !empty($rc['recovery_smart_rotation']);
$inactMin    = (int) ($rc['recovery_inactivity_minutes'] ?? 60);
$minMerch    = (string) ($rc['recovery_min_merchandise_inr'] ?? '0');
$cdEmail     = (int) ($rc['recovery_cooldown_email_hours'] ?? 24);
$cdWhatsapp  = (int) ($rc['recovery_cooldown_whatsapp_hours'] ?? 24);
$combFreq    = (int) ($rc['recovery_combined_frequency_hours'] ?? 0);
$maxRemind   = (int) ($rc['recovery_max_reminders'] ?? 3);
$attrDays    = (int) ($rc['recovery_attribution_days'] ?? 7);
$histDays    = (int) ($rc['recovery_history_retention_days'] ?? 365);
$emailTpls   = (int) ($tplCounts['email'] ?? 0);
$waTpls      = (int) ($tplCounts['whatsapp'] ?? 0);
?>
<div class="rcx-form" id="rcx-form" data-unsaved="0">
<input type="hidden" name="recovery_default_locale" value="<?= Security::escape($rc['recovery_default_locale'] ?? 'en') ?>">

<!-- ═══════ HEADER ═══════ -->
<div id="cart-recovery" class="at-card rcx-header-card" style="margin-top:1.5rem;">
<div class="at-card__body">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="flex items-start gap-3">
            <div class="rcx-icon-circle rcx-icon-circle--lg" style="background:var(--at-green-50);color:var(--at-green-700)">
                <?= at_icon('cart', 'w-6 h-6') ?>
            </div>
            <div>
                <h2 class="text-lg font-extrabold m-0">Cart Recovery</h2>
                <p class="text-sm at-muted mt-0.5">Turn unfinished shopping into successful orders.</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <span class="rcx-status-pill <?= $rcEnabled ? 'rcx-status-pill--on' : 'rcx-status-pill--off' ?>" id="rcx-status-pill">
                <?= $rcEnabled ? 'Enabled' : 'Disabled' ?>
            </span>
        </div>
    </div>
    <p class="text-sm mt-3" style="color:var(--at-ink)">Remind customers to complete their unfinished shopping using personalised WhatsApp messages and emails.</p>
    <div class="flex flex-wrap items-center gap-2 mt-3">
        <label class="rcx-toggle" id="rcx-master-toggle">
            <input type="checkbox" name="recovery_enabled" value="1" <?= $rcEnabled ? 'checked' : '' ?> class="rcx-toggle__input">
            <span class="rcx-toggle__track"><span class="rcx-toggle__thumb"></span></span>
            <span class="rcx-toggle__label text-sm font-semibold">Enable Cart Recovery</span>
        </label>
    </div>
    <div class="flex flex-wrap gap-2 mt-3">
        <a href="<?= Security::escape($base) ?>/admin/marketing/abandoned-carts/index.php" class="at-btn at-btn--secondary at-btn--sm at-focusable">
            <?= at_icon('basket', 'w-4 h-4') ?> Open Abandoned Carts
        </a>
        <a href="<?= Security::escape($base) ?>/admin/marketing/abandoned-carts/templates.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">
            <?= at_icon('file', 'w-4 h-4') ?> Manage Message Templates
        </a>
    </div>
    <div class="rcx-info-note mt-3">
        <?= at_icon('info', 'w-4 h-4 flex-shrink-0') ?>
        <span>Reminders are sent manually by you. Nothing is sent automatically.</span>
    </div>
</div>
</div>

<!-- ═══════ TWO-COLUMN LAYOUT ═══════ -->
<div class="rcx-grid" style="margin-top:1rem;">
<div class="rcx-main space-y-4">

<!-- ── Customer Selection ── -->
<div class="at-card"><div class="at-card__body space-y-4">
    <div class="flex items-center gap-2">
        <?= at_icon('users', 'w-5 h-5 at-muted') ?>
        <h3 class="font-bold m-0">Customer Selection</h3>
    </div>

    <div>
        <label class="at-label">When should a cart appear in the recovery list?</label>
        <div class="rcx-presets" data-target="recovery_inactivity_minutes">
            <button type="button" class="rcx-preset" data-val="30">30 min</button>
            <button type="button" class="rcx-preset" data-val="60">1 hour</button>
            <button type="button" class="rcx-preset" data-val="120">2 hours</button>
            <button type="button" class="rcx-preset" data-val="1440">24 hours</button>
            <button type="button" class="rcx-preset" data-val="custom">Custom</button>
        </div>
        <input class="at-input at-focusable w-40 mt-2" type="number" min="1" max="10080" name="recovery_inactivity_minutes" id="recovery_inactivity_minutes" value="<?= $inactMin ?>">
        <p class="text-xs at-muted mt-1">Customers who leave items in their cart without shopping activity for this period will appear in your recovery list, if eligible.</p>
        <?php if (isset($errors['recovery_inactivity_minutes'])): ?>
            <p class="at-field-error"><?= Security::escape($errors['recovery_inactivity_minutes']) ?></p>
        <?php endif; ?>
    </div>

    <div>
        <label class="at-label">Minimum cart value</label>
        <div class="rcx-presets" data-target="recovery_min_merchandise_inr">
            <button type="button" class="rcx-preset" data-val="0">All carts</button>
            <button type="button" class="rcx-preset" data-val="100">₹100+</button>
            <button type="button" class="rcx-preset" data-val="200">₹200+</button>
            <button type="button" class="rcx-preset" data-val="500">₹500+</button>
            <button type="button" class="rcx-preset" data-val="custom">Custom</button>
        </div>
        <div class="flex items-center gap-1 mt-2">
            <span class="text-sm font-semibold">₹</span>
            <input class="at-input at-focusable w-32" type="number" min="0" step="1" name="recovery_min_merchandise_inr" id="recovery_min_merchandise_inr" value="<?= Security::escape($minMerch) ?>">
        </div>
        <p class="text-xs at-muted mt-1">Only carts with merchandise above this value are eligible for recovery. Delivery charges are excluded. This does not change checkout minimum order requirements.</p>
        <?php if (isset($errors['recovery_min_merchandise_inr'])): ?>
            <p class="at-field-error"><?= Security::escape($errors['recovery_min_merchandise_inr']) ?></p>
        <?php endif; ?>
    </div>
</div></div>

<!-- ── WhatsApp Channel ── -->
<div class="at-card"><div class="at-card__body space-y-4">
    <div class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-2">
            <span style="color:#25D366"><?= at_social_icon('whatsapp', 'w-5 h-5') ?></span>
            <h3 class="font-bold m-0">WhatsApp</h3>
        </div>
        <label class="rcx-toggle rcx-toggle--sm">
            <input type="checkbox" name="recovery_channel_whatsapp" value="1" <?= $chWhatsapp ? 'checked' : '' ?> class="rcx-toggle__input" id="rcx-ch-wa">
            <span class="rcx-toggle__track"><span class="rcx-toggle__thumb"></span></span>
        </label>
    </div>
    <p class="text-sm at-muted">Opens WhatsApp with a prepared message. You review it and press Send.</p>
    <div class="rcx-channel-detail" data-channel="whatsapp">
        <p class="text-xs at-muted"><?= $waTpls ?> message design<?= $waTpls !== 1 ? 's' : '' ?> available across English, Hindi and Hinglish.</p>
        <div class="mt-3">
            <label class="at-label">Wait before sending another WhatsApp reminder</label>
            <div class="rcx-presets" data-target="recovery_cooldown_whatsapp_hours">
                <button type="button" class="rcx-preset" data-val="12">12 hours</button>
                <button type="button" class="rcx-preset" data-val="24">24 hours</button>
                <button type="button" class="rcx-preset" data-val="48">48 hours</button>
                <button type="button" class="rcx-preset" data-val="72">3 days</button>
                <button type="button" class="rcx-preset" data-val="custom">Custom</button>
            </div>
            <div class="flex items-center gap-1 mt-2">
                <input class="at-input at-focusable w-24" type="number" min="0" name="recovery_cooldown_whatsapp_hours" id="recovery_cooldown_whatsapp_hours" value="<?= $cdWhatsapp ?>">
                <span class="text-sm at-muted">hours</span>
            </div>
        </div>
    </div>
</div></div>

<!-- ── Email Channel ── -->
<div class="at-card"><div class="at-card__body space-y-4">
    <div class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-2">
            <span style="color:var(--at-green-700)"><?= at_icon('mail', 'w-5 h-5') ?></span>
            <h3 class="font-bold m-0">Email</h3>
        </div>
        <label class="rcx-toggle rcx-toggle--sm">
            <input type="checkbox" name="recovery_channel_email" value="1" <?= $chEmail ? 'checked' : '' ?> class="rcx-toggle__input" id="rcx-ch-email">
            <span class="rcx-toggle__track"><span class="rcx-toggle__thumb"></span></span>
        </label>
    </div>
    <p class="text-sm at-muted">Send personalised emails with product photos, cart details and optional exclusive discounts directly from your admin panel.</p>
    <div class="rcx-channel-detail" data-channel="email">
        <p class="text-xs at-muted"><?= $emailTpls ?> premium email design<?= $emailTpls !== 1 ? 's' : '' ?> available across English, Hindi and Hinglish.</p>
        <div class="mt-3">
            <label class="at-label">Wait before sending another email reminder</label>
            <div class="rcx-presets" data-target="recovery_cooldown_email_hours">
                <button type="button" class="rcx-preset" data-val="12">12 hours</button>
                <button type="button" class="rcx-preset" data-val="24">24 hours</button>
                <button type="button" class="rcx-preset" data-val="48">48 hours</button>
                <button type="button" class="rcx-preset" data-val="72">3 days</button>
                <button type="button" class="rcx-preset" data-val="custom">Custom</button>
            </div>
            <div class="flex items-center gap-1 mt-2">
                <input class="at-input at-focusable w-24" type="number" min="0" name="recovery_cooldown_email_hours" id="recovery_cooldown_email_hours" value="<?= $cdEmail ?>">
                <span class="text-sm at-muted">hours</span>
            </div>
        </div>
    </div>
    <div class="rcx-info-note">
        <?= at_icon('shield', 'w-4 h-4 flex-shrink-0') ?>
        <span>Only customers who have agreed to receive marketing messages can be contacted.</span>
    </div>
</div></div>

<!-- ── Reminder Limits ── -->
<div class="at-card"><div class="at-card__body space-y-4">
    <div class="flex items-center gap-2">
        <?= at_icon('repeat', 'w-5 h-5 at-muted') ?>
        <div>
            <h3 class="font-bold m-0">Reminder Limits</h3>
            <p class="text-xs at-muted mt-0.5">Stay helpful without sending too many messages.</p>
        </div>
    </div>

    <div>
        <label class="at-label">Maximum reminders for the same unfinished shopping</label>
        <div class="rcx-presets" data-target="recovery_max_reminders">
            <button type="button" class="rcx-preset" data-val="1">1</button>
            <button type="button" class="rcx-preset" data-val="2">2</button>
            <button type="button" class="rcx-preset" data-val="3">3</button>
            <button type="button" class="rcx-preset" data-val="5">5</button>
            <button type="button" class="rcx-preset" data-val="custom">Custom</button>
        </div>
        <input class="at-input at-focusable w-24 mt-2" type="number" min="1" name="recovery_max_reminders" id="recovery_max_reminders" value="<?= $maxRemind ?>">
    </div>

    <div>
        <label class="at-label">Using WhatsApp and Email together</label>
        <div class="space-y-2 mt-1">
            <label class="rcx-radio-card <?= $combFreq === 0 ? 'rcx-radio-card--active' : '' ?>">
                <input type="radio" name="rcx_combined_mode" value="allow" <?= $combFreq === 0 ? 'checked' : '' ?> class="rcx-radio-card__input">
                <div>
                    <span class="font-semibold text-sm">Allow both channels</span>
                    <span class="text-xs at-muted block mt-0.5">Send an email and a WhatsApp reminder without an additional waiting period.</span>
                </div>
            </label>
            <label class="rcx-radio-card <?= $combFreq > 0 ? 'rcx-radio-card--active' : '' ?>">
                <input type="radio" name="rcx_combined_mode" value="gap" <?= $combFreq > 0 ? 'checked' : '' ?> class="rcx-radio-card__input">
                <div>
                    <span class="font-semibold text-sm">Keep a gap between messages</span>
                    <span class="text-xs at-muted block mt-0.5">Wait before contacting the customer through another channel.</span>
                </div>
            </label>
        </div>
        <div class="mt-2 <?= $combFreq > 0 ? '' : 'hidden' ?>" id="rcx-combined-gap-row">
            <div class="rcx-presets" data-target="recovery_combined_frequency_hours">
                <button type="button" class="rcx-preset" data-val="6">6 hours</button>
                <button type="button" class="rcx-preset" data-val="12">12 hours</button>
                <button type="button" class="rcx-preset" data-val="24">24 hours</button>
                <button type="button" class="rcx-preset" data-val="custom">Custom</button>
            </div>
            <div class="flex items-center gap-1 mt-2">
                <input class="at-input at-focusable w-24" type="number" min="0" name="recovery_combined_frequency_hours" id="recovery_combined_frequency_hours" value="<?= $combFreq ?>">
                <span class="text-sm at-muted">hours</span>
            </div>
        </div>
        <p class="text-xs at-muted mt-1">Individual channel waiting periods, total reminder limits and consent rules still apply.</p>
    </div>
</div></div>

<!-- ── Message Personalization ── -->
<div class="at-card"><div class="at-card__body space-y-4">
    <div class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-2">
            <?= at_icon('sparkle', 'w-5 h-5 at-muted') ?>
            <h3 class="font-bold m-0">Message Personalisation</h3>
        </div>
        <label class="rcx-toggle rcx-toggle--sm">
            <input type="checkbox" name="recovery_smart_rotation" value="1" <?= $smartRot ? 'checked' : '' ?> class="rcx-toggle__input" id="rcx-smart-rot">
            <span class="rcx-toggle__track"><span class="rcx-toggle__thumb"></span></span>
        </label>
    </div>
    <p class="text-sm at-muted">Automatically choose suitable message designs and avoid repeating the same content unnecessarily.</p>
    <div class="rcx-themes-grid">
        <?php
        $themes = [
            ['friendly_reminder', 'Friendly reminder', 'chat'],
            ['busy_weeknight', 'Time-saving', 'clock'],
            ['family_convenience', 'Family convenience', 'home'],
            ['smart_savings', 'Smart savings', 'tag'],
            ['exclusive_coupon', 'Exclusive coupon', 'percent'],
            ['meal_inspiration', 'Meal inspiration', 'leaf'],
        ];
        foreach ($themes as [$slug, $label, $icon]): ?>
        <div class="rcx-theme-tile">
            <span class="rcx-theme-tile__icon"><?= at_icon($icon, 'w-4 h-4') ?></span>
            <span class="rcx-theme-tile__label"><?= Security::escape($label) ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <p class="text-xs at-muted">Savings and coupon messages are selected only when relevant and valid.</p>
    <a href="<?= Security::escape($base) ?>/admin/marketing/abandoned-carts/templates.php" class="text-xs font-semibold underline at-focusable">Manage Message Templates →</a>
</div></div>

<!-- ── Advanced Settings ── -->
<details class="at-card rcx-advanced" id="rcx-advanced">
    <summary class="at-card__body flex items-center gap-2 cursor-pointer select-none" style="padding-block:.85rem">
        <?= at_icon('settings', 'w-4 h-4 at-muted') ?>
        <span class="font-bold text-sm">Advanced Settings</span>
        <span class="rcx-chevron ml-auto"><?= at_icon('chevron-down', 'w-4 h-4') ?></span>
    </summary>
    <div class="at-card__body space-y-4" style="padding-top:0">
        <div>
            <label class="at-label">Track purchases after a reminder</label>
            <div class="rcx-presets" data-target="recovery_attribution_days">
                <button type="button" class="rcx-preset" data-val="3">3 days</button>
                <button type="button" class="rcx-preset" data-val="7">7 days</button>
                <button type="button" class="rcx-preset" data-val="15">15 days</button>
                <button type="button" class="rcx-preset" data-val="30">30 days</button>
                <button type="button" class="rcx-preset" data-val="custom">Custom</button>
            </div>
            <div class="flex items-center gap-1 mt-2">
                <input class="at-input at-focusable w-24" type="number" min="1" name="recovery_attribution_days" id="recovery_attribution_days" value="<?= $attrDays ?>">
                <span class="text-sm at-muted">days</span>
            </div>
            <p class="text-xs at-muted mt-1">Matching paid orders during this period may be counted as recovered sales. This is an estimate.</p>
        </div>
        <div>
            <label class="at-label">Preferred reminder history duration</label>
            <div class="rcx-presets" data-target="recovery_history_retention_days">
                <button type="button" class="rcx-preset" data-val="180">6 months</button>
                <button type="button" class="rcx-preset" data-val="365">1 year</button>
                <button type="button" class="rcx-preset" data-val="730">2 years</button>
                <button type="button" class="rcx-preset" data-val="custom">Custom</button>
            </div>
            <div class="flex items-center gap-1 mt-2">
                <input class="at-input at-focusable w-24" type="number" min="30" name="recovery_history_retention_days" id="recovery_history_retention_days" value="<?= $histDays ?>">
                <span class="text-sm at-muted">days</span>
            </div>
            <p class="text-xs at-muted mt-1">Reminder history is not automatically deleted in the current version.</p>
        </div>
    </div>
</details>

<!-- ── Save Bar ── -->
<div class="rcx-save-bar" id="rcx-save-bar">
    <div class="flex flex-wrap items-center gap-2">
        <button type="submit" class="at-btn at-btn--primary at-focusable" id="rcx-save-btn"<?= $useDb ? '' : ' disabled' ?>>Save Recovery Settings</button>
        <button type="button" class="at-btn at-btn--ghost at-btn--sm at-focusable" id="rcx-reset-btn">Restore Recommended Settings</button>
        <span class="text-xs at-muted hidden" id="rcx-unsaved-label">● Unsaved changes</span>
    </div>
</div>

</div><!-- /.rcx-main -->

<!-- ── SIDEBAR ── -->
<aside class="rcx-sidebar">
<div class="rcx-sidebar-inner">

<!-- Live Recovery Plan -->
<div class="at-card rcx-plan-card" id="rcx-plan-card">
<div class="at-card__body">
    <div class="flex items-center gap-2 mb-3">
        <?= at_icon('receipt', 'w-5 h-5') ?>
        <h3 class="font-bold m-0 text-sm">Your Recovery Plan</h3>
    </div>
    <ul class="rcx-plan-list text-xs space-y-1.5" id="rcx-plan-list">
        <!-- filled by JS -->
    </ul>
    <p class="text-xs at-muted mt-3 hidden" id="rcx-plan-unsaved">These settings have not been saved yet.</p>
</div>
</div>

<!-- Template shortcut -->
<div class="at-card">
<div class="at-card__body text-center">
    <p class="text-sm font-semibold"><?= $emailTpls + $waTpls ?> message templates</p>
    <p class="text-xs at-muted mt-1"><?= $emailTpls ?> email · <?= $waTpls ?> WhatsApp</p>
    <a href="<?= Security::escape($base) ?>/admin/marketing/abandoned-carts/templates.php" class="at-btn at-btn--secondary at-btn--sm at-focusable mt-2 at-btn--block">
        <?= at_icon('file', 'w-4 h-4') ?> View Templates
    </a>
</div>
</div>

</div><!-- /.rcx-sidebar-inner -->
</aside>
</div><!-- /.rcx-grid -->
</div><!-- /.rcx-form -->

<!-- ═══════ SCOPED CSS ═══════ -->
<style>
/* --- Layout --- */
.rcx-grid { display:grid; gap:1rem; }
@media(min-width:1024px){ .rcx-grid { grid-template-columns:1fr 320px; } }

/* --- Toggle switch --- */
.rcx-toggle { display:inline-flex; align-items:center; gap:.5rem; cursor:pointer; user-select:none; }
.rcx-toggle__input { position:absolute; opacity:0; width:0; height:0; }
.rcx-toggle__track {
    position:relative; width:40px; height:22px; background:var(--at-grey-200,#d1d5db);
    border-radius:999px; transition:background .2s;
}
.rcx-toggle__thumb {
    position:absolute; top:2px; left:2px; width:18px; height:18px;
    background:#fff; border-radius:50%; box-shadow:0 1px 3px rgba(0,0,0,.18);
    transition:transform .2s;
}
.rcx-toggle__input:checked + .rcx-toggle__track { background:var(--at-green-600,#16a34a); }
.rcx-toggle__input:checked + .rcx-toggle__track .rcx-toggle__thumb { transform:translateX(18px); }
.rcx-toggle__input:focus-visible + .rcx-toggle__track { outline:2px solid var(--at-green-500,#22c55e); outline-offset:2px; }
.rcx-toggle--sm .rcx-toggle__track { width:34px; height:18px; }
.rcx-toggle--sm .rcx-toggle__thumb { width:14px; height:14px; }
.rcx-toggle--sm .rcx-toggle__input:checked + .rcx-toggle__track .rcx-toggle__thumb { transform:translateX(16px); }

/* --- Status pill --- */
.rcx-status-pill { display:inline-flex; align-items:center; gap:.35rem; font-size:.75rem; font-weight:600; padding:.2rem .65rem; border-radius:999px; }
.rcx-status-pill--on { background:var(--at-green-50,#f0fdf4); color:var(--at-green-700,#15803d); }
.rcx-status-pill--on::before { content:''; display:inline-block; width:7px; height:7px; border-radius:50%; background:var(--at-green-500,#22c55e); }
.rcx-status-pill--off { background:var(--at-grey-50,#f9fafb); color:var(--at-grey-500,#6b7280); }
.rcx-status-pill--off::before { content:''; display:inline-block; width:7px; height:7px; border-radius:50%; background:var(--at-grey-400,#9ca3af); }

/* --- Icon circles --- */
.rcx-icon-circle { display:flex; align-items:center; justify-content:center; border-radius:12px; flex-shrink:0; }
.rcx-icon-circle--lg { width:44px; height:44px; }

/* --- Preset buttons --- */
.rcx-presets { display:flex; flex-wrap:wrap; gap:.35rem; margin-top:.35rem; }
.rcx-preset {
    font-size:.75rem; font-weight:500; padding:.3rem .65rem; border-radius:6px;
    border:1px solid var(--at-line,#e5e7eb); background:var(--at-surface,#fff);
    color:var(--at-ink); cursor:pointer; transition:all .15s; white-space:nowrap;
}
.rcx-preset:hover { border-color:var(--at-green-300,#86efac); background:var(--at-green-50,#f0fdf4); }
.rcx-preset.is-active { border-color:var(--at-green-500,#22c55e); background:var(--at-green-50,#f0fdf4); color:var(--at-green-700,#15803d); font-weight:600; }

/* --- Radio cards --- */
.rcx-radio-card {
    display:flex; align-items:flex-start; gap:.6rem; padding:.65rem .85rem;
    border:1px solid var(--at-line,#e5e7eb); border-radius:8px; cursor:pointer;
    transition:border-color .15s, background .15s;
}
.rcx-radio-card:hover { border-color:var(--at-green-300,#86efac); }
.rcx-radio-card--active { border-color:var(--at-green-500,#22c55e); background:var(--at-green-50,#f0fdf4); }
.rcx-radio-card__input { margin-top:3px; accent-color:var(--at-green-600,#16a34a); }

/* --- Info note --- */
.rcx-info-note {
    display:flex; align-items:flex-start; gap:.5rem; padding:.6rem .75rem;
    background:var(--at-blue-50,#eff6ff); border-radius:8px;
    color:var(--at-blue-700,#1d4ed8); font-size:.8125rem;
}

/* --- Theme tiles --- */
.rcx-themes-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:.5rem; }
@media(max-width:639px){ .rcx-themes-grid { grid-template-columns:repeat(2,1fr); } }
.rcx-theme-tile {
    display:flex; align-items:center; gap:.45rem; padding:.5rem .65rem;
    border:1px solid var(--at-line,#e5e7eb); border-radius:8px; font-size:.75rem;
    font-weight:500; color:var(--at-ink); background:var(--at-surface);
}
.rcx-theme-tile__icon { color:var(--at-green-600,#16a34a); flex-shrink:0; }

/* --- Advanced chevron --- */
.rcx-advanced[open] .rcx-chevron { transform:rotate(180deg); }
.rcx-chevron { transition:transform .2s; }

/* --- Plan card --- */
.rcx-plan-list li { display:flex; align-items:flex-start; gap:.4rem; line-height:1.45; }
.rcx-plan-list li::before { content:'•'; color:var(--at-green-500,#22c55e); font-weight:700; flex-shrink:0; margin-top:-1px; }
.rcx-plan-list li.is-disabled { color:var(--at-grey-400,#9ca3af); }
.rcx-plan-list li.is-disabled::before { color:var(--at-grey-300,#d1d5db); }

/* --- Save bar --- */
.rcx-save-bar { padding:.75rem 0; }

/* --- Sidebar: sticky wrapper (both right cards move together; no per-card overlap) --- */
.rcx-sidebar-inner { display:flex; flex-direction:column; gap:1rem; }
@media (min-width:1024px) {
  .rcx-main { order:1; }
  .rcx-sidebar {
    order:2;
    align-self:start;
    position:sticky;
    top:0.75rem;
  }
}
</style>

<!-- ═══════ SCOPED JS ═══════ -->
<script>
(function(){
'use strict';
const rcx = document.getElementById('rcx-form');
if (!rcx) return;
const form = rcx.closest('form') || rcx;
const $ = s => rcx.querySelector(s);
const $$ = s => rcx.querySelectorAll(s);

/* ── Recommended defaults ── */
const RECOMMENDED = {
    recovery_inactivity_minutes: 60,
    recovery_min_merchandise_inr: 0,
    recovery_cooldown_email_hours: 24,
    recovery_cooldown_whatsapp_hours: 24,
    recovery_combined_frequency_hours: 0,
    recovery_max_reminders: 3,
    recovery_attribution_days: 7,
    recovery_history_retention_days: 365
};

/* ── Snapshot for unsaved detection ── */
const savedSnapshot = new FormData(form);
function serializeForm() {
    const fd = new FormData(form);
    const o = {};
    for (const [k,v] of fd.entries()) o[k] = v;
    return JSON.stringify(o);
}
let savedJson = serializeForm();

function markDirty() {
    const dirty = serializeForm() !== savedJson;
    rcx.dataset.unsaved = dirty ? '1' : '0';
    const lbl = document.getElementById('rcx-unsaved-label');
    const planUns = document.getElementById('rcx-plan-unsaved');
    if (lbl) lbl.classList.toggle('hidden', !dirty);
    if (planUns) planUns.classList.toggle('hidden', !dirty);
}

/* ── Preset buttons ── */
function syncPresets() {
    $$('.rcx-presets').forEach(group => {
        const targetId = group.dataset.target;
        const input = document.getElementById(targetId);
        if (!input) return;
        const val = input.value;
        group.querySelectorAll('.rcx-preset').forEach(btn => {
            const bv = btn.dataset.val;
            if (bv === 'custom') {
                const isPreset = Array.from(group.querySelectorAll('.rcx-preset:not([data-val=custom])')).some(b => b.dataset.val === val);
                btn.classList.toggle('is-active', !isPreset);
            } else {
                btn.classList.toggle('is-active', bv === val);
            }
        });
    });
}

$$('.rcx-presets').forEach(group => {
    const targetId = group.dataset.target;
    const input = document.getElementById(targetId);
    if (!input) return;
    group.querySelectorAll('.rcx-preset').forEach(btn => {
        btn.addEventListener('click', () => {
            if (btn.dataset.val === 'custom') {
                input.focus();
                input.select();
            } else {
                input.value = btn.dataset.val;
                input.dispatchEvent(new Event('input', {bubbles:true}));
            }
            syncPresets();
            markDirty();
            buildPlan();
        });
    });
    input.addEventListener('input', () => { syncPresets(); markDirty(); buildPlan(); });
});
syncPresets();

/* ── Combined frequency radio ── */
const combModeAllow = $('input[name="rcx_combined_mode"][value="allow"]');
const combModeGap   = $('input[name="rcx_combined_mode"][value="gap"]');
const combGapRow    = document.getElementById('rcx-combined-gap-row');
const combInput     = document.getElementById('recovery_combined_frequency_hours');

function syncCombined() {
    if (!combModeAllow || !combModeGap) return;
    const isAllow = combModeAllow.checked;
    if (combGapRow) combGapRow.classList.toggle('hidden', isAllow);
    /* When "allow" is selected, force 0 so form posts correctly */
    if (isAllow && combInput) combInput.value = '0';
    /* Highlight radio cards */
    $$('.rcx-radio-card').forEach(card => {
        const inp = card.querySelector('input[type=radio]');
        card.classList.toggle('rcx-radio-card--active', inp && inp.checked);
    });
}
[combModeAllow, combModeGap].forEach(r => {
    if (r) r.addEventListener('change', () => {
        syncCombined();
        if (combModeGap && combModeGap.checked && combInput && combInput.value === '0') {
            combInput.value = '12';
        }
        syncPresets();
        markDirty();
        buildPlan();
    });
});

/* ── Master toggle & status pill ── */
const masterCb = $('input[name="recovery_enabled"]');
const pill = document.getElementById('rcx-status-pill');
if (masterCb) masterCb.addEventListener('change', () => {
    if (pill) {
        pill.className = 'rcx-status-pill ' + (masterCb.checked ? 'rcx-status-pill--on' : 'rcx-status-pill--off');
        pill.textContent = masterCb.checked ? 'Enabled' : 'Disabled';
    }
    markDirty(); buildPlan();
});

/* ── Channel toggles ── */
$$('.rcx-toggle__input').forEach(inp => {
    inp.addEventListener('change', () => { markDirty(); buildPlan(); });
});

/* ── All form inputs ── */
rcx.addEventListener('input', () => { markDirty(); buildPlan(); });
rcx.addEventListener('change', () => { markDirty(); buildPlan(); });

/* ── Build live plan summary ── */
function buildPlan() {
    const list = document.getElementById('rcx-plan-list');
    if (!list) return;
    const items = [];
    const enabled = masterCb && masterCb.checked;
    const fv = id => { const el = document.getElementById(id); return el ? el.value : ''; };
    const cb = name => { const el = $('input[name="'+name+'"]'); return el && el.checked; };

    if (!enabled) {
        items.push({t:'Cart recovery is currently disabled.', off:true});
    }

    /* Inactivity */
    const inact = parseInt(fv('recovery_inactivity_minutes'),10) || 60;
    if (inact >= 60) {
        const h = Math.floor(inact/60), m = inact%60;
        items.push({t:'Find unfinished carts after ' + (m ? h+'h '+m+'m' : h + ' hour'+(h!==1?'s':'')) + '.'});
    } else {
        items.push({t:'Find unfinished carts after ' + inact + ' minute'+(inact!==1?'s':'') + '.'});
    }

    /* Min cart */
    const minV = parseFloat(fv('recovery_min_merchandise_inr')) || 0;
    items.push({t: minV > 0 ? 'Include carts worth ₹'+minV+' or more.' : 'Include all eligible cart values.'});

    /* Channels */
    const chWa = cb('recovery_channel_whatsapp');
    const chEm = cb('recovery_channel_email');
    if (chWa && chEm) items.push({t:'Contact customers through WhatsApp and Email.'});
    else if (chWa) items.push({t:'Contact customers through WhatsApp only.'});
    else if (chEm) items.push({t:'Contact customers through Email only.'});
    else items.push({t:'No communication channel is enabled.', off:true});

    /* Cooldowns */
    if (chWa) {
        const cdw = parseInt(fv('recovery_cooldown_whatsapp_hours'),10);
        items.push({t:'Wait '+fmtHours(cdw)+' before another WhatsApp reminder.'});
    }
    if (chEm) {
        const cde = parseInt(fv('recovery_cooldown_email_hours'),10);
        items.push({t:'Wait '+fmtHours(cde)+' before another email.'});
    }

    /* Combined */
    if (chWa && chEm) {
        const isAllow = combModeAllow && combModeAllow.checked;
        if (isAllow) items.push({t:'Allow both channels without an additional gap.'});
        else {
            const gap = parseInt(fv('recovery_combined_frequency_hours'),10) || 0;
            items.push({t:'Wait '+fmtHours(gap)+' between channels.'});
        }
    }

    /* Max reminders */
    const maxR = parseInt(fv('recovery_max_reminders'),10) || 3;
    items.push({t:'Maximum '+maxR+' reminder'+(maxR!==1?'s':'')+' per unfinished shopping.'});

    /* Smart rotation */
    const smart = cb('recovery_smart_rotation');
    items.push({t: smart ? 'Use different suitable message designs.' : 'Smart message selection is off.', off:!smart});

    /* Attribution */
    const attr = parseInt(fv('recovery_attribution_days'),10) || 7;
    items.push({t:'Track matching purchases for '+attr+' day'+(attr!==1?'s':'')+'.'});

    list.innerHTML = items.map(i => '<li'+(i.off?' class="is-disabled"':'')+'>'+esc(i.t)+'</li>').join('');
}

function fmtHours(h) {
    if (!h || h === 0) return '0 hours';
    if (h < 24) return h+' hour'+(h!==1?'s':'');
    const d = Math.floor(h/24), rem = h%24;
    if (rem === 0) return d+' day'+(d!==1?'s':'');
    return d+'d '+rem+'h';
}
function esc(s){ const d=document.createElement('div'); d.textContent=s; return d.innerHTML; }

buildPlan();

/* ── Reset recommended ── */
const resetBtn = document.getElementById('rcx-reset-btn');
if (resetBtn) resetBtn.addEventListener('click', () => {
    if (!confirm('Reset to recommended settings? Your current values will be replaced in the form but not saved until you click Save.')) return;
    for (const [k,v] of Object.entries(RECOMMENDED)) {
        const el = document.getElementById(k);
        if (el) el.value = String(v);
    }
    /* Smart rotation on, channels unchanged, master toggle unchanged */
    const smartEl = document.getElementById('rcx-smart-rot');
    if (smartEl && !smartEl.checked) smartEl.click();
    /* Combined = allow */
    if (combModeAllow && !combModeAllow.checked) {
        combModeAllow.checked = true;
        combModeAllow.dispatchEvent(new Event('change',{bubbles:true}));
    }
    syncCombined(); syncPresets(); markDirty(); buildPlan();
});

/* ── Save button loading ── */
const saveBtn = document.getElementById('rcx-save-btn');
if (saveBtn) {
    form.addEventListener('submit', e => {
        if (saveBtn.classList.contains('is-loading')) { e.preventDefault(); return; }
        saveBtn.classList.add('is-loading');
        saveBtn.textContent = 'Saving…';
        saveBtn.disabled = true;
    });
}

/* ── Unsaved changes warning ── */
window.addEventListener('beforeunload', e => {
    if (rcx.dataset.unsaved === '1') { e.preventDefault(); e.returnValue = ''; }
});

})();
</script>

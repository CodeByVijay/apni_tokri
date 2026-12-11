<?php

declare(strict_types=1);

/**
 * Subscription plan create/edit fields. Expects $f (form state), $esc, optional $id.
 *
 * @var array<string, mixed> $f
 * @var callable $esc
 * @var int|null $id
 */
$smartSummary = $smartSummary ?? [];
$id = $id ?? null;
$isCreate = empty($id);
$saveLabel = $isCreate ? 'Create plan' : 'Save changes';

$weekdayOptions = [
    1 => 'Monday',
    2 => 'Tuesday',
    3 => 'Wednesday',
    4 => 'Thursday',
    5 => 'Friday',
    6 => 'Saturday',
    7 => 'Sunday',
];

$freqOptions = [
    'daily' => 'Daily',
    'alternate' => 'Every alternate day',
    'weekdays' => 'Selected weekdays',
    'custom_interval' => 'Custom interval',
];

$freqHelpText = [
    'daily' => 'A delivery on every calendar day from the start date, until the total deliveries are used. They must all fit inside the plan validity.',
    'alternate' => 'A delivery every 2 days from the start date. The gap is fixed at 2 days. The custom interval field is not used.',
    'weekdays' => 'Deliveries only on the weekdays you tick below. If none are ticked, Monday to Saturday is used.',
    'custom_interval' => 'A delivery every N days, using the custom interval. 1 means every day. 2 means every alternate day. 3 means every third day.',
];
$unusedHelpText = [
    'expire' => 'Customers see that unused allowance expires that delivery day. The next day’s limit stays the daily shopping allowance.',
    'carry_forward' => 'Customers see that unused allowance “carries forward within rules”. The app does not add those unused rupees on top of the next day’s allowance.',
];
$currentFreq = (string) ($f['frequency_type'] ?? 'daily');
if (!isset($freqHelpText[$currentFreq])) {
    $currentFreq = 'daily';
}
$currentUnused = (string) ($f['unused_allowance_policy'] ?? 'expire');
if (!isset($unusedHelpText[$currentUnused])) {
    $currentUnused = 'expire';
}
?>
<form method="post" class="at-offer-form at-sub-plan-form" id="at-sub-plan-form" novalidate
      data-sp-pricing-url="<?= $esc(url_base() . '/admin/ajax/subscription-plan-pricing.php') ?>"
      data-sp-schedule-url="<?= $esc(url_base() . '/admin/ajax/subscription-plan-schedule-preview.php') ?>"
      data-sp-plan-id="<?= (int) ($id ?? 0) ?>">
    <?= Csrf::field() ?>
    <?php if ($id): ?><input type="hidden" name="id" value="<?= (int) $id ?>"><?php endif; ?>
    <input type="hidden" name="duration_model" value="<?= $esc((string) ($f['duration_model'] ?? 'hybrid')) ?>">

    <div class="at-sub-plan-layout">
        <div class="at-sub-plan-layout__main">
        <section class="at-card at-sub-plan-details at-sub-plan-order-1">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('leaf') ?> Plan details</h2>
                <p class="at-field-help at-sub-plan-lead">What customers see when they choose a plan.</p>
                <div class="at-offer-form__grid mt-3">
                    <div class="at-offer-form__full">
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-name">Plan name</label>
                            <span class="at-sub-plan-eg">e.g. Weekly Fresh Plan</span>
                        </div>
                        <input id="sp-name" name="name" class="at-input at-focusable" required maxlength="191"
                               placeholder="e.g. Weekly Fresh Plan" aria-describedby="sp-name-help"
                               value="<?= $esc($f['name'] ?? '') ?>">
                        <p class="at-field-help" id="sp-name-help">Choose a simple name customers can easily recognize.</p>
                    </div>
                    <div class="at-offer-form__full">
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-description">Description</label>
                            <span class="at-sub-plan-eg">e.g. Enjoy fresh vegetables delivered every day for 7 days.</span>
                        </div>
                        <textarea id="sp-description" name="description" class="at-input at-focusable" rows="3"
                                  placeholder="e.g. Enjoy fresh vegetables delivered every day for 7 days."
                                  aria-describedby="sp-description-help"><?= $esc($f['description'] ?? '') ?></textarea>
                        <p class="at-field-help" id="sp-description-help">Explain what customers receive and why they should choose this plan.</p>
                    </div>
                    <div class="at-offer-form__full">
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-internal-notes">Team notes (optional)</label>
                            <span class="at-sub-plan-eg">e.g. Festival week — extra coriander</span>
                        </div>
                        <textarea id="sp-internal-notes" name="internal_notes" class="at-input at-focusable" rows="2"
                                  placeholder="e.g. Festival week — extra coriander"
                                  aria-describedby="sp-internal-notes-help"><?= $esc($f['internal_notes'] ?? '') ?></textarea>
                        <p class="at-field-help" id="sp-internal-notes-help">Saved for your team only. Customers never see this.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="at-card at-sub-plan-schedule at-sub-plan-order-2">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('calendar') ?> Delivery schedule</h2>
                <p class="at-field-help at-sub-plan-lead">Delivery count, frequency, and validity window (India time after payment).</p>
                <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-calendar">Plan validity (days)</label>
                            <span class="at-sub-plan-eg">e.g. 7</span>
                        </div>
                        <input id="sp-calendar" name="calendar_duration_days" type="number" min="1" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 7" aria-describedby="sp-calendar-help"
                               value="<?= $esc((string) ($f['calendar_duration_days'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-calendar-help">Calendar days from the customer’s start date. All deliveries must fit unless paused later.</p>
                    </div>
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-delivery-count">Total deliveries</label>
                            <span class="at-sub-plan-eg">e.g. 7</span>
                        </div>
                        <input id="sp-delivery-count" name="delivery_count" type="number" min="1" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 7" aria-describedby="sp-delivery-count-help"
                               value="<?= $esc((string) ($f['delivery_count'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-delivery-count-help">Total number of deliveries included in the subscription. Each delivery uses one delivery credit.</p>
                    </div>
                    <div class="at-offer-form__full">
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-frequency">Delivery frequency</label>
                            <span class="at-sub-plan-eg">Select delivery frequency</span>
                        </div>
                        <select id="sp-frequency" name="frequency_type" class="at-select at-focusable w-full"
                                aria-describedby="sp-frequency-help">
                            <option value="" disabled>Select delivery frequency</option>
                            <?php foreach ($freqOptions as $k => $lbl): ?>
                                <option value="<?= $esc($k) ?>" <?= ($f['frequency_type'] ?? 'daily') === $k ? 'selected' : '' ?>><?= $esc($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="at-field-help" id="sp-frequency-help">Choose how often customers receive their orders.</p>
                        <p class="at-sub-plan-selected-help" id="sp-frequency-selected" data-sp-frequency-selected aria-live="polite"><?= $esc($freqHelpText[$currentFreq]) ?></p>
                        <details class="at-sub-plan-help-details">
                            <summary class="at-sub-plan-help-summary">All delivery frequency options</summary>
                            <ul class="at-sub-plan-options at-sub-plan-options--compact">
                                <li><strong>Daily</strong> <?= $esc($freqHelpText['daily']) ?></li>
                                <li><strong>Every alternate day</strong> <?= $esc($freqHelpText['alternate']) ?></li>
                                <li><strong>Selected weekdays</strong> <?= $esc($freqHelpText['weekdays']) ?></li>
                                <li><strong>Custom interval</strong> <?= $esc($freqHelpText['custom_interval']) ?></li>
                            </ul>
                        </details>
                    </div>
                    <div id="sp-interval-wrap" class="at-offer-form__full" <?= $currentFreq !== 'custom_interval' ? 'hidden' : '' ?>>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-interval">Custom interval (days)</label>
                            <span class="at-sub-plan-eg">e.g. 2</span>
                        </div>
                        <input id="sp-interval" name="interval_days" type="number" min="1" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 2" aria-describedby="sp-interval-help"
                               value="<?= $esc((string) ($f['interval_days'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-interval-help">Number of days from one delivery to the next when Custom interval is selected. For example, 2 means every alternate day. This number stays as you typed it when you change frequency. Daily delivery does not use it. Every alternate day always uses a 2-day gap.</p>
                    </div>
                    <div id="sp-weekdays-wrap" class="at-offer-form__full" <?= $currentFreq !== 'weekdays' ? 'hidden' : '' ?>>
                        <span class="at-label" id="sp-weekdays-label">Delivery weekdays</span>
                        <p class="at-field-help" id="sp-weekdays-help">Tick the days that can have a delivery. Used only for Selected weekdays. If you save that frequency with nothing ticked, Monday to Saturday is used.</p>
                        <div class="at-sub-plan-weekdays" role="group" aria-labelledby="sp-weekdays-label" aria-describedby="sp-weekdays-help">
                            <?php foreach ($weekdayOptions as $dow => $label): ?>
                                <label>
                                    <input type="checkbox" name="weekdays[]" value="<?= (int) $dow ?>" data-sp-weekday
                                        <?= in_array($dow, array_map('intval', (array) ($f['weekdays'] ?? [])), true) ? 'checked' : '' ?>>
                                    <?= $esc($label) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="at-card at-sub-plan-pricing at-sub-plan-order-3">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('wallet') ?> Pricing and benefits</h2>
                <p class="at-field-help at-sub-plan-lead">Selling price, daily allowance, and delivery charge rules for new subscriptions.</p>
                <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-price">Subscription price (₹)</label>
                            <span class="at-sub-plan-eg">e.g. 999</span>
                        </div>
                        <input id="sp-price" name="price" type="number" step="0.01" min="0" inputmode="decimal"
                               class="at-input at-focusable" placeholder="e.g. 999" aria-describedby="sp-price-help"
                               value="<?= $esc((string) ($f['price'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-price-help">Full prepaid amount before deliveries start.</p>
                    </div>
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-compare">Original price (₹)</label>
                            <span class="at-sub-plan-eg">Optional — e.g. 1120</span>
                        </div>
                        <input id="sp-compare" name="compare_at_price" type="number" step="0.01" min="0" inputmode="decimal"
                               class="at-input at-focusable" placeholder="e.g. 1120" aria-describedby="sp-compare-help sp-compare-alert"
                               value="<?= $esc((string) ($f['compare_at_price'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-compare-help">Optional. Shown crossed out only when higher than the subscription price.</p>
                        <div id="sp-compare-alert" class="at-alert at-alert--warning mt-2 p-2.5" role="alert" hidden>
                            <p class="text-sm m-0" id="sp-compare-alert-text"></p>
                            <button type="button" class="at-btn at-btn--secondary at-btn--sm mt-2" id="sp-compare-clear">Remove original price</button>
                        </div>
                    </div>
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-allowance">Daily shopping allowance (₹)</label>
                            <span class="at-sub-plan-eg">e.g. 160</span>
                        </div>
                        <input id="sp-allowance" name="daily_allowance_inr" type="number" step="0.01" min="0" inputmode="decimal"
                               class="at-input at-focusable" placeholder="e.g. 160" aria-describedby="sp-allowance-help"
                               value="<?= $esc((string) ($f['daily_allowance_inr'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-allowance-help">Max product value per delivery day at listed prices. Unused amount does not roll over.</p>
                    </div>
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-max-lines">Maximum product selections per day</label>
                            <span class="at-sub-plan-eg">e.g. 10</span>
                        </div>
                        <input id="sp-max-lines" name="max_line_items" type="number" min="1" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 10" aria-describedby="sp-max-lines-help"
                               value="<?= $esc((string) ($f['max_line_items'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-max-lines-help">Max distinct product lines per day (duplicates of one product count once).</p>
                    </div>
                    <div class="at-offer-form__full">
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-unused">Unused allowance</label>
                            <span class="at-sub-plan-eg">Select allowance rule</span>
                        </div>
                        <select id="sp-unused" name="unused_allowance_policy" class="at-select at-focusable w-full"
                                aria-describedby="sp-unused-help">
                            <option value="" disabled>Select allowance rule</option>
                            <option value="expire" <?= ($f['unused_allowance_policy'] ?? 'expire') === 'expire' ? 'selected' : '' ?>>Expires</option>
                            <option value="carry_forward" <?= ($f['unused_allowance_policy'] ?? '') === 'carry_forward' ? 'selected' : '' ?>>Carries forward (shown on the shop)</option>
                        </select>
                        <p class="at-field-help" id="sp-unused-help">Customer-facing message only; unused rupees are not added to the next day.</p>
                        <p class="at-sub-plan-selected-help" id="sp-unused-selected" data-sp-unused-selected aria-live="polite"><?= $esc($unusedHelpText[$currentUnused]) ?></p>
                        <details class="at-sub-plan-help-details">
                            <summary class="at-sub-plan-help-summary">All unused allowance options</summary>
                            <ul class="at-sub-plan-options at-sub-plan-options--compact">
                                <li><strong>Expires</strong> <?= $esc($unusedHelpText['expire']) ?></li>
                                <li><strong>Carries forward (shown on the shop)</strong> <?= $esc($unusedHelpText['carry_forward']) ?></li>
                            </ul>
                        </details>
                    </div>
                </div>

                <div class="at-sub-plan-pricing-nested mt-4 pt-4 border-t border-[var(--at-line,#e3e8e2)]">
                    <h3 class="at-h3 text-base font-bold mb-1"><?= at_icon('truck') ?> Delivery charges</h3>
                    <p class="at-field-help">How delivery fees affect customer pay or daily allowance. <span class="at-muted">New subscriptions only.</span></p>
                    <p data-sp-mode-help class="at-field-help at-sub-plan-selected-help mt-2" hidden></p>
                    <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                        <div class="at-offer-form__full">
                            <label class="at-label" for="sp-delivery-mode">Delivery charge policy</label>
                            <select id="sp-delivery-mode" name="delivery_policy_mode" class="at-input at-focusable">
                                <?php
                                $modes = [
                                    SubscriptionDeliveryPolicyService::MODE_INCLUDED => 'Included in plan price (recommended)',
                                    SubscriptionDeliveryPolicyService::MODE_UPFRONT => 'Collected upfront at subscribe',
                                    SubscriptionDeliveryPolicyService::MODE_DEDUCT => 'Deduct from daily allowance',
                                ];
                                $curMode = (string) ($f['delivery_policy_mode'] ?? SubscriptionDeliveryPolicyService::MODE_INCLUDED);
                                foreach ($modes as $val => $label): ?>
                                    <option value="<?= $esc($val) ?>" <?= $curMode === $val ? 'selected' : '' ?>><?= $esc($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div data-sp-delivery-group="method">
                            <label class="at-label" for="sp-delivery-method">Charge calculation</label>
                            <select id="sp-delivery-method" name="delivery_charge_method" class="at-input at-focusable">
                                <?php
                                $methods = [
                                    SubscriptionDeliveryPolicyService::CHARGE_FIXED => 'Fixed fee per delivery',
                                    SubscriptionDeliveryPolicyService::CHARGE_ZONE => 'Zone rates at checkout',
                                ];
                                $curMethod = (string) ($f['delivery_charge_method'] ?? SubscriptionDeliveryPolicyService::CHARGE_FIXED);
                                foreach ($methods as $val => $label): ?>
                                    <option value="<?= $esc($val) ?>" <?= $curMethod === $val ? 'selected' : '' ?>><?= $esc($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div data-sp-delivery-group="fixed">
                            <label class="at-label" for="sp-delivery-fixed">Customer delivery fee (₹)</label>
                            <input id="sp-delivery-fixed" name="delivery_fixed_charge_inr" type="number" min="0" step="0.01" class="at-input at-focusable"
                                   value="<?= $esc((string) ($f['delivery_fixed_charge_inr'] ?? '0')) ?>">
                            <p class="at-field-help">Per delivery, charged or deducted per your policy.</p>
                        </div>
                        <div class="at-offer-form__full" data-sp-delivery-group="zone-note" hidden>
                            <p class="at-field-help">Zone fees are quoted from the customer address at checkout.</p>
                        </div>
                        <div>
                            <label class="at-label" for="sp-delivery-expense">Your delivery cost per delivery (₹)</label>
                            <input id="sp-delivery-expense" name="delivery_expense_per_delivery_inr" type="number" min="0" step="0.01" class="at-input at-focusable"
                                   value="<?= $esc((string) ($f['delivery_expense_per_delivery_inr'] ?? '0')) ?>">
                            <p class="at-field-help">Used in profit estimates (not charged to customers).</p>
                        </div>
                        <ul class="at-sub-plan-facts at-offer-form__full" data-sp-delivery-group="deduct" hidden>
                            <li><span class="at-muted">Gross daily allowance</span><strong data-sp-deduct-gross>—</strong></li>
                            <li><span class="at-muted">Delivery deduction</span><strong data-sp-deduct-fee>—</strong></li>
                            <li><span class="at-muted">Net product allowance</span><strong data-sp-deduct-net>—</strong></li>
                        </ul>
                    </div>
                </div>

                <div class="at-sub-plan-pricing-nested mt-4 pt-4 border-t border-[var(--at-line,#e3e8e2)]">
                    <h3 class="at-h3 text-base font-bold mb-1"><?= at_icon('calculator') ?> Smart pricing assumptions</h3>
                    <p class="at-field-help">Estimate margin from these inputs. Product catalogue prices are not changed.</p>
                    <div class="at-offer-form__grid at-offer-form__grid--2 mt-3">
                        <div>
                            <label class="at-label" for="sp-smart-margin">Target profit margin (%)</label>
                            <input id="sp-smart-margin" name="smart_target_margin_pct" type="number" min="0" max="90" step="0.1" class="at-input at-focusable"
                                   value="<?= $esc((string) ($f['smart_target_margin_pct'] ?? '20')) ?>">
                        </div>
                        <div>
                            <label class="at-label" for="sp-smart-gateway">Gateway fee (%)</label>
                            <input id="sp-smart-gateway" name="smart_gateway_fee_pct" type="number" min="0" max="50" step="0.01" class="at-input at-focusable"
                                   value="<?= $esc((string) ($f['smart_gateway_fee_pct'] ?? '2')) ?>">
                        </div>
                        <div>
                            <label class="at-label" for="sp-smart-packaging">Packaging per delivery (₹)</label>
                            <input id="sp-smart-packaging" name="smart_packaging_per_delivery_inr" type="number" min="0" step="0.01" class="at-input at-focusable"
                                   value="<?= $esc((string) ($f['smart_packaging_per_delivery_inr'] ?? '10')) ?>">
                        </div>
                        <div>
                            <label class="at-label" for="sp-smart-wastage">Wastage (% of product cost)</label>
                            <input id="sp-smart-wastage" name="smart_wastage_pct" type="number" min="0" max="100" step="0.1" class="at-input at-focusable"
                                   value="<?= $esc((string) ($f['smart_wastage_pct'] ?? '0')) ?>">
                        </div>
                        <div class="at-offer-form__full">
                            <label class="at-label" for="sp-smart-manual-ratio">Product cost ratio (%)</label>
                            <input id="sp-smart-manual-ratio" name="smart_manual_cost_ratio_pct" type="number" min="0" max="100" step="0.1" class="at-input at-focusable"
                                   placeholder="e.g. 50 — required for allowance recommendations" value="<?= $esc((string) ($f['smart_manual_cost_ratio_pct'] ?? '')) ?>">
                            <p class="at-field-help">Product cost as % of daily allowance. Required to recommend a daily allowance.</p>
                        </div>
                    </div>
                    <details class="at-sub-plan-help-details mt-3">
                        <summary class="at-sub-plan-help-summary">Advanced costing (optional)</summary>
                        <p class="at-field-help px-3 pt-2">Override delivery expense for estimates only. Leave blank to use “Your delivery cost per delivery” above.</p>
                        <div class="px-3 pb-3">
                            <label class="at-label mt-2" for="sp-smart-delivery-exp">Delivery expense override (₹)</label>
                            <input id="sp-smart-delivery-exp" name="smart_delivery_expense_inr" type="number" min="0" step="0.01" class="at-input at-focusable"
                                   placeholder="Same as delivery cost above" value="<?= $esc((string) ($f['smart_delivery_expense_inr'] ?? '')) ?>">
                        </div>
                    </details>
                </div>
            </div>
        </section>

        <section class="at-card at-sub-plan-flex at-sub-plan-order-5">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('users') ?> Customer flexibility</h2>
                <p class="at-field-help at-sub-plan-lead">Copied onto each new subscription. Changing these does not change subscriptions already sold.</p>
                <div class="at-offer-form__grid at-offer-form__grid--2 mt-2">
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-max-skips">Skip limit</label>
                            <span class="at-sub-plan-eg">e.g. 2</span>
                        </div>
                        <input id="sp-max-skips" name="max_skips" type="number" min="0" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 2" aria-describedby="sp-max-skips-help"
                               value="<?= $esc((string) ($f['max_skips'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-max-skips-help">Skips reschedule a delivery; 0 = unlimited. Shown on the shop when 1 or more.</p>
                    </div>
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-skip-cutoff">Skip deadline (hours)</label>
                            <span class="at-sub-plan-eg">e.g. 18</span>
                        </div>
                        <input id="sp-skip-cutoff" name="skip_cutoff_hours" type="number" min="1" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 18" aria-describedby="sp-skip-cutoff-help"
                               value="<?= $esc((string) ($f['skip_cutoff_hours'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-skip-cutoff-help">Hours before midnight on the delivery date. After that, the day cannot be skipped. For example, 18 hours on a Friday delivery means Thursday at 6:00 AM, India time.</p>
                    </div>
                </div>
                <div class="at-sub-plan-settings mt-2">
                    <label class="at-sub-plan-setting">
                        <span class="at-sub-plan-setting__copy">
                            <span class="at-sub-plan-setting__title" id="sp-over-allowance-title">Allow staff to save a basket above the daily allowance</span>
                            <span class="at-field-help" id="sp-over-allowance-help">Customers cannot go over the daily allowance, and the shop never charges them extra automatically. Turn this on to let your team save an override basket above the allowance. Turn it off and those staff overrides are rejected.</span>
                        </span>
                        <span class="at-sub-plan-switch">
                            <input id="sp-over-allowance" name="over_allowance_requires_approval" type="checkbox" value="1"
                                   class="at-focusable" aria-labelledby="sp-over-allowance-title" aria-describedby="sp-over-allowance-help"
                                   <?= !empty($f['over_allowance_requires_approval']) ? 'checked' : '' ?>>
                            <span class="at-sub-plan-switch__track" aria-hidden="true"></span>
                        </span>
                    </label>
                    <label class="at-sub-plan-setting">
                        <span class="at-sub-plan-setting__copy">
                            <span class="at-sub-plan-setting__title" id="sp-pause-title">Allow subscription pause</span>
                            <span class="at-field-help" id="sp-pause-help">Allow customers to temporarily pause their subscription. While paused, deliveries in the pause window are moved to later dates, so those deliveries are not lost. Turn this off to reject pause requests.</span>
                        </span>
                        <span class="at-sub-plan-switch">
                            <input id="sp-pause" name="pause_allowed" type="checkbox" value="1"
                                   class="at-focusable" aria-labelledby="sp-pause-title" aria-describedby="sp-pause-help"
                                   <?= !empty($f['pause_allowed']) ? 'checked' : '' ?>>
                            <span class="at-sub-plan-switch__track" aria-hidden="true"></span>
                        </span>
                    </label>
                    <label class="at-sub-plan-setting">
                        <span class="at-sub-plan-setting__copy">
                            <span class="at-sub-plan-setting__title" id="sp-preserve-title">Preserve remaining deliveries</span>
                            <span class="at-field-help" id="sp-preserve-help">Saved on the plan and copied to new subscriptions. Pausing already keeps remaining deliveries by moving them to later dates, whether this is on or off. The pause process does not use this switch today.</span>
                        </span>
                        <span class="at-sub-plan-switch">
                            <input id="sp-preserve" name="preserve_remaining_on_pause" type="checkbox" value="1"
                                   class="at-focusable" aria-labelledby="sp-preserve-title" aria-describedby="sp-preserve-help"
                                   <?= !empty($f['preserve_remaining_on_pause']) ? 'checked' : '' ?>>
                            <span class="at-sub-plan-switch__track" aria-hidden="true"></span>
                        </span>
                    </label>
                    <label class="at-sub-plan-setting">
                        <span class="at-sub-plan-setting__copy">
                            <span class="at-sub-plan-setting__title" id="sp-slots-title">Use delivery time slots</span>
                            <span class="at-field-help" id="sp-slots-help">Saved on the plan and copied to new subscriptions. Customers are asked to pick a delivery slot at checkout only when delivery slots are turned on for the whole shop. This switch does not turn that shop setting on or off.</span>
                        </span>
                        <span class="at-sub-plan-switch">
                            <input id="sp-slots" name="use_delivery_slots" type="checkbox" value="1"
                                   class="at-focusable" aria-labelledby="sp-slots-title" aria-describedby="sp-slots-help"
                                   <?= !empty($f['use_delivery_slots']) ? 'checked' : '' ?>>
                            <span class="at-sub-plan-switch__track" aria-hidden="true"></span>
                        </span>
                    </label>
                    <label class="at-sub-plan-setting">
                        <span class="at-sub-plan-setting__copy">
                            <span class="at-sub-plan-setting__title" id="sp-carry-skips-title">Carry unused skips forward</span>
                            <span class="at-field-help" id="sp-carry-skips-help">Saved on the plan and copied to new subscriptions. Skip limits use the skip count and the skip limit above. This switch is not used when counting skips today.</span>
                        </span>
                        <span class="at-sub-plan-switch">
                            <input id="sp-carry-skips" name="carry_forward_skips" type="checkbox" value="1"
                                   class="at-focusable" aria-labelledby="sp-carry-skips-title" aria-describedby="sp-carry-skips-help"
                                   <?= !empty($f['carry_forward_skips']) ? 'checked' : '' ?>>
                            <span class="at-sub-plan-switch__track" aria-hidden="true"></span>
                        </span>
                    </label>
                </div>
            </div>
        </section>

        <section class="at-card at-sub-plan-advanced at-sub-plan-order-6">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('settings') ?> Advanced settings</h2>
                <p class="at-field-help at-sub-plan-lead">Timing mode is Hybrid on this shop: both the plan validity and the total deliveries apply.</p>
                <div class="at-offer-form__grid at-offer-form__grid--2 mt-2">
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-cutoff">Product selection deadline (hours)</label>
                            <span class="at-sub-plan-eg">e.g. 18</span>
                        </div>
                        <input id="sp-cutoff" name="selection_cutoff_hours" type="number" min="1" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 18" aria-describedby="sp-cutoff-help"
                               value="<?= $esc((string) ($f['selection_cutoff_hours'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-cutoff-help">Hours before delivery-day midnight (India) when the basket locks.</p>
                    </div>
                    <div>
                        <div class="at-sub-plan-labelrow">
                            <label class="at-label" for="sp-sort">Display order</label>
                            <span class="at-sub-plan-eg">e.g. 0</span>
                        </div>
                        <input id="sp-sort" name="sort_order" type="number" inputmode="numeric"
                               class="at-input at-focusable" placeholder="e.g. 0" aria-describedby="sp-sort-help"
                               value="<?= $esc((string) ($f['sort_order'] ?? '')) ?>">
                        <p class="at-field-help" id="sp-sort-help">Controls where this plan appears in the subscription listing. Lower numbers appear first. This does not change the price or the delivery rules.</p>
                    </div>
                </div>
            </div>
        </section>
        </div>

        <div class="at-sub-plan-layout__aside">
        <aside class="at-card at-sub-plan-preview at-sub-plan-order-7" aria-labelledby="sp-preview-title">
            <div class="at-card__body">
                <h2 id="sp-preview-title" class="at-card__title"><?= at_icon('store') ?> Customer plan preview</h2>
                <p class="at-field-help at-sub-plan-lead">Updates as you type. The sample name is not saved.</p>
                <article class="at-sub-plan-preview-card" data-sp-preview-card aria-live="polite">
                    <p class="at-sub-plan-status" data-sp-preview-status>Draft — not on the website</p>
                    <h3 data-sp-preview-name class="<?= ($f['name'] ?? '') === '' ? 'is-placeholder' : '' ?>"><?= $esc(($f['name'] ?? '') !== '' ? (string) $f['name'] : 'e.g. Weekly Fresh Plan') ?></h3>
                    <p class="text-sm at-muted mt-2" data-sp-preview-desc<?= ($f['description'] ?? '') === '' ? ' hidden' : '' ?>><?= $esc((string) ($f['description'] ?? '')) ?></p>
                    <div class="at-sub-plan-price-block">
                        <span class="at-sub-plan-price-compare line-through at-muted text-base" data-sp-preview-compare hidden></span>
                        <p class="at-sub-plan-price" data-sp-preview-price><?= $esc(catalogue_format_price((float) ($f['price'] ?? 0))) ?></p>
                        <p class="text-sm font-semibold mt-1 at-sub-plan-price-savings" data-sp-preview-savings hidden></p>
                    </div>
                    <ul class="at-sub-plan-bullets" data-sp-preview-bullets></ul>
                </article>
            </div>
        </aside>

        <section class="at-card at-sub-plan-financial at-sub-plan-order-4" data-sp-financial-panel aria-live="polite">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('trending-up') ?> Profit estimate</h2>
                <p class="at-field-help at-sub-plan-lead">Live estimate — not a guarantee. <span class="text-xs at-muted" data-sp-cost-method>—</span></p>
                <div class="at-sub-plan-fin-hero mt-3">
                    <div class="at-sub-plan-fin-hero__item">
                        <span class="at-muted text-xs uppercase tracking-wide">Estimated profit</span>
                        <strong class="at-sub-plan-fin-hero__value" data-sp-fin-hero="estimated_profit_inr">—</strong>
                    </div>
                    <div class="at-sub-plan-fin-hero__item">
                        <span class="at-muted text-xs uppercase tracking-wide">Estimated margin</span>
                        <strong class="at-sub-plan-fin-hero__value" data-sp-fin-hero="estimated_margin_pct">—</strong>
                    </div>
                </div>
                <ul class="at-sub-plan-fin-kpis mt-3">
                    <li><span class="at-muted">Target margin</span><strong data-sp-fin-kpi="target_margin_pct">—</strong></li>
                    <li><span class="at-muted">Total estimated expenses</span><strong data-sp-fin-kpi="total_estimated_expenses_inr">—</strong></li>
                </ul>
                <div data-sp-fin-status class="mt-3" hidden role="status"></div>
                <details class="at-sub-plan-help-details mt-3">
                    <summary class="at-sub-plan-help-summary">Financial breakdown</summary>
                    <ul class="at-sub-plan-facts mt-2">
                        <li><span class="at-muted">Customer total payable</span><strong data-sp-fin="customer_payment_inr">—</strong></li>
                        <li><span class="at-muted">Gross daily allowance</span><strong data-sp-fin="gross_daily_allowance_inr">—</strong></li>
                        <li><span class="at-muted">Net product allowance</span><strong data-sp-fin="net_daily_product_allowance_inr">—</strong></li>
                        <li><span class="at-muted">Total product value (all deliveries)</span><strong data-sp-fin="total_potential_product_allowance_inr">—</strong></li>
                        <li><span class="at-muted">Estimated product cost</span><strong data-sp-fin="total_estimated_product_cost_inr">—</strong></li>
                        <li><span class="at-muted">Packaging + wastage</span><strong data-sp-fin="packaging_wastage_inr">—</strong></li>
                        <li><span class="at-muted">Your delivery costs</span><strong data-sp-fin="total_delivery_expense_inr">—</strong></li>
                        <li><span class="at-muted">Gateway charges</span><strong data-sp-fin="gateway_charges_inr">—</strong></li>
                        <li><span class="at-muted">Break-even plan price</span><strong data-sp-fin="break_even_plan_price_inr">—</strong></li>
                        <li><span class="at-muted">Recommended plan price</span><strong data-sp-fin="recommended_plan_price_whole_inr">—</strong></li>
                        <li><span class="at-muted">Recommended daily allowance</span><strong data-sp-fin="recommended_max_net_daily_allowance_inr">—</strong></li>
                    </ul>
                    <p class="at-sub-plan-help-body px-3 pb-3 text-sm" data-sp-menu-note></p>
                </details>
                <p class="at-field-help mt-3 mb-1">Alternative recommendations — apply one at a time:</p>
                <div class="at-sub-plan-rec-actions flex flex-col gap-2">
                    <div>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable w-full" data-sp-apply-recommended-price>Apply recommended plan price</button>
                        <p class="at-field-help mt-1 mb-0">Keep the daily allowance and adjust the plan price.</p>
                    </div>
                    <div>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable w-full" data-sp-apply-recommended-allowance>Apply recommended daily allowance</button>
                        <p class="at-field-help mt-1 mb-0">Keep the plan price and adjust the daily allowance.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="at-card at-sub-plan-summary at-sub-plan-order-8">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('receipt') ?> Plan summary</h2>
                <p class="at-field-help at-sub-plan-lead">Live totals from this form — estimates only, not guaranteed profit.</p>
                <ul class="at-sub-plan-facts" aria-live="polite">
                    <li><span class="at-muted">Subscription price</span><strong data-sp-summary-price>—</strong></li>
                    <li><span class="at-muted">Delivery frequency</span><strong data-sp-summary-frequency>—</strong></li>
                    <li><span class="at-muted">Plan validity</span><strong data-sp-summary-validity>—</strong></li>
                    <li><span class="at-muted">Total deliveries</span><strong data-sp-summary-deliveries>—</strong></li>
                    <li>
                        <span class="at-muted">Sample schedule duration</span>
                        <strong data-sp-summary-schedule-duration>—</strong>
                        <span class="at-field-help">Calendar days from first to last sample delivery.</span>
                    </li>
                    <li><span class="at-muted">Daily allowance (net)</span><strong data-sp-summary-allowance-daily>—</strong></li>
                    <li><span class="at-muted">Customer payable today</span><strong data-sp-summary-customer-payable>—</strong></li>
                    <li>
                        <span class="at-muted">Total potential shopping allowance</span>
                        <strong data-sp-summary-allowance-total>—</strong>
                        <span class="at-field-help">Daily allowance × deliveries. Separate from the original price, even when the numbers match.</span>
                    </li>
                    <li>
                        <span class="at-muted">Effective subscription price per delivery</span>
                        <strong data-sp-summary-per-delivery>—</strong>
                        <span class="at-field-help">Subscription price ÷ total deliveries. Informational only.</span>
                    </li>
                    <li>
                        <span class="at-muted">Compare-at savings</span>
                        <strong data-sp-summary-compare-save>—</strong>
                        <span class="at-field-help">Original price minus subscription price. A display difference only, not basket allowance.</span>
                    </li>
                    <li>
                        <span class="at-muted">Compare-at discount</span>
                        <strong data-sp-summary-compare-pct>—</strong>
                        <span class="at-field-help">That display difference as a percentage of the original price.</span>
                    </li>
                </ul>
            </div>
        </section>

        <section class="at-card at-sub-plan-schedule-preview" aria-labelledby="sp-schedule-preview-title">
            <div class="at-card__body">
                <h2 id="sp-schedule-preview-title" class="at-card__title"><?= at_icon('calendar') ?> Delivery schedule preview</h2>
                <p class="at-field-help at-sub-plan-lead">Sample delivery dates from the server (India time). Updates as you edit — no save required.</p>
                <h3 class="at-sub-plan-schedule-sample-label">Sample schedule</h3>
                <dl class="at-sub-plan-schedule-meta">
                    <div>
                        <dt>Delivery frequency</dt>
                        <dd data-sp-schedule-frequency>—</dd>
                    </div>
                    <div>
                        <dt>Total deliveries</dt>
                        <dd data-sp-schedule-deliveries>—</dd>
                    </div>
                    <div>
                        <dt>Sample first delivery</dt>
                        <dd data-sp-schedule-first>—</dd>
                    </div>
                    <div>
                        <dt>Sample last delivery</dt>
                        <dd data-sp-schedule-last>—</dd>
                    </div>
                    <div>
                        <dt>Schedule duration</dt>
                        <dd data-sp-schedule-duration>—</dd>
                    </div>
                </dl>
                <div id="sp-config-warnings" class="at-alert at-alert--warning mt-2 p-3" role="status" hidden></div>
                <div class="at-sub-plan-schedule-chips" data-sp-schedule-chips aria-label="Sample delivery dates"></div>
                <p id="sp-schedule-note" class="at-field-help mt-2" data-sp-schedule-note></p>
            </div>
        </section>

        <section class="at-card at-sub-plan-publish">
            <div class="at-card__body">
                <h2 class="at-card__title"><?= at_icon('check-circle') ?> Publishing status</h2>
                <div class="at-sub-plan-settings mt-2">
                    <label class="at-sub-plan-setting">
                        <span class="at-sub-plan-setting__copy">
                            <span class="at-sub-plan-setting__title" id="sp-active-title">Publish plan on website</span>
                            <span class="at-field-help" id="sp-active-help">Show on the website when ready. Existing subscribers are unchanged.</span>
                        </span>
                        <span class="at-sub-plan-switch">
                            <input id="sp-active" name="is_active" type="checkbox" value="1"
                                   class="at-focusable" aria-labelledby="sp-active-title" aria-describedby="sp-active-help"
                                   <?= !empty($f['is_active']) ? 'checked' : '' ?>>
                            <span class="at-sub-plan-switch__track" aria-hidden="true"></span>
                        </span>
                    </label>
                </div>
            </div>
        </section>
        </div>
    </div>

    <div class="at-sub-plan-actions">
        <button type="submit" class="at-btn at-btn--primary at-focusable" id="sp-save-btn"
                data-sp-save-btn data-sp-save-default="<?= $esc($saveLabel) ?>">
            <span data-sp-save-label><?= $esc($saveLabel) ?></span>
        </button>
        <a href="<?= $esc(url_base()) ?>/admin/subscriptions/index.php" class="at-btn at-btn--secondary at-focusable">Back to plans</a>
    </div>
</form>
